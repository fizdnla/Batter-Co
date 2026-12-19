<?php
// api/produk/detail.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';

setApiHeaders('GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

$id = (int) ($_GET['id'] ?? 0);
if ($id <= 0) {
    sendJson(false, 'ID produk tidak valid.', null, 400);
}

try {
    $db = (new Database())->getConnection();

    $stmt = $db->prepare("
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
        WHERE p.id = :id AND p.deleted_at IS NULL
        LIMIT 1
    ");
    $stmt->execute(['id' => $id]);
    $produk = $stmt->fetch();

    if (!$produk) {
        sendJson(false, 'Produk tidak ditemukan.', null, 404);
    }

    $produk['gambar_galeri'] = [];
    if ($produk['tipe'] === 'pre_order') {
        $stmtGambar = $db->prepare("
            SELECT id, gambar_url, urutan
            FROM produk_gambar
            WHERE produk_id = :produk_id
            ORDER BY urutan ASC, id ASC
        ");
        $stmtGambar->execute(['produk_id' => $id]);
        $produk['gambar_galeri'] = $stmtGambar->fetchAll();
    }

    $stmtUlasan = $db->prepare("
        SELECT 
            u.id,
            u.rating,
            u.komentar,
            u.created_at,
            usr.nama AS nama_pelanggan
        FROM ulasan u
        INNER JOIN users usr ON usr.id = u.user_id
        WHERE u.produk_id = :produk_id
        ORDER BY u.created_at DESC
    ");
    $stmtUlasan->execute(['produk_id' => $id]);
    $produk['ulasan'] = $stmtUlasan->fetchAll();

    sendJson(true, 'Detail produk berhasil dimuat.', $produk);
} catch (Throwable $e) {
    sendJson(false, 'Gagal memuat detail produk: ' . $e->getMessage(), null, 500);
}