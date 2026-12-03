<?php

namespace Tests\Feature;

use App\Models\PaymentProof;
use App\Models\Participant;
use App\Services\PaymentProof\PaymentProofService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithRegistration;
use Tests\TestCase;

/**
 * Saat disk default diganti (object_storage -> local), file lama harus tetap
 * terbaca dan terhapus lewat disk asal yang tercatat di payment_proofs.storage_disk.
 */
class PaymentProofDiskFallbackTest extends TestCase
{
    use InteractsWithRegistration, RefreshDatabase;

    public function test_record_disk_is_used_after_default_disk_switch(): void
    {
        Storage::fake('local');
        Storage::fake('object_storage');

        $service = app(PaymentProofService::class);
        $event = $this->createOpenEvent();
        $category = $event->raceCategories->firstWhere('code', '10K');

        $participant = Participant::create([
            'event_id' => $event->getKey(),
            'race_category_id' => $category->getKey(),
            'registration_code' => 'REG-2026-00001',
            'full_name' => 'Budi Santoso',
            'phone' => '6281234567890',
            'email' => 'budi@example.com',
            'gender' => 'male',
            'birth_place' => 'Bandung',
            'birth_date' => '1995-05-17',
            'age' => 30,
            'address' => 'Jl. Merdeka No. 10',
            'city' => 'Bandung',
            'province' => 'Jawa Barat',
            'jersey_size' => 'L',
            'emergency_contact_name' => 'Siti',
            'emergency_contact_phone' => '6281200000000',
            'registration_status' => 'pending',
        ]);

        $payment = $participant->payment()->create([
            'payment_method' => 'transfer_bank',
            'amount' => 100000,
            'payment_proof' => 'payment-proofs/proof-a.jpg',
        ]);

        PaymentProof::create([
            'payment_id' => $payment->getKey(),
            'storage_disk' => 'local',
            'object_key' => 'payment-proofs/proof-a.jpg',
            'file_name' => 'proof-a.jpg',
            'file_extension' => 'jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 10,
        ]);

        Storage::disk('local')->put('payment-proofs/proof-a.jpg', 'x');

        // Default disk dipindah ke object_storage (FileGator sedang mati).
        Config::set('registration.payment_proof_disk', 'object_storage');

        $this->assertSame('local', $service->diskForPayment($payment->fresh()));
        $this->assertTrue($service->exists('payment-proofs/proof-a.jpg', 'local'));
        $this->assertSame('local', $service->readableDisk('payment-proofs/proof-a.jpg', 'object_storage'));

        $service->delete($payment->fresh());

        Storage::disk('local')->assertMissing('payment-proofs/proof-a.jpg');
        $this->assertSame(0, PaymentProof::query()->where('payment_id', $payment->getKey())->count());
    }

    public function test_upload_falls_back_to_backup_disk_when_primary_disk_fails(): void
    {
        Storage::fake('local');

        // Disk utama tidak terdaftar -> Storage::disk() melempar exception,
        // meniru FileGator yang sedang mati.
        Config::set('registration.payment_proof_disk', 'disk-yang-tidak-ada');
        Config::set('registration.payment_proof_fallback_disk', 'local');

        $service = app(PaymentProofService::class);
        $file = UploadedFile::fake()->create('bukti.jpg', 100, 'image/jpeg');

        $uploaded = $service->uploadFile($file, 'Budi Santoso', '081234567890');

        $this->assertSame('local', $uploaded['disk']);
        Storage::disk('local')->assertExists($uploaded['path']);
    }
}
