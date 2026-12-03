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
     * Validasi dan upload file bukti pembayaran ke storage.
     * Bila disk aktif gagal (mis. FileGator mati) dan disk cadangan dikonfigurasi,
     * file otomatis disimpan ke disk cadangan.
     * Mengembalikan payload metadata file yang baru diunggah.
     *
     * @return array{path: string, disk: string, file_name: string, file_extension: string, mime_type: string, file_size: int, file_url: ?string}
     */
    public function uploadFile(UploadedFile $file, ?string $fullName = null, ?string $phone = null): array
    {
        $this->validator->validate($file);

        $diskName = $this->diskName();
        $safeFilename = $this->validator->generateSafeFilename($file, $fullName, $phone);
        $path = 'payment-proofs/'.$safeFilename;

        try {
            $this->writeToDisk($diskName, $path, $file);
        } catch (Throwable $e) {
            $fallback = (string) config('registration.payment_proof_fallback_disk', '');

            if ($fallback === '' || $fallback === $diskName) {
                Log::error('Gagal mengunggah bukti pembayaran ke storage.', [
                    'disk' => $diskName,
                    'target_path' => $path,
                    'error' => $e->getMessage(),
                ]);

                throw new RuntimeException('Gagal mengunggah bukti pembayaran: '.$e->getMessage(), 0, $e);
            }

            Log::warning('Disk utama gagal, bukti pembayaran disimpan ke disk cadangan.', [
                'failed_disk' => $diskName,
                'fallback_disk' => $fallback,
                'target_path' => $path,
                'error' => $e->getMessage(),
            ]);

            try {
                $this->writeToDisk($fallback, $path, $file);
            } catch (Throwable $fallbackError) {
                Log::error('Gagal mengunggah bukti pembayaran ke disk cadangan.', [
                    'disk' => $fallback,
                    'target_path' => $path,
                    'error' => $fallbackError->getMessage(),
                ]);

                throw new RuntimeException(
                    'Gagal mengunggah bukti pembayaran: '.$fallbackError->getMessage(),
                    0,
                    $fallbackError
                );
            }

            $diskName = $fallback;
        }

        return [
            'path' => $path,
            'disk' => $diskName,
            'file_name' => $safeFilename,
            'file_extension' => strtolower($file->getClientOriginalExtension() ?: 'jpg'),
            'mime_type' => (string) ($file->getMimeType() ?: 'application/octet-stream'),
            'file_size' => (int) ($file->getSize() ?: 0),
            'file_url' => null,
        ];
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
     */
    public function recordMetadata(Payment $payment, array $uploaded): PaymentProof
    {
        return PaymentProof::create([
            'payment_id' => $payment->getKey(),
            'storage_disk' => $uploaded['disk'] ?? $this->diskName(),
            'object_key' => $uploaded['path'],
            'file_name' => $uploaded['file_name'] ?? basename($uploaded['path']),
            'file_extension' => $uploaded['file_extension'] ?? pathinfo($uploaded['path'], PATHINFO_EXTENSION),
            'mime_type' => $uploaded['mime_type'] ?? 'image/jpeg',
            'file_size' => (int) ($uploaded['file_size'] ?? 0),
            'file_url' => $uploaded['file_url'] ?? null,
        ]);
    }

    /**
     * Hapus objek fisik dari storage. Bersifat aman (tidak melempar exception).
     * Dicoba pada disk asal lalu disk cadangan, karena file bisa tersimpan di
     * disk cadangan saat disk utama sedang gagal.
     */
    public function deleteObject(?string $key, ?string $disk = null): void
    {
        if (blank($key)) {
            return;
        }

        $candidates = array_unique(array_filter([
            $this->diskName($disk),
            config('registration.payment_proof_fallback_disk'),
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
     * Hapus bukti pembayaran milik Payment (file storage dan record DB).
     * Setiap file dihapus pada disk asalnya masing-masing.
     */
    public function delete(Payment $payment): void
    {
        $proofs = $payment->proofs()->get(['object_key', 'storage_disk']);

        $keys = $proofs
            ->map(fn ($proof) => ['key' => $proof->object_key, 'disk' => $proof->storage_disk])
            ->all();

        if ($payment->payment_proof) {
            $disk = $proofs->firstWhere('object_key', $payment->payment_proof)?->storage_disk;
            $keys[] = ['key' => $payment->payment_proof, 'disk' => $disk];
        }

        $payment->proofs()->delete();
        $payment->update(['payment_proof' => '']);

        foreach ($keys as $item) {
            $this->deleteObject($item['key'], $item['disk']);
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
     * Disk pertama yang benar-benar punya file: disk asal, lalu disk cadangan.
     */
    public function readableDisk(string $path, ?string $disk = null): ?string
    {
        foreach (array_unique(array_filter([$this->diskName($disk), config('registration.payment_proof_fallback_disk')])) as $candidate) {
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
