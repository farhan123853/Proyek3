<?php
/**
 * Halaman pengujian penghapusan akun permanen.
 * Hanya tersedia untuk Admin pada environment development.
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/account_lifecycle.php';

require_role('admin', 'login.php');

global $config;
$appEnv = strtolower(trim((string)($config['APP_ENV'] ?? '')));
if (!in_array($appEnv, ['development', 'dev', 'local', 'testing'], true)) {
    http_response_code(403);
    die('Halaman pengujian penghapusan permanen dinonaktifkan pada environment ini.');
}

$pdo = get_db();
$currentAdminId = (int)current_user_id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $action = $_POST['action'] ?? '';
    if ($action === 'delete_account') {
        $targetId = (int)($_POST['target_id'] ?? 0);
        $result = permanently_delete_account($pdo, $targetId, $currentAdminId);
        flash_set($result['success'] ? 'success' : 'danger', $result['message']);
        redirect('dashboard/admin-test.php');
    }
}

$stmtUsers = $pdo->query(
    "SELECT
        u.id_pengguna,
        u.nama,
        u.email,
        u.kontak,
        u.peran,
        u.status_akun,
        u.dibuat_pada,
        COUNT(DISTINCT r.id_reservasi) AS jumlah_reservasi,
        COUNT(DISTINCT p.id_pembayaran) AS jumlah_pembayaran
     FROM pengguna u
     LEFT JOIN reservasi r ON r.id_pelanggan = u.id_pengguna
     LEFT JOIN pembayaran p ON p.id_reservasi = r.id_reservasi
     GROUP BY
        u.id_pengguna,
        u.nama,
        u.email,
        u.kontak,
        u.peran,
        u.status_akun,
        u.dibuat_pada
     ORDER BY u.id_pengguna ASC"
);
$usersList = $stmtUsers->fetchAll();

$pageTitle = 'Pengujian Hapus Akun Permanen';
$pageDesc = 'Halaman khusus pengembangan untuk menguji penghapusan akun.';
$bodyClass = 'page-villa';

require_once __DIR__ . '/../includes/layout/head.php';
?>

<main class="container mx-auto px-4"
      style="padding-top: calc(var(--header-h-scrolled) + 2rem); padding-bottom: 5rem; max-width: 1200px;">

  <div class="mb-6">
    <p class="text-xs uppercase tracking-widest font-semibold text-rose-700 mb-1">Development Only</p>
    <h1 class="text-2xl md:text-3xl font-serif text-stone-900 mb-2">Pengujian Hapus Akun Permanen</h1>
    <p class="text-sm text-stone-600 mb-0">
      Penghapusan hanya dapat dilakukan dari halaman ini dan tidak tersedia pada environment produksi.
    </p>
  </div>

  <div class="mb-6 p-4 bg-rose-50 border border-rose-300 rounded-xl text-sm text-rose-900">
    <strong class="block mb-1">Perhatian</strong>
    Penghapusan permanen akan menghapus akun, token verifikasi, reservasi milik akun, dan pembayaran yang terkait.
    Tindakan ini tidak dapat dibatalkan.
  </div>

  <div class="bg-white border border-stone-200 rounded-xl overflow-hidden shadow-sm">
    <div class="overflow-x-auto">
      <table class="w-full text-left text-xs border-collapse">
        <thead class="bg-stone-50 text-stone-700 font-semibold border-b border-stone-200">
          <tr>
            <th class="p-3">ID</th>
            <th class="p-3">Nama</th>
            <th class="p-3">Email</th>
            <th class="p-3">Peran</th>
            <th class="p-3">Status</th>
            <th class="p-3">Reservasi</th>
            <th class="p-3">Pembayaran</th>
            <th class="p-3 text-right">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-stone-100 text-stone-700">
          <?php foreach ($usersList as $user): ?>
            <?php
              $isProtected = (int)$user['id_pengguna'] === $currentAdminId
                  || $user['peran'] === 'admin';
            ?>
            <tr>
              <td class="p-3 font-mono"><?= (int)$user['id_pengguna'] ?></td>
              <td class="p-3 font-medium"><?= e($user['nama']) ?></td>
              <td class="p-3"><?= e($user['email']) ?></td>
              <td class="p-3"><?= e($user['peran']) ?></td>
              <td class="p-3"><?= e($user['status_akun']) ?></td>
              <td class="p-3"><?= (int)$user['jumlah_reservasi'] ?></td>
              <td class="p-3"><?= (int)$user['jumlah_pembayaran'] ?></td>
              <td class="p-3 text-right whitespace-nowrap">
                <?php if ($isProtected): ?>
                  <span class="text-[11px] text-stone-400 italic">Dilindungi</span>
                <?php else: ?>
                  <form method="POST"
                        action="dashboard/admin-test.php"
                        class="inline"
                        onsubmit="return confirm('HAPUS PERMANEN akun <?= e($user['nama']) ?> (<?= e($user['email']) ?>)? Reservasi dan pembayaran terkait akan ikut dihapus.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete_account">
                    <input type="hidden" name="target_id" value="<?= (int)$user['id_pengguna'] ?>">
                    <button type="submit"
                            class="btn btn-sm btn-danger text-[11px] py-1 px-2.5 rounded">
                      Hapus Permanen
                    </button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
  </div>
</main>

<?php require_once __DIR__ . '/../includes/layout/foot.php'; ?>
