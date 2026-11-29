<?php
// api/produk/update.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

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

try {
    $db = (new Database())->getConnection();

    $stmtExisting = $db->prepare("SELECT gambar_url, stok_ready FROM produk WHERE id = :id AND deleted_at IS NULL LIMIT 1");
    $stmtExisting->execute(['id' => $id]);
    $existing = $stmtExisting->fetch();

    if (!$existing) {
        sendJson(false, 'Produk tidak ditemukan.', null, 404);
    }

    $gambarUrl = $existing['gambar_url'];
    $stokReady = $tipe === 'pre_order' ? 0 : (int) $existing['stok_ready'];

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

    sendJson(true, 'Data produk berhasil diperbarui.', [
        'id'         => $id,
        'gambar_url' => $gambarUrl,
    ]);
} catch (Throwable $e) {
    sendJson(false, 'Gagal memperbarui produk: ' . $e->getMessage(), null, 500);
}