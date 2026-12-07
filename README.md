# Rancang Bangun Website Villa Joglo Masayu sebagai Media Promosi dan Informasi Penginapan Bernuansa Arsitektur Joglo

Sistem informasi berbasis web untuk promosi, reservasi online, pengelolaan hunian, pembayaran digital Midtrans (mode sandbox), dan pelaporan pendapatan pada Villa Joglo Masayu. Dikembangkan menggunakan PHP native, basis data MySQL/MariaDB (PDO), dan Tailwind CSS tanpa kerangka kerja backend eksternal.

> **Identitas Akademik**
> - **Mata Kuliah:** Proyek 3 — Program Studi D4 Teknik Informatika
> - **Institusi:** Universitas Logistik dan Bisnis Internasional (ULBI)
> - **Tahun Akademik:** 2026/2027
> - **Penyusun:**
>   1. **Farhan Malik Ibrahim** — NIM `714240026`
>   2. **Abdullah Averouse Ibnu Sina** — NIM `714240027`
> - **Usulan Dosen Pembimbing:** Nisa Hanum Harani, S.Kom., M.T., CDSP.

---

## 1. Latar Belakang dan Tujuan

Villa Joglo Masayu merupakan penginapan bernuansa rumah tradisional Jawa berbahan kayu jati tua yang berlokasi di Jalan Kaliurang Km 14, Sukoharjo, Kapanewon Ngaglik, Kabupaten Sleman, Daerah Istimewa Yogyakarta. Sebelum pengembangan sistem ini, informasi villa masih tersaji dalam halaman statis dengan data tipe villa yang ditulis langsung di dalam berkas JavaScript, sedangkan pemesanan dilakukan melalui percakapan WhatsApp tanpa pencatatan basis data dan tanpa verifikasi ketersediaan unit sehingga rawan terjadi bentrok jadwal.

Tujuan pembangunan sistem ini adalah menyediakan website dinamis yang:
1. Menyajikan profil arsitektur Joglo, galeri, serta katalog tipe villa yang bersumber langsung dari basis data.
2. Menyediakan alur reservasi online beserta kalender ketersediaan kamar otomatis untuk mencegah pemesanan ganda.
3. Memisahkan hak akses ke dalam empat peran (**Pelanggan**, **Pengelola**, **Pemilik**, dan **Admin**) beserta jejak audit mutasi status.
4. Mengintegrasikan gerbang pembayaran **Midtrans Snap** (mode **SANDBOX**) dan pencatatan kas tunai oleh Pengelola, serta menyajikan laporan pemasukan bulanan bagi Pemilik.

---

## 2. Status Fitur & Ringkasan per Peran

> **Catatan Pembayaran:** Pembayaran online menggunakan **Midtrans SANDBOX** (simulasi uji, **bukan** transaksi uang nyata). Metode yang benar-benar diaktifkan pada `enabled_payments` di [api/buat-pembayaran.php](api/buat-pembayaran.php) meliputi 3 kelompok: **Virtual Account** (`bca_va`, `echannel`, `bni_va`, `bri_va`, `permata_va`, `cimb_va`, `other_va`), **QRIS** (`other_qris`), dan **Minimarket** (`indomaret`, `alfamart`). Pembayaran tunai dicatat langsung oleh Pengelola.

| Fitur | Peran | Status |
|---|---|---|
| Profil villa, katalog 3 tipe Joglo, galeri, peta & tautan WhatsApp | Pengunjung | Selesai |
| Kalender ketersediaan kamar publik (baca-saja, tanpa data pribadi tamu) | Pengunjung | Selesai |
| Registrasi & login 4 peran + autentikasi Google Sign-In (`google-auth.php`) | Pengunjung / Semua | Selesai |
| Verifikasi email pelanggan (`verifikasi-email.php` + Google Apps Script) | Pelanggan | Selesai |
| Pengaturan akun pelanggan (`pengaturan-akun.php`) | Pelanggan | Selesai |
| Pengajuan reservasi online, kalkulasi tarif weekday/weekend/extrabed | Pelanggan | Selesai |
| Pembayaran Midtrans Snap (VA, QRIS, Minimarket), kode transaksi Luhn 14 digit & kode bayar | Pelanggan | Selesai |
| Struk / bukti pembayaran resmi (`struk-pembayaran.php`, `api/struk.php`) & drawer rincian | Pelanggan / Staf | Selesai |
| Batas waktu pembayaran tersimpan, kedaluwarsa otomatis & log audit (`reservasi_log`) | Sistem / Staf | Selesai |
| Perpanjangan batas bayar (+12/+24 jam, maks 2x) oleh Pengelola | Pengelola | Selesai |
| Aktivasi ulang reservasi kedaluwarsa (otomatis vs persetujuan Pengelola + penolakan otomatis) | Pelanggan / Pengelola | Selesai |
| Konfirmasi/tolak reservasi (`FOR UPDATE`), reservasi offline, blokir tanggal & catat tunai | Pengelola | Selesai |
| Kalender hunian staf (`kalender-hunian.php`) | Pengelola (kelola) / Pemilik & Admin (baca-saja) | Selesai |
| Laporan pemasukan bulanan, sumber reservasi, tingkat kedaluwarsa & laporan aktivasi ulang | Pemilik (baca-saja) | Selesai |
| Manajemen akun staf, tab transaksi pembayaran, pembatalan tunai & audit duplikat VA | Admin | Selesai |
| Antarmuka dwibahasa ID/EN (`lang/id.php`, `lang/en.php`) | Semua | Selesai |
| Widget prakiraan cuaca BMKG | - | Dihapus (diganti Payment Gateway atas arahan pembimbing) |

### Ringkasan per Peran
- **Pengunjung:** Melihat profil villa, detail 3 tipe Joglo (`villa.php`), kalender ketersediaan baca-saja, mendaftar (`daftar.php`), atau masuk (`login.php` / Google Sign-In).
- **Pelanggan:** Mengajukan reservasi (`reservasi.php`), memantau status & membayar via Midtrans Snap (`reservasi-saya.php`), menyalin kode transaksi 14 digit / kode VA / kode minimarket, memeriksa status pembayaran, mencetak struk (`struk-pembayaran.php`), mengajukan aktivasi ulang jika kedaluwarsa, dan mengelola akun (`pengaturan-akun.php`).
- **Pengelola:** Memproses permohonan reservasi, memperpanjang batas bayar, menyetujui/menolak permintaan aktivasi ulang, mencatat reservasi offline dan kas tunai (`dashboard/pengelola.php`), memblokir tanggal, serta memantau kalender hunian (`kalender-hunian.php`).
- **Pemilik:** Mengakses dashboard laporan baca-saja (`dashboard/pemilik.php`) berisi grafik pemasukan bulanan, estimasi nilai terkonfirmasi, rasio sumber reservasi, tingkat kedaluwarsa, statistik aktivasi ulang, dan kalender hunian baca-saja.
- **Admin:** Mengelola akun staf (buat akun, ubah peran, aktif/nonaktif), mengaudit daftar transaksi pembayaran, membatalkan catatan tunai dengan alasan, serta memantau laporan aktivasi ulang (`dashboard/admin.php`).

---

## 3. Teknologi dan Arsitektur

| Komponen | Teknologi | Versi (Terverifikasi) |
|---|---|---|
| Bahasa Backend | PHP Native (tanpa framework) | `>= 8.0` (teruji pada PHP `8.4.2`) |
| Basis Data | MySQL / MariaDB (PDO) | MySQL `8.0.30` (Laragon) |
| Styling & UI | Tailwind CSS + CSS kustom | `tailwindcss ^3.4.17` |
| Payment Gateway | Midtrans PHP SDK (Sandbox) | `midtrans/midtrans-php ^2.6` |
| Autentikasi Eksternal | Google API Client | `google/apiclient ^2.20` |
| Layanan Email Verifikasi | Google Apps Script HTTP Webhook | Integrasi `integrations/google-apps-script` |
| Pengujian Otomatis | PHP CLI & Python Playwright | Python Playwright (`tests/simulator_runner.py`) |

**Alur Arsitektur Singkat:**
```text
Pengguna (Browser)
   ├──> Halaman PHP (index.php, reservasi.php, reservasi-saya.php, dashboard/*.php)
   └──> Endpoint JSON (api/*.php)
           ├──> Modul Inti (includes/bootstrap.php, db.php, auth.php, helpers.php, kedaluwarsa.php, aktivasi.php)
           ├──> Basis Data MySQL (PDO Prepared Statements)
           └──> Layanan Eksternal: Midtrans Snap/Core API (Sandbox), Google OAuth, Google Apps Script Email
```

Tampilan antarmuka hasil kompilasi Tailwind CSS terdokumentasi di [docs/screenshots/](docs/screenshots/):
- [Tampilan Beranda Desktop](docs/screenshots/sesudah_desktop_1600px_scrolled.png)
- [Tampilan Beranda Mobile (390px)](docs/screenshots/sesudah_mobile_390px.png)
- [Tampilan Pelanggan Desktop](docs/screenshots/sesudah_desktop_1280px_pelanggan_longname.png)
- [Tampilan Dashboard Admin Desktop](docs/screenshots/sesudah_desktop_1600px_admin.png)

---

## 4. Struktur Folder

```text
website/
├── index.php, villa.php, daftar.php, login.php, logout.php
├── reservasi.php, reservasi-saya.php, kalender-hunian.php, struk-pembayaran.php
├── pengaturan-akun.php, google-auth.php, google-complete-profile.php
├── verifikasi-email.php, kirim-ulang-verifikasi.php, notifikasi-midtrans.php
├── api/                        # Endpoint JSON (buat-pembayaran, cek-ketersediaan, aktivasi-ulang, struk, dll.)
├── assets/                     # CSS terkompilasi (tailwind.css, app.css, style.css), JS, dan gambar
├── bin/                        # Skrip CLI penjadwalan (expire-reservasi.php)
├── config/                     # Template config.example.php dan config.php lokal (diabaikan Git)
├── dashboard/                  # Dashboard peran internal (pengelola.php, pemilik.php, admin.php)
├── database/                   # schema.sql, seed.sql, seed-demo.sql, dan migrations/ (001–009)
├── docs/                       # Dokumentasi teknis, panduan, rencana uji, dan tangkapan layar
├── includes/                   # Modul inti PHP, logika bisnis, dan layout/ (head.php, foot.php)
├── integrations/               # Kode Google Apps Script untuk pengiriman email verifikasi
├── lang/                       # Kamus dwibahasa id.php dan en.php
├── src/                        # Sumber input Tailwind CSS (input.css)
├── tests/                      # Skrip uji otomatis CLI & Playwright serta cek-i18n.php
├── composer.json               # Dependensi PHP (Midtrans SDK & Google API Client)
└── package.json                # Skrip build/watch Tailwind CSS
```

---

## 5. Prasyarat dan Instalasi

### Prasyarat
- **PHP >= 8.0** dengan ekstensi aktif: `pdo_mysql`, `curl`, `mbstring`, `openssl`, `json`, `fileinfo`, `gd`, `intl`.
- **MySQL 8.0+** (atau MariaDB yang mendukung *Stored Generated Column* seperti di Laragon/XAMPP).
- **Composer** dan **Node.js + npm**.

### Langkah Instalasi (Windows / Laragon / `php -S`)
1. **Kloning repositori & pasang dependensi:**
   ```bash
   git clone <url-repositori> website
   cd website
   composer install
   npm install
   npm run build
   ```
2. **Buat basis data:**
   Buat database bernama `villa_joglo_masayu` (collation `utf8mb4_unicode_ci`) melalui phpMyAdmin atau MySQL CLI.
3. **Impor skema dan data awal:**
   - **Instalasi baru (database kosong):** impor `database/schema.sql` lalu `database/seed.sql` (opsional: `database/seed-demo.sql` hanya untuk data contoh demo, **jangan** dipakai di produksi).
   - **Upgrade dari versi lama (database sudah terisi):** jalankan hanya berkas migrasi yang belum diterapkan secara berurutan di `database/migrations/`:
     1. `001_dwibahasa.sql`
     2. `003_pembayaran.sql`
     3. `004_reservasi_offline.sql` (atau `php database/migrations/run_004.php`)
     4. `add_email_verification.sql`
     5. `add_google_signin.sql`
     6. `005_virtual_account.sql` (atau `php database/migrations/run_005.php`)
     7. `006_reservasi_kedaluwarsa.sql` (atau `php database/migrations/run_006.php`)
     8. `007_perpanjang_kedaluwarsa.sql` (atau `php database/migrations/run_007.php`)
     9. `008_kode_transaksi_dan_minimarket.sql` (atau `php database/migrations/run_008.php`)
     10. `009_aktivasi_ulang.sql` (atau `php database/migrations/run_009.php`)
4. **Siapkan berkas konfigurasi:**
   ```bash
   cp config/config.example.php config/config.php
   ```
   Sesuaikan nilai pada `config/config.php` untuk kunci-kunci berikut (**jangan pernah memasukkan nilai rahasia ke dalam Git**):
   - Basis data: `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_CHARSET`.
   - Midtrans Sandbox (dari Dashboard Midtrans *Settings > Access Keys*): `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`, `MIDTRANS_IS_PRODUCTION`.
   - Batas waktu & aktivasi: `PEMBAYARAN_BATAS_JAM`, `PEMBAYARAN_BATAS_MIN_JAM`, `PEMBAYARAN_CHECKIN_BATAS_JAM`, `RESPONS_BATAS_JAM`, `AKTIVASI_MAKS`, `RESPONS_AKTIVASI_JAM`, `AKTIVASI_OTOMATIS_BATAS`, `JENDELA_KEDALUWARSA_HARI`.
   - Aplikasi & OAuth/Email: `APP_NAME`, `APP_URL`, `APP_DEBUG`, `EMAIL_API_URL`, `EMAIL_API_SECRET` (dari deployment Google Apps Script di `integrations/google-apps-script`), serta `GOOGLE_CLIENT_ID` (dari Google Cloud Console OAuth 2.0).
5. **Kata sandi akun Admin awal:**
   Akun bawaan dari `seed.sql` menggunakan hash contoh. Segera perbarui kata sandi melalui fungsi PHP `password_hash('kata_sandi_baru', PASSWORD_DEFAULT)` lalu jalankan `UPDATE pengguna SET password_hash = '...' WHERE peran = 'admin'`, atau buat akun admin baru langsung lewat basis data sebelum digunakan.
6. **Jalankan server lokal:**
   ```bash
   php -S 127.0.0.1:8000
   ```

Panduan instalasi rinci tersedia di [docs/PANDUAN_INSTALASI.md](docs/PANDUAN_INSTALASI.md).

---

## 6. Pengujian Pembayaran Sandbox

1. **Pembayaran via Popup Snap:** Login sebagai Pelanggan, buka `reservasi-saya.php` pada reservasi berstatus `dikonfirmasi`, lalu pilih metode **Virtual Account**, **QRIS**, atau **Minimarket**.
2. **Simulator Midtrans:** Selesaikan pembayaran uji menggunakan halaman Simulator Midtrans Sandbox yang sesuai (VA Bank, QRIS, Alfamart, Indomaret, atau Deeplink e-wallet).
   - Catatan: PIN pembayaran tidak pernah diminta di website Villa Joglo Masayu. Pada simulator e-wallet (misal ShopeePay), masukkan PIN uji resmi dari dokumentasi Midtrans Sandbox.
3. **Sinkronisasi Status:**
   - **Webhook lokal:** Gunakan `ngrok http 8000` dan daftarkan URL `<ngrok-url>/notifikasi-midtrans.php` pada *Payment Notification URL* di Dashboard Midtrans Sandbox.
   - **Manual:** Klik tombol **"Cek status pembayaran"** pada kartu reservasi di `reservasi-saya.php` untuk memicu sinkronisasi langsung ke Midtrans API (`api/cek-status-pembayaran.php`).

---

## 7. Keamanan Dasar

- **PDO Prepared Statements:** Seluruh kueri basis data memakai parameter terikat (`prepare`/`execute`) untuk mencegah SQL Injection.
- **Escape Output (`e()`):** Semua keluaran teks pengguna ke HTML di-escape menggunakan `htmlspecialchars` via helper `e()`.
- **Hashing Kata Sandi:** Kata sandi di-hash menggunakan `password_hash(..., PASSWORD_DEFAULT)` dan diverifikasi dengan `password_verify()`.
- **Proteksi CSRF & RBAC:** Seluruh aksi pengubah data wajib lolos `csrf_verify()` dan `require_role(...)`, serta proteksi anti-IDOR pada endpoint reservasi, pembayaran, aktivasi ulang, dan struk.
- **Verifikasi Signature Webhook:** `notifikasi-midtrans.php` memvalidasi `signature_key` SHA-512 (`order_id + status_code + gross_amount + MIDTRANS_SERVER_KEY`) sebelum memutasi data pembayaran.
- **Isolasi Kunci Rahasia:** `config/config.php` dan `tmp/` dikecualikan melalui `.gitignore`. **Jangan pernah melakukan commit terhadap `config/config.php` atau menuliskan kunci/secret di kode maupun dokumentasi.**

---

## 8. Ringkasan Pengujian

Rencana pengujian sistem terdokumentasi di [docs/RENCANA_UJI.md](docs/RENCANA_UJI.md) yang memuat **102 skenario** (`T-01` s.d. `T-18` dan `T-55` s.d. `T-138`):
- **Skenario Proposal (`T-01` s.d. `T-18`):** `T-13` dan `T-14` (cuaca BMKG) dibatalkan/dihapus; **16 skenario lainnya (`T-01` s.d. `T-12`, `T-15` s.d. `T-18`) kolom hasilnya masih kosong** (menunggu demonstrasi pengujian formal).
- **Skenario Fitur Lanjutan (`T-55` s.d. `T-138`):** Telah dieksekusi melalui skrip uji otomatis di `tests/` (`test_kedaluwarsa.php`, `test_kedaluwarsa_lanjutan.php`, `test_virtual_account.php`, `test_struk.php`, `matriks-pembayaran.php`, `test_aktivasi_ulang.php`, dan `cek-i18n.php`) dan seluruh skenario sukses maupun skenario negatif/pembatalan (`T-116` s.d. `T-118`) telah tercatat hasilnya di [docs/RENCANA_UJI.md](docs/RENCANA_UJI.md).

---

## 9. Keterbatasan dan Perbedaan dari Proposal

Ringkasan perbedaan antara proposal awal dan kondisi nyata saat ini (selengkapnya di [docs/SINKRONISASI_PROPOSAL.md](docs/SINKRONISASI_PROPOSAL.md) dan [docs/CATATAN_PENGEMBANGAN.md](docs/CATATAN_PENGEMBANGAN.md)):
1. **Penghapusan Widget Cuaca BMKG:** Digantikan sepenuhnya oleh modul Payment Gateway Midtrans dan pencatatan tunai atas arahan dosen pembimbing.
2. **Mode Sandbox & Tanpa Refund Otomatis:** Pembayaran online hanya berjalan di Midtrans Sandbox (uang uji). Jika terjadi pembayaran ganda atau pembayaran terlambat saat kamar terisi penuh, dana ditandai `ganda` untuk penanganan pengembalian dana (*refund*) manual oleh staf di luar sistem.
3. **Pemicu Kedaluwarsa Tanpa Cron Bawaan:** Pengecekan reservasi & permintaan aktivasi kedaluwarsa berjalan secara oportunistik (setiap 60 detik saat halaman diakses) atau melalui penjadwal eksternal Task Scheduler/Cron ke `bin/expire-reservasi.php`.
4. **Data Placeholder Frontend:** Beberapa elemen di antarmuka publik masih menggunakan data contoh, antara lain foto eksternal di `index.php`, tautan peta Google Maps umum (`Yogyakarta`), dan nomor WhatsApp dummy (`6281234567890`) di `reservasi-saya.php`.
5. **Pengujian Formal Proposal:** Skenario `T-01` s.d. `T-18` di `docs/RENCANA_UJI.md` belum diisi hasil demonstrasi formalnya.

---

## 10. Dokumentasi Lanjutan, Alur Git, dan Kontributor

### Daftar Dokumentasi di `docs/`
- [docs/PANDUAN_INSTALASI.md](docs/PANDUAN_INSTALASI.md) — Panduan instalasi lengkap dan konfigurasi penjadwal kedaluwarsa.
- [docs/PANDUAN_PENGGUNAAN.md](docs/PANDUAN_PENGGUNAAN.md) — Panduan penggunaan sistem per peran pengguna.
- [docs/STRUKTUR_DATABASE.md](docs/STRUKTUR_DATABASE.md) — ERD, kamus data, dan relasi tabel basis data.
- [docs/RENCANA_UJI.md](docs/RENCANA_UJI.md) — Tabel skenario pengujian sistem (`T-01` s.d. `T-138`).
- [docs/SINKRONISASI_PROPOSAL.md](docs/SINKRONISASI_PROPOSAL.md) — Daftar penyesuaian implementasi terhadap naskah proposal.
- [docs/CATATAN_PENGEMBANGAN.md](docs/CATATAN_PENGEMBANGAN.md) — Catatan teknis riwayat pengembangan bertahap.
- [docs/DESIGN_TOKENS.md](docs/DESIGN_TOKENS.md), [docs/AUDIT_FRONTEND.md](docs/AUDIT_FRONTEND.md), [docs/AUDIT_LANJUTAN.md](docs/AUDIT_LANJUTAN.md), [docs/DIAGNOSIS_HEADER.md](docs/DIAGNOSIS_HEADER.md), [docs/INTEGRASI_MANUAL.md](docs/INTEGRASI_MANUAL.md), [docs/PARITAS_VISUAL.md](docs/PARITAS_VISUAL.md), [docs/PERUBAHAN_FRONTEND.md](docs/PERUBAHAN_FRONTEND.md).

### Alur Kerja Git
- Selalu lakukan `git pull` sebelum `git push`, dan hindari `git push --force` pada branch `main`.
- Setiap perubahan skema basis data wajib dibuatkan berkas migrasi bernomor urut berikutnya di `database/migrations/` yang bersifat idempoten.

### Kontributor (Berdasarkan `git log`)
- `farhan123853` (Farhan Malik Ibrahim): 61 commit — antarmuka frontend/Tailwind, backend PHP, skema & migrasi `001`–`009`, integrasi Midtrans, kedaluwarsa & aktivasi ulang, pengujian, serta dokumentasi.
- `Averouse` (Abdullah Averouse Ibnu Sina): 3 commit — penggabungan PR #1, fitur verifikasi email pelanggan (PR #2), dan autentikasi Google Sign-In (PR #3).
- `getgli`: 2 commit — perbaikan SQL awal serta pembaruan dependensi `npm`.

---

*Proyek ini dikembangkan untuk keperluan akademik Proyek 3 — D4 Teknik Informatika, Universitas Logistik dan Bisnis Internasional (ULBI).*
