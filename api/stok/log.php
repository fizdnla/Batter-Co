<?php
// api/stok/log.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

setApiHeaders('GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

requireRole(['admin', 'karyawan']);

$produkId = isset($_GET['produk_id']) && $_GET['produk_id'] !== '' ? (int) $_GET['produk_id'] : null;
$tipePergerakan = trim((string) ($_GET['tipe_pergerakan'] ?? ''));

try {
    $db = (new Database())->getConnection();

    $sql = "
        SELECT 
            l.id,
            l.produk_id,
            p.nama_produk,
            l.karyawan_id,
            COALESCE(u.nama, 'Sistem') AS nama_karyawan,
            l.tipe_pergerakan,
            l.qty,
            l.keterangan,
            l.tgl_log
        FROM log_pergerakan_stok l
        INNER JOIN produk p ON p.id = l.produk_id
        LEFT JOIN users u ON u.id = l.karyawan_id
        WHERE 1 = 1
    ";

    $params = [];

    if ($produkId !== null && $produkId > 0) {
        $sql .= " AND l.produk_id = :produk_id";
        $params['produk_id'] = $produkId;
    }

    if (in_array($tipePergerakan, ['masuk', 'keluar'], true)) {
        $sql .= " AND l.tipe_pergerakan = :tipe_pergerakan";
        $params['tipe_pergerakan'] = $tipePergerakan;
    }

    $sql .= " ORDER BY l.tgl_log DESC, l.id DESC LIMIT 200";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $logs = $stmt->fetchAll();

    sendJson(true, 'Riwayat pergerakan stok berhasil dimuat.', $logs);
} catch (Throwable $e) {
    sendJson(false, 'Gagal memuat log stok: ' . $e->getMessage(), null, 500);
}