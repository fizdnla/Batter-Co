<?php
// api/pesanan/pos_offline.php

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
$itemsInput = is_array($input['items'] ?? null) ? $input['items'] : [];
$paymentType = trim((string) ($input['payment_type'] ?? 'cash'));
$catatanPesanan = trim((string) ($input['catatan_pesanan'] ?? ''));
$userId = isset($input['user_id']) && (int) $input['user_id'] > 0 ? (int) $input['user_id'] : null;
$statusPesanan = trim((string) ($input['status_pesanan'] ?? 'selesai'));

if (empty($itemsInput)) {
    sendJson(false, 'Daftar item belanja POS tidak boleh kosong.', null, 400);
}

if (!in_array($paymentType, ['cash', 'qris_toko', 'transfer'], true)) {
    sendJson(false, 'Metode pembayaran POS harus cash, qris_toko, atau transfer.', null, 400);
}

if (!in_array($statusPesanan, ['diproses', 'selesai'], true)) {
    $statusPesanan = 'selesai';
}

$db = (new Database())->getConnection();

try {
    $db->beginTransaction();

    $stmtShift = $db->prepare("
        SELECT id
        FROM kasir_shift
        WHERE karyawan_id = :karyawan_id AND status_shift = 'berjalan'
        ORDER BY id DESC
        LIMIT 1
        FOR UPDATE
    ");
    $stmtShift->execute(['karyawan_id' => $staff['id']]);
    $activeShift = $stmtShift->fetch();
    if (!$activeShift) {
        $db->rollBack();
        sendJson(false, 'Buka shift kasir sebelum mencatat transaksi POS.', null, 409);
    }

    $stmtGetProduk = $db->prepare("
        SELECT id, nama_produk, harga, stok_ready, tipe
        FROM produk
        WHERE id = :id AND deleted_at IS NULL
        FOR UPDATE
    ");

    $validatedItems = [];
    $totalHarga = 0.0;

    $groupedItems = [];
    foreach ($itemsInput as $row) {
        $produkId = (int) ($row['produk_id'] ?? 0);
        $qty = (int) ($row['qty'] ?? 0);
        $catatanKhusus = trim((string) ($row['catatan_khusus'] ?? ''));

        if ($produkId <= 0 || $qty <= 0) {
            $db->rollBack();
            sendJson(false, 'Data produk atau kuantitas item POS tidak valid.', null, 400);
        }

        if (!isset($groupedItems[$produkId])) {
            $groupedItems[$produkId] = [
                'qty' => 0,
                'catatan_khusus' => $catatanKhusus,
            ];
        }
        $groupedItems[$produkId]['qty'] += $qty;
        if ($catatanKhusus !== '') {
            $groupedItems[$produkId]['catatan_khusus'] = $catatanKhusus;
        }
    }

    foreach ($groupedItems as $produkId => $group) {
        $stmtGetProduk->execute(['id' => $produkId]);
        $produk = $stmtGetProduk->fetch();

        if (!$produk) {
            $db->rollBack();
            sendJson(false, "Produk dengan ID {$produkId} tidak ditemukan.", null, 404);
        }

        $qty = (int) $group['qty'];
        if ($produk['tipe'] === 'ready_stock' && (int) $produk['stok_ready'] < $qty) {
            $db->rollBack();
            sendJson(false, "Stok {$produk['nama_produk']} tidak mencukupi (tersisa {$produk['stok_ready']}).", null, 400);
        }

        $hargaSatuan = (float) $produk['harga'];
        $subtotal = $hargaSatuan * $qty;
        $totalHarga += $subtotal;

        $validatedItems[] = [
            'produk_id'      => $produkId,
            'nama_produk'    => $produk['nama_produk'],
            'tipe'           => $produk['tipe'],
            'qty'            => $qty,
            'harga_satuan'   => $hargaSatuan,
            'subtotal'       => $subtotal,
            'catatan_khusus' => $group['catatan_khusus'] !== '' ? $group['catatan_khusus'] : null,
        ];
    }

    // 1. Buat entri pesanan POS offline
    $noInvoice = 'INV-POS-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

    $stmtPesanan = $db->prepare("
        INSERT INTO pesanan (
            no_invoice, user_id, karyawan_id, jenis_pesanan, tgl_pesanan,
            status_pesanan, total_harga, shift_id, catatan_pesanan, created_at, updated_at
        ) VALUES (
            :no_invoice, :user_id, :karyawan_id, 'offline', NOW(),
            :status_pesanan, :total_harga, :shift_id, :catatan_pesanan, NOW(), NOW()
        )
    ");
    $stmtPesanan->execute([
        'no_invoice'      => $noInvoice,
        'user_id'         => $userId,
        'karyawan_id'     => $staff['id'],
        'status_pesanan'  => $statusPesanan,
        'total_harga'     => $totalHarga,
        'shift_id'        => $activeShift['id'],
        'catatan_pesanan' => $catatanPesanan !== '' ? $catatanPesanan : null,
    ]);

    $pesananId = (int) $db->lastInsertId();

    // 2. Simpan detail_pesanan & potong stok ready_stock
    $stmtDetail = $db->prepare("
        INSERT INTO detail_pesanan (pesanan_id, produk_id, qty, harga_satuan_saat_beli, subtotal, catatan_khusus)
        VALUES (:pesanan_id, :produk_id, :qty, :harga_satuan, :subtotal, :catatan_khusus)
    ");

    $stmtPotongStok = $db->prepare("
        UPDATE produk SET stok_ready = stok_ready - :qty, updated_at = NOW() WHERE id = :id
    ");

    $stmtLogStok = $db->prepare("
        INSERT INTO log_pergerakan_stok (produk_id, karyawan_id, tipe_pergerakan, qty, keterangan, tgl_log)
        VALUES (:produk_id, :karyawan_id, 'keluar', :qty, :keterangan, NOW())
    ");

    foreach ($validatedItems as $item) {
        $stmtDetail->execute([
            'pesanan_id'     => $pesananId,
            'produk_id'      => $item['produk_id'],
            'qty'            => $item['qty'],
            'harga_satuan'   => $item['harga_satuan'],
            'subtotal'       => $item['subtotal'],
            'catatan_khusus' => $item['catatan_khusus'],
        ]);

        if ($item['tipe'] === 'ready_stock') {
            $stmtPotongStok->execute([
                'qty' => $item['qty'],
                'id'  => $item['produk_id'],
            ]);

            $stmtLogStok->execute([
                'produk_id'   => $item['produk_id'],
                'karyawan_id' => $staff['id'],
                'qty'         => $item['qty'],
                'keterangan'  => "Penjualan POS ({$noInvoice})",
            ]);
        }
    }

    // 3. Langsung catat pembayaran settlement
    $gatewayTrxId = 'POS-' . time() . '-' . random_int(100, 999);
    $stmtBayar = $db->prepare("
        INSERT INTO pembayaran (
            pesanan_id, gateway_trx_id, payment_type, status_bayar, payment_url, tgl_bayar, created_at, updated_at
        ) VALUES (
            :pesanan_id, :gateway_trx_id, :payment_type, 'settlement', NULL, NOW(), NOW(), NOW()
        )
    ");
    $stmtBayar->execute([
        'pesanan_id'     => $pesananId,
        'gateway_trx_id' => $gatewayTrxId,
        'payment_type'   => $paymentType,
    ]);

    $db->commit();

    sendJson(true, 'Transaksi POS berhasil disimpan.', [
        'pesanan_id'     => $pesananId,
        'no_invoice'     => $noInvoice,
        'kasir'          => $staff['nama'],
        'jenis_pesanan'  => 'offline',
        'status_pesanan' => $statusPesanan,
        'payment_type'   => $paymentType,
        'status_bayar'   => 'settlement',
        'shift_id'       => (int) $activeShift['id'],
        'total_harga'    => $totalHarga,
        'items'          => $validatedItems,
    ], 201);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    sendJson(false, 'Gagal memproses transaksi POS: ' . $e->getMessage(), null, 500);
}