<?php

namespace App\Jobs;

use App\Models\PaymentProof;
use App\Services\PaymentProof\PaymentProofSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Job sinkronisasi satu bukti pembayaran ke object storage.
 *
 * ShouldBeUnique + idempotensi di PaymentProofSyncService memastikan satu file
 * tidak diproses ganda, termasuk ketika command dan job berjalan bersamaan.
 */
class SyncPaymentProofToObjectStorage implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries;

    public int $timeout;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $paymentProofId)
    {
        $this->tries = max((int) config('registration.payment_proof_sync.max_attempts', 8), 1);
        $this->timeout = (int) config('registration.payment_proof_sync.timeout', 60);
    }

    public function uniqueId(): string
    {
        return 'payment-proof-sync-'.$this->paymentProofId;
    }

    /**
     * Exponential backoff per percobaan: 60, 300, 900, 3600, 3600, ...
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        $steps = (array) config('registration.payment_proof_sync.backoff', [60, 300, 900, 3600]);

        if ($steps === []) {
            $steps = [60];
        }

        $backoff = [];
        for ($i = 0; $i < $this->tries; $i++) {
            $backoff[] = (int) $steps[min($i, count($steps) - 1)];
        }

        return $backoff;
    }

    public function handle(PaymentProofSyncService $sync): void
    {
        $proof = PaymentProof::query()->find($this->paymentProofId);

        if ($proof === null || ! $proof->needsSync()) {
            return;
        }

        if (! $sync->sync($proof)) {
            // Lempar agar queue menjadwalkan ulang memakai backoff() di atas.
            throw new RuntimeException("Sinkronisasi bukti pembayaran #{$this->paymentProofId} belum berhasil.");
        }
    }

    public function failed(?\Throwable $e = null): void
    {
        Log::error('Job sinkronisasi bukti pembayaran gagal final.', [
            'payment_proof_id' => $this->paymentProofId,
            'error' => $e?->getMessage(),
        ]);
    }
}
