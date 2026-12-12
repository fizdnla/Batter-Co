<?php
// api/keranjang/add.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

setApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

$user = requireRole('pelanggan');

$input = !empty($_POST) ? $_POST : getJsonInput();
$produkId = (int) ($input['produk_id'] ?? 0);
$qty = (int) ($input['qty'] ?? 1);
$catatanKhusus = trim((string) ($input['catatan_khusus'] ?? ''));

if ($produkId <= 0 || $qty <= 0) {
    sendJson(false, 'Produk dan jumlah valid wajib diisi.', null, 400);
}

$db = (new Database())->getConnection();

try {
    // Cek produk aktif
    $stmtProduk = $db->prepare("
        SELECT id, nama_produk, stok_ready, tipe
        FROM produk
        WHERE id = :id AND deleted_at IS NULL
        LIMIT 1
    ");
    $stmtProduk->execute(['id' => $produkId]);
    $produk = $stmtProduk->fetch();

    if (!$produk) {
        sendJson(false, 'Produk tidak ditemukan.', null, 404);
    }

    $db->beginTransaction();

    // Ambil atau buat keranjang
    $stmtCart = $db->prepare("SELECT id FROM keranjang WHERE user_id = :user_id LIMIT 1");
    $stmtCart->execute(['user_id' => $user['id']]);
    $keranjang = $stmtCart->fetch();

    if (!$keranjang) {
        $stmtCreate = $db->prepare("INSERT INTO keranjang (user_id, last_updated) VALUES (:user_id, NOW())");
        $stmtCreate->execute(['user_id' => $user['id']]);
        $keranjangId = (int) $db->lastInsertId();
    } else {
        $keranjangId = (int) $keranjang['id'];
    }

    // Cek apakah produk sudah ada di detail_keranjang
    $stmtCekItem = $db->prepare("
        SELECT id, qty FROM detail_keranjang
        WHERE keranjang_id = :keranjang_id AND produk_id = :produk_id
        LIMIT 1
    ");
    $stmtCekItem->execute([
        'keranjang_id' => $keranjangId,
        'produk_id'    => $produkId,
    ]);
    $existingItem = $stmtCekItem->fetch();

    $qtyBaru = $existingItem ? ((int) $existingItem['qty'] + $qty) : $qty;

    // Validasi stok untuk produk ready_stock
    if ($produk['tipe'] === 'ready_stock') {
        $stokReady = (int) $produk['stok_ready'];
        if ($stokReady <= 0) {
            $db->rollBack();
            sendJson(false, "Stok {$produk['nama_produk']} sedang habis.", null, 400);
        }
        if ($qtyBaru > $stokReady) {
            $db->rollBack();
            sendJson(false, "Jumlah melebihi stok tersedia ({$stokReady} tersisa).", null, 400);
        }
    }

    if ($existingItem) {
        $stmtUpd = $db->prepare("
            UPDATE detail_keranjang
            SET qty = :qty,
                catatan_khusus = :catatan_khusus
            WHERE id = :id
        ");
        $stmtUpd->execute([
            'qty' => $qtyBaru,
            'catatan_khusus' => $catatanKhusus !== '' ? $catatanKhusus : null,
            'id'  => $existingItem['id'],
        ]);
    } else {
        $stmtIns = $db->prepare("
            INSERT INTO detail_keranjang (keranjang_id, produk_id, qty, catatan_khusus)
            VALUES (:keranjang_id, :produk_id, :qty, :catatan_khusus)
        ");
        $stmtIns->execute([
            'keranjang_id' => $keranjangId,
            'produk_id'    => $produkId,
            'qty'          => $qtyBaru,
            'catatan_khusus' => $catatanKhusus !== '' ? $catatanKhusus : null,
        ]);
    }

    $stmtTouch = $db->prepare("UPDATE keranjang SET last_updated = NOW() WHERE id = :id");
    $stmtTouch->execute(['id' => $keranjangId]);

    $db->commit();

    sendJson(true, 'Produk berhasil ditambahkan ke keranjang.', [
        'produk_id' => $produkId,
        'qty'       => $qtyBaru,
    ]);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    sendJson(false, 'Gagal menambahkan ke keranjang: ' . $e->getMessage(), null, 500);
}