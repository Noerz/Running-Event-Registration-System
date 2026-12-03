<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentProof extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_UPLOADED = 'uploaded';

    public const STATUS_FAILED = 'failed';

    public const SYNC_PENDING = 'pending';

    public const SYNC_SYNCING = 'syncing';

    public const SYNC_SYNCED = 'synced';

    public const SYNC_FAILED = 'failed';

    protected $fillable = [
        'payment_id',
        'storage_disk',
        'object_key',
        'local_key',
        'local_status',
        'remote_key',
        'remote_status',
        'sync_status',
        'sync_attempts',
        'last_sync_attempt_at',
        'synced_at',
        'last_error',
        'file_name',
        'file_extension',
        'mime_type',
        'file_size',
        'file_url',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'sync_attempts' => 'integer',
            'last_sync_attempt_at' => 'datetime',
            'synced_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    /**
     * Perlu sinkronisasi ketika file lokal ada tetapi belum ada di object storage.
     */
    public function needsSync(): bool
    {
        return $this->sync_status !== self::SYNC_SYNCED
            && filled($this->local_key)
            && $this->remote_status !== self::STATUS_UPLOADED;
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function humanSize(): string
    {
        $bytes = $this->file_size;
        $units = ['B', 'KB', 'MB', 'GB'];

        for ($i = 0; $bytes >= 1024 && $i < 3; $i++) {
            $bytes /= 1024;
        }

        return round($bytes, $i === 0 ? 0 : 1).' '.$units[$i];
    }
}
