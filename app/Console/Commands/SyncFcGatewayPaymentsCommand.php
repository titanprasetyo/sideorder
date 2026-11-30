<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\Payments\PaymentService;
use Illuminate\Console\Command;

class SyncFcGatewayPaymentsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'payments:sync-fcgateway
        {--order= : Nomor pesanan spesifik (contoh: SO-20261128-FILC)}
        {--limit=25 : Maksimal transaksi pending yang diperiksa per eksekusi}
        {--force : Abaikan throttle cache saat memeriksa status ke FCGateway}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sinkronisasi status pembayaran QRIS FCGateway secara server-to-server (fallback otomatis selain webhook).';

    public function handle(PaymentService $paymentService): int
    {
        if (! $paymentService->isFcGatewayConfigured()) {
            $this->warn('FCGateway belum dikonfigurasi (FCGATEWAY_ENABLED / FCGATEWAY_API_KEY). Hanya memeriksa kedaluwarsa lokal.');
            $paymentService->expireOverduePendingPayments();

            return self::SUCCESS;
        }

        $rawOrderOption = $this->option('order');
        $orderNumber = is_string($rawOrderOption) ? trim($rawOrderOption) : '';

        if ($orderNumber !== '') {
            $order = Order::where('order_number', $orderNumber)->first();
            if (! $order) {
                $this->error("Pesanan #{$orderNumber} tidak ditemukan.");

                return self::FAILURE;
            }

            $result = $paymentService->forceCheckOrderPaymentStatus($order);
            if ($result['status'] === 'paid') {
                $this->info($result['message']);
            } elseif (in_array($result['status'], ['unavailable', 'not_applicable'], true)) {
                $this->warn($result['message']);
            } else {
                $this->line($result['message']);
            }

            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        $force = (bool) $this->option('force');

        $summary = $paymentService->syncPendingFcGatewayPayments($force, $limit);

        if ($summary['skipped_throttle']) {
            $this->line('Sinkronisasi dilewati karena baru saja berjalan dalam beberapa detik terakhir (gunakan --force untuk memaksa).');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Sinkronisasi FCGateway selesai | Dicek: %d | Lunas: %d | Pending: %d | Expired: %d | Gagal: %d | Error/404: %d',
            $summary['checked'],
            $summary['settled'],
            $summary['pending'],
            $summary['expired'],
            $summary['failed'],
            $summary['errors'],
        ));

        return self::SUCCESS;
    }
}
