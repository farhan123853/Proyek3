<?php

/**
 * Operasi penghapusan akun yang hanya dipakai oleh halaman pengujian.
 */
function permanently_delete_account(PDO $pdo, int $targetId, int $protectedAdminId): array
{
    if ($targetId <= 0) {
        return ['success' => false, 'message' => 'Pengguna tidak valid.'];
    }

    if ($targetId === $protectedAdminId) {
        return ['success' => false, 'message' => 'Akun admin yang sedang login tidak dapat dihapus.'];
    }

    $stmt = $pdo->prepare(
        "SELECT id_pengguna, nama, email, peran
         FROM pengguna
         WHERE id_pengguna = ?
         LIMIT 1"
    );
    $stmt->execute([$targetId]);
    $target = $stmt->fetch();

    if (!$target) {
        return ['success' => false, 'message' => 'Akun sudah tidak ditemukan.'];
    }

    if ($target['peran'] === 'admin') {
        return ['success' => false, 'message' => 'Akun dengan peran admin dilindungi dari penghapusan permanen.'];
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            "SELECT id_reservasi
             FROM reservasi
             WHERE id_pelanggan = ?"
        );
        $stmt->execute([$targetId]);
        $reservationIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (!empty($reservationIds)) {
            $placeholders = implode(', ', array_fill(0, count($reservationIds), '?'));

            $stmt = $pdo->prepare("DELETE FROM pembayaran WHERE id_reservasi IN ({$placeholders})");
            $stmt->execute($reservationIds);

            $stmt = $pdo->prepare("DELETE FROM reservasi WHERE id_reservasi IN ({$placeholders})");
            $stmt->execute($reservationIds);
        }

        $stmt = $pdo->prepare("DELETE FROM email_verification_tokens WHERE id_pengguna = ?");
        $stmt->execute([$targetId]);

        $stmt = $pdo->prepare("DELETE FROM pengguna WHERE id_pengguna = ?");
        $stmt->execute([$targetId]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Akun tidak berhasil dihapus.');
        }

        $pdo->commit();

        return [
            'success' => true,
            'message' => "Akun {$target['nama']} ({$target['email']}) beserta {$targetId} dihapus permanen.",
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return [
            'success' => false,
            'message' => 'Penghapusan permanen gagal. Semua perubahan dibatalkan.',
        ];
    }
}
