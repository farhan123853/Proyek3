-- ============================================================
-- Migration 009: Alur Aktivasi Ulang Reservasi Kedaluwarsa
-- Menambahkan kolom reservasi.aktivasi_kali TINYINT NOT NULL DEFAULT 0
-- dan membuat tabel permintaan_aktivasi beserta indeks & constraint unik.
-- Engine: InnoDB, Charset: utf8mb4_unicode_ci
-- ============================================================

DROP PROCEDURE IF EXISTS `migrate_009_aktivasi_ulang`;

DELIMITER $$
CREATE PROCEDURE `migrate_009_aktivasi_ulang`()
BEGIN
  -- 1. Tambah kolom aktivasi_kali pada tabel reservasi jika belum ada
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservasi' AND COLUMN_NAME = 'aktivasi_kali'
  ) THEN
    ALTER TABLE `reservasi` ADD COLUMN `aktivasi_kali` TINYINT NOT NULL DEFAULT 0 AFTER `perpanjang_kali`;
  END IF;

  -- 2. Buat tabel permintaan_aktivasi jika belum ada
  CREATE TABLE IF NOT EXISTS `permintaan_aktivasi` (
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
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
END$$
DELIMITER ;

CALL `migrate_009_aktivasi_ulang`();
DROP PROCEDURE IF EXISTS `migrate_009_aktivasi_ulang`;
