<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

setApiHeaders('GET, POST, OPTIONS');

$staff = requireRole(['admin', 'karyawan']);
$db = (new Database())->getConnection();

function getShiftExpectedCash(PDO $db, int $shiftId, float $openingCash): float
{
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(p.total_harga), 0)
        FROM pesanan p
        INNER JOIN pembayaran pb ON pb.pesanan_id = p.id
        WHERE p.shift_id = :shift_id
          AND p.status_pesanan <> 'dibatalkan'
          AND pb.status_bayar = 'settlement'
          AND pb.payment_type = 'cash'
    ");
    $stmt->execute(['shift_id' => $shiftId]);
    return $openingCash + (float) $stmt->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        if ($staff['role'] === 'admin') {
            $stmt = $db->query("
                SELECT s.id, s.karyawan_id, u.nama AS nama_karyawan,
                       s.dibuka_pada, s.modal_awal, s.ditutup_pada,
                       s.kas_seharusnya, s.kas_dihitung, s.selisih_kas,
                       s.catatan, s.status_shift,
                       s.modal_awal + COALESCE((
                           SELECT SUM(p.total_harga)
                           FROM pesanan p
                           INNER JOIN pembayaran pb ON pb.pesanan_id = p.id
                           WHERE p.shift_id = s.id
                             AND p.status_pesanan <> 'dibatalkan'
                             AND pb.status_bayar = 'settlement'
                             AND pb.payment_type = 'cash'
                       ), 0) AS kas_teoritis
                FROM kasir_shift s
                INNER JOIN users u ON u.id = s.karyawan_id
                ORDER BY s.dibuka_pada DESC
                LIMIT 100
            ");
            $shifts = $stmt->fetchAll();
            $stmtActive = $db->prepare("
                SELECT id, dibuka_pada, modal_awal, status_shift
                FROM kasir_shift
                WHERE karyawan_id = :karyawan_id AND status_shift = 'berjalan'
                ORDER BY id DESC
                LIMIT 1
            ");
            $stmtActive->execute(['karyawan_id' => $staff['id']]);
            $activeShift = $stmtActive->fetch();
            if ($activeShift) {
                $activeShift['kas_teoritis'] = getShiftExpectedCash(
                    $db,
                    (int) $activeShift['id'],
                    (float) $activeShift['modal_awal']
                );
            }
            sendJson(true, 'Data shift kasir berhasil dimuat.', [
                'active_shift' => $activeShift ?: null,
                'shifts' => $shifts,
            ]);
        }

        $stmt = $db->prepare("
            SELECT id, dibuka_pada, modal_awal, status_shift
            FROM kasir_shift
            WHERE karyawan_id = :karyawan_id AND status_shift = 'berjalan'
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmt->execute(['karyawan_id' => $staff['id']]);
        $shift = $stmt->fetch();
        if ($shift) {
            $shift['kas_teoritis'] = getShiftExpectedCash($db, (int) $shift['id'], (float) $shift['modal_awal']);
        }
        sendJson(true, 'Shift aktif berhasil dimuat.', ['active_shift' => $shift ?: null]);
    } catch (Throwable $e) {
        error_log('Cashier shift load error: ' . $e->getMessage());
        sendJson(false, 'Gagal memuat data shift kasir.', null, 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

$input = !empty($_POST) ? $_POST : getJsonInput();
$action = trim((string) ($input['action'] ?? ''));

if ($action === 'open' && $staff['role'] !== 'karyawan') {
    sendJson(false, 'Hanya karyawan/kasir yang dapat membuka shift.', null, 403);
}

try {
    $db->beginTransaction();

    if ($action === 'open') {
        $openingCash = trim((string) ($input['modal_awal'] ?? ''));
        if (!preg_match('/^\d+$/D', $openingCash)) {
            $db->rollBack();
            sendJson(false, 'Modal awal harus berupa angka Rupiah bulat.', null, 400);
        }

        $stmtUser = $db->prepare("SELECT id FROM users WHERE id = :id FOR UPDATE");
        $stmtUser->execute(['id' => $staff['id']]);
        $stmtActive = $db->prepare("
            SELECT id FROM kasir_shift
            WHERE karyawan_id = :karyawan_id AND status_shift = 'berjalan'
            LIMIT 1 FOR UPDATE
        ");
        $stmtActive->execute(['karyawan_id' => $staff['id']]);
        if ($stmtActive->fetch()) {
            $db->rollBack();
            sendJson(false, 'Anda masih memiliki shift yang berjalan. Tutup shift itu terlebih dahulu.', null, 409);
        }

        $stmtOpen = $db->prepare("
            INSERT INTO kasir_shift (karyawan_id, dibuka_pada, modal_awal, status_shift)
            VALUES (:karyawan_id, NOW(), :modal_awal, 'berjalan')
        ");
        $stmtOpen->execute([
            'karyawan_id' => $staff['id'],
            'modal_awal' => (int) $openingCash,
        ]);
        $shiftId = (int) $db->lastInsertId();
        $db->commit();
        sendJson(true, 'Shift kasir berhasil dibuka.', [
            'shift_id' => $shiftId,
            'modal_awal' => (int) $openingCash,
        ], 201);
    }

    if ($action === 'close') {
        $countedCash = trim((string) ($input['kas_dihitung'] ?? ''));
        $note = trim((string) ($input['catatan'] ?? ''));
        if (!preg_match('/^\d+$/D', $countedCash)) {
            $db->rollBack();
            sendJson(false, 'Kas yang dihitung harus berupa angka Rupiah bulat.', null, 400);
        }

        $stmtShift = $db->prepare("
            SELECT id, modal_awal
            FROM kasir_shift
            WHERE karyawan_id = :karyawan_id AND status_shift = 'berjalan'
            ORDER BY id DESC
            LIMIT 1 FOR UPDATE
        ");
        $stmtShift->execute(['karyawan_id' => $staff['id']]);
        $shift = $stmtShift->fetch();
        if (!$shift) {
            $db->rollBack();
            sendJson(false, 'Tidak ada shift berjalan yang dapat ditutup.', null, 409);
        }

        $expectedCash = getShiftExpectedCash($db, (int) $shift['id'], (float) $shift['modal_awal']);
        $counted = (int) $countedCash;
        $difference = $counted - $expectedCash;
        $stmtClose = $db->prepare("
            UPDATE kasir_shift
            SET ditutup_pada = NOW(),
                kas_seharusnya = :kas_seharusnya,
                kas_dihitung = :kas_dihitung,
                selisih_kas = :selisih_kas,
                catatan = :catatan,
                status_shift = 'ditutup',
                updated_at = NOW()
            WHERE id = :id AND status_shift = 'berjalan'
        ");
        $stmtClose->execute([
            'kas_seharusnya' => $expectedCash,
            'kas_dihitung' => $counted,
            'selisih_kas' => $difference,
            'catatan' => $note !== '' ? $note : null,
            'id' => $shift['id'],
        ]);
        $db->commit();
        sendJson(true, 'Shift kasir berhasil ditutup.', [
            'kas_seharusnya' => $expectedCash,
            'kas_dihitung' => $counted,
            'selisih_kas' => $difference,
        ]);
    }

    $db->rollBack();
    sendJson(false, 'Aksi shift tidak valid.', null, 400);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Cashier shift update error: ' . $e->getMessage());
    sendJson(false, 'Gagal memperbarui shift kasir.', null, 500);
}
