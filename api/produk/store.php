<?php
// api/produk/store.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

setApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

$admin = requireRole('admin');

$input = !empty($_POST) ? $_POST : getJsonInput();
$kategoriId = (int) ($input['kategori_id'] ?? 0);
$namaProduk = trim((string) ($input['nama_produk'] ?? ''));
$deskripsi = trim((string) ($input['deskripsi'] ?? ''));
$harga = (float) ($input['harga'] ?? 0);
$tipe = trim((string) ($input['tipe'] ?? 'ready_stock'));
$stokReady = $tipe === 'ready_stock' ? max(0, (int) ($input['stok_ready'] ?? 0)) : 0;

if ($kategoriId <= 0 || $namaProduk === '' || $harga <= 0) {
    sendJson(false, 'Kategori, nama produk, dan harga valid wajib diisi.', null, 400);
}

if (!in_array($tipe, ['ready_stock', 'pre_order'], true)) {
    sendJson(false, 'Tipe produk harus ready_stock atau pre_order.', null, 400);
}

// Proses upload foto produk (opsional)
$gambarUrl = 'assets/img/uploads/default-bakery.jpg';

if (isset($_FILES['gambar']) && $_FILES['gambar']['error'] !== UPLOAD_ERR_NO_FILE) {
    if ($_FILES['gambar']['error'] !== UPLOAD_ERR_OK) {
        sendJson(false, 'Terjadi kesalahan saat mengunggah file gambar.', null, 400);
    }

    $allowedExt = ['jpg', 'jpeg', 'png', 'webp'];
    $ext = strtolower(pathinfo($_FILES['gambar']['name'], PATHINFO_EXTENSION));

    if (!in_array($ext, $allowedExt, true)) {
        sendJson(false, 'Format gambar harus JPG, JPEG, PNG, atau WEBP.', null, 400);
    }

    if ($_FILES['gambar']['size'] > 2 * 1024 * 1024) {
        sendJson(false, 'Ukuran gambar maksimal 2 MB.', null, 400);
    }

    $uploadDir = __DIR__ . '/../../public/assets/img/uploads/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $newFileName = 'prod_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $destination = $uploadDir . $newFileName;

    if (!move_uploaded_file($_FILES['gambar']['tmp_name'], $destination)) {
        sendJson(false, 'Gagal menyimpan file gambar ke server.', null, 500);
    }

    $gambarUrl = 'assets/img/uploads/' . $newFileName;
}

$db = (new Database())->getConnection();

try {
    $db->beginTransaction();

    $stmt = $db->prepare("
        INSERT INTO produk (kategori_id, nama_produk, deskripsi, harga, stok_ready, tipe, gambar_url, created_at, updated_at)
        VALUES (:kategori_id, :nama_produk, :deskripsi, :harga, :stok_ready, :tipe, :gambar_url, NOW(), NOW())
    ");
    $stmt->execute([
        'kategori_id' => $kategoriId,
        'nama_produk' => $namaProduk,
        'deskripsi'   => $deskripsi !== '' ? $deskripsi : null,
        'harga'       => $harga,
        'stok_ready'  => $stokReady,
        'tipe'        => $tipe,
        'gambar_url'  => $gambarUrl,
    ]);

    $produkId = (int) $db->lastInsertId();

    // Sinkronisasi log stok jika produk ready_stock memiliki stok awal > 0
    if ($tipe === 'ready_stock' && $stokReady > 0) {
        $stmtLog = $db->prepare("
            INSERT INTO log_pergerakan_stok (produk_id, karyawan_id, tipe_pergerakan, qty, keterangan, tgl_log)
            VALUES (:produk_id, :karyawan_id, 'masuk', :qty, 'Stok awal produk baru', NOW())
        ");
        $stmtLog->execute([
            'produk_id'   => $produkId,
            'karyawan_id' => $admin['id'],
            'qty'         => $stokReady,
        ]);
    }

    $db->commit();

    sendJson(true, 'Produk berhasil ditambahkan.', [
        'id'         => $produkId,
        'gambar_url' => $gambarUrl,
    ], 201);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    sendJson(false, 'Gagal menambahkan produk: ' . $e->getMessage(), null, 500);
}