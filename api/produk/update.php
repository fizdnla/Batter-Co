<?php
// api/produk/update.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';
require_once __DIR__ . '/../../helpers/product_images.php';

setApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(false, 'Metode request tidak diizinkan (gunakan POST untuk dukungan upload file).', null, 405);
}

requireRole('admin');

$input = !empty($_POST) ? $_POST : getJsonInput();
$id = (int) ($input['id'] ?? 0);
$kategoriId = (int) ($input['kategori_id'] ?? 0);
$namaProduk = trim((string) ($input['nama_produk'] ?? ''));
$deskripsi = trim((string) ($input['deskripsi'] ?? ''));
$harga = (float) ($input['harga'] ?? 0);
$tipe = trim((string) ($input['tipe'] ?? 'ready_stock'));

if ($id <= 0 || $kategoriId <= 0 || $namaProduk === '' || $harga <= 0) {
    sendJson(false, 'ID, kategori, nama produk, dan harga valid wajib diisi.', null, 400);
}

if (!in_array($tipe, ['ready_stock', 'pre_order'], true)) {
    sendJson(false, 'Tipe produk harus ready_stock atau pre_order.', null, 400);
}

$db = null;
$storedImages = [];
$removedImageUrls = [];

try {
    $uploads = normalizeProductImageUploads($_FILES['gambar'] ?? null);
    if ($tipe === 'ready_stock' && count($uploads) > 1) {
        throw new DomainException('Produk Ready Stock hanya dapat memiliki 1 gambar.');
    }

    $db = (new Database())->getConnection();
    $stmtExisting = $db->prepare("
        SELECT gambar_url, stok_ready, tipe
        FROM produk
        WHERE id = :id AND deleted_at IS NULL
        LIMIT 1
    ");
    $stmtExisting->execute(['id' => $id]);
    $existing = $stmtExisting->fetch();

    if (!$existing) {
        sendJson(false, 'Produk tidak ditemukan.', null, 404);
    }

    $stokReady = $tipe === 'pre_order' ? 0 : (int) $existing['stok_ready'];
    $deleteIds = $input['delete_gambar_ids'] ?? [];
    if (!is_array($deleteIds)) {
        throw new DomainException('Daftar gambar yang dihapus tidak valid.');
    }
    $deleteIds = array_values(array_unique(array_map('intval', $deleteIds)));

    $db->beginTransaction();

    $galleryRows = [];
    if ($tipe === 'pre_order') {
        if ($existing['tipe'] !== 'pre_order') {
            if (!empty($existing['gambar_url']) && !isProductPlaceholderImage($existing['gambar_url'])) {
                $stmtSeed = $db->prepare("
                    INSERT INTO produk_gambar (produk_id, gambar_url, urutan)
                    VALUES (:produk_id, :gambar_url, 0)
                ");
                $stmtSeed->execute([
                    'produk_id' => $id,
                    'gambar_url' => $existing['gambar_url'],
                ]);
            }
        }

        $stmtGallery = $db->prepare("
            SELECT id, gambar_url, urutan
            FROM produk_gambar
            WHERE produk_id = :produk_id
            ORDER BY urutan ASC, id ASC
        ");
        $stmtGallery->execute(['produk_id' => $id]);
        $galleryRows = $stmtGallery->fetchAll();

        if ($galleryRows === []
            && !empty($existing['gambar_url'])
            && !isProductPlaceholderImage($existing['gambar_url'])
        ) {
            $stmtSeed = $db->prepare("
                INSERT INTO produk_gambar (produk_id, gambar_url, urutan)
                VALUES (:produk_id, :gambar_url, 0)
            ");
            $stmtSeed->execute([
                'produk_id' => $id,
                'gambar_url' => $existing['gambar_url'],
            ]);
            $stmtGallery->execute(['produk_id' => $id]);
            $galleryRows = $stmtGallery->fetchAll();
        }

        $availableIds = array_map(static fn(array $image): int => (int) $image['id'], $galleryRows);
        foreach ($deleteIds as $deleteId) {
            if ($deleteId <= 0 || !in_array($deleteId, $availableIds, true)) {
                throw new DomainException('Gambar yang akan dihapus tidak ditemukan pada produk ini.');
            }
        }

        $remainingRows = array_values(array_filter(
            $galleryRows,
            static fn(array $image): bool => !in_array((int) $image['id'], $deleteIds, true)
        ));
        if (count($remainingRows) + count($uploads) > PRODUCT_GALLERY_MAX_IMAGES) {
            throw new DomainException('Maksimal 5 gambar untuk produk Pre-Order.');
        }

        foreach ($galleryRows as $image) {
            if (in_array((int) $image['id'], $deleteIds, true)) {
                $removedImageUrls[] = $image['gambar_url'];
            }
        }
        if ($deleteIds !== []) {
            $stmtDeleteImages = $db->prepare("
                DELETE FROM produk_gambar
                WHERE produk_id = :produk_id AND id = :id
            ");
            foreach ($deleteIds as $deleteId) {
                $stmtDeleteImages->execute([
                    'produk_id' => $id,
                    'id' => $deleteId,
                ]);
            }
        }

        $storedImages = storeProductImageUploads($uploads);
        $nextOrder = 0;
        foreach ($remainingRows as $image) {
            $nextOrder = max($nextOrder, (int) $image['urutan'] + 1);
        }
        $stmtAddImage = $db->prepare("
            INSERT INTO produk_gambar (produk_id, gambar_url, urutan)
            VALUES (:produk_id, :gambar_url, :urutan)
        ");
        foreach ($storedImages as $index => $image) {
            $stmtAddImage->execute([
                'produk_id' => $id,
                'gambar_url' => $image['gambar_url'],
                'urutan' => $nextOrder + $index,
            ]);
        }

        $stmtGallery->execute(['produk_id' => $id]);
        $galleryRows = $stmtGallery->fetchAll();
        $stmtSetOrder = $db->prepare("
            UPDATE produk_gambar
            SET urutan = :urutan
            WHERE id = :id AND produk_id = :produk_id
        ");
        foreach ($galleryRows as $index => $image) {
            $stmtSetOrder->execute([
                'urutan' => $index,
                'id' => $image['id'],
                'produk_id' => $id,
            ]);
        }

        $allImagesRemoved = $galleryRows === [] && $deleteIds !== [] && $storedImages === [];
        $gambarUrl = $galleryRows[0]['gambar_url']
            ?? ($allImagesRemoved
                ? 'assets/img/uploads/default-bakery.jpg'
                : ($existing['gambar_url'] ?: 'assets/img/uploads/default-bakery.jpg'));
    } else {
        $stmtGallery = $db->prepare("
            SELECT gambar_url
            FROM produk_gambar
            WHERE produk_id = :produk_id
        ");
        $stmtGallery->execute(['produk_id' => $id]);
        $removedImageUrls = $stmtGallery->fetchAll(PDO::FETCH_COLUMN);
        $gambarUrl = $existing['gambar_url'];

        $storedImages = storeProductImageUploads($uploads);
        if ($storedImages !== []) {
            $gambarUrl = $storedImages[0]['gambar_url'];
        }

        $stmtDeleteGallery = $db->prepare("DELETE FROM produk_gambar WHERE produk_id = :produk_id");
        $stmtDeleteGallery->execute(['produk_id' => $id]);
    }

    $stmtUpdate = $db->prepare("
        UPDATE produk
        SET kategori_id = :kategori_id,
            nama_produk = :nama_produk,
            deskripsi = :deskripsi,
            harga = :harga,
            stok_ready = :stok_ready,
            tipe = :tipe,
            gambar_url = :gambar_url,
            updated_at = NOW()
        WHERE id = :id AND deleted_at IS NULL
    ");
    $stmtUpdate->execute([
        'kategori_id' => $kategoriId,
        'nama_produk' => $namaProduk,
        'deskripsi'   => $deskripsi !== '' ? $deskripsi : null,
        'harga'       => $harga,
        'stok_ready'  => $stokReady,
        'tipe'        => $tipe,
        'gambar_url'  => $gambarUrl,
        'id'          => $id,
    ]);

    $db->commit();
    deleteUnusedProductImageFiles($db, array_merge($removedImageUrls, [$existing['gambar_url']]));

    sendJson(true, 'Data produk berhasil diperbarui.', [
        'id'         => $id,
        'gambar_url' => $gambarUrl,
    ]);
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
    sendJson(false, 'Gagal memperbarui produk: ' . $e->getMessage(), null, 500);
}
