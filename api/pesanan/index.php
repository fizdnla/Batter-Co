<?php
// api/pesanan/index.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

setApiHeaders('GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

$user = requireLogin();

$pesananId = isset($_GET['id']) && $_GET['id'] !== '' ? (int) $_GET['id'] : null;
$jenisPesanan = trim((string) ($_GET['jenis_pesanan'] ?? ''));
$statusPesanan = trim((string) ($_GET['status_pesanan'] ?? ''));
$tanggal = trim((string) ($_GET['tanggal'] ?? ''));
$invoice = trim((string) ($_GET['no_invoice'] ?? ''));

try {
    $db = (new Database())->getConnection();

    $sql = "
        SELECT 
            p.id,
            p.no_invoice,
            p.user_id,
            COALESCE(p.nama_penerima, pel.nama, 'Pelanggan Walk-In (Guest)') AS nama_pelanggan,
            COALESCE(p.telp_penerima, pel.no_telp) AS telp_pelanggan,
            COALESCE(p.alamat_pengiriman, pel.alamat_default) AS alamat_pelanggan,
            p.nama_penerima,
            p.telp_penerima,
            p.metode_penerimaan,
            p.alamat_pengiriman,
            p.karyawan_id,
            kasir.nama AS nama_karyawan,
            p.jenis_pesanan,
            p.tgl_pesanan,
            p.status_pesanan,
            p.total_harga,
            p.catatan_pesanan,
            p.alasan_batal,
            pb.gateway_trx_id,
            pb.payment_type,
            pb.status_bayar,
            pb.payment_url,
            pb.tgl_bayar
        FROM pesanan p
        LEFT JOIN users pel ON pel.id = p.user_id
        LEFT JOIN users kasir ON kasir.id = p.karyawan_id
        LEFT JOIN pembayaran pb ON pb.pesanan_id = p.id
        WHERE 1 = 1
    ";

    $params = [];

    if ($user['role'] === 'pelanggan') {
        $sql .= " AND p.user_id = :user_id";
        $params['user_id'] = $user['id'];
    }

    if ($pesananId !== null && $pesananId > 0) {
        $sql .= " AND p.id = :id";
        $params['id'] = $pesananId;
    }

    if (in_array($jenisPesanan, ['online', 'offline'], true)) {
        $sql .= " AND p.jenis_pesanan = :jenis_pesanan";
        $params['jenis_pesanan'] = $jenisPesanan;
    }

    if (in_array($statusPesanan, ['menunggu_pembayaran', 'diproses', 'dikirim', 'selesai', 'dibatalkan'], true)) {
        $sql .= " AND p.status_pesanan = :status_pesanan";
        $params['status_pesanan'] = $statusPesanan;
    }

    if ($tanggal !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
        $sql .= " AND DATE(p.tgl_pesanan) = :tanggal";
        $params['tanggal'] = $tanggal;
    }

    if ($invoice !== '') {
        $sql .= " AND p.no_invoice LIKE :no_invoice";
        $params['no_invoice'] = "%{$invoice}%";
    }

    $sql .= " ORDER BY p.tgl_pesanan DESC, p.id DESC LIMIT 200";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $orders = $stmt->fetchAll();

    if (empty($orders)) {
        if ($pesananId !== null && $pesananId > 0) {
            sendJson(false, 'Pesanan tidak ditemukan.', null, 404);
        }
        sendJson(true, 'Tidak ada data pesanan.', []);
    }

    // Ambil semua detail item untuk pesanan yang ditemukan dalam satu kueri
    $orderIds = array_column($orders, 'id');
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));

    $stmtDetails = $db->prepare("
        SELECT 
            dp.id,
            dp.pesanan_id,
            dp.produk_id,
            pr.nama_produk,
            pr.gambar_url,
            pr.tipe,
            dp.qty,
            dp.harga_satuan_saat_beli,
            dp.subtotal,
            dp.catatan_khusus
        FROM detail_pesanan dp
        INNER JOIN produk pr ON pr.id = dp.produk_id
        WHERE dp.pesanan_id IN ({$placeholders})
        ORDER BY dp.id ASC
    ");
    $stmtDetails->execute($orderIds);
    $allDetails = $stmtDetails->fetchAll();

    $detailsByOrder = [];
    foreach ($allDetails as $d) {
        $oid = (int) $d['pesanan_id'];
        $detailsByOrder[$oid][] = $d;
    }

    foreach ($orders as &$order) {
        $oid = (int) $order['id'];
        $order['id'] = $oid;
        $order['total_harga'] = (float) $order['total_harga'];
        $order['items'] = $detailsByOrder[$oid] ?? [];
    }
    unset($order);

    sendJson(true, 'Data pesanan berhasil dimuat.', $pesananId ? $orders[0] : $orders);
} catch (Throwable $e) {
    sendJson(false, 'Gagal memuat pesanan: ' . $e->getMessage(), null, 500);
}