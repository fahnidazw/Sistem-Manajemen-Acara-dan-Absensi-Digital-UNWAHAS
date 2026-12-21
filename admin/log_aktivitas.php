<?php
require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Log Aktivitas Sistem';
$activeNav = 'log_aktivitas';
$subLabel  = 'Jejak audit tindakan admin, petugas, dan peserta di HadirAcara UNWAHAS';

$adminId = (int) ($_SESSION['user_id'] ?? 0);
$flash   = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'bersihkan_log_lama') {
    $hariLalu = max(7, min(365, (int) ($_POST['hari_lalu'] ?? 30)));
    $stmtDel = mysqli_prepare(
        $koneksi,
        "DELETE FROM log_aktivitas WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)"
    );
    if ($stmtDel) {
        mysqli_stmt_bind_param($stmtDel, 'i', $hariLalu);
        $ok = mysqli_stmt_execute($stmtDel);
        $dihapus = mysqli_affected_rows($koneksi);
        mysqli_stmt_close($stmtDel);

        if ($ok) {
            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $aksiLog = 'CLEANUP_LOG';
            $deskLog = "Menghapus {$dihapus} log aktivitas yang lebih tua dari {$hariLalu} hari";
            $stmtCatat = mysqli_prepare(
                $koneksi,
                "INSERT INTO log_aktivitas (user_id, aksi, deskripsi, ip_address) VALUES (?, ?, ?, ?)"
            );
            if ($stmtCatat) {
                mysqli_stmt_bind_param($stmtCatat, 'isss', $adminId, $aksiLog, $deskLog, $ip);
                mysqli_stmt_execute($stmtCatat);
                mysqli_stmt_close($stmtCatat);
            }
            $flash = ['type' => 'success', 'text' => "{$dihapus} catatan log lama (lebih dari {$hariLalu} hari) berhasil dibersihkan."];
        } else {
            $flash = ['type' => 'error', 'text' => 'Gagal membersihkan log lama.'];
        }
    }
}

$filterRole    = trim($_GET['role'] ?? '');
$filterAksi    = trim($_GET['jenis_aksi'] ?? '');
$filterTanggal = trim($_GET['tanggal'] ?? '');

$allowedRoles = ['admin', 'petugas', 'peserta'];
if (!in_array($filterRole, $allowedRoles, true)) {
    $filterRole = '';
}

$daftarAksi = [];
if ($resAksi = mysqli_query($koneksi, "SELECT DISTINCT aksi FROM log_aktivitas WHERE aksi IS NOT NULL AND aksi <> '' ORDER BY aksi ASC")) {
    while ($akRow = mysqli_fetch_assoc($resAksi)) {
        $daftarAksi[] = $akRow['aksi'];
    }
}

$whereParts = [];
$params = [];
$types = '';

if ($filterRole !== '') {
    $whereParts[] = "u.role = ?";
    $params[] = $filterRole;
    $types .= 's';
}

if ($filterAksi !== '') {
    $whereParts[] = "l.aksi = ?";
    $params[] = $filterAksi;
    $types .= 's';
}

if ($filterTanggal !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterTanggal)) {
    $whereParts[] = "DATE(l.created_at) = ?";
    $params[] = $filterTanggal;
    $types .= 's';
}

$sqlLog = "
    SELECT
        l.id,
        l.user_id,
        l.aksi,
        l.deskripsi,
        l.ip_address,
        l.created_at,
        u.name AS nama_user,
        u.nim_nik,
        u.role AS role_user
    FROM log_aktivitas l
    LEFT JOIN users u ON u.id = l.user_id
    " . (!empty($whereParts) ? "WHERE " . implode(' AND ', $whereParts) : "") . "
    ORDER BY l.id DESC
    LIMIT 300
";

$logRows = [];
$stmtLog = mysqli_prepare($koneksi, $sqlLog);
if ($stmtLog) {
    if (!empty($params)) {
        mysqli_stmt_bind_param($stmtLog, $types, ...$params);
    }
    mysqli_stmt_execute($stmtLog);
    $resLog = mysqli_stmt_get_result($stmtLog);
    while ($r = mysqli_fetch_assoc($resLog)) {
        $logRows[] = $r;
    }
    mysqli_stmt_close($stmtLog);
}

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="log_aktivitas_unwahas_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['ID', 'Waktu', 'Pengguna', 'NIM/NIK', 'Role', 'Aksi', 'Deskripsi', 'IP Address']);

    foreach ($logRows as $lc) {
        fputcsv($out, [
            $lc['id'],
            $lc['created_at'],
            $lc['nama_user'] ?: 'Sistem / Tamu',
            $lc['nim_nik'] ?: '-',
            $lc['role_user'] ?: '-',
            $lc['aksi'],
            $lc['deskripsi'] ?: '-',
            $lc['ip_address'] ?: '-',
        ]);
    }
    fclose($out);
    exit;
}

$todayStr = date('Y-m-d');
$jmlLogTampil = count($logRows);
$jmlLogHariIni = count(array_filter(
    $logRows,
    fn($item) => !empty($item['created_at']) && substr((string) $item['created_at'], 0, 10) === $todayStr
));
$uniqueUsers = [];
foreach ($logRows as $item) {
    if (!empty($item['user_id'])) {
        $uniqueUsers[(int) $item['user_id']] = true;
    }
}
$jmlUserAktifLog = count($uniqueUsers);

$exportUrl = '?' . http_build_query([
    'role'       => $filterRole,
    'jenis_aksi' => $filterAksi,
    'tanggal'    => $filterTanggal,
    'export'     => 'csv',
]);

require_once __DIR__ . '/../header.php';
?>

<style>
    .log-banner-bg {
        background-image:
            radial-gradient(circle at 14% 20%, rgba(163, 230, 53, 0.16) 0%, transparent 42%),
            radial-gradient(circle at 86% 78%, rgba(45, 212, 191, 0.24) 0%, transparent 45%),
            linear-gradient(125deg, #065f46 0%, #064e3b 50%, #115e59 100%);
    }
</style>

<!-- HEADER LOG AKTIVITAS (TEMA EMERALD/TEAL/LIME) -->
<div class="log-banner-bg relative overflow-hidden rounded-2xl sm:rounded-3xl text-white p-5 sm:p-7 mb-5 sm:mb-6 shadow-xl border border-emerald-500/35">
    <svg class="pointer-events-none absolute inset-0 w-full h-full opacity-20" viewBox="0 0 900 220" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
        <circle cx="775" cy="44" r="78" fill="none" stroke="#a7f3d0" stroke-width="1.5" stroke-dasharray="6 6" class="anim-drift-slow"/>
        <rect x="645" y="124" width="64" height="64" rx="16" fill="#34d399" fill-opacity="0.18" transform="rotate(14 677 156)" class="anim-float-soft"/>
    </svg>

    <div class="relative z-10 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div class="min-w-0">
            <span class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-white/10 border border-white/20 text-[11px] sm:text-xs font-semibold text-lime-200">
                <span class="w-2 h-2 rounded-full bg-lime-300 animate-ping"></span>
                Audit Trail • HadirAcara UNWAHAS
            </span>
            <h2 class="text-xl sm:text-3xl font-extrabold tracking-tight mt-2.5 break-words">
                Log Aktivitas Pengguna & Sistem
            </h2>
            <p class="text-xs sm:text-sm text-emerald-100/90 mt-1 max-w-2xl">
                Pantau catatan perubahan data acara, pendaftaran, check-in absensi, sertifikat, dan akses akun.
            </p>
        </div>

        <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5 shrink-0">
            <a href="<?= htmlspecialchars($exportUrl, ENT_QUOTES, 'UTF-8') ?>"
               class="inline-flex items-center justify-center px-4 py-2.5 rounded-xl bg-lime-400 hover:bg-lime-300 text-emerald-950 text-xs sm:text-sm font-extrabold shadow-md transition text-center">
                Export CSV
            </a>

            <form method="POST" action="" class="flex items-center gap-1.5" onsubmit="return confirm('Hapus log lama sesuai periode yang dipilih?');">
                <input type="hidden" name="aksi" value="bersihkan_log_lama">
                <select name="hari_lalu"
                        class="px-2.5 py-2.5 rounded-xl bg-emerald-950/70 border border-emerald-400/35 text-xs font-semibold text-emerald-100 focus:outline-none">
                    <option value="30">&gt; 30 hari</option>
                    <option value="60">&gt; 60 hari</option>
                    <option value="90">&gt; 90 hari</option>
                </select>
                <button type="submit"
                        class="flex-1 sm:flex-initial px-4 py-2.5 rounded-xl bg-white/15 hover:bg-white/25 border border-white/20 text-white text-xs font-extrabold transition cursor-pointer">
                    Bersihkan
                </button>
            </form>
        </div>
    </div>
</div>

<!-- 3 KARTU RINGKASAN LOG -->
<div class="grid grid-cols-1 sm:grid-cols-3 gap-3 sm:gap-4 mb-5 sm:mb-6">
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Log Ditampilkan</div>
        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-slate-900"><?= $jmlLogTampil ?></div>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Aktivitas Hari Ini</div>
        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-emerald-700"><?= $jmlLogHariIni ?></div>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Pengguna Tercatat</div>
        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-teal-700"><?= $jmlUserAktifLog ?></div>
    </div>
</div>

<?php if ($flash): ?>
    <?php $isOk = $flash['type'] === 'success'; ?>
    <div class="mb-5 sm:mb-6 px-4 py-3.5 rounded-2xl border text-xs sm:text-sm font-bold shadow-2xs <?= $isOk ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-rose-50 border-rose-200 text-rose-700' ?>">
        <?= htmlspecialchars($flash['text'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<!-- FILTER LOG -->
<div class="bg-white rounded-2xl border border-slate-200/90 p-4 mb-5 sm:mb-6 shadow-xs">
    <form method="GET" action="" class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
        <div class="md:col-span-3">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Role Pengguna</label>
            <select name="role" onchange="this.form.submit()"
                    class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                <option value="">Semua Role</option>
                <?php foreach ($allowedRoles as $rl): ?>
                    <option value="<?= $rl ?>" <?= $filterRole === $rl ? 'selected' : '' ?>><?= ucfirst($rl) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="md:col-span-4">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Jenis Aksi</label>
            <select name="jenis_aksi" onchange="this.form.submit()"
                    class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                <option value="">Semua Aksi</option>
                <?php foreach ($daftarAksi as $akName): ?>
                    <option value="<?= htmlspecialchars($akName, ENT_QUOTES, 'UTF-8') ?>" <?= $filterAksi === $akName ? 'selected' : '' ?>>
                        <?= htmlspecialchars($akName, ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="md:col-span-3">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Tanggal</label>
            <input type="date" name="tanggal" value="<?= htmlspecialchars($filterTanggal, ENT_QUOTES, 'UTF-8') ?>" onchange="this.form.submit()"
                   class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
        </div>

        <div class="md:col-span-2">
            <a href="<?= htmlspecialchars(baseUrl('admin/log_aktivitas.php'), ENT_QUOTES, 'UTF-8') ?>"
               class="block w-full text-center px-3.5 py-2 rounded-xl bg-emerald-50 hover:bg-emerald-100 text-emerald-900 border border-emerald-200/80 text-xs font-bold transition">
                Reset Filter
            </a>
        </div>
    </form>
</div>

<!-- TABEL LOG AKTIVITAS -->
<div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-xs">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4 pb-3 border-b border-slate-100">
        <div>
            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Riwayat Aktivitas</h3>
            <p class="text-xs text-slate-500">Menampilkan maksimal 300 catatan terbaru sesuai filter</p>
        </div>
        <input type="text" id="cariLog" onkeyup="filterTabelLog()"
               placeholder="Cari nama, aksi, deskripsi, IP..."
               class="w-full sm:w-64 px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
    </div>

    <div class="overflow-x-auto -mx-4 sm:mx-0">
        <div class="inline-block min-w-full align-middle px-4 sm:px-0">
            <table id="tabelLog" class="w-full text-left border-collapse text-xs sm:text-sm">
                <thead>
                    <tr class="border-b-2 border-slate-200 text-[11px] uppercase text-slate-500 bg-slate-50/90">
                        <th class="py-2.5 px-3 sm:px-3.5">Waktu</th>
                        <th class="py-2.5 px-3 sm:px-3.5">Pengguna</th>
                        <th class="py-2.5 px-3 sm:px-3.5">Aksi</th>
                        <th class="py-2.5 px-3 sm:px-3.5">Deskripsi</th>
                        <th class="py-2.5 px-3 sm:px-3.5">IP</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($logRows)): ?>
                        <tr>
                            <td colspan="5" class="py-7 px-4 text-center text-slate-500">Belum ada catatan log aktivitas.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($logRows as $lg): ?>
                            <tr class="hover:bg-emerald-50/40 transition">
                                <td class="py-2.5 px-3 sm:px-3.5 text-slate-600 whitespace-nowrap text-xs font-medium">
                                    <?= !empty($lg['created_at']) ? date('d M Y H:i:s', strtotime($lg['created_at'])) : '-' ?>
                                </td>
                                <td class="py-2.5 px-3 sm:px-3.5">
                                    <div class="font-bold text-slate-900 text-xs sm:text-sm">
                                        <?= htmlspecialchars($lg['nama_user'] ?: 'Sistem', ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                    <div class="text-[11px] text-slate-400">
                                        <?= htmlspecialchars(strtoupper($lg['role_user'] ?: 'system'), ENT_QUOTES, 'UTF-8') ?>
                                        <?= !empty($lg['nim_nik']) ? ' • ' . htmlspecialchars($lg['nim_nik'], ENT_QUOTES, 'UTF-8') : '' ?>
                                    </div>
                                </td>
                                <td class="py-2.5 px-3 sm:px-3.5 whitespace-nowrap">
                                    <span class="px-2.5 py-0.5 rounded-md text-[11px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200/70">
                                        <?= htmlspecialchars($lg['aksi'] ?: 'AKTIVITAS', ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                                <td class="py-2.5 px-3 sm:px-3.5 text-slate-700 text-xs sm:text-sm">
                                    <?= htmlspecialchars($lg['deskripsi'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td class="py-2.5 px-3 sm:px-3.5 font-mono text-xs text-slate-500 whitespace-nowrap">
                                    <?= htmlspecialchars($lg['ip_address'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function filterTabelLog() {
    const q = (document.getElementById('cariLog')?.value || '').toLowerCase();
    const rows = document.querySelectorAll('#tabelLog tbody tr');
    rows.forEach(row => {
        if (row.children.length === 1) return;
        row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
}
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
