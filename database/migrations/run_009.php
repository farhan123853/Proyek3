<?php
/**
 * Jalankan Migration 009 (Alur Aktivasi Ulang Reservasi Kedaluwarsa) — Villa Joglo Masayu
 * Menambahkan kolom reservasi.aktivasi_kali dan tabel permintaan_aktivasi secara idempoten.
 * Usage: php database/migrations/run_009.php
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "Akses ditolak: Skrip migrasi hanya boleh dijalankan melalui CLI.\n";
    exit(1);
}

require_once __DIR__ . '/../../includes/bootstrap.php';
$pdo = get_db();

echo "=== Menjalankan Migrasi 009: Alur Aktivasi Ulang Reservasi Kedaluwarsa ===\n";

// 1. Periksa dan tambahkan kolom aktivasi_kali secara idempoten
$cols = $pdo->query("
    SELECT COLUMN_NAME
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservasi'
")->fetchAll(PDO::FETCH_COLUMN);

if (!in_array('aktivasi_kali', $cols, true)) {
    $pdo->exec("ALTER TABLE `reservasi` ADD COLUMN `aktivasi_kali` TINYINT NOT NULL DEFAULT 0 AFTER `perpanjang_kali`");
    echo " [+] Kolom `aktivasi_kali` TINYINT NOT NULL DEFAULT 0 berhasil ditambahkan ke tabel `reservasi`.\n";
} else {
    echo " [=] Kolom `aktivasi_kali` sudah ada pada tabel `reservasi` (dilewati).\n";
}

// 2. Buat tabel permintaan_aktivasi secara idempoten
$tblExists = $pdo->query("
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'permintaan_aktivasi'
")->fetchColumn();

if ((int)$tblExists === 0) {
    $pdo->exec("
        CREATE TABLE `permintaan_aktivasi` (
          `id_permintaan` INT AUTO_INCREMENT PRIMARY KEY,
          `id_reservasi` INT NOT NULL,
          `id_pelanggan` INT NOT NULL,
          `alasan_kode` ENUM('lupa', 'kendala_bayar', 'menunggu_dana', 'lainnya') NOT NULL,
          `alasan_teks` VARCHAR(300) NULL,
          `status` ENUM('diajukan', 'disetujui', 'ditolak', 'kedaluwarsa', 'dibatalkan') NOT NULL DEFAULT 'diajukan',
          `diputuskan_oleh` INT NULL,
          `catatan_keputusan` VARCHAR(200) NULL,
          `dibuat_pada` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `diputuskan_pada` DATETIME NULL,
          `diajukan_key` INT GENERATED ALWAYS AS (IF(`status` = 'diajukan', `id_reservasi`, NULL)) STORED,
          UNIQUE INDEX `uq_permintaan_aktivasi_diajukan` (`diajukan_key`),
          INDEX `idx_permintaan_reservasi_status` (`id_reservasi`, `status`),
          INDEX `idx_permintaan_status_dibuat` (`status`, `dibuat_pada`),
          CONSTRAINT `fk_permintaan_reservasi` FOREIGN KEY (`id_reservasi`) REFERENCES `reservasi` (`id_reservasi`) ON DELETE RESTRICT ON UPDATE RESTRICT,
          CONSTRAINT `fk_permintaan_pelanggan` FOREIGN KEY (`id_pelanggan`) REFERENCES `pengguna` (`id_pengguna`) ON DELETE RESTRICT ON UPDATE CASCADE,
          CONSTRAINT `fk_permintaan_pemutus` FOREIGN KEY (`diputuskan_oleh`) REFERENCES `pengguna` (`id_pengguna`) ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    echo " [+] Tabel `permintaan_aktivasi` berhasil dibuat.\n";
} else {
    echo " [=] Tabel `permintaan_aktivasi` sudah ada (dilewati).\n";
}

echo "=== Migrasi 009 Selesai ===\n";
