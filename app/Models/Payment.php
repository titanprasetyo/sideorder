<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $order_id
 * @property string $payment_reference
 * @property string $gateway
 * @property string $method
 * @property string|null $channel
 * @property string $type
 * @property string $amount
 * @property string $settled_amount
 * @property string|null $cash_received
 * @property string|null $change_amount
 * @property string $fee_amount
 * @property string $status
 * @property string|null $external_id
 * @property string|null $gateway_transaction_id
 * @property string|null $checkout_url
 * @property string|null $qr_string
 * @property array<string, mixed>|null $request_payload
 * @property array<string, mixed>|null $response_payload
 * @property array<string, mixed>|null $webhook_payload
 * @property Carbon|null $paid_at
 * @property Carbon|null $expired_at
 * @property int|null $confirmed_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Order $order
 * @property-read User|null $confirmedByUser
 */
class Payment extends Model
{
    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    protected $fillable = [
        'order_id',
        'payment_reference',
        'gateway',
        'method',
        'channel',
        'type',
        'amount',
        'settled_amount',
        'cash_received',
        'change_amount',
        'fee_amount',
        'status',
        'external_id',
        'gateway_transaction_id',
        'checkout_url',
        'qr_string',
        'request_payload',
        'response_payload',
        'webhook_payload',
        'paid_at',
        'expired_at',
        'confirmed_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'settled_amount' => 'decimal:2',
            'cash_received' => 'decimal:2',
            'change_amount' => 'decimal:2',
            'fee_amount' => 'decimal:2',
            'request_payload' => 'array',
            'response_payload' => 'array',
            'webhook_payload' => 'array',
            'paid_at' => 'datetime',
            'expired_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function confirmedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function resolveGatewayLabel(): string
    {
        return match ($this->gateway) {
            'manual' => 'Kasir POS',
            'fcgateway' => 'FCGateway Midtrans',
            default => 'Pembayaran Digital',
        };
    }

    public function resolveChannelLabel(): string
    {
        $channel = strtoupper((string) ($this->channel ?? ''));

        if ($channel !== '') {
            return match ($channel) {
                'QRIS' => 'QRIS',
                'VIRTUAL_ACCOUNT', 'BANK_TRANSFER' => 'Transfer Bank',
                'EWALLET' => 'QRIS',
                'EDC_DEBIT', 'DEBIT' => 'Kartu Debit (EDC)',
                'CASH' => 'Tunai (Cash)',
                default => $channel,
            };
        }

        return match ($this->method) {
            'qris' => 'QRIS',
            'transfer' => 'Transfer Bank',
            'debit' => 'Kartu Debit',
            default => 'Tunai',
        };
    }

    /**
     * Ambil payload nested `data` dari respons gateway jika tersedia.
     *
     * @return array<string, mixed>
     */
    public function gatewayResponseData(): array
    {
        $raw = is_array($this->response_payload) ? $this->response_payload : [];

        return isset($raw['data']) && is_array($raw['data']) ? $raw['data'] : $raw;
    }

    /**
     * Cek apakah sebuah URL menunjuk ke rute shortlink SideOrder sendiri (/p/{short_code})
     * agar tidak terjadi loop iframe / tombol fallback layar penuh.
     */
    private function isSelfShortLinkUrl(string $url): bool
    {
        $parsedTarget = parse_url($url);
        if (! is_array($parsedTarget) || empty($parsedTarget['host'])) {
            return false;
        }

        $targetHost = strtolower((string) $parsedTarget['host']);
        $targetPath = (string) ($parsedTarget['path'] ?? '');
        if (preg_match('#^/p/[A-Za-z0-9_-]{4,64}/?$#', $targetPath) !== 1) {
            return false;
        }

        $ownHosts = [];
        foreach ([config('app.url'), config('services.fcgateway.custom_domain'), url('/')] as $base) {
            if (is_string($base) && trim($base) !== '') {
                $host = parse_url(trim($base), PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    $ownHosts[] = strtolower($host);
                }
            }
        }

        return in_array($targetHost, array_unique($ownHosts), true);
    }

    /**
     * URL terbaik untuk disematkan langsung di dalam panel pembayaran in-app SideOrder.
     * Memprioritaskan `upstream_payment_url` (Midtrans Snap v4) lalu fallback ke `checkout_url` eksternal.
     */
    public function resolveEmbedUrl(): ?string
    {
        $data = $this->gatewayResponseData();
        $candidates = [
            $data['upstream_payment_url'] ?? null,
            $data['snap_url'] ?? null,
            $this->checkout_url,
            $data['payment_url'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                $trimmed = trim($candidate);
                if (! $this->isSelfShortLinkUrl($trimmed)) {
                    return $trimmed;
                }
            }
        }

        return null;
    }

    /**
     * URL fallback layar penuh (tab baru) — tidak pernah mengarah kembali ke rute `/p/{short_code}` milik SideOrder sendiri.
     */
    public function resolveExternalFallbackUrl(): ?string
    {
        $data = $this->gatewayResponseData();
        $candidates = [
            $this->checkout_url,
            $data['payment_url'] ?? null,
            $data['upstream_payment_url'] ?? null,
            $data['snap_url'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                $trimmed = trim($candidate);
                if (! $this->isSelfShortLinkUrl($trimmed)) {
                    return $trimmed;
                }
            }
        }

        return null;
    }

    /**
     * Ambil string EMVCo QRIS mentah jika gateway menyediakannya (untuk Native QRIS Canvas).
     */
    public function resolveQrString(): ?string
    {
        $data = $this->gatewayResponseData();
        $candidates = [
            $this->qr_string,
            $data['qr_string'] ?? null,
            $data['dynamic_qris'] ?? null,
            $data['qris_string'] ?? null,
            $data['qris_data'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /**
     * Ambil URL gambar QR langsung jika tersedia pada respons gateway (mis. Core API actions / QRIS Mandiri).
     */
    public function resolveQrImageUrl(): ?string
    {
        $data = $this->gatewayResponseData();
        $candidates = [
            $data['qr_image_url'] ?? null,
            $data['qr_url'] ?? null,
            $data['qris_url'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        if (isset($data['actions']) && is_array($data['actions'])) {
            foreach ($data['actions'] as $action) {
                if (
                    is_array($action)
                    && isset($action['name'], $action['url'])
                    && is_string($action['name'])
                    && is_string($action['url'])
                    && str_contains(strtolower($action['name']), 'qr')
                    && trim($action['url']) !== ''
                ) {
                    return trim($action['url']);
                }
            }
        }

        return null;
    }

    /**
     * Ambil short_code link pembayaran FCGateway (untuk dukungan Custom Payment Link Base Domain `/p/{short_code}`).
     */
    public function resolveShortCode(): ?string
    {
        $data = $this->gatewayResponseData();
        if (isset($data['short_code']) && is_scalar($data['short_code'])) {
            $trimmed = trim((string) $data['short_code']);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        $url = is_string($this->checkout_url) ? trim($this->checkout_url) : '';
        if ($url !== '') {
            $path = parse_url($url, PHP_URL_PATH);
            if (is_string($path) && preg_match('#/p/([A-Za-z0-9_-]{4,64})/?$#', $path, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }

    /**
     * Referensi transaksi publik di sisi payment gateway (mis. FCG-...).
     */
    public function resolveGatewayReferenceId(): ?string
    {
        $data = $this->gatewayResponseData();
        $candidates = [
            $data['reference_id'] ?? null,
            $this->gateway_transaction_id,
        ];

        foreach ($candidates as $candidate) {
            if (is_scalar($candidate)) {
                $trimmed = trim((string) $candidate);
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }
        }

        return null;
    }

    /**
     * Apakah tagihan pending ini sudah melewati batas `expired_at` atau berstatus terminal gagal/kedaluwarsa.
     */
    public function isExpiredOrFailed(): bool
    {
        if (in_array($this->status, ['expired', 'failed'], true)) {
            return true;
        }

        if ($this->status === 'pending' && $this->expired_at !== null) {
            return $this->expired_at->isPast();
        }

        return false;
    }

    /**
     * Ringkasan aman untuk antarmuka pembayaran pelanggan (tanpa membocorkan seluruh raw payload).
     *
     * @return array{
     *     payment_reference: string,
     *     gateway: string,
     *     gateway_label: string,
     *     method: string,
     *     channel: string,
     *     type: string,
     *     amount: float,
     *     fee_amount: float,
     *     status: string,
     *     is_expired: bool,
     *     gateway_reference_id: string|null,
     *     short_code: string|null,
     *     checkout_url: string|null,
     *     embed_url: string|null,
     *     external_url: string|null,
     *     qr_string: string|null,
     *     qr_image_url: string|null,
     *     expired_at: string|null,
     *     paid_at: string|null
     * }
     */
    public function toCustomerPaymentPayload(): array
    {
        return [
            'payment_reference' => $this->payment_reference,
            'gateway' => $this->gateway,
            'gateway_label' => $this->resolveGatewayLabel(),
            'method' => $this->method,
            'channel' => $this->resolveChannelLabel(),
            'type' => $this->type,
            'amount' => (float) $this->amount,
            'fee_amount' => (float) $this->fee_amount,
            'status' => $this->status,
            'is_expired' => $this->isExpiredOrFailed(),
            'gateway_reference_id' => $this->resolveGatewayReferenceId(),
            'short_code' => $this->resolveShortCode(),
            'checkout_url' => $this->checkout_url,
            'embed_url' => $this->resolveEmbedUrl(),
            'external_url' => $this->resolveExternalFallbackUrl(),
            'qr_string' => $this->resolveQrString(),
            'qr_image_url' => $this->resolveQrImageUrl(),
            'expired_at' => $this->expired_at?->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
        ];
    }
}
