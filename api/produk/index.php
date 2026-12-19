<?php
// api/produk/index.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';

setApiHeaders('GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

$kategoriId = isset($_GET['kategori_id']) && $_GET['kategori_id'] !== '' ? (int) $_GET['kategori_id'] : null;
$tipe = trim((string) ($_GET['tipe'] ?? ''));
$search = trim((string) ($_GET['search'] ?? ''));
$bestSellerOnly = ($_GET['best_seller'] ?? '') === '1';

try {
    $db = (new Database())->getConnection();
    $salesJoin = '';
    $salesSelect = '0';

    if ($bestSellerOnly) {
        $salesSelect = 'COALESCE(sales.total_terjual, 0)';
        $salesJoin = "
        INNER JOIN (
            SELECT
                p2.id AS produk_id,
                SUM(dp.qty) AS total_terjual
            FROM detail_pesanan dp
            INNER JOIN pesanan pe ON pe.id = dp.pesanan_id
            INNER JOIN pembayaran pb ON pb.pesanan_id = pe.id
            INNER JOIN produk p2 ON p2.id = dp.produk_id
            INNER JOIN kategori_produk k2 ON k2.id = p2.kategori_id
            WHERE pb.status_bayar = 'settlement'
              AND pe.status_pesanan <> 'dibatalkan'
              AND p2.deleted_at IS NULL
              AND k2.deleted_at IS NULL
            GROUP BY p2.id, p2.kategori_id
            HAVING SUM(dp.qty) > 0
            ORDER BY SUM(dp.qty) DESC, p2.kategori_id ASC, p2.id ASC
            LIMIT 5
        ) sales ON sales.produk_id = p.id
        ";
    }

    $sql = "
        SELECT 
            p.id,
            p.kategori_id,
            k.nama_kategori,
            p.nama_produk,
            p.deskripsi,
            p.harga,
            p.stok_ready,
            p.tipe,
            p.gambar_url,
            p.created_at,
            p.updated_at,
            COALESCE((SELECT ROUND(AVG(u.rating), 1) FROM ulasan u WHERE u.produk_id = p.id), 0) AS avg_rating,
            (SELECT COUNT(*) FROM ulasan u WHERE u.produk_id = p.id) AS total_ulasan,
            {$salesSelect} AS total_terjual
        FROM produk p
        INNER JOIN kategori_produk k ON k.id = p.kategori_id
        {$salesJoin}
        WHERE p.deleted_at IS NULL AND k.deleted_at IS NULL
    ";

    $params = [];

    if ($kategoriId !== null && $kategoriId > 0) {
        $sql .= " AND p.kategori_id = :kategori_id";
        $params['kategori_id'] = $kategoriId;
    }

    if (in_array($tipe, ['ready_stock', 'pre_order'], true)) {
        $sql .= " AND p.tipe = :tipe";
        $params['tipe'] = $tipe;
    }

    if ($search !== '') {
        $sql .= " AND (p.nama_produk LIKE :search1 OR p.deskripsi LIKE :search2)";
        $params['search1'] = "%{$search}%";
        $params['search2'] = "%{$search}%";
    }

    if ($bestSellerOnly) {
        $sql .= " ORDER BY sales.total_terjual DESC, p.kategori_id ASC, p.id ASC";
        $sql .= " LIMIT 5";
    } else {
        $sql .= " ORDER BY p.kategori_id ASC, p.id ASC";
    }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $produk = $stmt->fetchAll();

    sendJson(true, 'Daftar produk berhasil dimuat.', $produk);
} catch (Throwable $e) {
    sendJson(false, 'Gagal memuat daftar produk: ' . $e->getMessage(), null, 500);
}