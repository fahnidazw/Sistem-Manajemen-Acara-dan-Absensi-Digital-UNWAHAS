<?php
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/auth_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . baseUrl('login.php'));
    exit;
}

$loginId  = trim($_POST['login_id'] ?? '');
$password = $_POST['password'] ?? '';
$remember = !empty($_POST['remember']) && (string) $_POST['remember'] === '1';

if ($loginId === '' || $password === '') {
    header('Location: ' . baseUrl('login.php?error=kosong'));
    exit;
}

$sql = "SELECT id, name, email, nim_nik, role, password, is_active
        FROM users
        WHERE email = ? OR nim_nik = ?
        LIMIT 1";

$stmt = mysqli_prepare($koneksi, $sql);
if (!$stmt) {
    header('Location: ' . baseUrl('login.php?error=kredensial'));
    exit;
}

mysqli_stmt_bind_param($stmt, 'ss', $loginId, $loginId);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$user   = mysqli_fetch_assoc($result);
mysqli_stmt_close($stmt);

if (!$user || !password_verify($password, $user['password'])) {
    header('Location: ' . baseUrl('login.php?error=kredensial'));
    exit;
}

if ((int) $user['is_active'] !== 1) {
    clearRememberCookie();
    header('Location: ' . baseUrl('login.php?error=nonaktif'));
    exit;
}

session_regenerate_id(true);
$_SESSION['user_id'] = (int) $user['id'];
$_SESSION['name']    = $user['name'];
$_SESSION['email']   = $user['email'];
$_SESSION['nim_nik'] = $user['nim_nik'];
$_SESSION['role']    = $user['role'];

if ($remember) {
    setRememberCookie($user, $koneksi, 30);
} else {
    clearRememberCookie();
}

$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$logSql = "INSERT INTO log_aktivitas (user_id, aksi, deskripsi, ip_address) VALUES (?, 'LOGIN', 'Pengguna berhasil login ke sistem', ?)";
$logStmt = mysqli_prepare($koneksi, $logSql);
if ($logStmt) {
    mysqli_stmt_bind_param($logStmt, 'is', $_SESSION['user_id'], $ip);
    mysqli_stmt_execute($logStmt);
    mysqli_stmt_close($logStmt);
}

redirectByRole($_SESSION['role']);
