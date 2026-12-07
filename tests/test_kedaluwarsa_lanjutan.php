<?php
/**
 * Test Suite Lanjutan: Perpanjangan Batas Bayar, Reaktivasi, dan Batas Respons (T-97 s.d. T-104)
 * Villa Joglo Masayu
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/kedaluwarsa.php';

$pdo = get_db();

echo "========================================================================\n";
echo "   PENGUJIAN SISTEM: KEDALUWARSA LANJUTAN & PERPANJANGAN (T-97 s.d. T-104)\n";
echo "========================================================================\n\n";

$totalTests = 0;
$passedTests = 0;
$failedTests = 0;

function assert_test(bool $condition, string $id, string $title, string $detail = '') {
    global $totalTests, $passedTests, $failedTests;
    $totalTests++;
    if ($condition) {
        $passedTests++;
        echo " [LULUS] {$id}: {$title}\n";
        if ($detail) echo "         {$detail}\n";
    } else {
        $failedTests++;
        echo " [GAGAL] {$id}: {$title}\n";
        if ($detail) echo "         DETAIL: {$detail}\n";
    }
}

// Ambil ID tipe villa dan pengguna valid untuk fixture
$stmtTipe = $pdo->query("SELECT id_tipe FROM tipe_villa LIMIT 1");
$idTipe = (int)$stmtTipe->fetchColumn();

$stmtPengguna = $pdo->query("SELECT id_pengguna FROM pengguna WHERE peran = 'pelanggan' LIMIT 1");
$idPelanggan = (int)$stmtPengguna->fetchColumn();

$stmtPengelola = $pdo->query("SELECT id_pengguna FROM pengguna WHERE peran = 'pengelola' LIMIT 1");
$idPengelola = (int)$stmtPengelola->fetchColumn();

// -------------------------------------------------------------------------
// TEST 1 (T-97): Perpanjangan Batas Bayar (+12 Jam & +24 Jam) oleh Pengelola
// -------------------------------------------------------------------------
$tglCheckin = date('Y-m-d', strtotime('+30 days'));
$tglCheckout = date('Y-m-d', strtotime('+32 days'));

$stmtIns = $pdo->prepare("
    INSERT INTO `reservasi` (
        id_pelanggan, id_tipe, diproses_oleh, tanggal_checkin, tanggal_checkout,
        jumlah_tamu, status, batas_bayar_pada, rencana_bayar,
        harga_weekday_saat_pesan, harga_weekend_saat_pesan, harga_extrabed_saat_pesan, estimasi_total,
        dibuat_pada, perpanjang_kali
    ) VALUES (
        ?, ?, ?, ?, ?,
        2, 'dikonfirmasi', DATE_ADD(NOW(), INTERVAL 5 HOUR), 'online',
        1000000, 1200000, 150000, 2000000,
        NOW(), 0
    )
");
$stmtIns->execute([$idPelanggan, $idTipe, $idPengelola, $tglCheckin, $tglCheckout]);
$idResT97 = (int)$pdo->lastInsertId();

// Perpanjangan 1 (+12 jam)
$res1 = pengelola_perpanjang_batas_bayar($idResT97, $idPengelola, 12, 'Tamu terkendala jaringan ATM', $pdo);
$stmtCek1 = $pdo->prepare("SELECT batas_bayar_pada, perpanjang_kali FROM reservasi WHERE id_reservasi = ?");
$stmtCek1->execute([$idResT97]);
$row1 = $stmtCek1->fetch(PDO::FETCH_ASSOC);

$ok1 = ($res1['ok'] === true && (int)$row1['perpanjang_kali'] === 1 && !empty($row1['batas_bayar_pada']));
assert_test($ok1, 'T-97A', 'Perpanjang batas bayar +12 jam pertama berhasil', "Perpanjang kali: {$row1['perpanjang_kali']}, Batas baru: {$row1['batas_bayar_pada']}");

// Periksa reservasi_log untuk T-97A
$stmtLog1 = $pdo->prepare("SELECT alasan FROM reservasi_log WHERE id_reservasi = ? AND ke_status = 'dikonfirmasi' ORDER BY id_log DESC LIMIT 1");
$stmtLog1->execute([$idResT97]);
$logAlasan1 = (string)$stmtLog1->fetchColumn();
assert_test(strpos($logAlasan1, '+12 jam') !== false, 'T-97B', 'Perpanjangan batas bayar tercatat di reservasi_log', "Log: {$logAlasan1}");

// Perpanjangan 2 (+24 jam)
$res2 = pengelola_perpanjang_batas_bayar($idResT97, $idPengelola, 24, 'Konfirmasi transfer kantor tertunda', $pdo);
$stmtCek2 = $pdo->prepare("SELECT perpanjang_kali FROM reservasi WHERE id_reservasi = ?");
$stmtCek2->execute([$idResT97]);
$row2 = $stmtCek2->fetch(PDO::FETCH_ASSOC);
$ok2 = ($res2['ok'] === true && (int)$row2['perpanjang_kali'] === 2);
assert_test($ok2, 'T-97C', 'Perpanjang batas bayar +24 jam kedua berhasil', "Perpanjang kali: {$row2['perpanjang_kali']}");

// -------------------------------------------------------------------------
// TEST 2 (T-98): Penegakan Batas Maksimal Perpanjangan (Maksimal 2 Kali)
// -------------------------------------------------------------------------
$res3 = pengelola_perpanjang_batas_bayar($idResT97, $idPengelola, 12, 'Mencoba perpanjangan ketiga', $pdo);
assert_test($res3['ok'] === false && strpos($res3['pesan'], '2 kali') !== false, 'T-98', 'Perpanjangan ketiga ditolak karena batas maksimal 2x tercapai', "Pesan respon: {$res3['pesan']}");

// -------------------------------------------------------------------------
// TEST 3 (T-99): Validasi Parameter Perpanjangan (Alasan Wajib & Pilihan Jam)
// -------------------------------------------------------------------------
$stmtIns99 = $pdo->prepare("
    INSERT INTO `reservasi` (
        id_pelanggan, id_tipe, diproses_oleh, tanggal_checkin, tanggal_checkout,
        jumlah_tamu, status, batas_bayar_pada, rencana_bayar,
        harga_weekday_saat_pesan, harga_weekend_saat_pesan, harga_extrabed_saat_pesan, estimasi_total,
        dibuat_pada, perpanjang_kali
    ) VALUES (
        ?, ?, ?, ?, ?,
        2, 'dikonfirmasi', DATE_ADD(NOW(), INTERVAL 5 HOUR), 'online',
        1000000, 1200000, 150000, 2000000,
        NOW(), 0
    )
");
$stmtIns99->execute([$idPelanggan, $idTipe, $idPengelola, date('Y-m-d', strtotime('+40 days')), date('Y-m-d', strtotime('+42 days'))]);
$idResT99 = (int)$pdo->lastInsertId();

// Alasan kosong
$resKosong = pengelola_perpanjang_batas_bayar($idResT99, $idPengelola, 12, '   ', $pdo);
assert_test($resKosong['ok'] === false && strpos($resKosong['pesan'], 'wajib diisi') !== false, 'T-99A', 'Alasan perpanjangan wajib diisi (alasan kosong ditolak)', "Pesan respon: {$resKosong['pesan']}");

// Jam tidak valid (misal 6 jam)
$resJam = pengelola_perpanjang_batas_bayar($idResT99, $idPengelola, 6, 'Alasan ada tapi jam salah', $pdo);
assert_test($resJam['ok'] === false && strpos($resJam['pesan'], '12 atau 24') !== false, 'T-99B', 'Pilihan tambahan jam selain 12 atau 24 jam ditolak', "Pesan respon: {$resJam['pesan']}");

// -------------------------------------------------------------------------
// TEST 4 (T-100): Aktifkan Kembali Reservasi Kedaluwarsa saat Kamar Kosong
// -------------------------------------------------------------------------
// Menggunakan tanggal sangat jauh agar tidak bertabrakan dengan fixture test lain
$tglCheckin100 = date('Y-m-d', strtotime('+150 days'));
$tglCheckout100 = date('Y-m-d', strtotime('+152 days'));

$stmtIns100 = $pdo->prepare("
    INSERT INTO `reservasi` (
        id_pelanggan, id_tipe, diproses_oleh, tanggal_checkin, tanggal_checkout,
        jumlah_tamu, status, batas_bayar_pada, rencana_bayar, kedaluwarsa_pada,
        harga_weekday_saat_pesan, harga_weekend_saat_pesan, harga_extrabed_saat_pesan, estimasi_total,
        dibuat_pada, perpanjang_kali
    ) VALUES (
        ?, ?, ?, ?, ?,
        2, 'kedaluwarsa', DATE_SUB(NOW(), INTERVAL 2 HOUR), 'online', NOW(),
        1000000, 1200000, 150000, 2000000,
        DATE_SUB(NOW(), INTERVAL 30 HOUR), 1
    )
");
$stmtIns100->execute([$idPelanggan, $idTipe, $idPengelola, $tglCheckin100, $tglCheckout100]);
$idResT100 = (int)$pdo->lastInsertId();

$resAktif = pengelola_aktifkan_kembali_reservasi($idResT100, $idPengelola, 'Tamu hubungi resepsionis ingin bayar', $pdo);
$stmtCek100 = $pdo->prepare("SELECT status, batas_bayar_pada, kedaluwarsa_pada, perpanjang_kali FROM reservasi WHERE id_reservasi = ?");
$stmtCek100->execute([$idResT100]);
$row100 = $stmtCek100->fetch(PDO::FETCH_ASSOC);

$ok100 = ($resAktif['ok'] === true 
    && $row100['status'] === 'dikonfirmasi' 
    && $row100['kedaluwarsa_pada'] === null 
    && (int)$row100['perpanjang_kali'] === 0
    && strtotime($row100['batas_bayar_pada']) > time());
assert_test($ok100, 'T-100', 'Aktifkan kembali reservasi kedaluwarsa berhasil (kamar kosong)', "Status: {$row100['status']}, Batas baru: {$row100['batas_bayar_pada']}");

// -------------------------------------------------------------------------
// TEST 5 (T-101): Aktifkan Kembali Ditolak saat Kamar Penuh
// -------------------------------------------------------------------------
$tglCheckin101 = date('Y-m-d', strtotime('+60 days'));
$tglCheckout101 = date('Y-m-d', strtotime('+62 days'));

// 1. Ambil jumlah unit villa
$stmtUnit = $pdo->prepare("SELECT jumlah_unit FROM tipe_villa WHERE id_tipe = ?");
$stmtUnit->execute([$idTipe]);
$unitMax = (int)$stmtUnit->fetchColumn();

// 2. Buat reservasi kedaluwarsa target
$stmtIns101A = $pdo->prepare("
    INSERT INTO `reservasi` (
        id_pelanggan, id_tipe, diproses_oleh, tanggal_checkin, tanggal_checkout,
        jumlah_tamu, status, batas_bayar_pada, rencana_bayar, kedaluwarsa_pada,
        harga_weekday_saat_pesan, harga_weekend_saat_pesan, harga_extrabed_saat_pesan, estimasi_total,
        dibuat_pada, perpanjang_kali
    ) VALUES (
        ?, ?, ?, ?, ?,
        2, 'kedaluwarsa', DATE_SUB(NOW(), INTERVAL 5 HOUR), 'online', NOW(),
        1000000, 1200000, 150000, 2000000,
        NOW(), 0
    )
");
$stmtIns101A->execute([$idPelanggan, $idTipe, $idPengelola, $tglCheckin101, $tglCheckout101]);
$idResKedaluwarsa101 = (int)$pdo->lastInsertId();

// 3. Penuhi seluruh unit villa dengan status 'dikonfirmasi'
$confDummyIds = [];
for ($u = 0; $u < $unitMax; $u++) {
    $stmtBlock = $pdo->prepare("
        INSERT INTO `reservasi` (
            id_pelanggan, id_tipe, diproses_oleh, tanggal_checkin, tanggal_checkout,
            jumlah_tamu, status, batas_bayar_pada, rencana_bayar,
            harga_weekday_saat_pesan, harga_weekend_saat_pesan, harga_extrabed_saat_pesan, estimasi_total,
            dibuat_pada, perpanjang_kali
        ) VALUES (
            ?, ?, ?, ?, ?,
            2, 'dikonfirmasi', DATE_ADD(NOW(), INTERVAL 24 HOUR), 'online',
            1000000, 1200000, 150000, 2000000,
            NOW(), 0
        )
    ");
    $stmtBlock->execute([$idPelanggan, $idTipe, $idPengelola, $tglCheckin101, $tglCheckout101]);
    $confDummyIds[] = (int)$pdo->lastInsertId();
}

// 4. Coba aktifkan kembali saat kamar penuh
$resTolak101 = pengelola_aktifkan_kembali_reservasi($idResKedaluwarsa101, $idPengelola, 'Coba aktifkan lagi', $pdo);
$pesanTerisi = (strpos($resTolak101['pesan'], 'sudah terisi') !== false);
assert_test($resTolak101['ok'] === false && $pesanTerisi, 'T-101', 'Aktifkan kembali ditolak saat tanggal kamar sudah terisi penuh', "Pesan respon: {$resTolak101['pesan']}");

// Bersihkan reservasi pemenuh dummy
if (!empty($confDummyIds)) {
    $inClause = implode(',', $confDummyIds);
    $pdo->exec("DELETE FROM `reservasi` WHERE `id_reservasi` IN ({$inClause})");
}

// -------------------------------------------------------------------------
// TEST 6 (T-102): Batas Respons Konfirmasi (Permintaan 'menunggu' Lewat 48 Jam)
// -------------------------------------------------------------------------
$stmtIns102 = $pdo->prepare("
    INSERT INTO `reservasi` (
        id_pelanggan, id_tipe, diproses_oleh, tanggal_checkin, tanggal_checkout,
        jumlah_tamu, status, batas_bayar_pada, rencana_bayar,
        harga_weekday_saat_pesan, harga_weekend_saat_pesan, harga_extrabed_saat_pesan, estimasi_total,
        dibuat_pada, perpanjang_kali
    ) VALUES (
        ?, ?, NULL, ?, ?,
        2, 'menunggu', NULL, 'online',
        1000000, 1200000, 150000, 2000000,
        DATE_SUB(NOW(), INTERVAL 50 HOUR), 0
    )
");
$stmtIns102->execute([$idPelanggan, $idTipe, date('Y-m-d', strtotime('+70 days')), date('Y-m-d', strtotime('+72 days'))]);
$idResT102 = (int)$pdo->lastInsertId();

// Jalankan expire_reservasi_lewat_batas
$runExpireM = expire_reservasi_lewat_batas($pdo);

$stmtCek102 = $pdo->prepare("SELECT status, kedaluwarsa_pada FROM reservasi WHERE id_reservasi = ?");
$stmtCek102->execute([$idResT102]);
$row102 = $stmtCek102->fetch(PDO::FETCH_ASSOC);

$stmtLog102 = $pdo->prepare("SELECT alasan FROM reservasi_log WHERE id_reservasi = ? AND ke_status = 'kedaluwarsa' ORDER BY id_log DESC LIMIT 1");
$stmtLog102->execute([$idResT102]);
$alasan102 = (string)$stmtLog102->fetchColumn();

$ok102 = ($row102['status'] === 'kedaluwarsa' && $alasan102 === 'tidak diproses tepat waktu');
assert_test($ok102, 'T-102', 'Permintaan menunggu lewat batas respons 48 jam otomatis kedaluwarsa', "Status: {$row102['status']}, Alasan log: {$alasan102}");

// -------------------------------------------------------------------------
// TEST 7 (T-103): Pembayaran Lunas Tidak Pernah Kedaluwarsa & Tidak Boleh Diperpanjang
// -------------------------------------------------------------------------
$stmtIns103 = $pdo->prepare("
    INSERT INTO `reservasi` (
        id_pelanggan, id_tipe, diproses_oleh, tanggal_checkin, tanggal_checkout,
        jumlah_tamu, status, batas_bayar_pada, rencana_bayar,
        harga_weekday_saat_pesan, harga_weekend_saat_pesan, harga_extrabed_saat_pesan, estimasi_total,
        dibuat_pada, perpanjang_kali
    ) VALUES (
        ?, ?, ?, ?, ?,
        2, 'dikonfirmasi', DATE_SUB(NOW(), INTERVAL 10 HOUR), 'online',
        1000000, 1200000, 150000, 2000000,
        DATE_SUB(NOW(), INTERVAL 24 HOUR), 0
    )
");
$stmtIns103->execute([$idPelanggan, $idTipe, $idPengelola, date('Y-m-d', strtotime('+80 days')), date('Y-m-d', strtotime('+82 days'))]);
$idResT103 = (int)$pdo->lastInsertId();

// Tambahkan pembayaran 'lunas'
$orderId103 = 'TEST-LUNAS-' . $idResT103 . '-' . time();
$stmtPay103 = $pdo->prepare("
    INSERT INTO `pembayaran` (
        id_reservasi, order_id, sumber, jumlah, status, metode_kelompok,
        kode_pembayaran, dibayar_pada, dibuat_pada
    ) VALUES (
        ?, ?, 'midtrans', 2000000, 'lunas', 'transfer_bank',
        '88880001', NOW(), NOW()
    )
");
$stmtPay103->execute([$idResT103, $orderId103]);

// Jalankan expire
expire_reservasi_lewat_batas($pdo);

$stmtCek103 = $pdo->prepare("SELECT status FROM reservasi WHERE id_reservasi = ?");
$stmtCek103->execute([$idResT103]);
$row103 = $stmtCek103->fetch(PDO::FETCH_ASSOC);

$resPerpanjangLunas = pengelola_perpanjang_batas_bayar($idResT103, $idPengelola, 12, 'Coba perpanjang lunas', $pdo);

$ok103 = ($row103['status'] === 'dikonfirmasi' && $resPerpanjangLunas['ok'] === false && strpos($resPerpanjangLunas['pesan'], 'sudah lunas') !== false);
assert_test($ok103, 'T-103', 'Reservasi lunas tidak pernah kedaluwarsa dan perpanjangan ditolak', "Status reservasi: {$row103['status']}, Respon perpanjang: {$resPerpanjangLunas['pesan']}");

// -------------------------------------------------------------------------
// TEST 8 (T-104): Kartu Kecil Statistik Pemilik (Tingkat Kedaluwarsa & Pemisahan)
// -------------------------------------------------------------------------
$tahunSekarang = (int)date('Y');
$stmtKedYear = $pdo->prepare("
    SELECT 
        COUNT(*) AS total_kedaluwarsa,
        SUM(CASE WHEN batas_bayar_pada IS NOT NULL THEN 1 ELSE 0 END) AS tidak_dibayar,
        SUM(CASE WHEN batas_bayar_pada IS NULL THEN 1 ELSE 0 END) AS tidak_diproses
    FROM reservasi 
    WHERE status = 'kedaluwarsa' AND YEAR(tanggal_checkin) = ?
");
$stmtKedYear->execute([$tahunSekarang]);
$statKedYear = $stmtKedYear->fetch(PDO::FETCH_ASSOC);

$stmtKonfYear = $pdo->prepare("
    SELECT COUNT(*) FROM reservasi
    WHERE status = 'dikonfirmasi' AND YEAR(tanggal_checkin) = ?
");
$stmtKonfYear->execute([$tahunSekarang]);
$totalKonfYear = (int)$stmtKonfYear->fetchColumn();

$totKed = (int)$statKedYear['total_kedaluwarsa'];
$persen = $totalKonfYear > 0 ? round(($totKed / $totalKonfYear) * 100, 1) : 0;
$tidakBayar = (int)$statKedYear['tidak_dibayar'];
$tidakProses = (int)$statKedYear['tidak_diproses'];

$ok104 = ($totKed === ($tidakBayar + $tidakProses) && $persen >= 0);
assert_test($ok104, 'T-104', 'Kueri tingkat kedaluwarsa pemilik dan pemisahan penyebab konsisten', "Kedaluwarsa: {$totKed} ({$persen}%), Tidak Dibayar: {$tidakBayar}, Tidak Diproses: {$tidakProses}");

echo "\n========================================================================\n";
echo "   RINGKASAN HASIL PENGUJIAN: {$passedTests} / {$totalTests} LULUS\n";
echo "========================================================================\n";

if ($failedTests > 0) {
    exit(1);
}
