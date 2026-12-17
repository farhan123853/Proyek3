<?php
/**
 * Riwayat Reservasi Pelanggan — Villa Joglo Masayu
 * Kebutuhan: F-10, T-07, Tahap 8
 * Proteksi IDOR: Hanya menampilkan data reservasi milik pengguna yang sedang login.
 * Menampilkan kartu reservasi dengan alur konfirmasi -> bayar -> selesai,
 * integrasi Midtrans Snap JS (Sandbox), tombol cek status, dan riwayat pembayaran.
 */

require_once __DIR__ . '/includes/bootstrap.php';

// Wajib login sebagai pelanggan (atau staf jika melihat reservasi pribadi)
require_login('login.php');

$userId = current_user_id();
$pdo = get_db();

// Pemicu oportunistik pemeriksaan kedaluwarsa reservasi
pemicu_oportunistik_kedaluwarsa($pdo);

// Tangani Aksi POST Pelanggan: Pilih Bayar Tunai & Kembali Bayar Online
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['aksi'])) {
    csrf_verify();
    $aksi = trim($_POST['aksi'] ?? '');
    $idRes = (int)($_POST['id_reservasi'] ?? 0);

    if ($aksi === 'pilih_bayar_tunai') {
        $res = pelanggan_pilih_bayar_tunai($idRes, $userId);
        flash_set($res['ok'] ? 'success' : 'danger', $res['pesan']);
        redirect('reservasi-saya.php#card-rsv-' . $idRes);
    } elseif ($aksi === 'kembali_bayar_online') {
        $res = pelanggan_kembali_bayar_online($idRes, $userId);
        flash_set($res['ok'] ? 'success' : 'danger', $res['pesan']);
        redirect('reservasi-saya.php#card-rsv-' . $idRes);
    }
}

// F-10: Query dikunci dengan id_pelanggan = current_user_id()
$sql = "SELECT r.*, v.nama AS nama_villa, v.slug AS slug_villa, p.nama AS nama_pengelola
        FROM `reservasi` r
        JOIN `tipe_villa` v ON r.id_tipe = v.id_tipe
        LEFT JOIN `pengguna` p ON r.diproses_oleh = p.id_pengguna
        WHERE r.id_pelanggan = ?
        ORDER BY r.id_reservasi DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute([$userId]);
$reservasiList = $stmt->fetchAll();

// Cek apakah ada reservasi yang membutuhkan Snap JS (dikonfirmasi dan belum lunas)
$needSnapJs = false;
$reservasiDetailMap = [];

foreach ($reservasiList as $r) {
    $idRes = (int)$r['id_reservasi'];
    $bayarInfo = status_bayar_efektif($idRes);

    // Ambil riwayat percobaan pembayaran untuk reservasi ini
    $stmtHistory = $pdo->prepare("
        SELECT id_pembayaran, kode_transaksi, order_id, sumber, jumlah, status, metode_kelompok, metode_detail, snap_token, bank_atau_toko, kode_pembayaran, kedaluwarsa_pada, dibuat_pada, dibayar_pada
        FROM pembayaran
        WHERE id_reservasi = ?
        ORDER BY id_pembayaran DESC
    ");
    $stmtHistory->execute([$idRes]);
    $history = $stmtHistory->fetchAll();

    // Ambil riwayat permintaan aktivasi untuk reservasi ini
    $stmtAkt = $pdo->prepare("
        SELECT id_permintaan, alasan_kode, alasan_teks, status, diputuskan_oleh, catatan_keputusan, dibuat_pada, diputuskan_pada
        FROM permintaan_aktivasi
        WHERE id_reservasi = ?
        ORDER BY id_permintaan DESC
    ");
    $stmtAkt->execute([$idRes]);
    $aktivasiList = $stmtAkt->fetchAll();

    $reservasiDetailMap[$idRes] = [
        'bayarInfo'    => $bayarInfo,
        'history'      => $history,
        'aktivasiList' => $aktivasiList,
    ];

    if ($r['status'] === 'dikonfirmasi' && $bayarInfo['status'] !== 'lunas') {
        $needSnapJs = true;
    }
}

$pageTitle = t('my_bookings.title') . ' — Villa Joglo Masayu';
$pageDesc  = t('my_bookings.desc');
$bodyClass = 'page-villa';

require_once __DIR__ . '/includes/layout/head.php';
?>

<main class="container mx-auto px-4" style="padding-top: calc(var(--header-h-scrolled) + 2.5rem); padding-bottom: 5rem; max-width: 960px;">
  <div class="flex flex-col md:flex-row md:items-end justify-between mb-8 gap-4">
    <div>
      <p class="text-xs uppercase tracking-widest font-semibold text-amber-800 mb-1"><?= t('my_bookings.eyebrow') ?></p>
      <h1 class="text-3xl font-serif text-stone-900 mb-1"><?= t('my_bookings.title') ?></h1>
      <p class="text-sm text-stone-600 mb-0"><?= t('my_bookings.desc') ?></p>
    </div>
    <div>
      <a href="reservasi.php" class="btn btn-gold text-sm py-2 px-4 shadow-sm inline-flex items-center gap-1.5">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
        <span><?= t('booking.title') ?></span>
      </a>
    </div>
  </div>

  <?php if (empty($reservasiList)): ?>
    <div class="bg-white border border-stone-200 rounded-xl p-10 text-center shadow-sm">
      <div class="w-16 h-16 bg-amber-50 text-amber-700 rounded-full flex items-center justify-center mx-auto mb-4">
        <svg class="w-8 h-8" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
      </div>
      <h3 class="font-serif text-xl text-stone-800 mb-2"><?= t('my_bookings.empty') ?></h3>
      <p class="text-sm text-stone-600 max-w-md mx-auto mb-6"><?= t('booking.desc') ?></p>
      <a href="reservasi.php" class="btn btn-gold text-sm py-2 px-6"><?= t('villa.cta_booking') ?></a>
    </div>
  <?php else: ?>

    <div class="space-y-6">
      <?php foreach ($reservasiList as $r): ?>
        <?php
          $idRes = (int)$r['id_reservasi'];
          $detail = $reservasiDetailMap[$idRes];
          $bayarInfo = $detail['bayarInfo'];
          $history = $detail['history'];
          $statusBayar = $bayarInfo['status'];
          $pembayaranAktif = $bayarInfo['pembayaran'];

          // Hitung batas waktu bayar dari kolom batas_bayar_pada di database
          if (!empty($r['batas_bayar_pada'])) {
              $batasWaktuTs = strtotime($r['batas_bayar_pada']);
          } else {
              // Fallback untuk reservasi lama yang belum punya batas_bayar_pada
              $waktuDibuat = strtotime($r['dibuat_pada']);
              $batasWaktuTs = $waktuDibuat + (PEMBAYARAN_BATAS_JAM * 3600);
          }
          $isLewatBatas = (time() > $batasWaktuTs && $statusBayar !== 'lunas');
          $batasWaktuStr = date('d M Y, H:i', $batasWaktuTs) . ' WIB';
          $sisaDetikBayar = max(0, $batasWaktuTs - time());
          $rencanaBayar = $r['rencana_bayar'] ?? 'online';

          // Status label reservasi
          $resStatusLabel = format_status_reservasi($r['status']);
        ?>

        <div class="bg-white border border-stone-200 rounded-2xl p-5 md:p-6 shadow-sm hover:shadow-md transition-shadow duration-200" id="card-rsv-<?= $idRes ?>">
          <!-- Header Kartu -->
          <div class="flex flex-col sm:flex-row sm:items-center justify-between pb-4 border-b border-stone-100 gap-3">
            <div>
              <div class="flex items-center gap-2 mb-1 flex-wrap">
                <span class="text-xs font-mono font-bold px-2 py-0.5 bg-stone-100 text-stone-800 rounded">#RSV-<?= $idRes ?></span>
                <span class="text-xs text-stone-400">·</span>
                <span class="text-xs text-stone-500"><?= format_tanggal_id($r['dibuat_pada']) ?></span>
              </div>
              <h3 class="text-lg font-serif font-bold text-stone-900">
                <a href="villa.php?slug=<?= e($r['slug_villa']) ?>" class="hover:text-amber-800 transition-colors">
                  <?= e($r['nama_villa']) ?>
                </a>
              </h3>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
              <!-- Badge Status Reservasi -->
              <span class="badge-status status-<?= e($r['status']) ?> text-xs px-2.5 py-1 rounded-full font-semibold">
                <?= e($resStatusLabel) ?>
              </span>
              <!-- Badge Status Pembayaran -->
              <?php if ($r['status'] === 'dikonfirmasi'): ?>
                <?= render_badge_pembayaran($statusBayar, false) ?>
              <?php endif; ?>
            </div>
          </div>

          <!-- Rincian Periode & Tamu -->
          <div class="grid grid-cols-2 sm:grid-cols-3 gap-4 py-4 text-sm border-b border-stone-100">
            <div>
              <span class="text-xs text-stone-500 block mb-0.5"><?= t('my_bookings.dates') ?></span>
              <span class="font-medium text-stone-800"><?= format_tanggal_id($r['tanggal_checkin']) ?></span>
              <span class="text-xs text-stone-500 block"><?= t('common.to') ?> <?= format_tanggal_id($r['tanggal_checkout']) ?></span>
            </div>
            <div>
              <span class="text-xs text-stone-500 block mb-0.5"><?= t('booking.guests_label') ?></span>
              <span class="font-medium text-stone-800"><?= e($r['jumlah_tamu']) ?> <?= t('common.guests') ?></span>
            </div>
            <div class="col-span-2 sm:col-span-1">
              <span class="text-xs text-stone-500 block mb-0.5"><?= t('booking.total_estimation') ?></span>
              <span class="text-base font-bold text-amber-900"><?= format_rupiah($r['estimasi_total']) ?></span>
            </div>
          </div>

          <!-- Indikator 3 Langkah Alur Reservasi -->
          <div class="py-4 border-b border-stone-100">
            <div class="flex items-center justify-between max-w-md mx-auto text-xs font-semibold text-center">
              <!-- Langkah 1: Konfirmasi -->
              <div class="flex-1 flex flex-col items-center">
                <div class="w-7 h-7 rounded-full flex items-center justify-center mb-1.5 <?= ($r['status'] === 'menunggu') ? 'bg-amber-600 text-white ring-4 ring-amber-100' : 'bg-emerald-600 text-white' ?>">
                  <?php if ($r['status'] === 'menunggu'): ?>
                    <span>1</span>
                  <?php else: ?>
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                  <?php endif; ?>
                </div>
                <span class="<?= ($r['status'] === 'menunggu') ? 'text-amber-800 font-bold' : 'text-stone-700' ?>"><?= t('payment.step_1_confirm') ?></span>
              </div>

              <div class="w-10 sm:w-16 h-0.5 <?= ($r['status'] === 'dikonfirmasi') ? 'bg-emerald-500' : 'bg-stone-200' ?> mb-4"></div>

              <!-- Langkah 2: Bayar -->
              <?php
                $isResExpired = ($r['status'] === 'kedaluwarsa');
                $step2CircleClass = 'bg-stone-200 text-stone-500';
                $step2TextClass = 'text-stone-400';
                $step2Label = t('payment.step_2_pay');
                if ($statusBayar === 'lunas') {
                    $step2CircleClass = 'bg-emerald-600 text-white';
                    $step2TextClass = 'text-stone-700';
                } elseif ($isResExpired) {
                    $step2CircleClass = 'bg-rose-100 text-rose-700 border border-rose-300';
                    $step2TextClass = 'text-rose-700 font-semibold';
                    $step2Label = t('activation.step_2_expired');
                } elseif ($r['status'] === 'dikonfirmasi') {
                    $step2CircleClass = 'bg-amber-600 text-white ring-4 ring-amber-100';
                    $step2TextClass = 'text-amber-800 font-bold';
                }
              ?>
              <div class="flex-1 flex flex-col items-center">
                <div class="w-7 h-7 rounded-full flex items-center justify-center mb-1.5 <?= $step2CircleClass ?>">
                  <?php if ($statusBayar === 'lunas'): ?>
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                  <?php elseif ($isResExpired): ?>
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"/></svg>
                  <?php else: ?>
                    <span>2</span>
                  <?php endif; ?>
                </div>
                <span class="<?= $step2TextClass ?>"><?= e($step2Label) ?></span>
              </div>

              <div class="w-10 sm:w-16 h-0.5 <?= ($statusBayar === 'lunas') ? 'bg-emerald-500' : 'bg-stone-200' ?> mb-4"></div>

              <!-- Langkah 3: Selesai -->
              <div class="flex-1 flex flex-col items-center">
                <div class="w-7 h-7 rounded-full flex items-center justify-center mb-1.5 <?= ($statusBayar === 'lunas') ? 'bg-emerald-600 text-white ring-4 ring-emerald-100' : 'bg-stone-200 text-stone-500' ?>">
                  <span>3</span>
                </div>
                <span class="<?= ($statusBayar === 'lunas') ? 'text-emerald-800 font-bold' : 'text-stone-400' ?>"><?= t('payment.step_3_finish') ?></span>
              </div>
            </div>
          </div>

          <!-- Bagian Aksi Sesuai Kondisi -->
          <div class="pt-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <?php if ($r['status'] === 'menunggu'): ?>
              <!-- KONDISI 1: Menunggu Konfirmasi Pengelola -->
              <div class="text-xs text-stone-600 flex items-center gap-2">
                <svg class="w-4 h-4 text-amber-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <span>Menunggu konfirmasi ketersediaan oleh Pengelola Villa. Anda akan dapat melakukan pembayaran setelah reservasi disetujui.</span>
              </div>
              <div>
                <?php
                  $pesanWa = urlencode("Halo Pengelola Joglo Masayu, saya ingin menanyakan status reservasi #RSV-{$idRes} untuk {$r['nama_villa']}. Terima kasih.");
                ?>
                <a href="https://wa.me/6281234567890?text=<?= $pesanWa ?>" target="_blank" rel="noopener" class="btn btn-sm btn-ghost text-xs inline-flex items-center gap-1.5">
                  <?= t('my_bookings.btn_whatsapp') ?>
                </a>
              </div>

            <?php elseif ($r['status'] === 'dikonfirmasi'): ?>
              <!-- KONDISI 2: Reservasi Terkonfirmasi -->

              <?php if ($statusBayar === 'lunas'): ?>
                <!-- Sub-Kondisi 2A: Sudah LUNAS -->
                <div class="text-xs text-stone-600">
                  <div class="flex items-center gap-1.5 text-emerald-700 font-semibold mb-0.5">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                    <span><?= t('payment.badge_lunas') ?> (<?= format_metode_pembayaran($pembayaranAktif['metode_kelompok'] ?? 'tunai') ?>)</span>
                  </div>
                  <?php if (!empty($pembayaranAktif['kode_transaksi'])): ?>
                    <div class="text-[11px] font-mono text-stone-600 mb-0.5 flex items-center gap-1.5 flex-wrap">
                      <span><?= t('payment.tx_code_label') ?>: <strong><?= e(format_kode_transaksi($pembayaranAktif['kode_transaksi'])) ?></strong></span>
                      <button type="button" class="btn-copy-clipboard text-stone-500 hover:text-stone-800 p-0.5" data-copy="<?= e($pembayaranAktif['kode_transaksi']) ?>" data-toast="<?= t('payment.tx_code_copied_toast') ?>" title="<?= t('payment.btn_copy_tx_code') ?>">
                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                      </button>
                    </div>
                  <?php endif; ?>
                  <?php if (!empty($pembayaranAktif['kode_pembayaran'])): ?>
                    <div class="text-[11px] font-mono text-stone-500 mb-0.5">
                      <?= e(format_bank_atau_toko($pembayaranAktif['bank_atau_toko'] ?? null)) ?>: <?= e(samarkan_kode_pembayaran($pembayaranAktif['kode_pembayaran'])) ?>
                    </div>
                  <?php endif; ?>
                  <span><?= t('payment.contact_wa_change') ?>.</span>
                </div>
                <div class="flex items-center gap-2 flex-wrap">
                  <a href="struk-pembayaran.php?id=<?= $idRes ?>" target="_blank" rel="noopener" class="btn btn-sm btn-ghost border border-stone-300 text-xs inline-flex items-center gap-1.5 py-1.5 px-3 min-h-[38px]">
                    <svg class="w-4 h-4 text-stone-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                    <span><?= t('payment.btn_pay_proof') ?></span>
                  </a>
                  <?php
                    $pesanWaLunas = urlencode("Halo Pengelola Joglo Masayu, reservasi saya #RSV-{$idRes} untuk {$r['nama_villa']} sudah lunas. Saya ingin konfirmasi rincian kedatangan. Terima kasih.");
                  ?>
                  <a href="https://wa.me/6281234567890?text=<?= $pesanWaLunas ?>" target="_blank" rel="noopener" class="btn btn-sm btn-ghost text-xs inline-flex items-center gap-1.5 text-emerald-800 border-emerald-200 hover:bg-emerald-50 min-h-[38px]">
                    <svg class="w-4 h-4 text-emerald-600" fill="currentColor" viewBox="0 0 24 24"><path d="M12.031 6.172c-3.181 0-5.767 2.586-5.768 5.766-.001 1.298.38 2.27 1.019 3.287l-.582 2.128 2.182-.573c.978.58 1.911.928 3.145.929 3.178 0 5.767-2.587 5.768-5.766.001-3.187-2.575-5.77-5.764-5.771zm3.392 8.244c-.144.405-.837.774-1.17.824-.299.045-.677.063-1.092-.069-.252-.08-.575-.187-.988-.365-1.739-.751-2.874-2.502-2.961-2.617-.087-.116-.708-.94-.708-1.793s.448-1.273.607-1.446c.159-.173.346-.217.462-.217l.332.007c.106.005.249-.04.39.298.144.347.491 1.2.534 1.288.043.088.072.191.014.306-.058.115-.087.187-.173.289l-.26.302c-.087.087-.179.182-.077.357.101.174.451.744.969 1.205.666.594 1.229.778 1.403.865.174.087.275.072.376-.043.101-.116.433-.506.549-.68.116-.173.231-.145.39-.087s1.011.477 1.184.564.289.13.332.202c.043.073.043.419-.101.824z"/></svg>
                    <span><?= t('my_bookings.btn_whatsapp') ?></span>
                  </a>
                </div>

              <?php elseif ($statusBayar === 'menunggu'): ?>
                <!-- Sub-Kondisi 2B: Transaksi Menunggu -->
                <?php if (!empty($pembayaranAktif['kode_pembayaran'])): ?>
                  <!-- KARTU KODE PEMBAYARAN VIRTUAL ACCOUNT / MINIMARKET -->
                  <?php
                    $isMinimarket = (($pembayaranAktif['metode_kelompok'] ?? '') === 'minimarket');
                    $cardTitle = $isMinimarket ? (format_bank_atau_toko($pembayaranAktif['bank_atau_toko'] ?? null)) : t('payment.va_card_title');
                    $codeLabel = $isMinimarket ? t('payment.pay_code_label') : t('payment.va_code_label');
                  ?>
                  <div class="w-full bg-gradient-to-br from-amber-50/90 via-stone-50 to-amber-100/30 border-2 border-amber-300 rounded-xl p-4 my-2 text-stone-900 shadow-sm">
                    <div class="flex items-center justify-between pb-2.5 border-b border-amber-200/70 mb-3 flex-wrap gap-2">
                      <div class="flex items-center gap-2">
                        <span class="w-2.5 h-2.5 rounded-full bg-amber-600 animate-pulse"></span>
                        <span class="text-xs font-bold text-amber-950 uppercase tracking-wider"><?= e($cardTitle) ?></span>
                        <span class="px-2 py-0.5 rounded text-[11px] font-bold bg-amber-200/80 text-amber-950">
                          <?= e(format_bank_atau_toko($pembayaranAktif['bank_atau_toko'] ?? null)) ?>
                        </span>
                      </div>
                      <?php if (!empty($pembayaranAktif['kedaluwarsa_pada'])): ?>
                        <div class="text-[11px] text-amber-900 font-medium flex items-center gap-1.5">
                          <svg class="w-3.5 h-3.5 text-amber-700" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                          <span><?= t('payment.countdown_label') ?>:</span>
                          <span class="va-countdown font-mono font-bold text-rose-700" data-expiry="<?= e($pembayaranAktif['kedaluwarsa_pada']) ?>" data-expired-text="<?= t('payment.countdown_expired') ?>">--:--:--</span>
                        </div>
                      <?php endif; ?>
                    </div>

                    <!-- Kode Transaksi Unik (14 Digit Luhn) -->
                    <?php if (!empty($pembayaranAktif['kode_transaksi'])): ?>
                      <div class="mb-3 pb-2.5 border-b border-amber-200/60 flex items-center justify-between flex-wrap gap-2">
                        <div>
                          <div class="text-[11px] text-stone-500 font-medium"><?= t('payment.tx_code_label') ?>:</div>
                          <div class="font-mono text-sm md:text-base font-bold tracking-wider text-stone-900">
                            <?= e(format_kode_transaksi($pembayaranAktif['kode_transaksi'])) ?>
                          </div>
                        </div>
                        <button type="button" class="btn btn-sm btn-ghost border border-amber-300 bg-white/90 hover:bg-white text-xs py-1 px-2.5 inline-flex items-center gap-1.5 btn-copy-clipboard" data-copy="<?= e($pembayaranAktif['kode_transaksi']) ?>" data-toast="<?= t('payment.tx_code_copied_toast') ?>">
                          <svg class="w-3.5 h-3.5 text-amber-800" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                          <span><?= t('payment.btn_copy_tx_code') ?></span>
                        </button>
                      </div>
                    <?php endif; ?>

                    <!-- Kode Bayar / Nomor VA Terpisah -->
                    <div class="mb-3">
                      <div class="text-[11px] text-stone-600 mb-1 font-medium"><?= e($codeLabel) ?>:</div>
                      <div class="flex items-center gap-2 flex-wrap">
                        <div class="font-mono text-xl md:text-2xl font-bold tracking-wider text-stone-950 bg-white px-3.5 py-1.5 rounded-lg border border-amber-200 shadow-inner select-all">
                          <?= e(format_nomor_va($pembayaranAktif['kode_pembayaran'], $pembayaranAktif['bank_atau_toko'])) ?>
                        </div>
                        <button type="button" class="btn btn-sm btn-ghost border border-amber-300 bg-white hover:bg-amber-100/60 text-xs py-1.5 px-3 inline-flex items-center gap-1.5 btn-copy-clipboard" data-copy="<?= e(str_replace(' ', '', $pembayaranAktif['kode_pembayaran'])) ?>" data-toast="<?= $isMinimarket ? (get_active_lang() === 'en' ? 'Payment code copied!' : 'Kode pembayaran disalin!') : t('payment.va_copied_toast') ?>">
                          <svg class="w-3.5 h-3.5 text-amber-800" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                          <span><?= $isMinimarket ? (get_active_lang() === 'en' ? 'Copy Code' : 'Salin Kode') : t('payment.btn_copy_va') ?></span>
                        </button>
                      </div>
                    </div>

                    <div class="flex items-center justify-between text-xs py-2 px-3 bg-white/80 rounded-lg border border-amber-100 mb-3 flex-wrap gap-2">
                      <div>
                        <span class="text-stone-500"><?= t('payment.total_amount') ?>:</span>
                        <span class="font-bold text-stone-900 ml-1 font-mono text-sm"><?= format_rupiah($pembayaranAktif['jumlah']) ?></span>
                        <span class="text-[11px] text-stone-400 ml-2">No. Resi: <span class="font-mono"><?= e($pembayaranAktif['order_id']) ?></span></span>
                      </div>
                      <button type="button" class="text-xs text-amber-900 hover:text-amber-700 font-semibold underline inline-flex items-center gap-1 btn-copy-clipboard" data-copy="<?= (int)$pembayaranAktif['jumlah'] ?>" data-toast="<?= t('payment.amount_copied_toast') ?>">
                        <?= t('payment.btn_copy_amount') ?>
                      </button>
                    </div>

                    <!-- Panduan 3 Langkah Transfer -->
                    <?php
                      $steps = ambil_petunjuk_transfer($pembayaranAktif['bank_atau_toko'] ?? '', get_active_lang());
                    ?>
                    <div class="mt-3 pt-2.5 border-t border-amber-200/60">
                      <div class="text-[11px] font-bold uppercase tracking-wider text-stone-700 mb-1.5"><?= t('payment.how_to_pay') ?>:</div>
                      <ol class="space-y-1.5 text-xs text-stone-700">
                        <?php foreach ($steps as $sIdx => $stepText): ?>
                          <li class="flex items-start gap-2">
                            <span class="w-4 h-4 rounded-full bg-amber-200 text-amber-900 font-bold text-[10px] flex items-center justify-center shrink-0 mt-0.5"><?= $sIdx + 1 ?></span>
                            <span><?= e($stepText) ?></span>
                          </li>
                        <?php endforeach; ?>
                      </ol>
                    </div>

                    <!-- Tombol Aksi di Kartu VA / Minimarket -->
                    <div class="mt-4 pt-3 border-t border-amber-200/70 flex items-center gap-2 flex-wrap">
                      <button type="button" class="btn btn-sm btn-gold btn-check-status text-xs py-1.5 px-3" data-order-id="<?= e($pembayaranAktif['order_id']) ?>">
                        <?= t('payment.btn_check_status') ?>
                      </button>

                      <button type="button" class="btn btn-sm btn-ghost bg-white border border-stone-300 text-xs py-1.5 px-3 btn-ganti-metode text-stone-700 hover:bg-stone-50" data-id="<?= $idRes ?>">
                        <?= t('payment.btn_change_method') ?>
                      </button>

                      <?php
                        $bankFmt = format_bank_atau_toko($pembayaranAktif['bank_atau_toko']);
                        $kodeVa = $pembayaranAktif['kode_pembayaran'];
                        $nomFmt = format_rupiah($pembayaranAktif['jumlah']);
                        $batasStr = !empty($pembayaranAktif['kedaluwarsa_pada']) ? date('d/m/Y H:i', strtotime($pembayaranAktif['kedaluwarsa_pada'])) . ' WIB' : '-';
                        $trxPart = !empty($pembayaranAktif['kode_transaksi']) ? ', Kode Trx: ' . format_kode_transaksi($pembayaranAktif['kode_transaksi']) : '';
                        $pesanWaVa = urlencode(get_active_lang() === 'en' 
                          ? "Hello Joglo Masayu, I am confirming payment for reservation #RSV-{$idRes} ({$r['nama_villa']}){$trxPart}. Method: {$bankFmt}, Code: {$kodeVa}, Amount: {$nomFmt}, Deadline: {$batasStr}."
                          : "Halo Pengelola Joglo Masayu, saya konfirmasi pembayaran reservasi #RSV-{$idRes} ({$r['nama_villa']}){$trxPart}. Metode: {$bankFmt}, Kode: {$kodeVa}, Nominal: {$nomFmt}, Batas: {$batasStr}."
                        );
                      ?>
                      <a href="https://wa.me/6281234567890?text=<?= $pesanWaVa ?>" target="_blank" rel="noopener" class="btn btn-sm btn-ghost text-xs inline-flex items-center gap-1 text-emerald-800 border-emerald-200 hover:bg-emerald-50 py-1.5 px-2.5">
                        <svg class="w-3.5 h-3.5 text-emerald-600" fill="currentColor" viewBox="0 0 24 24"><path d="M12.031 6.172c-3.181 0-5.767 2.586-5.768 5.766-.001 1.298.38 2.27 1.019 3.287l-.582 2.128 2.182-.573c.978.58 1.911.928 3.145.929 3.178 0 5.767-2.587 5.768-5.766.001-3.187-2.575-5.77-5.764-5.771zm3.392 8.244c-.144.405-.837.774-1.17.824-.299.045-.677.063-1.092-.069-.252-.08-.575-.187-.988-.365-1.739-.751-2.874-2.502-2.961-2.617-.087-.116-.708-.94-.708-1.793s.448-1.273.607-1.446c.159-.173.346-.217.462-.217l.332.007c.106.005.249-.04.39.298.144.347.491 1.2.534 1.288.043.088.072.191.014.306-.058.115-.087.187-.173.289l-.26.302c-.087.087-.179.182-.077.357.101.174.451.744.969 1.205.666.594 1.229.778 1.403.865.174.087.275.072.376-.043.101-.116.433-.506.549-.68.116-.173.231-.145.39-.087s1.011.477 1.184.564.289.13.332.202c.043.073.043.419-.101.824z"/></svg>
                        <span>WhatsApp</span>
                      </a>
                    </div>
                  </div>
                <?php else: ?>
                  <!-- Belum ada kode pembayaran terdaftar (QRIS / E-wallet / Permintaan Baru) -->
                  <?php if (!empty($pembayaranAktif['kode_transaksi'])): ?>
                    <div class="w-full bg-amber-50/80 border border-amber-200 rounded-xl p-3.5 my-2 text-stone-900 shadow-xs">
                      <div class="flex items-center justify-between flex-wrap gap-2 mb-2">
                        <div>
                          <span class="text-xs text-stone-500"><?= t('payment.tx_code_label') ?>:</span>
                          <span class="font-mono font-bold text-sm text-stone-900 ml-1"><?= e(format_kode_transaksi($pembayaranAktif['kode_transaksi'])) ?></span>
                        </div>
                        <button type="button" class="btn btn-sm btn-ghost border border-amber-300 bg-white text-xs py-1 px-2.5 inline-flex items-center gap-1 btn-copy-clipboard" data-copy="<?= e($pembayaranAktif['kode_transaksi']) ?>" data-toast="<?= t('payment.tx_code_copied_toast') ?>">
                          <svg class="w-3.5 h-3.5 text-amber-800" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                          <span><?= t('payment.btn_copy_tx_code') ?></span>
                        </button>
                      </div>
                      <p class="text-xs text-amber-900 mb-0 flex items-center gap-1.5">
                        <svg class="w-4 h-4 text-amber-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z"/></svg>
                        <span><?= t('payment.qris_notice') ?></span>
                      </p>
                    </div>
                  <?php else: ?>
                    <div class="text-xs text-stone-600 mb-2">
                      <div class="text-amber-800 font-semibold mb-0.5">
                        <?= t('payment.no_va_notice') ?>
                      </div>
                      <span><?= t('payment.pay_cash_note') ?></span>
                    </div>
                  <?php endif; ?>

                  <div class="flex items-center gap-2 flex-wrap">
                    <?php if (!empty($pembayaranAktif['snap_token'])): ?>
                      <button type="button" class="btn btn-sm btn-gold btn-pay-snap text-xs py-1.5 px-3" data-id="<?= $idRes ?>" data-token="<?= e($pembayaranAktif['snap_token']) ?>">
                        <?= t('payment.btn_continue') ?>
                      </button>
                    <?php else: ?>
                      <button type="button" class="btn btn-sm btn-gold btn-pay-snap text-xs py-1.5 px-3" data-id="<?= $idRes ?>">
                        <?= t('payment.btn_pay_now') ?>
                      </button>
                    <?php endif; ?>

                    <button type="button" class="btn btn-sm btn-ghost btn-check-status text-xs py-1.5 px-3 border border-stone-300" data-order-id="<?= e($pembayaranAktif['order_id'] ?? '') ?>">
                      <?= t('payment.btn_check_status') ?>
                    </button>
                  </div>
                <?php endif; ?>

              <?php elseif ($statusBayar === 'gagal' || $statusBayar === 'kedaluwarsa'): ?>
                <!-- Sub-Kondisi 2C: Gagal atau Kedaluwarsa -->
                <div class="text-xs text-rose-700">
                  <span>Pembayaran sebelumnya <?= $statusBayar === 'gagal' ? 'gagal diproses' : 'telah kedaluwarsa' ?>. Silakan lakukan pembayaran ulang.</span>
                </div>
                <div>
                  <button type="button" class="btn btn-sm btn-gold btn-pay-snap text-xs py-1.5 px-3" data-id="<?= $idRes ?>">
                    <?= t('payment.btn_pay_again') ?>
                  </button>
                </div>

              <?php else: ?>
                <!-- Sub-Kondisi 2D: Belum Dibayar -->
                <?php
                  $startTs = !empty($r['dibuat_pada']) ? strtotime($r['dibuat_pada']) : ($batasWaktuTs - (PEMBAYARAN_BATAS_JAM * 3600));
                  $totalWindow = max(1, $batasWaktuTs - $startTs);
                  $elapsedWindow = max(0, time() - $startTs);
                  $progressPct = (int)min(100, max(0, round(($elapsedWindow / $totalWindow) * 100)));
                  $isUrgent = ($sisaDetikBayar <= 10800);
                  $barColorClass = ($isLewatBatas || $isUrgent) ? 'bg-rose-600' : 'bg-amber-600';
                  $initHours = floor($sisaDetikBayar / 3600);
                  $initMins = floor(($sisaDetikBayar % 3600) / 60);
                  $initSecs = $sisaDetikBayar % 60;
                  $initCountdownStr = $sisaDetikBayar > 0
                    ? sprintf('%02dj %02dm %02dd', $initHours, $initMins, $initSecs)
                    : t('payment.countdown_expired');
                ?>
                <div class="w-full space-y-3">
                  <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
                    <div class="text-xs text-stone-600 flex-1 space-y-2">
                      <div class="flex items-center justify-between flex-wrap gap-2">
                        <div class="text-stone-800 font-semibold flex items-center gap-1.5 flex-wrap">
                          <svg class="w-4 h-4 <?= $isUrgent ? 'text-rose-600' : 'text-amber-600' ?> shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                          <span><?= e(t('payment.time_remaining')) ?>:</span>
                          <span class="deadline-countdown font-mono font-bold <?= $isUrgent ? 'text-rose-700' : 'text-amber-900' ?>"
                                data-deadline-ts="<?= (int)$batasWaktuTs ?>"
                                data-server-now="<?= time() ?>"
                                data-expired-text="<?= e(t('payment.countdown_expired')) ?>"><?= e($initCountdownStr) ?></span>
                          <?php if ($isLewatBatas): ?>
                            <span class="inline-block text-rose-700 bg-rose-50 border border-rose-200 px-1.5 py-0.5 rounded text-[10px] font-bold"><?= e(t('payment.overdue_badge')) ?></span>
                          <?php endif; ?>
                        </div>
                        <span class="text-[11px] text-stone-500"><?= e(t('payment.expiry_notice', ['waktu' => $batasWaktuStr])) ?></span>
                      </div>

                      <!-- Progress Bar Waktu Berjalan -->
                      <div class="w-full bg-stone-200 rounded-full h-2 overflow-hidden" role="progressbar" aria-valuenow="<?= $progressPct ?>" aria-valuemin="0" aria-valuemax="100">
                        <div class="h-full <?= $barColorClass ?> rounded-full transition-all duration-500" style="width: <?= $progressPct ?>%"></div>
                      </div>

                      <?php if ($isUrgent): ?>
                        <div class="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-rose-800 text-xs flex items-start gap-2">
                          <svg class="w-4 h-4 text-rose-600 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                          <span><?= e(t('payment.urgent_expiry_warning', ['sisa' => t('payment.three_hours')])) ?></span>
                        </div>
                      <?php endif; ?>

                      <p class="text-[11px] text-stone-500 mb-0">
                        <?= e(t('payment.cash_plan_desc')) ?>
                      </p>
                    </div>

                    <div class="flex items-center gap-2 flex-wrap shrink-0">
                      <button type="button" class="btn btn-sm btn-gold btn-pay-snap text-xs py-2 px-4 shadow font-bold" data-id="<?= $idRes ?>">
                        <?= e(t('payment.btn_pay_now')) ?>
                      </button>

                      <?php if ($rencanaBayar === 'tunai'): ?>
                        <form method="POST" action="reservasi-saya.php" class="inline-block">
                          <?= csrf_field() ?>
                          <input type="hidden" name="aksi" value="kembali_bayar_online">
                          <input type="hidden" name="id_reservasi" value="<?= $idRes ?>">
                          <button type="submit" class="btn btn-sm btn-ghost bg-white border border-stone-300 text-stone-700 hover:bg-stone-50 text-xs py-2 px-3">
                            <?= e(t('payment.btn_switch_online')) ?>
                          </button>
                        </form>
                      <?php else: ?>
                        <form method="POST" action="reservasi-saya.php" class="inline-block">
                          <?= csrf_field() ?>
                          <input type="hidden" name="aksi" value="pilih_bayar_tunai">
                          <input type="hidden" name="id_reservasi" value="<?= $idRes ?>">
                          <button type="submit" class="btn btn-sm btn-ghost bg-white border border-stone-300 text-stone-700 hover:bg-stone-50 text-xs py-2 px-3">
                            <?= e(t('payment.btn_pay_cash')) ?>
                          </button>
                        </form>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
              <?php endif; ?>

            <?php elseif ($r['status'] === 'kedaluwarsa'): ?>
              <!-- KONDISI 3: Kedaluwarsa (menggunakan status_aktivasi() sebagai satu sumber kebenaran) -->
              <?php
                $waktuKedaluwarsaStr = !empty($r['kedaluwarsa_pada'])
                    ? date('d M Y, H:i', strtotime($r['kedaluwarsa_pada'])) . ' WIB'
                    : $batasWaktuStr;

                $stAkt = status_aktivasi($r, $userId, $pdo);
                $statusAktKode = $stAkt['status'];
                $slotMasihTersedia = $stAkt['tanggal_belum_lewat'] && $stAkt['tanggal_kosong'];

                $pesanWaExpired = urlencode(get_active_lang() === 'en'
                    ? "Hello Joglo Masayu, my reservation #RSV-{$idRes} ({$r['nama_villa']}) has expired. I would like to inquire about rebooking."
                    : "Halo Pengelola Joglo Masayu, reservasi saya #RSV-{$idRes} ({$r['nama_villa']}) telah kedaluwarsa. Saya ingin menanyakan pemesanan ulang. Terima kasih."
                );

                $aktivasiList = $detail['aktivasiList'] ?? [];
                $permDiajukan = $stAkt['permintaan_diajukan'];
                $permTerakhir = $aktivasiList[0] ?? null;
                $alasanLabelMap = [
                    'lupa'          => t('activation.reason_lupa'),
                    'kendala_bayar' => t('activation.reason_kendala_bayar'),
                    'menunggu_dana' => t('activation.reason_menunggu_dana'),
                    'lainnya'       => t('activation.reason_lainnya'),
                ];
              ?>
              <div class="w-full space-y-3">
                <div class="flex flex-col gap-3">
                  <div class="text-xs text-stone-600 space-y-2 w-full">
                    <div class="flex items-center gap-2 flex-wrap">
                      <span class="badge-status status-kedaluwarsa text-xs px-2.5 py-0.5 rounded-full font-semibold">
                        <?= e(t('my_bookings.status_kedaluwarsa')) ?>
                      </span>
                      <?php if ($stAkt['tanggal_belum_lewat']): ?>
                        <?php if ($slotMasihTersedia): ?>
                          <span class="inline-flex items-center gap-1 text-emerald-700 bg-emerald-50 border border-emerald-200 px-2.5 py-0.5 rounded-full text-[11px] font-semibold">
                            <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                            <span><?= e(t('my_bookings.slot_still_available')) ?></span>
                          </span>
                        <?php else: ?>
                          <span class="inline-flex items-center gap-1 text-stone-600 bg-stone-100 border border-stone-200 px-2.5 py-0.5 rounded-full text-[11px] font-medium">
                            <span><?= e(t('my_bookings.slot_not_available')) ?></span>
                          </span>
                        <?php endif; ?>
                      <?php endif; ?>
                    </div>
                    <p class="text-stone-600 mb-0 leading-relaxed">
                      <?php if ($statusAktKode === 'tanggal_lewat'): ?>
                        <?= e(t('activation.desc_date_passed')) ?>
                      <?php elseif ($statusAktKode === 'bukan_karena_bayar'): ?>
                        <?= e(t('activation.desc_not_processed_rebook')) ?>
                      <?php elseif ($statusAktKode === 'tanggal_penuh'): ?>
                        <?= e(t('activation.desc_date_booked')) ?>
                      <?php elseif ($statusAktKode === 'jatah_habis'): ?>
                        <?= e(t('activation.desc_quota_used')) ?>
                      <?php else: ?>
                        <?= e(t('my_bookings.expired_desc', ['waktu' => $waktuKedaluwarsaStr])) ?>
                      <?php endif; ?>
                    </p>
                  </div>

                  <div class="flex flex-wrap items-center gap-2.5 w-full">
                    <?php if ($statusAktKode === 'dapat_diajukan'): ?>
                      <button type="button"
                        class="btn btn-sm bg-blue-600 hover:bg-blue-700 text-white text-xs min-h-[44px] sm:min-h-0 py-2 sm:py-1.5 px-3.5 rounded-lg font-semibold inline-flex items-center gap-1.5 shadow-sm btn-open-aktivasi-modal"
                        data-id="<?= $idRes ?>"
                        data-id-tipe="<?= (int)$r['id_tipe'] ?>"
                        data-kode="#RSV-<?= $idRes ?>"
                        data-villa="<?= e($r['nama_villa']) ?>">
                        <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                        <span><?= e(t('activation.btn_request')) ?></span>
                      </button>
                      <a href="reservasi.php?id_tipe=<?= (int)$r['id_tipe'] ?>&checkin=<?= e($r['tanggal_checkin']) ?>&checkout=<?= e($r['tanggal_checkout']) ?>&tamu=<?= e($r['jumlah_tamu']) ?>" class="btn btn-sm btn-gold text-xs min-h-[44px] sm:min-h-0 py-2 sm:py-1.5 px-3.5 inline-flex items-center gap-1.5">
                        <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                        <span><?= e(t('my_bookings.rebook_same_date')) ?></span>
                      </a>
                    <?php elseif ($statusAktKode === 'tanggal_penuh'): ?>
                      <a href="reservasi.php?id_tipe=<?= (int)$r['id_tipe'] ?>" class="btn btn-sm btn-gold text-xs min-h-[44px] sm:min-h-0 py-2 sm:py-1.5 px-3.5 inline-flex items-center gap-1.5">
                        <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                        <span><?= e(t('activation.btn_choose_other_date')) ?></span>
                      </a>
                    <?php elseif ($statusAktKode === 'tanggal_lewat'): ?>
                      <a href="reservasi.php?id_tipe=<?= (int)$r['id_tipe'] ?>" class="btn btn-sm btn-gold text-xs min-h-[44px] sm:min-h-0 py-2 sm:py-1.5 px-3.5 inline-flex items-center gap-1.5">
                        <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                        <span><?= e(t('activation.btn_book_new_date')) ?></span>
                      </a>
                    <?php elseif (in_array($statusAktKode, ['jatah_habis', 'bukan_karena_bayar'], true)): ?>
                      <?php if ($slotMasihTersedia): ?>
                        <a href="reservasi.php?id_tipe=<?= (int)$r['id_tipe'] ?>&checkin=<?= e($r['tanggal_checkin']) ?>&checkout=<?= e($r['tanggal_checkout']) ?>&tamu=<?= e($r['jumlah_tamu']) ?>" class="btn btn-sm btn-gold text-xs min-h-[44px] sm:min-h-0 py-2 sm:py-1.5 px-3.5 inline-flex items-center gap-1.5">
                          <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                          <span><?= e(t('my_bookings.rebook_same_date')) ?></span>
                        </a>
                      <?php elseif ($stAkt['tanggal_belum_lewat']): ?>
                        <a href="reservasi.php?id_tipe=<?= (int)$r['id_tipe'] ?>" class="btn btn-sm btn-gold text-xs min-h-[44px] sm:min-h-0 py-2 sm:py-1.5 px-3.5 inline-flex items-center gap-1.5">
                          <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                          <span><?= e(t('activation.btn_choose_other_date')) ?></span>
                        </a>
                      <?php endif; ?>
                    <?php endif; ?>

                    <?php if ($statusAktKode !== 'sudah_ada_permintaan'): ?>
                      <a href="https://wa.me/6281234567890?text=<?= $pesanWaExpired ?>" target="_blank" rel="noopener" class="btn btn-sm btn-ghost text-xs min-h-[44px] sm:min-h-0 inline-flex items-center gap-1.5 text-emerald-800 border-emerald-200 hover:bg-emerald-50 py-2 sm:py-1.5 px-3.5">
                        <svg class="w-3.5 h-3.5 text-emerald-600 shrink-0" fill="currentColor" viewBox="0 0 24 24"><path d="M12.031 6.172c-3.181 0-5.767 2.586-5.768 5.766-.001 1.298.38 2.27 1.019 3.287l-.582 2.128 2.182-.573c.978.58 1.911.928 3.145.929 3.178 0 5.767-2.587 5.768-5.766.001-3.187-2.575-5.77-5.764-5.771zm3.392 8.244c-.144.405-.837.774-1.17.824-.299.045-.677.063-1.092-.069-.252-.08-.575-.187-.988-.365-1.739-.751-2.874-2.502-2.961-2.617-.087-.116-.708-.94-.708-1.793s.448-1.273.607-1.446c.159-.173.346-.217.462-.217l.332.007c.106.005.249-.04.39.298.144.347.491 1.2.534 1.288.043.088.072.191.014.306-.058.115-.087.187-.173.289l-.26.302c-.087.087-.179.182-.077.357.101.174.451.744.969 1.205.666.594 1.229.778 1.403.865.174.087.275.072.376-.043.101-.116.433-.506.549-.68.116-.173.231-.145.39-.087s1.011.477 1.184.564.289.13.332.202c.043.073.043.419-.101.824z"/></svg>
                        <span><?= e(t('my_bookings.btn_whatsapp')) ?></span>
                      </a>
                    <?php endif; ?>
                  </div>
                </div>

                <?php if ($permDiajukan): ?>
                  <?php
                    $responsJam = defined('RESPONS_AKTIVASI_JAM') ? (int)RESPONS_AKTIVASI_JAM : 24;
                    $tsBatasResp = min(
                        strtotime($permDiajukan['dibuat_pada']) + ($responsJam * 3600),
                        strtotime($r['tanggal_checkin'] . ' 14:00:00')
                    );
                    $alasanTampil = $alasanLabelMap[$permDiajukan['alasan_kode']] ?? $permDiajukan['alasan_kode'];
                  ?>
                  <div class="p-3.5 bg-amber-50 border border-amber-200 rounded-xl text-xs space-y-2">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                      <div class="font-semibold text-amber-900 flex items-center gap-1.5">
                        <svg class="w-4 h-4 text-amber-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        <span><?= e(t('activation.waiting_title')) ?></span>
                      </div>
                      <button type="button"
                        class="btn btn-sm btn-ghost text-rose-700 border border-rose-300 hover:bg-rose-50 text-xs min-h-[44px] sm:min-h-0 py-2 sm:py-1 px-3 self-start sm:self-auto btn-batalkan-aktivasi"
                        data-id-permintaan="<?= (int)$permDiajukan['id_permintaan'] ?>">
                        <?= e(t('activation.btn_cancel_request')) ?>
                      </button>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-1.5 text-stone-700">
                      <div><span class="text-stone-500"><?= e(t('activation.waiting_submitted_at')) ?>:</span> <?= e(date('d M Y, H:i', strtotime($permDiajukan['dibuat_pada']))) ?> WIB</div>
                      <div><span class="text-stone-500"><?= e(t('activation.waiting_deadline')) ?>:</span> <span class="font-semibold"><?= e(date('d M Y, H:i', $tsBatasResp)) ?> WIB</span></div>
                    </div>
                    <div class="text-stone-700">
                      <span class="text-stone-500"><?= e(t('activation.waiting_reason')) ?>:</span> <?= e($alasanTampil) ?>
                      <?php if ($permDiajukan['alasan_kode'] === 'lainnya' && !empty($permDiajukan['alasan_teks'])): ?>
                        <div class="mt-1 p-2 bg-white/80 border border-amber-200/70 rounded text-stone-700 italic">"<?= e($permDiajukan['alasan_teks']) ?>"</div>
                      <?php endif; ?>
                    </div>
                  </div>
                <?php elseif ($permTerakhir && $permTerakhir['status'] === 'ditolak'): ?>
                  <div class="p-3 bg-rose-50 border border-rose-200 rounded-xl text-xs flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div class="text-rose-900">
                      <span class="font-semibold"><?= e(t('activation.rejected_title')) ?>:</span>
                      <span><?= e($permTerakhir['catatan_keputusan'] ?: '-') ?></span>
                    </div>
                    <a href="reservasi.php?id_tipe=<?= (int)$r['id_tipe'] ?>" class="btn btn-sm btn-ghost border-rose-300 text-rose-800 hover:bg-rose-100 text-[11px] py-1 px-2.5 shrink-0 self-start sm:self-auto">
                      <?= e(t('activation.btn_choose_other_date')) ?>
                    </a>
                  </div>
                <?php elseif ($permTerakhir && $permTerakhir['status'] === 'kedaluwarsa'): ?>
                  <div class="p-2.5 bg-stone-50 border border-stone-200 rounded-lg text-[11px] text-stone-600">
                    <?= e(t('activation.expired_req_note')) ?>
                  </div>
                <?php endif; ?>
              </div>

            <?php else: ?>
              <!-- KONDISI 4: Ditolak, Dibatalkan, atau Kedaluwarsa (fallback) -->
              <div class="text-xs text-stone-500">
                <span><?= e(t('my_bookings.status_no_action', ['status' => $resStatusLabel])) ?></span>
              </div>
            <?php endif; ?>
          </div>

          <!-- Riwayat Percobaan Pembayaran (Collapsible) -->
          <?php if (!empty($history)): ?>
            <div class="mt-4 pt-3 border-t border-stone-100 text-xs">
              <details class="group cursor-pointer">
                <summary class="flex items-center justify-between text-stone-500 hover:text-stone-800 select-none">
                  <span class="font-semibold"><?= t('payment.attempt_history_title') ?> (<?= count($history) ?>)</span>
                  <span class="text-stone-400 group-open:rotate-180 transition-transform duration-200">▾</span>
                </summary>
                <div class="mt-3 overflow-x-auto">
                  <table class="w-full text-left text-xs border border-stone-200 rounded">
                    <thead class="bg-stone-50 text-stone-600 border-b border-stone-200">
                      <tr>
                        <th class="p-2"><?= t('payment.tx_code_label') ?></th>
                        <th class="p-2">Waktu</th>
                        <th class="p-2">Order ID</th>
                        <th class="p-2"><?= t('payment.bank_or_store') ?></th>
                        <th class="p-2"><?= t('payment.pay_code_label') ?></th>
                        <th class="p-2"><?= t('payment.expiry_time_label') ?></th>
                        <th class="p-2">Nominal</th>
                        <th class="p-2">Status</th>
                      </tr>
                    </thead>
                    <tbody class="divide-y divide-stone-100 text-stone-700">
                      <?php foreach ($history as $h): ?>
                        <tr>
                          <td class="p-2 font-mono whitespace-nowrap text-[11px]">
                            <?= !empty($h['kode_transaksi']) ? e(format_kode_transaksi($h['kode_transaksi'])) : '-' ?>
                          </td>
                          <td class="p-2 whitespace-nowrap"><?= date('d/m/Y H:i', strtotime($h['dibuat_pada'])) ?></td>
                          <td class="p-2 font-mono"><?= e($h['order_id']) ?></td>
                          <td class="p-2 font-medium"><?= e(format_bank_atau_toko($h['bank_atau_toko'] ?? null)) ?></td>
                          <td class="p-2 font-mono"><?= e(format_nomor_va($h['kode_pembayaran'] ?? null, $h['bank_atau_toko'] ?? null)) ?></td>
                          <td class="p-2 whitespace-nowrap text-stone-500"><?= !empty($h['kedaluwarsa_pada']) ? date('d/m/Y H:i', strtotime($h['kedaluwarsa_pada'])) : '-' ?></td>
                          <td class="p-2 font-semibold"><?= format_rupiah($h['jumlah']) ?></td>
                          <td class="p-2"><?= render_badge_pembayaran($h['status'], false) ?></td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              </details>
            </div>
          <?php endif; ?>

        </div>
      <?php endforeach; ?>
    </div>

  <?php endif; ?>
</main>

<?php if ($needSnapJs): ?>
  <?php
  $kunciStatus = midtrans_kunci_siap();
  if (!$kunciStatus['client_siap']):
    catat_midtrans_log('CONFIG_WARNING', 'reservasi-saya.php', 'Client Key belum dikonfigurasi: ' . $kunciStatus['client_alasan']);
  ?>
    <script>
    document.addEventListener('DOMContentLoaded', function() {
      if (typeof showToast === 'function') {
        showToast(<?= json_encode(t('payment.not_configured')) ?>, 'error');
      }
      document.querySelectorAll('.btn-pay-snap').forEach(function(btn) {
        btn.addEventListener('click', function(e) {
          e.preventDefault();
          if (typeof showToast === 'function') {
            showToast(<?= json_encode(t('payment.not_configured')) ?>, 'error');
          }
        });
      });
    });
    </script>
  <?php else: ?>
    <?php
    $snapJsUrl = (!empty($config['MIDTRANS_IS_PRODUCTION']))
        ? 'https://app.midtrans.com/snap/snap.js'
        : 'https://app.sandbox.midtrans.com/snap/snap.js';
    ?>
    <!-- Script Midtrans Snap (Sandbox / Production) sesuai dokumentasi resmi -->
    <script src="<?= $snapJsUrl ?>" data-client-key="<?= e($config['MIDTRANS_CLIENT_KEY'] ?? '') ?>"></script>

  <script>
  document.addEventListener('DOMContentLoaded', function() {
    // 1. Handler Klik Tombol Bayar (Snap)
    document.querySelectorAll('.btn-pay-snap').forEach(function(btn) {
      btn.addEventListener('click', function(e) {
        e.preventDefault();
        const idReservasi = btn.getAttribute('data-id');
        const existingToken = btn.getAttribute('data-token');

        const originalText = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="inline-flex items-center gap-1.5"><svg class="animate-spin w-3.5 h-3.5" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path></svg>Memuat...</span>';

        function launchSnap(token) {
          if (!window.snap) {
            if (typeof showToast === 'function') {
              showToast('Midtrans Snap JS belum siap. Silakan periksa koneksi internet.', 'error');
            }
            btn.disabled = false;
            btn.innerHTML = originalText;
            return;
          }

          window.snap.pay(token, {
            onSuccess: function(result) {
              if (typeof showToast === 'function') {
                showToast(window.MASAYU_LANG === 'en' ? 'Payment successful! Updating status...' : 'Pembayaran berhasil! Memperbarui status...', 'success');
              }
              // Konfirmasi ke server via cek-status-pembayaran
              fetch('api/cek-status-pembayaran.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'order_id=' + encodeURIComponent(result.order_id) + '&csrf_token=' + encodeURIComponent(window.MASAYU_AUTH ? window.MASAYU_AUTH.csrf : '')
              }).finally(function() {
                setTimeout(function() { window.location.reload(); }, 1200);
              });
            },
            onPending: function(result) {
              if (typeof showToast === 'function') {
                showToast(window.MASAYU_LANG === 'en' ? 'Payment pending. Please complete transaction.' : 'Pembayaran menunggu penyelesaian transaksi.', 'info');
              }
              fetch('api/cek-status-pembayaran.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'order_id=' + encodeURIComponent(result.order_id) + '&csrf_token=' + encodeURIComponent(window.MASAYU_AUTH ? window.MASAYU_AUTH.csrf : '')
              }).finally(function() {
                setTimeout(function() { window.location.reload(); }, 1200);
              });
            },
            onError: function(result) {
              if (typeof showToast === 'function') {
                showToast(window.MASAYU_LANG === 'en' ? 'Payment failed.' : 'Pembayaran gagal diproses.', 'error');
              }
              btn.disabled = false;
              btn.innerHTML = originalText;
            },
            onClose: function() {
              btn.disabled = false;
              btn.innerHTML = originalText;
            }
          });
        }

        // Jika token sudah ada di cache klien, pakai ulang
        if (existingToken) {
          launchSnap(existingToken);
          return;
        }

        // Minta snap token dari server
        const csrfToken = window.MASAYU_AUTH ? window.MASAYU_AUTH.csrf : '';
        fetch('api/buat-pembayaran.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: 'id_reservasi=' + encodeURIComponent(idReservasi) + '&csrf_token=' + encodeURIComponent(csrfToken)
        })
        .then(function(res) { return res.json(); })
        .then(function(data) {
          if (data && data.ok && data.token) {
            btn.setAttribute('data-token', data.token);
            launchSnap(data.token);
          } else {
            if (typeof showToast === 'function') {
              showToast((data && data.pesan) ? data.pesan : 'Gagal menghasilkan token pembayaran.', 'error');
            }
            btn.disabled = false;
            btn.innerHTML = originalText;
          }
        })
        .catch(function(err) {
          if (typeof showToast === 'function') {
            showToast('Terjadi kesalahan jaringan.', 'error');
          }
          btn.disabled = false;
          btn.innerHTML = originalText;
        });
      });
    });

    // 2. Handler Cek Status Pembayaran
    document.querySelectorAll('.btn-check-status').forEach(function(btn) {
      btn.addEventListener('click', function(e) {
        e.preventDefault();
        const orderId = btn.getAttribute('data-order-id');
        if (!orderId) return;

        const origHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="inline-flex items-center gap-1"><svg class="animate-spin w-3 h-3" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path></svg>...</span>';

        const csrfToken = window.MASAYU_AUTH ? window.MASAYU_AUTH.csrf : '';
        fetch('api/cek-status-pembayaran.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: 'order_id=' + encodeURIComponent(orderId) + '&csrf_token=' + encodeURIComponent(csrfToken)
        })
        .then(function(res) { return res.json(); })
        .then(function(data) {
          if (data && data.ok) {
            if (typeof showToast === 'function') {
              showToast(data.pesan || 'Status: ' + data.status, 'success');
            }
            setTimeout(function() { window.location.reload(); }, 800);
          } else {
            if (typeof showToast === 'function') {
              showToast((data && data.pesan) ? data.pesan : 'Gagal mengecek status', 'warning');
            }
            btn.disabled = false;
            btn.innerHTML = origHtml;
          }
        })
        .catch(function() {
          if (typeof showToast === 'function') {
            showToast('Kesalahan jaringan saat sinkronisasi status.', 'error');
          }
          btn.disabled = false;
          btn.innerHTML = origHtml;
        });
      });
    });

    // 3. Handler Ganti Bank / Metode Pembayaran
    document.querySelectorAll('.btn-ganti-metode').forEach(function(btn) {
      btn.addEventListener('click', function(e) {
        e.preventDefault();
        const idReservasi = btn.getAttribute('data-id');
        if (!idReservasi) return;

        const origHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="inline-flex items-center gap-1.5"><svg class="animate-spin w-3 h-3" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path></svg>Memuat...</span>';

        const csrfToken = window.MASAYU_AUTH ? window.MASAYU_AUTH.csrf : '';
        fetch('api/buat-pembayaran.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: 'id_reservasi=' + encodeURIComponent(idReservasi) + '&ganti_metode=1&csrf_token=' + encodeURIComponent(csrfToken)
        })
        .then(function(res) { return res.json(); })
        .then(function(data) {
          btn.disabled = false;
          btn.innerHTML = origHtml;
          if (data && data.ok && data.token) {
            if (window.snap) {
              window.snap.pay(data.token, {
                onSuccess: function() {
                  if (typeof showToast === 'function') showToast(window.MASAYU_LANG === 'en' ? 'Payment successful!' : 'Pembayaran berhasil!', 'success');
                  setTimeout(function() { window.location.reload(); }, 800);
                },
                onPending: function(result) {
                  fetch('api/cek-status-pembayaran.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: 'order_id=' + encodeURIComponent(result.order_id) + '&csrf_token=' + encodeURIComponent(csrfToken)
                  }).finally(function() {
                    setTimeout(function() { window.location.reload(); }, 600);
                  });
                },
                onError: function() {
                  if (typeof showToast === 'function') showToast(window.MASAYU_LANG === 'en' ? 'Payment failed.' : 'Pembayaran gagal.', 'error');
                }
              });
            } else {
              window.location.reload();
            }
          } else {
            if (typeof showToast === 'function') {
              showToast((data && data.pesan) ? data.pesan : 'Gagal mengganti metode pembayaran', 'error');
            }
          }
        })
        .catch(function() {
          btn.disabled = false;
          btn.innerHTML = origHtml;
          if (typeof showToast === 'function') showToast('Terjadi kesalahan jaringan.', 'error');
        });
      });
    });

    // 4. Handler Salin Clipboard (Nomor VA & Nominal)
    document.querySelectorAll('.btn-copy-clipboard').forEach(function(btn) {
      btn.addEventListener('click', function(e) {
        e.preventDefault();
        const text = this.getAttribute('data-copy');
        const toastMsg = this.getAttribute('data-toast') || 'Berhasil disalin!';
        if (!text) return;

        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(text).then(function() {
            if (typeof showToast === 'function') showToast(toastMsg, 'success');
          });
        } else {
          const temp = document.createElement('textarea');
          temp.value = text;
          document.body.appendChild(temp);
          temp.select();
          document.execCommand('copy');
          document.body.removeChild(temp);
          if (typeof showToast === 'function') showToast(toastMsg, 'success');
        }
      });
    });

  });
  </script>
  <?php endif; ?>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
  // 5. Timer Hitung Mundur Sisa Waktu Pembayaran (Countdown)
  var serverClockOffsetMs = 0;
  var firstDeadlineEl = document.querySelector('.deadline-countdown[data-server-now]');
  if (firstDeadlineEl) {
    var serverNowSec = parseInt(firstDeadlineEl.getAttribute('data-server-now'), 10);
    if (!isNaN(serverNowSec)) {
      serverClockOffsetMs = (serverNowSec * 1000) - Date.now();
    }
  }

  var deadlineReloadScheduled = false;

  function formatCountdown(diffMs) {
    var totalSecs = Math.max(0, Math.floor(diffMs / 1000));
    var hours = Math.floor(totalSecs / 3600);
    var mins = Math.floor((totalSecs % 3600) / 60);
    var secs = totalSecs % 60;
    return (hours < 10 ? '0' : '') + hours + 'j ' + (mins < 10 ? '0' : '') + mins + 'm ' + (secs < 10 ? '0' : '') + secs + 'd';
  }

  function updateCountdowns() {
    var now = Date.now() + serverClockOffsetMs;

    var vaElements = document.querySelectorAll('.va-countdown[data-expiry]');
    vaElements.forEach(function(el) {
      var expiryStr = el.getAttribute('data-expiry');
      if (!expiryStr) return;
      var expiryTime = new Date(expiryStr.replace(/-/g, '/')).getTime();
      var diff = expiryTime - Date.now();
      if (diff <= 0) {
        el.textContent = el.getAttribute('data-expired-text') || 'Kedaluwarsa';
        el.classList.add('text-rose-600', 'font-bold');
      } else {
        el.textContent = formatCountdown(diff);
      }
    });

    var deadlineElements = document.querySelectorAll('.deadline-countdown[data-deadline-ts]');
    deadlineElements.forEach(function(el) {
      var tsSec = parseInt(el.getAttribute('data-deadline-ts'), 10);
      if (isNaN(tsSec)) return;
      var diff = (tsSec * 1000) - now;
      if (diff <= 0) {
        el.textContent = el.getAttribute('data-expired-text') || 'Kedaluwarsa';
        el.classList.add('text-rose-600', 'font-bold');
        if (el.getAttribute('data-was-active') === '1' && !deadlineReloadScheduled) {
          deadlineReloadScheduled = true;
          setTimeout(function() { window.location.reload(); }, 1500);
        }
      } else {
        el.setAttribute('data-was-active', '1');
        el.textContent = formatCountdown(diff);
        if (diff <= 10800 * 1000) {
          el.classList.add('text-rose-700');
        }
      }
    });
  }

  updateCountdowns();
  setInterval(updateCountdowns, 1000);

  // Dialog Pengajuan Aktivasi Ulang (role="dialog", focus trap, Esc menutup)
  var modalAkt = document.getElementById('modal-aktivasi-ulang');
  var formAkt = document.getElementById('form-aktivasi-ulang');
  var aktIdResInput = document.getElementById('akt-id-reservasi');
  var aktSubInfo = document.getElementById('akt-sub-info');
  var aktTeksWrap = document.getElementById('akt-alasan-teks-wrap');
  var aktTeksArea = document.getElementById('akt-alasan-teks');
  var aktCounter = document.getElementById('akt-char-counter');
  var aktSubmitBtn = document.getElementById('akt-submit-btn');
  var aktPenuhBox = document.getElementById('akt-penuh-box');
  var aktPilihTglBtn = document.getElementById('akt-pilih-tgl-lain');
  var aktLastTrigger = null;

  function validateAktForm() {
    if (!formAkt) return false;
    var selected = formAkt.querySelector('input[name="alasan_kode"]:checked');
    if (!selected) {
      aktSubmitBtn.disabled = true;
      return false;
    }
    if (selected.value === 'lainnya') {
      aktTeksWrap.classList.remove('hidden');
      var val = aktTeksArea.value.trim();
      aktCounter.textContent = aktTeksArea.value.length + '/300';
      var ok = val.length >= 10 && val.length <= 300;
      aktSubmitBtn.disabled = !ok;
      return ok;
    } else {
      aktTeksWrap.classList.add('hidden');
      aktSubmitBtn.disabled = false;
      return true;
    }
  }

  function closeAktModal() {
    if (!modalAkt) return;
    modalAkt.classList.add('hidden');
    document.body.style.overflow = '';
    if (aktLastTrigger && typeof aktLastTrigger.focus === 'function') {
      aktLastTrigger.focus();
    }
  }

  if (modalAkt && formAkt) {
    document.querySelectorAll('.btn-open-aktivasi-modal').forEach(function(btn) {
      btn.addEventListener('click', function() {
        aktLastTrigger = this;
        aktIdResInput.value = this.getAttribute('data-id');
        aktSubInfo.textContent = this.getAttribute('data-kode') + ' — ' + this.getAttribute('data-villa');
        aktPilihTglBtn.href = 'reservasi.php?id_tipe=' + encodeURIComponent(this.getAttribute('data-id-tipe') || '');
        formAkt.reset();
        aktTeksWrap.classList.add('hidden');
        aktPenuhBox.classList.add('hidden');
        aktCounter.textContent = '0/300';
        aktSubmitBtn.disabled = true;
        modalAkt.classList.remove('hidden');
        document.body.style.overflow = 'hidden';
        var firstRadio = formAkt.querySelector('input[name="alasan_kode"]');
        if (firstRadio) firstRadio.focus();
      });
    });

    modalAkt.querySelectorAll('.close-modal-aktivasi').forEach(function(el) {
      el.addEventListener('click', closeAktModal);
    });

    modalAkt.addEventListener('click', function(e) {
      if (e.target === modalAkt) closeAktModal();
    });

    // Focus trap & Esc
    modalAkt.addEventListener('keydown', function(e) {
      if (e.key === 'Escape') {
        e.preventDefault();
        closeAktModal();
        return;
      }
      if (e.key === 'Tab') {
        var focusables = Array.from(modalAkt.querySelectorAll('button:not([disabled]), [href], input:not([disabled]), textarea:not([disabled])')).filter(function(el) {
          return el.offsetParent !== null;
        });
        if (!focusables.length) return;
        var first = focusables[0];
        var last = focusables[focusables.length - 1];
        if (e.shiftKey && document.activeElement === first) {
          e.preventDefault();
          last.focus();
        } else if (!e.shiftKey && document.activeElement === last) {
          e.preventDefault();
          first.focus();
        }
      }
    });

    formAkt.querySelectorAll('input[name="alasan_kode"]').forEach(function(radio) {
      radio.addEventListener('change', validateAktForm);
    });
    if (aktTeksArea) {
      aktTeksArea.addEventListener('input', validateAktForm);
    }

    var aktErrorMap = {
      sesi: <?= json_encode(t('activation.err_session')) ?>,
      csrf: <?= json_encode(t('activation.err_session')) ?>,
      server_error: <?= json_encode(t('activation.err_server')) ?>,
      sudah_lewat: <?= json_encode(t('activation.err_sudah_lewat')) ?>,
      bukan_karena_bayar: <?= json_encode(t('activation.err_bukan_karena_bayar')) ?>,
      jatah_habis: <?= json_encode(t('activation.err_jatah_habis')) ?>,
      sudah_ada_permintaan: <?= json_encode(t('activation.err_sudah_ada_permintaan')) ?>,
      tanggal_penuh: <?= json_encode(t('activation.err_tanggal_penuh')) ?>,
      alasan_tidak_valid: <?= json_encode(t('activation.err_alasan_tidak_valid')) ?>,
      bukan_pemilik: <?= json_encode(t('activation.err_bukan_pemilik')) ?>
    };

    function mapAktivasiError(kode, fallbackMsg) {
      if (kode && aktErrorMap[kode]) {
        return aktErrorMap[kode];
      }
      return fallbackMsg || <?= json_encode(t('activation.err_server')) ?>;
    }

    function parseJsonResponse(resp) {
      return resp.text().then(function(txt) {
        try {
          return { httpStatus: resp.status, data: JSON.parse(txt) };
        } catch (err) {
          return {
            httpStatus: resp.status,
            nonJson: true,
            data: { ok: false, kode: 'server_error', pesan: aktErrorMap.server_error + ' (non_json_' + resp.status + ')' }
          };
        }
      });
    }

    formAkt.addEventListener('submit', function(e) {
      e.preventDefault();
      if (!validateAktForm()) return;
      aktSubmitBtn.disabled = true;
      var fd = new FormData(formAkt);
      fetch('api/aktivasi-ulang.php', {
        method: 'POST',
        body: fd
      })
      .then(parseJsonResponse)
      .then(function(res) {
        var data = res.data || {};
        if (data.ok) {
          closeAktModal();
          if (typeof showToast === 'function') {
            showToast(data.pesan || 'Berhasil', data.mode === 'otomatis' ? 'success' : 'info');
          }
          setTimeout(function() { window.location.reload(); }, 900);
          return;
        }

        var kode = data.kode || (res.httpStatus >= 500 ? 'server_error' : '');
        if (kode === 'tanggal_penuh' || data.mode === 'penuh') {
          aktPenuhBox.classList.remove('hidden');
          if (typeof showToast === 'function') {
            showToast(mapAktivasiError('tanggal_penuh', data.pesan), 'warning');
          }
          aktSubmitBtn.focus();
        } else if (kode === 'csrf' || kode === 'sesi') {
          aktSubmitBtn.disabled = false;
          if (typeof showToast === 'function') {
            showToast(aktErrorMap.sesi, 'warning');
          }
          aktSubmitBtn.focus();
        } else if (kode === 'server_error' || res.httpStatus >= 500 || res.nonJson) {
          aktSubmitBtn.disabled = false;
          var srvMsg = aktErrorMap.server_error + ' [' + (kode || ('HTTP ' + res.httpStatus)) + ']';
          if (typeof showToast === 'function') {
            showToast(srvMsg, 'error');
          }
          aktSubmitBtn.focus();
        } else {
          aktSubmitBtn.disabled = false;
          if (typeof showToast === 'function') {
            showToast(mapAktivasiError(kode, data.pesan), 'error');
          }
          aktSubmitBtn.focus();
        }
      })
      .catch(function() {
        aktSubmitBtn.disabled = false;
        if (typeof showToast === 'function') {
          showToast(<?= json_encode(t('activation.err_network')) ?>, 'error');
        }
        aktSubmitBtn.focus();
      });
    });
  }

  // Batalkan permintaan aktivasi yang sedang diajukan
  document.querySelectorAll('.btn-batalkan-aktivasi').forEach(function(btn) {
    btn.addEventListener('click', function() {
      var idPerm = this.getAttribute('data-id-permintaan');
      var self = this;
      self.disabled = true;
      var fd = new FormData();
      fd.append('csrf_token', <?= json_encode(csrf_token()) ?>);
      fd.append('aksi', 'batalkan_aktivasi');
      fd.append('id_permintaan', idPerm);

      fetch('api/aktivasi-ulang.php', {
        method: 'POST',
        body: fd
      })
      .then(function(r) {
        return r.text().then(function(txt) {
          try {
            return { httpStatus: r.status, data: JSON.parse(txt) };
          } catch (e) {
            return { httpStatus: r.status, nonJson: true, data: { ok: false, kode: 'server_error' } };
          }
        });
      })
      .then(function(res) {
        var data = res.data || {};
        if (data.ok) {
          if (typeof showToast === 'function') showToast(data.pesan, 'info');
          setTimeout(function() { window.location.reload(); }, 700);
        } else {
          self.disabled = false;
          var msg = (data.kode === 'csrf' || data.kode === 'sesi')
            ? <?= json_encode(t('activation.err_session')) ?>
            : ((data.kode === 'server_error' || res.nonJson || res.httpStatus >= 500)
                ? <?= json_encode(t('activation.err_server')) ?> + ' [server_error]'
                : (data.pesan || <?= json_encode(t('activation.err_server')) ?>));
          if (typeof showToast === 'function') showToast(msg, 'error');
        }
      })
      .catch(function() {
        self.disabled = false;
        if (typeof showToast === 'function') showToast(<?= json_encode(t('activation.err_network')) ?>, 'error');
      });
    });
  });
});
</script>

<!-- Dialog Pengajuan Aktivasi Ulang -->
<div id="modal-aktivasi-ulang" class="fixed inset-0 z-50 hidden bg-stone-900/60 backdrop-blur-sm flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="modal-aktivasi-title">
  <div class="bg-white rounded-2xl shadow-xl border border-stone-200 w-full max-w-lg p-5 sm:p-6 max-h-[92vh] overflow-y-auto">
    <div class="flex items-start justify-between gap-3 pb-3 border-b border-stone-200 mb-4">
      <div>
        <h3 id="modal-aktivasi-title" class="font-serif text-lg font-bold text-stone-900 mb-0.5"><?= e(t('activation.dialog_title')) ?></h3>
        <p id="akt-sub-info" class="text-xs text-stone-500 mb-0"></p>
      </div>
      <button type="button" class="text-stone-400 hover:text-stone-700 text-xl font-bold p-1 leading-none close-modal-aktivasi" aria-label="<?= e(t('activation.btn_cancel')) ?>">&times;</button>
    </div>

    <form id="form-aktivasi-ulang">
      <?= csrf_field() ?>
      <input type="hidden" name="aksi" value="ajukan_aktivasi" />
      <input type="hidden" name="id_reservasi" id="akt-id-reservasi" value="" />

      <div class="p-3 bg-blue-50 border border-blue-200 rounded-xl text-xs text-blue-900 mb-4 leading-relaxed">
        <?= e(t('activation.dialog_desc')) ?>
      </div>

      <fieldset class="space-y-2.5 mb-4">
        <legend class="sr-only"><?= e(t('activation.dialog_title')) ?></legend>
        <?php
          $radioOpsi = [
              'lupa'          => t('activation.reason_lupa'),
              'kendala_bayar' => t('activation.reason_kendala_bayar'),
              'menunggu_dana' => t('activation.reason_menunggu_dana'),
              'lainnya'       => t('activation.reason_lainnya'),
          ];
          foreach ($radioOpsi as $val => $lbl):
        ?>
          <label class="flex items-start gap-2.5 p-2.5 rounded-xl border border-stone-200 hover:border-amber-400 hover:bg-amber-50/40 cursor-pointer text-xs text-stone-800 transition-colors">
            <input type="radio" name="alasan_kode" value="<?= e($val) ?>" class="mt-0.5 text-amber-700 focus:ring-amber-500" />
            <span><?= e($lbl) ?></span>
          </label>
        <?php endforeach; ?>
      </fieldset>

      <div id="akt-alasan-teks-wrap" class="hidden mb-4">
        <div class="flex items-center justify-between text-xs mb-1">
          <label for="akt-alasan-teks" class="font-semibold text-stone-700"><?= e(t('activation.other_label')) ?></label>
          <span id="akt-char-counter" class="text-stone-500 font-mono">0/300</span>
        </div>
        <textarea id="akt-alasan-teks" name="alasan_teks" rows="3" maxlength="300" placeholder="<?= e(t('activation.other_placeholder')) ?>" class="form-control w-full text-xs rounded-xl border-stone-300"></textarea>
      </div>

      <div id="akt-penuh-box" class="hidden mb-4 p-3 bg-rose-50 border border-rose-200 rounded-xl text-xs text-rose-900 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <span><?= e(t('activation.date_full_msg')) ?></span>
        <a id="akt-pilih-tgl-lain" href="reservasi.php" class="btn btn-sm btn-gold text-xs py-1 px-3 shrink-0"><?= e(t('activation.btn_choose_other_date')) ?></a>
      </div>

      <div class="flex items-center justify-end gap-2.5 pt-3 border-t border-stone-100">
        <button type="button" class="btn btn-sm btn-ghost text-xs py-2 px-4 close-modal-aktivasi"><?= e(t('activation.btn_cancel')) ?></button>
        <button type="submit" id="akt-submit-btn" disabled class="btn btn-sm bg-blue-600 hover:bg-blue-700 disabled:opacity-40 disabled:cursor-not-allowed text-white text-xs py-2 px-5 rounded-lg font-semibold">
          <?= e(t('activation.btn_submit')) ?>
        </button>
      </div>
    </form>
  </div>
</div>

<?php require_once __DIR__ . '/includes/layout/foot.php'; ?>
