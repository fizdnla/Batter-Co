<?php
// api/keranjang/update.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

setApiHeaders('POST, PUT, OPTIONS');

if (!in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT'], true)) {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

$user = requireRole('pelanggan');

$input = !empty($_POST) ? $_POST : getJsonInput();
$produkId = (int) ($input['produk_id'] ?? 0);
$qty = array_key_exists('qty', $input) && $input['qty'] !== null
    ? (int) $input['qty']
    : null;
$catatanKhusus = trim((string) ($input['catatan_khusus'] ?? ''));

if ($produkId <= 0) {
    sendJson(false, 'ID produk wajib diisi.', null, 400);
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

    // Jika qty <= 0, hapus item dari keranjang
    if ($qty === 0) {
        $stmtDel = $db->prepare("
            DELETE FROM detail_keranjang
            WHERE keranjang_id = :keranjang_id AND produk_id = :produk_id
        ");
        $stmtDel->execute([
            'keranjang_id' => $keranjangId,
            'produk_id'    => $produkId,
        ]);

        $db->prepare("UPDATE keranjang SET last_updated = NOW() WHERE id = :id")->execute(['id' => $keranjangId]);

        sendJson(true, 'Item dihapus dari keranjang.', [
            'produk_id' => $produkId,
            'qty'       => 0,
        ]);
    }

    // Validasi stok produk
    $stmtProduk = $db->prepare("
        SELECT nama_produk, stok_ready, tipe
        FROM produk
        WHERE id = :id AND deleted_at IS NULL
        LIMIT 1
    ");
    $stmtProduk->execute(['id' => $produkId]);
    $produk = $stmtProduk->fetch();

    if (!$produk) {
        sendJson(false, 'Produk tidak ditemukan.', null, 404);
    }

    if ($qty === null) {
        $stmtQty = $db->prepare("SELECT qty FROM detail_keranjang WHERE keranjang_id = :keranjang_id AND produk_id = :produk_id LIMIT 1");
        $stmtQty->execute(['keranjang_id' => $keranjangId, 'produk_id' => $produkId]);
        $existing = $stmtQty->fetch();
        if (!$existing) {
            sendJson(false, 'Item tidak ditemukan di keranjang.', null, 404);
        }
        $qty = (int) $existing['qty'];
    }

    if ($produk['tipe'] === 'ready_stock' && $qty > (int) $produk['stok_ready']) {
        sendJson(false, "Stok {$produk['nama_produk']} hanya tersisa {$produk['stok_ready']}.", null, 400);
    }

    $stmtUpd = $db->prepare("
        UPDATE detail_keranjang
        SET qty = :qty,
            catatan_khusus = :catatan_khusus
        WHERE keranjang_id = :keranjang_id AND produk_id = :produk_id
    ");
    $stmtUpd->execute([
        'qty'          => $qty,
        'catatan_khusus' => $catatanKhusus !== '' ? $catatanKhusus : null,
        'keranjang_id' => $keranjangId,
        'produk_id'    => $produkId,
    ]);

    $db->prepare("UPDATE keranjang SET last_updated = NOW() WHERE id = :id")->execute(['id' => $keranjangId]);

    sendJson(true, 'Jumlah item keranjang diperbarui.', [
        'produk_id' => $produkId,
        'qty'       => $qty,
    ]);
} catch (Throwable $e) {
    sendJson(false, 'Gagal memperbarui keranjang: ' . $e->getMessage(), null, 500);
}