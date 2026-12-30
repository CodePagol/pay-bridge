<?php

namespace PayBridge\Payment\Drivers;

class SonaliPayDriver extends AbstractGatewayDriver
{
    protected function getBaseUrl(): string
    {
        return $this->isSandbox()
            ? 'https://spg.sonalibank.com.bd:7070'
            : 'https://spg.sonalibank.com.bd:8080';
    }

    public function pay(array $data): array
    {
        try {
            $orderId = $data['transaction_id'] ?? uniqid('spg_');
            
            // Sonali Bank typically uses Form POST redirect with specific fields
            $payload = [
                'merchant_id' => $this->config['merchant_id'] ?? '',
                'transaction_id' => $orderId,
                'amount' => $data['amount'],
                'return_url' => $this->resolveUrl($this->config['callback_url'] ?? '/payment/sonalipay/callback'),
                // Additional fields as required by SPG docs...
            ];

            // In some older bank APIs like SPG, you don't always get a JSON URL back immediately.
            // Often, you have to POST the data directly to their endpoint from the frontend.
            // However, assuming they have a modern endpoint that returns a checkout link:

            $response = $this->client->post($this->getBaseUrl() . '/api/pay', [
                'form_params' => $payload
            ]);

            $responseData = $this->decodeJson($response->getBody()->getContents());

            // Assuming a standard format return for SDKs
            if (isset($responseData['checkout_url'])) {
                return $this->formatResponse(true, 'Payment initiated', $orderId, $responseData['checkout_url'], $responseData, (float)$data['amount'], 'BDT');
            }

            // SonaliPay requires a direct form POST from the browser to their endpoint.
            // Return the endpoint + payload so the application can render a self-submitting HTML form.
            return $this->formatResponse(false, 'SonaliPay requires a direct browser form POST to the gateway. Use direct_post_endpoint and direct_post_payload from raw_response to render a self-submitting form.', $orderId, null, [
                'direct_post_required'  => true,
                'direct_post_endpoint'  => $this->getBaseUrl() . '/spg/pay.php',
                'direct_post_payload'   => $payload,
            ]);

        } catch (\Throwable $e) {
            $this->logError('SonaliPay Pay Error: ' . $e->getMessage());
            return $this->formatResponse(false, $e->getMessage());
        }
    }

    public function verify(array $data): array
    {
        try {
            $orderId = $data['transaction_id'] ?? null;

            if (!$orderId) {
                return $this->formatResponse(false, 'Missing transaction ID for SPG verification');
            }

            // SPG often requires an XML payload for verification
            $xml = '<?xml version="1.0" encoding="utf-8"?>';
            $xml .= '<PaymentVerificationReq>';
            $xml .= '<MerchantId>' . htmlspecialchars((string) ($this->config['merchant_id'] ?? ''), ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</MerchantId>';
            $xml .= '<TransactionId>' . htmlspecialchars((string) $orderId, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</TransactionId>';
            $xml .= '</PaymentVerificationReq>';

            $response = $this->client->post($this->getBaseUrl() . '/api/verify', [
                'headers' => [
                    'Content-Type' => 'text/xml'
                ],
                'body' => $xml
            ]);

            $responseStr = $response->getBody()->getContents();
            $responseData = ['raw' => $responseStr];

            // Parse XML response safely using SimpleXMLElement (disable network access to prevent XXE)
            $prevUseErrors = libxml_use_internal_errors(true);
            $xmlObj = simplexml_load_string($responseStr, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
            libxml_clear_errors();
            libxml_use_internal_errors($prevUseErrors);

            $status = '';
            $amount = 0.0;

            if ($xmlObj instanceof \SimpleXMLElement) {
                $statusNode = $xmlObj->Status ?? $xmlObj->status ?? null;
                if ($statusNode === null) {
                    $foundStatus = $xmlObj->xpath('//*[local-name()="Status" or local-name()="status"]');
                    $statusNode = (!empty($foundStatus)) ? $foundStatus[0] : null;
                }
                $status = strtoupper(trim((string) ($statusNode ?? '')));

                $amountNode = null;
                foreach (['Amount', 'TotalAmount', 'amount', 'total_amount'] as $tag) {
                    if (isset($xmlObj->{$tag}) && trim((string) $xmlObj->{$tag}) !== '') {
                        $amountNode = $xmlObj->{$tag};
                        break;
                    }
                }
                if ($amountNode === null) {
                    $foundAmount = $xmlObj->xpath('//*[local-name()="Amount" or local-name()="TotalAmount" or local-name()="amount" or local-name()="total_amount"]');
                    if (!empty($foundAmount) && trim((string) $foundAmount[0]) !== '') {
                        $amountNode = $foundAmount[0];
                    }
                }
                if ($amountNode !== null) {
                    $amount = (float) str_replace(',', '', trim((string) $amountNode));
                }

                $responseData['status'] = $status;
                $responseData['amount'] = $amount;
            }

            if ($status === 'SUCCESS') {
                $this->fireSuccessEvent($orderId, $responseData);
                return $this->formatResponse(true, 'Payment verified successfully', $orderId, null, $responseData, $amount, 'BDT');
            }

            $responseData['status'] = $status !== '' ? $status : 'FAILED';
            $this->fireFailedEvent($orderId, $responseData, 'Payment verification failed');
            return $this->formatResponse(false, 'Payment verification failed', $orderId, null, $responseData);

        } catch (\Throwable $e) {
            $this->logError('SonaliPay Verify Error: ' . $e->getMessage());
            $this->fireFailedEvent($data['transaction_id'] ?? null, [], $e->getMessage());
            return $this->formatResponse(false, $e->getMessage());
        }
    }

    public function refund(string $transactionId): array
    {
        return $this->formatResponse(false, 'SonaliPay refund API generally requires manual reconciliation', $transactionId);
    }

    public function webhook(array $payload): array
    {
        // Verify server-to-server via SonaliPay API instead of trusting raw webhook payload
        return $this->verify($payload);
    }
}
