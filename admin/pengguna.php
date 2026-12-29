<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Kelola Akun';
$activeNav = 'pengguna';
$subLabel  = 'Manajemen akun administrator sistem (login wajib email, role mutlak admin)';

$qSearch = trim((string) ($_GET['q'] ?? ''));
$perPage = 15;
$page    = max(1, (int) ($_GET['page'] ?? 1));

function kolomAdaPengguna(mysqli $koneksi, string $table, string $column): bool
{
    $tEsc = mysqli_real_escape_string($koneksi, $table);
    $cEsc = mysqli_real_escape_string($koneksi, $column);
    $res  = mysqli_query($koneksi, "SHOW COLUMNS FROM `{$tEsc}` LIKE '{$cEsc}'");
    return $res && mysqli_num_rows($res) > 0;
}

function tipeKolomStatus(mysqli $koneksi, string $table, string $column): string
{
    $tEsc = mysqli_real_escape_string($koneksi, $table);
    $cEsc = mysqli_real_escape_string($koneksi, $column);
    $res  = mysqli_query($koneksi, "SHOW COLUMNS FROM `{$tEsc}` LIKE '{$cEsc}'");
    if ($res && $row = mysqli_fetch_assoc($res)) {
        return strtolower((string) ($row['Type'] ?? ''));
    }
    return '';
}

function normalisasiStatusDb(string $inputStatus, string $colType): int|string
{
    $s          = strtolower(trim($inputStatus));
    $isNonaktif = in_array($s, ['nonaktif', 'non-aktif', 'non_aktif', 'inactive', 'blokir', '0', 'false'], true);

    if (str_contains($colType, 'int') || str_contains($colType, 'tinyint') || str_contains($colType, 'bit')) {
        return $isNonaktif ? 0 : 1;
    }

    return $isNonaktif ? 'nonaktif' : 'aktif';
}

function statusAdalahNonaktif($rawVal): bool
{
    if (is_bool($rawVal)) {
        return !$rawVal;
    }
    if (is_numeric($rawVal)) {
        return (int) $rawVal === 0;
    }
    $s = strtolower(trim((string) $rawVal));
    return in_array($s, ['nonaktif', 'non-aktif', 'non_aktif', 'inactive', 'blokir', 'disabled', '0', 'false'], true);
}

$colNama   = kolomAdaPengguna($koneksi, 'users', 'name') ? 'name' : (kolomAdaPengguna($koneksi, 'users', 'nama') ? 'nama' : 'name');
$colEmail  = kolomAdaPengguna($koneksi, 'users', 'email') ? 'email' : (kolomAdaPengguna($koneksi, 'users', 'username') ? 'username' : 'email');
$colNimNik = kolomAdaPengguna($koneksi, 'users', 'nim_nik') ? 'nim_nik' : '';
$colRole   = kolomAdaPengguna($koneksi, 'users', 'role') ? 'role' : '';
$colPass   = kolomAdaPengguna($koneksi, 'users', 'password') ? 'password' : '';

$colStatus = '';
foreach (['status', 'is_active', 'aktif'] as $candSt) {
    if (kolomAdaPengguna($koneksi, 'users', $candSt)) {
        $colStatus = $candSt;
        break;
    }
}
$statusColType = $colStatus !== '' ? tipeKolomStatus($koneksi, 'users', $colStatus) : '';

$flash = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['act'] ?? '';

    if ($act === 'simpan_pengguna') {
        $editId   = (int) ($_POST['id'] ?? 0);
        $nama     = trim((string) ($_POST['nama'] ?? ''));
        $email    = strtolower(trim((string) ($_POST['email'] ?? '')));
        $nimNik   = trim((string) ($_POST['nim_nik'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        // Role mutlak 'admin'
        $roleDipakai = 'admin';

        // Akun baru otomatis aktif; edit mengikuti pilihan status
        $statusInput = ($editId <= 0) ? 'aktif' : (string) ($_POST['status'] ?? 'aktif');
        $statusDbVal = normalisasiStatusDb($statusInput, $statusColType);

        // Cek duplikat email sebelum eksekusi query
        $isDuplicate = false;
        if ($email !== '') {
            $sqlDup = ($editId > 0)
                ? "SELECT id FROM users WHERE LOWER(`{$colEmail}`) = ? AND id <> ? LIMIT 1"
                : "SELECT id FROM users WHERE LOWER(`{$colEmail}`) = ? LIMIT 1";

            $stmtDup = mysqli_prepare($koneksi, $sqlDup);
            if ($stmtDup) {
                if ($editId > 0) {
                    mysqli_stmt_bind_param($stmtDup, 'si', $email, $editId);
                } else {
                    mysqli_stmt_bind_param($stmtDup, 's', $email);
                }
                mysqli_stmt_execute($stmtDup);
                $resDup = mysqli_stmt_get_result($stmtDup);
                if ($resDup && mysqli_num_rows($resDup) > 0) {
                    $isDuplicate = true;
                }
                mysqli_stmt_close($stmtDup);
            }
        }

        if ($nama === '') {
            $flash = [
                'type'  => 'error',
                'title' => 'Data Belum Lengkap',
                'msg'   => 'Nama lengkap wajib diisi.',
            ];
        } elseif ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $flash = [
                'type'  => 'error',
                'title' => 'Email Tidak Valid',
                'msg'   => 'Wajib memasukkan alamat email yang valid (tidak boleh username).',
            ];
        } elseif ($isDuplicate) {
            $flash = [
                'type'  => 'error',
                'title' => 'Email Sudah Terdaftar',
                'msg'   => 'Akun dengan email "' . $email . '" sudah terdaftar. Gunakan email lain.',
            ];
        } elseif ($editId <= 0 && $colPass !== '' && strlen($password) < 4) {
            $flash = [
                'type'  => 'error',
                'title' => 'Password Terlalu Pendek',
                'msg'   => 'Password akun baru minimal 4 karakter.',
            ];
        } else {
            try {
                if ($editId > 0) {
                    $sets   = ["`{$colNama}` = ?", "`{$colEmail}` = ?"];
                    $types  = "ss";
                    $params = [$nama, $email];

                    if ($colNimNik !== '') {
                        $sets[]   = "`{$colNimNik}` = ?";
                        $types   .= "s";
                        $params[] = $nimNik;
                    }
                    if ($colRole !== '') {
                        $sets[]   = "`{$colRole}` = ?";
                        $types   .= "s";
                        $params[] = $roleDipakai;
                    }
                    if ($colStatus !== '') {
                        $sets[]   = "`{$colStatus}` = ?";
                        $types   .= is_int($statusDbVal) ? "i" : "s";
                        $params[] = $statusDbVal;
                    }
                    if ($colPass !== '' && $password !== '') {
                        $sets[]   = "`{$colPass}` = ?";
                        $types   .= "s";
                        $params[] = password_hash($password, PASSWORD_DEFAULT);
                    }

                    $types   .= "i";
                    $params[] = $editId;

                    $sqlUp  = "UPDATE users SET " . implode(", ", $sets) . " WHERE id = ?";
                    $stmtUp = mysqli_prepare($koneksi, $sqlUp);
                    if ($stmtUp) {
                        mysqli_stmt_bind_param($stmtUp, $types, ...$params);
                        $ok = mysqli_stmt_execute($stmtUp);
                        mysqli_stmt_close($stmtUp);

                        $flash = $ok
                            ? ['type' => 'success', 'title' => 'Akun Diperbarui', 'msg' => 'Data dan status akun "' . $nama . '" berhasil disimpan.']
                            : ['type' => 'error', 'title' => 'Gagal Memperbarui', 'msg' => 'Terjadi kesalahan saat memperbarui akun.'];
                    }
                } else {
                    $cols   = ["`{$colNama}`", "`{$colEmail}`"];
                    $phs    = ["?", "?"];
                    $types  = "ss";
                    $params = [$nama, $email];

                    if ($colNimNik !== '') {
                        $cols[]   = "`{$colNimNik}`";
                        $phs[]    = "?";
                        $types   .= "s";
                        $params[] = $nimNik;
                    }
                    if ($colRole !== '') {
                        $cols[]   = "`{$colRole}`";
                        $phs[]    = "?";
                        $types   .= "s";
                        $params[] = $roleDipakai;
                    }
                    if ($colStatus !== '') {
                        $cols[]   = "`{$colStatus}`";
                        $phs[]    = "?";
                        $types   .= is_int($statusDbVal) ? "i" : "s";
                        $params[] = $statusDbVal;
                    }
                    if ($colPass !== '') {
                        $cols[]   = "`{$colPass}`";
                        $phs[]    = "?";
                        $types   .= "s";
                        $params[] = password_hash($password, PASSWORD_DEFAULT);
                    }

                    $sqlIns  = "INSERT INTO users (" . implode(", ", $cols) . ") VALUES (" . implode(", ", $phs) . ")";
                    $stmtIns = mysqli_prepare($koneksi, $sqlIns);
                    if ($stmtIns) {
                        mysqli_stmt_bind_param($stmtIns, $types, ...$params);
                        $ok = mysqli_stmt_execute($stmtIns);
                        mysqli_stmt_close($stmtIns);

                        $flash = $ok
                            ? ['type' => 'success', 'title' => 'Akun Ditambahkan', 'msg' => 'Akun admin "' . $nama . '" berhasil dibuat dengan status Aktif.']
                            : ['type' => 'error', 'title' => 'Gagal Menambah', 'msg' => 'Terjadi kesalahan saat membuat akun baru.'];
                    }
                }
            } catch (mysqli_sql_exception $e) {
                if ((int) $e->getCode() === 1062) {
                    $flash = [
                        'type'  => 'error',
                        'title' => 'Email Sudah Terdaftar',
                        'msg'   => 'Email "' . $email . '" sudah terdaftar di sistem.',
                    ];
                } else {
                    $flash = [
                        'type'  => 'error',
                        'title' => 'Gagal Menyimpan Data',
                        'msg'   => 'Terjadi kesalahan database saat menyimpan akun.',
                    ];
                }
            }
        }
    } elseif ($act === 'hapus_pengguna') {
        $delId = (int) ($_POST['id'] ?? 0);
        $myId  = (int) ($_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);

        if ($delId <= 0) {
            $flash = ['type' => 'error', 'title' => 'ID Tidak Valid', 'msg' => 'Akun tidak ditemukan.'];
        } elseif ($myId > 0 && $delId === $myId) {
            $flash = ['type' => 'error', 'title' => 'Tidak Diizinkan', 'msg' => 'Anda tidak dapat menghapus akun yang sedang digunakan.'];
        } else {
            try {
                $stmtDel = mysqli_prepare($koneksi, "DELETE FROM users WHERE id = ?");
                if ($stmtDel) {
                    mysqli_stmt_bind_param($stmtDel, 'i', $delId);
                    $ok = mysqli_stmt_execute($stmtDel);
                    mysqli_stmt_close($stmtDel);
                    $flash = $ok
                        ? ['type' => 'success', 'title' => 'Akun Dihapus', 'msg' => 'Akun pengguna berhasil dihapus.']
                        : ['type' => 'error', 'title' => 'Gagal Menghapus', 'msg' => 'Akun tidak dapat dihapus karena masih terhubung dengan data lain.'];
                }
            } catch (mysqli_sql_exception $e) {
                $flash = ['type' => 'error', 'title' => 'Gagal Menghapus', 'msg' => 'Akun tidak dapat dihapus karena masih terhubung dengan data lain.'];
            }
        }
    }
}

$selNama   = "`{$colNama}` AS nama_tampil";
$selEmail  = "`{$colEmail}` AS email_tampil";
$selNim    = $colNimNik !== '' ? "`{$colNimNik}` AS nim_tampil" : "'' AS nim_tampil";
$selRole   = $colRole !== '' ? "`{$colRole}` AS role_tampil" : "'admin' AS role_tampil";
$selStatus = $colStatus !== '' ? "`{$colStatus}` AS status_tampil" : "'aktif' AS status_tampil";

$whereParts = [];
$typesL     = '';
$paramsL    = [];

if ($colRole !== '') {
    $whereParts[] = "LOWER(COALESCE(`{$colRole}`, 'admin')) <> 'peserta'";
}

if ($qSearch !== '') {
    $searchOr = [
        "COALESCE(`{$colNama}`, '') LIKE ?",
        "COALESCE(`{$colEmail}`, '') LIKE ?",
    ];
    $typesL   .= 'ss';
    $like      = '%' . $qSearch . '%';
    $paramsL[] = $like;
    $paramsL[] = $like;

    if ($colNimNik !== '') {
        $searchOr[] = "COALESCE(`{$colNimNik}`, '') LIKE ?";
        $typesL    .= 's';
        $paramsL[]  = $like;
    }
    $whereParts[] = '(' . implode(' OR ', $searchOr) . ')';
}

$whereSql = !empty($whereParts) ? ('WHERE ' . implode(' AND ', $whereParts)) : '';

$sqlCount     = "SELECT COUNT(*) AS total FROM users {$whereSql}";
$totalRecords = 0;

if (!empty($paramsL)) {
    $stmtCnt = mysqli_prepare($koneksi, $sqlCount);
    if ($stmtCnt) {
        mysqli_stmt_bind_param($stmtCnt, $typesL, ...$paramsL);
        mysqli_stmt_execute($stmtCnt);
        $resCnt = mysqli_stmt_get_result($stmtCnt);
        if ($rowCnt = mysqli_fetch_assoc($resCnt)) {
            $totalRecords = (int) $rowCnt['total'];
        }
        mysqli_stmt_close($stmtCnt);
    }
} else {
    if ($resCnt = mysqli_query($koneksi, $sqlCount)) {
        if ($rowCnt = mysqli_fetch_assoc($resCnt)) {
            $totalRecords = (int) $rowCnt['total'];
        }
    }
}

$totalPages = max(1, (int) ceil($totalRecords / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$isExportOrPrint = (isset($_GET['export']) && $_GET['export'] === 'excel')
    || (isset($_GET['print_view']) && $_GET['print_view'] === '1');

$limitSql = $isExportOrPrint ? '' : "LIMIT {$perPage} OFFSET {$offset}";

$sqlList  = "SELECT id, {$selNama}, {$selEmail}, {$selNim}, {$selRole}, {$selStatus} FROM users {$whereSql} ORDER BY id DESC {$limitSql}";
$userList = [];

if (!empty($paramsL)) {
    $stmtU = mysqli_prepare($koneksi, $sqlList);
    if ($stmtU) {
        mysqli_stmt_bind_param($stmtU, $typesL, ...$paramsL);
        mysqli_stmt_execute($stmtU);
        $resU = mysqli_stmt_get_result($stmtU);
        while ($rU = mysqli_fetch_assoc($resU)) {
            $userList[] = $rU;
        }
        mysqli_stmt_close($stmtU);
    }
} else {
    if ($resU = mysqli_query($koneksi, $sqlList)) {
        while ($rU = mysqli_fetch_assoc($resU)) {
            $userList[] = $rU;
        }
    }
}

function renderLaporanPenggunaHtml(array $rows, string $qSearch, bool $autoPrint = false): string
{
    $totalUser  = count($rows);
    $filterText = $qSearch !== '' ? 'Kata kunci: "' . htmlspecialchars($qSearch, ENT_QUOTES, 'UTF-8') . '"' : 'Semua Akun Admin';

    $html  = "<!DOCTYPE html><html><head><meta charset=\"UTF-8\">";
    $html .= "<title>Laporan Kelola Akun - UNWAHAS</title>";
    $html .= "<style>
        body { font-family: Calibri, Arial, sans-serif; color: #0f172a; margin: 24px; background: #ffffff; }
        .sheet-wrap { max-width: 1040px; margin: 0 auto; }
        .data-table { border-collapse: collapse; width: 100%; font-size: 10pt; }
        .title-cell { font-size: 15pt; font-weight: bold; color: #065f46; text-align: center; padding: 8px 6px 2px 6px; }
        .subtitle-cell { font-size: 10pt; color: #475569; text-align: center; padding: 2px 6px 12px 6px; }
        .meta-cell-lbl { font-weight: bold; color: #0f172a; padding: 3px 6px 3px 0; width: 130px; }
        .meta-cell-val { color: #1e293b; padding: 3px 6px; }
        .spacer-row td { height: 10px; border: none; }
        .data-table th.col-hdr {
            background-color: #047857;
            color: #ffffff;
            font-weight: bold;
            border: 1px solid #065f46;
            padding: 8px 9px;
            text-align: left;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .data-table th.col-hdr.center { text-align: center; }
        .data-table td.cell-item {
            border: 1px solid #cbd5e1;
            padding: 7px 9px;
            vertical-align: top;
        }
        .data-table td.center { text-align: center; }
        .data-table tr.zebra td.cell-item { background-color: #f8fafc; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .role-tag { background-color: #d1fae5; color: #065f46; font-weight: bold; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .footer-note { margin-top: 12px; font-size: 9pt; color: #64748b; }
        .print-toolbar { margin-bottom: 16px; display: flex; gap: 8px; justify-content: flex-end; }
        .btn-p { background: #047857; color: #fff; border: 0; padding: 8px 14px; border-radius: 8px; font-weight: bold; cursor: pointer; font-size: 12px; }
        .btn-c { background: #e2e8f0; color: #1e293b; border: 0; padding: 8px 14px; border-radius: 8px; font-weight: bold; cursor: pointer; font-size: 12px; }
        @media print {
            body { margin: 12px; }
            .no-print-bar { display: none !important; }
            @page { size: A4 landscape; margin: 10mm; }
        }
    </style></head><body><div class=\"sheet-wrap\">";

    if ($autoPrint) {
        $html .= "<div class=\"print-toolbar no-print-bar\">
            <button type=\"button\" class=\"btn-p\" onclick=\"window.print()\">Cetak / Simpan PDF</button>
            <button type=\"button\" class=\"btn-c\" onclick=\"window.close()\">Tutup</button>
        </div>";
    }

    $html .= "<table class=\"data-table\">";
    $html .= "<tr><td colspan=\"6\" class=\"title-cell\">LAPORAN DATA AKUN ADMIN — UNWAHAS</td></tr>";
    $html .= "<tr><td colspan=\"6\" class=\"subtitle-cell\">Daftar Akun Pengelola Sistem (Login Email, Role Mutlak: Admin)</td></tr>";
    $html .= "<tr><td class=\"meta-cell-lbl\">Filter Aktif</td><td colspan=\"5\" class=\"meta-cell-val\">: {$filterText}</td></tr>";
    $html .= "<tr><td class=\"meta-cell-lbl\">Total Akun</td><td colspan=\"5\" class=\"meta-cell-val\">: <strong>{$totalUser} Akun</strong></td></tr>";
    $html .= "<tr class=\"spacer-row\"><td colspan=\"6\"></td></tr>";

    $html .= "<thead><tr>
                <th class=\"col-hdr center\" style=\"width:45px;\">No</th>
                <th class=\"col-hdr\">Nama Lengkap</th>
                <th class=\"col-hdr\">Email</th>
                <th class=\"col-hdr center\" style=\"width:140px;\">NIM / NIK</th>
                <th class=\"col-hdr center\" style=\"width:110px;\">Role</th>
                <th class=\"col-hdr center\" style=\"width:110px;\">Status</th>
              </tr></thead><tbody>";

    if (empty($rows)) {
        $html .= "<tr><td colspan=\"6\" class=\"cell-item center\">Tidak ada data akun yang sesuai.</td></tr>";
    } else {
        $no = 1;
        foreach ($rows as $idx => $rw) {
            $rowCls   = ($idx % 2 === 1) ? ' class="zebra"' : '';
            $isNonAkt = statusAdalahNonaktif($rw['status_tampil'] ?? 'aktif');
            $stTxt    = $isNonAkt ? 'Nonaktif' : 'Aktif';
            $html    .= "<tr{$rowCls}>";
            $html    .= "<td class=\"cell-item center\">" . ($no++) . "</td>";
            $html    .= "<td class=\"cell-item\"><strong>" . htmlspecialchars($rw['nama_tampil'] ?: '-', ENT_QUOTES, 'UTF-8') . "</strong></td>";
            $html    .= "<td class=\"cell-item\">" . htmlspecialchars($rw['email_tampil'] ?: '-', ENT_QUOTES, 'UTF-8') . "</td>";
            $html    .= "<td class=\"cell-item center\">" . htmlspecialchars($rw['nim_tampil'] ?: '-', ENT_QUOTES, 'UTF-8') . "</td>";
            $html    .= "<td class=\"cell-item center role-tag\">admin</td>";
            $html    .= "<td class=\"cell-item center\">" . htmlspecialchars($stTxt, ENT_QUOTES, 'UTF-8') . "</td>";
            $html    .= "</tr>";
        }
    }

    $html .= "</tbody></table>";
    $html .= "<div class=\"footer-note\">Dicetak pada: " . htmlspecialchars(date('d M Y H:i:s'), ENT_QUOTES, 'UTF-8') . "</div>";
    $html .= "</div>";

    if ($autoPrint) {
        $html .= "<script>window.addEventListener('load', function(){ setTimeout(function(){ window.print(); }, 200); });</script>";
    }

    $html .= "</body></html>";
    return $html;
}

$queryParams = [];
if ($qSearch !== '') {
    $queryParams['q'] = $qSearch;
}

function buildPenggunaPageUrl(int $targetPage, array $baseParams): string
{
    $params         = $baseParams;
    $params['page'] = $targetPage;
    return 'pengguna.php?' . http_build_query($params);
}

$excelUrl = '?' . http_build_query(array_merge($queryParams, ['export' => 'excel']));
$printUrl = '?' . http_build_query(array_merge($queryParams, ['print_view' => '1']));

if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    $filename = 'laporan_kelola_akun_' . date('Ymd_His') . '.xls';
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    echo renderLaporanPenggunaHtml($userList, $qSearch, false);
    exit;
}

if (isset($_GET['print_view']) && $_GET['print_view'] === '1') {
    header('Content-Type: text/html; charset=UTF-8');
    echo renderLaporanPenggunaHtml($userList, $qSearch, true);
    exit;
}

require_once __DIR__ . '/../header.php';
?>

<style>
    .soft-top-strip {
        background: linear-gradient(110deg, #ecfdf5 0%, #f0fdfa 55%, #f7fee7 100%);
    }
</style>

<div class="soft-top-strip rounded-2xl border border-emerald-200/70 p-4 sm:p-6 mb-5 shadow-2xs">
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div class="min-w-0">
            <div class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white border border-emerald-200 text-[11px] font-bold text-emerald-800">
                <span class="w-2 h-2 rounded-full bg-emerald-600"></span>
                Manajemen Akun • HadirAcara UNWAHAS
            </div>
            <h2 class="text-xl sm:text-2xl font-extrabold text-slate-900 mt-2 break-words">
                Kelola Akun Pengguna
            </h2>
            <p class="text-xs sm:text-sm text-slate-600 mt-0.5">
                Login wajib menggunakan <strong>email</strong>, role akun mutlak <strong>admin</strong>, dan akun baru otomatis <strong>Aktif</strong>.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <span class="px-3.5 py-2 rounded-xl bg-white border border-slate-200 text-xs font-bold text-slate-700">
                <?= $totalRecords ?> Akun
            </span>

            <button type="button" onclick="bukaModalPengguna()"
                    class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition cursor-pointer">
                <span>+ Tambah Akun</span>
            </button>

            <div class="relative">
                <button type="button" onclick="togglePenggunaExportMenu()"
                        class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-white hover:bg-emerald-50 text-emerald-800 border border-emerald-200 text-xs sm:text-sm font-bold transition cursor-pointer">
                    <span>Print / Download</span>
                    <span>▾</span>
                </button>

                <div id="menu-pengguna-export"
                     class="hidden absolute right-0 mt-2 w-56 rounded-2xl bg-white border border-slate-200 shadow-lg py-1.5 z-30">
                    <a href="<?= htmlspecialchars($printUrl, ENT_QUOTES, 'UTF-8') ?>"
                       target="_blank"
                       rel="noopener"
                       onclick="tutupPenggunaExportMenu()"
                       class="w-full text-left px-4 py-2.5 text-xs sm:text-sm font-semibold text-slate-700 hover:bg-emerald-50 hover:text-emerald-800 flex items-center justify-between">
                        <span>Print / Simpan PDF</span>
                        <span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-slate-100 text-slate-600">PDF</span>
                    </a>
                    <a href="<?= htmlspecialchars($excelUrl, ENT_QUOTES, 'UTF-8') ?>"
                       onclick="tutupPenggunaExportMenu()"
                       class="w-full text-left px-4 py-2.5 text-xs sm:text-sm font-semibold text-slate-700 hover:bg-emerald-50 hover:text-emerald-800 flex items-center justify-between">
                        <span>Download Excel</span>
                        <span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800">.XLS</span>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($flash): ?>
    <?php
    $isOk   = ($flash['type'] === 'success');
    $boxCls = $isOk ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-rose-50 border-rose-200 text-rose-900';
    $tagCls = $isOk ? 'bg-emerald-700 text-white' : 'bg-rose-700 text-white';
    ?>
    <div class="rounded-2xl border p-4 mb-5 flex items-center gap-2.5 <?= $boxCls ?>">
        <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold shrink-0 <?= $tagCls ?>">
            <?= htmlspecialchars($flash['title'], ENT_QUOTES, 'UTF-8') ?>
        </span>
        <p class="text-xs sm:text-sm font-medium break-words">
            <?= htmlspecialchars($flash['msg'], ENT_QUOTES, 'UTF-8') ?>
        </p>
    </div>
<?php endif; ?>

<div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-2xs">
    <form method="GET" action="pengguna.php" class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 mb-5">
        <div class="flex flex-col sm:flex-row gap-2.5 flex-1">
            <input type="text" name="q" value="<?= htmlspecialchars($qSearch, ENT_QUOTES, 'UTF-8') ?>"
                   placeholder="Cari nama, email, atau NIM/NIK..."
                   class="flex-1 px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
        </div>

        <div class="flex items-center gap-2">
            <button type="submit"
                    class="px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition cursor-pointer">
                Cari
            </button>
            <?php if ($qSearch !== ''): ?>
                <a href="pengguna.php"
                   class="px-3.5 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs sm:text-sm font-semibold transition">
                    Reset
                </a>
            <?php endif; ?>
        </div>
    </form>

    <div class="overflow-x-auto -mx-4 sm:mx-0">
        <div class="inline-block min-w-full align-middle px-4 sm:px-0">
            <table class="w-full text-left border-collapse text-xs sm:text-sm">
                <thead>
                    <tr class="border-b border-slate-200 text-[11px] uppercase text-slate-500 bg-slate-50/80">
                        <th class="py-3 px-3 w-12">No</th>
                        <th class="py-3 px-3">Nama</th>
                        <th class="py-3 px-3">Email</th>
                        <th class="py-3 px-3">NIM / NIK</th>
                        <th class="py-3 px-3 text-center">Role</th>
                        <th class="py-3 px-3 text-center">Status</th>
                        <th class="py-3 px-3 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($userList)): ?>
                        <tr>
                            <td colspan="7" class="py-8 px-4 text-center text-slate-500">
                                Belum ada data akun admin yang ditemukan.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php $noU = $offset + 1; foreach ($userList as $u): ?>
                            <?php
                            $isNonAkt = statusAdalahNonaktif($u['status_tampil'] ?? 'aktif');
                            $stLabel  = $isNonAkt ? 'nonaktif' : 'aktif';
                            $payload  = htmlspecialchars((string) json_encode([
                                'id'      => (int) $u['id'],
                                'nama'    => (string) ($u['nama_tampil'] ?? ''),
                                'email'   => (string) ($u['email_tampil'] ?? ''),
                                'nim_nik' => (string) ($u['nim_tampil'] ?? ''),
                                'role'    => 'admin',
                                'status'  => $stLabel,
                            ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                            ?>
                            <tr class="hover:bg-slate-50/70 transition">
                                <td class="py-3 px-3 text-slate-500 whitespace-nowrap"><?= $noU++ ?></td>
                                <td class="py-3 px-3 font-semibold text-slate-900">
                                    <?= htmlspecialchars($u['nama_tampil'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td class="py-3 px-3 text-slate-700">
                                    <?= htmlspecialchars($u['email_tampil'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td class="py-3 px-3 font-mono text-xs text-slate-600 whitespace-nowrap">
                                    <?= htmlspecialchars($u['nim_tampil'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td class="py-3 px-3 text-center whitespace-nowrap">
                                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200/80">
                                        admin
                                    </span>
                                </td>
                                <td class="py-3 px-3 text-center whitespace-nowrap">
                                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold border <?= $isNonAkt ? 'bg-rose-50 text-rose-800 border-rose-200/80' : 'bg-sky-50 text-sky-800 border-sky-200/80' ?>">
                                        <?= $isNonAkt ? 'Nonaktif' : 'Aktif' ?>
                                    </span>
                                </td>
                                <td class="py-3 px-3 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1.5">
                                        <button type="button" data-user="<?= $payload ?>" onclick="editPenggunaDariTombol(this)"
                                                class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold transition cursor-pointer">
                                            Edit
                                        </button>
                                        <form method="POST" class="inline" onsubmit="return confirm('Hapus akun ini?');">
                                            <input type="hidden" name="act" value="hapus_pengguna">
                                            <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                            <button type="submit"
                                                    class="px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-bold transition cursor-pointer">
                                                Hapus
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($totalPages > 1): ?>
        <?php
        $startShow = $totalRecords > 0 ? ($offset + 1) : 0;
        $endShow   = min($offset + $perPage, $totalRecords);
        $winStart  = max(1, $page - 2);
        $winEnd    = min($totalPages, $page + 2);
        ?>
        <div class="mt-5 pt-4 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="text-xs text-slate-500">
                Menampilkan <strong class="text-slate-800"><?= $startShow ?>–<?= $endShow ?></strong> dari <strong class="text-slate-800"><?= $totalRecords ?></strong> akun (maks. 15 per halaman)
            </div>

            <nav class="flex flex-wrap items-center gap-1.5" aria-label="Pagination Kelola Akun">
                <?php if ($page > 1): ?>
                    <a href="<?= htmlspecialchars(buildPenggunaPageUrl($page - 1, $queryParams), ENT_QUOTES, 'UTF-8') ?>"
                       class="px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-emerald-50 text-slate-700 hover:text-emerald-800 border border-slate-200 text-xs font-bold transition">
                        ← Sebelumnya
                    </a>
                <?php else: ?>
                    <span class="px-3 py-1.5 rounded-xl bg-slate-50 text-slate-400 border border-slate-200/70 text-xs font-semibold cursor-not-allowed">
                        ← Sebelumnya
                    </span>
                <?php endif; ?>

                <?php for ($p = $winStart; $p <= $winEnd; $p++): ?>
                    <?php if ($p === $page): ?>
                        <span class="px-3 py-1.5 rounded-xl bg-emerald-700 text-white border border-emerald-700 text-xs font-extrabold shadow-2xs">
                            <?= $p ?>
                        </span>
                    <?php else: ?>
                        <a href="<?= htmlspecialchars(buildPenggunaPageUrl($p, $queryParams), ENT_QUOTES, 'UTF-8') ?>"
                           class="px-3 py-1.5 rounded-xl bg-white hover:bg-emerald-50 text-slate-700 hover:text-emerald-800 border border-slate-200 text-xs font-bold transition">
                            <?= $p ?>
                        </a>
                    <?php endif; ?>
                <?php endfor; ?>

                <?php if ($page < $totalPages): ?>
                    <a href="<?= htmlspecialchars(buildPenggunaPageUrl($page + 1, $queryParams), ENT_QUOTES, 'UTF-8') ?>"
                       class="px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-emerald-50 text-slate-700 hover:text-emerald-800 border border-slate-200 text-xs font-bold transition">
                        Selanjutnya →
                    </a>
                <?php else: ?>
                    <span class="px-3 py-1.5 rounded-xl bg-slate-50 text-slate-400 border border-slate-200/70 text-xs font-semibold cursor-not-allowed">
                        Selanjutnya →
                    </span>
                <?php endif; ?>
            </nav>
        </div>
    <?php endif; ?>
</div>

<div id="modalPengguna" class="hidden fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl border border-slate-200 w-full max-w-md overflow-hidden shadow-xl">
        <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
            <h3 id="judulModalPengguna" class="text-base font-extrabold text-slate-900">Tambah Akun Admin</h3>
            <button type="button" onclick="tutupModalPengguna()" class="text-slate-400 hover:text-slate-700 text-xs font-bold cursor-pointer">✕</button>
        </div>

        <form method="POST">
            <input type="hidden" name="act" value="simpan_pengguna">
            <input type="hidden" name="id" id="pgId" value="0">

            <div class="p-5 space-y-3 text-xs sm:text-sm">
                <div>
                    <label class="block text-[11px] font-bold uppercase text-slate-600 mb-1">Nama Lengkap *</label>
                    <input type="text" name="nama" id="pgNama" required placeholder="Nama lengkap admin"
                           class="w-full px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>

                <div>
                    <label class="block text-[11px] font-bold uppercase text-slate-600 mb-1">Email *</label>
                    <input type="email" name="email" id="pgEmail" required placeholder="nama@unwahas.ac.id"
                           class="w-full px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>

                <div>
                    <label class="block text-[11px] font-bold uppercase text-slate-600 mb-1">NIM / NIK</label>
                    <input type="text" name="nim_nik" id="pgNimNik" placeholder="Opsional"
                           class="w-full px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>

                <div>
                    <label class="block text-[11px] font-bold uppercase text-slate-600 mb-1">Role (Mutlak)</label>
                    <div class="w-full px-3.5 py-2 rounded-xl border border-emerald-200 bg-emerald-50/70 text-emerald-900 font-bold">
                        admin
                    </div>
                </div>

                <div id="wrapStatusEdit" class="hidden">
                    <label class="block text-[11px] font-bold uppercase text-slate-600 mb-1">Status Akun</label>
                    <select name="status" id="pgStatus"
                            class="w-full px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                        <option value="aktif">Aktif</option>
                        <option value="nonaktif">Nonaktif</option>
                    </select>
                </div>

                <div>
                    <label class="block text-[11px] font-bold uppercase text-slate-600 mb-1">
                        Password <span id="pgPassHint" class="normal-case font-normal text-slate-400">(wajib untuk akun baru)</span>
                    </label>
                    <input type="password" name="password" id="pgPassword" placeholder="Minimal 4 karakter"
                           class="w-full px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
            </div>

            <div class="px-5 py-3.5 bg-slate-50 border-t border-slate-200 flex justify-end gap-2">
                <button type="button" onclick="tutupModalPengguna()" class="px-4 py-2 rounded-xl bg-white border border-slate-200 text-slate-700 text-xs sm:text-sm font-bold cursor-pointer">
                    Batal
                </button>
                <button type="submit" class="px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-extrabold cursor-pointer">
                    Simpan
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function togglePenggunaExportMenu() {
    const menu = document.getElementById('menu-pengguna-export');
    if (menu) menu.classList.toggle('hidden');
}

function tutupPenggunaExportMenu() {
    const menu = document.getElementById('menu-pengguna-export');
    if (menu) menu.classList.add('hidden');
}

document.addEventListener('click', function (e) {
    const menu = document.getElementById('menu-pengguna-export');
    if (!menu) return;
    if (!e.target.closest('#menu-pengguna-export') && !e.target.closest('button[onclick="togglePenggunaExportMenu()"]')) {
        menu.classList.add('hidden');
    }
});

function bukaModalPengguna() {
    document.getElementById('judulModalPengguna').textContent = 'Tambah Akun Admin';
    document.getElementById('pgId').value = '0';
    document.getElementById('pgNama').value = '';
    document.getElementById('pgEmail').value = '';
    document.getElementById('pgNimNik').value = '';
    document.getElementById('pgStatus').value = 'aktif';
    document.getElementById('wrapStatusEdit').classList.add('hidden');
    document.getElementById('pgPassword').value = '';
    document.getElementById('pgPassword').required = true;
    document.getElementById('pgPassHint').textContent = '(wajib untuk akun baru)';
    document.getElementById('modalPengguna').classList.remove('hidden');
}

function editPenggunaDariTombol(btn) {
    let d = {};
    try { d = JSON.parse(btn.getAttribute('data-user') || '{}'); } catch (e) {}
    document.getElementById('judulModalPengguna').textContent = 'Edit Akun Admin';
    document.getElementById('pgId').value = String(d.id || 0);
    document.getElementById('pgNama').value = d.nama || '';
    document.getElementById('pgEmail').value = d.email || '';
    document.getElementById('pgNimNik').value = d.nim_nik || '';
    document.getElementById('pgStatus').value = (d.status === 'nonaktif') ? 'nonaktif' : 'aktif';
    document.getElementById('wrapStatusEdit').classList.remove('hidden');
    document.getElementById('pgPassword').value = '';
    document.getElementById('pgPassword').required = false;
    document.getElementById('pgPassHint').textContent = '(kosongkan jika tidak diganti)';
    document.getElementById('modalPengguna').classList.remove('hidden');
}

function tutupModalPengguna() {
    document.getElementById('modalPengguna').classList.add('hidden');
}
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
