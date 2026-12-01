<?php
/**
 * Modul Aktivasi Ulang Reservasi Kedaluwarsa — Villa Joglo Masayu
 * Menangani pengajuan aktivasi ulang oleh pelanggan, persetujuan otomatis vs manual,
 * pembatalan oleh pelanggan, keputusan pengelola, penolakan otomatis saat tanggal terisi,
 * serta kedaluwarsa permintaan aktivasi yang melewati batas respons.
 */

require_once __DIR__ . '/bootstrap.php';

/**
 * Daftar kode alasan aktivasi ulang yang diizinkan (whitelist server).
 *
 * @return string[]
 */
function aktivasi_alasan_whitelist(): array
{
    return ['lupa', 'kendala_bayar', 'menunggu_dana', 'lainnya'];
}

/**
 * Daftar kode alasan yang memenuhi syarat persetujuan otomatis.
 *
 * @return string[]
 */
function aktivasi_alasan_otomatis(): array
{
    return ['lupa', 'kendala_bayar', 'menunggu_dana'];
}

/**
 * Menghitung jatah aktivasi yang sudah terpakai untuk sebuah reservasi.
 * Aturan bisnis:
 * - Permintaan 'disetujui' (otomatis maupun oleh Pengelola) menghabiskan jatah.
 * - Permintaan 'ditolak' yang diputuskan Pengelola (diputuskan_oleh IS NOT NULL) menghabiskan jatah.
 * - Permintaan 'kedaluwarsa', 'dibatalkan', atau 'ditolak' otomatis (diputuskan_oleh IS NULL) TIDAK menghabiskan jatah.
 */
function hitung_jatah_aktivasi_terpakai(PDO $pdo, int $idReservasi): int
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM `permintaan_aktivasi`
        WHERE `id_reservasi` = ?
          AND (
              `status` = 'disetujui'
              OR (`status` = 'ditolak' AND `diputuskan_oleh` IS NOT NULL)
          )
    ");
    $stmt->execute([$idReservasi]);
    return (int)$stmt->fetchColumn();
}

/**
 * Menghitung berapa kali pelanggan memiliki reservasi yang masuk status 'kedaluwarsa'
 * dalam jendela JENDELA_KEDALUWARSA_HARI terakhir (berdasarkan reservasi_log).
 */
function hitung_kedaluwarsa_pelanggan_jendela(PDO $pdo, int $idPelanggan, ?int $hari = null): int
{
    $jendelaHari = $hari ?? (defined('JENDELA_KEDALUWARSA_HARI') ? (int)JENDELA_KEDALUWARSA_HARI : 90);
    $stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT rl.`id_reservasi`)
        FROM `reservasi_log` rl
        INNER JOIN `reservasi` r ON r.`id_reservasi` = rl.`id_reservasi`
        WHERE r.`id_pelanggan` = ?
          AND rl.`ke_status` = 'kedaluwarsa'
          AND rl.`dibuat_pada` >= DATE_SUB(NOW(), INTERVAL ? DAY)
    ");
    $stmt->execute([$idPelanggan, $jendelaHari]);
    return (int)$stmt->fetchColumn();
}

/**
 * Menghitung jumlah reservasi pelanggan yang saat ini berstatus 'dikonfirmasi' namun belum lunas.
 */
function hitung_reservasi_dikonfirmasi_belum_bayar(PDO $pdo, int $idPelanggan, ?int $excludeReservasiId = null): int
{
    $sql = "
        SELECT COUNT(*)
        FROM `reservasi` r
        WHERE r.`id_pelanggan` = ?
          AND r.`status` = 'dikonfirmasi'
          AND NOT EXISTS (
              SELECT 1 FROM `pembayaran` p
              WHERE p.`id_reservasi` = r.`id_reservasi` AND p.`status` = 'lunas'
          )
    ";
    $params = [$idPelanggan];
    if ($excludeReservasiId !== null && $excludeReservasiId > 0) {
        $sql .= " AND r.`id_reservasi` != ?";
        $params[] = $excludeReservasiId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

/**
 * Memeriksa apakah reservasi memenuhi syarat untuk diajukan aktivasi ulang oleh pelanggan.
 *
 * @return array{boleh:bool, alasan_gagal:string, jatah_terpakai:int, batas_maks:int, ada_diajukan:bool}
 */
function cek_syarat_ajukan_aktivasi(PDO $pdo, array $reservasi, int $idPelanggan): array
{
    $maks = defined('AKTIVASI_MAKS') ? (int)AKTIVASI_MAKS : 1;
    $idRes = (int)($reservasi['id_reservasi'] ?? 0);

    if ((int)($reservasi['id_pelanggan'] ?? 0) !== $idPelanggan) {
        return ['boleh' => false, 'alasan_gagal' => 'Reservasi ini bukan milik akun Anda.', 'jatah_terpakai' => 0, 'batas_maks' => $maks, 'ada_diajukan' => false];
    }

    if (($reservasi['status'] ?? '') !== 'kedaluwarsa') {
        return ['boleh' => false, 'alasan_gagal' => 'Hanya reservasi berstatus kedaluwarsa yang dapat diajukan aktivasi ulang.', 'jatah_terpakai' => 0, 'batas_maks' => $maks, 'ada_diajukan' => false];
    }

    // Harus kedaluwarsa karena tidak dibayar (punya batas_bayar_pada), bukan karena permintaan 'menunggu' tidak diproses
    if (empty($reservasi['batas_bayar_pada'])) {
        return ['boleh' => false, 'alasan_gagal' => 'Reservasi yang kedaluwarsa sebelum dikonfirmasi pengelola tidak dapat diajukan aktivasi ulang.', 'jatah_terpakai' => 0, 'batas_maks' => $maks, 'ada_diajukan' => false];
    }

    // Check-in belum lewat (batas hari-H jam 14:00 WIB)
    $tsCheckinBatas = strtotime(($reservasi['tanggal_checkin'] ?? '1970-01-01') . ' 14:00:00');
    if ($tsCheckinBatas <= time()) {
        return ['boleh' => false, 'alasan_gagal' => 'Tanggal check-in sudah lewat sehingga reservasi tidak dapat diaktifkan ulang.', 'jatah_terpakai' => 0, 'batas_maks' => $maks, 'ada_diajukan' => false];
    }

    // Cek apakah ada permintaan 'diajukan'
    $stmtAktif = $pdo->prepare("SELECT `id_permintaan` FROM `permintaan_aktivasi` WHERE `id_reservasi` = ? AND `status` = 'diajukan' LIMIT 1");
    $stmtAktif->execute([$idRes]);
    $adaDiajukan = (bool)$stmtAktif->fetchColumn();
    if ($adaDiajukan) {
        return ['boleh' => false, 'alasan_gagal' => 'Sudah ada permintaan aktivasi ulang yang sedang menunggu keputusan.', 'jatah_terpakai' => 0, 'batas_maks' => $maks, 'ada_diajukan' => true];
    }

    $jatahTerpakai = hitung_jatah_aktivasi_terpakai($pdo, $idRes);
    if ($jatahTerpakai >= $maks) {
        return ['boleh' => false, 'alasan_gagal' => "Jatah aktivasi ulang ({$maks} kali) untuk reservasi ini sudah habis.", 'jatah_terpakai' => $jatahTerpakai, 'batas_maks' => $maks, 'ada_diajukan' => false];
    }

    return ['boleh' => true, 'alasan_gagal' => '', 'jatah_terpakai' => $jatahTerpakai, 'batas_maks' => $maks, 'ada_diajukan' => false];
}

/**
 * Mencari daftar reservasi terkonfirmasi atau blokir tanggal yang menghalangi ketersediaan.
 *
 * @return array{penuh:bool, tanggal_penuh:string[], penghalang:string[]}
 */
function cari_penghalang_ketersediaan(PDO $pdo, int $idTipe, string $checkin, string $checkout): array
{
    $ketersediaan = hitung_ketersediaan($idTipe, $checkin, $checkout, $pdo);
    $tglPenuh = [];
    if (!empty($ketersediaan['malam'])) {
        foreach ($ketersediaan['malam'] as $tgl => $malam) {
            if (($malam['status'] ?? '') === 'penuh') {
                $tglPenuh[] = $tgl;
            }
        }
    }

    if (empty($tglPenuh)) {
        return ['penuh' => false, 'tanggal_penuh' => [], 'penghalang' => []];
    }

    $penghalang = [];
    $stmtR = $pdo->prepare("
        SELECT `id_reservasi`
        FROM `reservasi`
        WHERE `id_tipe` = ?
          AND `status` = 'dikonfirmasi'
          AND `tanggal_checkin` < ?
          AND `tanggal_checkout` > ?
        ORDER BY `id_reservasi` ASC
        LIMIT 5
    ");
    $stmtR->execute([$idTipe, $checkout, $checkin]);
    foreach ($stmtR->fetchAll(PDO::FETCH_COLUMN) as $rid) {
        $penghalang[] = '#RSV-' . (int)$rid;
    }

    $stmtB = $pdo->prepare("
        SELECT `id_blokir`, `alasan`
        FROM `blokir_tanggal`
        WHERE `id_tipe` = ?
          AND `dibatalkan_pada` IS NULL
          AND `tanggal_mulai` < ?
          AND `tanggal_selesai` > ?
        LIMIT 3
    ");
    $stmtB->execute([$idTipe, $checkout, $checkin]);
    foreach ($stmtB->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $penghalang[] = 'Blokir #' . (int)$b['id_blokir'] . ' (' . $b['alasan'] . ')';
    }

    return ['penuh' => true, 'tanggal_penuh' => $tglPenuh, 'penghalang' => $penghalang];
}

/**
 * Menolak otomatis permintaan aktivasi 'diajukan' pada tipe villa yang tanggalnya kini penuh.
 * Wajib dipanggil dalam transaksi yang sudah mengunci tipe_villa (FOR UPDATE).
 *
 * @return int Jumlah permintaan yang ditolak otomatis
 */
function tolak_permintaan_aktivasi_bentrok(
    PDO $pdo,
    int $idTipe,
    string $tglMulai,
    string $tglSelesai,
    ?int $excludePermintaanId = null
): int {
    $sql = "
        SELECT pa.`id_permintaan`, pa.`id_reservasi`, r.`tanggal_checkin`, r.`tanggal_checkout`
        FROM `permintaan_aktivasi` pa
        INNER JOIN `reservasi` r ON r.`id_reservasi` = pa.`id_reservasi`
        WHERE pa.`status` = 'diajukan'
          AND r.`id_tipe` = ?
          AND r.`tanggal_checkin` < ?
          AND r.`tanggal_checkout` > ?
    ";
    $params = [$idTipe, $tglSelesai, $tglMulai];
    if ($excludePermintaanId !== null) {
        $sql .= " AND pa.`id_permintaan` != ?";
        $params[] = $excludePermintaanId;
    }
    $sql .= " FOR UPDATE";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $kandidat = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $ditolak = 0;
    foreach ($kandidat as $k) {
        $cek = cari_penghalang_ketersediaan($pdo, $idTipe, $k['tanggal_checkin'], $k['tanggal_checkout']);
        if ($cek['penuh']) {
            $stmtUp = $pdo->prepare("
                UPDATE `permintaan_aktivasi`
                SET `status` = 'ditolak',
                    `diputuskan_oleh` = NULL,
                    `catatan_keputusan` = 'tanggal sudah dipesan',
                    `diputuskan_pada` = NOW()
                WHERE `id_permintaan` = ? AND `status` = 'diajukan'
            ");
            $stmtUp->execute([(int)$k['id_permintaan']]);
            if ($stmtUp->rowCount() === 1) {
                catat_reservasi_log(
                    $pdo,
                    (int)$k['id_reservasi'],
                    'kedaluwarsa',
                    'kedaluwarsa',
                    null,
                    'Permintaan aktivasi ditolak otomatis: tanggal sudah dipesan'
                );
                $ditolak++;
            }
        }
    }

    return $ditolak;
}

/**
 * Memproses pengajuan aktivasi ulang oleh Pelanggan.
 *
 * @return array{ok:bool, mode?:string, id_permintaan?:int, pesan:string, batas_baru?:string}
 */
function ajukan_aktivasi(
    int $idReservasi,
    int $idPelanggan,
    string $alasanKode,
    ?string $alasanTeks = null,
    ?PDO $pdo = null
): array {
    if ($pdo === null) {
        $pdo = get_db();
    }

    $alasanKode = trim($alasanKode);
    if (!in_array($alasanKode, aktivasi_alasan_whitelist(), true)) {
        return ['ok' => false, 'pesan' => 'Kode alasan tidak valid.'];
    }

    $teksBersih = null;
    if ($alasanKode === 'lainnya') {
        $teksTrim = trim((string)$alasanTeks);
        $len = mb_strlen($teksTrim, 'UTF-8');
        if ($len < 10 || $len > 300) {
            return ['ok' => false, 'pesan' => 'Deskripsi alasan lainnya wajib diisi antara 10 hingga 300 karakter.'];
        }
        $teksBersih = $teksTrim;
    }

    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }

    try {
        $stmtR = $pdo->prepare("SELECT * FROM `reservasi` WHERE `id_reservasi` = ? FOR UPDATE");
        $stmtR->execute([$idReservasi]);
        $r = $stmtR->fetch(PDO::FETCH_ASSOC);

        if (!$r) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'pesan' => 'Reservasi tidak ditemukan.'];
        }

        // Kunci tipe villa mutex
        $stmtV = $pdo->prepare("SELECT `id_tipe`, `jumlah_unit` FROM `tipe_villa` WHERE `id_tipe` = ? FOR UPDATE");
        $stmtV->execute([(int)$r['id_tipe']]);
        $stmtV->fetch();

        // (a) Validasi syarat di server
        $syarat = cek_syarat_ajukan_aktivasi($pdo, $r, $idPelanggan);
        if (!$syarat['boleh']) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'pesan' => $syarat['alasan_gagal']];
        }

        // (b) Cek ketersediaan tanggal
        $cek = cari_penghalang_ketersediaan($pdo, (int)$r['id_tipe'], $r['tanggal_checkin'], $r['tanggal_checkout']);
        if ($cek['penuh']) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return [
                'ok'    => false,
                'mode'  => 'penuh',
                'pesan' => 'Tanggal sudah dipesan, pilih tanggal lain.'
            ];
        }

        // (c) Evaluasi persetujuan otomatis vs pengajuan manual
        $batasOtomatis = defined('AKTIVASI_OTOMATIS_BATAS') ? (int)AKTIVASI_OTOMATIS_BATAS : 2;
        $jumlahKedaluwarsa = hitung_kedaluwarsa_pelanggan_jendela($pdo, $idPelanggan);
        $layakOtomatis = in_array($alasanKode, aktivasi_alasan_otomatis(), true)
            && ($jumlahKedaluwarsa < $batasOtomatis);

        if ($layakOtomatis) {
            // Persetujuan otomatis oleh sistem
            $stmtIns = $pdo->prepare("
                INSERT INTO `permintaan_aktivasi` (
                    `id_reservasi`, `id_pelanggan`, `alasan_kode`, `alasan_teks`,
                    `status`, `diputuskan_oleh`, `catatan_keputusan`, `dibuat_pada`, `diputuskan_pada`
                ) VALUES (?, ?, ?, NULL, 'disetujui', NULL, 'persetujuan otomatis', NOW(), NOW())
            ");
            $stmtIns->execute([$idReservasi, $idPelanggan, $alasanKode]);
            $idPermintaan = (int)$pdo->lastInsertId();

            $batasBaru = hitung_batas_bayar_online($r['tanggal_checkin'], 'now');
            $stmtUp = $pdo->prepare("
                UPDATE `reservasi`
                SET `status` = 'dikonfirmasi',
                    `batas_bayar_pada` = ?,
                    `kedaluwarsa_pada` = NULL,
                    `perpanjang_kali` = 0,
                    `aktivasi_kali` = `aktivasi_kali` + 1
                WHERE `id_reservasi` = ?
            ");
            $stmtUp->execute([$batasBaru, $idReservasi]);

            catat_reservasi_log(
                $pdo,
                $idReservasi,
                'kedaluwarsa',
                'dikonfirmasi',
                null,
                "Aktivasi ulang disetujui otomatis ({$alasanKode})"
            );

            // Tolak otomatis permintaan lain pada tanggal yang kini penuh
            tolak_permintaan_aktivasi_bentrok($pdo, (int)$r['id_tipe'], $r['tanggal_checkin'], $r['tanggal_checkout'], $idPermintaan);

            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
            }

            return [
                'ok'            => true,
                'mode'          => 'otomatis',
                'id_permintaan' => $idPermintaan,
                'batas_baru'    => $batasBaru,
                'pesan'         => 'Reservasi berhasil diaktifkan kembali secara otomatis. Silakan selesaikan pembayaran sebelum batas waktu baru.'
            ];
        }

        // (d) Pengajuan manual untuk diputuskan Pengelola
        $stmtIns = $pdo->prepare("
            INSERT INTO `permintaan_aktivasi` (
                `id_reservasi`, `id_pelanggan`, `alasan_kode`, `alasan_teks`,
                `status`, `dibuat_pada`
            ) VALUES (?, ?, ?, ?, 'diajukan', NOW())
        ");
        $stmtIns->execute([$idReservasi, $idPelanggan, $alasanKode, $teksBersih]);
        $idPermintaan = (int)$pdo->lastInsertId();

        catat_reservasi_log(
            $pdo,
            $idReservasi,
            'kedaluwarsa',
            'kedaluwarsa',
            $idPelanggan,
            "Mengajukan aktivasi ulang ({$alasanKode})"
        );

        if ($startedTx && $pdo->inTransaction()) {
            $pdo->commit();
        }

        return [
            'ok'            => true,
            'mode'          => 'diajukan',
            'id_permintaan' => $idPermintaan,
            'pesan'         => 'Permintaan aktivasi ulang telah diajukan dan sedang menunggu keputusan Pengelola.'
        ];
    } catch (\PDOException $e) {
        if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
        // Tangkap duplikasi unique index uq_permintaan_aktivasi_diajukan
        if ($e->getCode() === '23000' || strpos($e->getMessage(), '1062') !== false) {
            return ['ok' => false, 'pesan' => 'Sudah ada permintaan aktivasi ulang yang sedang diproses untuk reservasi ini.'];
        }
        error_log("Gagal ajukan_aktivasi #{$idReservasi}: " . $e->getMessage());
        return ['ok' => false, 'pesan' => 'Terjadi kesalahan sistem saat mengajukan aktivasi ulang.'];
    } catch (\Exception $e) {
        if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
        error_log("Gagal ajukan_aktivasi #{$idReservasi}: " . $e->getMessage());
        return ['ok' => false, 'pesan' => 'Terjadi kesalahan sistem saat mengajukan aktivasi ulang.'];
    }
}

/**
 * Pelanggan membatalkan permintaan aktivasi yang masih berstatus 'diajukan'.
 *
 * @return array{ok:bool, pesan:string}
 */
function batalkan_aktivasi(int $idPermintaan, int $idPelanggan, ?PDO $pdo = null): array
{
    if ($pdo === null) {
        $pdo = get_db();
    }

    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM `permintaan_aktivasi` WHERE `id_permintaan` = ? FOR UPDATE");
        $stmt->execute([$idPermintaan]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$p) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'pesan' => 'Permintaan aktivasi tidak ditemukan.'];
        }

        if ((int)$p['id_pelanggan'] !== $idPelanggan) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'pesan' => 'Anda tidak berwenang membatalkan permintaan ini.'];
        }

        if ($p['status'] !== 'diajukan') {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'pesan' => 'Permintaan ini sudah diputuskan atau tidak lagi aktif.'];
        }

        $stmtUp = $pdo->prepare("
            UPDATE `permintaan_aktivasi`
            SET `status` = 'dibatalkan',
                `diputuskan_oleh` = ?,
                `catatan_keputusan` = 'dibatalkan oleh pelanggan',
                `diputuskan_pada` = NOW()
            WHERE `id_permintaan` = ? AND `status` = 'diajukan'
        ");
        $stmtUp->execute([$idPelanggan, $idPermintaan]);

        catat_reservasi_log(
            $pdo,
            (int)$p['id_reservasi'],
            'kedaluwarsa',
            'kedaluwarsa',
            $idPelanggan,
            'Permintaan aktivasi ulang dibatalkan oleh pelanggan'
        );

        if ($startedTx && $pdo->inTransaction()) {
            $pdo->commit();
        }

        return ['ok' => true, 'pesan' => 'Permintaan aktivasi ulang berhasil dibatalkan.'];
    } catch (\Exception $e) {
        if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
        error_log("Gagal batalkan_aktivasi #{$idPermintaan}: " . $e->getMessage());
        return ['ok' => false, 'pesan' => 'Terjadi kesalahan sistem saat membatalkan permintaan.'];
    }
}

/**
 * Pengelola menyetujui permintaan aktivasi ulang berstatus 'diajukan'.
 *
 * @return array{ok:bool, pesan:string, batas_baru?:string}
 */
function setujui_aktivasi(int $idPermintaan, int $idPengelola, ?string $catatan = null, ?PDO $pdo = null): array
{
    if ($pdo === null) {
        $pdo = get_db();
    }

    $catatanBersih = trim((string)$catatan);
    if (mb_strlen($catatanBersih, 'UTF-8') > 200) {
        return ['ok' => false, 'pesan' => 'Catatan keputusan maksimal 200 karakter.'];
    }
    $catatanSimpan = $catatanBersih !== '' ? $catatanBersih : 'Disetujui oleh Pengelola';

    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }

    try {
        $stmtP = $pdo->prepare("SELECT * FROM `permintaan_aktivasi` WHERE `id_permintaan` = ? FOR UPDATE");
        $stmtP->execute([$idPermintaan]);
        $p = $stmtP->fetch(PDO::FETCH_ASSOC);

        if (!$p) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'pesan' => 'Permintaan aktivasi tidak ditemukan.'];
        }

        if ($p['status'] !== 'diajukan') {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'pesan' => 'Permintaan aktivasi ini tidak dalam status menunggu keputusan.'];
        }

        $idRes = (int)$p['id_reservasi'];
        $stmtR = $pdo->prepare("SELECT * FROM `reservasi` WHERE `id_reservasi` = ? FOR UPDATE");
        $stmtR->execute([$idRes]);
        $r = $stmtR->fetch(PDO::FETCH_ASSOC);

        if (!$r || $r['status'] !== 'kedaluwarsa') {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'pesan' => 'Reservasi terkait sudah tidak berstatus kedaluwarsa.'];
        }

        // Kunci tipe villa mutex
        $stmtV = $pdo->prepare("SELECT `id_tipe`, `jumlah_unit` FROM `tipe_villa` WHERE `id_tipe` = ? FOR UPDATE");
        $stmtV->execute([(int)$r['id_tipe']]);
        $stmtV->fetch();

        // Cek ketersediaan ulang
        $cek = cari_penghalang_ketersediaan($pdo, (int)$r['id_tipe'], $r['tanggal_checkin'], $r['tanggal_checkout']);
        if ($cek['penuh']) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            $daftarPenghalang = !empty($cek['penghalang']) ? implode(', ', $cek['penghalang']) : implode(', ', $cek['tanggal_penuh']);
            return [
                'ok'    => false,
                'pesan' => "Penyetujuan ditolak: tanggal sudah terisi oleh {$daftarPenghalang}."
            ];
        }

        $stmtUpP = $pdo->prepare("
            UPDATE `permintaan_aktivasi`
            SET `status` = 'disetujui',
                `diputuskan_oleh` = ?,
                `catatan_keputusan` = ?,
                `diputuskan_pada` = NOW()
            WHERE `id_permintaan` = ? AND `status` = 'diajukan'
        ");
        $stmtUpP->execute([$idPengelola, $catatanSimpan, $idPermintaan]);

        $batasBaru = hitung_batas_bayar_online($r['tanggal_checkin'], 'now');
        $stmtUpR = $pdo->prepare("
            UPDATE `reservasi`
            SET `status` = 'dikonfirmasi',
                `batas_bayar_pada` = ?,
                `kedaluwarsa_pada` = NULL,
                `perpanjang_kali` = 0,
                `aktivasi_kali` = `aktivasi_kali` + 1
            WHERE `id_reservasi` = ?
        ");
        $stmtUpR->execute([$batasBaru, $idRes]);

        catat_reservasi_log(
            $pdo,
            $idRes,
            'kedaluwarsa',
            'dikonfirmasi',
            $idPengelola,
            "Permintaan aktivasi disetujui: {$catatanSimpan}"
        );

        // Tolak otomatis permintaan lain yang tanggalnya kini penuh
        tolak_permintaan_aktivasi_bentrok($pdo, (int)$r['id_tipe'], $r['tanggal_checkin'], $r['tanggal_checkout'], $idPermintaan);

        if ($startedTx && $pdo->inTransaction()) {
            $pdo->commit();
        }

        return [
            'ok'         => true,
            'pesan'      => "Permintaan aktivasi #RSV-{$idRes} berhasil disetujui.",
            'batas_baru' => $batasBaru
        ];
    } catch (\Exception $e) {
        if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
        error_log("Gagal setujui_aktivasi #{$idPermintaan}: " . $e->getMessage());
        return ['ok' => false, 'pesan' => 'Terjadi kesalahan sistem saat menyetujui permintaan aktivasi.'];
    }
}

/**
 * Pengelola menolak permintaan aktivasi ulang berstatus 'diajukan'.
 *
 * @return array{ok:bool, pesan:string}
 */
function tolak_aktivasi(int $idPermintaan, int $idPengelola, ?string $catatan = null, ?PDO $pdo = null): array
{
    if ($pdo === null) {
        $pdo = get_db();
    }

    $catatanBersih = trim((string)$catatan);
    if (mb_strlen($catatanBersih, 'UTF-8') > 200) {
        return ['ok' => false, 'pesan' => 'Catatan penolakan maksimal 200 karakter.'];
    }
    $catatanSimpan = $catatanBersih !== '' ? $catatanBersih : 'Ditolak oleh Pengelola';

    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }

    try {
        $stmtP = $pdo->prepare("SELECT * FROM `permintaan_aktivasi` WHERE `id_permintaan` = ? FOR UPDATE");
        $stmtP->execute([$idPermintaan]);
        $p = $stmtP->fetch(PDO::FETCH_ASSOC);

        if (!$p) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'pesan' => 'Permintaan aktivasi tidak ditemukan.'];
        }

        if ($p['status'] !== 'diajukan') {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'pesan' => 'Permintaan aktivasi ini tidak dalam status menunggu keputusan.'];
        }

        $stmtUpP = $pdo->prepare("
            UPDATE `permintaan_aktivasi`
            SET `status` = 'ditolak',
                `diputuskan_oleh` = ?,
                `catatan_keputusan` = ?,
                `diputuskan_pada` = NOW()
            WHERE `id_permintaan` = ? AND `status` = 'diajukan'
        ");
        $stmtUpP->execute([$idPengelola, $catatanSimpan, $idPermintaan]);

        catat_reservasi_log(
            $pdo,
            (int)$p['id_reservasi'],
            'kedaluwarsa',
            'kedaluwarsa',
            $idPengelola,
            "Permintaan aktivasi ditolak: {$catatanSimpan}"
        );

        if ($startedTx && $pdo->inTransaction()) {
            $pdo->commit();
        }

        return [
            'ok'    => true,
            'pesan' => "Permintaan aktivasi untuk #RSV-" . (int)$p['id_reservasi'] . " telah ditolak."
        ];
    } catch (\Exception $e) {
        if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
        error_log("Gagal tolak_aktivasi #{$idPermintaan}: " . $e->getMessage());
        return ['ok' => false, 'pesan' => 'Terjadi kesalahan sistem saat menolak permintaan aktivasi.'];
    }
}

/**
 * Menutup permintaan aktivasi 'diajukan' yang melewati RESPONS_AKTIVASI_JAM atau jam check-in (14:00 WIB).
 *
 * @return array{diperiksa:int, kedaluwarsa:int, ids:int[]}
 */
function expire_permintaan_aktivasi_lewat_batas(?PDO $pdo = null, int $limit = 50): array
{
    if ($pdo === null) {
        $pdo = get_db();
    }

    $responsJam = defined('RESPONS_AKTIVASI_JAM') ? (int)RESPONS_AKTIVASI_JAM : 24;
    $hasil = ['diperiksa' => 0, 'kedaluwarsa' => 0, 'ids' => []];

    $stmt = $pdo->prepare("
        SELECT pa.`id_permintaan`, pa.`id_reservasi`
        FROM `permintaan_aktivasi` pa
        INNER JOIN `reservasi` r ON r.`id_reservasi` = pa.`id_reservasi`
        WHERE pa.`status` = 'diajukan'
          AND (
              pa.`dibuat_pada` <= DATE_SUB(NOW(), INTERVAL :responsJam HOUR)
              OR CONCAT(r.`tanggal_checkin`, ' 14:00:00') <= NOW()
          )
        ORDER BY pa.`dibuat_pada` ASC
        LIMIT :limit
    ");
    $stmt->bindValue(':responsJam', $responsJam, PDO::PARAM_INT);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    $kandidat = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $hasil['diperiksa'] = count($kandidat);

    foreach ($kandidat as $k) {
        $idPerm = (int)$k['id_permintaan'];
        $idRes  = (int)$k['id_reservasi'];

        $startedTx = false;
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            $stmtLock = $pdo->prepare("SELECT `status` FROM `permintaan_aktivasi` WHERE `id_permintaan` = ? FOR UPDATE");
            $stmtLock->execute([$idPerm]);
            $curr = $stmtLock->fetch(PDO::FETCH_ASSOC);

            if (!$curr || $curr['status'] !== 'diajukan') {
                if ($startedTx && $pdo->inTransaction()) $pdo->commit();
                continue;
            }

            $stmtUp = $pdo->prepare("
                UPDATE `permintaan_aktivasi`
                SET `status` = 'kedaluwarsa',
                    `diputuskan_oleh` = NULL,
                    `catatan_keputusan` = 'batas waktu respons aktivasi berakhir',
                    `diputuskan_pada` = NOW()
                WHERE `id_permintaan` = ? AND `status` = 'diajukan'
            ");
            $stmtUp->execute([$idPerm]);

            if ($stmtUp->rowCount() === 1) {
                catat_reservasi_log(
                    $pdo,
                    $idRes,
                    'kedaluwarsa',
                    'kedaluwarsa',
                    null,
                    'Permintaan aktivasi kedaluwarsa (batas respons berakhir)'
                );
                $hasil['kedaluwarsa']++;
                $hasil['ids'][] = $idPerm;
            }

            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (\Exception $e) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            error_log("Gagal expire_permintaan_aktivasi #{$idPerm}: " . $e->getMessage());
        }
    }

    return $hasil;
}
