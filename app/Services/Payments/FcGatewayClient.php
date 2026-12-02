<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentGatewayException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FcGatewayClient
{
    public function isConfigured(): bool
    {
        return (bool) config('services.fcgateway.enabled', true)
            && $this->baseUrl() !== ''
            && $this->apiKey() !== '';
    }

    public function isWebhookSecretConfigured(): bool
    {
        return $this->secretKey() !== '';
    }

    public function baseUrl(): string
    {
        $raw = rtrim(trim((string) config('services.fcgateway.base_url', 'https://pay.fcs.my.id')), '/');
        if ($raw === '') {
            return '';
        }

        // Bersihkan otomatis jika pengguna tidak sengaja menempelkan path dokumentasi/endpoint lengkap
        $parsed = parse_url($raw);
        if (is_array($parsed) && ! empty($parsed['scheme']) && ! empty($parsed['host'])) {
            $path = (string) ($parsed['path'] ?? '');
            if (preg_match('#^/(api|fc|gateway)(/|$)#i', $path) === 1) {
                $clean = $parsed['scheme'].'://'.$parsed['host'];
                if (! empty($parsed['port'])) {
                    $clean .= ':'.$parsed['port'];
                }

                return $clean;
            }
        }

        return $raw;
    }

    public function apiKey(): string
    {
        return trim((string) config('services.fcgateway.api_key', ''));
    }

    public function secretKey(): string
    {
        return trim((string) config('services.fcgateway.secret_key', ''));
    }

    public function upstreamGateway(): string
    {
        $gateway = strtoupper(trim((string) config('services.fcgateway.gateway', 'MIDTRANS')));

        return in_array($gateway, ['MIDTRANS', 'XENDIT'], true) ? $gateway : 'MIDTRANS';
    }

    public function paymentMethod(): string
    {
        $method = strtoupper(trim((string) config('services.fcgateway.payment_method', 'QRIS')));

        return $method !== '' ? $method : 'QRIS';
    }

    public function timeout(): int
    {
        return max(5, (int) config('services.fcgateway.timeout', 15));
    }

    public function webhookEndpointUrl(): string
    {
        $configuredCallback = trim((string) config('services.fcgateway.callback_url', ''));
        if (
            $configuredCallback !== ''
            && filter_var($configuredCallback, FILTER_VALIDATE_URL) !== false
            && ! str_contains(strtolower($configuredCallback), 'xxxx.')
            && ! str_contains(strtolower($configuredCallback), 'example.com')
        ) {
            return $configuredCallback;
        }

        return route('webhooks.fcgateway');
    }

    /**
     * Base domain kustom SideOrder untuk ditempel di field "Custom Payment Link Base Domain" portal FCGateway.
     */
    public function customPaymentBaseDomain(): string
    {
        $configured = rtrim(trim((string) config('services.fcgateway.custom_domain', '')), '/');
        if ($configured !== '' && filter_var($configured, FILTER_VALIDATE_URL) !== false) {
            return $configured;
        }

        $appUrl = rtrim(trim((string) config('app.url', '')), '/');
        if ($appUrl !== '' && filter_var($appUrl, FILTER_VALIDATE_URL) !== false) {
            return $appUrl;
        }

        return rtrim(url('/'), '/');
    }

    /**
     * Return URL (Redirect Pembayaran Sukses) untuk portal FCGateway.
     */
    public function returnUrl(): string
    {
        return route('checkout.success');
    }

    /**
     * Cancel URL (Redirect Pembayaran Batal/Gagal) untuk portal FCGateway.
     */
    public function cancelUrl(): string
    {
        return route('checkout.cancel');
    }

    public function isWebhookPubliclyReachable(): bool
    {
        $url = $this->webhookEndpointUrl();
        $parsed = parse_url($url);
        if (! is_array($parsed)) {
            return false;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));

        if ($scheme !== 'https' || $host === '') {
            return false;
        }

        if (
            in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.localhost')
            || str_contains($host, 'xxxx.')
        ) {
            return false;
        }

        return true;
    }

    /**
     * Verifikasi signature webhook HMAC-SHA256 sesuai standar FCGateway (header X-FC-Signature).
     */
    public function verifyWebhookSignature(string $rawPayload, string $incomingSignature): bool
    {
        $secret = $this->secretKey();
        $signature = trim($incomingSignature);

        if ($secret === '' || $signature === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $rawPayload, $secret);

        return hash_equals($expected, $signature);
    }

    /**
     * Inisiasi tagihan pembayaran FCGateway & Midtrans (Snap & Multi-Channel).
     * Endpoint: POST /api/v1/fc/payments/create
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     data: array<string, mixed>,
     *     raw: array<string, mixed>
     * }
     *
     * @throws PaymentGatewayException
     */
    public function createPayment(array $payload): array
    {
        if (! $this->isConfigured()) {
            throw new PaymentGatewayException(
                'Payment gateway FCGateway Midtrans belum dikonfigurasi. Lengkapi FCGATEWAY_API_KEY di file .env.',
                503
            );
        }

        $endpoint = $this->baseUrl().'/api/v1/fc/payments/create';

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->connectTimeout(min(4, $this->timeout()))
                ->timeout($this->timeout())
                ->withHeaders([
                    'X-Api-Key' => $this->apiKey(),
                ])
                ->post($endpoint, $payload);
        } catch (ConnectionException $e) {
            Log::error('FCGateway createPayment connection error', [
                'endpoint' => $endpoint,
                'order_id' => $payload['order_id'] ?? null,
                'error' => $e->getMessage(),
            ]);

            throw new PaymentGatewayException(
                'Gagal terhubung ke server pembayaran FCGateway Midtrans. Silakan coba lagi atau pilih pembayaran Tunai di Kasir.',
                503,
                $e
            );
        }

        $decoded = $response->json();
        $body = is_array($decoded) ? $decoded : [];

        if (! $response->successful()) {
            $gatewayMessage = isset($body['message']) && is_string($body['message']) && trim($body['message']) !== ''
                ? trim($body['message'])
                : "HTTP {$response->status()}";

            Log::warning('FCGateway createPayment rejected', [
                'endpoint' => $endpoint,
                'status' => $response->status(),
                'order_id' => $payload['order_id'] ?? null,
                'amount' => $payload['amount'] ?? null,
                'message' => $gatewayMessage,
                'errors' => $body['errors'] ?? null,
            ]);

            $errorsText = isset($body['errors']) ? json_encode($body['errors']) : '';
            $isMinAmountError = str_contains(strtolower($gatewayMessage), 'validation.min')
                || (is_string($errorsText) && str_contains(strtolower($errorsText), 'validation.min'))
                || (isset($payload['amount']) && is_numeric($payload['amount']) && (float) $payload['amount'] < 1000 && $response->status() === 422);

            if ($isMinAmountError) {
                throw new PaymentGatewayException(
                    'Nominal pembayaran QRIS di bawah batas minimal FCGateway (minimal Rp 1.000). Silakan tambah menu atau pilih bayar Tunai di Kasir.',
                    422
                );
            }

            throw new PaymentGatewayException(
                "FCGateway Midtrans menolak pembuatan tagihan ({$gatewayMessage}). Silakan coba lagi atau bayar Tunai di Kasir.",
                502
            );
        }

        $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : null;
        $referenceId = is_array($data) && isset($data['reference_id']) && is_scalar($data['reference_id'])
            ? trim((string) $data['reference_id'])
            : '';
        $paymentUrl = is_array($data) && isset($data['payment_url']) && is_string($data['payment_url'])
            ? trim($data['payment_url'])
            : '';
        if ($paymentUrl === '' && is_array($data) && isset($data['upstream_payment_url']) && is_string($data['upstream_payment_url'])) {
            $paymentUrl = trim($data['upstream_payment_url']);
        }

        if ($data === null || $referenceId === '' || $paymentUrl === '') {
            Log::error('FCGateway createPayment malformed response', [
                'endpoint' => $endpoint,
                'order_id' => $payload['order_id'] ?? null,
                'body_keys' => array_keys($body),
            ]);

            throw new PaymentGatewayException(
                'Respons dari FCGateway Midtrans tidak lengkap (reference_id / payment_url tidak ditemukan).',
                502
            );
        }

        return [
            'data' => $data,
            'raw' => $body,
        ];
    }

    /**
     * Cek status tagihan realtime berdasarkan reference_id, merchant_order_id, atau short_code.
     * Endpoint: GET /api/v1/fc/payments/{referenceId}/status
     *
     * @return array<string, mixed>
     *
     * @throws PaymentGatewayException
     */
    public function getPaymentStatus(string $referenceIdOrOrderId): array
    {
        if (! $this->isConfigured()) {
            throw new PaymentGatewayException(
                'Payment gateway FCGateway Midtrans belum dikonfigurasi.',
                503
            );
        }

        $trimmedId = trim($referenceIdOrOrderId);
        if ($trimmedId === '') {
            throw new PaymentGatewayException('Referensi transaksi FCGateway tidak valid.', 422);
        }

        $endpoint = $this->baseUrl().'/api/v1/fc/payments/'.rawurlencode($trimmedId).'/status';

        try {
            $response = Http::acceptJson()
                ->connectTimeout(min(4, $this->timeout()))
                ->timeout($this->timeout())
                ->withHeaders([
                    'X-Api-Key' => $this->apiKey(),
                ])
                ->get($endpoint);
        } catch (ConnectionException $e) {
            Log::warning('FCGateway getPaymentStatus connection error', [
                'endpoint' => $endpoint,
                'lookup_id' => $trimmedId,
                'error' => $e->getMessage(),
            ]);

            throw new PaymentGatewayException(
                'Tidak dapat memverifikasi status pembayaran ke server FCGateway Midtrans.',
                503,
                $e
            );
        }

        $decoded = $response->json();
        $body = is_array($decoded) ? $decoded : [];

        if (! $response->successful()) {
            $gatewayMessage = isset($body['message']) && is_string($body['message']) && trim($body['message']) !== ''
                ? trim($body['message'])
                : "HTTP {$response->status()}";

            throw new PaymentGatewayException(
                "Gagal mengambil status transaksi dari FCGateway Midtrans ({$gatewayMessage}).",
                $response->status() === 404 ? 404 : 502
            );
        }

        $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : null;
        if ($data === null || ! isset($data['status']) || ! is_string($data['status'])) {
            throw new PaymentGatewayException(
                'Format respons status transaksi FCGateway Midtrans tidak valid.',
                502
            );
        }

        return $data;
    }

    /**
     * Cek status beberapa tagihan FCGateway secara paralel (concurrent HTTP pool)
     * agar sinkronisasi otomatis di Kasir/Admin tetap ringan dan cepat.
     *
     * @param  array<int|string, string>  $lookupMap  Pemetaan [key => referenceIdOrOrderId]
     * @return array<int|string, array{
     *     ok: bool,
     *     http_status: int,
     *     data: array<string, mixed>|null,
     *     error: string|null
     * }>
     */
    public function getPaymentStatusesBatch(array $lookupMap, ?int $timeoutSeconds = null): array
    {
        if (! $this->isConfigured() || $lookupMap === []) {
            return [];
        }

        $cleanMap = [];
        foreach ($lookupMap as $key => $lookupId) {
            $trimmed = trim((string) $lookupId);
            if ($trimmed !== '') {
                $cleanMap[$key] = $trimmed;
            }
        }

        if ($cleanMap === []) {
            return [];
        }

        $effectiveTimeout = $timeoutSeconds !== null
            ? max(3, min($timeoutSeconds, $this->timeout()))
            : min(6, $this->timeout());

        $baseUrl = $this->baseUrl();
        $apiKey = $this->apiKey();

        $responses = Http::pool(function (Pool $pool) use ($cleanMap, $baseUrl, $apiKey, $effectiveTimeout): void {
            foreach ($cleanMap as $key => $lookupId) {
                $endpoint = $baseUrl.'/api/v1/fc/payments/'.rawurlencode($lookupId).'/status';
                $pool->as((string) $key)
                    ->acceptJson()
                    ->connectTimeout(min(3, $effectiveTimeout))
                    ->timeout($effectiveTimeout)
                    ->withHeaders([
                        'X-Api-Key' => $apiKey,
                    ])
                    ->get($endpoint);
            }
        });

        $results = [];

        foreach ($cleanMap as $key => $lookupId) {
            $poolResponse = $responses[(string) $key] ?? null;

            if ($poolResponse instanceof \Throwable) {
                $results[$key] = [
                    'ok' => false,
                    'http_status' => 503,
                    'data' => null,
                    'error' => $poolResponse->getMessage(),
                ];

                continue;
            }

            if (! $poolResponse instanceof Response) {
                $results[$key] = [
                    'ok' => false,
                    'http_status' => 502,
                    'data' => null,
                    'error' => 'Respons pool FCGateway tidak valid.',
                ];

                continue;
            }

            $decoded = $poolResponse->json();
            $body = is_array($decoded) ? $decoded : [];

            if (! $poolResponse->successful()) {
                $gatewayMessage = isset($body['message']) && is_string($body['message']) && trim($body['message']) !== ''
                    ? trim($body['message'])
                    : "HTTP {$poolResponse->status()}";

                $results[$key] = [
                    'ok' => false,
                    'http_status' => $poolResponse->status(),
                    'data' => null,
                    'error' => $gatewayMessage,
                ];

                continue;
            }

            $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : null;
            if ($data === null || ! isset($data['status']) || ! is_string($data['status'])) {
                $results[$key] = [
                    'ok' => false,
                    'http_status' => 502,
                    'data' => null,
                    'error' => 'Format respons status transaksi FCGateway Midtrans tidak valid.',
                ];

                continue;
            }

            $results[$key] = [
                'ok' => true,
                'http_status' => $poolResponse->status(),
                'data' => $data,
                'error' => null,
            ];
        }

        return $results;
    }

    /**
     * Batalkan transaksi Midtrans yang masih berstatus pending (best-effort).
     * Endpoint: POST /api/v1/fc/midtrans/cancel/{orderId}
     */
    public function cancelMidtransTransaction(string $orderId): bool
    {
        $trimmedOrderId = trim($orderId);
        if (! $this->isConfigured() || $trimmedOrderId === '' || $this->upstreamGateway() !== 'MIDTRANS') {
            return false;
        }

        $endpoint = $this->baseUrl().'/api/v1/fc/midtrans/cancel/'.rawurlencode($trimmedOrderId);

        try {
            $response = Http::acceptJson()
                ->connectTimeout(3)
                ->timeout(min(8, $this->timeout()))
                ->withHeaders([
                    'X-Api-Key' => $this->apiKey(),
                ])
                ->post($endpoint);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::debug('FCGateway cancelMidtransTransaction skipped', [
                'order_id' => $trimmedOrderId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
