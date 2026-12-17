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
 * Satu sumber kebenaran untuk kelayakan & status aktivasi ulang reservasi kedaluwarsa.
 * Digunakan oleh endpoint server (validasi) dan tampilan pelanggan (menentukan tombol & pesan).
 *
 * Mengembalikan status salah satu dari:
 * 'dapat_diajukan' | 'tanggal_lewat' | 'tanggal_penuh' | 'sudah_ada_permintaan' |
 * 'jatah_habis' | 'bukan_karena_bayar' | 'tidak_berlaku'
 *
 * @return array{
 *   status:string,
 *   kode_error:string,
 *   pesan:string,
 *   boleh:bool,
 *   tanggal_belum_lewat:bool,
 *   tanggal_kosong:bool,
 *   jatah_terpakai:int,
 *   batas_maks:int,
 *   permintaan_diajukan:array|null,
 *   penghalang:string[]
 * }
 */
function status_aktivasi(array $reservasi, int $idPelanggan, ?PDO $pdo = null): array
{
    if ($pdo === null) {
        $pdo = get_db();
    }

    $maks = defined('AKTIVASI_MAKS') ? (int)AKTIVASI_MAKS : 1;
    $minHari = defined('AKTIVASI_MIN_HARI_SEBELUM_CHECKIN') ? max(1, (int)AKTIVASI_MIN_HARI_SEBELUM_CHECKIN) : 1;
    $idRes = (int)($reservasi['id_reservasi'] ?? 0);
    $checkin = (string)($reservasi['tanggal_checkin'] ?? '1970-01-01');
    $checkout = (string)($reservasi['tanggal_checkout'] ?? '1970-01-01');
    $minCheckinDate = date('Y-m-d', strtotime('+' . $minHari . ' days'));
    $tanggalBelumLewat = ($checkin >= $minCheckinDate);

    $base = [
        'status'              => 'tidak_berlaku',
        'kode_error'          => 'tidak_berlaku',
        'pesan'               => '',
        'boleh'               => false,
        'tanggal_belum_lewat' => $tanggalBelumLewat,
        'tanggal_kosong'      => false,
        'jatah_terpakai'      => 0,
        'batas_maks'          => $maks,
        'permintaan_diajukan' => null,
        'penghalang'          => [],
    ];

    if ((int)($reservasi['id_pelanggan'] ?? 0) !== $idPelanggan) {
        $base['kode_error'] = 'bukan_pemilik';
        $base['pesan'] = 'Reservasi ini bukan milik akun Anda.';
        return $base;
    }

    if (($reservasi['status'] ?? '') !== 'kedaluwarsa') {
        $base['pesan'] = 'Hanya reservasi berstatus kedaluwarsa yang dapat diajukan aktivasi ulang.';
        return $base;
    }

    // Cek ketersediaan hanya bila tanggal belum lewat (WIB)
    $cekKetersediaan = ['penuh' => true, 'penghalang' => []];
    if ($tanggalBelumLewat && !empty($reservasi['id_tipe'])) {
        $cekKetersediaan = cari_penghalang_ketersediaan($pdo, (int)$reservasi['id_tipe'], $checkin, $checkout);
    }
    $base['tanggal_kosong'] = $tanggalBelumLewat && !$cekKetersediaan['penuh'];
    $base['penghalang'] = $cekKetersediaan['penghalang'] ?? [];

    // Cek penyebab kedaluwarsa: harus karena tidak dibayar
    $bukanKarenaBayar = empty($reservasi['batas_bayar_pada']);
    if (!$bukanKarenaBayar) {
        $stmtLogExp = $pdo->prepare("
            SELECT `alasan`
            FROM `reservasi_log`
            WHERE `id_reservasi` = ? AND `ke_status` = 'kedaluwarsa'
            ORDER BY `id_log` DESC
            LIMIT 1
        ");
        $stmtLogExp->execute([$idRes]);
        $alasanLog = (string)($stmtLogExp->fetchColumn() ?: '');
        if ($alasanLog !== '' && stripos($alasanLog, 'tidak diproses tepat waktu') !== false) {
            $bukanKarenaBayar = true;
        }
    }

    if ($bukanKarenaBayar) {
        $base['status'] = 'bukan_karena_bayar';
        $base['kode_error'] = 'bukan_karena_bayar';
        $base['pesan'] = 'Reservasi yang kedaluwarsa sebelum dikonfirmasi pengelola tidak dapat diajukan aktivasi ulang.';
        return $base;
    }

    // Cek apakah ada permintaan 'diajukan'
    $stmtAktif = $pdo->prepare("
        SELECT `id_permintaan`, `alasan_kode`, `alasan_teks`, `status`, `dibuat_pada`
        FROM `permintaan_aktivasi`
        WHERE `id_reservasi` = ? AND `status` = 'diajukan'
        LIMIT 1
    ");
    $stmtAktif->execute([$idRes]);
    $permDiajukan = $stmtAktif->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($permDiajukan) {
        $base['status'] = 'sudah_ada_permintaan';
        $base['kode_error'] = 'sudah_ada_permintaan';
        $base['permintaan_diajukan'] = $permDiajukan;
        $base['pesan'] = 'Sudah ada permintaan aktivasi ulang yang sedang menunggu keputusan.';
        return $base;
    }

    // Cek tanggal check-in (WIB)
    if (!$tanggalBelumLewat) {
        $base['status'] = 'tanggal_lewat';
        $base['kode_error'] = 'sudah_lewat';
        $base['pesan'] = 'Tanggal check-in sudah lewat sehingga reservasi tidak dapat diaktifkan ulang.';
        return $base;
    }

    // Cek jatah terpakai
    $jatahTerpakai = hitung_jatah_aktivasi_terpakai($pdo, $idRes);
    $base['jatah_terpakai'] = $jatahTerpakai;
    if ($jatahTerpakai >= $maks) {
        $base['status'] = 'jatah_habis';
        $base['kode_error'] = 'jatah_habis';
        $base['pesan'] = "Jatah aktivasi ulang ({$maks} kali) untuk reservasi ini sudah habis.";
        return $base;
    }

    // Cek apakah tanggal penuh
    if ($cekKetersediaan['penuh']) {
        $base['status'] = 'tanggal_penuh';
        $base['kode_error'] = 'tanggal_penuh';
        $base['pesan'] = 'Tanggal sudah dipesan, pilih tanggal lain.';
        return $base;
    }

    $base['status'] = 'dapat_diajukan';
    $base['kode_error'] = 'dapat_diajukan';
    $base['boleh'] = true;
    return $base;
}

/**
 * Wrapper kompatibilitas yang memanggil status_aktivasi() sebagai satu sumber kebenaran.
 *
 * @return array{boleh:bool, kode:string, alasan_gagal:string, jatah_terpakai:int, batas_maks:int, ada_diajukan:bool}
 */
function cek_syarat_ajukan_aktivasi(PDO $pdo, array $reservasi, int $idPelanggan): array
{
    $st = status_aktivasi($reservasi, $idPelanggan, $pdo);
    return [
        'boleh'          => $st['boleh'],
        'kode'           => $st['kode_error'],
        'alasan_gagal'   => $st['pesan'],
        'jatah_terpakai' => $st['jatah_terpakai'],
        'batas_maks'     => $st['batas_maks'],
        'ada_diajukan'   => $st['status'] === 'sudah_ada_permintaan',
    ];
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
        return ['ok' => false, 'kode' => 'alasan_tidak_valid', 'pesan' => 'Kode alasan tidak valid.'];
    }

    $teksBersih = null;
    if ($alasanKode === 'lainnya') {
        $teksTrim = trim((string)$alasanTeks);
        $len = mb_strlen($teksTrim, 'UTF-8');
        if ($len < 10 || $len > 300) {
            return ['ok' => false, 'kode' => 'alasan_tidak_valid', 'pesan' => 'Deskripsi alasan lainnya wajib diisi antara 10 hingga 300 karakter.'];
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
            return ['ok' => false, 'kode' => 'bukan_pemilik', 'pesan' => 'Reservasi tidak ditemukan.'];
        }

        // Kunci tipe villa mutex
        $stmtV = $pdo->prepare("SELECT `id_tipe`, `jumlah_unit` FROM `tipe_villa` WHERE `id_tipe` = ? FOR UPDATE");
        $stmtV->execute([(int)$r['id_tipe']]);
        $stmtV->fetch();

        // (a) Validasi syarat di server (via status_aktivasi() satu sumber kebenaran)
        $syarat = cek_syarat_ajukan_aktivasi($pdo, $r, $idPelanggan);
        if (!$syarat['boleh']) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            $kodeErr = $syarat['kode'] ?? 'tidak_berlaku';
            return [
                'ok'    => false,
                'kode'  => $kodeErr,
                'mode'  => $kodeErr === 'tanggal_penuh' ? 'penuh' : '',
                'pesan' => $syarat['alasan_gagal'],
            ];
        }

        // (b) Cek ketersediaan tanggal
        $cek = cari_penghalang_ketersediaan($pdo, (int)$r['id_tipe'], $r['tanggal_checkin'], $r['tanggal_checkout']);
        if ($cek['penuh']) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return [
                'ok'    => false,
                'kode'  => 'tanggal_penuh',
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

/**
 * Mengambil statistik laporan permintaan aktivasi ulang (untuk Pemilik & Admin hanya-baca).
 *
 * @return array{total:int, otomatis:int, manual:int, ditolak:int, persen_otomatis:float, persen_manual:float, persen_ditolak:float, sebaran_alasan:array<string,int>}
 */
function ambil_statistik_aktivasi_ulang(PDO $pdo): array
{
    $row = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN status = 'disetujui' AND diputuskan_oleh IS NULL THEN 1 ELSE 0 END) AS otomatis,
            SUM(CASE WHEN status = 'disetujui' AND diputuskan_oleh IS NOT NULL THEN 1 ELSE 0 END) AS manual,
            SUM(CASE WHEN status = 'ditolak' THEN 1 ELSE 0 END) AS ditolak
        FROM `permintaan_aktivasi`
    ")->fetch(PDO::FETCH_ASSOC) ?: [];

    $total    = (int)($row['total'] ?? 0);
    $otomatis = (int)($row['otomatis'] ?? 0);
    $manual   = (int)($row['manual'] ?? 0);
    $ditolak  = (int)($row['ditolak'] ?? 0);

    $sebaran = ['lupa' => 0, 'kendala_bayar' => 0, 'menunggu_dana' => 0, 'lainnya' => 0];
    $stmtAlasan = $pdo->query("SELECT `alasan_kode`, COUNT(*) AS jml FROM `permintaan_aktivasi` GROUP BY `alasan_kode`");
    foreach ($stmtAlasan->fetchAll(PDO::FETCH_ASSOC) as $ar) {
        $kode = (string)$ar['alasan_kode'];
        if (isset($sebaran[$kode])) {
            $sebaran[$kode] = (int)$ar['jml'];
        }
    }

    return [
        'total'           => $total,
        'otomatis'        => $otomatis,
        'manual'          => $manual,
        'ditolak'         => $ditolak,
        'persen_otomatis' => $total > 0 ? round(($otomatis / $total) * 100, 1) : 0.0,
        'persen_manual'   => $total > 0 ? round(($manual / $total) * 100, 1) : 0.0,
        'persen_ditolak'  => $total > 0 ? round(($ditolak / $total) * 100, 1) : 0.0,
        'sebaran_alasan'  => $sebaran,
    ];
}

/**
 * Merender kartu laporan permintaan aktivasi ulang hanya-baca untuk dashboard Pemilik dan Admin.
 */
function render_laporan_aktivasi_hanya_baca(PDO $pdo): string
{
    $stat = ambil_statistik_aktivasi_ulang($pdo);
    $alasanLabels = [
        'lupa'          => t('activation.reason_lupa'),
        'kendala_bayar' => t('activation.reason_kendala_bayar'),
        'menunggu_dana' => t('activation.reason_menunggu_dana'),
        'lainnya'       => t('activation.reason_lainnya'),
    ];

    ob_start();
    ?>
    <div class="bg-white border border-stone-200 rounded-2xl p-5 shadow-sm mb-6">
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-4">
        <h3 class="font-serif text-base font-bold text-stone-900 mb-0"><?= e(t('activation.report_title')) ?></h3>
        <span class="text-xs text-stone-500 font-medium"><?= e(t('activation.report_total')) ?>: <strong class="text-stone-800"><?= $stat['total'] ?></strong></span>
      </div>
      <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
        <div class="p-3 bg-stone-50 border border-stone-200 rounded-xl">
          <div class="text-[11px] text-stone-500 font-semibold uppercase"><?= e(t('activation.report_total')) ?></div>
          <div class="text-xl font-serif font-bold text-stone-900 mt-0.5"><?= $stat['total'] ?></div>
        </div>
        <div class="p-3 bg-blue-50/70 border border-blue-200 rounded-xl">
          <div class="text-[11px] text-blue-700 font-semibold uppercase"><?= e(t('activation.report_auto_approved')) ?></div>
          <div class="text-xl font-serif font-bold text-blue-900 mt-0.5"><?= $stat['otomatis'] ?> <span class="text-xs font-mono font-normal">(<?= $stat['persen_otomatis'] ?>%)</span></div>
        </div>
        <div class="p-3 bg-emerald-50/70 border border-emerald-200 rounded-xl">
          <div class="text-[11px] text-emerald-700 font-semibold uppercase"><?= e(t('activation.report_manual_approved')) ?></div>
          <div class="text-xl font-serif font-bold text-emerald-900 mt-0.5"><?= $stat['manual'] ?> <span class="text-xs font-mono font-normal">(<?= $stat['persen_manual'] ?>%)</span></div>
        </div>
        <div class="p-3 bg-rose-50/70 border border-rose-200 rounded-xl">
          <div class="text-[11px] text-rose-700 font-semibold uppercase"><?= e(t('activation.report_rejected')) ?></div>
          <div class="text-xl font-serif font-bold text-rose-900 mt-0.5"><?= $stat['ditolak'] ?> <span class="text-xs font-mono font-normal">(<?= $stat['persen_ditolak'] ?>%)</span></div>
        </div>
      </div>
      <div>
        <div class="text-xs font-semibold text-stone-700 mb-2"><?= e(t('activation.report_reason_dist')) ?></div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2 text-xs">
          <?php foreach ($alasanLabels as $kode => $lbl): ?>
            <div class="flex items-center justify-between gap-2 px-3 py-2 bg-stone-50 border border-stone-200/80 rounded-lg">
              <span class="text-stone-700 truncate" title="<?= e($lbl) ?>"><?= e($lbl) ?></span>
              <span class="font-bold font-mono text-stone-900 shrink-0"><?= (int)($stat['sebaran_alasan'][$kode] ?? 0) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php
    return (string)ob_get_clean();
}
