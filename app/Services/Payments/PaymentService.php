<?php

namespace App\Services\Payments;

use App\Events\OrderStatusUpdated;
use App\Exceptions\PaymentGatewayException;
use App\Models\CafeSetting;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Services\Stock\MenuStockService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PaymentService
{
    public function __construct(
        private readonly MenuStockService $menuStockService,
        private readonly FcGatewayClient $fcGatewayClient,
    ) {}

    public function isFcGatewayConfigured(): bool
    {
        return $this->fcGatewayClient->isConfigured();
    }

    public function isDigitalPaymentEnabled(?CafeSetting $setting = null): bool
    {
        if (! $this->isFcGatewayConfigured()) {
            return false;
        }

        $resolvedSetting = $setting ?? CafeSetting::current();

        return (bool) $resolvedSetting->allow_xendit_payment;
    }

    public function defaultGatewayName(): string
    {
        return $this->isFcGatewayConfigured() ? 'fcgateway' : 'manual';
    }

    public function resolveGatewayForMethod(string $method): string
    {
        $normalized = strtolower(trim($method));

        if ($normalized === 'qris' && $this->isFcGatewayConfigured()) {
            return 'fcgateway';
        }

        return 'manual';
    }

    public function resolveDefaultChannelForMethod(string $method, ?string $requestedChannel = null): string
    {
        if ($requestedChannel !== null && trim($requestedChannel) !== '') {
            return strtoupper(trim($requestedChannel));
        }

        return match (strtolower(trim($method))) {
            'qris' => $this->isFcGatewayConfigured() ? 'QRIS' : 'QRIS_POS',
            'transfer' => 'BANK_TRANSFER',
            'debit' => 'EDC_DEBIT',
            default => 'CASH',
        };
    }

    /**
     * Metadata non-rahasia status pembayaran untuk antarmuka frontend dan laporan.
     *
     * @return array{
     *     driver: string,
     *     label: string,
     *     is_configured: bool,
     *     is_webhook_configured: bool,
     *     is_webhook_public: bool,
     *     auto_sync_enabled: bool,
     *     is_ready: bool,
     *     mode: string,
     *     supported_channels: list<string>,
     *     webhook_endpoint: string|null,
     *     custom_payment_base_domain: string|null,
     *     return_url: string|null,
     *     cancel_url: string|null
     * }
     */
    public function getPublicGatewayConfig(): array
    {
        if (! $this->isFcGatewayConfigured()) {
            return [
                'driver' => 'manual',
                'label' => 'Kasir POS (Tunai)',
                'is_configured' => false,
                'is_webhook_configured' => false,
                'is_webhook_public' => false,
                'auto_sync_enabled' => false,
                'is_ready' => false,
                'mode' => 'manual_only',
                'supported_channels' => ['CASH'],
                'webhook_endpoint' => null,
                'custom_payment_base_domain' => null,
                'return_url' => null,
                'cancel_url' => null,
            ];
        }

        return [
            'driver' => 'fcgateway',
            'label' => 'FCGateway Midtrans (QRIS)',
            'is_configured' => true,
            'is_webhook_configured' => $this->fcGatewayClient->isWebhookSecretConfigured(),
            'is_webhook_public' => $this->fcGatewayClient->isWebhookPubliclyReachable(),
            'auto_sync_enabled' => true,
            'is_ready' => true,
            'mode' => strtolower($this->fcGatewayClient->upstreamGateway()),
            'supported_channels' => [$this->fcGatewayClient->paymentMethod(), 'CASH'],
            'webhook_endpoint' => $this->fcGatewayClient->webhookEndpointUrl(),
            'custom_payment_base_domain' => $this->fcGatewayClient->customPaymentBaseDomain(),
            'return_url' => $this->fcGatewayClient->returnUrl(),
            'cancel_url' => $this->fcGatewayClient->cancelUrl(),
        ];
    }

    /**
     * Cari record pembayaran FCGateway berdasarkan short_code (mendukung Custom Payment Link Base Domain `/p/{short_code}`).
     */
    public function findPaymentByShortCode(string $shortCode): ?Payment
    {
        $trimmed = trim($shortCode);
        if ($trimmed === '') {
            return null;
        }

        $candidates = Payment::query()
            ->with('order')
            ->where('gateway', 'fcgateway')
            ->where(function ($q) use ($trimmed): void {
                $q->where('checkout_url', 'like', '%/p/'.$trimmed)
                    ->orWhere('checkout_url', 'like', '%/p/'.$trimmed.'/%')
                    ->orWhere('checkout_url', 'like', '%/p/'.$trimmed.'?%')
                    ->orWhere('payment_reference', $trimmed)
                    ->orWhere('gateway_transaction_id', $trimmed);
            })
            ->latest('id')
            ->limit(10)
            ->get();

        foreach ($candidates as $candidate) {
            if (
                $candidate->resolveShortCode() === $trimmed
                || $candidate->payment_reference === $trimmed
                || $candidate->gateway_transaction_id === $trimmed
            ) {
                return $candidate;
            }
        }

        // Fallback aman (portabel SQLite & PostgreSQL): cek 50 transaksi FCGateway terbaru di memori bila checkout_url tidak mengandung /p/{short_code}
        $recent = Payment::query()
            ->with('order')
            ->where('gateway', 'fcgateway')
            ->latest('id')
            ->limit(50)
            ->get();

        foreach ($recent as $candidate) {
            if ($candidate->resolveShortCode() === $trimmed) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Resolusi pesanan dari parameter Return URL / Cancel URL FCGateway atau fallback session terakhir.
     *
     * @param  array<string, mixed>  $queryParams
     */
    public function findOrderByCallbackParams(array $queryParams, ?string $sessionOrderNumber = null): ?Order
    {
        $directOrderNumber = $this->firstNonEmptyScalar([
            $queryParams['order_number'] ?? null,
        ]);

        if ($directOrderNumber !== '') {
            $byNumber = Order::where('order_number', $directOrderNumber)->first();
            if ($byNumber) {
                return $byNumber;
            }
        }

        $shortCode = $this->firstNonEmptyScalar([
            $queryParams['short_code'] ?? null,
            $queryParams['code'] ?? null,
        ]);
        if ($shortCode !== '') {
            $paymentByShort = $this->findPaymentByShortCode($shortCode);
            if ($paymentByShort?->order) {
                return $paymentByShort->order;
            }
        }

        $incomingOrderId = $this->firstNonEmptyScalar([
            $queryParams['merchant_order_id'] ?? null,
            $queryParams['order_id'] ?? null,
            $queryParams['payment_reference'] ?? null,
        ]);
        $incomingRefId = $this->firstNonEmptyScalar([
            $queryParams['reference_id'] ?? null,
            $queryParams['transaction_id'] ?? null,
            $queryParams['id'] ?? null,
        ]);

        if ($incomingOrderId !== '' || $incomingRefId !== '') {
            $payment = $this->findFcGatewayPayment($incomingOrderId, $incomingRefId);
            if ($payment?->order) {
                return $payment->order;
            }
        }

        if ($sessionOrderNumber !== null && trim($sessionOrderNumber) !== '') {
            return Order::where('order_number', trim($sessionOrderNumber))->first();
        }

        return null;
    }

    /**
     * Batalkan transaksi pending FCGateway Midtrans secara best-effort (mis. saat customer pindah ke Tunai).
     */
    public function cancelPendingFcGatewayPayments(Order $order): void
    {
        if (! $this->isFcGatewayConfigured()) {
            return;
        }

        $pendingRefs = $order->payments()
            ->where('gateway', 'fcgateway')
            ->where('status', 'pending')
            ->pluck('payment_reference');

        foreach ($pendingRefs as $ref) {
            if (is_string($ref) && $ref !== '') {
                $this->fcGatewayClient->cancelMidtransTransaction($ref);
            }
        }
    }

    /**
     * Buat transaksi pembayaran QRIS via FCGateway & Midtrans (POST /api/v1/fc/payments/create)
     * dan simpan pada ledger `payments`.
     *
     * @throws PaymentGatewayException
     */
    public function createFcGatewayPayment(
        Order $order,
        ?float $explicitAmountDue = null,
        ?string $explicitType = null
    ): Payment {
        if (! $this->isFcGatewayConfigured()) {
            throw new PaymentGatewayException(
                'Payment gateway FCGateway Midtrans belum dikonfigurasi. Lengkapi FCGATEWAY_API_KEY di file .env.',
                503
            );
        }

        $freshOrder = $order->fresh(['payments', 'items']) ?? $order;

        if (in_array($freshOrder->order_status, ['completed', 'cancelled'], true)) {
            throw new PaymentGatewayException(
                "Pesanan #{$freshOrder->order_number} berstatus {$freshOrder->order_status} dan tidak dapat membuat tagihan pembayaran baru.",
                422
            );
        }

        $settledBefore = $freshOrder->getSettledAmount();
        $amountDue = $explicitAmountDue !== null
            ? max(0.0, $explicitAmountDue)
            : max(0.0, (float) $freshOrder->total_amount - $settledBefore);

        $roundedAmount = (int) round($amountDue);
        if ($roundedAmount <= 0) {
            throw new PaymentGatewayException(
                "Pesanan #{$freshOrder->order_number} tidak memiliki sisa tagihan yang perlu dibayar.",
                422
            );
        }

        $paymentType = $explicitType ?? ($settledBefore > 0 ? 'additional' : 'initial');
        $paymentReference = $this->generateUniquePaymentReference($freshOrder->order_number);

        $setting = CafeSetting::current();
        $expiryMinutes = max(
            CafeSetting::MIN_PAYMENT_EXPIRY_MINUTES,
            min(
                CafeSetting::MAX_PAYMENT_EXPIRY_MINUTES,
                (int) ($setting->payment_expiry_minutes ?: CafeSetting::DEFAULT_PAYMENT_EXPIRY_MINUTES)
            )
        );

        $orderSlug = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $freshOrder->order_number) ?: 'guest');
        $customerEmail = "{$orderSlug}@customer.sideline.local";
        $paymentChannel = $this->fcGatewayClient->paymentMethod();
        $upstreamGateway = $this->fcGatewayClient->upstreamGateway();

        $requestPayload = [
            'order_id' => $paymentReference,
            'amount' => $roundedAmount,
            'payment_method' => $paymentChannel,
            'customer_name' => $freshOrder->customer_name,
            'customer_email' => $customerEmail,
            'gateway' => $upstreamGateway,
        ];

        $gatewayResponse = $this->fcGatewayClient->createPayment($requestPayload);
        $data = $gatewayResponse['data'];

        $expiredAt = now('Asia/Jakarta')->addMinutes($expiryMinutes);
        if (isset($data['expired_at']) && is_string($data['expired_at']) && trim($data['expired_at']) !== '') {
            try {
                $expiredAt = Carbon::parse($data['expired_at'])->timezone('Asia/Jakarta');
            } catch (\Throwable) {
            }
        }

        $referenceId = isset($data['reference_id']) && is_scalar($data['reference_id']) && trim((string) $data['reference_id']) !== ''
            ? trim((string) $data['reference_id'])
            : $paymentReference;
        $merchantOrderId = isset($data['merchant_order_id']) && is_scalar($data['merchant_order_id']) && trim((string) $data['merchant_order_id']) !== ''
            ? trim((string) $data['merchant_order_id'])
            : $paymentReference;
        $paymentUrl = isset($data['payment_url']) && is_string($data['payment_url']) && trim($data['payment_url']) !== ''
            ? trim($data['payment_url'])
            : (isset($data['upstream_payment_url']) && is_string($data['upstream_payment_url']) ? trim($data['upstream_payment_url']) : null);
        $adminFee = isset($data['admin_fee']) && is_numeric($data['admin_fee'])
            ? max(0.0, (float) $data['admin_fee'])
            : 0.0;
        $qrString = $this->firstNonEmptyScalar([
            $data['qr_string'] ?? null,
            $data['dynamic_qris'] ?? null,
            $data['qris_string'] ?? null,
            $data['qris_data'] ?? null,
        ]);

        /** @var Payment $createdPayment */
        $createdPayment = DB::transaction(function () use (
            $freshOrder,
            $paymentReference,
            $merchantOrderId,
            $referenceId,
            $paymentUrl,
            $qrString,
            $adminFee,
            $paymentChannel,
            $paymentType,
            $roundedAmount,
            $requestPayload,
            $gatewayResponse,
            $expiredAt
        ): Payment {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::whereKey($freshOrder->id)->lockForUpdate()->firstOrFail();

            $lockedOrder->payments()
                ->where('status', 'pending')
                ->update(['status' => 'expired']);

            $payment = Payment::create([
                'order_id' => $lockedOrder->id,
                'payment_reference' => $paymentReference,
                'gateway' => 'fcgateway',
                'method' => 'qris',
                'channel' => $paymentChannel,
                'type' => $paymentType,
                'amount' => $roundedAmount,
                'settled_amount' => 0.0,
                'fee_amount' => $adminFee,
                'status' => 'pending',
                'external_id' => $merchantOrderId,
                'gateway_transaction_id' => $referenceId,
                'checkout_url' => $paymentUrl,
                'qr_string' => $qrString !== '' ? $qrString : null,
                'request_payload' => $requestPayload,
                'response_payload' => $gatewayResponse['raw'],
                'expired_at' => $expiredAt,
            ]);

            $orderUpdate = [
                'payment_method' => 'qris',
                'payment_gateway' => 'fcgateway',
                'payment_channel' => $paymentChannel,
                'payment_reference' => $paymentReference,
            ];

            if ($lockedOrder->payment_status === 'failed' && ! $lockedOrder->hasAnySettlement()) {
                $orderUpdate['payment_status'] = 'unpaid';
            }

            $lockedOrder->update($orderUpdate);

            return $payment;
        });

        return $createdPayment;
    }

    /**
     * Proses webhook callback dari FCGateway & Midtrans dengan verifikasi HMAC `X-FC-Signature`
     * dan/atau pengecekan status server-to-server ke GET /api/v1/fc/payments/{referenceId}/status.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     status: string,
     *     order: Order|null,
     *     payment: Payment|null
     * }
     *
     * @throws PaymentGatewayException
     */
    public function handleFcGatewayWebhook(array $payload, bool $isSignatureVerified = false): array
    {
        $nested = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : [];

        $incomingOrderId = $this->firstNonEmptyScalar([
            $payload['merchant_order_id'] ?? null,
            $payload['order_id'] ?? null,
            $nested['merchant_order_id'] ?? null,
            $nested['order_id'] ?? null,
        ]);
        $incomingRefId = $this->firstNonEmptyScalar([
            $payload['reference_id'] ?? null,
            $payload['transaction_id'] ?? null,
            $nested['reference_id'] ?? null,
            $nested['transaction_id'] ?? null,
        ]);

        $payment = $this->findFcGatewayPayment($incomingOrderId, $incomingRefId);
        if (! $payment) {
            throw new PaymentGatewayException('Transaksi pembayaran FCGateway Midtrans tidak ditemukan.', 404);
        }

        if ($payment->status === 'paid') {
            return [
                'status' => 'already_paid',
                'order' => $payment->order,
                'payment' => $payment,
            ];
        }

        // Verifikasi balik langsung ke endpoint status FCGateway (GET /api/v1/fc/payments/{referenceId}/status)
        $lookupId = $payment->gateway_transaction_id ?: $payment->payment_reference;
        try {
            $verified = $this->fcGatewayClient->getPaymentStatus($lookupId);
        } catch (PaymentGatewayException $e) {
            // Jika endpoint /status gateway sedang 5xx/error sementara, hanya izinkan fallback jika HMAC X-FC-Signature sudah terverifikasi
            if ($isSignatureVerified && in_array((int) $e->getCode(), [502, 503], true)) {
                Log::warning('FCGateway status API unavailable; falling back to HMAC-verified webhook payload', [
                    'payment_reference' => $payment->payment_reference,
                    'error' => $e->getMessage(),
                ]);

                $rawWebhookStatus = $this->firstNonEmptyScalar([
                    $payload['status'] ?? null,
                    $payload['transaction_status'] ?? null,
                    $nested['status'] ?? null,
                    $nested['transaction_status'] ?? null,
                ]);
                $rawFraudStatus = $this->firstNonEmptyScalar([
                    $payload['fraud_status'] ?? null,
                    $nested['fraud_status'] ?? null,
                ]);

                $verified = [
                    'reference_id' => $incomingRefId !== '' ? $incomingRefId : $payment->gateway_transaction_id,
                    'merchant_order_id' => $incomingOrderId !== '' ? $incomingOrderId : $payment->payment_reference,
                    'status' => $this->normalizeGatewayState($rawWebhookStatus, $rawFraudStatus),
                    'amount' => $payload['amount'] ?? $nested['amount'] ?? $payload['gross_amount'] ?? $nested['gross_amount'] ?? null,
                    'admin_fee' => $payload['admin_fee'] ?? $nested['admin_fee'] ?? null,
                    'payment_method' => $payload['payment_method'] ?? $nested['payment_method'] ?? null,
                    'gateway' => $payload['gateway'] ?? $nested['gateway'] ?? 'MIDTRANS',
                    'paid_at' => $payload['paid_at'] ?? $nested['paid_at'] ?? null,
                ];
            } else {
                throw $e;
            }
        }

        $verifiedStatus = $this->normalizeGatewayState(
            isset($verified['status']) && is_string($verified['status']) ? $verified['status'] : '',
            isset($verified['fraud_status']) && is_string($verified['fraud_status']) ? $verified['fraud_status'] : ''
        );

        $verifiedOrderId = $this->firstNonEmptyScalar([
            $verified['merchant_order_id'] ?? null,
            $verified['order_id'] ?? null,
        ]);

        if (
            $verifiedOrderId !== ''
            && $verifiedOrderId !== $payment->payment_reference
            && $verifiedOrderId !== ($payment->external_id ?? '')
            && $verifiedOrderId !== $payment->order->order_number
        ) {
            throw new PaymentGatewayException(
                'Referensi transaksi pada hasil verifikasi FCGateway tidak cocok.',
                422
            );
        }

        if ($verifiedStatus === 'PAID') {
            $verifiedAmount = isset($verified['amount']) && is_numeric($verified['amount'])
                ? (float) $verified['amount']
                : null;
            $expectedAmount = (float) $payment->amount;

            if ($verifiedAmount !== null && abs($verifiedAmount - $expectedAmount) >= 1.0) {
                throw new PaymentGatewayException(
                    'Nominal pembayaran FCGateway tidak sesuai dengan tagihan sistem.',
                    422
                );
            }

            $settled = $this->settleVerifiedFcGatewayPayment($payment, $payload, $verified);

            return [
                'status' => $settled['already_paid'] ? 'already_paid' : 'paid',
                'order' => $settled['order'],
                'payment' => $settled['payment'],
            ];
        }

        if (in_array($verifiedStatus, ['EXPIRED', 'FAILED'], true)) {
            $terminalStatus = $verifiedStatus === 'FAILED' ? 'failed' : 'expired';
            $updatedOrder = $this->markSingleFcGatewayPaymentTerminal($payment, $payload, $terminalStatus);

            return [
                'status' => $terminalStatus,
                'order' => $updatedOrder,
                'payment' => $payment->fresh(),
            ];
        }

        throw new PaymentGatewayException(
            "Status pembayaran belum terkonfirmasi lunas di server FCGateway Midtrans (status aktual: {$verifiedStatus}).",
            422
        );
    }

    /**
     * Pastikan pembayaran lunas historis (sebelum tabel payments atau seeding langsung) tercatat pada ledger `payments`.
     */
    public function ensureLegacySettlementLedgered(Order $lockedOrder): void
    {
        if ($lockedOrder->payments()->where('status', 'paid')->exists()) {
            return;
        }

        $settled = 0.0;
        if ($lockedOrder->payment_status === 'paid') {
            $settled = max(0.0, (float) $lockedOrder->total_amount - (float) ($lockedOrder->refunded_amount ?? 0));
        } elseif ($lockedOrder->paid_at !== null && $lockedOrder->cash_received !== null) {
            $netCash = max(0.0, (float) $lockedOrder->cash_received - (float) ($lockedOrder->change_amount ?? 0));
            $settled = min((float) $lockedOrder->total_amount, $netCash);
        }

        if ($settled <= 0) {
            return;
        }

        $method = $lockedOrder->payment_method ?: 'cash';
        $gateway = $lockedOrder->payment_gateway ?: $this->resolveGatewayForMethod($method);
        $channel = $lockedOrder->payment_channel ?: $this->resolveDefaultChannelForMethod($method);
        $reference = $lockedOrder->payment_reference ?: ('LEG-'.$lockedOrder->order_number);

        $existingRef = Payment::where('payment_reference', $reference)->first();
        if ($existingRef) {
            return;
        }

        Payment::create([
            'order_id' => $lockedOrder->id,
            'payment_reference' => $reference,
            'gateway' => $gateway,
            'method' => $method,
            'channel' => $channel,
            'type' => 'initial',
            'amount' => $settled,
            'settled_amount' => $settled,
            'cash_received' => $lockedOrder->cash_received !== null ? (float) $lockedOrder->cash_received : $settled,
            'change_amount' => $lockedOrder->change_amount !== null ? (float) $lockedOrder->change_amount : 0.0,
            'fee_amount' => 0.0,
            'status' => 'paid',
            'external_id' => $reference,
            'gateway_transaction_id' => $reference,
            'paid_at' => $lockedOrder->paid_at ?? now('Asia/Jakarta'),
            'confirmed_by' => $lockedOrder->confirmed_by,
        ]);
    }

    /**
     * Konfirmasi pembayaran langsung oleh kasir/barista di panel POS.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     already_paid: bool,
     *     order: Order,
     *     payment: Payment|null,
     *     previous_status: string
     * }
     */
    public function confirmCashierPayment(
        Order $order,
        int $cashierUserId,
        string $cashierName,
        array $payload = []
    ): array {
        $paymentMethod = strtolower(trim((string) ($payload['payment_method'] ?? 'cash')));
        if (! in_array($paymentMethod, ['cash', 'qris', 'transfer', 'debit'], true)) {
            $paymentMethod = 'cash';
        }

        $alreadyPaid = false;
        $previousOrderStatus = $order->order_status;
        $settledPayment = null;

        /** @var Order $updatedOrder */
        $updatedOrder = DB::transaction(function () use (
            $order,
            $cashierUserId,
            $cashierName,
            $paymentMethod,
            $payload,
            &$alreadyPaid,
            &$previousOrderStatus,
            &$settledPayment
        ): Order {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $previousOrderStatus = $lockedOrder->order_status;

            // Kunci baris item aktif agar penambahan susulan konkuren tidak menyelip sebelum settlement selesai
            $lockedActiveItems = $lockedOrder->items()
                ->where('status', 'active')
                ->lockForUpdate()
                ->get();

            if ($lockedOrder->payment_status === 'paid' && $lockedOrder->getUnpaidBalance() <= 0.01 && ! $lockedOrder->hasUnpaidActiveItems()) {
                if ($lockedOrder->order_status === 'pending') {
                    $lockedOrder->update(['order_status' => 'processing']);
                }
                $alreadyPaid = true;

                return $lockedOrder->fresh(['table', 'items.options', 'items.servedByUser:id,name', 'latestPayment']) ?? $lockedOrder;
            }

            if (in_array($lockedOrder->order_status, ['completed', 'cancelled'], true)) {
                throw new PaymentGatewayException("Pesanan #{$lockedOrder->order_number} berstatus {$lockedOrder->order_status} dan tidak dapat diubah pembayarannya.");
            }

            if ($lockedOrder->payment_method === 'qris' || $paymentMethod === 'qris') {
                throw new PaymentGatewayException("Pesanan #{$lockedOrder->order_number} menggunakan metode QRIS. Silakan alihkan pesanan ke Tunai di Kasir terlebih dahulu sebelum dikonfirmasi.");
            }

            $this->ensureLegacySettlementLedgered($lockedOrder);
            $this->menuStockService->confirmOrderStock($lockedOrder);

            $previouslySettled = $lockedOrder->getSettledAmount();
            $itemsTotal = $lockedActiveItems->isNotEmpty()
                ? (float) $lockedActiveItems->sum('total_price')
                : (float) $lockedOrder->total_amount;
            $expectedTotal = max((float) $lockedOrder->total_amount, $itemsTotal);
            $remainingDue = max(0.0, $expectedTotal - $previouslySettled);
            $newOrderStatus = $lockedOrder->order_status === 'pending' ? 'processing' : $lockedOrder->order_status;
            $rawCashInput = isset($payload['cash_received']) ? (float) $payload['cash_received'] : null;

            if ($previouslySettled > 0 && $remainingDue > 0) {
                $txDue = $remainingDue;
                if ($paymentMethod === 'cash' && $rawCashInput !== null && $rawCashInput > 0) {
                    $changeAmount = max(0.0, $rawCashInput - $remainingDue);
                    $cashReceived = $previouslySettled + $rawCashInput;
                    $txCash = $rawCashInput;
                } else {
                    $cashReceived = $expectedTotal;
                    $changeAmount = 0.0;
                    $txCash = $remainingDue;
                }
            } else {
                $txDue = $expectedTotal;
                $cashReceived = $paymentMethod === 'cash' && $rawCashInput !== null && $rawCashInput > 0
                    ? $rawCashInput
                    : $expectedTotal;
                $changeAmount = $paymentMethod === 'cash'
                    ? max(0.0, $cashReceived - $expectedTotal)
                    : 0.0;
                $txCash = $cashReceived;
            }

            $resolvedGateway = 'manual';
            $resolvedChannel = $this->resolveDefaultChannelForMethod($paymentMethod);

            $providedRef = isset($payload['payment_reference']) && trim((string) $payload['payment_reference']) !== ''
                ? trim((string) $payload['payment_reference'])
                : null;
            $orderRef = $providedRef ?? $lockedOrder->payment_reference ?? ('POS-'.$lockedOrder->order_number);

            /** @var Payment|null $pendingPayment */
            $pendingPayment = $lockedOrder->payments()
                ->where('status', 'pending')
                ->where('method', $paymentMethod)
                ->latest('id')
                ->first();

            $nowWib = now('Asia/Jakarta');

            if ($pendingPayment && abs((float) $pendingPayment->amount - $txDue) < 0.01) {
                $pendingPayment->update([
                    'gateway' => $resolvedGateway,
                    'channel' => $resolvedChannel,
                    'settled_amount' => $txDue,
                    'cash_received' => $txCash,
                    'change_amount' => $changeAmount,
                    'status' => 'paid',
                    'paid_at' => $nowWib,
                    'confirmed_by' => $cashierUserId,
                    'gateway_transaction_id' => $providedRef ?? $pendingPayment->gateway_transaction_id ?? $pendingPayment->payment_reference,
                ]);
                $settledPayment = $pendingPayment->fresh();
            } else {
                $lockedOrder->payments()
                    ->where('status', 'pending')
                    ->update(['status' => 'expired']);

                $txRef = $providedRef && ! Payment::where('payment_reference', $providedRef)->exists()
                    ? $providedRef
                    : $this->generateUniquePaymentReference($lockedOrder->order_number);

                $settledPayment = Payment::create([
                    'order_id' => $lockedOrder->id,
                    'payment_reference' => $txRef,
                    'gateway' => $resolvedGateway,
                    'method' => $paymentMethod,
                    'channel' => $resolvedChannel,
                    'type' => $previouslySettled > 0 ? 'additional' : 'initial',
                    'amount' => $txDue,
                    'settled_amount' => $txDue,
                    'cash_received' => $txCash,
                    'change_amount' => $changeAmount,
                    'fee_amount' => 0.0,
                    'status' => 'paid',
                    'external_id' => $txRef,
                    'gateway_transaction_id' => $txRef,
                    'paid_at' => $nowWib,
                    'confirmed_by' => $cashierUserId,
                ]);
            }

            $lockedOrder->update([
                'subtotal' => $expectedTotal,
                'total_amount' => $expectedTotal,
                'payment_status' => 'paid',
                'payment_method' => $paymentMethod,
                'payment_gateway' => $resolvedGateway,
                'payment_channel' => $resolvedChannel,
                'paid_at' => $lockedOrder->paid_at ?? $nowWib,
                'payment_reference' => $orderRef,
                'cash_received' => $cashReceived,
                'change_amount' => $changeAmount,
                'confirmed_by' => $cashierUserId,
                'order_status' => $newOrderStatus,
            ]);

            $this->allocatePaidStatusToActiveItems(
                $lockedOrder,
                $settledPayment,
                $expectedTotal,
                true,
                $nowWib,
            );

            $methodLabel = match ($paymentMethod) {
                'transfer' => 'Transfer Bank',
                'debit' => 'Kartu Debit',
                default => 'Tunai',
            };

            if ($previouslySettled > 0 && $remainingDue > 0) {
                $remainingFormatted = number_format($remainingDue, 0, ',', '.');
                $totalFormatted = number_format($expectedTotal, 0, ',', '.');
                $notes = "Pembayaran tagihan menu tambahan sebesar Rp {$remainingFormatted} via {$methodLabel} diterima & dikonfirmasi oleh staf {$cashierName}. Total lunas: Rp {$totalFormatted}.";
            } else {
                $notes = "Pembayaran via {$methodLabel} diterima & dikonfirmasi oleh staf {$cashierName}.";
                if ($paymentMethod === 'cash' && $rawCashInput !== null && $rawCashInput > 0) {
                    $cashReceivedFormatted = number_format($cashReceived, 0, ',', '.');
                    $changeFormatted = number_format($changeAmount, 0, ',', '.');
                    $notes .= " (Uang: Rp {$cashReceivedFormatted}, Kembalian: Rp {$changeFormatted})";
                }
            }

            OrderStatusHistory::create([
                'order_id' => $lockedOrder->id,
                'user_id' => $cashierUserId,
                'status' => $newOrderStatus,
                'notes' => $notes,
            ]);

            return $lockedOrder->fresh(['table', 'items.options', 'items.servedByUser:id,name', 'latestPayment']) ?? $lockedOrder;
        });

        if (! $alreadyPaid) {
            try {
                event(new OrderStatusUpdated($updatedOrder, $previousOrderStatus, $updatedOrder->order_status));
            } catch (\Throwable) {
            }
        }

        return [
            'already_paid' => $alreadyPaid,
            'order' => $updatedOrder,
            'payment' => $settledPayment,
            'previous_status' => $previousOrderStatus,
        ];
    }

    /**
     * Kedaluwarsakan secara lokal transaksi pending non-tunai yang melewati `expired_at`
     * dan kembalikan stok menu terbatas yang masih berstatus reserved.
     */
    public function expireOverduePendingPayments(?Order $targetOrder = null, bool $excludeFcGateway = false): bool
    {
        $now = now('Asia/Jakarta');

        $query = Payment::query()
            ->where('status', 'pending')
            ->whereNotNull('expired_at')
            ->where('expired_at', '<=', $now)
            ->where(function ($q): void {
                $q->where('gateway', '!=', 'manual')
                    ->orWhereIn('method', ['qris', 'transfer']);
            });

        if ($excludeFcGateway) {
            $query->where('gateway', '!=', 'fcgateway');
        }

        if ($targetOrder !== null) {
            $query->where('order_id', $targetOrder->id);
        }

        $overdueIds = $query->orderBy('id')->pluck('id');
        if ($overdueIds->isEmpty()) {
            return false;
        }

        $didChange = false;

        foreach ($overdueIds as $paymentId) {
            $updatedOrder = DB::transaction(function () use ($paymentId): ?Order {
                /** @var Payment|null $lockedPayment */
                $lockedPayment = Payment::whereKey($paymentId)->lockForUpdate()->first();
                if (! $lockedPayment || $lockedPayment->status !== 'pending') {
                    return null;
                }

                /** @var Order|null $lockedOrder */
                $lockedOrder = Order::whereKey($lockedPayment->order_id)->lockForUpdate()->first();
                if (! $lockedOrder || $lockedOrder->order_status === 'cancelled') {
                    return null;
                }

                $lockedPayment->update(['status' => 'expired']);

                if ($lockedOrder->payment_status === 'paid') {
                    return null;
                }

                $hasOtherPending = $lockedOrder->payments()
                    ->where('status', 'pending')
                    ->where('id', '!=', $lockedPayment->id)
                    ->exists();

                if (! $hasOtherPending) {
                    if (! $lockedOrder->hasAnySettlement()) {
                        $lockedOrder->update(['payment_status' => 'failed']);
                    }
                    $this->menuStockService->releaseUnsettledOrderStock($lockedOrder);
                }

                OrderStatusHistory::create([
                    'order_id' => $lockedOrder->id,
                    'user_id' => null,
                    'status' => $lockedOrder->order_status,
                    'notes' => 'Batas waktu transaksi pembayaran digital telah kedaluwarsa.',
                ]);

                return $lockedOrder->fresh(['table', 'latestPayment']);
            });

            if ($updatedOrder instanceof Order) {
                $didChange = true;
                try {
                    event(new OrderStatusUpdated($updatedOrder, $updatedOrder->order_status, $updatedOrder->order_status));
                } catch (\Throwable) {
                }
            }
        }

        return $didChange;
    }

    /**
     * Sinkronisasi massal status transaksi FCGateway yang masih berstatus `pending`
     * secara paralel (HTTP pool) dengan throttle pintar agar polling Kasir/Admin tetap cepat
     * sekaligus otomatis mendeteksi pembayaran meskipun webhook belum terjangkau (mis. lokal/tanpa ngrok).
     *
     * @return array{
     *     checked: int,
     *     settled: int,
     *     expired: int,
     *     failed: int,
     *     pending: int,
     *     errors: int,
     *     skipped_throttle: bool
     * }
     */
    public function syncPendingFcGatewayPayments(bool $force = false, int $maxBatch = 8): array
    {
        $summary = [
            'checked' => 0,
            'settled' => 0,
            'expired' => 0,
            'failed' => 0,
            'pending' => 0,
            'errors' => 0,
            'skipped_throttle' => false,
        ];

        if (! $this->isFcGatewayConfigured()) {
            $this->expireOverduePendingPayments();

            return $summary;
        }

        if (! $force && ! Cache::add('fcgateway_batch_sync_cooldown', true, now()->addSeconds(4))) {
            $this->expireOverduePendingPayments(null, true);
            $summary['skipped_throttle'] = true;

            return $summary;
        }

        $lockAcquired = Cache::add('fcgateway_batch_sync_lock', true, now()->addSeconds(15));
        if (! $lockAcquired && ! $force) {
            $this->expireOverduePendingPayments(null, true);
            $summary['skipped_throttle'] = true;

            return $summary;
        }

        try {
            $batchLimit = $force ? max(1, $maxBatch) : max(1, min($maxBatch, 10));

            /** @var \Illuminate\Database\Eloquent\Collection<int, Payment> $candidates */
            $candidates = Payment::query()
                ->with(['order.payments', 'order.items'])
                ->where('gateway', 'fcgateway')
                ->where('status', 'pending')
                ->whereHas('order', function ($q): void {
                    $q->where('order_status', '!=', 'cancelled');
                })
                ->orderByDesc('id')
                ->limit(max(25, $batchLimit * 4))
                ->get();

            /** @var list<Payment> $duePayments */
            $duePayments = [];
            /** @var array<int, string> $lookupMap */
            $lookupMap = [];

            foreach ($candidates as $candidate) {
                $order = $candidate->order;
                if (
                    $order->payment_status === 'paid'
                    && $order->getUnpaidBalance() <= 0.01
                    && ! $order->hasUnpaidActiveItems()
                ) {
                    continue;
                }

                $pollCacheKey = "fcgateway_status_poll:{$candidate->id}";
                if (! $force && Cache::has($pollCacheKey)) {
                    continue;
                }

                $lookupId = trim((string) ($candidate->gateway_transaction_id ?: $candidate->payment_reference));
                if ($lookupId === '') {
                    continue;
                }

                $duePayments[] = $candidate;
                $lookupMap[$candidate->id] = $lookupId;

                if (count($duePayments) >= $batchLimit) {
                    break;
                }
            }

            if ($lookupMap !== []) {
                $responses = $this->fcGatewayClient->getPaymentStatusesBatch($lookupMap, $force ? null : 5);

                foreach ($duePayments as $payment) {
                    $summary['checked']++;
                    $pollCacheKey = "fcgateway_status_poll:{$payment->id}";
                    $resp = $responses[$payment->id] ?? null;

                    if (! is_array($resp) || ! $resp['ok'] || ! is_array($resp['data'])) {
                        $summary['errors']++;
                        $httpStatus = is_array($resp) ? $resp['http_status'] : 503;
                        $cooldownSeconds = $httpStatus === 404 ? 600 : 15;
                        Cache::put($pollCacheKey, true, now()->addSeconds($cooldownSeconds));

                        Log::debug('FCGateway batch status poll skipped', [
                            'payment_id' => $payment->id,
                            'payment_reference' => $payment->payment_reference,
                            'http_status' => $httpStatus,
                            'error' => is_array($resp) ? $resp['error'] : 'No response',
                        ]);

                        continue;
                    }

                    try {
                        $outcome = $this->applyVerifiedFcGatewayStatus(
                            $payment,
                            $resp['data'],
                            $force ? 'manual_batch_sync' : 'auto_batch_sync'
                        );

                        if ($outcome === 'paid') {
                            $summary['settled']++;
                            Cache::forget($pollCacheKey);
                        } elseif ($outcome === 'expired') {
                            $summary['expired']++;
                            Cache::forget($pollCacheKey);
                        } elseif ($outcome === 'failed') {
                            $summary['failed']++;
                            Cache::forget($pollCacheKey);
                        } else {
                            $summary['pending']++;
                            Cache::put($pollCacheKey, true, now()->addSeconds($this->resolvePendingPollCooldownSeconds($payment)));
                        }
                    } catch (\Throwable $e) {
                        $summary['errors']++;
                        Cache::put($pollCacheKey, true, now()->addSeconds(15));
                        Log::warning('FCGateway batch status apply failed', [
                            'payment_id' => $payment->id,
                            'payment_reference' => $payment->payment_reference,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            // Setelah memeriksa status aktual ke FCGateway, barulah kedaluwarsakan tagihan yang benar-benar lewat batas waktu
            $this->expireOverduePendingPayments();
        } finally {
            if ($lockAcquired) {
                Cache::forget('fcgateway_batch_sync_lock');
            }
        }

        return $summary;
    }

    /**
     * Paksa verifikasi status pembayaran digital (FCGateway) untuk satu pesanan secara langsung (tanpa throttle).
     * Cocok dipicu dari tombol "Cek Status QRIS" pada Kasir, Admin, maupun halaman Status Pelanggan.
     *
     * @return array{
     *     status: string,
     *     message: string,
     *     order: Order,
     *     payment: Payment|null,
     *     gateway_status: string|null
     * }
     */
    public function forceCheckOrderPaymentStatus(Order $order): array
    {
        $freshOrder = $order->fresh(['table', 'items.options', 'items.rejectedByUser:id,name', 'items.servedByUser:id,name', 'statusHistories', 'latestPayment', 'payments']) ?? $order;

        if ($freshOrder->order_status === 'cancelled') {
            return [
                'status' => 'not_applicable',
                'message' => "Pesanan #{$freshOrder->order_number} sudah dibatalkan.",
                'order' => $freshOrder,
                'payment' => $freshOrder->latestPayment,
                'gateway_status' => null,
            ];
        }

        if ($freshOrder->payment_status === 'paid' && $freshOrder->getUnpaidBalance() <= 0.01 && ! $freshOrder->hasUnpaidActiveItems()) {
            return [
                'status' => 'already_paid',
                'message' => "Pesanan #{$freshOrder->order_number} sudah berstatus LUNAS.",
                'order' => $freshOrder,
                'payment' => $freshOrder->latestPayment,
                'gateway_status' => 'PAID',
            ];
        }

        if (! $this->isFcGatewayConfigured()) {
            return [
                'status' => 'unavailable',
                'message' => 'Payment gateway FCGateway belum dikonfigurasi pada server.',
                'order' => $freshOrder,
                'payment' => $freshOrder->latestPayment,
                'gateway_status' => null,
            ];
        }

        /** @var Payment|null $targetPayment */
        $targetPayment = $freshOrder->payments()
            ->where('gateway', 'fcgateway')
            ->where('status', 'pending')
            ->latest('id')
            ->first();

        // Fallback: jika tagihan lokal sempat tertandai expired/failed padahal pelanggan baru saja membayar, tetap verifikasi ke FCGateway
        if (! $targetPayment) {
            /** @var Payment|null $targetPayment */
            $targetPayment = $freshOrder->payments()
                ->where('gateway', 'fcgateway')
                ->whereIn('status', ['expired', 'failed'])
                ->latest('id')
                ->first();
        }

        if (! $targetPayment) {
            return [
                'status' => 'not_applicable',
                'message' => "Pesanan #{$freshOrder->order_number} tidak memiliki tagihan QRIS FCGateway.",
                'order' => $freshOrder,
                'payment' => $freshOrder->latestPayment,
                'gateway_status' => null,
            ];
        }

        $lookupId = trim((string) ($targetPayment->gateway_transaction_id ?: $targetPayment->payment_reference));
        $pollCacheKey = "fcgateway_status_poll:{$targetPayment->id}";

        try {
            $verified = $this->fcGatewayClient->getPaymentStatus($lookupId);
        } catch (PaymentGatewayException $e) {
            if ((int) $e->getCode() === 404) {
                Cache::put($pollCacheKey, true, now()->addMinutes(10));

                return [
                    'status' => 'unavailable',
                    'message' => "Transaksi QRIS ({$lookupId}) tidak ditemukan di server FCGateway aktif (kemungkinan berasal dari API key/mode sebelumnya).",
                    'order' => $freshOrder,
                    'payment' => $targetPayment,
                    'gateway_status' => null,
                ];
            }

            return [
                'status' => 'unavailable',
                'message' => $e->getMessage(),
                'order' => $freshOrder,
                'payment' => $targetPayment,
                'gateway_status' => null,
            ];
        }

        $verifiedStatus = $this->normalizeGatewayState(
            isset($verified['status']) && is_string($verified['status']) ? $verified['status'] : '',
            isset($verified['fraud_status']) && is_string($verified['fraud_status']) ? $verified['fraud_status'] : ''
        );

        try {
            $outcome = $this->applyVerifiedFcGatewayStatus($targetPayment, $verified, 'manual_status_check');
        } catch (PaymentGatewayException $e) {
            return [
                'status' => 'unavailable',
                'message' => $e->getMessage(),
                'order' => $freshOrder,
                'payment' => $targetPayment,
                'gateway_status' => $verifiedStatus,
            ];
        }

        if ($outcome === 'paid') {
            Cache::forget($pollCacheKey);
            $updatedOrder = $freshOrder->fresh(['table', 'items.options', 'items.rejectedByUser:id,name', 'items.servedByUser:id,name', 'statusHistories', 'latestPayment', 'payments']) ?? $freshOrder;

            return [
                'status' => 'paid',
                'message' => "Pembayaran QRIS untuk Pesanan #{$updatedOrder->order_number} terkonfirmasi LUNAS di FCGateway! Pesanan otomatis diteruskan ke Sedang Diracik.",
                'order' => $updatedOrder,
                'payment' => $targetPayment->fresh(),
                'gateway_status' => $verifiedStatus,
            ];
        }

        if ($outcome === 'expired' || $outcome === 'failed') {
            Cache::forget($pollCacheKey);
            $updatedOrder = $freshOrder->fresh(['table', 'items.options', 'items.rejectedByUser:id,name', 'items.servedByUser:id,name', 'statusHistories', 'latestPayment', 'payments']) ?? $freshOrder;

            return [
                'status' => $outcome,
                'message' => $outcome === 'failed'
                    ? "Transaksi QRIS untuk Pesanan #{$updatedOrder->order_number} berstatus ditolak/dibatalkan di server FCGateway."
                    : "Tagihan QRIS untuk Pesanan #{$updatedOrder->order_number} telah kedaluwarsa di server FCGateway.",
                'order' => $updatedOrder,
                'payment' => $targetPayment->fresh(),
                'gateway_status' => $verifiedStatus,
            ];
        }

        $this->expireOverduePendingPayments($freshOrder);
        Cache::put($pollCacheKey, true, now()->addSeconds(5));
        $updatedOrder = $freshOrder->fresh(['table', 'items.options', 'items.rejectedByUser:id,name', 'items.servedByUser:id,name', 'statusHistories', 'latestPayment', 'payments']) ?? $freshOrder;

        return [
            'status' => 'pending',
            'message' => "Pembayaran QRIS untuk Pesanan #{$updatedOrder->order_number} masih berstatus MENUNGGU (PENDING) di server FCGateway.",
            'order' => $updatedOrder,
            'payment' => $targetPayment->fresh(),
            'gateway_status' => $verifiedStatus,
        ];
    }

    /**
     * Sinkronisasi status pembayaran ke FCGateway lalu kedaluwarsa lokal untuk pesanan terkait.
     */
    public function syncPaymentStatus(Order $order): Order
    {
        if (
            $order->order_status === 'cancelled'
            || ($order->payment_status === 'paid' && $order->getUnpaidBalance() <= 0.01 && ! $order->hasUnpaidActiveItems())
        ) {
            return $order;
        }

        $didChange = false;

        // Periksa status aktual ke server FCGateway TERLEBIH DAHULU sebelum menandai kedaluwarsa lokal
        if ($this->isFcGatewayConfigured()) {
            /** @var Payment|null $pendingFcPayment */
            $pendingFcPayment = $order->payments()
                ->where('gateway', 'fcgateway')
                ->where('status', 'pending')
                ->latest('id')
                ->first();

            $pollCacheKey = $pendingFcPayment ? "fcgateway_status_poll:{$pendingFcPayment->id}" : null;

            if ($pendingFcPayment && $pollCacheKey !== null && Cache::add($pollCacheKey, true, now()->addSeconds(5))) {
                $lookupId = $pendingFcPayment->gateway_transaction_id ?: $pendingFcPayment->payment_reference;

                try {
                    $verified = $this->fcGatewayClient->getPaymentStatus($lookupId);
                    $outcome = $this->applyVerifiedFcGatewayStatus($pendingFcPayment, $verified, 'status_poll');

                    if (in_array($outcome, ['paid', 'expired', 'failed'], true)) {
                        Cache::forget($pollCacheKey);
                        $didChange = true;
                    } else {
                        Cache::put($pollCacheKey, true, now()->addSeconds($this->resolvePendingPollCooldownSeconds($pendingFcPayment)));
                    }
                } catch (PaymentGatewayException $e) {
                    $cooldownSeconds = (int) $e->getCode() === 404 ? 600 : 15;
                    Cache::put($pollCacheKey, true, now()->addSeconds($cooldownSeconds));

                    Log::debug('FCGateway fallback status poll skipped', [
                        'payment_id' => $pendingFcPayment->id,
                        'http_code' => $e->getCode(),
                        'error' => $e->getMessage(),
                    ]);
                } catch (\Throwable $e) {
                    Cache::put($pollCacheKey, true, now()->addSeconds(15));
                    Log::debug('FCGateway fallback status poll skipped', [
                        'payment_id' => $pendingFcPayment->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        if ($this->expireOverduePendingPayments($order)) {
            $didChange = true;
        }

        if ($didChange) {
            return $order->fresh(['table', 'items.options', 'items.rejectedByUser:id,name', 'items.servedByUser:id,name', 'statusHistories', 'latestPayment', 'payments']) ?? $order;
        }

        return $order;
    }

    /**
     * Validasi kecocokan referensi & nominal lalu terapkan hasil verifikasi status dari FCGateway.
     *
     * @param  array<string, mixed>  $verified
     * @return 'paid'|'expired'|'failed'|'pending'
     *
     * @throws PaymentGatewayException
     */
    private function applyVerifiedFcGatewayStatus(Payment $payment, array $verified, string $source): string
    {
        $verifiedStatus = $this->normalizeGatewayState(
            isset($verified['status']) && is_string($verified['status']) ? $verified['status'] : '',
            isset($verified['fraud_status']) && is_string($verified['fraud_status']) ? $verified['fraud_status'] : ''
        );

        $verifiedOrderId = $this->firstNonEmptyScalar([
            $verified['merchant_order_id'] ?? null,
            $verified['order_id'] ?? null,
        ]);

        $orderNumber = $payment->order->order_number;
        if (
            $verifiedOrderId !== ''
            && $verifiedOrderId !== $payment->payment_reference
            && $verifiedOrderId !== ($payment->external_id ?? '')
            && $verifiedOrderId !== $orderNumber
        ) {
            throw new PaymentGatewayException(
                'Referensi transaksi pada hasil verifikasi FCGateway tidak cocok.',
                422
            );
        }

        if ($verifiedStatus === 'PAID') {
            $verifiedAmount = isset($verified['amount']) && is_numeric($verified['amount'])
                ? (float) $verified['amount']
                : null;
            $expectedAmount = (float) $payment->amount;

            if ($verifiedAmount !== null && abs($verifiedAmount - $expectedAmount) >= 1.0) {
                throw new PaymentGatewayException(
                    'Nominal pembayaran FCGateway tidak sesuai dengan tagihan sistem.',
                    422
                );
            }

            $this->settleVerifiedFcGatewayPayment(
                $payment,
                ['source' => $source, 'data' => $verified],
                $verified
            );

            return 'paid';
        }

        if (in_array($verifiedStatus, ['EXPIRED', 'FAILED'], true)) {
            $terminalStatus = $verifiedStatus === 'FAILED' ? 'failed' : 'expired';
            if ($payment->status === 'pending') {
                $this->markSingleFcGatewayPaymentTerminal(
                    $payment,
                    ['source' => $source, 'data' => $verified],
                    $terminalStatus
                );
            }

            return $terminalStatus;
        }

        return 'pending';
    }

    /**
     * Tentukan jeda polling adaptif agar transaksi yang baru dibuat dicek sangat cepat (5 dtk)
     * sementara transaksi pending lama tidak memboroskan request API.
     */
    private function resolvePendingPollCooldownSeconds(Payment $payment): int
    {
        $createdAt = $payment->created_at;
        if (! $createdAt) {
            return 10;
        }

        $ageMinutes = $createdAt->diffInMinutes(now());
        if ($ageMinutes <= 30) {
            return 5;
        }

        if ($ageMinutes <= 180) {
            return 20;
        }

        return 60;
    }

    private function findFcGatewayPayment(string $incomingOrderId, string $incomingTxId): ?Payment
    {
        if ($incomingOrderId !== '') {
            /** @var Payment|null $byRef */
            $byRef = Payment::query()
                ->with('order')
                ->where('gateway', 'fcgateway')
                ->where(function ($q) use ($incomingOrderId): void {
                    $q->where('payment_reference', $incomingOrderId)
                        ->orWhere('external_id', $incomingOrderId);
                })
                ->latest('id')
                ->first();

            if ($byRef) {
                return $byRef;
            }
        }

        if ($incomingTxId !== '') {
            /** @var Payment|null $byTxId */
            $byTxId = Payment::query()
                ->with('order')
                ->where('gateway', 'fcgateway')
                ->where('gateway_transaction_id', $incomingTxId)
                ->latest('id')
                ->first();

            if ($byTxId) {
                return $byTxId;
            }
        }

        if ($incomingOrderId !== '') {
            $order = Order::where('order_number', $incomingOrderId)->first();
            if ($order) {
                /** @var Payment|null $byOrder */
                $byOrder = $order->payments()
                    ->with('order')
                    ->where('gateway', 'fcgateway')
                    ->latest('id')
                    ->first();

                if ($byOrder) {
                    return $byOrder;
                }
            }
        }

        return null;
    }

    /**
     * Selesaikan settlement transaksi FCGateway yang telah diverifikasi PAID secara atomik dan idempoten.
     *
     * @param  array<string, mixed>  $webhookPayload
     * @param  array<string, mixed>  $verifiedData
     * @return array{
     *     already_paid: bool,
     *     order: Order,
     *     payment: Payment
     * }
     */
    private function settleVerifiedFcGatewayPayment(
        Payment $payment,
        array $webhookPayload,
        array $verifiedData
    ): array {
        $alreadyPaid = false;
        $previousOrderStatus = 'pending';
        /** @var Payment|null $settledPayment */
        $settledPayment = null;

        /** @var Order $updatedOrder */
        $updatedOrder = DB::transaction(function () use (
            $payment,
            $webhookPayload,
            $verifiedData,
            &$alreadyPaid,
            &$previousOrderStatus,
            &$settledPayment
        ): Order {
            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            /** @var Order $lockedOrder */
            $lockedOrder = Order::whereKey($lockedPayment->order_id)->lockForUpdate()->firstOrFail();

            $previousOrderStatus = $lockedOrder->order_status;

            if ($lockedPayment->status === 'paid') {
                $alreadyPaid = true;
                $settledPayment = $lockedPayment;

                return $lockedOrder->fresh(['table', 'items.options', 'items.servedByUser:id,name', 'latestPayment']) ?? $lockedOrder;
            }

            if ($lockedOrder->order_status === 'cancelled') {
                $lockedPayment->update([
                    'webhook_payload' => $webhookPayload,
                ]);
                $alreadyPaid = true;
                $settledPayment = $lockedPayment->fresh() ?? $lockedPayment;

                return $lockedOrder;
            }

            $lockedActiveItems = $lockedOrder->items()
                ->where('status', 'active')
                ->lockForUpdate()
                ->get();

            $this->ensureLegacySettlementLedgered($lockedOrder);
            $this->menuStockService->confirmOrderStock($lockedOrder);

            $paidAt = now('Asia/Jakarta');
            $rawPaidAt = $verifiedData['paid_at'] ?? $webhookPayload['paid_at'] ?? null;
            if (is_string($rawPaidAt) && trim($rawPaidAt) !== '') {
                try {
                    $paidAt = Carbon::parse($rawPaidAt)->timezone('Asia/Jakarta');
                } catch (\Throwable) {
                }
            }

            $settledAmount = (float) $lockedPayment->amount;
            $feeAmount = isset($verifiedData['admin_fee']) && is_numeric($verifiedData['admin_fee'])
                ? max(0.0, (float) $verifiedData['admin_fee'])
                : (float) $lockedPayment->fee_amount;
            $resolvedReferenceId = $this->firstNonEmptyScalar([
                $verifiedData['reference_id'] ?? null,
                $verifiedData['id'] ?? null,
            ]);
            $resolvedChannel = $this->firstNonEmptyScalar([
                $verifiedData['payment_method'] ?? null,
                $lockedPayment->channel,
                'QRIS',
            ]);

            $lockedPayment->update([
                'status' => 'paid',
                'channel' => strtoupper($resolvedChannel),
                'settled_amount' => $settledAmount,
                'fee_amount' => $feeAmount,
                'paid_at' => $paidAt,
                'gateway_transaction_id' => $resolvedReferenceId !== '' ? $resolvedReferenceId : $lockedPayment->gateway_transaction_id,
                'webhook_payload' => $webhookPayload,
            ]);

            $settledPayment = $lockedPayment->fresh() ?? $lockedPayment;

            $lockedOrder->payments()
                ->where('status', 'pending')
                ->where('id', '!=', $lockedPayment->id)
                ->update(['status' => 'expired']);

            $itemsTotal = $lockedActiveItems->isNotEmpty()
                ? (float) $lockedActiveItems->sum('total_price')
                : (float) $lockedOrder->total_amount;
            $expectedTotal = max((float) $lockedOrder->total_amount, $itemsTotal);
            $totalSettled = $lockedOrder->getSettledAmount();
            $isFullySettled = ($totalSettled + 0.01) >= $expectedTotal;
            $newOrderStatus = $lockedOrder->order_status === 'pending' ? 'processing' : $lockedOrder->order_status;

            $lockedOrder->update([
                'subtotal' => $expectedTotal,
                'total_amount' => $expectedTotal,
                'payment_status' => $isFullySettled ? 'paid' : 'unpaid',
                'payment_method' => 'qris',
                'payment_gateway' => 'fcgateway',
                'payment_channel' => strtoupper($resolvedChannel),
                'paid_at' => $lockedOrder->paid_at ?? $paidAt,
                'payment_reference' => $lockedPayment->payment_reference,
                'order_status' => $newOrderStatus,
            ]);

            $this->allocatePaidStatusToActiveItems(
                $lockedOrder,
                $settledPayment,
                $totalSettled,
                $isFullySettled,
                $paidAt
            );

            $upstreamName = strtoupper($this->firstNonEmptyScalar([
                $verifiedData['gateway'] ?? null,
                'MIDTRANS',
            ]));
            $formattedSettled = number_format($settledAmount, 0, ',', '.');
            $channelLabel = strtoupper($resolvedChannel);

            $notes = $lockedPayment->type === 'additional'
                ? "Pembayaran tambahan {$channelLabel} sebesar Rp {$formattedSettled} terverifikasi otomatis oleh FCGateway ({$upstreamName})."
                : "Pembayaran {$channelLabel} sebesar Rp {$formattedSettled} terverifikasi otomatis oleh FCGateway ({$upstreamName}).";

            OrderStatusHistory::create([
                'order_id' => $lockedOrder->id,
                'user_id' => null,
                'status' => $newOrderStatus,
                'notes' => $notes,
            ]);

            return $lockedOrder->fresh(['table', 'items.options', 'items.servedByUser:id,name', 'latestPayment']) ?? $lockedOrder;
        });

        if (! $alreadyPaid) {
            try {
                event(new OrderStatusUpdated($updatedOrder, $previousOrderStatus, $updatedOrder->order_status));
            } catch (\Throwable) {
            }
        }

        return [
            'already_paid' => $alreadyPaid,
            'order' => $updatedOrder,
            'payment' => $settledPayment ?? $payment,
        ];
    }

    /**
     * Tandai satu transaksi FCGateway sebagai expired/failed dan rilis stok reserved jika tidak ada tagihan pending lain.
     *
     * @param  array<string, mixed>  $webhookPayload
     */
    private function markSingleFcGatewayPaymentTerminal(
        Payment $payment,
        array $webhookPayload,
        string $terminalStatus = 'expired'
    ): ?Order {
        $normalizedStatus = $terminalStatus === 'failed' ? 'failed' : 'expired';

        $updatedOrder = DB::transaction(function () use ($payment, $webhookPayload, $normalizedStatus): ?Order {
            /** @var Payment|null $lockedPayment */
            $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if (! $lockedPayment || $lockedPayment->status !== 'pending') {
                return null;
            }

            /** @var Order|null $lockedOrder */
            $lockedOrder = Order::whereKey($lockedPayment->order_id)->lockForUpdate()->first();
            if (! $lockedOrder || $lockedOrder->order_status === 'cancelled') {
                return null;
            }

            $lockedPayment->update([
                'status' => $normalizedStatus,
                'webhook_payload' => $webhookPayload,
            ]);

            if ($lockedOrder->payment_status === 'paid') {
                return $lockedOrder;
            }

            $hasOtherPending = $lockedOrder->payments()
                ->where('status', 'pending')
                ->where('id', '!=', $lockedPayment->id)
                ->exists();

            if (! $hasOtherPending) {
                if (! $lockedOrder->hasAnySettlement()) {
                    $lockedOrder->update(['payment_status' => 'failed']);
                }
                $this->menuStockService->releaseUnsettledOrderStock($lockedOrder);
            }

            OrderStatusHistory::create([
                'order_id' => $lockedOrder->id,
                'user_id' => null,
                'status' => $lockedOrder->order_status,
                'notes' => $normalizedStatus === 'failed'
                    ? 'Transaksi FCGateway Midtrans ditolak atau dibatalkan.'
                    : 'Transaksi FCGateway Midtrans telah kedaluwarsa.',
            ]);

            return $lockedOrder->fresh(['table', 'latestPayment']);
        });

        if ($updatedOrder instanceof Order) {
            try {
                event(new OrderStatusUpdated($updatedOrder, $updatedOrder->order_status, $updatedOrder->order_status));
            } catch (\Throwable) {
            }
        }

        return $updatedOrder;
    }

    /**
     * Normalisasi status transaksi FCGateway & Midtrans sesuai Monotonic State Machine.
     */
    private function normalizeGatewayState(string $rawStatus, string $fraudStatus = ''): string
    {
        $status = strtoupper(trim($rawStatus));
        $fraud = strtolower(trim($fraudStatus));

        return match ($status) {
            'PAID', 'SETTLEMENT' => 'PAID',
            'CAPTURE' => $fraud === 'challenge' ? 'PENDING' : 'PAID',
            'EXPIRED', 'EXPIRE' => 'EXPIRED',
            'FAILED', 'DENY', 'CANCEL', 'CANCELLED' => 'FAILED',
            default => $status !== '' ? $status : 'PENDING',
        };
    }

    /**
     * @param  list<mixed>  $candidates
     */
    private function firstNonEmptyScalar(array $candidates): string
    {
        foreach ($candidates as $value) {
            if (is_scalar($value)) {
                $trimmed = trim((string) $value);
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }
        }

        return '';
    }

    private function generateUniquePaymentReference(string $orderNumber): string
    {
        do {
            $candidate = 'PAY-'.substr(preg_replace('/[^A-Z0-9]/', '', strtoupper($orderNumber)) ?: 'SO', -6).'-'.strtoupper(Str::random(6));
        } while (Payment::where('payment_reference', $candidate)->exists());

        return $candidate;
    }

    /**
     * Tandai status pembayaran pada baris `order_items` secara deterministik:
     * - Jika seluruh tagihan pesanan lunas: seluruh item aktif ditandai `paid`.
     * - Jika baru sebagian terbayar (misal susulan masuk bersamaan): alokasi berurutan berdasarkan batch & ID.
     */
    private function allocatePaidStatusToActiveItems(
        Order $order,
        ?Payment $settledPayment,
        float $totalPaidAmount,
        bool $isFullySettled,
        CarbonInterface $paidAt
    ): void {
        if ($isFullySettled) {
            $order->items()
                ->where('status', 'active')
                ->where('payment_status', '!=', OrderItem::PAYMENT_PAID)
                ->update([
                    'payment_status' => OrderItem::PAYMENT_PAID,
                    'payment_id' => $settledPayment?->id,
                    'paid_at' => $paidAt,
                ]);

            return;
        }

        $activeItems = $order->items()
            ->where('status', 'active')
            ->orderBy('batch_number', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $alreadyPaidTotal = (float) $activeItems
            ->where('payment_status', OrderItem::PAYMENT_PAID)
            ->sum('total_price');
        $remainingBudget = max(0.0, $totalPaidAmount - $alreadyPaidTotal);

        foreach ($activeItems as $item) {
            if ($item->isPaid()) {
                continue;
            }

            $itemTotal = (float) $item->total_price;
            if ($remainingBudget + 0.01 >= $itemTotal) {
                $remainingBudget = max(0.0, $remainingBudget - $itemTotal);
                $item->update([
                    'payment_status' => OrderItem::PAYMENT_PAID,
                    'payment_id' => $settledPayment?->id,
                    'paid_at' => $paidAt,
                ]);
            } else {
                break;
            }
        }
    }
}
