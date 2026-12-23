<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Laporan & Rekap Kehadiran';
$activeNav = 'laporan';
$subLabel  = 'Rekapitulasi pendaftaran, kehadiran per acara & sesi, serta ekspor PDF / Excel UNWAHAS';

$filterAcaraId = (int) ($_GET['acara_id'] ?? 0);
$filterSesiId  = (int) ($_GET['sesi_id'] ?? 0);
$filterPeriode = (string) ($_GET['periode'] ?? 'semua');

$allowedPeriodes = ['semua', 'hari_ini', '7_hari', '1_bulan'];
if (!in_array($filterPeriode, $allowedPeriodes, true)) {
    $filterPeriode = 'semua';
}

$periodeStartDate = null;
$periodeLabel     = 'Semua Waktu';
$todayStart       = date('Y-m-d 00:00:00');

if ($filterPeriode === 'hari_ini') {
    $periodeStartDate = $todayStart;
    $periodeLabel     = 'Hari Ini (' . date('d M Y') . ')';
} elseif ($filterPeriode === '7_hari') {
    $periodeStartDate = date('Y-m-d 00:00:00', strtotime('-6 days'));
    $periodeLabel     = '7 Hari Terakhir';
} elseif ($filterPeriode === '1_bulan') {
    $periodeStartDate = date('Y-m-d 00:00:00', strtotime('-1 month'));
    $periodeLabel     = '1 Bulan Terakhir';
}

$daftarAcara = [];
if ($resAc = mysqli_query($koneksi, "SELECT id, judul, lokasi, tanggal_mulai, status FROM acara ORDER BY tanggal_mulai DESC, id DESC")) {
    while ($acRow = mysqli_fetch_assoc($resAc)) {
        $daftarAcara[] = $acRow;
    }
}

$daftarSesi = [];
if ($filterAcaraId > 0) {
    $stmtSesiFilter = mysqli_prepare(
        $koneksi,
        "SELECT id, acara_id, nama_sesi, is_open FROM sesi_absensi WHERE acara_id = ? ORDER BY waktu_buka ASC, id ASC"
    );
    if ($stmtSesiFilter) {
        mysqli_stmt_bind_param($stmtSesiFilter, 'i', $filterAcaraId);
        mysqli_stmt_execute($stmtSesiFilter);
        $resSesiFilter = mysqli_stmt_get_result($stmtSesiFilter);
        while ($sf = mysqli_fetch_assoc($resSesiFilter)) {
            $daftarSesi[] = $sf;
        }
        mysqli_stmt_close($stmtSesiFilter);
    }
} else {
    if ($resAllSesi = mysqli_query($koneksi, "SELECT id, acara_id, nama_sesi, is_open FROM sesi_absensi ORDER BY id DESC")) {
        while ($asRow = mysqli_fetch_assoc($resAllSesi)) {
            $daftarSesi[] = $asRow;
        }
    }
}

$rekapAcara  = [];
$whereAcara  = [];
$paramsAcara = [];
$typesAcara  = '';

if ($filterAcaraId > 0) {
    $whereAcara[]  = "a.id = ?";
    $paramsAcara[] = $filterAcaraId;
    $typesAcara   .= 'i';
}

if ($periodeStartDate !== null) {
    $whereAcara[]  = "a.tanggal_mulai >= ?";
    $paramsAcara[] = $periodeStartDate;
    $typesAcara   .= 's';
}

$sqlRekapAcara = "
    SELECT
        a.id,
        a.judul,
        a.lokasi,
        a.tanggal_mulai,
        a.kuota,
        a.status,
        COALESCE(pd.jml_pendaftar, 0) AS jml_pendaftar,
        COALESCE(ab_rekap.jml_hadir, 0) AS jml_hadir
    FROM acara a
    LEFT JOIN (
        SELECT acara_id, COUNT(*) AS jml_pendaftar
        FROM pendaftaran
        GROUP BY acara_id
    ) pd ON pd.acara_id = a.id
    LEFT JOIN (
        SELECT
            sa.acara_id,
            COUNT(DISTINCT CASE WHEN ab.status_kehadiran IN ('hadir', 'koreksi') THEN ab.id END) AS jml_hadir
        FROM sesi_absensi sa
        LEFT JOIN absensi ab ON ab.sesi_absensi_id = sa.id
        GROUP BY sa.acara_id
    ) ab_rekap ON ab_rekap.acara_id = a.id
    " . (!empty($whereAcara) ? "WHERE " . implode(' AND ', $whereAcara) : "") . "
    ORDER BY a.tanggal_mulai DESC, a.id DESC
";

$stmtRekapAcara = mysqli_prepare($koneksi, $sqlRekapAcara);
if ($stmtRekapAcara) {
    if (!empty($paramsAcara)) {
        mysqli_stmt_bind_param($stmtRekapAcara, $typesAcara, ...$paramsAcara);
    }
    mysqli_stmt_execute($stmtRekapAcara);
    $resRekap = mysqli_stmt_get_result($stmtRekapAcara);
    while ($rk = mysqli_fetch_assoc($resRekap)) {
        $rekapAcara[] = $rk;
    }
    mysqli_stmt_close($stmtRekapAcara);
}

$rekapSesi  = [];
$whereSesi  = [];
$paramsSesi = [];
$typesSesi  = '';

if ($filterAcaraId > 0) {
    $whereSesi[]  = "sa.acara_id = ?";
    $paramsSesi[] = $filterAcaraId;
    $typesSesi   .= 'i';
}

if ($filterSesiId > 0) {
    $whereSesi[]  = "sa.id = ?";
    $paramsSesi[] = $filterSesiId;
    $typesSesi   .= 'i';
}

if ($periodeStartDate !== null) {
    $whereSesi[]  = "COALESCE(sa.waktu_buka, a.tanggal_mulai) >= ?";
    $paramsSesi[] = $periodeStartDate;
    $typesSesi   .= 's';
}

$sqlRekapSesi = "
    SELECT
        sa.id,
        sa.acara_id,
        sa.nama_sesi,
        sa.waktu_buka,
        sa.waktu_tutup,
        sa.is_open,
        a.judul AS judul_acara,
        COALESCE(pd.jml_pendaftar, 0) AS jml_pendaftar,
        COUNT(DISTINCT CASE WHEN ab.status_kehadiran IN ('hadir', 'koreksi') THEN ab.id END) AS jml_hadir
    FROM sesi_absensi sa
    INNER JOIN acara a ON a.id = sa.acara_id
    LEFT JOIN (
        SELECT acara_id, COUNT(*) AS jml_pendaftar
        FROM pendaftaran
        GROUP BY acara_id
    ) pd ON pd.acara_id = sa.acara_id
    LEFT JOIN absensi ab ON ab.sesi_absensi_id = sa.id
    " . (!empty($whereSesi) ? "WHERE " . implode(' AND ', $whereSesi) : "") . "
    GROUP BY sa.id
    ORDER BY sa.waktu_buka DESC, sa.id DESC
";

$stmtRekapSesi = mysqli_prepare($koneksi, $sqlRekapSesi);
if ($stmtRekapSesi) {
    if (!empty($paramsSesi)) {
        mysqli_stmt_bind_param($stmtRekapSesi, $typesSesi, ...$paramsSesi);
    }
    mysqli_stmt_execute($stmtRekapSesi);
    $resRekapSesi = mysqli_stmt_get_result($stmtRekapSesi);
    while ($rsRow = mysqli_fetch_assoc($resRekapSesi)) {
        $rekapSesi[] = $rsRow;
    }
    mysqli_stmt_close($stmtRekapSesi);
}

$totalAcaraLap      = count($rekapAcara);
$totalPendaftarLap  = array_sum(array_map(fn($r) => (int) ($r['jml_pendaftar'] ?? 0), $rekapAcara));
$totalHadirLap      = array_sum(array_map(fn($r) => (int) ($r['jml_hadir'] ?? 0), $rekapAcara));
$totalBelumHadirLap = max(0, $totalPendaftarLap - $totalHadirLap);
$persenKehadiranLap = $totalPendaftarLap > 0 ? min(100, round(($totalHadirLap / $totalPendaftarLap) * 100)) : 0;

function renderLaporanRekapHtml(
    array $rekapAcara,
    array $rekapSesi,
    int $totalAcaraLap,
    int $totalPendaftarLap,
    int $totalHadirLap,
    int $persenKehadiranLap,
    string $filterLabel,
    bool $autoPrint = false
): string {
    $filterEsc = htmlspecialchars($filterLabel, ENT_QUOTES, 'UTF-8');

    $html  = "<!DOCTYPE html><html><head><meta charset=\"UTF-8\">";
    $html .= "<title>Laporan & Rekap Kehadiran - UNWAHAS</title>";
    $html .= "<style>
        body { font-family: Calibri, Arial, sans-serif; color: #0f172a; margin: 22px; background: #ffffff; }
        .sheet-wrap { max-width: 1040px; margin: 0 auto; }
        .data-table { border-collapse: collapse; width: 100%; font-size: 10pt; margin-bottom: 16px; }
        .title-cell { font-size: 15pt; font-weight: bold; color: #065f46; text-align: center; padding: 8px 6px 2px 6px; }
        .subtitle-cell { font-size: 10pt; color: #475569; text-align: center; padding: 2px 6px 12px 6px; }
        .meta-cell-lbl { font-weight: bold; color: #0f172a; padding: 3px 6px 3px 0; width: 145px; }
        .meta-cell-val { color: #1e293b; padding: 3px 6px; }
        .sec-title { font-size: 11.5pt; font-weight: bold; color: #064e3b; margin: 14px 0 6px 0; }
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
        .data-table th.col-hdr.right { text-align: right; }
        .data-table td.cell-item {
            border: 1px solid #cbd5e1;
            padding: 6.5px 9px;
            vertical-align: top;
        }
        .data-table td.center { text-align: center; }
        .data-table td.right { text-align: right; }
        .data-table tr.zebra td.cell-item { background-color: #f8fafc; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .badge-ok { background-color: #ecfdf5; color: #065f46; font-weight: bold; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .footer-note { margin-top: 10px; font-size: 9pt; color: #64748b; }
        .print-toolbar { margin-bottom: 14px; display: flex; gap: 8px; justify-content: flex-end; }
        .btn-p { background: #047857; color: #fff; border: 0; padding: 8px 14px; border-radius: 8px; font-weight: bold; cursor: pointer; font-size: 12px; }
        .btn-c { background: #e2e8f0; color: #1e293b; border: 0; padding: 8px 14px; border-radius: 8px; font-weight: bold; cursor: pointer; font-size: 12px; }
        @media print {
            body { margin: 10px; }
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
    $html .= "<tr><td colspan=\"7\" class=\"title-cell\">LAPORAN &amp; REKAP KEHADIRAN PESERTA — UNWAHAS</td></tr>";
    $html .= "<tr><td colspan=\"7\" class=\"subtitle-cell\">Rekapitulasi Pendaftaran &amp; Kehadiran per Acara dan Sesi Absensi</td></tr>";
    $html .= "<tr><td class=\"meta-cell-lbl\">Filter Aktif</td><td colspan=\"6\" class=\"meta-cell-val\">: {$filterEsc}</td></tr>";
    $html .= "<tr><td class=\"meta-cell-lbl\">Ringkasan</td><td colspan=\"6\" class=\"meta-cell-val\">: {$totalAcaraLap} Acara • {$totalPendaftarLap} Terdaftar • <strong>{$totalHadirLap} Hadir</strong> ({$persenKehadiranLap}%)</td></tr>";
    $html .= "</table>";

    $html .= "<div class=\"sec-title\">A. Rekap Kehadiran per Acara</div>";
    $html .= "<table class=\"data-table\"><thead><tr>
                <th class=\"col-hdr center\" style=\"width:45px;\">No</th>
                <th class=\"col-hdr\">Nama Acara</th>
                <th class=\"col-hdr\" style=\"width:185px;\">Lokasi</th>
                <th class=\"col-hdr center\" style=\"width:115px;\">Tanggal</th>
                <th class=\"col-hdr right\" style=\"width:85px;\">Terdaftar</th>
                <th class=\"col-hdr right\" style=\"width:80px;\">Hadir</th>
                <th class=\"col-hdr center\" style=\"width:85px;\">Capaian</th>
              </tr></thead><tbody>";

    if (empty($rekapAcara)) {
        $html .= "<tr><td colspan=\"7\" class=\"cell-item center\">Belum ada data rekap acara.</td></tr>";
    } else {
        $noR = 1;
        foreach ($rekapAcara as $idxR => $rk) {
            $pDf    = (int) ($rk['jml_pendaftar'] ?? 0);
            $pHd    = (int) ($rk['jml_hadir'] ?? 0);
            $pct    = $pDf > 0 ? min(100, round(($pHd / $pDf) * 100)) : 0;
            $tglTxt = !empty($rk['tanggal_mulai']) ? date('d M Y', strtotime($rk['tanggal_mulai'])) : '-';
            $rowCls = ($idxR % 2 === 1) ? ' class="zebra"' : '';

            $html .= "<tr{$rowCls}>";
            $html .= "<td class=\"cell-item center\">" . ($noR++) . "</td>";
            $html .= "<td class=\"cell-item\"><strong>" . htmlspecialchars($rk['judul'] ?: '-', ENT_QUOTES, 'UTF-8') . "</strong></td>";
            $html .= "<td class=\"cell-item\">" . htmlspecialchars($rk['lokasi'] ?: '-', ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "<td class=\"cell-item center\">" . htmlspecialchars($tglTxt, ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "<td class=\"cell-item right\">{$pDf}</td>";
            $html .= "<td class=\"cell-item right\"><strong>{$pHd}</strong></td>";
            $html .= "<td class=\"cell-item center badge-ok\">{$pct}%</td>";
            $html .= "</tr>";
        }
    }
    $html .= "</tbody></table>";

    $html .= "<div class=\"sec-title\">B. Rekap Kehadiran per Sesi Absensi</div>";
    $html .= "<table class=\"data-table\"><thead><tr>
                <th class=\"col-hdr center\" style=\"width:45px;\">No</th>
                <th class=\"col-hdr\">Nama Sesi</th>
                <th class=\"col-hdr\">Acara</th>
                <th class=\"col-hdr center\" style=\"width:105px;\">Status Sesi</th>
                <th class=\"col-hdr right\" style=\"width:85px;\">Terdaftar</th>
                <th class=\"col-hdr right\" style=\"width:80px;\">Hadir</th>
                <th class=\"col-hdr center\" style=\"width:85px;\">Capaian</th>
              </tr></thead><tbody>";

    if (empty($rekapSesi)) {
        $html .= "<tr><td colspan=\"7\" class=\"cell-item center\">Belum ada data sesi absensi untuk filter yang dipilih.</td></tr>";
    } else {
        $noS = 1;
        foreach ($rekapSesi as $idxS => $rs) {
            $sDf    = (int) ($rs['jml_pendaftar'] ?? 0);
            $sHd    = (int) ($rs['jml_hadir'] ?? 0);
            $sPct   = $sDf > 0 ? min(100, round(($sHd / $sDf) * 100)) : 0;
            $stSesi = !empty($rs['is_open']) ? 'Terbuka' : 'Ditutup';
            $rowCls = ($idxS % 2 === 1) ? ' class="zebra"' : '';

            $html .= "<tr{$rowCls}>";
            $html .= "<td class=\"cell-item center\">" . ($noS++) . "</td>";
            $html .= "<td class=\"cell-item\"><strong>" . htmlspecialchars($rs['nama_sesi'] ?: '-', ENT_QUOTES, 'UTF-8') . "</strong></td>";
            $html .= "<td class=\"cell-item\">" . htmlspecialchars($rs['judul_acara'] ?: '-', ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "<td class=\"cell-item center\">" . htmlspecialchars($stSesi, ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "<td class=\"cell-item right\">{$sDf}</td>";
            $html .= "<td class=\"cell-item right\"><strong>{$sHd}</strong></td>";
            $html .= "<td class=\"cell-item center badge-ok\">{$sPct}%</td>";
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

$filterParts = [$periodeLabel];
if ($filterAcaraId > 0) {
    foreach ($daftarAcara as $acOpt) {
        if ((int) $acOpt['id'] === $filterAcaraId) {
            $filterParts[] = 'Acara: ' . $acOpt['judul'];
            break;
        }
    }
}
if ($filterSesiId > 0) {
    foreach ($daftarSesi as $ssOpt) {
        if ((int) $ssOpt['id'] === $filterSesiId) {
            $filterParts[] = 'Sesi: ' . $ssOpt['nama_sesi'];
            break;
        }
    }
}
$filterLabel = implode(' • ', $filterParts);

$baseExportParams = [];
if ($filterPeriode !== 'semua') {
    $baseExportParams['periode'] = $filterPeriode;
}
if ($filterAcaraId > 0) {
    $baseExportParams['acara_id'] = $filterAcaraId;
}
if ($filterSesiId > 0) {
    $baseExportParams['sesi_id'] = $filterSesiId;
}

$excelUrl = '?' . http_build_query(array_merge($baseExportParams, ['export' => 'excel']));
$printUrl = '?' . http_build_query(array_merge($baseExportParams, ['print_view' => '1']));

if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    $filename = 'laporan_rekap_kehadiran_unwahas_' . $filterPeriode . '_' . date('Ymd_His') . '.xls';
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    echo renderLaporanRekapHtml(
        $rekapAcara,
        $rekapSesi,
        $totalAcaraLap,
        $totalPendaftarLap,
        $totalHadirLap,
        $persenKehadiranLap,
        $filterLabel,
        false
    );
    exit;
}

if (isset($_GET['print_view']) && $_GET['print_view'] === '1') {
    header('Content-Type: text/html; charset=UTF-8');
    echo renderLaporanRekapHtml(
        $rekapAcara,
        $rekapSesi,
        $totalAcaraLap,
        $totalPendaftarLap,
        $totalHadirLap,
        $persenKehadiranLap,
        $filterLabel,
        true
    );
    exit;
}

$chartLabels    = array_map(fn($r) => (string) ($r['judul'] ?? ''), $rekapAcara);
$chartTerdaftar = array_map(fn($r) => (int) ($r['jml_pendaftar'] ?? 0), $rekapAcara);
$chartHadir     = array_map(fn($r) => (int) ($r['jml_hadir'] ?? 0), $rekapAcara);

require_once __DIR__ . '/../header.php';
?>

<style>
    .soft-top-strip {
        background: linear-gradient(110deg, #ecfdf5 0%, #f0fdfa 55%, #f7fee7 100%);
    }
</style>

<!-- HEADER LAPORAN BERSIH & TERANG -->
<div class="soft-top-strip rounded-2xl border border-emerald-200/70 p-4 sm:p-6 mb-5 shadow-2xs">
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div class="min-w-0">
            <div class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white border border-emerald-200 text-[11px] font-bold text-emerald-800">
                <span class="w-2 h-2 rounded-full bg-emerald-600"></span>
                Laporan &amp; Rekap • <?= htmlspecialchars($periodeLabel, ENT_QUOTES, 'UTF-8') ?>
            </div>
            <h2 class="text-xl sm:text-2xl font-extrabold text-slate-900 mt-2 break-words">
                Laporan &amp; Rekap Kehadiran Peserta
            </h2>
            <p class="text-xs sm:text-sm text-slate-600 mt-0.5">
                Rekapitulasi pendaftaran, kehadiran per acara dan sesi, grafik perbandingan, serta ekspor PDF atau Excel.
            </p>
        </div>

        <div class="relative flex flex-wrap items-center gap-2 shrink-0">
            <div class="relative">
                <button type="button" onclick="toggleLaporanExportMenu()"
                        class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition cursor-pointer">
                    <span>Print / Download</span>
                    <span>▾</span>
                </button>

                <div id="menu-laporan-export"
                     class="hidden absolute right-0 mt-2 w-56 rounded-2xl bg-white border border-slate-200 shadow-lg py-1.5 z-30">
                    <a href="<?= htmlspecialchars($printUrl, ENT_QUOTES, 'UTF-8') ?>"
                       target="_blank"
                       rel="noopener"
                       onclick="tutupLaporanExportMenu()"
                       class="w-full text-left px-4 py-2.5 text-xs sm:text-sm font-semibold text-slate-700 hover:bg-emerald-50 hover:text-emerald-800 flex items-center justify-between">
                        <span>Print / Simpan PDF</span>
                        <span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-slate-100 text-slate-600">PDF</span>
                    </a>
                    <a href="<?= htmlspecialchars($excelUrl, ENT_QUOTES, 'UTF-8') ?>"
                       onclick="tutupLaporanExportMenu()"
                       class="w-full text-left px-4 py-2.5 text-xs sm:text-sm font-semibold text-slate-700 hover:bg-emerald-50 hover:text-emerald-800 flex items-center justify-between">
                        <span>Download Excel</span>
                        <span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800">.XLS</span>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- RINGKASAN METRIK LAPORAN -->
<div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3 sm:gap-4 mb-5">
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-2xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Jumlah Acara</div>
        <div class="mt-1 text-xl sm:text-2xl font-extrabold text-slate-900"><?= $totalAcaraLap ?></div>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-2xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Terdaftar</div>
        <div class="mt-1 text-xl sm:text-2xl font-extrabold text-slate-900"><?= $totalPendaftarLap ?></div>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-2xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Check-In Hadir</div>
        <div class="mt-1 text-xl sm:text-2xl font-extrabold text-emerald-700"><?= $totalHadirLap ?></div>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-2xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Belum Hadir</div>
        <div class="mt-1 text-xl sm:text-2xl font-extrabold text-teal-700"><?= $totalBelumHadirLap ?></div>
    </div>
    <div class="col-span-2 sm:col-span-1 bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-2xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Rasio Kehadiran</div>
        <div class="mt-1 text-xl sm:text-2xl font-extrabold text-emerald-700"><?= $persenKehadiranLap ?>%</div>
    </div>
</div>

<!-- FILTER PARAMETER LAPORAN -->
<div class="bg-white rounded-2xl border border-slate-200/90 p-4 mb-5 shadow-2xs">
    <form method="GET" action="laporan.php" class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2 pb-3 border-b border-slate-100">
            <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Periode Cetak &amp; Rekap</span>
            <div class="flex flex-wrap items-center gap-1.5">
                <?php
                $periodeChips = [
                    'semua'   => 'Semua Waktu',
                    'hari_ini'=> 'Hari Ini',
                    '7_hari'  => '7 Hari',
                    '1_bulan' => '1 Bulan',
                ];
                foreach ($periodeChips as $pKey => $pText):
                    $isActivePeriode = ($filterPeriode === $pKey);
                    $chipQuery = [];
                    if ($pKey !== 'semua') $chipQuery['periode'] = $pKey;
                    if ($filterAcaraId > 0) $chipQuery['acara_id'] = $filterAcaraId;
                    if ($filterSesiId > 0) $chipQuery['sesi_id'] = $filterSesiId;
                    $chipHref = 'laporan.php' . (!empty($chipQuery) ? '?' . http_build_query($chipQuery) : '');
                ?>
                    <a href="<?= htmlspecialchars($chipHref, ENT_QUOTES, 'UTF-8') ?>"
                       class="px-3 py-1.5 rounded-xl text-xs font-bold border transition <?= $isActivePeriode ? 'bg-emerald-700 text-white border-emerald-700 shadow-2xs' : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-emerald-50 hover:text-emerald-800 hover:border-emerald-200' ?>">
                        <?= htmlspecialchars($pText, ENT_QUOTES, 'UTF-8') ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
            <div class="md:col-span-3">
                <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Rentang Waktu</label>
                <select name="periode" onchange="this.form.submit()"
                        class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                    <option value="semua" <?= $filterPeriode === 'semua' ? 'selected' : '' ?>>Semua Waktu</option>
                    <option value="hari_ini" <?= $filterPeriode === 'hari_ini' ? 'selected' : '' ?>>Hari Ini</option>
                    <option value="7_hari" <?= $filterPeriode === '7_hari' ? 'selected' : '' ?>>7 Hari Terakhir</option>
                    <option value="1_bulan" <?= $filterPeriode === '1_bulan' ? 'selected' : '' ?>>1 Bulan Terakhir</option>
                </select>
            </div>

            <div class="md:col-span-4">
                <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Acara</label>
                <select name="acara_id" onchange="this.form.submit()"
                        class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                    <option value="0">Semua Acara</option>
                    <?php foreach ($daftarAcara as $ac): ?>
                        <option value="<?= (int) $ac['id'] ?>" <?= (int) $ac['id'] === $filterAcaraId ? 'selected' : '' ?>>
                            <?= htmlspecialchars($ac['judul'], ENT_QUOTES, 'UTF-8') ?> (<?= !empty($ac['tanggal_mulai']) ? date('d M Y', strtotime($ac['tanggal_mulai'])) : '-' ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="md:col-span-3">
                <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Sesi Absensi</label>
                <select name="sesi_id" onchange="this.form.submit()"
                        class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                    <option value="0">Semua Sesi</option>
                    <?php foreach ($daftarSesi as $ss): ?>
                        <option value="<?= (int) $ss['id'] ?>" <?= (int) $ss['id'] === $filterSesiId ? 'selected' : '' ?>>
                            <?= htmlspecialchars($ss['nama_sesi'], ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="md:col-span-2">
                <a href="laporan.php"
                   class="block w-full text-center px-3.5 py-2 rounded-xl bg-slate-100 hover:bg-emerald-50 text-slate-700 hover:text-emerald-800 border border-slate-200 text-xs font-bold transition">
                    Reset Filter
                </a>
            </div>
        </div>
    </form>
</div>

<!-- RINGKASAN PER ACARA (TABEL) + GRAFIK -->
<div class="grid grid-cols-1 xl:grid-cols-12 gap-5 mb-5 items-start">
    <div class="xl:col-span-7 bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-2xs">
        <div class="mb-3">
            <h3 class="text-base font-extrabold text-slate-900">Ringkasan Kehadiran per Acara</h3>
            <p class="text-xs text-slate-500">Persentase hadir dihitung dari check-in hadir dibanding pendaftar terdaftar</p>
        </div>

        <div class="overflow-x-auto -mx-4 sm:mx-0">
            <div class="inline-block min-w-full align-middle px-4 sm:px-0">
                <table class="w-full text-left border-collapse text-xs sm:text-sm">
                    <thead>
                        <tr class="border-b border-slate-200 text-[11px] uppercase text-slate-500 bg-slate-50/80">
                            <th class="py-2.5 px-3">Acara</th>
                            <th class="py-2.5 px-3 text-right">Daftar</th>
                            <th class="py-2.5 px-3 text-right">Hadir</th>
                            <th class="py-2.5 px-3 w-32 sm:w-36">Capaian</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php if (empty($rekapAcara)): ?>
                            <tr>
                                <td colspan="4" class="py-6 px-3 text-center text-slate-500">Belum ada data rekap acara untuk periode ini.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($rekapAcara as $rkItem): ?>
                                <?php
                                $pDf = (int) ($rkItem['jml_pendaftar'] ?? 0);
                                $pHd = (int) ($rkItem['jml_hadir'] ?? 0);
                                $pct = $pDf > 0 ? min(100, round(($pHd / $pDf) * 100)) : 0;
                                ?>
                                <tr class="hover:bg-slate-50/70 transition">
                                    <td class="py-2.5 px-3">
                                        <div class="font-bold text-slate-900"><?= htmlspecialchars($rkItem['judul'], ENT_QUOTES, 'UTF-8') ?></div>
                                        <div class="text-[11px] text-slate-400">
                                            <?= !empty($rkItem['tanggal_mulai']) ? date('d M Y', strtotime($rkItem['tanggal_mulai'])) : '-' ?> • <?= htmlspecialchars($rkItem['lokasi'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                    </td>
                                    <td class="py-2.5 px-3 text-right font-semibold text-slate-700 whitespace-nowrap"><?= $pDf ?></td>
                                    <td class="py-2.5 px-3 text-right font-extrabold text-emerald-700 whitespace-nowrap"><?= $pHd ?></td>
                                    <td class="py-2.5 px-3">
                                        <div class="flex items-center justify-between text-[11px] font-bold text-emerald-900 mb-1">
                                            <span><?= $pct ?>%</span>
                                        </div>
                                        <div class="w-full h-2 rounded-full bg-emerald-100/80 overflow-hidden">
                                            <div class="h-full rounded-full bg-emerald-600" style="width: <?= $pct ?>%;"></div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="xl:col-span-5 bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-2xs">
        <div class="flex items-center justify-between gap-2 mb-3">
            <div>
                <h3 class="text-base font-extrabold text-slate-900">Perbandingan Grafik</h3>
                <p class="text-xs text-slate-500">Pendaftar terdaftar vs check-in hadir</p>
            </div>
            <span class="text-[11px] font-semibold text-slate-400"><?= count($chartLabels) ?> acara</span>
        </div>

        <div class="relative w-full h-72 sm:h-80">
            <canvas id="chartLaporanKehadiran"></canvas>
        </div>
    </div>
</div>

<!-- REKAP KEHADIRAN PER SESI ABSENSI -->
<div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-2xs">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4 pb-3 border-b border-slate-100">
        <div>
            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Rekap Kehadiran per Sesi Absensi</h3>
            <p class="text-xs text-slate-500">Ringkasan capaian tiap sesi dalam bentuk kartu</p>
        </div>
        <input type="text" id="cariRekapSesi" onkeyup="filterRekapSesi()"
               placeholder="Cari nama sesi atau acara..."
               class="w-full sm:w-64 px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
    </div>

    <?php if (empty($rekapSesi)): ?>
        <div class="py-7 px-4 text-center text-xs sm:text-sm text-slate-500 rounded-xl border border-dashed border-slate-200">
            Belum ada data sesi absensi untuk filter yang dipilih.
        </div>
    <?php else: ?>
        <div id="gridRekapSesi" class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3.5">
            <?php foreach ($rekapSesi as $rs): ?>
                <?php
                $sDf    = (int) ($rs['jml_pendaftar'] ?? 0);
                $sHd    = (int) ($rs['jml_hadir'] ?? 0);
                $sPct   = $sDf > 0 ? min(100, round(($sHd / $sDf) * 100)) : 0;
                $isOpen = !empty($rs['is_open']);
                ?>
                <div class="sesi-rekap-card rounded-2xl border border-slate-200/90 bg-slate-50/40 hover:bg-white hover:border-emerald-400/70 p-4 transition flex flex-col justify-between gap-3">
                    <div>
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="text-sm font-extrabold text-slate-900 truncate">
                                    <?= htmlspecialchars($rs['nama_sesi'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                </div>
                                <div class="text-xs text-slate-500 truncate mt-0.5">
                                    <?= htmlspecialchars($rs['judul_acara'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                </div>
                            </div>
                            <span class="shrink-0 px-2 py-0.5 rounded-full text-[11px] font-bold border <?= $isOpen ? 'bg-emerald-50 text-emerald-800 border-emerald-200/80' : 'bg-white text-slate-600 border-slate-200' ?>">
                                <?= $isOpen ? 'Terbuka' : 'Ditutup' ?>
                            </span>
                        </div>

                        <?php if (!empty($rs['waktu_buka'])): ?>
                            <div class="text-[11px] text-slate-400 mt-2">
                                Dibuka: <?= date('d M Y H:i', strtotime($rs['waktu_buka'])) ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div>
                        <div class="flex items-baseline justify-between text-xs mb-1.5">
                            <span class="text-slate-600">
                                <strong class="text-base font-extrabold text-emerald-700"><?= $sHd ?></strong>
                                <span class="text-slate-400">/ <?= $sDf ?> terdaftar</span>
                            </span>
                            <span class="font-extrabold text-slate-800"><?= $sPct ?>%</span>
                        </div>
                        <div class="w-full h-1.5 rounded-full bg-slate-200/80 overflow-hidden">
                            <div class="h-full rounded-full bg-emerald-600" style="width: <?= $sPct ?>%;"></div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<script>
function toggleLaporanExportMenu() {
    const menu = document.getElementById('menu-laporan-export');
    if (menu) menu.classList.toggle('hidden');
}

function tutupLaporanExportMenu() {
    const menu = document.getElementById('menu-laporan-export');
    if (menu) menu.classList.add('hidden');
}

document.addEventListener('click', function (e) {
    const menu = document.getElementById('menu-laporan-export');
    if (!menu) return;
    if (!e.target.closest('#menu-laporan-export') && !e.target.closest('button[onclick="toggleLaporanExportMenu()"]')) {
        menu.classList.add('hidden');
    }
});

function filterRekapSesi() {
    const input = document.getElementById('cariRekapSesi');
    const q = (input ? input.value : '').trim().toLowerCase();
    document.querySelectorAll('#gridRekapSesi .sesi-rekap-card').forEach(card => {
        const match = !q || card.textContent.toLowerCase().includes(q);
        card.classList.toggle('hidden', !match);
    });
}

(function initLaporanChart() {
    const canvas = document.getElementById('chartLaporanKehadiran');
    if (!canvas || typeof Chart === 'undefined') return;

    const rawLabels = <?= json_encode($chartLabels, JSON_UNESCAPED_UNICODE) ?>;
    const terdaftar = <?= json_encode($chartTerdaftar) ?>;
    const hadir     = <?= json_encode($chartHadir) ?>;

    const labels = rawLabels.length
        ? rawLabels.map((txt, idx) => '#' + (idx + 1) + ' ' + (txt.length > 18 ? txt.slice(0, 17) + '…' : txt))
        : ['Belum Ada Data'];

    new Chart(canvas, {
        type: 'bar',
        data: {
            labels: labels,
            datasets: [
                {
                    label: 'Terdaftar',
                    data: terdaftar.length ? terdaftar : [0],
                    backgroundColor: 'rgba(148, 163, 184, 0.7)',
                    borderColor: 'rgb(100, 116, 139)',
                    borderWidth: 1,
                    borderRadius: 6
                },
                {
                    label: 'Hadir',
                    data: hadir.length ? hadir : [0],
                    backgroundColor: 'rgba(5, 150, 105, 0.85)',
                    borderColor: 'rgb(4, 120, 87)',
                    borderWidth: 1,
                    borderRadius: 6
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    position: 'bottom',
                    labels: {
                        boxWidth: 12,
                        font: { size: 11 }
                    }
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: { precision: 0 }
                }
            }
        }
    });
})();
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
