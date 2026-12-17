# Sinkronisasi & Penyelarasan Proposal — Villa Joglo Masayu

Dokumen ini mencatat daftar perbedaan dan penyesuaian antara naskah Proposal Proyek 3 (*Rancang Bangun Website Villa Joglo Masayu sebagai Media Promosi dan Informasi Penginapan Bernuansa Arsitektur Joglo*) dengan implementasi teknis perangkat lunak yang dibangun.

---

## 1. Lokasi Geografis Villa

- **Tercantum pada Naskah Proposal:**
  Pada Bab 1.1 (Latar Belakang, halaman 2) sempat tertulis lokasi berada di *Subang, Jawa Barat*.
- **Kondisi Nyata & Implementasi Sistem:**
  Di seluruh bagian proposal lainnya (Ringkasan Eksekutif, Bab 2 Analisis Kebutuhan, Lampiran Kontribusi), serta data frontend dan peta kontak asli, lokasi villa yang sebenarnya adalah:
  **Jl. Kaliurang Km 14, Sukoharjo, Kapanewon Ngaglik, Kabupaten Sleman, Daerah Istimewa Yogyakarta.**
- **Tindakan Penyelarasan:**
  Sistem secara konsisten menggunakan lokasi **Sleman, D.I. Yogyakarta**, termasuk untuk penentuan titik peta Google Maps.

---

## 2. Pembaruan Skema Master Data & Tarif Villa

- **Tercantum pada Naskah Proposal (Tabel 3.3 & ERD Awal):**
  Tabel `tipe_villa` hanya mencantumkan atribut sederhana: `kapasitas` dan `harga_per_malam`.
- **Kondisi Nyata pada Kode Frontend Asli (`script.js`):**
  Bisnis perhotelan/villa menerapkan diferensiasi tarif dan kapasitas:
  - Tarif Hari Kerja (**Weekday**: Senin–Kamis).
  - Tarif Akhir Pekan (**Weekend**: Jumat–Minggu).
  - Biaya kasur tambahan (**Extra Bed** per orang per malam).
  - Kapasitas dasar tamu (**Kapasitas Standar**) dan batas toleransi (**Kapasitas Maksimal**).
- **Tindakan Penyelarasan:**
  Skema tabel `tipe_villa` diperbarui menjadi:
  `kapasitas_standar`, `kapasitas_maks`, `harga_weekday`, `harga_weekend`, `harga_extrabed`, `jumlah_unit`, `deskripsi`, `fasilitas`.
  Hal ini membuat sistem mampu melakukan perhitungan tarif menginap campuran secara akurat sesuai data riil.

---

## 3. Penghitungan & Snapshot Estimasi Nilai Reservasi

- **Tercantum pada Naskah Proposal:**
  Menyimpan `harga_per_malam_saat_pesan` dan `estimasi_total`.
- **Implementasi Sistem:**
  Diselaraskan dengan skema harga baru:
  - Kolom snapshot: `harga_weekday_saat_pesan`, `harga_weekend_saat_pesan`, `harga_extrabed_saat_pesan`, dan `estimasi_total`.
  - Formula kalkulasi:
    $$\text{Estimasi Total} = (\text{malam\_weekday} \times \text{tarif\_weekday}) + (\text{malam\_weekend} \times \text{tarif\_weekend}) + (\text{extra\_bed} \times \text{tarif\_extrabed} \times \text{total\_malam})$$
  - Seluruh antarmuka laporan Pemilik wajib menyertakan label: *"estimasi, bukan uang masuk aktual"* karena pencatatan pembayaran kas fisik berada di luar ruang lingkup proyek.

---

## 4. Pembatalan Fitur Cuaca BMKG dan Penggantian dengan Payment Gateway Midtrans

Atas arahan dan persetujuan dosen pembimbing proyek, fitur prakiraan cuaca eksternal BMKG **dibatalkan dan digantikan sepenuhnya oleh Payment Gateway (Midtrans Snap mode sandbox dan pencatatan pembayaran tunai manual)**.

### Bagian Proposal yang Wajib Direvisi pada Naskah Akhir:
1. **Ringkasan Eksekutif & Abstrak**:
   - Menghapus klausa integrasi prakiraan cuaca BMKG.
   - Menambahkan deskripsi integrasi sistem pembayaran digital multi-metode (Virtual Account bank dan e-wallet via Midtrans Snap mode sandbox) serta pencatatan kas tunai oleh pengelola.
2. **Bab 1.2 (Identifikasi Masalah & Masalah 3)**:
   - Masalah ke-3 ("belum tersedianya informasi cuaca lokal") digantikan dengan masalah autentikasi dan alur pembayaran reservasi yang belum otomatis dan rawan sengketa.
3. **Bab 1.3 (Rumusan Masalah 2) & Bab 1.4 (Tujuan Penelitian 2)**:
   - Rumusan masalah dan tujuan integrasi web service cuaca digantikan dengan: *"Bagaimana merancang dan membangun modul integrasi payment gateway Midtrans dan pencatatan tunai guna mendukung otomatisasi konfirmasi pembayaran reservasi?"*
4. **Bab 1.5 & 1.6 (Batasan Masalah)**:
   - Menghapus batasan cuaca (kode wilayah adm4, cache cuaca).
   - Menghapus keterbatasan lama "tanpa pembatalan otomatis" karena sistem kini telah memiliki modul kedaluwarsa otomatis (`expire_reservasi_lewat_batas()`).
   - Menambahkan batasan sistem pembayaran dan siklus reservasi: mode sandbox Midtrans (tidak memproses dana riil), metode pembayaran dibatasi pada VA bank dan e-wallet (tanpa kartu kredit), pembayaran penuh tanpa uang muka (DP); pengecekan kedaluwarsa otomatis berjalan secara oportunistik (dengan throttle 60 detik) atau terjadwal via CLI (`bin/expire-reservasi.php`); serta pembayaran terlambat yang bentrok dengan jadwal kamar yang telah terisi penuh memerlukan proses pengembalian dana (*refund*) secara manual di luar gateway.
5. **Kebutuhan Fungsional (F-02 dan F-03)**:
   - F-02 (Konsumsi API Cuaca BMKG) dan F-03 (Tampilan Widget Prakiraan Cuaca 3 Hari) dihapus dan digantikan oleh:
     - **F-15**: Pembuatan transaksi Snap token pembayaran digital (VA dan E-wallet) via Midtrans API.
     - **F-16**: Penanganan webhook notifikasi pembayaran otomatis dari Midtrans.
     - **F-17**: Pencatatan pembayaran tunai manual oleh Pengelola dan pembatalan catatan oleh Admin.
     - **F-18**: Laporan keuangan pemasukan bulanan berdasarkan tanggal pembayaran aktual untuk Pemilik dan tab Transaksi untuk Admin.
6. **Skenario Pengujian (T-13 dan T-14)**:
   - T-13 dan T-14 dihapus dari rencana uji (diberi tanda dibatalkan).
   - Digantikan oleh kelompok skenario pengujian pembayaran T-31 s.d. T-54.
7. **Tabel 2.1 (Tinjauan Pustaka & Dokumentasi BMKG)**:
   - Referensi API BMKG diganti dengan telaah teknis dokumentasi resmi Midtrans Snap API dan Core API.
8. **Bab 2.4 & Gambar Arsitektur Sistem (Gambar 3.1, Tabel 3.2, Tabel 3.6)**:
   - Komponen layanan eksternal BMKG dan mekanisme cache lokal (`cache/cuaca.json`) diganti dengan komponen Midtrans Payment Gateway, library resmi `midtrans/midtrans-php` via Composer, serta skema tabel `pembayaran`.
9. **Bab 6 (Analisis Risiko Sistem)**:
   - Risiko ketidaktersediaan server BMKG dihapus.
   - Diganti dengan mitigasi risiko payment gateway: pengamanan `MIDTRANS_SERVER_KEY` (hanya di server/config lokal), verifikasi `signature_key` SHA-512 webhook, penanganan webhook ganda/idempoten, dan penanganan status pembayaran ganda (*settlement* terlambat setelah tunai).
10. **Lembar Kontribusi Penyusun & Referensi [11]**:
    - Kontribusi modul cuaca diganti modul pembayaran Midtrans.
    - Referensi nomor [11] (BMKG Open Data API) dihapus dari daftar pustaka dan digantikan oleh dokumentasi resmi Midtrans (docs.midtrans.com).
11. **Kesimpulan**:
    - Menyesuaikan butir kesimpulan implementasi sistem dengan menyertakan keandalan modul pembayaran dan laporan pemasukan eksekutif.

---

## 5. Penyelarasan Kalender Ketersediaan, Reservasi Offline, dan Pemblokiran Tanggal (Tahap 11)

### Bagian Proposal yang Direvisi:
1. **Bab 1.2 (Identifikasi Masalah & Batasan Masalah Poin 4)**:
   - Masalah pencatatan reservasi saluran ganda: selain reservasi daring oleh pelanggan terdaftar, villa juga sering menerima tamu langsung (*walk-in*), pemesanan via WhatsApp, dan panggilan telepon. Saluran offline ini kini dapat dicatat secara terpusat oleh staf Pengelola.
2. **Perluasan Kebutuhan Fungsional F-08**:
   - F-08 yang semula hanya memeriksa ketersediaan berdasarkan reservasi `dikonfirmasi` kini diperluas menjadi **fungsi ketersediaan terpadu `hitung_ketersediaan()`**:
     $$\text{Unit Terpakai Malam } D = \text{Reservasi Terkonfirmasi} + \text{Blokir Tanggal Aktif}$$
   - Reservasi `menunggu` berstatus sebagai peringatan ketersediaan dan tidak memblokir unit (sesuai aturan bisnis F-08 proposal awal).
3. **Penambahan Kebutuhan Fungsional Baru**:
   - **F-19**: Kalender Ketersediaan Tanggal Interaktif (dua bulan berdampingan di desktop, satu bulan di mobile, navigasi bulan, indikator pola aksesibel).
   - **F-20**: Pencatatan Reservasi Offline (*walk-in*, WhatsApp, telepon) dengan validasi ketersediaan real-time dan opsi pencatatan tunai atomik.
   - **F-21**: Pemblokiran Tanggal (*Date Blocking*) untuk pemeliharaan/perbaikan villa dan penggunaan pribadi pemilik.
   - **F-22**: Kalender Hunian Staf (*Occupancy Calendar*) dengan visualisasi jadwal hunian bulanan per unit villa dan tampilan agenda pada perangkat mobile.
4. **Pembaruan Diagram ERD dan Kamus Data (Tabel 3.3)**:
   - Tabel `reservasi`: `id_pelanggan` diubah menjadi nullable; penambahan kolom `nama_tamu`, `kontak_tamu`, `sumber` (`online`, `walk_in`, `whatsapp`, `telepon`), dan `dibuat_oleh`.
   - Tabel baru `blokir_tanggal`: `id_blokir`, `id_tipe`, `tanggal_mulai`, `tanggal_selesai`, `alasan`, `dibuat_oleh`, `dibuat_pada`, `dibatalkan_pada`.
5. **Pembaruan Use Case Diagram**:
   - Aktor Pengelola: Mengelola reservasi offline, memblokir tanggal kamar, dan melihat kalender hunian.
   - Aktor Pemilik & Admin: Memantau kalender hunian dalam mode *Read-Only*.
6. **Tabel Pengujian Sistem (Tabel 4.2)**:
   - Penambahan skenario uji ketersediaan dan reservasi offline: **T-55 s.d. T-67**.
7. **Keterbatasan Bisnis Sistem**:
   - Permintaan reservasi berstatus `menunggu` tidak memblokir kalender ketersediaan; jika terjadi bentrok jadwal akibat konfirmasi reservasi lain, permintaan tersebut ditandai "Bentrok" di dashboard dan Pengelola menindaklanjutinya secara manual via WhatsApp.
   - *TODO Master Data*: Jumlah unit aktual (`jumlah_unit`) per tipe villa saat ini bernilai default 1 unit sesuai data awal; perlu dikonfirmasi kembali dengan pemilik jika terdapat penambahan unit fisik di masa mendatang.

---

## 6. Catatan Penambahan Fitur Otentikasi Lanjutan (Verifikasi Email & Google Sign-In)

Fitur verifikasi email pelanggan dan login dengan Google Sign-In merupakan penambahan di luar cakupan proposal awal (tidak ada di proposal):
1. **Entitas Basis Data `pengguna`**:
   - Penambahan kolom `email_verified_at DATETIME NULL` untuk menyimpan waktu verifikasi email pelanggan (akun lama dan akun internal staf ditandai otomatis terverifikasi).
   - Penambahan kolom `google_id VARCHAR(255) NULL` beserta indeks unik `uq_pengguna_google_id` untuk pemetaan identitas akun Google ke profil pelanggan lokal.
2. **Tabel Baru `email_verification_tokens`**:
   - Menyimpan hash token SHA-256 untuk tautan aktivasi email dengan batas kedaluwarsa dan status penggunaan.
3. **Aturan Bisnis & Integrasi**:
   - Pelanggan yang belum memverifikasi email dibatasi untuk membuat reservasi villa baru (diarahkan ke pengaturan akun), namun akun lama tetap dapat login dan mengakses reservasi yang sudah dibuat.
   - Layanan pengiriman email menggunakan Google Apps Script webhook eksternal, dan Google Sign-In menggunakan Google Identity Services (GIS). Keduanya dirancang tidak memblokir aplikasi bila kredensial belum diisi (gagal rapi dengan pesan konfigurasi).

---

## 7. Penyelarasan Modul Virtual Account & Kode Pembayaran Unik (F-24 / Permintaan Dosen Pembimbing)

### Latar Belakang & Kebutuhan:
Sesuai arahan dosen pembimbing skripsi/proyek, setiap transaksi pembayaran non-tunai wajib memiliki kode Virtual Account (VA) yang unik, terlihat, dan tercatat dalam sistem basis data guna keperluan audit dan verifikasi rekonsiliasi perbankan.

### Keputusan Arsitektur:
- **Opsi Terpilih: Opsi 1 (Midtrans Snap Integrasi Penuh)**. Alur popup Midtrans Snap tetap dipertahankan. Nomor VA dan kode pembayaran resmi diterbitkan secara dinamis oleh Midtrans Payment API setelah pelanggan menentukan bank tujuan di antarmuka Snap.
- Sistem menangkap nomor VA tersebut secara real-time melalui webhook notifikasi Midtrans (`notifikasi-midtrans.php`) dan sinkronisasi manual (`sinkron_pembayaran()`), lalu menyimpannya secara persisten pada tabel `pembayaran`.
- **Tidak ada rekayasa nomor VA buatan sendiri** (tidak membuat pola nomor VA mandiri tanpa verifikasi perbankan) agar tetap tunduk pada spesifikasi standar perbankan Midtrans Core/Snap API.

### Pembaruan Basis Data (Migrasi `005_virtual_account.sql`):
1. **Entitas `pembayaran`**:
   - `bank_atau_toko VARCHAR(50) NULL`: Menyimpan identitas penerbit pembayaran (misal: `bca`, `bni`, `bri`, `echannel`/mandiri, `permata`, `indomaret`, `alfamart`).
   - `kode_pembayaran VARCHAR(100) NULL`: Nomor Virtual Account atau kode pembayaran unik dari Midtrans.
   - `kedaluwarsa_pada DATETIME NULL`: Batas waktu pembayaran (zona WIB).
   - `kode_dibuat_pada DATETIME NULL`: Waktu pencatatan kode pembayaran pertama kali.
   - Indeks: `idx_pembayaran_kode_va (kode_pembayaran)` untuk optimalisasi pencarian dan pencegahan bentrok data.

### Pembaruan Logika Bisnis & Antarmuka:
1. **Helper Ekstraksi & Format (`includes/helpers.php`)**:
   - `ekstrak_data_va_midtrans()`: Mengekstrak array respons Midtrans untuk berbagai format (`va_numbers`, `bill_key`/`biller_code` Mandiri, `permata_va_number`, `payment_code` cstore).
   - `cek_duplikat_kode()`: Memeriksa dan menandai riwayat transaksi jika terdapat duplikasi kode pembayaran aktif antar-order berbeda.
   - `samarkan_kode_pembayaran()`: Masking nomor VA (misal `••••4567`) setelah status transaksi `lunas` demi perlindungan privasi.
   - `ambil_petunjuk_transfer()`: Menyediakan 3 langkah instruksi pembayaran bilingual (ID/EN) terstruktur berdasarkan bank yang dipilih.
2. **Antarmuka Pelanggan (`reservasi-saya.php`)**:
   - Menampilkan kartu kode pembayaran lengkap dengan countdown timer, tombol salin ke papan klip, tombol ganti metode pembayaran, dan tombol konfirmasi WhatsApp.
3. **Antarmuka Pengelola & Administrator (`dashboard/pengelola.php`, `dashboard/admin.php`, `struk-pembayaran.php`)**:
   - Menyediakan kolom pencarian multi-kriteria berbasis nomor VA, Order ID, dan nama tamu.
   - Menampilkan riwayat percobaan pembayaran per reservasi tanpa risiko overcounting pemasukan.
4. **Pembaruan Pengujian (Tabel 4.2 / `docs/RENCANA_UJI.md`)**:
   - Penambahan skenario uji **T-76 s.d. T-83** yang mencakup keunikan nomor VA, pergantian metode pembayaran, penyamaran pasca-lunas, idempotensi webhook, deteksi duplikasi kode, hak akses anti-IDOR, format minimarket/WIB, dan dwibahasa petunjuk bayar.

---

## 8. Penyelarasan Siklus Hidup Reservasi: Batas Bayar, Status 'Kedaluwarsa', dan Audit Trail (Permintaan Dosen Pembimbing)

### Latar Belakang & Identifikasi Masalah:
Pada implementasi sebelumnya, reservasi berstatus `'dikonfirmasi'` yang tidak kunjung dilunasi tamu hanya diberi label *"Lewat batas bayar"*, namun statusnya tetap `'dikonfirmasi'` dan tanggalnya tetap terkunci di kalender hunian ("menggantung"). Dosen pembimbing mengarahkan agar **tidak ada reservasi dengan nasib tidak jelas**.

### Keputusan Arsitektur & Aturan Bisnis:
1. **Kedaluwarsa Otomatis**: Dilakukan secara otomatis oleh sistem tanpa intervensi manual staf.
2. **Formula Batas Waktu Bayar**:
   - **Online**: Waktu konfirmasi + `PEMBAYARAN_BATAS_JAM` (24 jam), dibatasi maksimal pukul 12:00 WIB pada hari check-in, dan tidak kurang dari 2 jam sejak konfirmasi.
   - **Tunai di Villa**: Tamu berhak memilih opsi "Bayar tunai di villa" yang memperpanjang batas bayar hingga pukul 23:59:59 WIB pada hari check-in.
   - **Reservasi Offline**: Reservasi walk-in/telepon yang dibuat langsung oleh staf tidak memiliki batas bayar otomatis (`batas_bayar_pada = NULL`).
3. **Pelepasan Unit Kamar**: Hanya status `'dikonfirmasi'` yang memblokir tanggal ketersediaan. Saat status berubah menjadi `'kedaluwarsa'`, unit kamar seketika terlepas kembali ke kalender untuk tamu lain.

### Pembaruan Basis Data (Migrasi `006_reservasi_kedaluwarsa.sql`):
1. **Entitas `reservasi`**:
   - Penambahan kolom: `batas_bayar_pada DATETIME NULL`, `rencana_bayar ENUM('online','tunai') DEFAULT 'online'`, dan `kedaluwarsa_pada DATETIME NULL`.
   - Perluasan enum `status` menjadi: `'menunggu'`, `'dikonfirmasi'`, `'ditolak'`, `'dibatalkan'`, `'kedaluwarsa'`.
   - Indeks komposit: `idx_reservasi_status_batas (status, batas_bayar_pada)`.
2. **Tabel Baru `reservasi_log`**:
   - Kolom: `id_log (PK)`, `id_reservasi (FK)`, `dari_status`, `ke_status`, `oleh_pengguna (FK, NULL=Sistem)`, `alasan`, `dibuat_pada`.
   - Menjadi sumber kebenaran audit trail untuk seluruh mutasi status reservasi di aplikasi.

### Penambahan Kebutuhan Fungsional Baru:
- **F-24**: Penentuan dan Penyimpanan Batas Waktu Pembayaran Tersimpan (`batas_bayar_pada`).
- **F-25**: Algoritma Kedaluwarsa Otomatis (`expire_reservasi_lewat_batas()`) dengan pemicu oportunistik (flock 60 detik) dan skrip CLI penjadwalan (`bin/expire-reservasi.php`).
- **F-26**: Aksi Pelanggan Memilih Rencana Bayar (Tunai di Villa vs Kembali Bayar Online) terlindungi CSRF dan anti-IDOR.
- **F-27**: Rekonsiliasi Pembayaran Terlambat (Late Payment): Reaktivasi otomatis jika kamar masih kosong vs Penanda `'ganda'` / `'perlu ditinjau'` jika kamar sudah terisi penuh.
- **F-28**: Panel Riwayat Audit Status Reservasi (`reservasi_log`) pada dashboard Pengelola.

### Pembaruan Pengujian (Tabel 4.2 / `docs/RENCANA_UJI.md`):
- Penambahan skenario uji **T-84 s.d. T-96** (13 skenario lengkap) yang mencakup seluruh aspek algoritma batas bayar, pelepasan tanggal kalender, penundaan transaksi aktif, idempotensi, aksi bayar tunai, formula jam 12/2 jam, reaktivasi vs bentrok ganda, sinkronisasi expiry Midtrans < 5 menit, guard CLI SAPI, pencatatan log audit, anti-IDOR, dan responsivitas dwibahasa.

---

## 9. Fitur Kedaluwarsa Lanjutan: Perpanjangan Batas Bayar & Reaktivasi Reservasi

### Keputusan Bisnis & Arsitektur:
1. **Perpanjangan Batas Bayar (+12 Jam / +24 Jam)**:
   - Pengelola dapat memperpanjang batas bayar reservasi terkonfirmasi yang belum lunas.
   - Pilihan perpanjangan dibatasi ketat: hanya +12 atau +24 jam, maksimal 2 kali perpanjangan per reservasi (`perpanjang_kali` <= 2).
   - Pengelola wajib mengisi alasan perpanjangan; mutasi dicatat secara audit trail di tabel `reservasi_log`.
2. **Reaktivasi Reservasi Kedaluwarsa**:
   - Hanya berlaku untuk reservasi dengan status `'kedaluwarsa'`.
   - Wajib dieksekusi dalam transaksi basis data dengan penguncian mutex (`tipe_villa` row lock) dan pemeriksaan ketersediaan kamar `hitung_ketersediaan()`.
   - Jika kamar masih tersedia: status berubah kembali menjadi `'dikonfirmasi'`, `batas_bayar_pada` diatur 24 jam ke depan, `perpanjang_kali` direset ke 0, dan dicatat di `reservasi_log`.
   - Jika kamar sudah penuh: transaksi dibatalkan (rollback) dengan pesan kesalahan informatif yang merinci tanggal-tanggal bentrok.
3. **Pembaruan Basis Data (Migrasi `007_perpanjang_kedaluwarsa.sql`)**:
   - Kolom `perpanjang_kali TINYINT NOT NULL DEFAULT 0` pada tabel `reservasi`.
4. **Pembaruan Pengujian (Tabel 4.2 / `docs/RENCANA_UJI.md`)**:
   - Penambahan skenario uji **T-97 s.d. T-104**.

---

## 10. Penyempurnaan Gerbang Pembayaran: Pembatasan Popup 3 Kelompok, Kode Transaksi Luhn 14 Digit, & Minimarket

### Latar Belakang & Identifikasi Kebutuhan:
Untuk meningkatkan pengalaman pengguna dan kemudahan audit kasir/pembukuan:
1. Antarmuka popup Snap dibatasi ketat hanya menampilkan 3 kelompok metode pembayaran terpadu (Virtual Account, QRIS, Minimarket).
2. Setiap transaksi keuangan memiliki identitas unik berupa **Kode Transaksi** angka 14 digit dengan digit pemeriksa Luhn.
3. Penangkapan kode bayar untuk kanal minimarket ritel (Indomaret & Alfamart) serta pengujian otomatis menyeluruh di lingkungan Sandbox Midtrans.

### Pembaruan Basis Data (Migrasi `008_kode_transaksi_dan_minimarket.sql`):
1. **Entitas `pembayaran`**:
   - Kolom baru: `kode_transaksi VARCHAR(20) NOT NULL` dengan indeks unik `uq_pembayaran_kode_transaksi`.
   - Perluasan enum `metode_kelompok` mencakup `'minimarket'`.
   - Backfill 14-digit Luhn unik untuk seluruh data transaksi lama sebelum penegakan indeks unik.

### Pembaruan Logika Bisnis & Antarmuka:
1. **Helper Algoritma Luhn (`includes/helpers.php`)**:
   - `hitung_luhn_check_digit()`: Menghitung digit pemeriksa mod-10 Luhn.
   - `validasi_luhn()`: Memvalidasi keabsahan angka menggunakan rumus Luhn.
   - `buat_kode_transaksi()`: Menghasilkan 14 digit angka berformat `YYMMDD` + 7 digit acak + 1 digit Luhn.
   - `format_kode_transaksi()`: Memformat angka ke dalam grup `4-4-4-2` (misal: `2611 2930 4436 04`).
   - `simpan_pembayaran_dengan_kode_transaksi()`: Menangani tabrakan SQLSTATE 23000 secara otomatis hingga 5x percobaan.
2. **Pembatasan Popup Snap (`api/buat-pembayaran.php`)**:
   - `enabled_payments` diatur spesifik: seluruh kode VA aktif, `other_qris` (menggantikan pemisahan gopay/shopeepay), `indomaret`, dan `alfamart`.
   - Pencegahan token usang (*stale token*): jika konfigurasi kanal berubah, token Snap lama otomatis dibatalkan dan dibuatkan sesi baru.
3. **Penyajian Kode Transaksi & Kode Bayar**:
   - Antarmuka tamu (`reservasi-saya.php`), Struk Resmi (`struk-pembayaran.php`, `api/struk.php`), Panel Pengelola (`dashboard/pengelola.php`), dan Tab Transaksi Admin (`dashboard/admin.php`).
   - Tersedia tombol salin instan dengan toast dwibahasa dan dukungan pencarian multi-kriteria berbasis kode transaksi.
4. **Matriks Pengujian Otomatis Sandbox Playwright (`tests/matriks-pembayaran.php`, `tests/simulator_runner.py`)**:
   - Pengujian terotomatisasi penuh pada 11 kanal aktif (BCA, Mandiri, BNI, BRI, Permata, CIMB, Indomaret, Alfamart, QRIS, GoPay, ShopeePay termasuk pengisian PIN `123456`).
   - Penambahan skenario uji **T-105 s.d. T-123** di `docs/RENCANA_UJI.md`.

---

## 11. Alur Aktivasi Ulang Reservasi Kedaluwarsa

### Pembaruan Basis Data (Migrasi `009_aktivasi_ulang.sql`):
- Penambahan kolom `reservasi.aktivasi_kali TINYINT NOT NULL DEFAULT 0`.
- Tabel baru `permintaan_aktivasi` (`id_permintaan`, `id_reservasi`, `id_pelanggan`, `alasan_kode`, `alasan_teks`, `status`, `diputuskan_oleh`, `catatan_keputusan`, `dibuat_pada`, `diputuskan_pada`, serta kolom generated `diajukan_key` dengan `UNIQUE INDEX` untuk menjamin maksimal 1 permintaan `'diajukan'` per reservasi).
- Struktur tabel dan ERD diperbarui pada [STRUKTUR_DATABASE.md](STRUKTUR_DATABASE.md).

### Penambahan Kebutuhan Fungsional Baru:
- **F-29**: Pengajuan Aktivasi Ulang oleh Pelanggan (`ajukan_aktivasi`) dengan whitelist alasan dan persetujuan otomatis bersyarat (`AKTIVASI_MAKS = 1`, `AKTIVASI_OTOMATIS_BATAS = 2`, `JENDELA_KEDALUWARSA_HARI = 90`).
- **F-30**: Pembatalan Permintaan Aktivasi oleh Pelanggan (`batalkan_aktivasi`) dan Keputusan Pengelola (`setujui_aktivasi`, `tolak_aktivasi`).
- **F-31**: Penolakan Otomatis (`tolak_permintaan_aktivasi_bentrok`) saat konfirmasi online, reservasi offline, aktivasi ulang, blokir tanggal, atau pembayaran terlambat mengisi ketersediaan unit.
- **F-32**: Kedaluwarsa Permintaan Aktivasi (`expire_permintaan_aktivasi_lewat_batas`) melewati `RESPONS_AKTIVASI_JAM` (24 jam) atau jam check-in tanpa menghabiskan jatah aktivasi.
- **F-33**: Penanda Penyalahgunaan Pengelola (jumlah kedaluwarsa 90 hari & peringatan >= 2 reservasi dikonfirmasi belum dibayar) serta Laporan Hanya-Baca Pemilik/Admin.

### Pembaruan Pengujian (`docs/RENCANA_UJI.md`):
- Penambahan skenario uji **T-124 s.d. T-146** di `tests/test_aktivasi_ulang.php` dan uji integrasi HTTP/Playwright (satu sumber kebenaran `status_aktivasi()` dengan `AKTIVASI_MIN_HARI_SEBELUM_CHECKIN=1`, endpoint JSON tahan warning/exception/CSRF/sesi, serta perbaikan tata letak kartu kedaluwarsa 320–1440 px).




