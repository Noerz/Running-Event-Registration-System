<?php

namespace App\Services\PaymentProof;

use App\Models\Payment;
use App\Models\PaymentProof;
use App\Services\ObjectStorage\Exceptions\FileNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PaymentProofService
{
    public function __construct(
        protected PaymentProofValidator $validator
    ) {}

    /**
     * Nama disk yang aktif. Bila $recordDisk diisi (kolom payment_proofs.storage_disk),
     * disk itu yang dipakai agar file lama tetap terbaca setelah disk default diganti.
     */
    public function diskName(?string $recordDisk = null): string
    {
        if (filled($recordDisk)) {
            return (string) $recordDisk;
        }

        return (string) config('registration.payment_proof_disk', 'local');
    }

    /**
     * Disk object storage (File Aligator) sebagai storage utama.
     */
    public function remoteDiskName(): string
    {
        return (string) config('registration.payment_proof_remote_disk', 'object_storage');
    }

    /**
     * Disk lokal untuk salinan cadangan sekaligus temporary storage.
     */
    public function localDiskName(): string
    {
        return (string) config('registration.payment_proof_local_disk', 'local');
    }

    public function disk(?string $recordDisk = null): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk($this->diskName($recordDisk));
    }

    /**
     * Nama disk asal sebuah record bukti pembayaran (null = disk default).
     */
    public function diskForPayment(Payment $payment): ?string
    {
        return $payment->proof?->storage_disk
            ?? $payment->proofs()->latest('id')->value('storage_disk');
    }

    /**
     * Validasi dan upload file bukti pembayaran ke kedua storage (dual storage).
     *
     * - Local Storage selalu ditulis lebih dulu sebagai cadangan/temporary storage.
     * - Object Storage (File Aligator) ditulis setelahnya dan tetap menjadi lokasi utama.
     * - Kegagalan salah satu storage tidak menggagalkan proses selama storage lain berhasil.
     * - Status tiap storage dicatat terpisah dan file yang gagal ke File Aligator masuk
     *   antrean sinkronisasi (sync_status = pending).
     *
     * @return array{path: string, disk: string, storage_disk: string, local_key: ?string, local_status: string, remote_key: ?string, remote_status: string, sync_status: string, file_name: string, file_extension: string, mime_type: string, file_size: int, file_url: ?string, metadata: array}
     */
    public function uploadFile(UploadedFile $file, ?string $fullName = null, ?string $phone = null): array
    {
        $this->validator->validate($file);

        $localDisk = $this->localDiskName();
        $remoteDisk = $this->remoteDiskName();
        $safeFilename = $this->validator->generateSafeFilename($file, $fullName, $phone);
        $path = 'payment-proofs/'.$safeFilename;

        $localError = null;
        $remoteError = null;

        $localOk = $this->tryWrite($localDisk, $path, $file, 'local', $localError);
        $remoteOk = $remoteDisk === $localDisk
            ? $localOk
            : $this->tryWrite($remoteDisk, $path, $file, 'remote', $remoteError);

        if (! $localOk && ! $remoteOk) {
            throw new RuntimeException('Gagal mengunggah bukti pembayaran: '.($remoteError ?? $localError ?? 'storage tidak tersedia'));
        }

        // Storage utama tetap object storage; bila gagal, file dibaca dari salinan lokal.
        $primaryDisk = $remoteOk ? $remoteDisk : $localDisk;

        return [
            'path' => $path,
            'disk' => $primaryDisk,
            'storage_disk' => $primaryDisk,
            'local_key' => $localOk ? $path : null,
            'local_status' => $localOk ? PaymentProof::STATUS_UPLOADED : PaymentProof::STATUS_FAILED,
            'remote_key' => $path,
            'remote_status' => $remoteOk ? PaymentProof::STATUS_UPLOADED : PaymentProof::STATUS_FAILED,
            'sync_status' => $remoteOk ? PaymentProof::SYNC_SYNCED : PaymentProof::SYNC_PENDING,
            'file_name' => $safeFilename,
            'file_extension' => strtolower($file->getClientOriginalExtension() ?: 'jpg'),
            'mime_type' => (string) ($file->getMimeType() ?: 'application/octet-stream'),
            'file_size' => (int) ($file->getSize() ?: 0),
            'file_url' => null,
            'metadata' => array_filter([
                'local_error' => $localError,
                'remote_error' => $remoteError,
            ]),
        ];
    }

    /**
     * Tulis ke satu disk tanpa melempar exception; hasil dicatat per storage.
     * ponytail: salinan lokal tidak dipulihkan dari remote bila penulisan lokal gagal.
     */
    protected function tryWrite(string $diskName, string $path, UploadedFile $file, string $role, ?string &$error = null): bool
    {
        try {
            $this->writeToDisk($diskName, $path, $file);

            Log::info('Upload bukti pembayaran berhasil.', [
                'storage' => $role,
                'disk' => $diskName,
                'target_path' => $path,
            ]);

            return true;
        } catch (Throwable $e) {
            $error = $e->getMessage();

            Log::error('Upload bukti pembayaran gagal pada storage.', [
                'storage' => $role,
                'disk' => $diskName,
                'target_path' => $path,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Tulis file ke disk tertentu memakai stream (hemat memori untuk file besar).
     */
    protected function writeToDisk(string $diskName, string $path, UploadedFile $file): void
    {
        $handle = @fopen($file->getRealPath(), 'rb');
        if ($handle === false) {
            throw new RuntimeException('File bukti pembayaran tidak dapat dibaca.');
        }

        try {
            $this->disk($diskName)->writeStream($path, $handle);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    /**
     * Menyimpan baris metadata ke tabel payment_proofs.
     * Status tiap storage dicatat terpisah agar kegagalan salah satu storage
     * tidak menutupi status storage lainnya.
     */
    public function recordMetadata(Payment $payment, array $uploaded): PaymentProof
    {
        $remoteUploaded = ($uploaded['remote_status'] ?? '') === PaymentProof::STATUS_UPLOADED;

        return PaymentProof::create([
            'payment_id' => $payment->getKey(),
            'storage_disk' => $uploaded['disk'] ?? $this->diskName(),
            'object_key' => $uploaded['path'],
            'local_key' => $uploaded['local_key'] ?? null,
            'local_status' => $uploaded['local_status'] ?? PaymentProof::STATUS_PENDING,
            'remote_key' => $uploaded['remote_key'] ?? null,
            'remote_status' => $uploaded['remote_status'] ?? PaymentProof::STATUS_PENDING,
            'sync_status' => $uploaded['sync_status'] ?? PaymentProof::SYNC_PENDING,
            'synced_at' => $remoteUploaded ? now() : null,
            'last_error' => $this->summarizeError($uploaded['metadata'] ?? []),
            'file_name' => $uploaded['file_name'] ?? basename($uploaded['path']),
            'file_extension' => $uploaded['file_extension'] ?? pathinfo($uploaded['path'], PATHINFO_EXTENSION),
            'mime_type' => $uploaded['mime_type'] ?? 'image/jpeg',
            'file_size' => (int) ($uploaded['file_size'] ?? 0),
            'file_url' => $uploaded['file_url'] ?? null,
            'metadata' => $uploaded['metadata'] ?? null,
        ]);
    }

    /**
     * Ringkas error per storage menjadi satu pesan untuk kolom last_error.
     */
    protected function summarizeError(array $metadata): ?string
    {
        $parts = [];

        foreach (['local_error', 'remote_error'] as $key) {
            if (filled($metadata[$key] ?? null)) {
                $parts[] = $key.': '.$metadata[$key];
            }
        }

        return $parts === [] ? null : implode(' | ', $parts);
    }

    /**
     * Hapus objek fisik dari storage. Bersifat aman (tidak melempar exception).
     * Dicoba pada disk asal, disk object storage, lalu disk lokal, karena file bisa
     * tersimpan di lebih dari satu storage (dual storage).
     */
    public function deleteObject(?string $key, ?string $disk = null): void
    {
        if (blank($key)) {
            return;
        }

        $candidates = array_unique(array_filter([
            $this->diskName($disk),
            $this->remoteDiskName(),
            $this->localDiskName(),
        ]));

        foreach ($candidates as $candidate) {
            try {
                $this->disk($candidate)->delete($key);
            } catch (Throwable $e) {
                Log::warning('Gagal menghapus file dari storage.', [
                    'key' => $key,
                    'disk' => $candidate,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Hapus salinan file pada masing-masing storage sesuai kolomnya sendiri.
     * Record lama (sebelum dual storage) hanya punya object_key + storage_disk,
     * sehingga jalur itu tetap dipakai sebagai fallback.
     * File lokal hanya dihapus bila object storage sudah punya salinannya,
     * supaya tidak ada file yang hilang saat sinkronisasi belum selesai.
     */
    public function deleteProof(PaymentProof $proof): void
    {
        $remoteKey = $proof->remote_key ?: ($proof->storage_disk === $this->remoteDiskName() ? $proof->object_key : null);
        $localKey = $proof->local_key ?: ($proof->storage_disk !== $this->remoteDiskName() ? $proof->object_key : null);

        $remoteUploaded = $proof->remote_status === PaymentProof::STATUS_UPLOADED;

        $this->deleteFrom($this->remoteDiskName(), $remoteKey);

        if ($remoteUploaded || blank($remoteKey)) {
            $this->deleteFrom($this->localDiskName(), $localKey);
        }
    }

    /**
     * Hapus satu objek pada disk tertentu tanpa melempar exception.
     */
    protected function deleteFrom(string $diskName, ?string $key): void
    {
        if (blank($key)) {
            return;
        }

        try {
            $this->disk($diskName)->delete($key);
        } catch (Throwable $e) {
            Log::warning('Gagal menghapus file dari storage.', [
                'key' => $key,
                'disk' => $diskName,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Hapus bukti pembayaran milik Payment (file storage dan record DB).
     * Setiap file dihapus pada disk asalnya masing-masing.
     */
    public function delete(Payment $payment): void
    {
        $proofs = $payment->proofs()->get();

        // Data lama bisa punya payment_proof tanpa baris payment_proofs.
        $orphanKey = $payment->payment_proof;
        $orphanDisk = $proofs->firstWhere('object_key', $orphanKey)?->storage_disk;

        $payment->proofs()->delete();
        $payment->update(['payment_proof' => '']);

        foreach ($proofs as $proof) {
            $this->deleteProof($proof);
        }

        if (filled($orphanKey) && ! $proofs->contains('object_key', $orphanKey)) {
            $this->deleteObject($orphanKey, $orphanDisk);
        }
    }

    /**
     * Stream response untuk melihat (inline preview) file.
     */
    public function response(string $path, ?string $disk = null): StreamedResponse
    {
        return $this->stream($path, false, null, $disk);
    }

    /**
     * Stream response untuk mengunduh (attachment) file.
     */
    public function download(string $path, ?string $name = null, ?string $disk = null): StreamedResponse
    {
        return $this->stream($path, true, $name, $disk);
    }

    /**
     * Bangun streamed response; lempar FileNotFoundException bila objek tidak ada
     * agar controller bisa mengembalikan 404, bukan 500.
     */
    protected function stream(string $path, bool $attachment, ?string $name = null, ?string $disk = null): StreamedResponse
    {
        $readable = $this->readableDisk($path, $disk);

        if ($readable === null) {
            throw new FileNotFoundException($path);
        }

        /** @var \Illuminate\Filesystem\FilesystemAdapter $diskInstance */
        $diskInstance = $this->disk($readable);

        return $attachment
            ? $diskInstance->download($path, $name)
            : $diskInstance->response($path);
    }

    /**
     * Disk pertama yang benar-benar punya file: disk asal, lalu object storage,
     * lalu salinan lokal. Urutan ini menjaga preview tetap jalan walau salah satu
     * storage sedang gangguan.
     */
    public function readableDisk(string $path, ?string $disk = null): ?string
    {
        $candidates = array_unique(array_filter([
            $this->diskName($disk),
            $this->remoteDiskName(),
            $this->localDiskName(),
        ]));

        foreach ($candidates as $candidate) {
            if ($this->exists($path, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Cek apakah file ada pada storage.
     */
    public function exists(?string $key, ?string $disk = null): bool
    {
        if (blank($key)) {
            return false;
        }

        try {
            return $this->disk($disk)->exists($key);
        } catch (Throwable $e) {
            Log::warning('Gagal memeriksa keberadaan file pada storage.', [
                'key' => $key,
                'disk' => $this->diskName($disk),
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
