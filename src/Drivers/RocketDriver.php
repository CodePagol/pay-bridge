<?php

namespace PayBridge\Payment\Drivers;

class RocketDriver extends AbstractGatewayDriver
{
    protected function getBaseUrl(): string
    {
        return $this->isSandbox()
            ? 'https://ecomtest.dutchbanglabank.com/ecomws' // Test URL
            : 'https://ecom.dutchbanglabank.com/ecomws';    // Live URL
    }

    public function pay(array $data): array
    {
        try {
            $orderId = $data['transaction_id'] ?? uniqid('rkt_');

            $returnBase = $this->resolveUrl($this->config['callback_url'] ?? '/payment/rocket/callback');
            $returnSep  = str_contains($returnBase, '?') ? '&' : '?';

            // DBBL nexus gateway usually expects a SOAP or specific REST POST format. 
            // This is a modernized REST representation of the DBBL initiation process.
            $payload = [
                'merchantId' => $this->config['merchant_id'] ?? '',
                'amount' => $data['amount'],
                'currency' => $data['currency'] ?? 'BDT',
                'description' => $data['product_name'] ?? 'Order ' . $orderId,
                'clientIp' => $this->getClientIp(),
                'returnUrl' => $returnBase . $returnSep . 'order_id=' . urlencode((string) $orderId),
            ];

            // Some DBBL APIs require form URL encoded
            $response = $this->client->post($this->getBaseUrl() . '/createTransaction', [
                'form_params' => $payload
            ]);

            $responseStr = $response->getBody()->getContents();
            
            // DBBL often returns a plain string containing the Transaction ID (e.g., TRANSACTION_ID: 12345)
            // Or JSON depending on the exact version of the gateway they assigned
            $responseData = json_decode($responseStr, true);

            $checkoutUrl = null;
            $dbblTranId = null;

            if (is_array($responseData) && !empty($responseData['transactionId'])) {
                $dbblTranId = (string) $responseData['transactionId'];
                $checkoutUrl = $this->getBaseUrl() . '/paymentpage?trans_id=' . urlencode($dbblTranId);
            } elseif (preg_match('/TRANSACTION_ID\s*:\s*([^\r\n]+)/i', $responseStr, $matches)) {
                // Handle older plain text response format (safe for multiline responses)
                $dbblTranId = trim($matches[1]);
                if ($dbblTranId !== '') {
                    $checkoutUrl = str_replace('ecomws', 'ecomm2', $this->getBaseUrl()) . '/ClientHandler?trans_id=' . urlencode($dbblTranId);
                }
            }

            if ($checkoutUrl) {
                return $this->formatResponse(true, 'Payment initiated', $orderId, $checkoutUrl, ['dbbl_tran_id' => $dbblTranId], (float)$data['amount'], $data['currency'] ?? 'BDT');
            }

            return $this->formatResponse(false, 'Failed to get Rocket checkout URL', $orderId, null, ['raw' => $responseStr]);

        } catch (\Throwable $e) {
            $this->logError('Rocket Pay Error: ' . $e->getMessage());
            return $this->formatResponse(false, $e->getMessage());
        }
    }

    public function verify(array $data): array
    {
        try {
            $orderId = $data['order_id'] ?? ($data['transaction_id'] ?? null);
            // The DBBL gateway redirects back with trans_id
            $dbblTranId = $data['trans_id'] ?? ($data['transactionId'] ?? null);

            if (!$dbblTranId) {
                return $this->formatResponse(false, 'Missing DBBL transaction ID for verification');
            }

            $response = $this->client->post($this->getBaseUrl() . '/verifyTransaction', [
                'form_params' => [
                    'merchantId' => $this->config['merchant_id'] ?? '',
                    'transactionId' => $dbblTranId,
                    'clientIp' => $this->getClientIp()
                ]
            ]);

            $responseStr = $response->getBody()->getContents();
            $responseData = json_decode($responseStr, true);

            // Sometimes DBBL returns string result like "RESULT: OK"
            $statusOk = false;

            if (is_array($responseData) && isset($responseData['status']) && $responseData['status'] === 'ACCEPTED') {
                $statusOk = true;
            } elseif (strpos($responseStr, 'RESULT: OK') !== false) {
                $statusOk = true;
            }

            $resolvedOrderId = $orderId ?? (is_array($responseData) ? ($responseData['order_id'] ?? null) : null) ?? $dbblTranId;

            if ($statusOk) {
                $amount = 0.0;
                if (is_array($responseData) && isset($responseData['amount'])) {
                    $amount = (float) $responseData['amount'];
                } elseif (preg_match('/\bAMOUNT\s*:\s*([0-9,]+(?:\.[0-9]+)?)/i', $responseStr, $matches)) {
                    $amount = (float) str_replace(',', '', $matches[1]);
                }

                $currency = (is_array($responseData) && !empty($responseData['currency'])) ? (string) $responseData['currency'] : 'BDT';
                $rawPayload = is_array($responseData) ? $responseData : ['raw' => $responseStr];

                $this->fireSuccessEvent($resolvedOrderId, $rawPayload);
                return $this->formatResponse(true, 'Payment verified successfully', $resolvedOrderId, null, $rawPayload, $amount, $currency);
            }

            $this->fireFailedEvent($resolvedOrderId, ['raw' => $responseStr], 'Payment verification failed');
            return $this->formatResponse(false, 'Payment verification failed', $resolvedOrderId, null, ['raw' => $responseStr]);

        } catch (\Throwable $e) {
            $this->logError('Rocket Verify Error: ' . $e->getMessage());
            $this->fireFailedEvent($data['order_id'] ?? ($data['trans_id'] ?? null), [], $e->getMessage());
            return $this->formatResponse(false, $e->getMessage());
        }
    }

    public function refund(string $transactionId): array
    {
        return $this->formatResponse(false, 'Rocket/DBBL refund API generally restricted or requires manual processing.', $transactionId);
    }

    public function webhook(array $payload): array
    {
        // Verify server-to-server via DBBL/Rocket API instead of trusting raw webhook payload
        return $this->verify($payload);
    }
}
