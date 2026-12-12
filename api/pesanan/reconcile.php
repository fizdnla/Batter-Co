<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';
require_once __DIR__ . '/../../helpers/midtrans.php';
require_once __DIR__ . '/../../helpers/midtrans_payment_sync.php';

setApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

requireRole('admin');
set_time_limit(90);

try {
    $db = (new Database())->getConnection();
    $stmt = $db->query("
        SELECT p.no_invoice
        FROM pesanan p
        INNER JOIN pembayaran pb ON pb.pesanan_id = p.id
        WHERE p.jenis_pesanan = 'online'
          AND p.status_pesanan = 'menunggu_pembayaran'
          AND pb.status_bayar = 'pending'
          AND pb.gateway_trx_id = p.no_invoice
        ORDER BY p.tgl_pesanan ASC
        LIMIT 10
    ");
    $invoices = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $updated = 0;
    $unchanged = 0;
    $failed = [];

    foreach ($invoices as $invoice) {
        try {
            $transaction = midtransGetTransactionStatus((string) $invoice);
            $result = midtransApplyVerifiedTransaction($db, $transaction);
            if ($result['payment_status'] === 'pending') {
                $unchanged++;
            } else {
                $updated++;
            }
        } catch (Throwable $e) {
            error_log("Midtrans reconciliation error ({$invoice}): " . $e->getMessage());
            $failed[] = [
                'no_invoice' => $invoice,
                'message' => 'Status Midtrans gagal diperiksa.',
            ];
        }
    }

    sendJson(true, 'Rekonsiliasi pembayaran selesai.', [
        'checked' => count($invoices),
        'updated' => $updated,
        'still_pending' => $unchanged,
        'failed' => $failed,
        'limit_reached' => count($invoices) === 10,
    ]);
} catch (Throwable $e) {
    error_log('Midtrans reconciliation failed: ' . $e->getMessage());
    sendJson(false, 'Rekonsiliasi pembayaran gagal. Periksa log server.', null, 500);
}
