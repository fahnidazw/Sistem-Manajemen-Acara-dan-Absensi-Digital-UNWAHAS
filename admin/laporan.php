<?php
require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Laporan & Rekap Kehadiran';
$activeNav = 'laporan';
$subLabel  = 'Rekapitulasi pendaftaran, kehadiran per acara & sesi, serta ekspor data UNWAHAS';

$filterAcaraId = (int) ($_GET['acara_id'] ?? 0);
$filterSesiId  = (int) ($_GET['sesi_id'] ?? 0);

$daftarAcara = [];
if ($resAc = mysqli_query($koneksi, "SELECT id, judul, lokasi, tanggal_mulai, status FROM acara ORDER BY tanggal_mulai DESC")) {
    while ($acRow = mysqli_fetch_assoc($resAc)) {
        $daftarAcara[] = $acRow;
    }
}

$daftarSesi = [];
if ($filterAcaraId > 0) {
    $stmtSesiFilter = mysqli_prepare(
        $koneksi,
        "SELECT id, acara_id, nama_sesi, is_open FROM sesi_absensi WHERE acara_id = ? ORDER BY waktu_buka ASC"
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

$rekapAcara = [];
$whereAcaraSql = $filterAcaraId > 0 ? "WHERE a.id = " . $filterAcaraId : "";
$sqlRekapAcara = "
    SELECT
        a.id,
        a.judul,
        a.lokasi,
        a.tanggal_mulai,
        a.kuota,
        a.status,
        COUNT(DISTINCT CASE WHEN p.status_pendaftaran = 'terdaftar' THEN p.id END) AS jml_pendaftar,
        COUNT(DISTINCT CASE WHEN ab.status_kehadiran IN ('hadir','koreksi') THEN ab.id END) AS jml_hadir
    FROM acara a
    LEFT JOIN pendaftaran p ON p.acara_id = a.id
    LEFT JOIN sesi_absensi sa ON sa.acara_id = a.id
    LEFT JOIN absensi ab ON ab.sesi_absensi_id = sa.id AND ab.pendaftaran_id = p.id
    {$whereAcaraSql}
    GROUP BY a.id
    ORDER BY a.tanggal_mulai DESC
";
if ($resRekap = mysqli_query($koneksi, $sqlRekapAcara)) {
    while ($rk = mysqli_fetch_assoc($resRekap)) {
        $rekapAcara[] = $rk;
    }
}

$detailAbsensi = [];
$whereDetail = [];
$paramsDetail = [];
$typesDetail = '';

if ($filterAcaraId > 0) {
    $whereDetail[] = "a.id = ?";
    $paramsDetail[] = $filterAcaraId;
    $typesDetail .= 'i';
}

if ($filterSesiId > 0) {
    $whereDetail[] = "ab.sesi_absensi_id = ?";
    $paramsDetail[] = $filterSesiId;
    $typesDetail .= 'i';
}

$sqlDetail = "
    SELECT
        ab.id,
        ab.waktu_checkin,
        ab.metode,
        ab.status_kehadiran,
        ab.catatan,
        COALESCE(NULLIF(p.nama_lengkap, ''), u.name) AS nama_peserta,
        COALESCE(NULLIF(p.nim_nik, ''), u.nim_nik) AS nim_nik,
        COALESCE(NULLIF(p.fakultas, ''), u.fakultas) AS fakultas_peserta,
        a.judul AS judul_acara,
        sa.nama_sesi,
        pt.name AS nama_petugas
    FROM absensi ab
    INNER JOIN sesi_absensi sa ON sa.id = ab.sesi_absensi_id
    INNER JOIN acara a ON a.id = sa.acara_id
    INNER JOIN pendaftaran p ON p.id = ab.pendaftaran_id
    LEFT JOIN users u ON u.id = p.user_id
    LEFT JOIN users pt ON pt.id = ab.petugas_id
    " . (!empty($whereDetail) ? "WHERE " . implode(' AND ', $whereDetail) : "") . "
    ORDER BY ab.waktu_checkin DESC, ab.id DESC
    LIMIT 250
";

$stmtDetail = mysqli_prepare($koneksi, $sqlDetail);
if ($stmtDetail) {
    if (!empty($paramsDetail)) {
        mysqli_stmt_bind_param($stmtDetail, $typesDetail, ...$paramsDetail);
    }
    mysqli_stmt_execute($stmtDetail);
    $resDetail = mysqli_stmt_get_result($stmtDetail);
    while ($dtRow = mysqli_fetch_assoc($resDetail)) {
        $detailAbsensi[] = $dtRow;
    }
    mysqli_stmt_close($stmtDetail);
}

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="laporan_kehadiran_unwahas_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['ID Absensi', 'Waktu Check-In', 'Nama Peserta', 'NIM/NIK', 'Fakultas', 'Acara', 'Sesi', 'Metode', 'Status', 'Petugas']);

    foreach ($detailAbsensi as $dCsv) {
        fputcsv($out, [
            $dCsv['id'],
            $dCsv['waktu_checkin'],
            $dCsv['nama_peserta'] ?: '-',
            $dCsv['nim_nik'] ?: '-',
            $dCsv['fakultas_peserta'] ?: '-',
            $dCsv['judul_acara'] ?: '-',
            $dCsv['nama_sesi'] ?: '-',
            $dCsv['metode'] ?: 'manual',
            $dCsv['status_kehadiran'] ?: 'hadir',
            $dCsv['nama_petugas'] ?: '-',
        ]);
    }
    fclose($out);
    exit;
}

$totalAcaraLap = count($rekapAcara);
$totalPendaftarLap = array_sum(array_map(fn($r) => (int) ($r['jml_pendaftar'] ?? 0), $rekapAcara));
$totalHadirLap = array_sum(array_map(fn($r) => (int) ($r['jml_hadir'] ?? 0), $rekapAcara));
$totalBelumHadirLap = max(0, $totalPendaftarLap - $totalHadirLap);
$persenKehadiranLap = $totalPendaftarLap > 0 ? min(100, round(($totalHadirLap / $totalPendaftarLap) * 100)) : 0;

$chartLabels = array_map(fn($r) => mb_strimwidth((string) ($r['judul'] ?? ''), 0, 24, '...'), $rekapAcara);
$chartTerdaftar = array_map(fn($r) => (int) ($r['jml_pendaftar'] ?? 0), $rekapAcara);
$chartHadir = array_map(fn($r) => (int) ($r['jml_hadir'] ?? 0), $rekapAcara);

$exportQuery = http_build_query([
    'acara_id' => $filterAcaraId,
    'sesi_id'  => $filterSesiId,
    'export'   => 'csv',
]);

require_once __DIR__ . '/../header.php';
?>

<style>
    .laporan-banner-bg {
        background-image:
            radial-gradient(circle at 14% 20%, rgba(163, 230, 53, 0.16) 0%, transparent 42%),
            radial-gradient(circle at 86% 78%, rgba(45, 212, 191, 0.24) 0%, transparent 45%),
            linear-gradient(125deg, #065f46 0%, #064e3b 50%, #115e59 100%);
    }
    @media print {
        .no-print {
            display: none !important;
        }
    }
</style>

<!-- HEADER LAPORAN (TEMA EMERALD/TEAL/LIME) -->
<div class="laporan-banner-bg relative overflow-hidden rounded-2xl sm:rounded-3xl text-white p-5 sm:p-7 mb-5 sm:mb-6 shadow-xl border border-emerald-500/35">
    <svg class="pointer-events-none absolute inset-0 w-full h-full opacity-20" viewBox="0 0 900 220" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
        <circle cx="775" cy="44" r="78" fill="none" stroke="#a7f3d0" stroke-width="1.5" stroke-dasharray="6 6" class="anim-drift-slow"/>
        <rect x="645" y="124" width="64" height="64" rx="16" fill="#34d399" fill-opacity="0.18" transform="rotate(14 677 156)" class="anim-float-soft"/>
    </svg>

    <div class="relative z-10 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div class="min-w-0">
            <span class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-white/10 border border-white/20 text-[11px] sm:text-xs font-semibold text-lime-200">
                <span class="w-2 h-2 rounded-full bg-lime-300 animate-ping"></span>
                Attendance & Recap Report
            </span>
            <h2 class="text-xl sm:text-3xl font-extrabold tracking-tight mt-2.5 break-words">
                Laporan & Rekap Kehadiran Peserta
            </h2>
            <p class="text-xs sm:text-sm text-emerald-100/90 mt-1 max-w-2xl">
                Rekapitulasi pendaftaran, kehadiran per acara dan sesi, grafik perbandingan, serta unduh data CSV atau cetak halaman.
            </p>
        </div>

        <div class="no-print flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5 shrink-0">
            <a href="?<?= htmlspecialchars($exportQuery, ENT_QUOTES, 'UTF-8') ?>"
               class="inline-flex items-center justify-center px-4 py-2.5 rounded-xl bg-lime-400 hover:bg-lime-300 text-emerald-950 text-xs sm:text-sm font-extrabold shadow-md transition text-center">
                Unduh CSV
            </a>
            <button type="button" onclick="window.print()"
                    class="inline-flex items-center justify-center px-4 py-2.5 rounded-xl bg-white/15 hover:bg-white/25 border border-white/20 text-white text-xs sm:text-sm font-bold backdrop-blur-xs transition cursor-pointer">
                Cetak Halaman
            </button>
        </div>
    </div>
</div>

<!-- RINGKASAN METRIK LAPORAN -->
<div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3 sm:gap-4 mb-5 sm:mb-6">
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Jumlah Acara</div>
        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-slate-900"><?= $totalAcaraLap ?></div>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Terdaftar</div>
        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-slate-900"><?= $totalPendaftarLap ?></div>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Check-In Hadir</div>
        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-emerald-700"><?= $totalHadirLap ?></div>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Belum Hadir</div>
        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-teal-700"><?= $totalBelumHadirLap ?></div>
    </div>
    <div class="col-span-2 sm:col-span-1 bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Rasio Kehadiran</div>
        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-emerald-700"><?= $persenKehadiranLap ?>%</div>
    </div>
</div>

<!-- FILTER PARAMETER LAPORAN -->
<div class="no-print bg-white rounded-2xl border border-slate-200/90 p-4 mb-5 sm:mb-6 shadow-xs">
    <form method="GET" action="" class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
        <div class="md:col-span-5">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Acara</label>
            <select name="acara_id" onchange="this.form.submit()"
                    class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                <option value="0">Semua Acara</option>
                <?php foreach ($daftarAcara as $ac): ?>
                    <option value="<?= (int) $ac['id'] ?>" <?= (int) $ac['id'] === $filterAcaraId ? 'selected' : '' ?>>
                        <?= htmlspecialchars($ac['judul'], ENT_QUOTES, 'UTF-8') ?> (<?= date('d M Y', strtotime($ac['tanggal_mulai'])) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="md:col-span-5">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Sesi Absensi</label>
            <select name="sesi_id" onchange="this.form.submit()"
                    class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                <option value="0">Semua Sesi</option>
                <?php foreach ($daftarSesi as $ss): ?>
                    <option value="<?= (int) $ss['id'] ?>" <?= (int) $ss['id'] === $filterSesiId ? 'selected' : '' ?>>
                        <?= htmlspecialchars($ss['nama_sesi'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="md:col-span-2">
            <a href="<?= htmlspecialchars(baseUrl('admin/laporan.php'), ENT_QUOTES, 'UTF-8') ?>"
               class="block w-full text-center px-3.5 py-2 rounded-xl bg-emerald-50 hover:bg-emerald-100 text-emerald-900 border border-emerald-200/80 text-xs font-bold transition">
                Reset Filter
            </a>
        </div>
    </form>
</div>

<!-- RINGKASAN PER ACARA + GRAFIK -->
<div class="grid grid-cols-1 xl:grid-cols-12 gap-5 sm:gap-6 mb-5 sm:mb-6">
    <div class="xl:col-span-7 bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-xs">
        <div class="mb-3">
            <h3 class="text-base font-extrabold text-slate-900">Ringkasan Kehadiran per Acara</h3>
            <p class="text-xs text-slate-500">Persentase hadir dihitung dari check-in hadir dibanding pendaftar terdaftar</p>
        </div>

        <div class="overflow-x-auto -mx-4 sm:mx-0">
            <div class="inline-block min-w-full align-middle px-4 sm:px-0">
                <table class="w-full text-left border-collapse text-xs sm:text-sm">
                    <thead>
                        <tr class="border-b-2 border-slate-200 text-[11px] uppercase text-slate-500 bg-slate-50/90">
                            <th class="py-2.5 px-3">Acara</th>
                            <th class="py-2.5 px-3 text-right">Daftar</th>
                            <th class="py-2.5 px-3 text-right">Hadir</th>
                            <th class="py-2.5 px-3 w-32 sm:w-36">Capaian</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php if (empty($rekapAcara)): ?>
                            <tr>
                                <td colspan="4" class="py-6 px-3 text-center text-slate-500">Belum ada data rekap acara.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($rekapAcara as $rkItem): ?>
                                <?php
                                $pDf = (int) ($rkItem['jml_pendaftar'] ?? 0);
                                $pHd = (int) ($rkItem['jml_hadir'] ?? 0);
                                $pct = $pDf > 0 ? min(100, round(($pHd / $pDf) * 100)) : 0;
                                ?>
                                <tr class="hover:bg-emerald-50/40 transition">
                                    <td class="py-2.5 px-3">
                                        <div class="font-bold text-slate-900"><?= htmlspecialchars($rkItem['judul'], ENT_QUOTES, 'UTF-8') ?></div>
                                        <div class="text-[11px] text-slate-400"><?= date('d M Y', strtotime($rkItem['tanggal_mulai'])) ?> • <?= htmlspecialchars($rkItem['lokasi'], ENT_QUOTES, 'UTF-8') ?></div>
                                    </td>
                                    <td class="py-2.5 px-3 text-right font-semibold text-slate-700 whitespace-nowrap"><?= $pDf ?></td>
                                    <td class="py-2.5 px-3 text-right font-extrabold text-emerald-700 whitespace-nowrap"><?= $pHd ?></td>
                                    <td class="py-2.5 px-3">
                                        <div class="flex items-center justify-between text-[11px] font-bold text-emerald-900 mb-1">
                                            <span><?= $pct ?>%</span>
                                        </div>
                                        <div class="w-full h-2 rounded-full bg-emerald-100/80 overflow-hidden">
                                            <div class="h-full rounded-full bg-gradient-to-r from-emerald-600 to-teal-500" style="width: <?= $pct ?>%;"></div>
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

    <div class="xl:col-span-5 bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-xs flex flex-col justify-between">
        <div>
            <h3 class="text-base font-extrabold text-slate-900">Perbandingan Grafik</h3>
            <p class="text-xs text-slate-500 mb-3">Pendaftar terdaftar vs check-in hadir</p>
        </div>
        <div class="relative h-56 sm:h-60 w-full">
            <canvas id="chartLaporanKehadiran"></canvas>
        </div>
    </div>
</div>

<!-- RINCIAN CHECK-IN -->
<div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-xs">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4 pb-3 border-b border-slate-100">
        <div>
            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Rincian Check-In Peserta</h3>
            <p class="text-xs text-slate-500">Maksimal 250 entri kehadiran terbaru sesuai filter aktif</p>
        </div>
        <input type="text" id="cariLaporan" onkeyup="filterTabelLaporan()"
               placeholder="Saring nama, NIM/NIK, sesi..."
               class="no-print w-full sm:w-64 px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
    </div>

    <div class="overflow-x-auto -mx-4 sm:mx-0">
        <div class="inline-block min-w-full align-middle px-4 sm:px-0">
            <table id="tabelLaporan" class="w-full text-left border-collapse text-xs sm:text-sm">
                <thead>
                    <tr class="border-b-2 border-slate-200 text-[11px] uppercase text-slate-500 bg-slate-50/90">
                        <th class="py-2.5 px-3 sm:px-3.5">Waktu</th>
                        <th class="py-2.5 px-3 sm:px-3.5">Peserta</th>
                        <th class="py-2.5 px-3 sm:px-3.5">NIM / NIK</th>
                        <th class="py-2.5 px-3 sm:px-3.5">Acara & Sesi</th>
                        <th class="py-2.5 px-3 sm:px-3.5">Metode</th>
                        <th class="py-2.5 px-3 sm:px-3.5">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($detailAbsensi)): ?>
                        <tr>
                            <td colspan="6" class="py-7 px-4 text-center text-slate-500">Belum ada data check-in untuk filter yang dipilih.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($detailAbsensi as $dt): ?>
                            <tr class="hover:bg-emerald-50/40 transition">
                                <td class="py-2.5 px-3 sm:px-3.5 text-slate-600 whitespace-nowrap text-xs font-medium">
                                    <?= !empty($dt['waktu_checkin']) ? date('d M Y H:i', strtotime($dt['waktu_checkin'])) : '-' ?>
                                </td>
                                <td class="py-2.5 px-3 sm:px-3.5 font-bold text-slate-900">
                                    <div><?= htmlspecialchars($dt['nama_peserta'] ?: '-', ENT_QUOTES, 'UTF-8') ?></div>
                                    <?php if (!empty($dt['fakultas_peserta'])): ?>
                                        <div class="text-xs font-normal text-slate-400"><?= htmlspecialchars($dt['fakultas_peserta'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="py-2.5 px-3 sm:px-3.5 font-mono text-xs text-slate-600 whitespace-nowrap">
                                    <?= htmlspecialchars($dt['nim_nik'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td class="py-2.5 px-3 sm:px-3.5 text-slate-700">
                                    <div class="font-semibold text-xs sm:text-sm"><?= htmlspecialchars($dt['judul_acara'] ?: '-', ENT_QUOTES, 'UTF-8') ?></div>
                                    <div class="text-[11px] text-slate-400"><?= htmlspecialchars($dt['nama_sesi'] ?: '-', ENT_QUOTES, 'UTF-8') ?></div>
                                </td>
                                <td class="py-2.5 px-3 sm:px-3.5 whitespace-nowrap">
                                    <span class="px-2 py-0.5 rounded-md text-[11px] font-bold uppercase bg-emerald-50 text-emerald-800 border border-emerald-200/70">
                                        <?= htmlspecialchars($dt['metode'] ?: 'manual', ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                                <td class="py-2.5 px-3 sm:px-3.5 whitespace-nowrap">
                                    <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200/70">
                                        <?= htmlspecialchars($dt['status_kehadiran'] ?: 'hadir', ENT_QUOTES, 'UTF-8') ?>
                                    </span>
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
(function initLaporanChart() {
    const canvas = document.getElementById('chartLaporanKehadiran');
    if (!canvas || typeof Chart === 'undefined') return;

    const labels = <?= json_encode($chartLabels, JSON_UNESCAPED_UNICODE) ?>;
    const terdaftar = <?= json_encode($chartTerdaftar) ?>;
    const hadir = <?= json_encode($chartHadir) ?>;

    new Chart(canvas, {
        type: 'bar',
        data: {
            labels: labels.length ? labels : ['Belum Ada Data'],
            datasets: [
                {
                    label: 'Terdaftar',
                    data: terdaftar.length ? terdaftar : [0],
                    backgroundColor: '#cbd5e1',
                    borderRadius: 6
                },
                {
                    label: 'Hadir',
                    data: hadir.length ? hadir : [0],
                    backgroundColor: '#059669',
                    borderRadius: 6
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: { precision: 0 }
                }
            }
        }
    });
})();

function filterTabelLaporan() {
    const q = (document.getElementById('cariLaporan')?.value || '').toLowerCase();
    const rows = document.querySelectorAll('#tabelLaporan tbody tr');
    rows.forEach(row => {
        if (row.children.length === 1) return;
        row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
}
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
