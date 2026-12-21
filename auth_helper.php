<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!defined('BASE_URL')) {
    define('BASE_URL', '/Sistem-Manajemen-Acara-dan-Absensi-Digital-UNWAHAS');
}

function baseUrl(string $path = ''): string
{
    $cleanPath = ltrim($path, '/');
    return rtrim(BASE_URL, '/') . ($cleanPath !== '' ? '/' .$cleanPath : '');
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
    $role =$_SESSION['role'] ?? '';
    if (!in_array($role,$allowedRoles, true)) {
        http_response_code(403);
        exit('Akses ditolak: Anda tidak memiliki izin untuk halaman ini.');
    }
}
