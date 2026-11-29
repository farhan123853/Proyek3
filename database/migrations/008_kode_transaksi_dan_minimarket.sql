-- ============================================================
-- Migration 008: Kode Transaksi Unik & Kelompok Minimarket
-- Menambahkan kolom kode_transaksi VARCHAR(20) UNIQUE,
-- memperluas ENUM metode_kelompok dengan nilai 'minimarket',
-- serta memastikan kolom kode_pembayaran, bank_atau_toko, dan kedaluwarsa_pada.
-- Engine: InnoDB, Charset: utf8mb4_unicode_ci
-- ============================================================

DROP PROCEDURE IF EXISTS `migrate_008_kode_transaksi`;

DELIMITER $$
CREATE PROCEDURE `migrate_008_kode_transaksi`()
BEGIN
  -- 1. Perluas ENUM metode_kelompok agar mencakup 'minimarket'
  ALTER TABLE `pembayaran` MODIFY COLUMN `metode_kelompok` ENUM('transfer_bank', 'e_wallet', 'minimarket', 'tunai', 'lainnya') NULL;

  -- 2. Tambah kolom kode_transaksi jika belum ada
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pembayaran' AND COLUMN_NAME = 'kode_transaksi'
  ) THEN
    ALTER TABLE `pembayaran` ADD COLUMN `kode_transaksi` VARCHAR(20) NULL AFTER `order_id`;
  END IF;

  -- 3. Pastikan kolom bank_atau_toko jika belum ada
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pembayaran' AND COLUMN_NAME = 'bank_atau_toko'
  ) THEN
    ALTER TABLE `pembayaran` ADD COLUMN `bank_atau_toko` VARCHAR(30) NULL AFTER `metode_detail`;
  END IF;

  -- 4. Pastikan kolom kode_pembayaran jika belum ada
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pembayaran' AND COLUMN_NAME = 'kode_pembayaran'
  ) THEN
    ALTER TABLE `pembayaran` ADD COLUMN `kode_pembayaran` VARCHAR(64) NULL AFTER `bank_atau_toko`;
  END IF;

  -- 5. Pastikan kolom kedaluwarsa_pada jika belum ada
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pembayaran' AND COLUMN_NAME = 'kedaluwarsa_pada'
  ) THEN
    ALTER TABLE `pembayaran` ADD COLUMN `kedaluwarsa_pada` DATETIME NULL AFTER `kode_pembayaran`;
  END IF;

  -- 6. Tambahkan UNIQUE INDEX uq_pembayaran_kode_transaksi jika belum ada dan tidak ada nilai NULL yang kembar
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pembayaran' AND INDEX_NAME = 'uq_pembayaran_kode_transaksi'
  ) THEN
    ALTER TABLE `pembayaran` ADD UNIQUE INDEX `uq_pembayaran_kode_transaksi` (`kode_transaksi`);
  END IF;

END$$
DELIMITER ;

CALL `migrate_008_kode_transaksi`();
DROP PROCEDURE IF EXISTS `migrate_008_kode_transaksi`;
