<?php
// api/cx/wishlist.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

setApiHeaders('GET, POST, OPTIONS');

$user = requireRole('pelanggan');
$db = (new Database())->getConnection();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $stmt = $db->prepare("
            SELECT 
                w.id AS wishlist_id,
                w.produk_id,
                w.created_at,
                p.nama_produk,
                p.deskripsi,
                p.harga,
                p.stok_ready,
                p.tipe,
                p.gambar_url,
                k.nama_kategori
            FROM wishlist w
            INNER JOIN produk p ON p.id = w.produk_id
            INNER JOIN kategori_produk k ON k.id = p.kategori_id
            WHERE w.user_id = :user_id AND p.deleted_at IS NULL
            ORDER BY w.created_at DESC
        ");
        $stmt->execute(['user_id' => $user['id']]);
        $items = $stmt->fetchAll();

        sendJson(true, 'Daftar wishlist berhasil dimuat.', $items);
    } catch (Throwable $e) {
        sendJson(false, 'Gagal memuat wishlist: ' . $e->getMessage(), null, 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = !empty($_POST) ? $_POST : getJsonInput();
    $produkId = (int) ($input['produk_id'] ?? 0);

    if ($produkId <= 0) {
        sendJson(false, 'ID produk tidak valid.', null, 400);
    }

    try {
        $stmtCekProduk = $db->prepare("SELECT id FROM produk WHERE id = :id AND deleted_at IS NULL LIMIT 1");
        $stmtCekProduk->execute(['id' => $produkId]);
        if (!$stmtCekProduk->fetch()) {
            sendJson(false, 'Produk tidak ditemukan.', null, 404);
        }

        $stmtCek = $db->prepare("
            SELECT id FROM wishlist WHERE user_id = :user_id AND produk_id = :produk_id LIMIT 1
        ");
        $stmtCek->execute([
            'user_id'   => $user['id'],
            'produk_id' => $produkId,
        ]);
        $existing = $stmtCek->fetch();

        if ($existing) {
            $stmtDel = $db->prepare("DELETE FROM wishlist WHERE id = :id");
            $stmtDel->execute(['id' => $existing['id']]);

            sendJson(true, 'Produk dihapus dari wishlist.', [
                'produk_id'  => $produkId,
                'wishlisted' => false,
            ]);
        } else {
            $stmtIns = $db->prepare("
                INSERT INTO wishlist (user_id, produk_id, created_at)
                VALUES (:user_id, :produk_id, NOW())
            ");
            $stmtIns->execute([
                'user_id'   => $user['id'],
                'produk_id' => $produkId,
            ]);

            sendJson(true, 'Produk ditambahkan ke wishlist.', [
                'produk_id'  => $produkId,
                'wishlisted' => true,
            ], 201);
        }
    } catch (Throwable $e) {
        sendJson(false, 'Gagal memperbarui wishlist: ' . $e->getMessage(), null, 500);
    }
}

sendJson(false, 'Metode request tidak diizinkan.', null, 405);