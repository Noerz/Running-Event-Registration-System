<?php

namespace App\Console\Commands;

use App\Jobs\SyncPaymentProofToObjectStorage;
use App\Models\PaymentProof;
use App\Services\PaymentProof\PaymentProofSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Command terjadwal: mendeteksi pulihnya object storage lalu mengantrekan
 * sinkronisasi seluruh bukti pembayaran yang masih hanya tersimpan lokal.
 *
 * Command ini tidak menyentuh file maupun status; klaim atomik dan upload
 * dilakukan oleh PaymentProofSyncService di dalam job, sehingga aman bila
 * scheduler berjalan bersamaan atau aplikasi restart di tengah proses.
 */
class SyncPaymentProofs extends Command
{
    protected $signature = 'payment-proofs:sync {--limit= : Jumlah maksimum file yang diproses}';

    protected $description = 'Sinkronkan bukti pembayaran dari Local Storage ke object storage (File Aligator)';

    public function handle(PaymentProofSyncService $sync): int
    {
        if (! $sync->remoteAvailable()) {
            $this->warn('Object storage belum tersedia; sinkronisasi dilewati.');

            return self::SUCCESS;
        }

        $limit = (int) ($this->option('limit') ?: config('registration.payment_proof_sync.batch_size', 20));
        $maxAttempts = (int) config('registration.payment_proof_sync.max_attempts', 8);

        $pending = PaymentProof::query()
            ->where('sync_status', '!=', PaymentProof::SYNC_SYNCED)
            ->whereNotNull('local_key')
            ->where('remote_status', '!=', PaymentProof::STATUS_UPLOADED)
            ->where('sync_attempts', '<', $maxAttempts)
            ->orderBy('last_sync_attempt_at')
            ->limit($limit)
            ->pluck('id');

        foreach ($pending as $id) {
            SyncPaymentProofToObjectStorage::dispatch($id);
        }

        Log::info('Sinkronisasi bukti pembayaran dijadwalkan.', [
            'dispatched' => $pending->count(),
            'batch_limit' => $limit,
        ]);

        $this->info("Dijadwalkan: {$pending->count()} file.");

        return self::SUCCESS;
    }
}
