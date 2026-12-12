<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

setApiHeaders('GET, POST, PUT, OPTIONS');

$user = requireLogin();
$db = (new Database())->getConnection();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $db->prepare("
        SELECT id, nama, email, role, no_telp, alamat_default
        FROM users
        WHERE id = :id AND deleted_at IS NULL
        LIMIT 1
    ");
    $stmt->execute(['id' => $user['id']]);
    $profile = $stmt->fetch();

    if (!$profile) {
        sendJson(false, 'Akun tidak ditemukan atau sudah dinonaktifkan.', null, 404);
    }

    sendJson(true, 'Profil berhasil dimuat.', $profile);
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT'], true)) {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

$input = !empty($_POST) ? $_POST : getJsonInput();
$nama = trim((string) ($input['nama'] ?? ''));
$noTelp = trim((string) ($input['no_telp'] ?? ''));
$alamat = trim((string) ($input['alamat_default'] ?? ''));
$passwordLama = (string) ($input['password_lama'] ?? '');
$passwordBaru = (string) ($input['password_baru'] ?? '');

if ($nama === '') {
    sendJson(false, 'Nama lengkap wajib diisi.', null, 400);
}

if ($passwordBaru !== '' && strlen($passwordBaru) < 6) {
    sendJson(false, 'Password baru minimal 6 karakter.', null, 400);
}

try {
    $db->beginTransaction();

    if ($passwordBaru !== '') {
        $stmtPassword = $db->prepare("SELECT password FROM users WHERE id = :id AND deleted_at IS NULL LIMIT 1");
        $stmtPassword->execute(['id' => $user['id']]);
        $account = $stmtPassword->fetch();

        if (!$account || !password_verify($passwordLama, $account['password'])) {
            $db->rollBack();
            sendJson(false, 'Password lama tidak sesuai.', null, 400);
        }
    }

    $sql = "
        UPDATE users
        SET nama = :nama,
            no_telp = :no_telp,
            alamat_default = :alamat_default,
            updated_at = NOW()
    ";

    $params = [
        'nama' => $nama,
        'no_telp' => $noTelp !== '' ? $noTelp : null,
        'alamat_default' => $alamat !== '' ? $alamat : null,
    ];

    if ($passwordBaru !== '') {
        $sql .= ", password = :password";
        $params['password'] = password_hash($passwordBaru, PASSWORD_BCRYPT);
    }

    $sql .= " WHERE id = :id";
    $params['id'] = $user['id'];

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $db->commit();

    $_SESSION['user']['nama'] = $nama;
    $_SESSION['user']['no_telp'] = $noTelp !== '' ? $noTelp : null;
    $_SESSION['user']['alamat_default'] = $alamat !== '' ? $alamat : null;

    sendJson(true, 'Profil berhasil diperbarui.');
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    sendJson(false, 'Gagal memperbarui profil.', null, 500);
}
