<?php
// api/cx/ulasan.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

setApiHeaders('GET, POST, OPTIONS');

$db = (new Database())->getConnection();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $produkId = isset($_GET['produk_id']) && $_GET['produk_id'] !== '' ? (int) $_GET['produk_id'] : null;

    try {
        if ($produkId !== null && $produkId > 0) {
            $stmt = $db->prepare("
                SELECT 
                    u.id,
                    u.produk_id,
                    u.pesanan_id,
                    u.rating,
                    u.komentar,
                    u.created_at,
                    usr.nama AS nama_pelanggan
                FROM ulasan u
                INNER JOIN users usr ON usr.id = u.user_id
                WHERE u.produk_id = :produk_id
                ORDER BY u.created_at DESC
            ");
            $stmt->execute(['produk_id' => $produkId]);
            sendJson(true, 'Daftar ulasan produk berhasil dimuat.', $stmt->fetchAll());
        }

        // Jika tanpa produk_id, kembalikan daftar ulasan milik pelanggan yang sedang login
        $user = requireRole('pelanggan');
        $stmt = $db->prepare("
            SELECT id, produk_id, pesanan_id, rating, komentar, created_at
            FROM ulasan
            WHERE user_id = :user_id
            ORDER BY created_at DESC
        ");
        $stmt->execute(['user_id' => $user['id']]);
        sendJson(true, 'Riwayat ulasan Anda berhasil dimuat.', $stmt->fetchAll());
    } catch (Throwable $e) {
        sendJson(false, 'Gagal memuat ulasan: ' . $e->getMessage(), null, 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = requireRole('pelanggan');

    $input = !empty($_POST) ? $_POST : getJsonInput();
    $pesananId = (int) ($input['pesanan_id'] ?? 0);
    $produkId = (int) ($input['produk_id'] ?? 0);
    $rating = (int) ($input['rating'] ?? 0);
    $komentar = trim((string) ($input['komentar'] ?? ''));

    if ($pesananId <= 0 || $produkId <= 0 || $rating < 1 || $rating > 5) {
        sendJson(false, 'Pesanan, produk, dan rating (1-5) wajib diisi.', null, 400);
    }

    try {
        // 1. Pastikan pesanan milik user ini dan berstatus 'selesai'
        $stmtOrder = $db->prepare("
            SELECT id FROM pesanan
            WHERE id = :pesanan_id AND user_id = :user_id AND status_pesanan = 'selesai'
            LIMIT 1
        ");
        $stmtOrder->execute([
            'pesanan_id' => $pesananId,
            'user_id'    => $user['id'],
        ]);
        if (!$stmtOrder->fetch()) {
            sendJson(false, 'Ulasan hanya dapat diberikan untuk pesanan Anda yang sudah selesai.', null, 403);
        }

        // 2. Pastikan produk memang dibeli pada pesanan tersebut
        $stmtItem = $db->prepare("
            SELECT id FROM detail_pesanan
            WHERE pesanan_id = :pesanan_id AND produk_id = :produk_id
            LIMIT 1
        ");
        $stmtItem->execute([
            'pesanan_id' => $pesananId,
            'produk_id'  => $produkId,
        ]);
        if (!$stmtItem->fetch()) {
            sendJson(false, 'Produk ini tidak terdapat dalam pesanan tersebut.', null, 400);
        }

        // 3. Cek apakah user sudah pernah mengulas produk ini pada pesanan yang sama
        $stmtDup = $db->prepare("
            SELECT id FROM ulasan
            WHERE user_id = :user_id AND produk_id = :produk_id AND pesanan_id = :pesanan_id
            LIMIT 1
        ");
        $stmtDup->execute([
            'user_id'    => $user['id'],
            'produk_id'  => $produkId,
            'pesanan_id' => $pesananId,
        ]);
        if ($stmtDup->fetch()) {
            sendJson(false, 'Anda sudah memberikan ulasan untuk produk pada pesanan ini.', null, 409);
        }

        // 4. Simpan ulasan
        $stmtIns = $db->prepare("
            INSERT INTO ulasan (user_id, produk_id, pesanan_id, rating, komentar, created_at)
            VALUES (:user_id, :produk_id, :pesanan_id, :rating, :komentar, NOW())
        ");
        $stmtIns->execute([
            'user_id'    => $user['id'],
            'produk_id'  => $produkId,
            'pesanan_id' => $pesananId,
            'rating'     => $rating,
            'komentar'   => $komentar !== '' ? $komentar : null,
        ]);

        sendJson(true, 'Terima kasih! Ulasan Anda berhasil disimpan.', [
            'id'         => (int) $db->lastInsertId(),
            'pesanan_id' => $pesananId,
            'produk_id'  => $produkId,
            'rating'     => $rating,
        ], 201);
    } catch (Throwable $e) {
        sendJson(false, 'Gagal menyimpan ulasan: ' . $e->getMessage(), null, 500);
    }
}

sendJson(false, 'Metode request tidak diizinkan.', null, 405);