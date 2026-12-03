# Running Event Registration System

Aplikasi web untuk mengelola **pendaftaran peserta event lari** — dari pendaftaran online, upload bukti pembayaran, verifikasi panitia, hingga penerbitan **Nomor Peserta (BIB Number)** dan pengirimannya via email.

| Aspek        | Teknologi                              |
|--------------|----------------------------------------|
| Backend      | Laravel 13 (PHP ≥ 8.2)                 |
| Database     | MySQL (dev lokal dapat pakai SQLite)   |
| Frontend     | Blade Template + Tailwind CSS v4       |
| Interaktivitas| Alpine.js                             |
| Auth         | Laravel Authentication (khusus admin)  |
| Email        | Laravel Mailable + Queue               |
| Testing      | PHPUnit                                |

---

## 1. Fitur Utama

### Publik (tanpa login)
- Landing page: info event, countdown, daftar kategori + harga dinamis dari database.
- Form pendaftaran lengkap (data pribadi, data perlombaan, pembayaran, upload bukti).
- **Registration Code otomatis** (`REG-2026-00001`) diberikan langsung setelah submit.
- Halaman cek status `/check-registration` menggunakan **email atau nomor HP**, dilindungi rate limiting.
- BIB Number tampil di halaman cek status setelah pembayaran diverifikasi.
- Alasan penolakan pembayaran ditampilkan kepada peserta yang ditolak.

### Admin (wajib login di `/admin/login`)
- Dashboard statistik: total peserta, pendaftar hari ini, pending/approved/rejected, grafik per kategori, sisa kuota.
- Manajemen peserta: pencarian (nama/email/HP/kode), filter kategori & status, pagination.
- Detail peserta: personal, race, dan payment information + lihat/unduh bukti pembayaran (storage privat).
- **Approve payment** — dalam satu transaksi: update status, generate BIB (race-safe), catat admin & waktu, kirim email via queue.
- **Reject payment** — wajib mengisi alasan; tidak pernah menerbitkan BIB.
- **Cetak Kartu BIB** tersedia dari halaman Peserta untuk mencetak satu peserta, pilihan beberapa peserta, atau semua hasil filter. Hanya peserta terkonfirmasi yang sudah memiliki BIB yang dapat dicetak.
- CRUD Events (draft/open/closed/completed) & Race Categories (nama, kode, jarak, harga, kuota, status).
- Audit log aktivitas penting ke tabel `activity_logs`.

### Jaminan Integritas Data
- Approval **idempotent**: klik ulang/request ganda tidak membuat BIB kedua (row locking `FOR UPDATE`).
- BIB Number unik per kategori (`5K-0001`, `5K-0002`, …) dengan counter terkunci per baris kategori + `UNIQUE` constraint.
- Registration Code diturunkan dari primary key → bebas race condition tanpa tabel sequence tambahan.
- Kuota kategori dicek saat registrasi; event hanya bisa didaftar saat status `open` dan periode aktif.
- Bukti pembayaran **dual storage**: ditulis ke File Aligator dan Local Storage; saat File Aligator
  mati file tetap tersimpan lokal dan disinkronkan otomatis setelah pulih (lihat bagian 8).

---

## 2. ERD (Mermaid)

```mermaid
erDiagram
    USERS ||--o{ PARTICIPANTS : "verified_by (via payments)"
    USERS ||--o{ PAYMENTS : verifikasi
    EVENTS ||--|{ RACE_CATEGORIES : memiliki
    EVENTS ||--o{ PARTICIPANTS : menerima
    RACE_CATEGORIES ||--o{ PARTICIPANTS : dipilih
    PARTICIPANTS ||--|| PAYMENTS : membayar
    USERS ||--o{ ACTIVITY_LOGS : melakukan

    USERS {
        bigint id PK
        string name
        string email UK
        string password
        timestamps timestamps
    }
    EVENTS {
        bigint id PK
        string name
        string slug UK
        text description
        date event_date
        string location
        date registration_start
        date registration_end
        string status "draft|open|closed|completed"
        timestamps timestamps
    }
    RACE_CATEGORIES {
        bigint id PK
        bigint event_id FK
        string name
        string code "5K/10K/21K"
        decimal distance
        bigint price
        int quota
        int bib_counter "counter BIB per kategori"
        string status "active|inactive"
        timestamps timestamps
    }
    PARTICIPANTS {
        bigint id PK
        bigint event_id FK
        bigint race_category_id FK
        string registration_code UK "REG-2026-00001"
        string bib_number UK nullable "5K-0001"
        string full_name
        string phone "index"
        string email "index"
        string gender "male|female"
        string birth_place
        date birth_date
        tinyint age
        string identity_number nullable
        text address
        string city
        string province
        string jersey_size
        string running_club nullable
        string emergency_contact_name
        string emergency_contact_phone
        string registration_status "pending|confirmed|rejected"
        timestamps timestamps
    }
    PAYMENTS {
        bigint id PK
        bigint participant_id FK
        string payment_method
        bigint amount
        string payment_proof "path storage privat"
        string payment_status "pending|approved|rejected"
        text rejection_reason nullable
        bigint verified_by FK users nullable
        timestamp verified_at nullable
        timestamps timestamps
    }
    ACTIVITY_LOGS {
        bigint id PK
        bigint admin_id FK users nullable
        string action "payment_approved|bib_issued|..."
        string subject_type nullable
        bigint subject_id nullable
        text description nullable
        timestamp created_at
    }
```

Aturan email/HP: **tidak globally unique** — satu orang boleh mendaftarkan lebih dari satu peserta/event. Email + nomor HP hanya digunakan sebagai identifikasi pencarian pada halaman cek status.

---

## 3. Struktur Folder Penting

```
app/
├── Enums/
│   ├── EventStatus.php            # draft|open|closed|completed
│   ├── Gender.php                 # male|female
│   ├── PaymentStatus.php          # pending|approved|rejected (+ label & warna)
│   └── RegistrationStatus.php     # pending|confirmed|rejected
├── Http/
│   ├── Controllers/
│   │   ├── HomeController.php             # landing page
│   │   ├── RegistrationController.php     # form, store, halaman sukses
│   │   ├── StatusCheckController.php      # cek status publik
│   │   └── Admin/
│   │       ├── Auth/AdminLoginController.php
│   │       ├── AdminDashboardController.php
│   │       ├── AdminParticipantController.php      # index/detail/bukti/hapus
│   │       ├── ParticipantVerificationController.php # approve/reject
│   │       ├── AdminEventController.php
│   │       └── AdminRaceCategoryController.php
│   ├── Requests/
│   │   ├── StoreRegistrationRequest.php   # validasi form pendaftaran
│   │   ├── CheckRegistrationRequest.php
│   │   ├── AdminLoginRequest.php
│   │   ├── RejectPaymentRequest.php
│   │   ├── StoreEventRequest.php / UpdateEventRequest.php
│   │   └── StoreRaceCategoryRequest.php / UpdateRaceCategoryRequest.php
│   └── Rules/PhoneNumber.php              # normalisasi & validasi nomor HP ID
├── Jobs/
│   └── SyncPaymentProofToObjectStorage.php # sinkronisasi 1 file (unique + backoff)
├── Mail/RegistrationConfirmedMail.php     # ShouldQueue
├── Models/                                 # User, Event, RaceCategory,
│                                           # Participant, Payment, PaymentProof, ActivityLog
└── Services/
    ├── RegistrationService.php            # transaksi pendaftaran+payment
    ├── PaymentService.php                 # approve/reject idempotent + BIB
    ├── ObjectStorage/                     # adapter FileGator (File Aligator)
    └── PaymentProof/
        ├── PaymentProofService.php        # dual write + baca/hapus lintas disk
        └── PaymentProofSyncService.php    # probe, klaim atomik, sinkronisasi

database/
├── migrations/2026_01_01_*                # events, race_categories, participants,
│                                          # payments, activity_logs
├── migrations/2026_10_31_*                # payment_proofs (metadata bukti bayar)
├── migrations/2026_12_03_*                # kolom dual storage + backfill data lama
└── seeders/                               # AdminSeeder, EventSeeder

resources/views/
├── layouts/{public,admin}.blade.php
├── components/{status-badge,flash-alert,form-field,confirm-modal}.blade.php
├── home.blade.php  register/create.blade.php  registration/success.blade.php
├── check/index.blade.php
└── admin/{auth,dashboard,participants,events,race-categories}/...

routes/web.php                             # route grouping public + admin (named routes)
config/registration.php                    # batas upload, metode bayar, jersey size
lang/id/validation.php                     # pesan error Bahasa Indonesia
tests/Feature/                             # 131 feature tests
```

---

## 4. Cara Menjalankan

### Prasyarat
- PHP >= 8.2 (ekstensi: `pdo_mysql`, `mbstring`, `openssl`, `curl`, `fileinfo`, `zip`)
- Composer
- Node.js >= 20 & NPM
- MySQL 8 (atau SQLite untuk development cepat)

### Langkah Instalasi

```bash
# 1. Clone / download project
git clone <url-repo> running-event
cd running-event

# 2. Install dependency PHP
composer install

# 3. Salin file environment
copy .env.example .env        # Windows
cp .env.example .env          # Linux/Mac

# 4. Generate application key
php artisan key:generate

# 5. Konfigurasi database MySQL di .env (lihat bagian 5),
#    lalu jalankan migrasi + seeder
php artisan migrate --seed

# 6. Install & build aset frontend
npm install
npm run build

# 7. Storage link (opsional; bukti pembayaran disimpan privat sehingga
#    TIDAK memerlukan storage:link — hanya jika ingin menambah aset publik)
php artisan storage:link

# 8. Jalankan aplikasi
php artisan serve
```

Buka `http://localhost:8000`.

### Konfigurasi Email SMTP (.env)

Jangan hardcode credential SMTP di source code. Contoh konfigurasi untuk shared hosting / provider SMTP:

```env
MAIL_MAILER=smtp
MAIL_SCHEME=smtps               # 'smtps' untuk port 465 (SSL), 'smtp' untuk port 587 (TLS)
MAIL_HOST=mail.domainanda.com   # host mail server shared hosting / provider
MAIL_PORT=465                   # 465 (SSL) atau 587 (TLS)
MAIL_USERNAME=noreply@domainanda.com
MAIL_PASSWORD=rahasia-email     # jangan di-commit!
MAIL_FROM_ADDRESS="noreply@domainanda.com"
MAIL_FROM_NAME="${APP_NAME}"
```

#### Pengujian SMTP

Verifikasi koneksi SMTP langsung dari terminal/SSH:

```bash
php artisan mail:test email-anda@example.com
```

#### Pemrosesan Antrean Email (Queue)

Email konfirmasi dikirim melalui antrean (`QUEUE_CONNECTION=database`) agar proses verifikasi admin tetap cepat dan tidak terhambat latensi SMTP.

- **Development / VPS**:
  ```bash
  php artisan queue:work
  ```
- **Shared Hosting (cPanel)** tanpa supervisor/daemon:
  Tambahkan satu entri **Cron Job** di cPanel yang berjalan setiap menit:
  ```bash
  * * * * * cd /home/username/path-to-app && php artisan schedule:run >> /dev/null 2>&1
  ```
  Scheduler Laravel otomatis menjalankan `queue:work --stop-when-empty --max-time=50` setiap menit untuk mengosongkan antrean email.

> **Catatan Shared Hosting:**
> 1. Pastikan record **SPF**, **DKIM**, dan **DMARC** pada DNS domain Anda sudah terkonfigurasi di cPanel agar email tidak masuk folder spam atau ditolak oleh Gmail/Yahoo.
> 2. Perhatikan batasan kuota pengiriman email per jam (*hourly email limit*) dari penyedia shared hosting Anda.
> 3. Saat development lokal, gunakan `MAIL_MAILER=log` untuk melihat isi email di `storage/logs/laravel.log`.

### Akun Admin Default (development)

| Field    | Nilai              |
|----------|--------------------|
| URL      | `/admin/login`     |
| Email    | `admin@example.com`|
| Password | `password`         |

> ⚠️ **PENTING:** Credential default ini hanya untuk development. **Wajib diganti** sebelum production — login lalu ubah password, atau ubah `AdminSeeder` sebelum seeding server production.

---

## 5. Contoh Konfigurasi `.env`

```env
APP_NAME="KATAR FUN RUN REG"
APP_ENV=production          # local saat development
APP_KEY=                    # php artisan key:generate
APP_DEBUG=false             # true hanya saat development
APP_URL=https://runevent.example.com

APP_LOCALE=id
APP_FALLBACK_LOCALE=id

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=running_event
DB_USERNAME=running_event_user
DB_PASSWORD=                # isi password DB Anda

SESSION_DRIVER=database
QUEUE_CONNECTION=database
CACHE_STORE=database
FILESYSTEM_DISK=local

PAYMENT_PROOF_MAX_KB=2048   # batas ukuran bukti pembayaran (KB)

# --- Dual storage bukti pembayaran (lihat bagian 8) ---
PAYMENT_PROOF_REMOTE_DISK=object_storage
PAYMENT_PROOF_LOCAL_DISK=local
PAYMENT_PROOF_SYNC_MAX_ATTEMPTS=8
PAYMENT_PROOF_SYNC_BATCH_SIZE=20
PAYMENT_PROOF_SYNC_TIMEOUT=60

# --- SMTP (lihat bagian 4) ---
MAIL_MAILER=smtp
MAIL_SCHEME=smtps
MAIL_HOST=mail.example.com
MAIL_PORT=465
MAIL_USERNAME=noreply@example.com
MAIL_PASSWORD=
MAIL_FROM_ADDRESS="noreply@example.com"
MAIL_FROM_NAME="${APP_NAME}"
```

> Alternatif development cepat tanpa MySQL: biarkan `DB_CONNECTION=sqlite`; Laravel otomatis memakai `database/database.sqlite`.

---

## 6. Alur Bisnis

```
Peserta                          Admin
────────                         ─────
Landing Page ──► Pilih Kategori
      │
Isi Form + Upload Bukti Bayar
      │
Submit ──► REG-2026-XXXXX (pending)
      │                            Login ──► Dashboard
Cek Status (/check-registration)   │
      │                       Daftar Peserta ──► Detail ──► Cek Bukti
Status: Menunggu Verifikasi ◄────┼──── Approve ──► BIB Number dibuat (locked)
      │                          │           └─► Email BIB dikirim (queue)
Email berisi BIB Number ◄────────┘      Reject ──► alasan wajib, tanpa BIB
      │
Tunjukkan BIB saat ambil race pack
```

---

## 7. Keamanan

- CSRF protection di semua form POST (`@csrf`).
- Validasi server-side via Form Request; MIME + ekstensi file bukti divalidasi (`jpg,jpeg,png`, maksimal `PAYMENT_PROOF_MAX_KB`).
- Bukti pembayaran disimpan di **disk privat** (`storage/app/private`) dan hanya diakses lewat route admin `GET /admin/participants/{id}/payment-proof`.
- Rate limiting: `10 req/menit/IP` untuk POST cek status; `5 req/menit` untuk percobaan login admin.
- Password hashing (bcrypt), proteksi SQL injection lewat Eloquent/Query Builder, escaping output Blade (anti-XSS).
- Semua route `/admin/*` (kecuali login) dilindungi middleware `auth`.

---

## 8. Dual Storage & Sinkronisasi Bukti Pembayaran

Bukti pembayaran memakai **dual storage**: File Aligator (`object_storage`) sebagai storage utama
dan Local Storage (`local`) sebagai salinan cadangan sekaligus temporary storage.

| Skenario | Perilaku |
|----------|----------|
| Kedua storage tersedia | File ditulis ke **keduanya**. `storage_disk` = object storage, status lokal & remote = `uploaded`, `sync_status` = `synced`. |
| File Aligator mati | Upload tetap sukses, file hanya di Local Storage. `remote_status` = `failed`, `sync_status` = `pending`. |
| File Aligator pulih | Command terjadwal menyalin file lokal ke File Aligator, lalu `sync_status` = `synced`. File yang sudah `synced` tidak diunggah ulang. |

Kegagalan satu storage tidak membatalkan storage lain; upload hanya gagal bila **keduanya** gagal.

### Kolom status (`payment_proofs`)

`local_key`, `local_status`, `remote_key`, `remote_status`, `sync_status`, `sync_attempts`,
`last_sync_attempt_at`, `synced_at`, `last_error`. Status tiap storage independen.

Data lama otomatis di-backfill oleh migrasi: record dengan `storage_disk` = disk remote dianggap
sudah tersinkron, sisanya masuk antrean sinkronisasi.

### Sinkronisasi otomatis

```bash
php artisan payment-proofs:sync            # dispatch job untuk file yang belum tersinkron
php artisan payment-proofs:sync --limit=50 # batasi jumlah per putaran
```

- Dijadwalkan tiap 5 menit (`routes/console.php`, `withoutOverlapping()`), jadi **butuh cron**
  `* * * * * cd /path/project && php artisan schedule:run`.
- Job `SyncPaymentProofToObjectStorage` memakai `ShouldBeUnique`, retry dengan exponential backoff
  (`PAYMENT_PROOF_SYNC_MAX_ATTEMPTS`, default 8), dan klaim atomik sehingga aman dari eksekusi ganda.
- File lokal **tidak dihapus** selama `remote_status` belum `uploaded`.

### Monitoring

Semua tahap tercatat di `storage/logs/laravel.log`: percobaan upload per storage, kegagalan,
hasil probe ketersediaan File Aligator, proses sinkronisasi, retry beserta penyebabnya, dan status akhir.
Cari file yang belum selesai:

```sql
SELECT id, payment_id, sync_status, sync_attempts, last_error
FROM payment_proofs WHERE sync_status <> 'synced';
```

---

## 9. Menjalankan Test

```bash
php artisan test          # atau: vendor/bin/phpunit
```

Test mencakup (131 test):
- Pendaftaran sukses, validasi gagal, format Registration Code, nominal kurang, kuota penuh.
- Cek status via email/nomor HP (termasuk normalisasi `08xx` → `628xx`), alasan penolakan tampil, data sensitif disembunyikan.
- Guest tidak bisa akses dashboard, admin login sukses/gagal.
- Approve via HTTP: status, verified_by/at, BIB `5K-0001`.
- BIB unik & sekuensial per kategori, approval ganda idempotent (hanya 1 email).
- Reject: tanpa BIB, tanpa email, approve-setelah-reject diblokir.
- Audit log tertulis, halaman detail/list admin render, download bukti privat.
- Dual storage: kedua storage terisi, fallback lokal saat File Aligator mati, sinkronisasi idempotent,
  klaim bersamaan hanya diproses sekali, retry/backoff, file lokal tidak hilang saat belum tersinkron.

---

## 10. Catatan Production

1. Ganti semua credential default (admin, database, SMTP).
2. Set `APP_DEBUG=false`, `APP_ENV=production`, `APP_URL` sesuai domain.
3. Set `APP_TIMEZONE=Asia/Jakarta`. Tanpa ini jam aplikasi mengikuti default `UTC` (selisih 7 jam).
4. Set `LOG_STACK=daily` (rotasi, `LOG_DAILY_DAYS` default 14) dan `LOG_LEVEL=warning`.
   `LOG_STACK=single` membuat `storage/logs/laravel.log` tumbuh tanpa batas sampai disk penuh.
5. Biarkan `FILESYSTEM_DISK=local`. Disk default app bukan tempat bukti pembayaran; seluruh kode
   bukti pembayaran memakai disk eksplisit (`PAYMENT_PROOF_REMOTE_DISK`/`PAYMENT_PROOF_LOCAL_DISK`).
6. Jalankan `php artisan config:cache && php artisan route:cache && php artisan view:cache`.
   Ulangi setiap kali `.env` berubah, kalau tidak perubahan tidak terbaca.
7. Jalankan queue worker via supervisor/systemd: `php artisan queue:work --tries=3`.
8. Daftarkan cron `php artisan schedule:run` tiap menit agar sinkronisasi bukti pembayaran berjalan.
9. Backup `storage/app/private/payment-proofs/` bersama database; file di sana adalah salinan
   cadangan yang juga menampung file yang belum tersinkron ke File Aligator.

---

## 11. Deploy Update ke Shared Hosting

Berlaku untuk update dual storage ini pada instalasi yang **sudah berjalan** di cPanel.

### Sebelum deploy

1. Backup database: cPanel → phpMyAdmin → Export (atau `mysqldump -u user -p db > backup.sql`).
2. Backup folder `storage/app/private/payment-proofs/` (berisi file bukti pembayaran, termasuk
   yang belum tersinkron). **Jangan pernah** menghapus `storage/` saat deploy.
3. Catat commit aktif untuk rollback: `git rev-parse HEAD`.

### Langkah deploy

```bash
# 1. Mode maintenance
php artisan down --retry=60

# 2. Ambil kode baru
git pull origin main

# 3. Dependency PHP (tanpa dev)
composer install --no-dev --optimize-autoloader

# 4. Asset frontend — pilih salah satu
npm ci && npm run build
# ...atau build di lokal lalu upload folder public/build

# 5. Migrasi (additive, aman untuk data lama)
php artisan migrate --force

# 6. Bersihkan & bangun cache
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

# 7. Selesai maintenance
php artisan up
```

Tanpa akses SSH: pakai **cPanel → Git Version Control** untuk `pull`, lalu jalankan perintah
`php artisan` lewat Terminal cPanel atau Cron sekali jalan. Upload `public/build` dari lokal bila
Node tidak tersedia di server.

### Tambahan `.env` (opsional, default sudah aman)

```env
PAYMENT_PROOF_REMOTE_DISK=object_storage
PAYMENT_PROOF_LOCAL_DISK=local
PAYMENT_PROOF_SYNC_MAX_ATTEMPTS=8
PAYMENT_PROOF_SYNC_BATCH_SIZE=20
PAYMENT_PROOF_SYNC_TIMEOUT=60
```

`PAYMENT_PROOF_SYNC_TIMEOUT` **harus lebih kecil** dari `DB_QUEUE_RETRY_AFTER` (default 90) supaya
job tidak diambil ulang saat masih berjalan.

### Setelah deploy

```bash
php artisan schedule:list          # pastikan payment-proofs:sync terdaftar
php artisan payment-proofs:sync    # jalankan sekali untuk memproses antrean lama
```

Lalu cek:

```sql
SELECT COUNT(*) FROM payment_proofs WHERE sync_status <> 'synced';
```

Pantau `storage/logs/laravel.log` untuk baris `payment-proof` (probe ketersediaan, upload, retry).

**Cron tidak perlu entri baru** — sinkronisasi menumpang `schedule:run` yang sudah ada, tapi pastikan
cron `* * * * * cd /home/user/app && php artisan schedule:run >> /dev/null 2>&1` masih aktif.

### Rollback

```bash
php artisan down
git checkout <commit-lama>
composer install --no-dev --optimize-autoloader
php artisan migrate:rollback --step=1   # down() hanya menghapus kolom baru, file tidak tersentuh
php artisan optimize:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan up
```

Rollback kolom aman: file di Local Storage dan File Aligator tidak dihapus, hanya metadata
sinkronisasi yang hilang.
"# Running-Event-Registration-System" 
