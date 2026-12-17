<?php
/**
 * Endpoint API POST+CSRF: Aktivasi Ulang Reservasi Kedaluwarsa
 * Menjamin respons SELALU berupa JSON valid pada semua kondisi (sesi, CSRF, error bisnis, warning/exception).
 */

ob_start();

set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new \ErrorException($message, 0, $severity, $file, $line);
});

/**
 * Mencatat error internal aktivasi ke tmp/aktivasi-error.log tanpa membocorkan secret/password.
 */
function aktivasi_catat_log_error(string $pesan): void
{
    $dir = __DIR__ . '/../tmp';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $bersih = preg_replace('/(SB-Mid-[a-zA-Z0-9_\-]+|Mid-server-[a-zA-Z0-9_\-]+|Mid-client-[a-zA-Z0-9_\-]+|password\s*[:=]\s*\S+)/i', '***REDACTED***', $pesan);
    $baris = '[' . date('Y-m-d H:i:s') . ' WIB] ' . $bersih . "\n";
    @file_put_contents($dir . '/aktivasi-error.log', $baris, FILE_APPEND | LOCK_EX);
}

/**
 * Mengirimkan respons JSON bersih setelah membuang keluaran liar di output buffer.
 */
function aktivasi_json_exit(array $payload, int $statusCode = 200): void
{
    while (ob_get_level() > 0) {
        $liar = trim((string)ob_get_contents());
        if ($liar !== '') {
            aktivasi_catat_log_error('Keluaran liar tertangkap: ' . mb_substr($liar, 0, 500));
        }
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    require_once __DIR__ . '/../includes/bootstrap.php';

    // Simulasi uji khusus lingkungan debug (tidak aktif bila APP_DEBUG=false)
    if (!empty($_POST['__simulasi_galat']) && !empty($config['APP_DEBUG'])) {
        if ($_POST['__simulasi_galat'] === 'warning') {
            trigger_error('Simulasi PHP warning pada endpoint aktivasi', E_USER_WARNING);
        } elseif ($_POST['__simulasi_galat'] === 'exception') {
            throw new \RuntimeException('Simulasi exception pada endpoint aktivasi');
        }
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        aktivasi_json_exit(['ok' => false, 'kode' => 'method_not_allowed', 'pesan' => 'Metode permintaan tidak diizinkan.'], 405);
    }

    if (!is_logged_in()) {
        aktivasi_json_exit(['ok' => false, 'kode' => 'sesi', 'pesan' => 'Sesi berakhir, muat ulang halaman.'], 401);
    }

    $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!csrf_token_valid($token)) {
        aktivasi_json_exit(['ok' => false, 'kode' => 'csrf', 'pesan' => 'Sesi berakhir, muat ulang halaman.'], 419);
    }

    $pdo    = get_db();
    $userId = (int)current_user_id();
    $peran  = current_role();
    $aksi   = trim($_POST['aksi'] ?? '');

    if ($aksi === 'ajukan_aktivasi') {
        if ($peran !== 'pelanggan') {
            aktivasi_json_exit(['ok' => false, 'kode' => 'bukan_pemilik', 'pesan' => 'Aksi ini hanya tersedia untuk Pelanggan.'], 403);
        }
        $idReservasi = (int)($_POST['id_reservasi'] ?? 0);
        $alasanKode  = trim($_POST['alasan_kode'] ?? '');
        $alasanTeks  = $_POST['alasan_teks'] ?? null;

        if ($idReservasi <= 0) {
            aktivasi_json_exit(['ok' => false, 'kode' => 'alasan_tidak_valid', 'pesan' => 'ID reservasi tidak valid.'], 422);
        }

        $res = ajukan_aktivasi($idReservasi, $userId, $alasanKode, $alasanTeks, $pdo);
        $kode = $res['kode'] ?? ($res['ok'] ? 'ok' : 'tidak_berlaku');
        $httpCode = 200;
        if (!$res['ok']) {
            if ($kode === 'bukan_pemilik') {
                $httpCode = 403;
            } elseif ($kode === 'tanggal_penuh' || $kode === 'sudah_ada_permintaan') {
                $httpCode = 409;
            } else {
                $httpCode = 422;
            }
        }
        aktivasi_json_exit($res, $httpCode);
    } elseif ($aksi === 'batalkan_aktivasi') {
        if ($peran !== 'pelanggan') {
            aktivasi_json_exit(['ok' => false, 'kode' => 'bukan_pemilik', 'pesan' => 'Aksi ini hanya tersedia untuk Pelanggan.'], 403);
        }
        $idPermintaan = (int)($_POST['id_permintaan'] ?? 0);
        if ($idPermintaan <= 0) {
            aktivasi_json_exit(['ok' => false, 'kode' => 'alasan_tidak_valid', 'pesan' => 'ID permintaan tidak valid.'], 422);
        }

        $res = batalkan_aktivasi($idPermintaan, $userId, $pdo);
        aktivasi_json_exit($res, $res['ok'] ? 200 : 422);
    } elseif ($aksi === 'setujui_aktivasi') {
        if ($peran !== 'pengelola') {
            aktivasi_json_exit(['ok' => false, 'kode' => 'bukan_pemilik', 'pesan' => 'Aksi ini hanya tersedia untuk Pengelola.'], 403);
        }
        $idPermintaan = (int)($_POST['id_permintaan'] ?? 0);
        $catatan      = $_POST['catatan_keputusan'] ?? null;

        if ($idPermintaan <= 0) {
            aktivasi_json_exit(['ok' => false, 'kode' => 'alasan_tidak_valid', 'pesan' => 'ID permintaan tidak valid.'], 422);
        }

        $res = setujui_aktivasi($idPermintaan, $userId, $catatan, $pdo);
        aktivasi_json_exit($res, $res['ok'] ? 200 : 422);
    } elseif ($aksi === 'tolak_aktivasi') {
        if ($peran !== 'pengelola') {
            aktivasi_json_exit(['ok' => false, 'kode' => 'bukan_pemilik', 'pesan' => 'Aksi ini hanya tersedia untuk Pengelola.'], 403);
        }
        $idPermintaan = (int)($_POST['id_permintaan'] ?? 0);
        $catatan      = $_POST['catatan_keputusan'] ?? null;

        if ($idPermintaan <= 0) {
            aktivasi_json_exit(['ok' => false, 'kode' => 'alasan_tidak_valid', 'pesan' => 'ID permintaan tidak valid.'], 422);
        }

        $res = tolak_aktivasi($idPermintaan, $userId, $catatan, $pdo);
        aktivasi_json_exit($res, $res['ok'] ? 200 : 422);
    } else {
        aktivasi_json_exit(['ok' => false, 'kode' => 'alasan_tidak_valid', 'pesan' => 'Aksi tidak dikenali.'], 400);
    }
} catch (\Throwable $e) {
    aktivasi_catat_log_error(get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
    aktivasi_json_exit([
        'ok'    => false,
        'kode'  => 'server_error',
        'pesan' => 'Terjadi kesalahan pada server. Silakan coba lagi atau hubungi Pengelola.'
    ], 500);
}
