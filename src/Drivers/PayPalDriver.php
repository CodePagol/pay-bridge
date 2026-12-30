<?php

namespace PayBridge\Payment\Drivers;

class PayPalDriver extends AbstractGatewayDriver
{
    protected function getBaseUrl(): string
    {
        return $this->isSandbox()
            ? 'https://api-m.sandbox.paypal.com'
            : 'https://api-m.paypal.com';
    }

    /**
     * Generate OAuth2 Access Token
     */
    protected function getAccessToken(): string
    {
        $response = $this->client->post($this->getBaseUrl() . '/v1/oauth2/token', [
            'auth' => [$this->config['client_id'] ?? '', $this->config['secret'] ?? ''],
            'form_params' => [
                'grant_type' => 'client_credentials'
            ]
        ]);

        $data = $this->decodeJson($response->getBody()->getContents());

        if (isset($data['access_token'])) {
            return $data['access_token'];
        }

        throw new \PayBridge\Payment\Exceptions\PaymentException('Failed to get PayPal access token.');
    }

    public function pay(array $data): array
    {
        try {
            $token = $this->getAccessToken();
            $orderId = $data['transaction_id'] ?? uniqid('pp_');
            $currency = strtoupper($data['currency'] ?? 'USD');
            $amount = (float)$data['amount'];

            $payload = [
                'intent' => 'CAPTURE',
                'purchase_units' => [
                    [
                        'reference_id' => $orderId,
                        'amount' => [
                            'currency_code' => $currency,
                            'value' => number_format($amount, 2, '.', '')
                        ],
                        'description' => $data['product_name'] ?? 'Order ' . $orderId
                    ]
                ],
                'application_context' => [
                    'return_url' => $this->resolveUrl($this->config['success_url'] ?? '/payment/paypal/success'),
                    'cancel_url' => $this->resolveUrl($this->config['cancel_url'] ?? '/payment/paypal/cancel'),
                    'user_action' => 'PAY_NOW'
                ]
            ];

            $response = $this->client->post($this->getBaseUrl() . '/v2/checkout/orders', [
                'headers' => [
                    'Authorization' => "Bearer {$token}",
                    'Content-Type' => 'application/json'
                ],
                'json' => $payload
            ]);

            $responseData = $this->decodeJson($response->getBody()->getContents());

            // Find the approval URL
            $checkoutUrl = null;
            if (isset($responseData['links'])) {
                foreach ($responseData['links'] as $link) {
                    if ($link['rel'] === 'approve') {
                        $checkoutUrl = $link['href'];
                        break;
                    }
                }
            }

            if ($checkoutUrl) {
                return $this->formatResponse(true, 'Payment initiated', $responseData['id'], $checkoutUrl, $responseData, $amount, $currency);
            }

            return $this->formatResponse(false, 'Failed to get PayPal checkout URL', $orderId, null, $responseData);

        } catch (\Throwable $e) {
            $this->logError('PayPal Pay Error: ' . $e->getMessage());
            return $this->formatResponse(false, $e->getMessage());
        }
    }

    public function verify(array $data): array
    {
        try {
            // PayPal redirects with 'token' which is the order ID in their system
            $paypalOrderId = $data['token'] ?? null;

            if (!$paypalOrderId) {
                return $this->formatResponse(false, 'Missing PayPal token (order id) for verification');
            }

            $token = $this->getAccessToken();

            // Capture the payment (PayPal Orders v2 expects an empty JSON object body with application/json)
            $response = $this->client->post($this->getBaseUrl() . '/v2/checkout/orders/' . rawurlencode((string) $paypalOrderId) . '/capture', [
                'headers' => [
                    'Authorization' => "Bearer {$token}",
                    'Content-Type' => 'application/json',
                    'Prefer' => 'return=representation',
                ],
                'body' => '{}',
            ]);

            $responseData = $this->decodeJson($response->getBody()->getContents());

            if (isset($responseData['status']) && $responseData['status'] === 'COMPLETED') {
                $customTransactionId = $responseData['purchase_units'][0]['reference_id'] ?? $paypalOrderId;
                $captureAmount = $responseData['purchase_units'][0]['payments']['captures'][0]['amount'] ?? [];
                $amount = (float) ($captureAmount['value'] ?? 0);
                $currency = $captureAmount['currency_code'] ?? 'USD';
                $this->fireSuccessEvent($customTransactionId, $responseData);
                return $this->formatResponse(true, 'Payment verified successfully', $customTransactionId, null, $responseData, $amount, $currency);
            }

            $this->fireFailedEvent($paypalOrderId, $responseData, 'Payment verification failed');
            return $this->formatResponse(false, 'Payment verification failed', $paypalOrderId, null, $responseData);

        } catch (\Throwable $e) {
            $this->logError('PayPal Verify Error: ' . $e->getMessage());
            $this->fireFailedEvent($data['token'] ?? null, [], $e->getMessage());
            return $this->formatResponse(false, $e->getMessage());
        }
    }

    public function refund(string $transactionId): array
    {
        try {
            $token = $this->getAccessToken();
            
            // To refund, PayPal needs the Capture ID, not exactly the Order ID.
            // Ensure $transactionId passed here is the capture ID.
            $response = $this->client->post($this->getBaseUrl() . '/v2/payments/captures/' . rawurlencode($transactionId) . '/refund', [
                'headers' => [
                    'Authorization' => "Bearer {$token}",
                    'Content-Type' => 'application/json'
                ],
                'body' => '{}',
            ]);

            $responseData = $this->decodeJson($response->getBody()->getContents());

            if (isset($responseData['status']) && $responseData['status'] === 'COMPLETED') {
                return $this->formatResponse(true, 'Refund successful', $transactionId, null, $responseData);
            }

            return $this->formatResponse(false, 'Refund failed', $transactionId, null, $responseData);

        } catch (\Throwable $e) {
            $this->logError('PayPal Refund Error: ' . $e->getMessage());
            return $this->formatResponse(false, $e->getMessage());
        }
    }

    public function webhook(array $payload): array
    {
        try {
            // Fail-closed: PayPal webhook_id is required for server-side signature verification
            $webhookId = $this->config['webhook_id'] ?? null;
            if (empty($webhookId)) {
                $this->logCritical('PayPal Webhook Error: webhook_id is not configured. Webhook rejected for security.');
                return $this->formatResponse(false, 'PayPal webhook_id is not configured.', null, null, $payload);
            }

            $transmissionId   = $this->getHeader('PAYPAL-TRANSMISSION-ID') ?? $this->getHeader('paypal-transmission-id');
            $transmissionTime = $this->getHeader('PAYPAL-TRANSMISSION-TIME') ?? $this->getHeader('paypal-transmission-time');
            $certUrl          = $this->getHeader('PAYPAL-CERT-URL') ?? $this->getHeader('paypal-cert-url');
            $authAlgo         = $this->getHeader('PAYPAL-AUTH-ALGO') ?? $this->getHeader('paypal-auth-algo');
            $transmissionSig  = $this->getHeader('PAYPAL-TRANSMISSION-SIG') ?? $this->getHeader('paypal-transmission-sig');

            if (
                empty($transmissionId)
                || empty($transmissionTime)
                || empty($certUrl)
                || empty($authAlgo)
                || empty($transmissionSig)
            ) {
                $this->logWarning('PayPal Webhook Error: Missing required PayPal signature headers.');
                return $this->formatResponse(false, 'Missing PayPal webhook signature headers', null, null, $payload);
            }

            $rawBody = $this->getRawBody();
            $decodedBody = !empty($rawBody) ? json_decode($rawBody, true) : null;
            $webhookEvent = is_array($decodedBody) ? $decodedBody : $payload;

            $token = $this->getAccessToken();

            $verifyResponse = $this->client->post($this->getBaseUrl() . '/v1/notifications/verify-webhook-signature', [
                'headers' => [
                    'Authorization' => "Bearer {$token}",
                    'Content-Type'  => 'application/json',
                ],
                'json' => [
                    'auth_algo'         => $authAlgo,
                    'cert_url'          => $certUrl,
                    'transmission_id'   => $transmissionId,
                    'transmission_sig'  => $transmissionSig,
                    'transmission_time' => $transmissionTime,
                    'webhook_id'        => $webhookId,
                    'webhook_event'     => $webhookEvent,
                ],
            ]);

            $verifyData = json_decode($verifyResponse->getBody()->getContents(), true) ?? [];

            if (($verifyData['verification_status'] ?? '') !== 'SUCCESS') {
                $this->logWarning('PayPal Webhook Error: Signature verification failed.');
                return $this->formatResponse(false, 'Invalid PayPal webhook signature', null, null, $payload);
            }

            $resource = $webhookEvent['resource'] ?? [];
            $orderId = $resource['supplementary_data']['related_ids']['order_id'] ?? ($resource['id'] ?? null);

            if (($webhookEvent['event_type'] ?? null) === 'PAYMENT.CAPTURE.COMPLETED') {
                $amount = isset($resource['amount']['value']) ? (float) $resource['amount']['value'] : 0.0;
                $currency = $resource['amount']['currency_code'] ?? 'USD';

                $this->fireSuccessEvent($orderId, $webhookEvent);
                return $this->formatResponse(true, 'Webhook processed successfully', $orderId, null, $webhookEvent, $amount, $currency);
            }

            $this->fireFailedEvent($orderId, $webhookEvent, 'Unhandled or non-success webhook event type');
            return $this->formatResponse(false, 'Unhandled or non-success webhook event type', $orderId, null, $webhookEvent);

        } catch (\Throwable $e) {
            $this->logError('PayPal Webhook Error: ' . $e->getMessage());
            return $this->formatResponse(false, $e->getMessage());
        }
    }
}
