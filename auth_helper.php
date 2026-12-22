<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!defined('BASE_PATH')) {
    define('BASE_PATH', '/Sistem-Manajemen-Acara-dan-Absensi-Digital-UNWAHAS');
}

function baseUrl(string $path = ''): string
{
    $cleanPath = ltrim($path, '/');

    if (defined('BASE_URL') && preg_match('#^https?://#i', (string) BASE_URL)) {
        $base = rtrim((string) BASE_URL, '/');
        return $base . ($cleanPath !== '' ? '/' . $cleanPath : '');
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (!empty($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');

    $scheme = $isHttps ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? '';

    $basePath = rtrim(BASE_PATH, '/');
    $fullPath = $basePath . ($cleanPath !== '' ? '/' . $cleanPath : '');

    if ($host !== '') {
        return $scheme . '://' . $host . $fullPath;
    }

    return $fullPath;
}

function redirectByRole(string $role): void
{
    switch ($role) {
        case 'admin':
            header('Location: ' . baseUrl('admin/dashboard.php'));
            exit;
        case 'petugas':
            header('Location: ' . baseUrl('petugas/dashboard.php'));
            exit;
        case 'peserta':
            header('Location: ' . baseUrl('peserta/acara_saya.php'));
            exit;
        default:
            header('Location: ' . baseUrl('login.php'));
            exit;
    }
}

function requireLogin(): void
{
    if (empty($_SESSION['user_id'])) {
        header('Location: ' . baseUrl('login.php?error=belum_login'));
        exit;
    }
}

function requireRole(array $allowedRoles): void
{
    requireLogin();
    $role = $_SESSION['role'] ?? '';
    if (!in_array($role, $allowedRoles, true)) {
        http_response_code(403);
        exit('Akses ditolak: Anda tidak memiliki izin untuk halaman ini.');
    }
}
