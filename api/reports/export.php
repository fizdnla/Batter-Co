<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

setApiHeaders('GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

requireRole('admin');

$date = trim((string) ($_GET['tanggal'] ?? ''));
$orderType = trim((string) ($_GET['jenis_pesanan'] ?? ''));
if ($date !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !checkdate(
    (int) substr($date, 5, 2),
    (int) substr($date, 8, 2),
    (int) substr($date, 0, 4)
))) {
    sendJson(false, 'Format tanggal laporan tidak valid.', null, 400);
}
if ($orderType !== '' && !in_array($orderType, ['online', 'offline'], true)) {
    sendJson(false, 'Jenis pesanan tidak valid.', null, 400);
}

function csvSafeCell(mixed $value): string
{
    $value = (string) ($value ?? '');
    if ($value !== '' && preg_match('/^[\s]*[=+\-@]/u', $value)) {
        return "'" . $value;
    }
    return $value;
}

try {
    $db = (new Database())->getConnection();
    $sql = "
        SELECT p.no_invoice, p.tgl_pesanan, p.jenis_pesanan,
               COALESCE(p.nama_penerima, pel.nama, 'Pelanggan Walk-In (Guest)') AS nama_pelanggan,
               kasir.nama AS nama_karyawan, pb.payment_type, p.total_harga
        FROM pesanan p
        INNER JOIN pembayaran pb ON pb.pesanan_id = p.id
        LEFT JOIN users pel ON pel.id = p.user_id
        LEFT JOIN users kasir ON kasir.id = p.karyawan_id
        WHERE pb.status_bayar = 'settlement'
          AND p.status_pesanan <> 'dibatalkan'
    ";
    $params = [];
    if ($date !== '') {
        $sql .= " AND DATE(p.tgl_pesanan) = :tanggal";
        $params['tanggal'] = $date;
    }
    if ($orderType !== '') {
        $sql .= " AND p.jenis_pesanan = :jenis_pesanan";
        $params['jenis_pesanan'] = $orderType;
    }
    $sql .= " ORDER BY p.tgl_pesanan DESC, p.id DESC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    header_remove('Content-Type');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="laporan-penjualan-' . ($date !== '' ? $date : date('Y-m-d')) . '.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Tidak dapat membuat file CSV.');
    }
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, ['No. Invoice', 'Tanggal', 'Channel', 'Pelanggan', 'Kasir', 'Metode Pembayaran', 'Total (Rp)']);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($output, [
            csvSafeCell($row['no_invoice']),
            csvSafeCell($row['tgl_pesanan']),
            csvSafeCell(strtoupper((string) $row['jenis_pesanan'])),
            csvSafeCell($row['nama_pelanggan']),
            csvSafeCell($row['nama_karyawan']),
            csvSafeCell(strtoupper((string) ($row['payment_type'] ?? ''))),
            number_format((float) $row['total_harga'], 0, '.', ''),
        ]);
    }
    fclose($output);
} catch (Throwable $e) {
    error_log('Sales report export error: ' . $e->getMessage());
    if (!headers_sent()) {
        sendJson(false, 'Gagal mengekspor laporan penjualan.', null, 500);
    }
}
