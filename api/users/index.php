<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/auth_middleware.php';

setApiHeaders('GET, POST, OPTIONS');

$db = (new Database())->getConnection();
$method = $_SERVER['REQUEST_METHOD'];
$actingUser = requireLogin();

if ($method === 'GET') {
    $search = trim((string) ($_GET['q'] ?? ''));
    $role = trim((string) ($_GET['role'] ?? ''));

    if (!in_array($actingUser['role'], ['admin', 'karyawan'], true)) {
        sendJson(false, 'Akses ditolak.', null, 403);
    }

    $sql = "
        SELECT id, nama, email, role, no_telp, alamat_default, deleted_at, created_at
        FROM users
        WHERE 1 = 1
    ";
    $params = [];

    if ($actingUser['role'] === 'karyawan') {
        $role = 'pelanggan';
        $sql .= " AND deleted_at IS NULL";
    } elseif (isset($_GET['active']) && $_GET['active'] === '1') {
        $sql .= " AND deleted_at IS NULL";
    }

    if ($role !== '' && in_array($role, ['admin', 'karyawan', 'pelanggan'], true)) {
        $sql .= " AND role = :role";
        $params['role'] = $role;
    }

    if ($search !== '') {
        $sql .= " AND (nama LIKE :search1 OR email LIKE :search2 OR no_telp LIKE :search3)";
        $params['search1'] = "%{$search}%";
        $params['search2'] = "%{$search}%";
        $params['search3'] = "%{$search}%";
    }

    $sql .= " ORDER BY deleted_at IS NULL DESC, nama ASC LIMIT 200";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    sendJson(true, 'Daftar akun berhasil dimuat.', $stmt->fetchAll());
}

if ($method !== 'POST') {
    sendJson(false, 'Metode request tidak diizinkan.', null, 405);
}

requireRole('admin');

$input = !empty($_POST) ? $_POST : getJsonInput();
$action = trim((string) ($input['action'] ?? ''));

try {
    if ($action === 'create') {
        $nama = trim((string) ($input['nama'] ?? ''));
        $email = trim((string) ($input['email'] ?? ''));
        $password = (string) ($input['password'] ?? '');
        $role = trim((string) ($input['role'] ?? 'karyawan'));
        $noTelp = trim((string) ($input['no_telp'] ?? ''));

        if ($nama === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 6) {
            sendJson(false, 'Nama, email, dan password minimal 6 karakter wajib diisi.', null, 400);
        }
        if (!in_array($role, ['admin', 'karyawan', 'pelanggan'], true)) {
            sendJson(false, 'Role akun tidak valid.', null, 400);
        }

        $stmt = $db->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
        $stmt->execute(['email' => $email]);
        if ($stmt->fetch()) {
            sendJson(false, 'Email sudah digunakan.', null, 409);
        }

        $stmt = $db->prepare("
            INSERT INTO users (nama, email, password, role, no_telp, created_at, updated_at)
            VALUES (:nama, :email, :password, :role, :no_telp, NOW(), NOW())
        ");
        $stmt->execute([
            'nama' => $nama,
            'email' => $email,
            'password' => password_hash($password, PASSWORD_BCRYPT),
            'role' => $role,
            'no_telp' => $noTelp !== '' ? $noTelp : null,
        ]);

        sendJson(true, 'Akun berhasil dibuat.', ['id' => (int) $db->lastInsertId()], 201);
    }

    if ($action === 'reset_password') {
        $id = (int) ($input['id'] ?? 0);
        $password = (string) ($input['password'] ?? '');
        if ($id <= 0 || strlen($password) < 6) {
            sendJson(false, 'ID akun dan password baru minimal 6 karakter wajib diisi.', null, 400);
        }
        $stmt = $db->prepare("UPDATE users SET password = :password, updated_at = NOW() WHERE id = :id AND deleted_at IS NULL");
        $stmt->execute(['password' => password_hash($password, PASSWORD_BCRYPT), 'id' => $id]);
        if ($stmt->rowCount() === 0) {
            sendJson(false, 'Akun tidak ditemukan atau sudah dinonaktifkan.', null, 404);
        }
        sendJson(true, 'Password akun berhasil direset.');
    }

    if ($action === 'toggle_active') {
        $id = (int) ($input['id'] ?? 0);
        $active = (bool) ($input['active'] ?? false);
        if ($id <= 0) {
            sendJson(false, 'ID akun tidak valid.', null, 400);
        }
        if ($id === (int) $actingUser['id']) {
            sendJson(false, 'Akun yang sedang login tidak dapat dinonaktifkan.', null, 400);
        }

        $deletedAt = $active ? null : date('Y-m-d H:i:s');
        $stmt = $db->prepare("UPDATE users SET deleted_at = :deleted_at, updated_at = NOW() WHERE id = :id");
        $stmt->execute(['deleted_at' => $deletedAt, 'id' => $id]);
        sendJson(true, $active ? 'Akun berhasil diaktifkan kembali.' : 'Akun berhasil dinonaktifkan.');
    }

    sendJson(false, 'Aksi akun tidak valid.', null, 400);
} catch (Throwable $e) {
    sendJson(false, 'Gagal memproses akun.', null, 500);
}
