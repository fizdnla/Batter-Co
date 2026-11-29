<?php
// api/stok/mutasi.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

setApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

$staff = requireRole(['admin', 'karyawan']);

$input = !empty($_POST) ? $_POST : getJsonInput();
$produkId = (int) ($input['produk_id'] ?? 0);
$tipePergerakan = trim((string) ($input['tipe_pergerakan'] ?? ''));
$qty = (int) ($input['qty'] ?? 0);
$keterangan = trim((string) ($input['keterangan'] ?? ''));

if ($produkId <= 0 || $qty <= 0) {
    sendJson(false, 'Produk dan jumlah (qty > 0) wajib diisi.', null, 400);
}

if (!in_array($tipePergerakan, ['masuk', 'keluar'], true)) {
    sendJson(false, 'Tipe pergerakan harus bernilai masuk atau keluar.', null, 400);
}

if ($keterangan === '') {
    $keterangan = $tipePergerakan === 'masuk' ? 'Penambahan stok harian' : 'Pengurangan stok manual';
}

$db = (new Database())->getConnection();

try {
    $db->beginTransaction();

    // Kunci baris produk selama transaksi agar perhitungan stok akurat
    $stmtProduk = $db->prepare("
        SELECT id, nama_produk, stok_ready, tipe
        FROM produk
        WHERE id = :id AND deleted_at IS NULL
        FOR UPDATE
    ");
    $stmtProduk->execute(['id' => $produkId]);
    $produk = $stmtProduk->fetch();

    if (!$produk) {
        $db->rollBack();
        sendJson(false, 'Produk tidak ditemukan.', null, 404);
    }

    if ($produk['tipe'] !== 'ready_stock') {
        $db->rollBack();
        sendJson(false, 'Mutasi stok hanya berlaku untuk produk bertipe ready_stock.', null, 400);
    }

    $stokSekarang = (int) $produk['stok_ready'];

    if ($tipePergerakan === 'keluar' && $stokSekarang < $qty) {
        $db->rollBack();
        sendJson(false, "Stok tidak mencukupi. Sisa stok {$produk['nama_produk']} saat ini: {$stokSekarang}.", null, 400);
    }

    $stokBaru = $tipePergerakan === 'masuk'
        ? $stokSekarang + $qty
        : $stokSekarang - $qty;

    // 1. Catat ke log_pergerakan_stok
    $stmtLog = $db->prepare("
        INSERT INTO log_pergerakan_stok (produk_id, karyawan_id, tipe_pergerakan, qty, keterangan, tgl_log)
        VALUES (:produk_id, :karyawan_id, :tipe_pergerakan, :qty, :keterangan, NOW())
    ");
    $stmtLog->execute([
        'produk_id'       => $produkId,
        'karyawan_id'     => $staff['id'],
        'tipe_pergerakan' => $tipePergerakan,
        'qty'             => $qty,
        'keterangan'      => $keterangan,
    ]);

    // 2. Sinkronkan stok_ready pada tabel produk
    $stmtUpdate = $db->prepare("
        UPDATE produk
        SET stok_ready = :stok_baru, updated_at = NOW()
        WHERE id = :id
    ");
    $stmtUpdate->execute([
        'stok_baru' => $stokBaru,
        'id'        => $produkId,
    ]);

    $db->commit();

    sendJson(true, 'Mutasi stok berhasil dicatat.', [
        'produk_id'       => $produkId,
        'nama_produk'     => $produk['nama_produk'],
        'tipe_pergerakan' => $tipePergerakan,
        'qty'             => $qty,
        'stok_sebelum'    => $stokSekarang,
        'stok_ready'      => $stokBaru,
    ], 201);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    sendJson(false, 'Gagal memproses mutasi stok: ' . $e->getMessage(), null, 500);
}