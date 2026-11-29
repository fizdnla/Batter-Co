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

try {
    $db = (new Database())->getConnection();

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
            (SELECT COUNT(*) FROM ulasan u WHERE u.produk_id = p.id) AS total_ulasan
        FROM produk p
        INNER JOIN kategori_produk k ON k.id = p.kategori_id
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

    $sql .= " ORDER BY p.kategori_id ASC, p.id ASC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $produk = $stmt->fetchAll();

    sendJson(true, 'Daftar produk berhasil dimuat.', $produk);
} catch (Throwable $e) {
    sendJson(false, 'Gagal memuat daftar produk: ' . $e->getMessage(), null, 500);
}