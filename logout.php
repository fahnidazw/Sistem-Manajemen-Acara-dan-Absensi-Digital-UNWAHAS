<?php
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/auth_helper.php';

if (!empty($_SESSION['user_id'])) {
    $uid = (int) $_SESSION['user_id'];
    $ip  = $_SERVER['REMOTE_ADDR'] ?? null;

    $logSql = "INSERT INTO log_aktivitas (user_id, aksi, deskripsi, ip_address) VALUES (?, 'LOGOUT', 'Pengguna keluar dari sistem', ?)";
    $stmt = mysqli_prepare($koneksi, $logSql);
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'is', $uid, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

clearRememberCookie();

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

session_destroy();

header('Location: ' . baseUrl('login.php?logout=1'));
exit;
