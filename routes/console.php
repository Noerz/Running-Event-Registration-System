<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Batalkan pendaftaran pending yang tidak kunjung diverifikasi,
// agar slot kuota kembali tersedia.
Schedule::command('participants:expire-pending')
    ->daily()
    ->environments(['production', 'staging']);

// Pemrosesan antrean email & job pada shared hosting tanpa supervisor daemon.
// Dijalankan via cPanel cron (* * * * * php artisan schedule:run).
Schedule::command('queue:work --stop-when-empty --max-time=50')
    ->everyMinute()
    ->withoutOverlapping();

// Sinkronisasi bukti pembayaran dari Local Storage ke File Aligator. Berjalan
// hanya bila object storage terdeteksi tersedia; job yang gagal di-retry
// dengan exponential backoff oleh queue.
Schedule::command('payment-proofs:sync')
    ->everyFiveMinutes()
    ->withoutOverlapping();
