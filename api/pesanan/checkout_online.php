<?php
// api/pesanan/checkout_online.php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';
require_once __DIR__ . '/../../helpers/midtrans.php';

setApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

$user = requireRole('pelanggan');

$input = !empty($_POST) ? $_POST : getJsonInput();
$catatanPesanan = trim((string) ($input['catatan_pesanan'] ?? ''));
$namaPenerima = trim((string) ($input['nama_penerima'] ?? ''));
$telpPenerima = trim((string) ($input['telp_penerima'] ?? ''));
$metodePenerimaan = trim((string) ($input['metode_penerimaan'] ?? 'diantar'));
$alamatPengiriman = trim((string) ($input['alamat_pengiriman'] ?? ''));
$paymentType = 'midtrans';
$catatanItem = is_array($input['catatan_item'] ?? null) ? $input['catatan_item'] : [];

if ($namaPenerima === '' || $telpPenerima === '' || strlen($telpPenerima) > 20) {
    sendJson(false, 'Nama penerima dan nomor telepon yang valid wajib diisi.', null, 400);
}
if (!in_array($metodePenerimaan, ['diantar', 'diambil'], true)) {
    sendJson(false, 'Metode penerimaan pesanan tidak valid.', null, 400);
}
if ($metodePenerimaan === 'diantar' && $alamatPengiriman === '') {
    sendJson(false, 'Alamat pengiriman wajib diisi untuk pesanan yang diantar.', null, 400);
}

try {
    midtransConfig();
} catch (Throwable $e) {
    error_log('Midtrans configuration error: ' . $e->getMessage());
    sendJson(false, 'Pembayaran online belum dikonfigurasi. Hubungi pengelola toko.', null, 503);
}

$db = (new Database())->getConnection();
$snap = null;

try {
    $db->beginTransaction();

    // 1. Ambil keranjang pelanggan
    $stmtCart = $db->prepare("SELECT id FROM keranjang WHERE user_id = :user_id LIMIT 1");
    $stmtCart->execute(['user_id' => $user['id']]);
    $keranjang = $stmtCart->fetch();

    if (!$keranjang) {
        $db->rollBack();
        sendJson(false, 'Keranjang belanja tidak ditemukan.', null, 404);
    }

    $keranjangId = (int) $keranjang['id'];

    // 2. Ambil item keranjang dan kunci baris produk (FOR UPDATE)
    $stmtItems = $db->prepare("
        SELECT 
            dk.produk_id,
            dk.qty,
            p.nama_produk,
            p.harga,
            p.stok_ready,
            p.tipe,
            dk.catatan_khusus
        FROM detail_keranjang dk
        INNER JOIN produk p ON p.id = dk.produk_id
        WHERE dk.keranjang_id = :keranjang_id AND p.deleted_at IS NULL
        FOR UPDATE
    ");
    $stmtItems->execute(['keranjang_id' => $keranjangId]);
    $items = $stmtItems->fetchAll();

    if (empty($items)) {
        $db->rollBack();
        sendJson(false, 'Keranjang belanja masih kosong.', null, 400);
    }

    // 3. Validasi stok & hitung total harga
    $totalHarga = 0.0;
    foreach ($items as $item) {
        $qty = (int) $item['qty'];
        $harga = (float) $item['harga'];

        if (abs($harga - round($harga)) > 0.00001) {
            $db->rollBack();
            sendJson(false, 'Harga produk harus berupa Rupiah bulat untuk pembayaran online.', null, 400);
        }

        if ($item['tipe'] === 'ready_stock' && (int) $item['stok_ready'] < $qty) {
            $db->rollBack();
            sendJson(false, "Stok {$item['nama_produk']} tidak mencukupi (tersisa {$item['stok_ready']}).", null, 400);
        }

        $totalHarga += ($harga * $qty);
    }

    // 4. Buat entri pesanan online
    $noInvoice = 'INV-ON-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

    $stmtPesanan = $db->prepare("
        INSERT INTO pesanan (
            no_invoice, user_id, karyawan_id, jenis_pesanan, tgl_pesanan,
            status_pesanan, total_harga, nama_penerima, telp_penerima,
            metode_penerimaan, alamat_pengiriman, catatan_pesanan, created_at, updated_at
        ) VALUES (
            :no_invoice, :user_id, NULL, 'online', NOW(),
            'menunggu_pembayaran', :total_harga, :nama_penerima, :telp_penerima,
            :metode_penerimaan, :alamat_pengiriman, :catatan_pesanan, NOW(), NOW()
        )
    ");
    $stmtPesanan->execute([
        'no_invoice'      => $noInvoice,
        'user_id'         => $user['id'],
        'total_harga'     => $totalHarga,
        'nama_penerima' => $namaPenerima,
        'telp_penerima' => $telpPenerima,
        'metode_penerimaan' => $metodePenerimaan,
        'alamat_pengiriman' => $metodePenerimaan === 'diantar' ? $alamatPengiriman : null,
        'catatan_pesanan' => $catatanPesanan !== '' ? $catatanPesanan : null,
    ]);

    $pesananId = (int) $db->lastInsertId();

    // 5. Simpan detail_pesanan & potong stok ready_stock
    $stmtDetail = $db->prepare("
        INSERT INTO detail_pesanan (pesanan_id, produk_id, qty, harga_satuan_saat_beli, subtotal, catatan_khusus)
        VALUES (:pesanan_id, :produk_id, :qty, :harga_satuan, :subtotal, :catatan_khusus)
    ");

    $stmtPotongStok = $db->prepare("
        UPDATE produk SET stok_ready = stok_ready - :qty, updated_at = NOW() WHERE id = :id
    ");

    $stmtLogStok = $db->prepare("
        INSERT INTO log_pergerakan_stok (produk_id, karyawan_id, tipe_pergerakan, qty, keterangan, tgl_log)
        VALUES (:produk_id, NULL, 'keluar', :qty, :keterangan, NOW())
    ");

    foreach ($items as $item) {
        $produkId = (int) $item['produk_id'];
        $qty = (int) $item['qty'];
        $hargaSatuan = (float) $item['harga'];
        $subtotal = $hargaSatuan * $qty;
        $catatanKhusus = trim((string) ($catatanItem[$produkId] ?? $item['catatan_khusus'] ?? ''));

        $stmtDetail->execute([
            'pesanan_id'     => $pesananId,
            'produk_id'      => $produkId,
            'qty'            => $qty,
            'harga_satuan'   => $hargaSatuan,
            'subtotal'       => $subtotal,
            'catatan_khusus' => $catatanKhusus !== '' ? $catatanKhusus : null,
        ]);

        if ($item['tipe'] === 'ready_stock') {
            $stmtPotongStok->execute([
                'qty' => $qty,
                'id'  => $produkId,
            ]);

            $stmtLogStok->execute([
                'produk_id'  => $produkId,
                'qty'        => $qty,
                'keterangan' => "Penjualan Online ({$noInvoice})",
            ]);
        }
    }

    // 6. Buat entri pembayaran (pending)
    $gatewayTrxId = $noInvoice;
    $stmtBayar = $db->prepare("
        INSERT INTO pembayaran (
            pesanan_id, gateway_trx_id, payment_type, status_bayar, payment_url, tgl_bayar, created_at, updated_at
        ) VALUES (
            :pesanan_id, :gateway_trx_id, :payment_type, 'pending', NULL, NULL, NOW(), NOW()
        )
    ");
    $stmtBayar->execute([
        'pesanan_id'     => $pesananId,
        'gateway_trx_id' => $gatewayTrxId,
        'payment_type'   => $paymentType,
    ]);

    $appBaseUrl = rtrim((string) (getenv('APP_BASE_URL') ?: 'http://localhost/Batter-Co'), '/');
    $gatewayCustomer = $user;
    $gatewayCustomer['nama'] = $namaPenerima;
    $gatewayCustomer['no_telp'] = $telpPenerima;
    $snap = midtransCreateSnapTransaction(
        $noInvoice,
        (int) round($totalHarga),
        $gatewayCustomer,
        $appBaseUrl . '/public/pesanan.html?payment=return'
    );

    $stmtPaymentUrl = $db->prepare("
        UPDATE pembayaran
        SET payment_url = :payment_url, updated_at = NOW()
        WHERE pesanan_id = :pesanan_id
    ");
    $stmtPaymentUrl->execute([
        'payment_url' => $snap['redirect_url'],
        'pesanan_id' => $pesananId,
    ]);

    // 7. Kosongkan detail_keranjang pelanggan
    $stmtClear = $db->prepare("DELETE FROM detail_keranjang WHERE keranjang_id = :keranjang_id");
    $stmtClear->execute(['keranjang_id' => $keranjangId]);

    $stmtTouch = $db->prepare("UPDATE keranjang SET last_updated = NOW() WHERE id = :id");
    $stmtTouch->execute(['id' => $keranjangId]);

    $db->commit();

    sendJson(true, 'Pesanan berhasil dibuat. Anda akan diarahkan ke halaman pembayaran Midtrans.', [
        'pesanan_id'     => $pesananId,
        'no_invoice'     => $noInvoice,
        'total_harga'    => $totalHarga,
        'status_pesanan' => 'menunggu_pembayaran',
        'payment_type'   => $paymentType,
        'status_bayar'   => 'pending',
        'payment_url'    => $snap['redirect_url'],
    ], 201);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    if (is_array($snap) && !empty($snap['token'])) {
        try {
            midtransCancelTransaction($noInvoice);
        } catch (Throwable $cancelError) {
            error_log('Unable to cancel orphaned Midtrans transaction: ' . $cancelError->getMessage());
        }
    }
    error_log('Online checkout error: ' . $e->getMessage());
    $gatewayAuthError = strpos($e->getMessage(), 'Midtrans HTTP 401:') !== false;
    $message = $gatewayAuthError
        ? 'Midtrans menolak Server Key. Periksa MIDTRANS_SERVER_KEY dan MIDTRANS_IS_PRODUCTION; keranjang Anda tetap tersimpan.'
        : 'Checkout atau pembuatan pembayaran gagal. Keranjang Anda tetap tersimpan; silakan coba lagi.';
    sendJson(false, $message, null, $gatewayAuthError ? 502 : 500);
}