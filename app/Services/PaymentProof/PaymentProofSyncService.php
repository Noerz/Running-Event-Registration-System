<?php

namespace App\Services\PaymentProof;

use App\Models\PaymentProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Sinkronisasi bukti pembayaran dari Local Storage ke object storage (File Aligator).
 *
 * Prinsip:
 * - Idempotent: file yang sudah remote_status = uploaded dilewati.
 * - Aman untuk eksekusi bersamaan: klaim baris dilakukan atomik lewat UPDATE
 *   bersyarat, sehingga satu file hanya diproses satu worker.
 * - File lokal tidak pernah dihapus di sini; penghapusan hanya terjadi saat
 *   bukti pembayaran memang dihapus (dan object storage sudah punya salinan).
 */
class PaymentProofSyncService
{
    public function __construct(
        protected PaymentProofService $proofs
    ) {}

    /**
     * Cek ketersediaan object storage. Exception dari disk dianggap tidak tersedia.
     */
    public function remoteAvailable(): bool
    {
        $disk = $this->proofs->remoteDiskName();

        try {
            // Adapter FileGator memanggil API info(); file tidak ada tetap berarti
            // layanan hidup, sedangkan gangguan koneksi akan melempar exception.
            Storage::disk($disk)->exists('payment-proofs/.health-probe');

            return true;
        } catch (Throwable $e) {
            Log::warning('Object storage tidak tersedia.', [
                'disk' => $disk,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Ambil klaim sinkronisasi secara atomik. Null bila tidak ada yang perlu dikerjakan.
     */
    public function claim(PaymentProof $proof): ?PaymentProof
    {
        if (! $proof->needsSync()) {
            return null;
        }

        $timeout = (int) config('registration.payment_proof_sync.timeout', 120);
        $staleBefore = now()->subSeconds($timeout * 2);

        $claimed = PaymentProof::query()
            ->whereKey($proof->getKey())
            ->where('sync_status', '!=', PaymentProof::SYNC_SYNCED)
            ->whereNotNull('local_key')
            ->where(function ($query) use ($staleBefore) {
                $query->where('sync_status', '!=', PaymentProof::SYNC_SYNCING)
                    ->orWhere('last_sync_attempt_at', '<', $staleBefore);
            })
            ->update([
                'sync_status' => PaymentProof::SYNC_SYNCING,
                'last_sync_attempt_at' => now(),
                'sync_attempts' => DB::raw('sync_attempts + 1'),
            ]);

        if ($claimed === 0) {
            return null;
        }

        return $proof->refresh();
    }

    /**
     * Sinkronkan satu file. Mengembalikan true bila file kini ada di object storage.
     */
    public function sync(PaymentProof $proof): bool
    {
        $claimed = $this->claim($proof);

        if ($claimed === null) {
            return $proof->remote_status === PaymentProof::STATUS_UPLOADED;
        }

        $localDisk = $this->proofs->localDiskName();
        $remoteDisk = $this->proofs->remoteDiskName();
        $key = $claimed->local_key;

        Log::info('Mulai sinkronisasi bukti pembayaran ke object storage.', [
            'payment_proof_id' => $claimed->getKey(),
            'local_key' => $key,
            'attempt' => $claimed->sync_attempts,
        ]);

        try {
            if (! Storage::disk($localDisk)->exists($key)) {
                throw new \RuntimeException("Salinan lokal tidak ditemukan: {$key}");
            }

            $handle = Storage::disk($localDisk)->readStream($key);

            if (! is_resource($handle)) {
                throw new \RuntimeException("Gagal membuka salinan lokal: {$key}");
            }

            try {
                Storage::disk($remoteDisk)->writeStream($claimed->remote_key ?: $key, $handle);
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }

            $remoteKey = $claimed->remote_key ?: $key;

            if (! Storage::disk($remoteDisk)->exists($remoteKey)) {
                throw new \RuntimeException("File tidak terverifikasi di object storage: {$remoteKey}");
            }

            $claimed->forceFill([
                'remote_key' => $remoteKey,
                'remote_status' => PaymentProof::STATUS_UPLOADED,
                'sync_status' => PaymentProof::SYNC_SYNCED,
                'synced_at' => now(),
                'last_error' => null,
                'storage_disk' => $remoteDisk,
            ])->save();

            Log::info('Sinkronisasi bukti pembayaran berhasil.', [
                'payment_proof_id' => $claimed->getKey(),
                'remote_key' => $remoteKey,
                'attempt' => $claimed->sync_attempts,
            ]);

            return true;
        } catch (Throwable $e) {
            $maxAttempts = (int) config('registration.payment_proof_sync.max_attempts', 8);
            $exhausted = $claimed->sync_attempts >= $maxAttempts;

            $claimed->forceFill([
                'remote_status' => PaymentProof::STATUS_FAILED,
                'sync_status' => $exhausted ? PaymentProof::SYNC_FAILED : PaymentProof::SYNC_PENDING,
                'last_error' => mb_substr($e->getMessage(), 0, 1000),
            ])->save();

            Log::error('Sinkronisasi bukti pembayaran gagal.', [
                'payment_proof_id' => $claimed->getKey(),
                'local_key' => $key,
                'attempt' => $claimed->sync_attempts,
                'max_attempts' => $maxAttempts,
                'exhausted' => $exhausted,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Jeda retry (detik) untuk percobaan ke-$attempt dengan exponential backoff.
     */
    public function backoffFor(int $attempt): int
    {
        $steps = (array) config('registration.payment_proof_sync.backoff', [60, 300, 900, 3600]);

        if ($steps === []) {
            return 60;
        }

        return (int) $steps[min(max($attempt - 1, 0), count($steps) - 1)];
    }
}
