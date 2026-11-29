<?php
/**
 * Jalankan Migration 008 (Kode Transaksi Unik & Kelompok Minimarket) — Villa Joglo Masayu
 * - Memperluas ENUM metode_kelompok dengan 'minimarket'
 * - Menambahkan kolom kode_transaksi VARCHAR(20)
 * - Melakukan backfill kode transaksi 14 digit (Luhn) untuk baris pembayaran lama
 * - Menambahkan UNIQUE INDEX uq_pembayaran_kode_transaksi
 * Usage: php database/migrations/run_008.php
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "Akses ditolak: Skrip migrasi hanya boleh dijalankan melalui CLI.\n";
    exit;
}

require_once __DIR__ . '/../../includes/bootstrap.php';
$pdo = get_db();

echo "=== Menjalankan Migrasi 008: Kode Transaksi Unik & Kelompok Minimarket ===\n";

// 1. Modifikasi ENUM metode_kelompok
try {
    $pdo->exec("ALTER TABLE `pembayaran` MODIFY COLUMN `metode_kelompok` ENUM('transfer_bank', 'e_wallet', 'minimarket', 'tunai', 'lainnya') NULL");
    echo " [+] Kolom `metode_kelompok` berhasil diperluas mencakup 'minimarket'.\n";
} catch (\Exception $e) {
    echo " [!] Gagal memperluas enum metode_kelompok: " . $e->getMessage() . "\n";
}

// 2. Periksa dan tambahkan kolom kode_transaksi
$cols = $pdo->query("
    SELECT COLUMN_NAME 
    FROM information_schema.COLUMNS 
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pembayaran'
")->fetchAll(PDO::FETCH_COLUMN);

if (!in_array('kode_transaksi', $cols, true)) {
    $pdo->exec("ALTER TABLE `pembayaran` ADD COLUMN `kode_transaksi` VARCHAR(20) NULL AFTER `order_id`");
    echo " [+] Kolom `kode_transaksi` VARCHAR(20) berhasil ditambahkan ke tabel `pembayaran`.\n";
} else {
    echo " [=] Kolom `kode_transaksi` sudah ada pada tabel `pembayaran`.\n";
}

// 3. Pastikan kolom pendukung jika belum ada
$supportingCols = [
    'bank_atau_toko'   => "VARCHAR(30) NULL AFTER `metode_detail`",
    'kode_pembayaran'  => "VARCHAR(64) NULL AFTER `bank_atau_toko`",
    'kedaluwarsa_pada' => "DATETIME NULL AFTER `kode_pembayaran`"
];

foreach ($supportingCols as $colName => $def) {
    if (!in_array($colName, $cols, true)) {
        $pdo->exec("ALTER TABLE `pembayaran` ADD COLUMN `{$colName}` {$def}");
        echo " [+] Kolom `{$colName}` berhasil ditambahkan.\n";
    } else {
        echo " [=] Kolom `{$colName}` sudah ada.\n";
    }
}

// 4. Backfill baris lama yang memiliki kode_transaksi NULL
$stmtEmpty = $pdo->query("SELECT id_pembayaran, dibuat_pada FROM `pembayaran` WHERE `kode_transaksi` IS NULL OR `kode_transaksi` = ''");
$emptyRows = $stmtEmpty->fetchAll(PDO::FETCH_ASSOC);

if (!empty($emptyRows)) {
    echo " [*] Menemukan " . count($emptyRows) . " baris lama dengan kode_transaksi kosong. Memulai backfill...\n";
    $stmtUpdate = $pdo->prepare("UPDATE `pembayaran` SET `kode_transaksi` = ? WHERE `id_pembayaran` = ?");
    
    // Ambil daftar kode transaksi yang sudah ada untuk mencegah duplikasi
    $existingCodes = $pdo->query("SELECT kode_transaksi FROM `pembayaran` WHERE `kode_transaksi` IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    $usedCodes = array_flip(array_filter($existingCodes));

    foreach ($emptyRows as $row) {
        $id = (int)$row['id_pembayaran'];
        $dateRef = !empty($row['dibuat_pada']) ? $row['dibuat_pada'] : date('Y-m-d H:i:s');
        
        do {
            $code = buat_kode_transaksi($dateRef);
        } while (isset($usedCodes[$code]));
        
        $usedCodes[$code] = true;
        $stmtUpdate->execute([$code, $id]);
    }
    echo " [+] Backfill selesai: " . count($emptyRows) . " baris telah diberikan kode transaksi unik valid Luhn.\n";
} else {
    echo " [=] Tidak ada baris dengan kode_transaksi kosong (seluruhnya sudah terisi).\n";
}

// 5. Tambahkan UNIQUE INDEX jika belum ada
$indexes = $pdo->query("
    SELECT INDEX_NAME 
    FROM information_schema.STATISTICS 
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pembayaran'
")->fetchAll(PDO::FETCH_COLUMN);

if (!in_array('uq_pembayaran_kode_transaksi', $indexes, true)) {
    $pdo->exec("ALTER TABLE `pembayaran` ADD UNIQUE INDEX `uq_pembayaran_kode_transaksi` (`kode_transaksi`)");
    echo " [+] UNIQUE INDEX `uq_pembayaran_kode_transaksi` berhasil dibuat.\n";
} else {
    echo " [=] UNIQUE INDEX `uq_pembayaran_kode_transaksi` sudah ada.\n";
}

echo "=== Migrasi 008 Selesai ===\n";
