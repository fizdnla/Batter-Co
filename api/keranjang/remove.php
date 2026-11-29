<?php
// api/keranjang/remove.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

setApiHeaders('POST, DELETE, OPTIONS');

if (!in_array($_SERVER['REQUEST_METHOD'], ['POST', 'DELETE'], true)) {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

$user = requireRole('pelanggan');

$input = !empty($_POST) ? $_POST : getJsonInput();
$produkId = (int) ($input['produk_id'] ?? $_GET['produk_id'] ?? 0);

if ($produkId <= 0) {
    sendJson(false, 'ID produk tidak valid.', null, 400);
}

try {
    $db = (new Database())->getConnection();

    $stmtCart = $db->prepare("SELECT id FROM keranjang WHERE user_id = :user_id LIMIT 1");
    $stmtCart->execute(['user_id' => $user['id']]);
    $keranjang = $stmtCart->fetch();

    if (!$keranjang) {
        sendJson(false, 'Keranjang tidak ditemukan.', null, 404);
    }

    $keranjangId = (int) $keranjang['id'];

    $stmtDel = $db->prepare("
        DELETE FROM detail_keranjang
        WHERE keranjang_id = :keranjang_id AND produk_id = :produk_id
    ");
    $stmtDel->execute([
        'keranjang_id' => $keranjangId,
        'produk_id'    => $produkId,
    ]);

    if ($stmtDel->rowCount() === 0) {
        sendJson(false, 'Item tidak ditemukan di keranjang.', null, 404);
    }

    $db->prepare("UPDATE keranjang SET last_updated = NOW() WHERE id = :id")->execute(['id' => $keranjangId]);

    sendJson(true, 'Item berhasil dihapus dari keranjang.');
} catch (Throwable $e) {
    sendJson(false, 'Gagal menghapus item keranjang: ' . $e->getMessage(), null, 500);
}