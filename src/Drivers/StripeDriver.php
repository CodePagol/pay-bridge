<?php

namespace PayBridge\Payment\Drivers;

use PayBridge\Payment\Exceptions\PaymentException;

class StripeDriver extends AbstractGatewayDriver
{
    protected function getBaseUrl(): string
    {
        return 'https://api.stripe.com/v1';
    }

    protected function getHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . ($this->config['secret_key'] ?? ''),
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/x-www-form-urlencoded'
        ];
    }

    public function pay(array $data): array
    {
        try {
            $orderId = $data['transaction_id'] ?? uniqid('str_');
            
            $successBase = $this->resolveUrl($this->config['success_url'] ?? '/payment/stripe/success');
            $cancelBase  = $this->resolveUrl($this->config['cancel_url'] ?? '/payment/stripe/cancel');
            $successSep  = str_contains($successBase, '?') ? '&' : '?';
            $cancelSep   = str_contains($cancelBase, '?') ? '&' : '?';

            $payload = [
                'payment_method_types' => ['card'],
                'line_items' => [
                    [
                        'price_data' => [
                            'currency' => strtolower($data['currency'] ?? 'usd'),
                            'product_data' => [
                                'name' => $data['product_name'] ?? 'Payment for Order ' . $orderId,
                            ],
                            // Stripe expects amount in cents
                            'unit_amount' => (int) round(((float)$data['amount']) * 100),
                        ],
                        'quantity' => 1,
                    ],
                ],
                'mode' => 'payment',
                'success_url' => $successBase . $successSep . 'session_id={CHECKOUT_SESSION_ID}&order_id=' . urlencode((string) $orderId),
                'cancel_url' => $cancelBase . $cancelSep . 'order_id=' . urlencode((string) $orderId),
                'client_reference_id' => $orderId,
            ];

            // Only supply customer_email if provided, as Stripe API rejects null customer_email
            if (!empty($data['customer_email'])) {
                $payload['customer_email'] = $data['customer_email'];
            }

            // Stripe API v1 strictly requires application/x-www-form-urlencoded (form_params)
            $response = $this->client->post($this->getBaseUrl() . '/checkout/sessions', [
                'headers'     => $this->getHeaders(),
                'form_params' => $payload,
            ]);

            $responseData = $this->decodeJson($response->getBody()->getContents());

            if (!empty($responseData['url'])) {
                return $this->formatResponse(
                    true,
                    'Stripe checkout session created',
                    $orderId,
                    $responseData['url'],
                    $responseData,
                    (float) $data['amount'],
                    strtoupper($data['currency'] ?? 'USD')
                );
            }

            return $this->formatResponse(false, 'Failed to create Stripe checkout session', $orderId, null, $responseData);

        } catch (\Throwable $e) {
            $this->logError('Stripe Pay Error: ' . $e->getMessage());
            return $this->formatResponse(false, $e->getMessage());
        }
    }

    public function verify(array $data): array
    {
        try {
            if (!isset($data['session_id'])) {
                return $this->formatResponse(false, 'Missing Stripe session_id for verification');
            }

            $response = $this->client->get($this->getBaseUrl() . '/checkout/sessions/' . rawurlencode((string) $data['session_id']), [
                'headers' => $this->getHeaders()
            ]);

            $responseData = json_decode($response->getBody()->getContents(), true) ?? [];

            $orderId = $responseData['client_reference_id'] ?? ($data['order_id'] ?? null);

            if (isset($responseData['payment_status']) && $responseData['payment_status'] === 'paid') {
                $amount = isset($responseData['amount_total']) ? ((float) $responseData['amount_total'] / 100) : null;
                $currency = strtoupper($responseData['currency'] ?? 'USD');
                $this->fireSuccessEvent($orderId, $responseData);
                return $this->formatResponse(true, 'Payment verified successfully', $orderId, null, $responseData, $amount, $currency);
            }

            $this->fireFailedEvent($orderId, $responseData, 'Payment pending or failed according to Stripe');
            return $this->formatResponse(false, 'Payment pending or failed according to Stripe', $orderId, null, $responseData);

        } catch (\Throwable $e) {
            $this->logError('Stripe Verify Error: ' . $e->getMessage());
            $this->fireFailedEvent($data['order_id'] ?? null, [], $e->getMessage());
            return $this->formatResponse(false, $e->getMessage());
        }
    }

    public function refund(string $transactionId): array
    {
        try {
            $response = $this->client->post($this->getBaseUrl() . '/refunds', [
                'headers' => $this->getHeaders(),
                'form_params' => [
                    'payment_intent' => $transactionId 
                ]
            ]);

            $responseData = $this->decodeJson($response->getBody()->getContents());

            if (isset($responseData['status']) && $responseData['status'] === 'succeeded') {
                return $this->formatResponse(true, 'Refund successful', $transactionId, null, $responseData);
            }

            return $this->formatResponse(false, 'Refund failed', $transactionId, null, $responseData);

        } catch (\Throwable $e) {
            $this->logError('Stripe Refund Error: ' . $e->getMessage());
            return $this->formatResponse(false, $e->getMessage());
        }
    }

    /**
     * Verify Stripe-Signature header (t=...,v1=...) using HMAC-SHA256.
     */
    protected function verifyStripeSignature(string $rawBody, string $sigHeader, string $secret, int $tolerance = 300): bool
    {
        $timestamp = null;
        $v1Signatures = [];

        foreach (explode(',', $sigHeader) as $item) {
            $parts = explode('=', trim($item), 2);
            if (count($parts) !== 2) {
                continue;
            }
            [$key, $value] = $parts;
            if ($key === 't') {
                $timestamp = $value;
            } elseif ($key === 'v1' && $value !== '') {
                $v1Signatures[] = $value;
            }
        }

        if ($timestamp === null || !ctype_digit($timestamp) || empty($v1Signatures)) {
            return false;
        }

        if ($tolerance > 0 && abs(time() - (int) $timestamp) > $tolerance) {
            return false;
        }

        $expectedSig = hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret);

        foreach ($v1Signatures as $sig) {
            if (hash_equals($expectedSig, $sig)) {
                return true;
            }
        }

        return false;
    }

    public function webhook(array $payload): array
    {
        try {
            $webhookSecret = $this->config['webhook_secret'] ?? null;

            if (!empty($webhookSecret)) {
                $sigHeader = $this->getHeader('Stripe-Signature') ?? $this->getHeader('stripe-signature');
                if (empty($sigHeader)) {
                    $this->logWarning('Stripe Webhook Error: Missing Stripe-Signature header.');
                    return $this->formatResponse(false, 'Missing Stripe-Signature header', null, null, $payload);
                }

                $rawBody = $this->getRawBody();
                if ($rawBody === '') {
                    $this->logWarning('Stripe Webhook Error: Empty raw request body.');
                    return $this->formatResponse(false, 'Missing raw request body for Stripe signature verification', null, null, $payload);
                }

                $tolerance = (int) ($this->config['webhook_tolerance'] ?? 300);
                if (!$this->verifyStripeSignature($rawBody, $sigHeader, $webhookSecret, $tolerance)) {
                    $this->logWarning('Stripe Webhook Error: Invalid Stripe-Signature.');
                    return $this->formatResponse(false, 'Invalid Stripe webhook signature', null, null, $payload);
                }

                $decodedBody = json_decode($rawBody, true);
                $verifiedPayload = is_array($decodedBody) ? $decodedBody : $payload;

                if (($verifiedPayload['type'] ?? null) === 'checkout.session.completed') {
                    $session = $verifiedPayload['data']['object'] ?? [];
                    $orderId = $session['client_reference_id'] ?? null;

                    if (($session['payment_status'] ?? '') === 'paid') {
                        $amount = isset($session['amount_total']) ? ((float) $session['amount_total'] / 100) : null;
                        $currency = strtoupper($session['currency'] ?? 'USD');
                        $this->fireSuccessEvent($orderId, $verifiedPayload);
                        return $this->formatResponse(true, 'Webhook processed successfully', $orderId, null, $verifiedPayload, $amount, $currency);
                    }

                    $this->fireFailedEvent($orderId, $verifiedPayload, 'Stripe checkout session not paid');
                    return $this->formatResponse(false, 'Stripe checkout session not paid', $orderId, null, $verifiedPayload);
                }

                return $this->formatResponse(false, 'Unhandled webhook event type', null, null, $verifiedPayload);
            }

            // If webhook_secret is not configured, never trust the raw payload:
            // confirm directly against Stripe's API if a session ID and secret_key are available.
            if (
                ($payload['type'] ?? null) === 'checkout.session.completed'
                && !empty($payload['data']['object']['id'])
                && !empty($this->config['secret_key'])
            ) {
                $this->logWarning('Stripe Webhook Warning: webhook_secret is not configured; falling back to server-to-server Stripe API verification.');
                return $this->verify(['session_id' => $payload['data']['object']['id']]);
            }

            $this->logCritical('Stripe Webhook Error: webhook_secret is not configured. Webhook rejected for security.');
            return $this->formatResponse(false, 'Stripe webhook_secret is not configured', null, null, $payload);

        } catch (\Throwable $e) {
            $this->logError('Stripe Webhook Error: ' . $e->getMessage());
            return $this->formatResponse(false, $e->getMessage());
        }
    }
}
