<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

$db = (new Database())->getConnection();

try {
    $columns = $db->query("SHOW COLUMNS FROM detail_keranjang LIKE 'catatan_khusus'");
    if (!$columns->fetch()) {
        $db->exec("ALTER TABLE detail_keranjang ADD COLUMN catatan_khusus TEXT NULL");
    }

    $paymentStatus = $db->query("SHOW COLUMNS FROM pembayaran LIKE 'status_bayar'")->fetch(PDO::FETCH_ASSOC);
    if ($paymentStatus && strpos((string) $paymentStatus['Type'], "'refund'") === false) {
        $db->exec("
            ALTER TABLE pembayaran
            MODIFY status_bayar ENUM ('pending', 'settlement', 'expire', 'cancel', 'refund')
            NOT NULL DEFAULT 'pending'
        ");
    }

    $orderColumns = [
        'nama_penerima' => "ALTER TABLE pesanan ADD COLUMN nama_penerima VARCHAR(255) NULL",
        'telp_penerima' => "ALTER TABLE pesanan ADD COLUMN telp_penerima VARCHAR(20) NULL",
        'metode_penerimaan' => "ALTER TABLE pesanan ADD COLUMN metode_penerimaan ENUM ('diantar', 'diambil') NOT NULL DEFAULT 'diantar'",
        'alamat_pengiriman' => "ALTER TABLE pesanan ADD COLUMN alamat_pengiriman TEXT NULL",
        'shift_id' => "ALTER TABLE pesanan ADD COLUMN shift_id INT NULL",
    ];
    $existingOrderColumns = $db->query("SHOW COLUMNS FROM pesanan")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($orderColumns as $column => $alterSql) {
        if (!in_array($column, $existingOrderColumns, true)) {
            $db->exec($alterSql);
        }
    }

    $db->exec("
        CREATE TABLE IF NOT EXISTS produk_gambar (
            id INT PRIMARY KEY AUTO_INCREMENT,
            produk_id INT NOT NULL,
            gambar_url VARCHAR(255) NOT NULL,
            urutan INT NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_produk_gambar_product_order (produk_id, urutan, id),
            CONSTRAINT fk_produk_gambar_produk
                FOREIGN KEY (produk_id) REFERENCES produk(id) ON DELETE CASCADE
        )
    ");
    $db->exec("
        INSERT INTO produk_gambar (produk_id, gambar_url, urutan)
        SELECT p.id, p.gambar_url, 0
        FROM produk p
        WHERE p.tipe = 'pre_order'
          AND p.gambar_url IS NOT NULL
          AND p.gambar_url <> ''
          AND p.gambar_url NOT IN (
              'assets/img/uploads/default-bakery.jpg',
              'assets/img/uploads/default-bakery.svg'
          )
          AND NOT EXISTS (
              SELECT 1
              FROM produk_gambar pg
              WHERE pg.produk_id = p.id
          )
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS kasir_shift (
            id INT PRIMARY KEY AUTO_INCREMENT,
            karyawan_id INT NOT NULL,
            dibuka_pada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            modal_awal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            ditutup_pada DATETIME NULL,
            kas_seharusnya DECIMAL(12,2) NULL,
            kas_dihitung DECIMAL(12,2) NULL,
            selisih_kas DECIMAL(12,2) NULL,
            catatan TEXT NULL,
            status_shift ENUM ('berjalan', 'ditutup') NOT NULL DEFAULT 'berjalan',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_kasir_shift_user_status (karyawan_id, status_shift),
            CONSTRAINT fk_kasir_shift_user FOREIGN KEY (karyawan_id) REFERENCES users(id)
        )
    ");

    $shiftForeignKey = $db->query("
        SELECT CONSTRAINT_NAME
        FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'pesanan'
          AND COLUMN_NAME = 'shift_id'
          AND REFERENCED_TABLE_NAME = 'kasir_shift'
        LIMIT 1
    ")->fetchColumn();
    if (!$shiftForeignKey) {
        $db->exec("
            ALTER TABLE pesanan
            ADD CONSTRAINT fk_pesanan_kasir_shift
            FOREIGN KEY (shift_id) REFERENCES kasir_shift(id)
        ");
    }

    echo "[BERHASIL] Migrasi keranjang, pembayaran, galeri produk, snapshot pesanan, dan shift kasir selesai.\n";
} catch (Throwable $e) {
    echo "[ERROR] Migrasi gagal: " . $e->getMessage() . "\n";
    exit(1);
}
