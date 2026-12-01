<?php
/**
 * Endpoint API POST+CSRF: Aktivasi Ulang Reservasi Kedaluwarsa
 * Menangani aksi:
 * - Pelanggan: ajukan_aktivasi, batalkan_aktivasi
 * - Pengelola: setujui_aktivasi, tolak_aktivasi
 */

require_once __DIR__ . '/../includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'pesan' => 'Method not allowed'], 405);
}

require_login();
csrf_verify();

$pdo    = get_db();
$userId = current_user_id();
$peran  = current_user_role();
$aksi   = trim($_POST['aksi'] ?? '');

if ($aksi === 'ajukan_aktivasi') {
    require_role(['pelanggan']);
    $idReservasi = (int)($_POST['id_reservasi'] ?? 0);
    $alasanKode  = trim($_POST['alasan_kode'] ?? '');
    $alasanTeks  = $_POST['alasan_teks'] ?? null;

    if ($idReservasi <= 0) {
        json_response(['ok' => false, 'pesan' => 'ID reservasi tidak valid.'], 422);
    }

    $res = ajukan_aktivasi($idReservasi, $userId, $alasanKode, $alasanTeks, $pdo);
    $code = $res['ok'] ? 200 : (($res['mode'] ?? '') === 'penuh' ? 409 : 422);
    json_response($res, $code);
} elseif ($aksi === 'batalkan_aktivasi') {
    require_role(['pelanggan']);
    $idPermintaan = (int)($_POST['id_permintaan'] ?? 0);
    if ($idPermintaan <= 0) {
        json_response(['ok' => false, 'pesan' => 'ID permintaan tidak valid.'], 422);
    }

    $res = batalkan_aktivasi($idPermintaan, $userId, $pdo);
    json_response($res, $res['ok'] ? 200 : 422);
} elseif ($aksi === 'setujui_aktivasi') {
    require_role(['pengelola']);
    $idPermintaan = (int)($_POST['id_permintaan'] ?? 0);
    $catatan      = $_POST['catatan_keputusan'] ?? null;

    if ($idPermintaan <= 0) {
        json_response(['ok' => false, 'pesan' => 'ID permintaan tidak valid.'], 422);
    }

    $res = setujui_aktivasi($idPermintaan, $userId, $catatan, $pdo);
    json_response($res, $res['ok'] ? 200 : 422);
} elseif ($aksi === 'tolak_aktivasi') {
    require_role(['pengelola']);
    $idPermintaan = (int)($_POST['id_permintaan'] ?? 0);
    $catatan      = $_POST['catatan_keputusan'] ?? null;

    if ($idPermintaan <= 0) {
        json_response(['ok' => false, 'pesan' => 'ID permintaan tidak valid.'], 422);
    }

    $res = tolak_aktivasi($idPermintaan, $userId, $catatan, $pdo);
    json_response($res, $res['ok'] ? 200 : 422);
} else {
    json_response(['ok' => false, 'pesan' => 'Aksi tidak dikenali.'], 400);
}
