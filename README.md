# 💬 SKIK UNUJA — Sistem Komunikasi Internal Kampus

<p align="center">
  <img src="https://img.shields.io/badge/LARAVEL-13.X-FF2D20?style=for-the-badge&logo=laravel&logoColor=white" alt="Laravel 13.x">
  <img src="https://img.shields.io/badge/PHP-8.4-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.4">
  <img src="https://img.shields.io/badge/TAILWIND%20CSS-VITE-06B6D4?style=for-the-badge&logo=tailwindcss&logoColor=white" alt="Tailwind CSS">
  <img src="https://img.shields.io/badge/REVERB-REAL--TIME%20WS-8B5CF6?style=for-the-badge" alt="Laravel Reverb">
  <img src="https://img.shields.io/badge/SANCTUM-STATELESS%20API-0EA5E9?style=for-the-badge" alt="Laravel Sanctum">
</p>
<p align="center">
  <img src="https://img.shields.io/badge/ARCHITECTURE-2%20SERVICES%20%2B%20DB--PER--SERVICE-1E293B?style=for-the-badge" alt="2 Services">
  <img src="https://img.shields.io/badge/SQLITE-12%20%2B%201%20TABEL%20TERISOLASI-003B57?style=for-the-badge&logo=sqlite&logoColor=white" alt="SQLite">
  <img src="https://img.shields.io/badge/TESTS-32%20PASSED%20(369%20ASSERTIONS)-16A34A?style=for-the-badge" alt="32 Tests Passed">
</p>

## 📌 Tentang Aplikasi

**SKIK UNUJA (Sistem Komunikasi Internal Kampus)** adalah layanan komunikasi internal (*Communication Service*) berbasis web dan REST API untuk civitas akademika **Universitas Nurul Jadid (UNUJA)** yang menyatukan interaksi antara mahasiswa, dosen, dan unit layanan resmi kampus dalam satu platform *real-time* yang terverifikasi.

Sistem ini terintegrasi langsung dengan **REST API SSO & Portal Akademik UNUJA** untuk membentuk direktori kontak resmi serta grup kelas mata kuliah (berbasis KRS aktif) dan grup perwalian (Dosen PA) secara otomatis—sehingga komunikasi akademik berjalan tertib tanpa perlu membagikan nomor telepon pribadi.

Selain layanan komunikasi utama (`:8000`), repositori ini turut memuat **Audit & Analytics Service (`:8001`)** sebagai *microservice* mandiri dengan pola ***database-per-service*** dan ***fault tolerance*** (*graceful degradation*).

---

## 🔄 Arsitektur & Alur Kerja Sistem Terdistribusi

```mermaid
flowchart TD
    Client["Civitas / Browser / Postman"] -->|"Web SSO / Bearer Token"| Gateway["Middleware Keamanan<br/>RateLimiter + EnsureSsoAuthenticated / Sanctum"]
    Gateway -->|"Valid"| Core["SKIK Communication Service (:8000)<br/>ChatDirectoryService & ChatMessageService"]
    Gateway -.->|"401 Unauthorized / 429 Too Many Requests"| Client

    Core <-->|"Http::pool (KRS & Perwalian)"| Unuja["REST API SSO & Portal UNUJA"]
    Core <-->|"12 Tabel Aktif"| DbMain[("database/database.sqlite")]
    Core -->|"Broadcast MessageSent"| Reverb["WebSocket Server<br/>Laravel Reverb"]
    Reverb -->|"Push Real-Time (Laravel Echo)"| Client
    Core -.->|"Fallback AJAX Polling"| Client

    Core -.->|"POST /api/v1/events (Metadata Only)<br/>X-Service-Key + Fault-Tolerant 1.5s"| Audit["Audit & Analytics Service (:8001)<br/>PHP 8.4 Stateless REST API"]
    Audit <-->|"1 Tabel Terisolasi"| DbAudit[("services/.../audit.sqlite")]
    Client -->|"GET /api/v1/analytics/summary"| Audit
```

> 🛡️ **Proteksi Keamanan, Privasi & Resiliensi:**
> * **Otorisasi & Isolasi Kredensial:** Akses `/dashboard` dilindungi `EnsureSsoAuthenticated` (`302` untuk browser, `401` untuk AJAX), jalur `/api/v1/*` dikunci murni *stateless* via Laravel Sanctum (`guard => []`), kredensial API terisolasi di `.env` (`0 hardcoded secrets`), dan pintasan `/dev/login` hanya aktif pada `APP_ENV=local`.
> * **Rate Limiting (Anti-Spam & Anti Brute-Force):** `login-attempt` (5 percobaan/menit per username+IP), `chat-send` (20 pesan/menit per user/token), dan `chat-search` (60 permintaan/menit per user/token) dengan respons `429 Too Many Requests` + `retry_after`.
> * **Privasi Metadata & Fault Tolerance:** *Audit & Analytics Service* hanya menerima metadata aktivitas (pembuangan ganda *field* `message`, `body`, `content`, `password`). Jika server `:8001` mati atau *timeout* (`1.5s`), aplikasi utama SKIK tetap berjalan 100% normal.

---

## ✨ Fitur Unggulan Berdasarkan Peran & Modul

### 1. 🎓 Portal Mahasiswa
* **Autentikasi Terintegrasi:** Masuk melalui SSO UNUJA atau form `/login` lokal berbasis NIM dengan verifikasi *hash bcrypt* (`Hash::check`).
* **Grup Kelas & Perwalian Otomatis:** Otomatis tergabung ke seluruh grup mata kuliah sesuai KRS semester aktif dan grup Perwalian bersama Dosen PA hasil sinkronisasi API UNUJA.
* **Direktori Kontak Lintas Peran:** Filter cepat (`Semua`, `Dosen`, `Mahasiswa`, `Layanan`, `Grup`) dan pencarian AJAX instan berdasarkan nama, NIM, NIDN, maupun nama mata kuliah.
* **Akses Layanan Satu Pintu:** Terhubung langsung ke 4 kanal layanan resmi kampus (**BAAK, BAU, Fakultas Teknik, dan PDSI**).

### 2. 👨‍🏫 Portal Dosen (Pengampu & Pembimbing Akademik)
* **Sinkronisasi Kelas Ampuan:** Otomatis terhubung dengan seluruh mahasiswa pada kelas yang diampu dan mahasiswa bimbingan perwalian (PA) pada tahun akademik aktif.
* **Komunikasi Tanpa Nomor Pribadi:** Berinteraksi melalui identitas resmi NIDN/NIP sehingga privasi kontak pribadi tetap terjaga.
* **Pemantauan Anggota Grup:** Akses modal daftar anggota grup lengkap dengan fitur *live search* sisi klien berdasarkan nama atau NIM.

### 3. 🏢 Portal Unit Layanan Resmi (4 Unit Kampus)
* **Kanal Terstruktur:** Menyediakan akun layanan resmi (`unit_baak`, `unit_bau`, `unit_ft`, `unit_pdsi`) yang dibuat melalui *seeder* idempoten (`firstOrCreate`).
* **Prioritas Percakapan & Unread Badge:** Daftar *sidebar* otomatis menempatkan percakapan terbaru di posisi teratas lengkap dengan indikator jumlah pesan belum dibaca.

### 4. ⚡ Pengalaman Real-Time, Keamanan & Integrasi API
* **WebSocket Real-Time + Fallback:** Pengiriman pesan instan melalui Laravel Reverb + Laravel Echo, didukung *fallback* AJAX polling (`after_id`) dan muat riwayat pesan lama (`before_id`).
* **Balas Pesan (Reply) & Proteksi UX:** Mendukung kutipan pesan spesifik (`reply_to_id`), *lazy-load pagination* 40 kontak/halaman dengan `AbortController` + *sequence token*, penanganan respons `429` tanpa menghapus ketikan, serta tombol `Esc` untuk menutup ruang obrolan.
* **Stateless REST API (Sanctum) + Audit Service Terpisah:** Mendukung autentikasi *Bearer Token* di `/api/v1/*` untuk klien eksternal/Postman serta pencatatan & analitik terpisah di port `:8001`.

---

## 🏗️ Arsitektur Modular & Database-per-Service

### A. Pemisahan Layanan Backend

| Layanan / Modul | Lokasi | Peran & Tanggung Jawab |
| :--- | :--- | :--- |
| **Thin Web Controller** | `app/Http/Controllers/ChatController.php` | Validasi HTTP request web, otorisasi target, dan delegasi ke service layer. |
| **Stateless API v1 Controllers** | `app/Http/Controllers/Api/V1/ApiAuthController.php`, `ApiChatController.php` | Penerbitan/pencabutan Bearer Token Sanctum dan ekspos endpoint REST API `/api/v1/*`. |
| **Chat Directory Service** | `app/Services/Chat/ChatDirectoryService.php` | Penyusunan daftar kontak web & API, filter kategori, *pagination*, skor pencarian, dan *unread count* via `User::chatIdentifier()`. |
| **Chat Message Service** | `app/Services/Chat/ChatMessageService.php` | Riwayat 50 pesan, *pagination* `before_id`/`after_id`, penyimpanan DM & Grup, *reply*, status baca, *broadcast* Reverb, dan pengiriman metadata audit. |
| **UNUJA Integration Layer** | `app/Services/UnujaPortalService.php` + 4 service di `app/Services/Unuja/` | Pola *Facade* untuk membungkus `UnujaApiClient` (`Http::pool`), `UnujaProfileService`, `UnujaKrsSyncService`, dan `UnujaPerwalianSyncService`. |
| **Audit Service Client** | `app/Services/Audit/AuditServiceClient.php` | HTTP client *fault-tolerant* (`connectTimeout 0.5s`, `timeout 1.5s`) dengan *Strict Privacy Guard* untuk mengirim metadata event ke port `:8001`. |
| **Audit & Analytics Service** *(Standalone `:8001`)* | `services/audit-analytics-service/` (`Database.php`, `AuditServiceApp.php`, `public/index.php`) | Microservice PHP 8.4 mandiri tanpa ketergantungan framework Laravel untuk menyimpan audit log dan menyajikan agregasi analitik komunikasi kampus. |

### B. Struktur Database-per-Service (2 Database SQLite Terisolasi)

| Database | Kelompok Tabel | Nama Tabel | Peran & Isi Data |
| :--- | :--- | :--- | :--- |
| **SKIK Utama** (`database/database.sqlite` — **12 Tabel**) | Master & Cache Identitas (7) | `users`, `roles`, `fakultas`, `program_studi`, `tahun_akademik`, `unit_kampus`, `jenis_grup` | Cache profil civitas (NIM, NIDN/NIP, username, *hash password*), peran, metadata akademik, dan 4 unit layanan resmi. |
| **SKIK Utama** (`database/database.sqlite`) | Transaksi Komunikasi (4) | `groups`, `group_members`, `messages`, `group_messages` | Metadata grup kelas/perwalian, keanggotaan & `last_read_message_id`, serta pesan DM/Grup (`reply_to_id`, `is_read`). |
| **SKIK Utama** (`database/database.sqlite`) | Autentikasi API Stateless (1) | `personal_access_tokens` | Penyimpanan token akses Laravel Sanctum untuk klien REST API (`/api/v1/*`). |
| **Audit Service** (`services/.../audit.sqlite` — **1 Tabel**) | Audit & Analitik (1) | `audit_events` | Log metadata aktivitas (`auth.*`, `chat.*`) dengan 4 indeks query tanpa menyimpan isi teks chat. |

---

## 🔌 Daftar Endpoint REST API & Koleksi Postman

Koleksi Postman v2.1 siap pakai tersedia di **`docs/SKIK_UNUJA_API.postman_collection.json`** (berisi 2 folder, 10 *endpoint*, dan *script* otomatis penyimpan `{{bearer_token}}` saat login).

### 1. SKIK Communication API (`http://127.0.0.1:8000`)

| Method | Endpoint | Autentikasi | Keterangan |
| :--- | :--- | :--- | :--- |
| `POST` | `/api/v1/auth/token` | Publik (`throttle:login-attempt`) | Login kredensial lokal & terbitkan *Bearer Token* Sanctum. |
| `POST` | `/api/v1/auth/logout` | `Bearer Token` (`auth:sanctum`) | Cabut `currentAccessToken()` & catat event `auth.logout`. |
| `GET` | `/api/v1/me` | `Bearer Token` (`auth:sanctum`) | Profil ringkas pengguna aktif berdasarkan token. |
| `GET` | `/api/v1/contacts` | `Bearer Token` (`throttle:chat-search`) | Daftar kontak/grup paginated (`filter`, `q`, `page`). |
| `GET` | `/api/v1/messages/{receiver_id}` | `Bearer Token` (`auth:sanctum`) | Riwayat pesan DM atau Grup (`group_{id}`), dukung `before_id`/`after_id`. |
| `POST` | `/api/v1/messages/{receiver_id}` | `Bearer Token` (`throttle:chat-send`) | Kirim pesan DM/Grup (`message`, opsional `reply_to_id`). |

### 2. Audit & Analytics Service (`http://127.0.0.1:8001`)

| Method | Endpoint | Autentikasi | Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/v1/health` | Publik | Cek status layanan dan koneksi `audit.sqlite`. |
| `POST` | `/api/v1/events` | Header `X-Service-Key` | Terima metadata event (otomatis membuang *field* sensitif). |
| `GET` | `/api/v1/events` | Header `X-Service-Key` | Daftar audit log terbaru (`event_type`, `actor_identifier`, `limit`). |
| `GET` | `/api/v1/analytics/summary` | Header `X-Service-Key` | Rekap total event, aktor unik, DM vs Grup, top target, & aktivitas per jam. |

---

## 🚀 Panduan Instalasi (Quick Start)

### 1. Kebutuhan Sistem
* **PHP >= 8.2** (disarankan **PHP 8.4** dengan ekstensi `pdo_sqlite`, `mbstring`, `openssl`, `curl`)
* **Composer >= 2.x**
* **Node.js >= 18.x & NPM**
* **Laravel Herd / XAMPP / PHP Built-in Server**

### 2. Kloning Repositori
```bash
git clone [https://github.com/mochammadfarhan1611-max/sistem-komunikasi-internal-kampus.git](https://github.com/mochammadfarhan1611-max/sistem-komunikasi-internal-kampus.git)
cd sistem-komunikasi-internal-kampus
```

### 3. Instal Dependensi
```bash
composer install
npm install
```

### 4. Konfigurasi Lingkungan (`.env`)
Salin file konfigurasi lingkungan dan buat *application key*:
```bash
cp .env.example .env
php artisan key:generate
```

Pastikan pengaturan SQLite, Reverb, API UNUJA, dan Audit Service pada `.env` sudah terisi:
```env
APP_ENV=local
DB_CONNECTION=sqlite

BROADCAST_CONNECTION=reverb
REVERB_APP_ID=...
REVERB_APP_KEY=...
REVERB_APP_SECRET=...

UNUJA_SSO_BASE_URL=https://...
UNUJA_APP_ID=...
UNUJA_DEV_ID=...
UNUJA_X_TOKEN=...

AUDIT_SERVICE_ENABLED=true
AUDIT_SERVICE_URL=[http://127.0.0.1:8001](http://127.0.0.1:8001)
AUDIT_SERVICE_API_KEY=ganti-dengan-kunci-rahasia-lokal
AUDIT_SERVICE_TIMEOUT=1.5
```

### 5. Migrasi & Seeder Database
```bash
php artisan migrate --seed
```

### 6. Kompilasi Aset & Jalankan Seluruh Layanan
Bangun aset *frontend* lalu jalankan ketiga proses layanan (atau cukup jalankan skrip `jalankan.bat` di Windows):
```bash
# Kompilasi aset frontend
npm run build

# Terminal 1 — SKIK Web & Stateless API (:8000)
php artisan serve

# Terminal 2 — WebSocket Server Laravel Reverb
php artisan reverb:start

# Terminal 3 — Audit & Analytics Service Mandiri (:8001)
php -S 127.0.0.1:8001 -t services/audit-analytics-service/public
```

Akses aplikasi web di **`http://127.0.0.1:8000`** dan cek status layanan kedua di **`http://127.0.0.1:8001/api/v1/health`**.

---

## 🔑 Akun Uji Coba (Demo Login Lokal)

Pada lingkungan pengembangan lokal (`APP_ENV=local`), akun hasil *seeder* maupun sinkronisasi API menggunakan *identifier* masing-masing yang tersimpan dalam bentuk *hash bcrypt* sah di SQLite lokal:

| Role / Peran | Identitas (`NIM` / `NIDN` / `Username`) | Password Lokal | Keterangan |
| :--- | :--- | :--- | :--- |
| **Mahasiswa** | `2421400177` | `2421400177` | Mahasiswa Aktif Teknik Informatika (Fakultas Teknik) |
| **Dosen** | `<NIDN_DOSEN>` *(sesuai sinkronisasi API)* | `<NIDN_DOSEN>` | Dosen Pengampu Mata Kuliah & Dosen Wali (PA) |
| **Unit BAAK** | `unit_baak` | `unit_baak` | Biro Administrasi Akademik dan Kemahasiswaan |
| **Unit BAU** | `unit_bau` | `unit_bau` | Biro Administrasi Umum & Keuangan |
| **Unit FT** | `unit_ft` | `unit_ft` | Layanan Resmi Fakultas Teknik |
| **Unit PDSI** | `unit_pdsi` | `unit_pdsi` | Pusat Data dan Sistem Informasi |

> 💡 **Pintasan Cepat (Hanya Aktif saat `APP_ENV=local`):** Mempermudah pengujian *real-time chat* dua arah di jendela Incognito (otomatis mengembalikan `404` pada mode *production*):
> * Mahasiswa: `http://127.0.0.1:8000/dev/login/2421400177/mahasiswa`
> * Layanan BAAK: `http://127.0.0.1:8000/dev/login/unit_baak/staff_unit`
> * Layanan FT: `http://127.0.0.1:8000/dev/login/unit_ft/staff_unit`

---

## 🧪 Pengujian Otomatis (Testing)

Seluruh rangkaian pengujian fitur dan unit (*PHPUnit*) berjalan terisolasi menggunakan SQLite `:memory:` serta `Http::fake()`, mencakup alur autentikasi, *AJAX polling*, *rate limiting* (`429`), integrasi & *fault tolerance* Audit Service, unit test Audit Service mandiri, serta *Stateless REST API* Sanctum:

```bash
php artisan test --compact
```

*(Seluruh **32 tes otomatis / 369 assertions** terverifikasi 100% lulus / Passed).*

---

## 🏛️ Pengembang

Dikembangkan oleh **Mochammad Farhan** (`2421400177`)  
Program Studi Teknik Informatika — Fakultas Teknik  
**Universitas Nurul Jadid (UNUJA)**  
Karanganyar, Paiton, Probolinggo, Jawa Timur.