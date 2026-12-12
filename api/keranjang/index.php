<?php
// api/keranjang/index.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

setApiHeaders('GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

$user = requireRole('pelanggan');

try {
    $db = (new Database())->getConnection();

    // Ambil atau buat keranjang jika belum ada
    $stmtCart = $db->prepare("SELECT id, last_updated FROM keranjang WHERE user_id = :user_id LIMIT 1");
    $stmtCart->execute(['user_id' => $user['id']]);
    $keranjang = $stmtCart->fetch();

    if (!$keranjang) {
        $stmtCreate = $db->prepare("INSERT INTO keranjang (user_id, last_updated) VALUES (:user_id, NOW())");
        $stmtCreate->execute(['user_id' => $user['id']]);
        $keranjangId = (int) $db->lastInsertId();
    } else {
        $keranjangId = (int) $keranjang['id'];
    }

    $stmtItems = $db->prepare("
        SELECT 
            dk.id AS detail_id,
            dk.produk_id,
            dk.qty,
            dk.catatan_khusus,
            p.nama_produk,
            p.harga,
            p.stok_ready,
            p.tipe,
            p.gambar_url,
            k.nama_kategori,
            (p.harga * dk.qty) AS subtotal
        FROM detail_keranjang dk
        INNER JOIN produk p ON p.id = dk.produk_id
        INNER JOIN kategori_produk k ON k.id = p.kategori_id
        WHERE dk.keranjang_id = :keranjang_id AND p.deleted_at IS NULL
        ORDER BY dk.id ASC
    ");
    $stmtItems->execute(['keranjang_id' => $keranjangId]);
    $items = $stmtItems->fetchAll();

    $totalQty = 0;
    $totalHarga = 0.0;

    foreach ($items as &$item) {
        $item['detail_id']  = (int) $item['detail_id'];
        $item['produk_id']  = (int) $item['produk_id'];
        $item['qty']        = (int) $item['qty'];
        $item['harga']      = (float) $item['harga'];
        $item['stok_ready'] = (int) $item['stok_ready'];
        $item['subtotal']   = (float) $item['subtotal'];
        $item['stok_cukup'] = $item['tipe'] === 'pre_order' || ($item['stok_ready'] >= $item['qty']);

        $totalQty += $item['qty'];
        $totalHarga += $item['subtotal'];
    }
    unset($item);

    sendJson(true, 'Keranjang belanja berhasil dimuat.', [
        'keranjang_id' => $keranjangId,
        'total_item'   => count($items),
        'total_qty'    => $totalQty,
        'total_harga'  => $totalHarga,
        'items'        => $items,
    ]);
} catch (Throwable $e) {
    sendJson(false, 'Gagal memuat keranjang: ' . $e->getMessage(), null, 500);
}