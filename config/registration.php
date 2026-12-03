<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Konfigurasi Pendaftaran
    |--------------------------------------------------------------------------
    */

    // Batas maksimal ukuran bukti pembayaran dalam KB (2 MB).
    'payment_proof_max_kb' => env('PAYMENT_PROOF_MAX_KB', 2048),

    // Pendaftaran pending yang tidak diverifikasi dalam N hari akan
    // otomatis dibatalkan oleh command `participants:expire-pending`,
    // sehingga slot kuota kembali tersedia.
    'pending_expiry_days' => env('PENDING_EXPIRY_DAYS', 7),

    // Disk penyimpanan bukti pembayaran. Gunakan disk privat, bukan public.
    // 'local' = storage/app/private (tanpa internet), 'object_storage' = FileGator.
    // Ganti nilai ini kapan saja; file lama tetap dibaca dari disk asalnya karena
    // disk per-file tercatat di kolom payment_proofs.storage_disk.
    'payment_proof_disk' => env('PAYMENT_PROOF_DISK', 'local'),

    // Disk cadangan bila disk utama gagal (mis. FileGator sedang mati).
    // Kosongkan untuk menonaktifkan fallback.
    'payment_proof_fallback_disk' => env('PAYMENT_PROOF_FALLBACK_DISK', 'local'),

    // Dual storage: File Aligator sebagai storage utama, Local Storage sebagai
    // salinan cadangan sekaligus temporary storage. Kedua disk ini selalu ditulis
    // bersamaan; nilai di atas hanya dipakai untuk membaca record lama.
    'payment_proof_remote_disk' => env('PAYMENT_PROOF_REMOTE_DISK', 'object_storage'),
    'payment_proof_local_disk' => env('PAYMENT_PROOF_LOCAL_DISK', 'local'),

    // Sinkronisasi background Local Storage -> File Aligator.
    'payment_proof_sync' => [
        // Jumlah percobaan maksimum per file sebelum status sync dianggap gagal final.
        'max_attempts' => env('PAYMENT_PROOF_SYNC_MAX_ATTEMPTS', 8),
        // Jeda retry (detik) exponential backoff: 60, 300, 900, 3600, 3600, ...
        'backoff' => [60, 300, 900, 3600],
        // Jumlah file per batch pada setiap putaran command sinkronisasi.
        'batch_size' => env('PAYMENT_PROOF_SYNC_BATCH_SIZE', env('PAYMENT_PROOF_SYNC_BATCH', 20)),
        // Timeout (detik) job sinkronisasi. Harus lebih kecil dari
        // queue.connections.database.retry_after (default 90) agar job tidak
        // diambil ulang worker lain saat masih berjalan.
        'timeout' => env('PAYMENT_PROOF_SYNC_TIMEOUT', 60),
    ],

    // Metode pembayaran yang tersedia pada form pendaftaran.
    // Verifikasi dilakukan manual oleh admin (tanpa payment gateway).
    'payment_methods' => [
        'transfer_bank' => 'Transfer Bank',
        'qris' => 'QRIS',
    ],

    // Daftar rekening bank tujuan untuk metode Transfer Bank.
    'bank_accounts' => [
        [
            'bank' => 'BCA',
            'number' => '1234567890',
            'holder' => 'Panitia Running Event',
        ],
        [
            'bank' => 'Mandiri',
            'number' => '9876543210',
            'holder' => 'Panitia Running Event',
        ],
    ],

    // Gambar kode QRIS untuk pembayaran manual, relatif terhadap folder public.
    // Ganti dengan file QRIS Anda sendiri (PNG/JPG/SVG), contoh di .env:
    // QRIS_IMAGE=images/qris-saya.png
    'qris_image' => env('QRIS_IMAGE', 'images/qris.svg'),

    // Ukuran jersey yang tersedia.
    'jersey_sizes' => ['S', 'M', 'L', 'XL', 'XXL'],
];
