<?php

declare(strict_types=1);

function midtransApplyVerifiedTransaction(PDO $db, array $transaction): array
{
    $orderId = trim((string) ($transaction['order_id'] ?? ''));
    $verifiedAmount = midtransAmountToInteger($transaction['gross_amount'] ?? null);
    if ($orderId === '' || $verifiedAmount === null) {
        throw new RuntimeException('Data transaksi Midtrans tidak lengkap.');
    }

    $transactionStatus = strtolower((string) ($transaction['transaction_status'] ?? ''));
    $fraudStatus = strtolower((string) ($transaction['fraud_status'] ?? ''));
    $paymentStatus = match ($transactionStatus) {
        'settlement' => 'settlement',
        'capture' => $fraudStatus === 'accept' ? 'settlement' : 'pending',
        'expire' => 'expire',
        'cancel', 'deny', 'failure' => 'cancel',
        'refund', 'partial_refund' => 'refund',
        'pending', 'authorize' => 'pending',
        default => null,
    };
    if ($paymentStatus === null) {
        throw new RuntimeException('Status transaksi Midtrans tidak didukung.');
    }

    $db->beginTransaction();
    try {
        $stmtOrder = $db->prepare("
            SELECT p.id, p.no_invoice, p.total_harga, p.status_pesanan,
                   pb.status_bayar
            FROM pesanan p
            INNER JOIN pembayaran pb ON pb.pesanan_id = p.id
            WHERE p.no_invoice = :no_invoice AND p.jenis_pesanan = 'online'
            FOR UPDATE
        ");
        $stmtOrder->execute(['no_invoice' => $orderId]);
        $order = $stmtOrder->fetch();
        if (!$order) {
            throw new RuntimeException('Pesanan pembayaran tidak ditemukan.');
        }

        $expectedAmount = midtransAmountToInteger($order['total_harga']);
        if (
            ($transaction['order_id'] ?? '') !== $orderId
            || $expectedAmount === null
            || $expectedAmount !== $verifiedAmount
        ) {
            throw new RuntimeException('Jumlah transaksi tidak cocok dengan pesanan.');
        }

        $currentStatus = (string) $order['status_bayar'];
        if ($currentStatus !== 'pending' && $paymentStatus === 'pending') {
            $paymentStatus = $currentStatus;
        } elseif ($currentStatus === 'settlement' && in_array($paymentStatus, ['expire', 'cancel'], true)) {
            $paymentStatus = 'settlement';
        }

        $stmtPayment = $db->prepare("
            UPDATE pembayaran
            SET status_bayar = :status_bayar,
                payment_type = :payment_type,
                updated_at = NOW(),
                tgl_bayar = CASE WHEN :paid = 1 THEN COALESCE(tgl_bayar, NOW()) ELSE tgl_bayar END
            WHERE pesanan_id = :pesanan_id
        ");
        $stmtPayment->execute([
            'status_bayar' => $paymentStatus,
            'payment_type' => trim((string) ($transaction['payment_type'] ?? 'midtrans')) ?: 'midtrans',
            'paid' => $paymentStatus === 'settlement' ? 1 : 0,
            'pesanan_id' => $order['id'],
        ]);

        $restoredStock = false;
        if (
            in_array($paymentStatus, ['expire', 'cancel'], true)
            && $order['status_pesanan'] === 'menunggu_pembayaran'
            && $currentStatus === 'pending'
        ) {
            $stmtItems = $db->prepare("
                SELECT dp.produk_id, dp.qty
                FROM detail_pesanan dp
                INNER JOIN produk pr ON pr.id = dp.produk_id
                WHERE dp.pesanan_id = :pesanan_id AND pr.tipe = 'ready_stock'
            ");
            $stmtItems->execute(['pesanan_id' => $order['id']]);
            $items = $stmtItems->fetchAll();

            $stmtRestoreStock = $db->prepare("
                UPDATE produk SET stok_ready = stok_ready + :qty, updated_at = NOW()
                WHERE id = :produk_id
            ");
            $stmtStockLog = $db->prepare("
                INSERT INTO log_pergerakan_stok
                    (produk_id, karyawan_id, tipe_pergerakan, qty, keterangan, tgl_log)
                VALUES (:produk_id, NULL, 'masuk', :qty, :keterangan, NOW())
            ");
            foreach ($items as $item) {
                $stmtRestoreStock->execute([
                    'qty' => (int) $item['qty'],
                    'produk_id' => (int) $item['produk_id'],
                ]);
                $stmtStockLog->execute([
                    'produk_id' => (int) $item['produk_id'],
                    'qty' => (int) $item['qty'],
                    'keterangan' => "Pembayaran Midtrans tidak selesai ({$orderId})",
                ]);
            }

            $stmtCancelOrder = $db->prepare("
                UPDATE pesanan
                SET status_pesanan = 'dibatalkan',
                    alasan_batal = :alasan_batal,
                    updated_at = NOW()
                WHERE id = :id AND status_pesanan = 'menunggu_pembayaran'
            ");
            $stmtCancelOrder->execute([
                'alasan_batal' => 'Pembayaran Midtrans ' . $transactionStatus,
                'id' => $order['id'],
            ]);
            $restoredStock = true;
        }

        $db->commit();
        return [
            'order_id' => $orderId,
            'payment_status' => $paymentStatus,
            'restored_stock' => $restoredStock,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
