<?php
// api/produk/store.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';
require_once __DIR__ . '/../../helpers/product_images.php';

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

$db = null;
$storedImages = [];
try {
    $uploads = normalizeProductImageUploads($_FILES['gambar'] ?? null);
    $maxImages = $tipe === 'pre_order' ? PRODUCT_GALLERY_MAX_IMAGES : 1;
    if (count($uploads) > $maxImages) {
        throw new DomainException(
            $tipe === 'pre_order'
                ? 'Maksimal 5 gambar untuk produk Pre-Order.'
                : 'Produk Ready Stock hanya dapat memiliki 1 gambar.'
        );
    }

    $db = (new Database())->getConnection();
    $storedImages = storeProductImageUploads($uploads);
    $gambarUrl = $storedImages[0]['gambar_url'] ?? 'assets/img/uploads/default-bakery.jpg';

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

    if ($tipe === 'pre_order') {
        $stmtImage = $db->prepare("
            INSERT INTO produk_gambar (produk_id, gambar_url, urutan)
            VALUES (:produk_id, :gambar_url, :urutan)
        ");
        foreach ($storedImages as $index => $image) {
            $stmtImage->execute([
                'produk_id' => $produkId,
                'gambar_url' => $image['gambar_url'],
                'urutan' => $index,
            ]);
        }
    }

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
} catch (DomainException $e) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    deleteProductImageFiles(array_column($storedImages, 'gambar_url'));
    sendJson(false, $e->getMessage(), null, 400);
} catch (Throwable $e) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    deleteProductImageFiles(array_column($storedImages, 'gambar_url'));
    sendJson(false, 'Gagal menambahkan produk: ' . $e->getMessage(), null, 500);
}