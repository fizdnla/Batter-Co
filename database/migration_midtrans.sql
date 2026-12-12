ALTER TABLE `Pembayaran`
MODIFY `status_bayar` ENUM ('pending', 'settlement', 'expire', 'cancel', 'refund') NOT NULL DEFAULT 'pending';
