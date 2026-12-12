<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/midtrans.php';
require_once __DIR__ . '/../../helpers/midtrans_payment_sync.php';

setApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

$notification = getJsonInput();
$orderId = trim((string) ($notification['order_id'] ?? ''));
$statusCode = trim((string) ($notification['status_code'] ?? ''));
$grossAmount = trim((string) ($notification['gross_amount'] ?? ''));
$signature = trim((string) ($notification['signature_key'] ?? ''));

if ($orderId === '' || $statusCode === '' || $grossAmount === '' || $signature === '') {
    sendJson(false, 'Data notifikasi Midtrans tidak lengkap.', null, 400);
}

try {
    $config = midtransConfig();
    $expectedSignature = hash(
        'sha512',
        $orderId . $statusCode . $grossAmount . $config['signature_key']
    );

    if (!hash_equals($expectedSignature, $signature)) {
        sendJson(false, 'Signature notifikasi tidak valid.', null, 401);
    }

    $transaction = midtransGetTransactionStatus($orderId);

    if (($transaction['order_id'] ?? '') !== $orderId) {
        sendJson(false, 'ID pesanan dari Midtrans tidak cocok.', null, 400);
    }

    $notifiedAmount = midtransAmountToInteger($grossAmount);
    $verifiedAmount = midtransAmountToInteger($transaction['gross_amount'] ?? null);
    if ($notifiedAmount === null || $verifiedAmount === null || $notifiedAmount !== $verifiedAmount) {
        sendJson(false, 'Jumlah transaksi dari Midtrans tidak valid.', null, 400);
    }

    $db = (new Database())->getConnection();
    midtransApplyVerifiedTransaction($db, $transaction);
    sendJson(true, 'Notifikasi pembayaran berhasil diproses.');
} catch (Throwable $e) {
    error_log('Midtrans notification error: ' . $e->getMessage());
    sendJson(false, 'Gagal memproses notifikasi pembayaran.', null, 500);
}
