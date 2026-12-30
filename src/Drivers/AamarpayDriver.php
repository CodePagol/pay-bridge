<?php

namespace PayBridge\Payment\Drivers;

class AamarpayDriver extends AbstractGatewayDriver
{
    protected function getBaseUrl(): string
    {
        return $this->isSandbox()
            ? 'https://sandbox.aamarpay.com'
            : 'https://secure.aamarpay.com';
    }

    public function pay(array $data): array
    {
        try {
            $orderId = $data['transaction_id'] ?? uniqid('aamar_');

            $payload = [
                'store_id' => $this->config['store_id'] ?? '',
                'signature_key' => $this->config['signature_key'] ?? '',
                'tran_id' => $orderId,
                'amount' => $data['amount'],
                'currency' => $data['currency'] ?? 'BDT',
                'desc' => $data['product_name'] ?? 'Payment for Order ' . $orderId,
                'cus_name' => $data['customer_name'] ?? 'Customer Name',
                'cus_email' => $data['customer_email'] ?? 'customer@example.com',
                'cus_add1' => $data['customer_address'] ?? 'Customer Address',
                'cus_add2' => 'N/A',
                'cus_city' => $data['customer_city'] ?? 'Dhaka',
                'cus_state' => $data['customer_state'] ?? 'Dhaka',
                'cus_postcode' => $data['customer_post_code'] ?? '1212',
                'cus_country' => $data['customer_country'] ?? 'Bangladesh',
                'cus_phone' => $data['customer_phone'] ?? '01711111111',
                'type' => 'json',
                'success_url' => $this->resolveUrl($this->config['success_url'] ?? '/payment/aamarpay/success'),
                'fail_url' => $this->resolveUrl($this->config['fail_url'] ?? '/payment/aamarpay/fail'),
                'cancel_url' => $this->resolveUrl($this->config['cancel_url'] ?? '/payment/aamarpay/cancel'),
            ];

            // Aamarpay uses JSON format for its modern API request
            $response = $this->client->post($this->getBaseUrl() . '/jsonpost.php', [
                'json' => $payload
            ]);

            $responseData = $this->decodeJson($response->getBody()->getContents());

            if (!empty($responseData['payment_url']) && (!isset($responseData['result']) || $responseData['result'] === 'true' || $responseData['result'] === true)) {
                return $this->formatResponse(true, 'Payment initiated', $orderId, $responseData['payment_url'], $responseData);
            }

            return $this->formatResponse(false, 'Failed to get Aamarpay checkout URL', $orderId, null, $responseData);

        } catch (\Throwable $e) {
            $this->logError('AamarPay Pay Error: ' . $e->getMessage());
            return $this->formatResponse(false, $e->getMessage());
        }
    }

    public function verify(array $data): array
    {
        try {
            // Aamarpay typically posts 'pay_status' and 'mer_txnid' to the success URL
            $orderId = $data['mer_txnid'] ?? ($data['tran_id'] ?? null);

            if (!$orderId) {
                return $this->formatResponse(false, 'Missing transaction ID for verification');
            }

            $response = $this->client->post($this->getBaseUrl() . '/api/v1/trxcheck/request.php', [
                'form_params' => [
                    'request_id' => $orderId,
                    'store_id' => $this->config['store_id'] ?? '',
                    'signature_key' => $this->config['signature_key'] ?? '',
                    'type' => 'json'
                ]
            ]);

            $responseData = $this->decodeJson($response->getBody()->getContents());

            if (isset($responseData['pay_status']) && strtolower((string) $responseData['pay_status']) === 'successful') {
                $amount = (float) ($responseData['amount'] ?? $responseData['amount_original'] ?? 0);
                $currency = $responseData['currency'] ?? 'BDT';
                $this->fireSuccessEvent($orderId, $responseData);
                return $this->formatResponse(true, 'Payment verified successfully', $orderId, null, $responseData, $amount, $currency);
            }

            $this->fireFailedEvent($orderId, $responseData, 'Payment verification failed');
            return $this->formatResponse(false, 'Payment verification failed', $orderId, null, $responseData);

        } catch (\Throwable $e) {
            $this->logError('AamarPay Verify Error: ' . $e->getMessage());
            $this->fireFailedEvent($data['mer_txnid'] ?? ($data['tran_id'] ?? null), [], $e->getMessage());
            return $this->formatResponse(false, $e->getMessage());
        }
    }

    public function refund(string $transactionId): array
    {
        // Aamarpay refund usually requires talking to your account manager or a separate locked API
        return $this->formatResponse(false, 'Aamarpay refund API requires special merchant confirmation', $transactionId);
    }

    public function webhook(array $payload): array
    {
        // Verify server-to-server via AamarPay API instead of trusting raw webhook payload
        return $this->verify($payload);
    }
}
