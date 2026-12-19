<?php

declare(strict_types=1);

const PRODUCT_GALLERY_MAX_IMAGES = 5;
const PRODUCT_IMAGE_MAX_SIZE = 2 * 1024 * 1024;

function isProductPlaceholderImage(?string $imageUrl): bool
{
    return in_array($imageUrl, [
        'assets/img/uploads/default-bakery.jpg',
        'assets/img/uploads/default-bakery.svg',
    ], true);
}

function normalizeProductImageUploads(?array $upload): array
{
    if ($upload === null || !isset($upload['name'])) {
        return [];
    }

    $names = is_array($upload['name']) ? $upload['name'] : [$upload['name']];
    $errors = is_array($upload['error'] ?? null) ? $upload['error'] : [$upload['error'] ?? UPLOAD_ERR_NO_FILE];
    $sizes = is_array($upload['size'] ?? null) ? $upload['size'] : [$upload['size'] ?? 0];
    $temporaryNames = is_array($upload['tmp_name'] ?? null) ? $upload['tmp_name'] : [$upload['tmp_name'] ?? ''];
    $allowedExtensions = ['jpg', 'jpeg', 'jfif', 'png', 'webp'];
    $files = [];

    foreach ($names as $index => $name) {
        $error = $errors[$index] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new DomainException('Terjadi kesalahan saat mengunggah file gambar.');
        }

        $extension = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
        if (!in_array($extension, $allowedExtensions, true)) {
            throw new DomainException('Format gambar harus JPG, JPEG, JFIF, PNG, atau WEBP.');
        }

        $size = (int) ($sizes[$index] ?? 0);
        if ($size > PRODUCT_IMAGE_MAX_SIZE) {
            throw new DomainException('Ukuran setiap gambar maksimal 2 MB.');
        }

        $temporaryName = (string) ($temporaryNames[$index] ?? '');
        if ($temporaryName === '') {
            throw new DomainException('File gambar yang diunggah tidak valid.');
        }

        $files[] = [
            'temporary_name' => $temporaryName,
            'extension' => $extension,
        ];
    }

    return $files;
}

function storeProductImageUploads(array $uploads): array
{
    if ($uploads === []) {
        return [];
    }

    $uploadDirectory = __DIR__ . '/../public/assets/img/uploads/';
    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
        throw new RuntimeException('Gagal membuat folder penyimpanan gambar.');
    }

    $storedImages = [];
    foreach ($uploads as $upload) {
        $fileName = 'prod_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $upload['extension'];
        $destination = $uploadDirectory . $fileName;

        if (!move_uploaded_file($upload['temporary_name'], $destination)) {
            deleteProductImageFiles(array_column($storedImages, 'gambar_url'));
            throw new RuntimeException('Gagal menyimpan file gambar ke server.');
        }

        $storedImages[] = [
            'gambar_url' => 'assets/img/uploads/' . $fileName,
        ];
    }

    return $storedImages;
}

function deleteProductImageFiles(array $imageUrls): void
{
    $uploadPrefix = 'assets/img/uploads/';
    $uploadDirectory = __DIR__ . '/../public/assets/img/uploads/';

    foreach (array_unique($imageUrls) as $imageUrl) {
        if (!is_string($imageUrl) || strpos($imageUrl, $uploadPrefix) !== 0) {
            continue;
        }

        $fileName = substr($imageUrl, strlen($uploadPrefix));
        if ($fileName === '' || basename($fileName) !== $fileName) {
            continue;
        }

        $filePath = $uploadDirectory . $fileName;
        if (is_file($filePath) && !unlink($filePath)) {
            error_log('Gagal menghapus file gambar produk: ' . $filePath);
        }
    }
}

function deleteUnusedProductImageFiles(PDO $db, array $imageUrls): void
{
    $stmt = $db->prepare("
        SELECT
            (SELECT COUNT(*) FROM produk WHERE gambar_url = :product_url)
            + (SELECT COUNT(*) FROM produk_gambar WHERE gambar_url = :gallery_url)
    ");

    foreach (array_unique($imageUrls) as $imageUrl) {
        if (!is_string($imageUrl)) {
            continue;
        }

        try {
            $stmt->execute([
                'product_url' => $imageUrl,
                'gallery_url' => $imageUrl,
            ]);
            if ((int) $stmt->fetchColumn() === 0) {
                deleteProductImageFiles([$imageUrl]);
            }
        } catch (PDOException $e) {
            error_log('Gagal memeriksa gambar produk yang tidak terpakai: ' . $e->getMessage());
        }
    }
}
