<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Fallback sinkronisasi status pembayaran QRIS FCGateway setiap menit
Schedule::command('payments:sync-fcgateway --limit=25')
    ->everyMinute()
    ->withoutOverlapping();
