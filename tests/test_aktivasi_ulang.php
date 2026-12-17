<?php
/**
 * Skrip CLI Pengujian Alur Aktivasi Ulang Reservasi Kedaluwarsa (T-124 s.d. T-138)
 * Villa Joglo Masayu
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "Akses ditolak: Hanya boleh dijalankan via CLI.\n";
    exit(1);
}

require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = get_db();
$passed = 0;
$total = 0;
$testResIds = [];
$testBlokirIds = [];
$testUserIds = [];

function assert_ok(bool $cond, string $id, string $msg): void
{
    global $passed, $total;
    $total++;
    if ($cond) {
        $passed++;
        echo " [LULUS] {$id}: {$msg}\n";
    } else {
        echo " [GAGAL] {$id}: {$msg}\n";
    }
}

echo "\n========================================================================\n";
echo "   PENGUJIAN ALUR AKTIVASI ULANG RESERVASI KEDALUWARSA (T-124 s.d. T-138)\n";
echo "========================================================================\n\n";

try {
    // Setup 2 pelanggan uji & 1 pengelola
    $stmtPengelola = $pdo->query("SELECT id_pengguna FROM pengguna WHERE peran = 'pengelola' LIMIT 1");
    $idPengelola = (int)$stmtPengelola->fetchColumn();
    if (!$idPengelola) {
        $idPengelola = (int)$pdo->query("SELECT id_pengguna FROM pengguna LIMIT 1")->fetchColumn();
    }

    $stmtTipe = $pdo->query("SELECT id_tipe, jumlah_unit, harga_weekday, harga_weekend, harga_extrabed FROM tipe_villa LIMIT 1");
    $villa = $stmtTipe->fetch(PDO::FETCH_ASSOC);
    $idTipe = (int)$villa['id_tipe'];
    $jumlahUnit = max(1, (int)$villa['jumlah_unit']);

    // Buat pelanggan uji A & B
    $uniq = time() . rand(100, 999);
    $stmtInsU = $pdo->prepare("INSERT INTO pengguna (nama, email, kontak, password_hash, peran, status_akun, email_verified_at) VALUES (?, ?, '0812000000', 'hash', 'pelanggan', 'aktif', NOW())");
    $stmtInsU->execute(["TEST-Pelanggan-A-{$uniq}", "test_akt_a_{$uniq}@example.com"]);
    $idPelA = (int)$pdo->lastInsertId();
    $testUserIds[] = $idPelA;

    $stmtInsU->execute(["TEST-Pelanggan-B-{$uniq}", "test_akt_b_{$uniq}@example.com"]);
    $idPelB = (int)$pdo->lastInsertId();
    $testUserIds[] = $idPelB;

    $buatReservasi = function (int $idPel, string $status, string $in, string $out, ?string $batas = '2026-12-01 00:00:00') use ($pdo, $idTipe): int {
        global $testResIds;
        $stmt = $pdo->prepare("
            INSERT INTO reservasi (
                id_pelanggan, nama_tamu, sumber, id_tipe, tanggal_checkin, tanggal_checkout,
                jumlah_tamu, catatan, status, batas_bayar_pada, kedaluwarsa_pada,
                harga_weekday_saat_pesan, harga_weekend_saat_pesan, harga_extrabed_saat_pesan, estimasi_total
            ) VALUES (?, 'TEST-Tamu', 'online', ?, ?, ?, 2, 'TEST-AKTIVASI', ?, ?, ?, 1000000, 1200000, 150000, 1000000)
        ");
        $kedaluwarsaPada = ($status === 'kedaluwarsa') ? date('Y-m-d H:i:s', time() - 3600) : null;
        $stmt->execute([$idPel, $idTipe, $in, $out, $status, $batas, $kedaluwarsaPada]);
        $rid = (int)$pdo->lastInsertId();
        $testResIds[] = $rid;
        return $rid;
    };

    // Gunakan tanggal jauh di masa depan agar tidak bentrok dengan data riil
    $d1In = '2028-05-10'; $d1Out = '2028-05-11';
    $d2In = '2028-05-15'; $d2Out = '2028-05-16';
    $d3In = '2028-05-20'; $d3Out = '2028-05-21';
    $d4In = '2028-05-25'; $d4Out = '2028-05-26';
    $d5In = '2028-06-01'; $d5Out = '2028-06-02';

    // T-124: Validasi alasan di luar whitelist & 'lainnya' tanpa/kurang deskripsi
    $r1 = $buatReservasi($idPelA, 'kedaluwarsa', $d1In, $d1Out);
    $resInvalidCode = ajukan_aktivasi($r1, $idPelA, 'alasan_palsu', null, $pdo);
    assert_ok(!$resInvalidCode['ok'], 'T-124A', 'Kode alasan di luar whitelist ditolak server');

    $resShortDesc = ajukan_aktivasi($r1, $idPelA, 'lainnya', 'kurang', $pdo);
    assert_ok(!$resShortDesc['ok'], 'T-124B', 'Alasan lainnya dengan deskripsi < 10 karakter ditolak server');

    // T-125: Persetujuan otomatis (alasan 'lupa' dan < AKTIVASI_OTOMATIS_BATAS kedaluwarsa)
    $resAuto = ajukan_aktivasi($r1, $idPelA, 'lupa', null, $pdo);
    $stR1 = $pdo->query("SELECT status, aktivasi_kali FROM reservasi WHERE id_reservasi = {$r1}")->fetch(PDO::FETCH_ASSOC);
    assert_ok($resAuto['ok'] && ($resAuto['mode'] ?? '') === 'otomatis' && $stR1['status'] === 'dikonfirmasi' && (int)$stR1['aktivasi_kali'] === 1, 'T-125', 'Alasan pilihan disetujui otomatis, status kembali dikonfirmasi & aktivasi_kali bertambah');

    // T-126: Jatah AKTIVASI_MAKS = 1: jika reservasi sama kedaluwarsa lagi, tidak bisa diajukan lagi
    $pdo->exec("UPDATE reservasi SET status = 'kedaluwarsa', kedaluwarsa_pada = NOW() WHERE id_reservasi = {$r1}");
    $resJatahHabis = ajukan_aktivasi($r1, $idPelA, 'kendala_bayar', null, $pdo);
    assert_ok(!$resJatahHabis['ok'], 'T-126', 'Jatah aktivasi maksimal (AKTIVASI_MAKS=1) ditegakkan setelah disetujui');

    // T-127: Uji alasan 'kendala_bayar' & 'menunggu_dana' pada pelanggan baru, dan batas AKTIVASI_OTOMATIS_BATAS=2
    // Tambahkan 2 log kedaluwarsa dalam 90 hari untuk Pelanggan A sehingga melewati AKTIVASI_OTOMATIS_BATAS (2)
    catat_reservasi_log($pdo, $r1, 'dikonfirmasi', 'kedaluwarsa', null, 'TEST-Kedaluwarsa-1');
    $r2 = $buatReservasi($idPelA, 'kedaluwarsa', $d2In, $d2Out);
    catat_reservasi_log($pdo, $r2, 'dikonfirmasi', 'kedaluwarsa', null, 'TEST-Kedaluwarsa-2');
    $resLewatBatas = ajukan_aktivasi($r2, $idPelA, 'kendala_bayar', null, $pdo);
    assert_ok($resLewatBatas['ok'] && ($resLewatBatas['mode'] ?? '') === 'diajukan', 'T-127', 'Pelanggan yang mencapai AKTIVASI_OTOMATIS_BATAS masuk ke antrean manual (diajukan)');

    // T-128: Dua klik bersamaan / permintaan ganda 'diajukan' pada reservasi yang sama ditolak
    $resDoubleClick = ajukan_aktivasi($r2, $idPelA, 'menunggu_dana', null, $pdo);
    assert_ok(!$resDoubleClick['ok'], 'T-128', 'Pengajuan kedua saat sudah ada permintaan diajukan ditolak (hanya 1 aktif)');

    // T-129: IDOR - Pelanggan B tidak bisa membatalkan permintaan Pelanggan A
    $idPerm2 = (int)$resLewatBatas['id_permintaan'];
    $resIdorBatal = batalkan_aktivasi($idPerm2, $idPelB, $pdo);
    assert_ok(!$resIdorBatal['ok'], 'T-129A', 'IDOR: Pelanggan lain ditolak membatalkan permintaan aktivasi');
    $resIdorAjukan = ajukan_aktivasi($r2, $idPelB, 'lupa', null, $pdo);
    assert_ok(!$resIdorAjukan['ok'], 'T-129B', 'IDOR: Pelanggan lain ditolak mengajukan aktivasi reservasi bukan miliknya');

    // T-130: Kedaluwarsa permintaan (lewat RESPONS_AKTIVASI_JAM) tidak menghabiskan jatah
    $pdo->prepare("UPDATE permintaan_aktivasi SET dibuat_pada = DATE_SUB(NOW(), INTERVAL 30 HOUR) WHERE id_permintaan = ?")->execute([$idPerm2]);
    $expPerm = expire_permintaan_aktivasi_lewat_batas($pdo, 50);
    $stPerm2 = $pdo->query("SELECT status FROM permintaan_aktivasi WHERE id_permintaan = {$idPerm2}")->fetchColumn();
    $jatahSetelahExp = hitung_jatah_aktivasi_terpakai($pdo, $r2);
    assert_ok($expPerm['kedaluwarsa'] >= 1 && $stPerm2 === 'kedaluwarsa' && $jatahSetelahExp === 0, 'T-130', 'Permintaan melewati RESPONS_AKTIVASI_JAM otomatis kedaluwarsa dan tidak menghabiskan jatah');

    // T-131: Alasan 'lainnya' dengan deskripsi valid (10-300 karakter) masuk manual lalu ditolak Pengelola
    $resLainnya = ajukan_aktivasi($r2, $idPelA, 'lainnya', 'Saya sedang dalam perjalanan dinas sehingga terlambat transfer.', $pdo);
    $idPermLainnya = (int)($resLainnya['id_permintaan'] ?? 0);
    $resTolak = tolak_aktivasi($idPermLainnya, $idPengelola, 'Jadwal akan digunakan untuk perawatan', $pdo);
    $jatahSetelahTolak = hitung_jatah_aktivasi_terpakai($pdo, $r2);
    assert_ok($resLainnya['ok'] && ($resLainnya['mode'] ?? '') === 'diajukan' && $resTolak['ok'] && $jatahSetelahTolak === 1, 'T-131', 'Alasan lainnya masuk manual, ditolak Pengelola dengan catatan, dan menghabiskan jatah');

    // T-132: Tanggal penuh saat kirim -> tidak membuat permintaan
    // Penuhi semua unit pada tanggal $d3In..$d3Out
    for ($u = 0; $u < $jumlahUnit; $u++) {
        $buatReservasi($idPelB, 'dikonfirmasi', $d3In, $d3Out);
    }
    $rPenuh = $buatReservasi($idPelA, 'kedaluwarsa', $d3In, $d3Out);
    $resPenuh = ajukan_aktivasi($rPenuh, $idPelA, 'menunggu_dana', null, $pdo);
    $cntPermPenuh = (int)$pdo->query("SELECT COUNT(*) FROM permintaan_aktivasi WHERE id_reservasi = {$rPenuh}")->fetchColumn();
    assert_ok(!$resPenuh['ok'] && ($resPenuh['mode'] ?? '') === 'penuh' && $cntPermPenuh === 0, 'T-132', 'Tanggal penuh saat kirim ditolak tanpa membuat record permintaan_aktivasi');

    // T-133: Penolakan otomatis saat reservasi lain dikonfirmasi / blokir tanggal dibuat
    $rAjukanBentrok = $buatReservasi($idPelA, 'kedaluwarsa', $d4In, $d4Out);
    $resBentrok = ajukan_aktivasi($rAjukanBentrok, $idPelA, 'lainnya', 'Mohon diaktifkan kembali untuk tanggal Mei 2028.', $pdo);
    $idPermBentrok = (int)($resBentrok['id_permintaan'] ?? 0);
    // Buat blokir tanggal pada rentang $d4In..$d4Out dan panggil penolakan otomatis dalam transaksi
    $pdo->beginTransaction();
    $pdo->prepare("INSERT INTO blokir_tanggal (id_tipe, tanggal_mulai, tanggal_selesai, alasan, dibuat_oleh) VALUES (?, ?, ?, 'TEST-Blokir', ?)")->execute([$idTipe, $d4In, $d4Out, $idPengelola]);
    $testBlokirIds[] = (int)$pdo->lastInsertId();
    tolak_permintaan_aktivasi_bentrok($pdo, $idTipe, $d4In, $d4Out);
    $pdo->commit();
    $stBentrok = $pdo->query("SELECT status, diputuskan_oleh, catatan_keputusan FROM permintaan_aktivasi WHERE id_permintaan = {$idPermBentrok}")->fetch(PDO::FETCH_ASSOC);
    $jatahBentrok = hitung_jatah_aktivasi_terpakai($pdo, $rAjukanBentrok);
    assert_ok($stBentrok['status'] === 'ditolak' && $stBentrok['diputuskan_oleh'] === null && $jatahBentrok === 0, 'T-133', 'Penolakan otomatis saat blokir tanggal dibuat menolak permintaan bentrok tanpa menghabiskan jatah');

    // T-134: Pengelola menyetujui permintaan manual (alasan 'menunggu_dana' / 'lainnya')
    $rSetujui = $buatReservasi($idPelA, 'kedaluwarsa', $d5In, $d5Out);
    $resSetujuiReq = ajukan_aktivasi($rSetujui, $idPelA, 'menunggu_dana', null, $pdo);
    $idPermSetujui = (int)($resSetujuiReq['id_permintaan'] ?? 0);
    $resApprove = setujui_aktivasi($idPermSetujui, $idPengelola, 'Disetujui untuk tamu', $pdo);
    $stResSetujui = $pdo->query("SELECT status, aktivasi_kali FROM reservasi WHERE id_reservasi = {$rSetujui}")->fetch(PDO::FETCH_ASSOC);
    assert_ok($resApprove['ok'] && $stResSetujui['status'] === 'dikonfirmasi' && (int)$stResSetujui['aktivasi_kali'] === 1, 'T-134', 'Pengelola berhasil menyetujui permintaan dan mengaktifkan kembali reservasi');

    // T-135: Pembayaran terlambat saat permintaan masih 'diajukan' (cabang kosong & cabang penuh)
    $d6In = '2028-06-10'; $d6Out = '2028-06-11';
    $rTelatKosong = $buatReservasi($idPelA, 'kedaluwarsa', $d6In, $d6Out);
    $resTelatReq = ajukan_aktivasi($rTelatKosong, $idPelA, 'lainnya', 'Pembayaran VA terlambat sedikit.', $pdo);
    $idPermTelat = (int)($resTelatReq['id_permintaan'] ?? 0);
    $orderTelat = 'TEST-TELAT-' . $uniq;
    simpan_pembayaran_dengan_kode_transaksi($pdo, [
        'id_reservasi' => $rTelatKosong,
        'order_id'     => $orderTelat,
        'sumber'       => 'midtrans',
        'jumlah'       => 1000000,
        'status'       => 'menunggu',
    ]);
    proses_status_transaksi_midtrans($orderTelat, [
        'transaction_status' => 'settlement',
        'payment_type'       => 'bank_transfer',
        'transaction_id'     => 'tx-' . $uniq,
        'settlement_time'    => date('Y-m-d H:i:s'),
        'gross_amount'       => '1000000',
        'va_numbers'         => [['bank' => 'bca', 'va_number' => '123456']],
    ]);
    $stPermTelat = $pdo->query("SELECT status, catatan_keputusan FROM permintaan_aktivasi WHERE id_permintaan = {$idPermTelat}")->fetch(PDO::FETCH_ASSOC);
    $stResTelat = $pdo->query("SELECT status FROM reservasi WHERE id_reservasi = {$rTelatKosong}")->fetchColumn();
    assert_ok($stResTelat === 'dikonfirmasi' && $stPermTelat['status'] === 'disetujui' && $stPermTelat['catatan_keputusan'] === 'pembayaran diterima', 'T-135A', 'Pembayaran terlambat saat tanggal kosong menyetujui permintaan dengan catatan "pembayaran diterima"');

    // Cabang penuh:
    $d7In = '2028-06-15'; $d7Out = '2028-06-16';
    $rTelatPenuh = $buatReservasi($idPelA, 'kedaluwarsa', $d7In, $d7Out);
    $resTelatPenuhReq = ajukan_aktivasi($rTelatPenuh, $idPelA, 'lainnya', 'Pembayaran VA terlambat saat tanggal terisi.', $pdo);
    $idPermTelatPenuh = (int)($resTelatPenuhReq['id_permintaan'] ?? 0);
    for ($u = 0; $u < $jumlahUnit; $u++) {
        $buatReservasi($idPelB, 'dikonfirmasi', $d7In, $d7Out);
    }
    $orderTelatPenuh = 'TEST-TELAT-FULL-' . $uniq;
    simpan_pembayaran_dengan_kode_transaksi($pdo, [
        'id_reservasi' => $rTelatPenuh,
        'order_id'     => $orderTelatPenuh,
        'sumber'       => 'midtrans',
        'jumlah'       => 1000000,
        'status'       => 'menunggu',
    ]);
    proses_status_transaksi_midtrans($orderTelatPenuh, [
        'transaction_status' => 'settlement',
        'payment_type'       => 'bank_transfer',
        'transaction_id'     => 'txf-' . $uniq,
        'settlement_time'    => date('Y-m-d H:i:s'),
        'gross_amount'       => '1000000',
        'va_numbers'         => [['bank' => 'bca', 'va_number' => '654321']],
    ]);
    $stPayPenuh = $pdo->query("SELECT status FROM pembayaran WHERE order_id = '{$orderTelatPenuh}'")->fetchColumn();
    $stPermTelatPenuh = $pdo->query("SELECT status FROM permintaan_aktivasi WHERE id_permintaan = {$idPermTelatPenuh}")->fetchColumn();
    assert_ok($stPayPenuh === 'ganda' && $stPermTelatPenuh === 'ditolak', 'T-135B', 'Pembayaran terlambat saat tanggal penuh menandai pembayaran ganda dan menolak permintaan otomatis');

    // T-136: Check-in lewat tidak bisa mengajukan
    $rLewat = $buatReservasi($idPelA, 'kedaluwarsa', date('Y-m-d', strtotime('-2 days')), date('Y-m-d', strtotime('-1 days')));
    $resLewat = ajukan_aktivasi($rLewat, $idPelA, 'lupa', null, $pdo);
    assert_ok(!$resLewat['ok'], 'T-136', 'Reservasi yang tanggal check-in-nya sudah lewat ditolak mengajukan aktivasi ulang');

    // T-137: Pelanggan membatalkan permintaan 'diajukan' dan tidak menghabiskan jatah
    $d8In = '2028-06-20'; $d8Out = '2028-06-21';
    $rBatal = $buatReservasi($idPelA, 'kedaluwarsa', $d8In, $d8Out);
    $resBatalReq = ajukan_aktivasi($rBatal, $idPelA, 'lainnya', 'Ingin membatalkan pengajuan aktivasi ulang ini.', $pdo);
    $idPermBatal = (int)($resBatalReq['id_permintaan'] ?? 0);
    $resBatal = batalkan_aktivasi($idPermBatal, $idPelA, $pdo);
    $jatahBatal = hitung_jatah_aktivasi_terpakai($pdo, $rBatal);
    assert_ok($resBatal['ok'] && $jatahBatal === 0, 'T-137', 'Pelanggan berhasil membatalkan permintaan diajukan dan jatah tidak berkurang');

    // T-138: Penanda penyalahgunaan (jumlah reservasi dikonfirmasi belum bayar)
    $rUnpaid1 = $buatReservasi($idPelB, 'dikonfirmasi', '2028-07-01', '2028-07-02');
    $rUnpaid2 = $buatReservasi($idPelB, 'dikonfirmasi', '2028-07-05', '2028-07-06');
    $jmlUnpaid = hitung_reservasi_dikonfirmasi_belum_bayar($pdo, $idPelB);
    assert_ok($jmlUnpaid >= 2, 'T-138', 'Penanda penyalahgunaan mendeteksi >= 2 reservasi dikonfirmasi belum dibayar');

    // T-139: Satu sumber kebenaran status_aktivasi() untuk seluruh kondisi
    $rStLewat = $buatReservasi($idPelA, 'kedaluwarsa', date('Y-m-d'), date('Y-m-d', strtotime('+1 day')));
    $rowLewat = $pdo->query("SELECT * FROM reservasi WHERE id_reservasi = {$rStLewat}")->fetch(PDO::FETCH_ASSOC);
    $stLewat = status_aktivasi($rowLewat, $idPelA, $pdo);
    $resLewatKode = ajukan_aktivasi($rStLewat, $idPelA, 'lupa', null, $pdo);
    assert_ok($stLewat['status'] === 'tanggal_lewat' && ($resLewatKode['kode'] ?? '') === 'sudah_lewat', 'T-139', 'Hari-H check-in dianggap tanggal_lewat dan ditolak server dengan kode sudah_lewat');

    $rStBukanBayar = $buatReservasi($idPelA, 'kedaluwarsa', '2028-07-10', '2028-07-11', null);
    $rowBukanBayar = $pdo->query("SELECT * FROM reservasi WHERE id_reservasi = {$rStBukanBayar}")->fetch(PDO::FETCH_ASSOC);
    $stBukanBayar = status_aktivasi($rowBukanBayar, $idPelA, $pdo);
    assert_ok($stBukanBayar['status'] === 'bukan_karena_bayar' && $stBukanBayar['tanggal_kosong'] === true, 'T-140', 'Reservasi kedaluwarsa sebelum diproses Pengelola berstatus bukan_karena_bayar');

    $rowDapat = $pdo->query("SELECT * FROM reservasi WHERE id_reservasi = {$rSetujui}")->fetch(PDO::FETCH_ASSOC);
    $stTidakBerlaku = status_aktivasi($rowDapat, $idPelA, $pdo);
    assert_ok($stTidakBerlaku['status'] === 'tidak_berlaku', 'T-141', 'Reservasi yang sudah aktif (dikonfirmasi) berstatus tidak_berlaku');

} finally {
    // Pembersihan seluruh data TEST-
    $pdo->exec("DELETE FROM pembayaran WHERE order_id LIKE 'TEST-%'");
    if (!empty($testResIds)) {
        $inList = implode(',', array_map('intval', $testResIds));
        $pdo->exec("DELETE FROM permintaan_aktivasi WHERE id_reservasi IN ({$inList})");
        $pdo->exec("DELETE FROM reservasi_log WHERE id_reservasi IN ({$inList})");
        $pdo->exec("DELETE FROM reservasi WHERE id_reservasi IN ({$inList})");
    }
    if (!empty($testBlokirIds)) {
        $inB = implode(',', array_map('intval', $testBlokirIds));
        $pdo->exec("DELETE FROM blokir_tanggal WHERE id_blokir IN ({$inB})");
    }
    if (!empty($testUserIds)) {
        $inU = implode(',', array_map('intval', $testUserIds));
        $pdo->exec("DELETE FROM pengguna WHERE id_pengguna IN ({$inU})");
    }
}

echo "\n========================================================================\n";
echo "   RINGKASAN HASIL PENGUJIAN: {$passed} / {$total} LULUS\n";
echo "========================================================================\n";
exit($passed === $total ? 0 : 1);
