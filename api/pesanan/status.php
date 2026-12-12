<?php
// api/pesanan/status.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';
require_once __DIR__ . '/../../helpers/midtrans.php';

setApiHeaders('POST, PUT, OPTIONS');

if (!in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT'], true)) {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

$user = requireLogin();

$input = !empty($_POST) ? $_POST : getJsonInput();
$pesananId = (int) ($input['pesanan_id'] ?? $input['id'] ?? 0);
$statusBaru = trim((string) ($input['status_pesanan'] ?? ''));
$alasanBatal = trim((string) ($input['alasan_batal'] ?? ''));

$validStatuses = ['menunggu_pembayaran', 'diproses', 'dikirim', 'selesai', 'dibatalkan'];

if ($pesananId <= 0 || !in_array($statusBaru, $validStatuses, true)) {
    sendJson(false, 'ID pesanan atau status pesanan tidak valid.', null, 400);
}

$db = (new Database())->getConnection();

try {
    $db->beginTransaction();

    $stmtOrder = $db->prepare("
        SELECT p.id, p.no_invoice, p.user_id, p.jenis_pesanan, p.status_pesanan,
               pb.status_bayar, pb.gateway_trx_id
        FROM pesanan p
        LEFT JOIN pembayaran pb ON pb.pesanan_id = p.id
        WHERE p.id = :id
        FOR UPDATE
    ");
    $stmtOrder->execute(['id' => $pesananId]);
    $order = $stmtOrder->fetch();

    if (!$order) {
        $db->rollBack();
        sendJson(false, 'Pesanan tidak ditemukan.', null, 404);
    }

    // Batasan hak akses pelanggan vs staf
    if ($user['role'] === 'pelanggan') {
        if ((int) $order['user_id'] !== (int) $user['id']) {
            $db->rollBack();
            sendJson(false, 'Akses ditolak untuk pesanan ini.', null, 403);
        }

        // Pembayaran dan pemrosesan pesanan online dikonfirmasi oleh staf.
        $bolehPelanggan = ($order['status_pesanan'] === 'menunggu_pembayaran')
            && $statusBaru === 'dibatalkan';

        if (!$bolehPelanggan) {
            $db->rollBack();
            sendJson(false, 'Anda tidak dapat mengubah status pesanan pada tahap ini.', null, 403);
        }
    } elseif ($user['role'] === 'karyawan' && $order['jenis_pesanan'] !== 'online') {
        $db->rollBack();
        sendJson(false, 'Kasir hanya dapat mengelola pesanan online dari halaman pesanan.', null, 403);
    }

    if (
        $statusBaru === 'diproses'
        && $order['jenis_pesanan'] === 'online'
        && $order['status_bayar'] !== 'settlement'
    ) {
        $db->rollBack();
        sendJson(false, 'Pesanan hanya dapat diproses setelah pembayaran dikonfirmasi Midtrans.', null, 409);
    }

    if (
        $statusBaru === 'dibatalkan'
        && $order['jenis_pesanan'] === 'online'
        && $order['status_bayar'] === 'settlement'
    ) {
        $db->rollBack();
        sendJson(false, 'Pesanan sudah dibayar. Pembatalan memerlukan proses refund terlebih dahulu.', null, 409);
    }

    if ($order['status_pesanan'] === $statusBaru) {
        $db->rollBack();
        sendJson(true, 'Status pesanan sudah sesuai.', ['status_pesanan' => $statusBaru]);
    }

    if ($order['status_pesanan'] === 'dibatalkan') {
        $db->rollBack();
        sendJson(false, 'Pesanan yang sudah dibatalkan tidak dapat diubah kembali.', null, 400);
    }

    if ($user['role'] !== 'pelanggan') {
        $allowedTransitions = [
            'menunggu_pembayaran' => ['diproses', 'dibatalkan'],
            'diproses' => ['dikirim', 'dibatalkan'],
            'dikirim' => ['selesai'],
        ];
        if (!in_array($statusBaru, $allowedTransitions[$order['status_pesanan']] ?? [], true)) {
            $db->rollBack();
            sendJson(false, 'Perubahan status tidak sesuai urutan proses pesanan.', null, 400);
        }
    }

    // Jika dibatalkan, kembalikan stok ready_stock dan catat log stok masuk
    if ($statusBaru === 'dibatalkan') {
        if (
            $order['jenis_pesanan'] === 'online'
            && $order['status_bayar'] === 'pending'
            && $order['gateway_trx_id'] === $order['no_invoice']
        ) {
            try {
                midtransCancelTransaction((string) $order['no_invoice']);
            } catch (Throwable $e) {
                $db->rollBack();
                error_log('Midtrans cancellation error: ' . $e->getMessage());
                $gatewayAuthError = strpos($e->getMessage(), 'Midtrans HTTP 401:') !== false;
                $message = $gatewayAuthError
                    ? 'Midtrans menolak Server Key. Periksa MIDTRANS_SERVER_KEY dan MIDTRANS_IS_PRODUCTION; pesanan dan stok tidak diubah.'
                    : 'Midtrans belum mengonfirmasi pembatalan. Pesanan dan stok tidak diubah; silakan coba lagi.';
                sendJson(false, $message, null, 502);
            }
        }

        if ($alasanBatal === '') {
            $alasanBatal = $user['role'] === 'pelanggan'
                ? 'Dibatalkan oleh pelanggan'
                : 'Dibatalkan oleh admin/kasir';
        }

        $stmtItems = $db->prepare("
            SELECT dp.produk_id, dp.qty, p.tipe
            FROM detail_pesanan dp
            INNER JOIN produk p ON p.id = dp.produk_id
            WHERE dp.pesanan_id = :pesanan_id
        ");
        $stmtItems->execute(['pesanan_id' => $pesananId]);
        $items = $stmtItems->fetchAll();

        $stmtRestoreStok = $db->prepare("
            UPDATE produk SET stok_ready = stok_ready + :qty, updated_at = NOW() WHERE id = :id
        ");

        $stmtLogStok = $db->prepare("
            INSERT INTO log_pergerakan_stok (produk_id, karyawan_id, tipe_pergerakan, qty, keterangan, tgl_log)
            VALUES (:produk_id, :karyawan_id, 'masuk', :qty, :keterangan, NOW())
        ");

        $karyawanId = in_array($user['role'], ['admin', 'karyawan'], true) ? $user['id'] : null;

        foreach ($items as $item) {
            if ($item['tipe'] === 'ready_stock') {
                $stmtRestoreStok->execute([
                    'qty' => (int) $item['qty'],
                    'id'  => (int) $item['produk_id'],
                ]);

                $stmtLogStok->execute([
                    'produk_id'   => (int) $item['produk_id'],
                    'karyawan_id' => $karyawanId,
                    'qty'         => (int) $item['qty'],
                    'keterangan'  => "Pembatalan Pesanan ({$order['no_invoice']})",
                ]);
            }
        }

        $paymentCancelCondition = $order['jenis_pesanan'] === 'online'
            ? "AND status_bayar = 'pending'"
            : '';
        $stmtBayarCancel = $db->prepare("
            UPDATE pembayaran
            SET status_bayar = 'cancel', updated_at = NOW()
            WHERE pesanan_id = :pesanan_id {$paymentCancelCondition}
        ");
        $stmtBayarCancel->execute(['pesanan_id' => $pesananId]);

        $stmtUpdOrder = $db->prepare("
            UPDATE pesanan
            SET status_pesanan = 'dibatalkan', alasan_batal = :alasan_batal, updated_at = NOW()
            WHERE id = :id
        ");
        $stmtUpdOrder->execute([
            'alasan_batal' => $alasanBatal,
            'id'           => $pesananId,
        ]);
    } else {
        $stmtUpdOrder = $db->prepare("
            UPDATE pesanan
            SET status_pesanan = :status_pesanan, updated_at = NOW()
            WHERE id = :id
        ");
        $stmtUpdOrder->execute([
            'status_pesanan' => $statusBaru,
            'id'             => $pesananId,
        ]);
    }

    $db->commit();

    sendJson(true, 'Status pesanan berhasil diperbarui.', [
        'pesanan_id'     => $pesananId,
        'no_invoice'     => $order['no_invoice'],
        'status_pesanan' => $statusBaru,
    ]);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Order status update error: ' . $e->getMessage());
    sendJson(false, 'Gagal memperbarui status pesanan.', null, 500);
}