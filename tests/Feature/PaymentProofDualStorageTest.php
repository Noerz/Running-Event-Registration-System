<?php

namespace Tests\Feature;

use App\Jobs\SyncPaymentProofToObjectStorage;
use App\Models\PaymentProof;
use App\Services\PaymentProof\PaymentProofService;
use App\Services\PaymentProof\PaymentProofSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithRegistration;
use Tests\TestCase;

/**
 * Skenario dual storage: File Aligator (object_storage) sebagai storage utama,
 * Local Storage sebagai salinan cadangan sekaligus temporary storage, plus
 * sinkronisasi otomatis ketika File Aligator pulih.
 */
class PaymentProofDualStorageTest extends TestCase
{
    use InteractsWithRegistration, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('registration.payment_proof_remote_disk', 'object_storage');
        Config::set('registration.payment_proof_local_disk', 'local');
        Config::set('registration.payment_proof_disk', 'object_storage');
        Config::set('registration.payment_proof_fallback_disk', 'local');

        Storage::fake('local');
        Storage::fake('object_storage');
    }

    protected function proofFile(): UploadedFile
    {
        // create() agar tidak bergantung pada ekstensi GD.
        return UploadedFile::fake()->create('bukti.jpg', 20, 'image/jpeg');
    }

    protected function makePayment(): PaymentProof
    {
        $event = $this->createOpenEvent();
        $category = $event->raceCategories->firstWhere('code', '10K');
        $participant = $this->createPendingParticipant($event, $category);

        return new PaymentProof(['payment_id' => $participant->payment->getKey()]);
    }

    public function test_scenario_a_file_is_written_to_both_storages(): void
    {
        $service = app(PaymentProofService::class);

        $uploaded = $service->uploadFile($this->proofFile(), 'Budi Santoso', '081234567890');

        Storage::disk('local')->assertExists($uploaded['local_key']);
        Storage::disk('object_storage')->assertExists($uploaded['remote_key']);

        $this->assertSame(PaymentProof::STATUS_UPLOADED, $uploaded['local_status']);
        $this->assertSame(PaymentProof::STATUS_UPLOADED, $uploaded['remote_status']);
        $this->assertSame(PaymentProof::SYNC_SYNCED, $uploaded['sync_status']);
        $this->assertSame('object_storage', $uploaded['disk']);
    }

    public function test_scenario_a_status_is_recorded_per_storage(): void
    {
        $service = app(PaymentProofService::class);
        $event = $this->createOpenEvent();
        $category = $event->raceCategories->firstWhere('code', '10K');
        $participant = $this->createPendingParticipant($event, $category);
        $payment = $participant->payment;

        $uploaded = $service->uploadFile($this->proofFile(), $participant->full_name, $participant->phone);
        $proof = $service->recordMetadata($payment, $uploaded);

        $this->assertSame($uploaded['local_key'], $proof->local_key);
        $this->assertSame($uploaded['remote_key'], $proof->remote_key);
        $this->assertSame(PaymentProof::STATUS_UPLOADED, $proof->local_status);
        $this->assertSame(PaymentProof::STATUS_UPLOADED, $proof->remote_status);
        $this->assertSame(PaymentProof::SYNC_SYNCED, $proof->sync_status);
        $this->assertNotNull($proof->synced_at);
        $this->assertFalse($proof->needsSync());
    }

    public function test_scenario_b_upload_succeeds_with_local_only_when_remote_is_down(): void
    {
        // Disk remote tidak terdaftar -> meniru File Aligator yang sedang mati.
        Config::set('registration.payment_proof_remote_disk', 'disk-yang-tidak-ada');

        $service = app(PaymentProofService::class);
        $uploaded = $service->uploadFile($this->proofFile(), 'Budi Santoso', '081234567890');

        Storage::disk('local')->assertExists($uploaded['local_key']);

        $this->assertSame('local', $uploaded['disk']);
        $this->assertSame(PaymentProof::STATUS_UPLOADED, $uploaded['local_status']);
        $this->assertSame(PaymentProof::STATUS_FAILED, $uploaded['remote_status']);
        $this->assertSame(PaymentProof::SYNC_PENDING, $uploaded['sync_status']);
        $this->assertArrayHasKey('remote_error', $uploaded['metadata']);
    }

    public function test_scenario_b_upload_fails_only_when_both_storages_fail(): void
    {
        Config::set('registration.payment_proof_remote_disk', 'disk-yang-tidak-ada');
        Config::set('registration.payment_proof_local_disk', 'disk-lokal-tidak-ada');

        $service = app(PaymentProofService::class);

        $this->expectException(\RuntimeException::class);

        $service->uploadFile($this->proofFile(), 'Budi Santoso', '081234567890');
    }

    public function test_scenario_c_sync_uploads_local_copy_to_remote(): void
    {
        $service = app(PaymentProofService::class);
        $proof = $this->proofRecordWithLocalCopy($service);

        $this->assertTrue($proof->needsSync());

        $synced = app(PaymentProofSyncService::class)->sync($proof);

        $this->assertTrue($synced);

        $proof->refresh();
        Storage::disk('object_storage')->assertExists($proof->remote_key);

        $this->assertSame(PaymentProof::STATUS_UPLOADED, $proof->remote_status);
        $this->assertSame(PaymentProof::SYNC_SYNCED, $proof->sync_status);
        $this->assertNotNull($proof->synced_at);
        $this->assertNull($proof->last_error);
        $this->assertSame(1, $proof->sync_attempts);
        $this->assertSame('object_storage', $proof->storage_disk);

        // Salinan lokal tetap ada sebagai backup.
        Storage::disk('local')->assertExists($proof->local_key);
    }

    public function test_scenario_c_sync_is_idempotent(): void
    {
        $service = app(PaymentProofService::class);
        $proof = $this->proofRecordWithLocalCopy($service);
        $sync = app(PaymentProofSyncService::class);

        $this->assertTrue($sync->sync($proof));
        $firstAttempts = $proof->refresh()->sync_attempts;

        // Putaran kedua tidak boleh mengunggah ulang.
        $this->assertTrue($sync->sync($proof));
        $this->assertSame($firstAttempts, $proof->refresh()->sync_attempts);
        $this->assertSame(PaymentProof::SYNC_SYNCED, $proof->refresh()->sync_status);
    }

    public function test_concurrent_sync_only_processes_once(): void
    {
        $service = app(PaymentProofService::class);
        $proof = $this->proofRecordWithLocalCopy($service);
        $sync = app(PaymentProofSyncService::class);

        $this->assertNotNull($sync->claim($proof));

        // Worker lain tidak boleh mendapat klaim atas file yang sama.
        $this->assertNull($sync->claim($proof->fresh()));
        $this->assertSame(PaymentProof::SYNC_SYNCING, $proof->refresh()->sync_status);
    }

    public function test_sync_keeps_local_copy_and_marks_failure_when_remote_errors(): void
    {
        $service = app(PaymentProofService::class);
        $proof = $this->proofRecordWithLocalCopy($service);

        Config::set('registration.payment_proof_remote_disk', 'disk-yang-tidak-ada');

        $this->assertFalse(app(PaymentProofSyncService::class)->sync($proof));

        $proof->refresh();
        Storage::disk('local')->assertExists($proof->local_key);
        $this->assertSame(PaymentProof::SYNC_PENDING, $proof->sync_status);
        $this->assertSame(PaymentProof::STATUS_FAILED, $proof->remote_status);
        $this->assertNotNull($proof->last_error);
        $this->assertSame(1, $proof->sync_attempts);
    }

    public function test_sync_marks_failed_after_max_attempts(): void
    {
        Config::set('registration.payment_proof_sync.max_attempts', 1);
        Config::set('registration.payment_proof_remote_disk', 'disk-yang-tidak-ada');

        $service = app(PaymentProofService::class);
        $proof = $this->proofRecordWithLocalCopy($service);

        app(PaymentProofSyncService::class)->sync($proof);

        $this->assertSame(PaymentProof::SYNC_FAILED, $proof->refresh()->sync_status);
    }

    public function test_backoff_grows_exponentially(): void
    {
        $sync = app(PaymentProofSyncService::class);

        $this->assertSame([60, 300, 900, 3600, 3600], [
            $sync->backoffFor(1),
            $sync->backoffFor(2),
            $sync->backoffFor(3),
            $sync->backoffFor(4),
            $sync->backoffFor(9),
        ]);
    }

    public function test_command_dispatches_sync_jobs_when_remote_available(): void
    {
        Queue::fake();

        $service = app(PaymentProofService::class);
        $proof = $this->proofRecordWithLocalCopy($service);

        $this->artisan('payment-proofs:sync')->assertSuccessful();

        Queue::assertPushed(SyncPaymentProofToObjectStorage::class,
            fn ($job) => $job->paymentProofId === $proof->getKey());
    }

    public function test_command_skips_sync_when_remote_unavailable(): void
    {
        Queue::fake();

        $service = app(PaymentProofService::class);
        $this->proofRecordWithLocalCopy($service);

        Config::set('registration.payment_proof_remote_disk', 'disk-yang-tidak-ada');

        $this->artisan('payment-proofs:sync')->assertSuccessful();

        Queue::assertNotPushed(SyncPaymentProofToObjectStorage::class);
    }

    public function test_job_syncs_proof_and_skips_synced_records(): void
    {
        $service = app(PaymentProofService::class);
        $proof = $this->proofRecordWithLocalCopy($service);

        (new SyncPaymentProofToObjectStorage($proof->getKey()))->handle(app(PaymentProofSyncService::class));

        $proof->refresh();
        $this->assertSame(PaymentProof::SYNC_SYNCED, $proof->sync_status);
        Storage::disk('object_storage')->assertExists($proof->remote_key);

        $attempts = $proof->sync_attempts;

        (new SyncPaymentProofToObjectStorage($proof->getKey()))->handle(app(PaymentProofSyncService::class));

        $this->assertSame($attempts, $proof->refresh()->sync_attempts);
    }

    public function test_delete_removes_both_copies_after_sync(): void
    {
        $service = app(PaymentProofService::class);
        $event = $this->createOpenEvent();
        $category = $event->raceCategories->firstWhere('code', '10K');
        $participant = $this->createPendingParticipant($event, $category);
        $payment = $participant->payment;

        $uploaded = $service->uploadFile($this->proofFile(), $participant->full_name, $participant->phone);
        $service->recordMetadata($payment, $uploaded);

        Storage::disk('local')->assertExists($uploaded['local_key']);
        Storage::disk('object_storage')->assertExists($uploaded['remote_key']);

        $service->delete($payment->fresh());

        Storage::disk('local')->assertMissing($uploaded['local_key']);
        Storage::disk('object_storage')->assertMissing($uploaded['remote_key']);
    }

    public function test_delete_keeps_local_copy_when_never_synced(): void
    {
        Config::set('registration.payment_proof_remote_disk', 'disk-yang-tidak-ada');

        $service = app(PaymentProofService::class);
        $event = $this->createOpenEvent();
        $category = $event->raceCategories->firstWhere('code', '10K');
        $participant = $this->createPendingParticipant($event, $category);
        $payment = $participant->payment;

        $uploaded = $service->uploadFile($this->proofFile(), $participant->full_name, $participant->phone);
        $proof = $service->recordMetadata($payment, $uploaded);

        // Simulasi: penghapusan record saat sinkronisasi belum selesai tidak boleh
        // menghapus salinan lokal yang masih satu-satunya sumber file.
        $service->deleteProof($proof);

        Storage::disk('local')->assertExists($uploaded['local_key']);
    }

    public function test_readable_disk_falls_back_to_local_copy(): void
    {
        $service = app(PaymentProofService::class);
        $proof = $this->proofRecordWithLocalCopy($service);

        $this->assertSame('local', $service->readableDisk($proof->local_key, 'disk-yang-tidak-ada'));
    }

    /**
     * Record yang hanya punya salinan lokal (meniru upload saat File Aligator mati).
     */
    protected function proofRecordWithLocalCopy(PaymentProofService $service): PaymentProof
    {
        $event = $this->createOpenEvent();
        $category = $event->raceCategories->firstWhere('code', '10K');
        $participant = $this->createPendingParticipant($event, $category);

        $key = 'payment-proofs/proof-'.uniqid().'.jpg';
        Storage::disk('local')->put($key, 'binary-image-data');

        return PaymentProof::create([
            'payment_id' => $participant->payment->getKey(),
            'storage_disk' => 'local',
            'object_key' => $key,
            'local_key' => $key,
            'local_status' => PaymentProof::STATUS_UPLOADED,
            'remote_key' => $key,
            'remote_status' => PaymentProof::STATUS_FAILED,
            'sync_status' => PaymentProof::SYNC_PENDING,
            'file_name' => basename($key),
            'file_extension' => 'jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 17,
        ]);
    }
}
