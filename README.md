# 🖥️ E-VITRON — Sistem Layanan & Kurasi Penayangan Videotron UIN Siber Syekh Nurjati Cirebon

**E-VITRON** (*Electronic Videotron System*) adalah aplikasi web berbasis **Laravel 13 & Filament v3 (PHP 8.3)** untuk digitalisasi layanan permohonan, kurasi konten, penjadwalan, audit penayangan, dan pelaporan arsip pada perangkat layar videotron kampus **UIN Siber Syekh Nurjati Cirebon (UINSSC)** yang dikelola bersama **UPT TIK (PUSTIKOM) UINSSC** dan beroperasi resmi pada domain **`https://vitron.uinssc.ac.id`**.

> **Catatan Penamaan Internal (*Legacy Identifier*):**  
> Pada tahap awal pengembangan aplikasi ini bernama **SIPETRON** sebelum resmi berganti merek menjadi **E-VITRON**. Beberapa pengenal internal seperti [`config/sipetron.php`](config/sipetron.php), *cache key* `sipetron_settings_cache`, CSS [`public/css/sipetron-custom.css`](public/css/sipetron-custom.css), serta perintah Artisan `sipetron:*` sengaja dipertahankan untuk menjaga kompatibilitas kode dan pengujian.

---

## 🛠️ Stack Teknologi & Prasyarat

* **Backend:** PHP `^8.3` (`ext-zip`, `ext-gd` / `ext-mbstring`, `pdo_mysql`), Laravel Framework `^13.17`
* **Panel Admin:** Filament PHP `^3.2` (Livewire + Server-Driven UI)
* **Frontend Portal:** Blade, Tailwind CSS `^4.0`, aset lokal `public/js/tailwind.js` & `public/js/alpine.min.js`, Vite `^8.0`
* **Ekspor Dokumen:** `barryvdh/laravel-dompdf` `^3.1` (PDF resmi) & PHP `ZipArchive` (Excel `.xlsx` tanpa pustaka eksternal tambahan)
* **Basis Data:** MySQL / MariaDB (pengembangan & produksi), SQLite `:memory:` (khusus PHPUnit)
* **Pengujian & Gaya Kode:** PHPUnit `^12.5.12` & Laravel Pint `^1.27`

---

## 🚀 Panduan Instalasi & Setup Lokal

> **Penting tentang `.env.example`:** File `.env.example` sudah dikonfigurasi sebagai templat siap produksi (`APP_ENV=production`, `APP_DEBUG=false`, `DB_CONNECTION=mysql`, `SESSION_DRIVER=database`, `SESSION_ENCRYPT=true`, `CACHE_STORE=database`, `MAIL_MAILER=brevo`, `TRUSTED_PROXIES=127.0.0.1,::1`, `BRIDGE_SSO_SIMULATE=false`). Untuk pengembangan lokal (misalnya Laragon), cukup ubah `APP_ENV=local`, `APP_DEBUG=true`, kredensial MySQL lokal, dan aktifkan `BRIDGE_SSO_SIMULATE=true` bila belum terhubung ke jaringan API kampus.

```bash
# 1. Masuk ke direktori proyek & instal dependensi
cd videotron-uin-ssc
composer install
npm install

# 2. Siapkan environment
cp .env.example .env
php artisan key:generate
```

Sesuaikan bagian berikut pada `.env` lokal Anda:

```dotenv
APP_NAME="E-VITRON"
APP_ENV=local
APP_TIMEZONE=Asia/Jakarta
APP_LOCALE=id
APP_FALLBACK_LOCALE=id

# Database MySQL (pastikan database sudah dibuat terlebih dahulu)
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=videotron_uin_ssc
DB_USERNAME=root
DB_PASSWORD=

SESSION_DRIVER=file
CACHE_STORE=file

# Integrasi SSO Portal Akademik (set true untuk simulasi lokal tanpa VPN/server kampus)
BRIDGE_SSO_ENABLED=true
BRIDGE_SSO_BASE_URL=https://bridge.uinssc.ac.id
BRIDGE_SSO_TIMEOUT=8
BRIDGE_SSO_SIMULATE=true
```

Lanjutkan proses inisialisasi basis data dan aset:

```bash
# 3. Jalankan migrasi & isi data awal (wajib SettingSeeder + DatabaseSeeder)
php artisan migrate --seed
php artisan db:seed --class=SettingSeeder

# 4. Tautkan storage publik & bangun aset Vite
php artisan storage:link
npm run build

# 5. Jalankan server pengembangan lokal
php artisan serve
```

---

## 🔑 Akun Awal (Lokal vs Produksi)

* **Lingkungan Produksi (`APP_ENV=production`):** `DatabaseSeeder` otomatis melewati seluruh akun & pengajuan dummy. Buat akun **Super Admin** pertama secara aman langsung dari terminal server:
  ```bash
  php artisan evitron:admin --action=create --super
  ```
* **Lingkungan Lokal (`APP_ENV=local`):** `DatabaseSeeder` membuat akun uji lokal berikut dengan *password* yang dibaca dari `.env` lokal (`LOCAL_DEMO_ADMIN_PASSWORD` dan `LOCAL_DEMO_USER_PASSWORD`; jika kosong akan dibuat acak otomatis tanpa *hardcoded password*):

| Peran | Jalur Masuk | Username (`NIM / NIP / Email`) | Sumber Password (`.env` Lokal) | Catatan |
| :--- | :--- | :--- | :--- | :--- |
| **Super Admin Lokal** | `/login` atau `/admin` | `admin@uin.ac.id` | `LOCAL_DEMO_ADMIN_PASSWORD` | Akses penuh Panel Filament `/admin` |
| **Mahasiswa (Pengaju 1)** | `/login` | `2208101001` | `LOCAL_DEMO_USER_PASSWORD` | Pemilik 5 tiket pengajuan contoh |
| **Mahasiswa (Pengaju 2)** | `/login` | `2388010999` | `LOCAL_DEMO_USER_PASSWORD` | Pengaju FITK (`campus_sso`) |
| **Dosen (Pengaju)** | `/login` | `198501012015011002` | `LOCAL_DEMO_USER_PASSWORD` | Pengaju dosen (`campus_sso`) |

*(Catatan: Pendaftaran mandiri di `/register` ditujukan bagi **Tendik / Mitra Eksternal**. Akun pendaftar baru otomatis berstatus `pending` dan tidak dapat masuk sebelum disetujui Administrator di menu **Persetujuan Akun**).*

---

## 🧠 Konsep Penting Kode *(Wajib Dibaca Developer Penerus)*

Bagian ini merangkum aturan arsitektur yang paling sering menjadi sumber kebingungan jika langsung membaca kode tanpa konteks:

### 1. Status Tersimpan (`status`) vs Status Tampilan (`display_status`)
Di tabel `submissions`, kolom `status` **hanya** menyimpan status keputusan inti:
* `menunggu`, `revisi`, `disetujui`, `ditolak`, `dibatalkan` *(serta menghormati `'selesai'` bila tersimpan eksplisit)*.

Status **`terjadwal`**, **`tayang`** (*Sedang Tayang*), dan **`selesai`** **bukan nilai kolom database**, melainkan dihitung dinamis oleh *accessor* `$submission->display_status` (`App\Models\Submission::getDisplayStatusAttribute`) berdasarkan `start_date` dan `end_date` (zona waktu `Asia/Jakarta`):
* `today < start_date` $\rightarrow$ `'terjadwal'`
* `start_date <= today <= end_date` $\rightarrow$ `'tayang'`
* `today > end_date` $\rightarrow$ `'selesai'`

> ⚠️ **Jangan** menulis query `Submission::where('status', 'tayang')`. Untuk memfilter tiket aktif tayang atau selesai secara database, query `status = 'disetujui'` lalu bandingkan `start_date` / `end_date`.

### 2. Alur Siklus Hidup Pengajuan (*Submission Lifecycle*)

```mermaid
flowchart TD
    A["Pemohon Mengisi 5-Step Wizard"] -->|Kirim Pengajuan| B["DB status: menunggu"]
    B -->|Dibatalkan Pemohon| C["DB status: dibatalkan"]
    B -->|Admin Setujui| D["DB status: disetujui"]
    B -->|Admin Minta Revisi| E["DB status: revisi"]
    B -->|Admin Tolak| F["DB status: ditolak"]
    E -->|Pemohon Kirim Revisi| B
    D -->|"today < start_date"| G["display_status: terjadwal"]
    D -->|"start_date <= today <= end_date"| H["display_status: tayang"]
    D -->|"today > end_date"| I["display_status: selesai"]
```

### 3. Perubahan Konten/Jadwal Mandiri oleh Pemohon & Aturan Revisi
* **Perubahan Mandiri (`POST /pengajuan/{ticket_code}/perubahan`):** Pemohon dapat memperbarui tautan Google Drive, melaporkan pembaruan file di folder Drive yang sama, mengubah jadwal tayang, atau mengganti surat PDF selama tiket berstatus aktif (`menunggu`, `terjadwal`, atau `tayang`). Sistem otomatis mengembalikan status ke `menunggu` (menampilkan badge **Review Perubahan** di panel admin), mereset status unduh materi bila perlu, mengirim notifikasi lonceng Filament + email `AdminSubmissionChangedNotification` (antrean *queueable* ke seluruh admin aktif & `admin_notification_emails`), serta menerapkan jeda *cooldown* **10 menit per tiket** untuk mencegah *email flooding*.
* **Aturan Kata Kunci Wajib saat Permintaan Revisi (`SubmissionDecisionService::requestRevision()`):**
  * Jika admin meminta revisi tanpa parameter `revisionType` eksplisit, sistem memeriksa isi catatan (`$feedback`, minimal 5 karakter).
  * Catatan **wajib** memuat kata kunci dokumen/surat (`surat`, `pdf`, `dokumen`, `stempel`, `ttd`, `berkas`, dll.) dan/atau kata kunci materi (`drive`, `link`, `video`, `poster`, `resolusi`, `durasi`, `materi`, dll.).
  * Jika keduanya tidak ditemukan, service akan melempar `DomainException`. Nilai terdeteksi (`surat`, `materi`, atau `keduanya`) dibaca oleh `$submission->effective_revision_type` untuk menentukan *field* mana saja yang diizinkan di [`SubmitRevisionRequest.php`](app/Http/Requests/SubmitRevisionRequest.php) (*field* di luar jenis revisi ditolak dengan aturan `prohibited`).

### 4. Rotasi Tayang & Sinkronisasi Kondisi Perangkat
* **Rotasi Playlist Bersamaan:** `SubmissionDecisionService::checkAvailabilityAndConflicts()` **mengizinkan** beberapa pengajuan disetujui pada layar dan rentang tanggal yang sama (karena videotron memutar materi secara *looping playlist* bergilir), namun **menolak persetujuan** bila perangkat sasaran sedang `is_active = false` atau berkondisi `gangguan` / `dalam_perbaikan` / `rusak`.
* **Hook Model `Videotron::booted()`:** Saat `condition` diubah ke `gangguan` atau `dalam_perbaikan`, model otomatis menyetel `is_active = false`. Saat `condition` dipulihkan ke `normal`, model otomatis mengaktifkan kembali layar dan membersihkan `issue_notes` serta `estimated_recovery_date`.

### 5. Autentikasi Terpadu (`BridgeSSOService`) & Mitigasi OWASP
* **Alur Login (`/login`):** Kredensial NIM/NIP diteruskan ke `BridgeSSOService` (`POST /api/v2/portal/login`). Jika berhasil, data user dibuat/diperbarui otomatis (`auth_type = campus_sso`). Jika server SSO mati/gagal koneksi, sistem melakukan *fallback* ke akun lokal bila tersedia.
* **Proteksi Admin (OWASP A07):** Akun dengan `role === 'admin'` **diblokir agar tidak dapat ditimpa** melalui jalur login SSO meski identifier numeriknya cocok, dan admin wajib masuk menggunakan akun lokal.
* **Rate Limiter:** `AppServiceProvider` membatasi rute `/login` maksimal **5 percobaan gagal per menit** per `identifier|IP` (`HTTP 429`).

### 6. Eloquent Strict Mode & *Runtime Cache*
* `AppServiceProvider` mengaktifkan `Model::shouldBeStrict(! $this->app->isProduction())` sehingga N+1 *lazy loading* maupun akses atribut yang belum di-*select* langsung memicu exception di lingkungan pengembangan/pengujian. Selalu gunakan *eager loading* (`->with(...)`).
* `Setting::allCached()`, `Submission::$runtimeStatusCounts`, dan `Videotron::getOperationalStats()` menyimpan hasil sementara di memori per siklus HTTP *request* untuk mencegah *query* SQL berulang, dan otomatis dibersihkan saat model disimpan/dihapus.

---

## 🗄️ Skema Basis Data (7 Entitas Utama)

| Tabel | Fungsi Utama |
| :--- | :--- |
| `users` | Data pengguna (`admin`, `mahasiswa`, `dosen`, `tendik`, `mitra`), `identifier`, `auth_type` (`local`/`campus_sso`), `account_status` (`pending`/`approved`/`rejected`). |
| `videotrons` | Data master 6 titik videotron kampus (`name`, `location`, `resolution`, `orientation`, `operating_hours`, `condition`, `is_active`). |
| `submissions` | Data inti pengajuan (`ticket_code`, `content_type`, `gdrive_link`, `surat_peminjaman`, `video_duration_seconds`, `start_date`, `end_date`, `status`, `material_downloaded_at`, `last_applicant_change_at`, `last_applicant_change_summary`). |
| `submission_videotron` | Tabel *pivot* relasi *many-to-many* antara `submissions` dan `videotrons` beserta `playback_status`. |
| `submission_revisions` | Riwayat permintaan revisi admin dan balasan perbaikan (`revision_type`, `admin_feedback`, `previous_*`, `new_*`, `user_reply`). |
| `submission_status_histories` | Log audit transisi status pengajuan (`from_status`, `to_status`, `notes`, `user_id` admin/pelaku). |
| `settings` | Konfigurasi dinamis key-value (grup `signatory`, `policy`, `service`, `helpdesk`) diakses via helper global `setting($key, $default)`. |

---

## 📂 Peta Struktur Kode Proyek

```text
├── app/
│   ├── Console/Commands/
│   │   ├── CleanUserDemoData.php              # Command sipetron:clean-user-demo-data
│   │   └── ManageAdminCommand.php             # Command evitron:admin (kelola Super Admin & Operator di VPS)
│   ├── Filament/
│   │   ├── Pages/                             # Dashboard, HistoryAndRecap, ManageSettings (5 Tab termasuk Tim Admin)
│   │   ├── Resources/                         # SubmissionResource, UserResource, VideotronResource (+ Broadcast Audit)
│   │   └── Widgets/                           # SubmissionTrendChartWidget, UpcomingBroadcastsWidget, VideotronUsageChartWidget
│   ├── Http/
│   │   ├── Controllers/                       # AuthController, HomeController, SubmissionController, NotificationController, RecapPrintController
│   │   ├── Middleware/                        # EnsureAccountApproved, EnsureAdminRole, EnsureApplicantRole, FilamentAuthenticate, PreventBackHistory, SecurityHeaders
│   │   ├── Requests/                          # StoreSubmissionRequest, SubmitRevisionRequest, UpdateSubmissionByApplicantRequest
│   │   └── Responses/                         # FilamentLogoutResponse
│   ├── Mail/Transport/
│   │   └── BrevoApiTransport.php              # Transport email HTTPS API Brevo (port 443, aman bila SMTP diblokir)
│   ├── Models/                                # User, Videotron, Submission, SubmissionRevision, SubmissionStatusHistory, Setting
│   ├── Notifications/                         # AccountApprovalNotification, AdminAlertNotification, AdminSubmissionChangedNotification, SubmissionStatusNotification, VideotronConditionNotification
│   ├── Observers/                             # SubmissionObserver (auto-notify ke admin saat pengajuan baru)
│   ├── Policies/                              # SubmissionPolicy, UserPolicy, VideotronPolicy
│   ├── Providers/                             # AppServiceProvider & Filament\AdminPanelProvider
│   ├── Services/
│   │   ├── AdminAccountService.php            # Manajemen akun Super Admin & Admin Operator (kuorum min. 1 Super Admin aktif)
│   │   ├── ArchiveReportExportService.php     # Pembuat PDF Rekap (DomPDF) & Excel .xlsx native (ZipArchive)
│   │   ├── BridgeSSOService.php               # Integrasi API Bridge SSO UINSSC (simulasi otomatis terkunci di production)
│   │   ├── SubmissionDecisionService.php      # Logika Approve, RequestRevision, Reject, & MarkMaterialDownloaded (dengan row-lock & optimistic check)
│   │   └── VideotronPlaybackService.php       # Audit penayangan aktif & Takedown Checklist pasca masa tayang
│   └── Support/helpers.php                    # Fungsi global setting()
├── config/
│   ├── services.php                           # Konfigurasi bridge_sso & brevo
│   ├── sipetron.php                           # Default penandatangan cetak laporan
│   └── trustedproxy.php                       # Konfigurasi TRUSTED_PROXIES untuk reverse proxy Nginx/cloud
├── database/
│   ├── migrations/                            # 21 berkas migrasi skema & indeks performa jangka panjang
│   └── seeders/                               # DatabaseSeeder, SettingSeeder, VideotronSeeder
├── public/
│   ├── css/sipetron-custom.css                # Styling kustom Panel Admin Filament
│   ├── downloads/                             # Template surat resmi: Template-Surat-Permohonan-Videotron-UINSSC.docx
│   ├── images/                                # Logo UINSSC, icon, & 6 foto permanen public/images/videotrons/*.webp
│   └── js/                                    # tailwind.js & alpine.min.js lokal (tanpa ketergantungan CDN saat offline)
├── resources/views/
│   ├── admin/                                 # Template cetak & PDF admin (recap-pdf, recap-print, submission-single-pdf, partials/kop-surat)
│   ├── auth/                                  # Login, Register & partials/footer-and-help-modal
│   ├── emails/                                # Template email account-approval, submission-status, & admin-submission-changed
│   ├── errors/                                # Halaman galat kustom 403, 404, 419, 429, 500, 503
│   ├── filament/                              # View & partials kustom Pages, Resources, Widgets, Modals
│   ├── layouts/                               # Portal layout & partials (Navbar, Notif Drawer, Toast, Scripts)
│   ├── notifikasi/                            # Halaman manajemen notifikasi pemohon
│   └── pengajuan/                             # Wizard (step 1–5), Index, Show, Detail Drawer, & bukti-pengajuan-pdf
├── routes/
│   ├── console.php                            # Command sipetron:prune-storage & jadwal harian 03:00 WIB
│   └── web.php                                # Rute Auth, Beranda/Panduan, Pengajuan, Notifikasi, & Admin Export/Print
├── storage/app/private/surat_peminjaman/      # Penyimpanan privat PDF surat permohonan (non-public)
└── tests/                                     # 2 Unit test + 21 Feature test suites (23 kelas uji, 200 kasus uji PHPUnit)
```

---

## 🔗 Peta Rute & Keluaran Dokumen Utama

* **Portal Pemohon (`EnsureApplicantRole` + `PreventBackHistory`):**
  * `/` (`home`), `/informasi` (`panduan`), `/login`, `/register`, `/logout`
  * `/pengajuan` (`index`), `/pengajuan/baru` (`create`), `POST /pengajuan/simpan` (`store`), `/pengajuan/{ticket_code}` (`show`), `/pengajuan/{ticket_code}/cetak` (`printProof` $\rightarrow$ [`bukti-pengajuan-pdf.blade.php`](resources/views/pengajuan/bukti-pengajuan-pdf.blade.php)), `POST /pengajuan/{ticket_code}/batal`, `POST /pengajuan/{ticket_code}/revisi`, `POST /pengajuan/{ticket_code}/perubahan` (`submitChange`)
  * `/pengajuan/{ticket_code}/surat` (`downloadSurat` — dilindungi `SubmissionPolicy::downloadSurat`, hanya pemilik tiket atau admin)
  * `/notifikasi/*` (JSON polling `cek-terbaru`, tandai baca, hapus semua)
* **Panel Admin Filament (`/admin`, `FilamentAuthenticate` + `EnsureAdminRole`):**
  * Menu utama: `Dashboard` (+ *Takedown Checklist* harian), `Pengajuan`, `Persetujuan Akun`, `Kelola Videotron` (+ *Audit Penayangan* per layar), `Riwayat & Rekap`, `Pengaturan` (5 tab: Dokumen & Penandatanganan, Kebijakan Pengajuan, Layanan & Pengumuman, Kontak & Helpdesk, serta Manajemen Tim Admin khusus **Super Admin**)
  * Ekspor & Cetak (`RecapPrintController` / `ArchiveReportExportService`): `/admin/history-and-recap/print`, `/admin/history-and-recap/export-pdf`, `/admin/submissions/{id}/print-pdf`, serta tombol `Ekspor Excel` & `Cetak PDF` di halaman `Riwayat & Rekap`.

---

## ⚙️ Perintah Artisan Pemeliharaan & Manajemen Admin

```bash
# Kelola akun Super Admin & Admin Operator secara aman dari terminal VPS
# Aksi: list, create (--super), promote, demote, activate, deactivate, reset-password
php artisan evitron:admin --action=create --super
php artisan evitron:admin --action=list
php artisan evitron:admin --action=reset-password

# Membersihkan baris sessions, cache, cache_locks, & notifikasi lama (terjadwal otomatis tiap 03:00 WIB)
php artisan sipetron:prune-storage

# Membersihkan data pengajuan & notifikasi dummy untuk akun uji tertentu
php artisan sipetron:clean-user-demo-data 2388010023
```

---

## 🌐 Checklist Deploy Produksi (Server UPT TIK / aaPanel Nginx)

Panduan ini menjaga performa dan keamanan sistem pada VPS Linux (termasuk aaPanel + Nginx + PHP 8.3 + MySQL):

1. **Sesuaikan `.env` Produksi:**
   ```dotenv
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://vitron.uinssc.ac.id
   SESSION_ENCRYPT=true
   SESSION_SECURE_COOKIE=true
   TRUSTED_PROXIES=127.0.0.1,::1

   LOG_CHANNEL=stack
   LOG_STACK=daily
   LOG_DAILY_DAYS=14
   LOG_LEVEL=warning

   SESSION_DRIVER=database
   CACHE_STORE=database

   # Aktifkan SSO resmi kampus & pastikan mode simulasi nonaktif
   BRIDGE_SSO_ENABLED=true
   BRIDGE_SSO_SIMULATE=false

   # Email Notifikasi: pilih "brevo" (HTTPS API port 443, aman bila port SMTP diblokir) atau "smtp"
   QUEUE_CONNECTION=sync
   MAIL_MAILER=brevo
   BREVO_API_KEY=...
   MAIL_FROM_ADDRESS="evitron@uinssc.ac.id"
   MAIL_FROM_NAME="E-VITRON UIN SSC"
   ```
   > **Mengapa `APP_ENV=production` & `QUEUE_CONNECTION=sync` Penting?**
   > * Di [`AppServiceProvider.php`](app/Providers/AppServiceProvider.php), `Model::shouldBeStrict(! $this->app->isProduction())` otomatis nonaktif pada mode `production` agar lalu lintas normal tidak gagal oleh pengecekan ketat pengembangan.
   > * Di [`SubmissionObserver.php`](app/Observers/SubmissionObserver.php), pengajuan baru dari pemohon (`created()`) hanya memanggil `$admin->notifyNow($notif->toDatabase())` (tanpa SMTP email), sehingga pendaftar ramai **tidak tertahan** oleh koneksi mail server.
   > * Channel `'mail'` hanya berjalan per aksi kurasi/persetujuan admin di [`SubmissionStatusNotification.php`](app/Notifications/SubmissionStatusNotification.php) dan [`AccountApprovalNotification.php`](app/Notifications/AccountApprovalNotification.php), yang sengaja belum mengimplementasikan `ShouldQueue` agar email pasti terkirim meski server belum memiliki daemon *worker*. Bila server PUSTIKOM nantinya menyalakan `php artisan queue:work` 24/7 via Supervisor, barulah tambahkan `implements ShouldQueue` pada dua *class* tersebut dan ubah `QUEUE_CONNECTION=database`.

2. **Jalankan Perintah Build & Cache Produksi:**
   ```bash
   composer install --no-dev --optimize-autoloader
   npm ci && npm run build
   php artisan migrate --force
   php artisan db:seed --class=SettingSeeder --force
   php artisan db:seed --class=VideotronSeeder --force
   php artisan storage:link
   php artisan optimize
   php artisan filament:optimize
   ```
   > ⚠️ **Keamanan Kredensial & Data Awal (`isProduction()` Guard):** [`DatabaseSeeder.php`](database/seeders/DatabaseSeeder.php) sudah dipasangi pengaman `app()->isProduction()` yang otomatis melewati pembuatan akun demo (`admin@uin.ac.id`, `2208101001`, `2388010999`, `198501012015011002`) serta pengajuan dummy ketika `APP_ENV=production` (hanya mengisi 6 master layar melalui [`VideotronSeeder.php`](database/seeders/VideotronSeeder.php)). Jika akun demo sempat terpasang saat *staging* atau *import* SQL lokal, segera ganti kredensial `admin@uin.ac.id` dengan email/password resmi pengelola (`role = 'admin'`, `auth_type = 'local'`, `account_status = 'approved'`) serta bersihkan akun uji. Setiap kali mengubah `.env` di server, jalankan ulang `php artisan optimize:clear`, `php artisan optimize`, dan `php artisan filament:optimize`.

3. **Aktifkan Cron Scheduler (`sipetron:prune-storage`):**
   [`routes/console.php`](routes/console.php) menjadwalkan `sipetron:prune-storage` tiap `03:00` WIB untuk menghapus baris kedaluwarsa di tabel `sessions`, `cache`, dan `cache_locks`. Tambahkan cron berikut di server Linux (atau Task Scheduler pada Windows Server):
   ```cron
   * * * * * cd /path/to/videotron-uin-ssc && php artisan schedule:run >> /dev/null 2>&1
   ```

4. **Web Server (Nginx / aaPanel), PHP OPcache, & Izin Direktori:**
   * Arahkan *document root* / *Running directory* web server ke folder `public/` (bukan root proyek), aktifkan URL rewrite preset `laravel5`, dan matikan `open_basedir` (*Anti-XSS attack* di aaPanel) agar `/public/index.php` dapat mengakses `vendor/` dan `storage/`.
   * **Catatan Penting Nginx untuk Livewire / Filament v3:** Pada blok `location ~ .*\.(js|css)?$` dan `location ~ .*\.(gif|jpg|jpeg|png|bmp|swf|webp)$`, **wajib** tambahkan `try_files $uri /index.php?$query_string;` agar rute dinamis `/livewire/livewire.min.js` dan *preview* unggahan gambar tidak terkena `404 Not Found`. Tambahkan pula `client_max_body_size 25m;` dan `server_tokens off;` di blok `server { ... }`.
   * Pastikan ekstensi PHP 8.3 (`pdo_mysql`, `mbstring`, `zip`, `gd` dengan WebP/JPEG/PNG, `intl`, `bcmath`, `exif`, `fileinfo`, **OPcache**) aktif.
   * Pastikan direktori `storage/` dan `bootstrap/cache/` dimiliki oleh *user* web server (`www:www` di aaPanel atau `www-data:www-data`), serta `storage/app/private/surat_peminjaman` tidak diekspos ke publik.

---

## 🧪 Pengujian Otomatis & Standar Kualitas Kode

Seluruh fitur utama, aturan bisnis, keamanan OWASP (termasuk verifikasi Audit Keamanan Fase 1–3), manajemen Super Admin, dan tampilan responsif diuji otomatis menggunakan PHPUnit (**23 kelas uji: 2 Unit + 21 Feature, 200 kasus uji**):

```bash
# Menjalankan seluruh rangkaian pengujian (menggunakan SQLite :memory: sesuai phpunit.xml)
php artisan test --compact

# Memeriksa atau memformat gaya kode PSR-12 pada berkas yang berubah
vendor/bin/pint --dirty
```

### Keamanan Bawaan & Hardening Audit yang Diterapkan
1. **Private Storage, Anti-IDOR, & Sandbox PDF:** Berkas PDF surat (maksimal `2 MB`, validasi MIME, ekstensi `.pdf`, serta aturan [`SafePdfContent`](app/Rules/SafePdfContent.php) anti-polyglot PHP & skrip aktif PDF) disimpan di disk lokal privat `storage/app/private/surat_peminjaman`, hanya disajikan lewat controller terotorisasi (`SubmissionPolicy::downloadSurat`), dilengkapi penjagaan *path traversal* & prefix direktori, header `Content-Security-Policy: default-src 'none'; sandbox`, serta sanitasi `Content-Disposition`. PDF lama yang tidak direferensikan otomatis dibersihkan saat diganti.
2. **Sanitasi Input, URL Whitelist, & Anti-XSS:** Tag HTML/`<script>`/`javascript:` dibersihkan di `StoreSubmissionRequest::sanitizePlainText()`, tautan materi dibatasi ketat (`https://drive.google.com` / `https://docs.google.com`, `Submission::safe_gdrive_url`), `template_doc_url` & redirect notifikasi divalidasi skema/host-nya, serta seluruh interpolasi JS memakai `@js(...)`.
3. **Autentikasi Persisten Livewire, RBAC, & Concurrency Safety:** `AdminPanelProvider` mendaftarkan `FilamentAuthenticate` & `AuthenticateSession` sebagai *Livewire Persistent Middleware*, dilengkapi guard `isActiveAdmin()`, `UserPolicy`, `VideotronPolicy`, `EnsureAccountApproved`, pencabutan sesi saat akun dinonaktifkan, `SESSION_ENCRYPT=true`, serta `lockForUpdate()` + pemeriksaan versi `updated_at` pada transisi status pengajuan untuk mencegah *race condition* (TOCTOU).
4. **Header Keamanan, Rate Limiting, & Production Guards:** Middleware [`SecurityHeaders`](app/Http/Middleware/SecurityHeaders.php) menerapkan CSP, `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `Permissions-Policy`, serta `HSTS` saat HTTPS; `PreventBackHistory` (`no-store`) aktif pada portal & panel admin; *rate limiter* aktif pada `/login`, `/register`, `/pengajuan`, `/simpan`, `/batal`, `/revisi`, `/perubahan` (+ cooldown 10 menit/tiket), dan `/admin/change-password`; serta `BRIDGE_SSO_SIMULATE` & `sipetron:clean-user-demo-data` dikunci mati di lingkungan `production`.
