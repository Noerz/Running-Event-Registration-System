<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_proofs', function (Blueprint $table) {
            // Salinan cadangan (Local Storage).
            $table->string('local_key', 255)->nullable()->after('object_key');
            $table->string('local_status', 20)->default('pending')->after('local_key');

            // Lokasi file pada object storage (File Aligator), sumber utama.
            $table->string('remote_key', 255)->nullable()->after('local_status');
            $table->string('remote_status', 20)->default('pending')->after('remote_key');

            // Status sinkronisasi local -> object storage.
            $table->string('sync_status', 20)->default('pending')->index()->after('remote_status');
            $table->unsignedInteger('sync_attempts')->default(0)->after('sync_status');
            $table->timestamp('last_sync_attempt_at')->nullable()->after('sync_attempts');
            $table->timestamp('synced_at')->nullable()->after('last_sync_attempt_at');
            $table->text('last_error')->nullable()->after('synced_at');
        });

        // Backfill data lama agar tetap kompatibel: file yang sudah ada di
        // object storage dianggap tersinkron, sedangkan file fallback lokal
        // dimasukkan ke antrean sinkronisasi.
        // Patokan yang dipakai adalah disk remote (bukan payment_proof_disk lama),
        // supaya klasifikasi tetap benar meski nilai lama berbeda.
        $remote = (string) config('registration.payment_proof_remote_disk', 'object_storage');

        DB::table('payment_proofs')
            ->where('storage_disk', $remote)
            ->update([
                'remote_key' => DB::raw('object_key'),
                'remote_status' => 'uploaded',
                'sync_status' => 'synced',
                'synced_at' => DB::raw('created_at'),
            ]);

        DB::table('payment_proofs')
            ->where('storage_disk', '!=', $remote)
            ->update([
                'local_key' => DB::raw('object_key'),
                'local_status' => 'uploaded',
                'remote_status' => 'pending',
                'sync_status' => 'pending',
            ]);
    }

    public function down(): void
    {
        Schema::table('payment_proofs', function (Blueprint $table) {
            $table->dropColumn([
                'local_key',
                'local_status',
                'remote_key',
                'remote_status',
                'sync_status',
                'sync_attempts',
                'last_sync_attempt_at',
                'synced_at',
                'last_error',
            ]);
        });
    }
};
