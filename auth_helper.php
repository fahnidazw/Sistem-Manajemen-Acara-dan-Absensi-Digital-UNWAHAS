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

function isCurrentRequestHttps(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (!empty($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
}

function normalizeRoleName(string $role): string
{
    $clean = strtolower(trim($role));
    $clean = str_replace(['-', ' '], '_', $clean);
    return $clean;
}

function getRememberSecretKey(?mysqli $koneksi = null): string
{
    $dbName = '';
    if ($koneksi instanceof mysqli) {
        if ($resDb = mysqli_query($koneksi, "SELECT DATABASE() AS dbname")) {
            if ($rowDb = mysqli_fetch_assoc($resDb)) {
                $dbName = (string) ($rowDb['dbname'] ?? '');
            }
        }
    }
    return hash('sha256', 'HADIRA_UNWAHAS_REMEMBER_V1|' . __FILE__ . '|' . BASE_PATH . '|' . $dbName);
}

function setRememberCookie(array $user, ?mysqli $koneksi = null, int $days = 30): void
{
    $userId   = (int) ($user['id'] ?? 0);
    $passHash = (string) ($user['password'] ?? '');
    if ($userId <= 0 || $passHash === '') {
        return;
    }

    $exp    = time() + (max(1, $days) * 86400);
    $secret = getRememberSecretKey($koneksi);
    $data   = $userId . '.' . $exp . '.' . substr(hash('sha256', $passHash), 0, 16);
    $sig    = hash_hmac('sha256', $data, $secret);
    $token  = base64_encode($data . '.' . $sig);

    setcookie('hadira_remember_token', $token, [
        'expires'  => $exp,
        'path'     => '/',
        'secure'   => isCurrentRequestHttps(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clearRememberCookie(): void
{
    setcookie('hadira_remember_token', '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'secure'   => isCurrentRequestHttps(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    unset($_COOKIE['hadira_remember_token']);
}

function restoreSessionFromRememberCookie(): void
{
    if (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
        return;
    }

    $rawCookie = trim((string) ($_COOKIE['hadira_remember_token'] ?? ''));
    if ($rawCookie === '') {
        return;
    }

    $decoded = base64_decode($rawCookie, true);
    if ($decoded === false) {
        clearRememberCookie();
        return;
    }

    $parts = explode('.', $decoded);
    if (count($parts) !== 4) {
        clearRememberCookie();
        return;
    }

    [$userIdStr, $expStr, $pwDigest, $sig] = $parts;
    $userId = (int) $userIdStr;
    $exp    = (int) $expStr;

    if ($userId <= 0 || $exp <= time() || $pwDigest === '' || $sig === '') {
        clearRememberCookie();
        return;
    }

    if (!isset($GLOBALS['koneksi']) || !($GLOBALS['koneksi'] instanceof mysqli)) {
        $connPath = __DIR__ . '/koneksi.php';
        if (is_file($connPath)) {
            require_once $connPath;
        }
    }

    $koneksi = $GLOBALS['koneksi'] ?? null;
    if (!($koneksi instanceof mysqli)) {
        return;
    }

    $stmt = mysqli_prepare(
        $koneksi,
        "SELECT id, name, email, nim_nik, role, password, is_active
         FROM users
         WHERE id = ?
         LIMIT 1"
    );
    if (!$stmt) {
        return;
    }

    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $res  = mysqli_stmt_get_result($stmt);
    $user = mysqli_fetch_assoc($res);
    mysqli_stmt_close($stmt);

    if (!$user || (int) ($user['is_active'] ?? 0) !== 1) {
        clearRememberCookie();
        return;
    }

    $expectedDigest = substr(hash('sha256', (string) ($user['password'] ?? '')), 0, 16);
    if (!hash_equals($expectedDigest, $pwDigest)) {
        clearRememberCookie();
        return;
    }

    $dataToSign  = $userId . '.' . $exp . '.' . $pwDigest;
    $expectedSig = hash_hmac('sha256', $dataToSign, getRememberSecretKey($koneksi));
    if (!hash_equals($expectedSig, $sig)) {
        clearRememberCookie();
        return;
    }

    $normRole = normalizeRoleName((string) ($user['role'] ?? ''));
    if ($normRole === '') {
        clearRememberCookie();
        return;
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['name']    = $user['name'];
    $_SESSION['email']   = $user['email'];
    $_SESSION['nim_nik'] = $user['nim_nik'];
    $_SESSION['role']    = $normRole;
}

restoreSessionFromRememberCookie();

function redirectByRole(string $role): void
{
    $normRole   = normalizeRoleName($role);
    $currentUri = (string) ($_SERVER['PHP_SELF'] ?? '');

    switch ($normRole) {
        case 'super_admin':
        case 'admin':
            $target = baseUrl('admin/dashboard.php');
            if (!str_ends_with($currentUri, '/admin/dashboard.php')) {
                header('Location: ' . $target);
                exit;
            }
            return;
        default:
            if (!str_ends_with($currentUri, '/login.php')) {
                header('Location: ' . baseUrl('login.php'));
                exit;
            }
            return;
    }
}

function requireLogin(): void
{
    if (empty($_SESSION['user_id'])) {
        $currentUri = (string) ($_SERVER['PHP_SELF'] ?? '');
        if (!str_ends_with($currentUri, '/login.php')) {
            header('Location: ' . baseUrl('login.php?error=belum_login'));
            exit;
        }
    }
}

function requireRole(array $allowedRoles): void
{
    requireLogin();
    $role          = normalizeRoleName((string) ($_SESSION['role'] ?? ''));
    $normalizedSet = array_map('normalizeRoleName', $allowedRoles);
    if (!in_array($role, $normalizedSet, true)) {
        http_response_code(403);
        exit('Akses ditolak: Anda tidak memiliki izin untuk halaman ini.');
    }
}
