<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Log Aktivitas';
$activeNav = 'log_aktivitas';
$subLabel  = 'Riwayat aktivitas pengguna, check-in absensi, manajemen acara, dan perubahan data sistem';

$qSearch = trim((string) ($_GET['q'] ?? ''));
$aksiFilter = trim((string) ($_GET['aksi'] ?? ''));

function adaKolomWaktuLog(mysqli $koneksi): string
{
    $candidates = ['created_at', 'waktu', 'timestamp', 'tanggal'];
    foreach ($candidates as $col) {
        $res = mysqli_query($koneksi, "SHOW COLUMNS FROM log_aktivitas LIKE '{$col}'");
        if ($res && mysqli_num_rows($res) > 0) {
            return $col;
        }
    }
    return '';
}

$waktuCol = adaKolomWaktuLog($koneksi);
$orderBy  = $waktuCol !== '' ? "la.`{$waktuCol}` DESC, la.id DESC" : "la.id DESC";
$selectW  = $waktuCol !== '' ? "la.`{$waktuCol}` AS waktu_log" : "NULL AS waktu_log";

$whereParts = [];
$types      = '';
$params     = [];

if ($aksiFilter !== '') {
    $whereParts[] = "la.aksi = ?";
    $types       .= 's';
    $params[]     = $aksiFilter;
}

if ($qSearch !== '') {
    $whereParts[] = "(la.aksi LIKE ? OR la.deskripsi LIKE ? OR la.ip_address LIKE ? OR COALESCE(u.name, '') LIKE ? OR COALESCE(u.nim_nik, '') LIKE ?)";
    $types       .= 'sssss';
    $like         = '%' . $qSearch . '%';
    array_push($params, $like, $like, $like, $like, $like);
}

$whereSql = !empty($whereParts) ? ('WHERE ' . implode(' AND ', $whereParts)) : '';

$sqlLog = "
    SELECT
        la.id,
        la.user_id,
        la.aksi,
        la.deskripsi,
        la.ip_address,
        {$selectW},
        COALESCE(NULLIF(u.name, ''), 'Sistem / Pengguna') AS nama_user,
        COALESCE(u.nim_nik, '-') AS nim_nik,
        COALESCE(u.role, '-') AS role_user
    FROM log_aktivitas la
    LEFT JOIN users u ON u.id = la.user_id
    {$whereSql}
    ORDER BY {$orderBy}
";

$logRows = [];
if (!empty($params)) {
    $stmtL = mysqli_prepare($koneksi, $sqlLog);
    if ($stmtL) {
        mysqli_stmt_bind_param($stmtL, $types, ...$params);
        mysqli_stmt_execute($stmtL);
        $resL = mysqli_stmt_get_result($stmtL);
        while ($r = mysqli_fetch_assoc($resL)) {
            $logRows[] = $r;
        }
        mysqli_stmt_close($stmtL);
    }
} else {
    if ($resL = mysqli_query($koneksi, $sqlLog)) {
        while ($r = mysqli_fetch_assoc($resL)) {
            $logRows[] = $r;
        }
    }
}

// Daftar jenis aksi untuk filter dropdown
$aksiList = [];
if ($resAk = mysqli_query($koneksi, "SELECT DISTINCT aksi FROM log_aktivitas WHERE aksi IS NOT NULL AND aksi <> '' ORDER BY aksi ASC")) {
    while ($akRow = mysqli_fetch_assoc($resAk)) {
        $aksiList[] = (string) $akRow['aksi'];
    }
}

function renderLaporanLogHtml(array $rows, string $qSearch, string $aksiFilter, bool $autoPrint = false): string
{
    $totalLog     = count($rows);
    $filterInfo   = [];
    if ($aksiFilter !== '') {
        $filterInfo[] = 'Aksi: ' . $aksiFilter;
    }
    if ($qSearch !== '') {
        $filterInfo[] = 'Kata kunci: "' . $qSearch . '"';
    }
    $filterText = !empty($filterInfo) ? htmlspecialchars(implode(' • ', $filterInfo), ENT_QUOTES, 'UTF-8') : 'Semua Aktivitas';

    $html  = "<!DOCTYPE html><html><head><meta charset=\"UTF-8\">";
    $html .= "<title>Laporan Log Aktivitas - UNWAHAS</title>";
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
        .aksi-tag { background-color: #ecfdf5; color: #065f46; font-weight: bold; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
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
    $html .= "<tr><td colspan=\"6\" class=\"title-cell\">LAPORAN LOG AKTIVITAS SISTEM — UNWAHAS</td></tr>";
    $html .= "<tr><td colspan=\"6\" class=\"subtitle-cell\">Rekapitulasi Jejak Aktivitas Pengguna & Operasional Acara</td></tr>";
    $html .= "<tr><td class=\"meta-cell-lbl\">Filter Aktif</td><td colspan=\"5\" class=\"meta-cell-val\">: {$filterText}</td></tr>";
    $html .= "<tr><td class=\"meta-cell-lbl\">Total Catatan</td><td colspan=\"5\" class=\"meta-cell-val\">: <strong>{$totalLog} Log</strong></td></tr>";
    $html .= "<tr class=\"spacer-row\"><td colspan=\"6\"></td></tr>";

    $html .= "<thead><tr>
                <th class=\"col-hdr center\" style=\"width:45px;\">No</th>
                <th class=\"col-hdr\" style=\"width:140px;\">Waktu</th>
                <th class=\"col-hdr\" style=\"width:170px;\">Pengguna</th>
                <th class=\"col-hdr center\" style=\"width:155px;\">Aksi</th>
                <th class=\"col-hdr\">Deskripsi Aktivitas</th>
                <th class=\"col-hdr center\" style=\"width:120px;\">IP Address</th>
              </tr></thead><tbody>";

    if (empty($rows)) {
        $html .= "<tr><td colspan=\"6\" class=\"cell-item center\">Tidak ada data log aktivitas yang sesuai.</td></tr>";
    } else {
        $no = 1;
        foreach ($rows as $idx => $rw) {
            $wTxt   = !empty($rw['waktu_log']) ? date('d M Y H:i:s', strtotime($rw['waktu_log'])) : '-';
            $uTxt   = ($rw['nama_user'] ?: '-') . (!empty($rw['nim_nik']) && $rw['nim_nik'] !== '-' ? ' (' . $rw['nim_nik'] . ')' : '');
            $rowCls = ($idx % 2 === 1) ? ' class="zebra"' : '';

            $html .= "<tr{$rowCls}>";
            $html .= "<td class=\"cell-item center\">" . ($no++) . "</td>";
            $html .= "<td class=\"cell-item\">" . htmlspecialchars($wTxt, ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "<td class=\"cell-item\">" . htmlspecialchars($uTxt, ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "<td class=\"cell-item center aksi-tag\">" . htmlspecialchars($rw['aksi'] ?: '-', ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "<td class=\"cell-item\">" . htmlspecialchars($rw['deskripsi'] ?: '-', ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "<td class=\"cell-item center\">" . htmlspecialchars($rw['ip_address'] ?: '-', ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "</tr>";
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
if ($aksiFilter !== '') {
    $queryParams['aksi'] = $aksiFilter;
}

$excelUrl = '?' . http_build_query(array_merge($queryParams, ['export' => 'excel']));
$printUrl = '?' . http_build_query(array_merge($queryParams, ['print_view' => '1']));

if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    $filename = 'laporan_log_aktivitas_' . date('Ymd_His') . '.xls';
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    echo renderLaporanLogHtml($logRows, $qSearch, $aksiFilter, false);
    exit;
}

if (isset($_GET['print_view']) && $_GET['print_view'] === '1') {
    header('Content-Type: text/html; charset=UTF-8');
    echo renderLaporanLogHtml($logRows, $qSearch, $aksiFilter, true);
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
                Audit & Jejak Sistem • HadirAcara UNWAHAS
            </div>
            <h2 class="text-xl sm:text-2xl font-extrabold text-slate-900 mt-2 break-words">
                Log Aktivitas Pengguna & Sistem
            </h2>
            <p class="text-xs sm:text-sm text-slate-600 mt-0.5">
                Pantau seluruh aktivitas check-in, absensi manual, pengelolaan acara, dan perubahan data.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <span class="px-3.5 py-2 rounded-xl bg-white border border-slate-200 text-xs font-bold text-slate-700">
                <?= count($logRows) ?> Catatan
            </span>

            <div class="relative">
                <button type="button" onclick="toggleLogExportMenu()"
                        class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition cursor-pointer">
                    <span>Print / Download</span>
                    <span>▾</span>
                </button>

                <div id="menu-log-export"
                     class="hidden absolute right-0 mt-2 w-56 rounded-2xl bg-white border border-slate-200 shadow-lg py-1.5 z-30">
                    <a href="<?= htmlspecialchars($printUrl, ENT_QUOTES, 'UTF-8') ?>"
                       target="_blank"
                       rel="noopener"
                       onclick="tutupLogExportMenu()"
                       class="w-full text-left px-4 py-2.5 text-xs sm:text-sm font-semibold text-slate-700 hover:bg-emerald-50 hover:text-emerald-800 flex items-center justify-between">
                        <span>Print / Simpan PDF</span>
                        <span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-slate-100 text-slate-600">PDF</span>
                    </a>
                    <a href="<?= htmlspecialchars($excelUrl, ENT_QUOTES, 'UTF-8') ?>"
                       onclick="tutupLogExportMenu()"
                       class="w-full text-left px-4 py-2.5 text-xs sm:text-sm font-semibold text-slate-700 hover:bg-emerald-50 hover:text-emerald-800 flex items-center justify-between">
                        <span>Download Excel</span>
                        <span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800">.XLS</span>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-2xs">
    <form method="GET" action="log_aktivitas.php" class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 mb-5">
        <div class="flex flex-col sm:flex-row gap-2.5 flex-1">
            <select name="aksi"
                    class="w-full sm:w-52 px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                <option value="">Semua Aksi</option>
                <?php foreach ($aksiList as $ak): ?>
                    <option value="<?= htmlspecialchars($ak, ENT_QUOTES, 'UTF-8') ?>" <?= $aksiFilter === $ak ? 'selected' : '' ?>>
                        <?= htmlspecialchars($ak, ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <input type="text" name="q" value="<?= htmlspecialchars($qSearch, ENT_QUOTES, 'UTF-8') ?>"
                   placeholder="Cari pengguna, aksi, deskripsi, IP..."
                   class="flex-1 px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
        </div>

        <div class="flex items-center gap-2">
            <button type="submit"
                    class="px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition cursor-pointer">
                Filter
            </button>
            <?php if ($qSearch !== '' || $aksiFilter !== ''): ?>
                <a href="log_aktivitas.php"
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
                        <th class="py-3 px-3">No</th>
                        <th class="py-3 px-3">Waktu</th>
                        <th class="py-3 px-3">Pengguna</th>
                        <th class="py-3 px-3">Aksi</th>
                        <th class="py-3 px-3">Deskripsi</th>
                        <th class="py-3 px-3">IP Address</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($logRows)): ?>
                        <tr>
                            <td colspan="6" class="py-8 px-4 text-center text-slate-500">
                                Belum ada catatan log aktivitas yang ditemukan.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php $noL = 1; foreach ($logRows as $lg): ?>
                            <tr class="hover:bg-slate-50/70 transition">
                                <td class="py-3 px-3 text-slate-500 whitespace-nowrap"><?= $noL++ ?></td>
                                <td class="py-3 px-3 text-slate-600 whitespace-nowrap">
                                    <?= !empty($lg['waktu_log']) ? date('d M Y H:i', strtotime($lg['waktu_log'])) : '-' ?>
                                </td>
                                <td class="py-3 px-3">
                                    <div class="font-semibold text-slate-900"><?= htmlspecialchars($lg['nama_user'] ?: '-', ENT_QUOTES, 'UTF-8') ?></div>
                                    <div class="text-[11px] text-slate-500">
                                        <?= htmlspecialchars($lg['role_user'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                        <?= (!empty($lg['nim_nik']) && $lg['nim_nik'] !== '-') ? ' • ' . htmlspecialchars($lg['nim_nik'], ENT_QUOTES, 'UTF-8') : '' ?>
                                    </div>
                                </td>
                                <td class="py-3 px-3 whitespace-nowrap">
                                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200/80">
                                        <?= htmlspecialchars($lg['aksi'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                                <td class="py-3 px-3 text-slate-700">
                                    <?= htmlspecialchars($lg['deskripsi'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td class="py-3 px-3 font-mono text-xs text-slate-500 whitespace-nowrap">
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
function toggleLogExportMenu() {
    const menu = document.getElementById('menu-log-export');
    if (menu) menu.classList.toggle('hidden');
}

function tutupLogExportMenu() {
    const menu = document.getElementById('menu-log-export');
    if (menu) menu.classList.add('hidden');
}

document.addEventListener('click', function (e) {
    const menu = document.getElementById('menu-log-export');
    if (!menu) return;
    if (!e.target.closest('#menu-log-export') && !e.target.closest('button[onclick="toggleLogExportMenu()"]')) {
        menu.classList.add('hidden');
    }
});
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
