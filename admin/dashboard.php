<?php
require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Dashboard Admin';
$activeNav = 'dashboard';
$subLabel  = 'Ringkasan acara, kehadiran real-time, dan sesi aktif UNWAHAS';

$totalAcara     = 0;
$totalPendaftar = 0;
$totalHadir     = 0;

if ($res = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM acara")) {
    $totalAcara = (int) (mysqli_fetch_assoc($res)['jml'] ?? 0);
}

if ($res = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM pendaftaran WHERE status_pendaftaran = 'terdaftar'")) {
    $totalPendaftar = (int) (mysqli_fetch_assoc($res)['jml'] ?? 0);
}

if ($res = mysqli_query($koneksi, "SELECT COUNT(DISTINCT pendaftaran_id) AS jml FROM absensi WHERE status_kehadiran IN ('hadir','koreksi')")) {
    $totalHadir = (int) (mysqli_fetch_assoc($res)['jml'] ?? 0);
}

$persenHadir = $totalPendaftar > 0
    ? round(($totalHadir / $totalPendaftar) * 100, 1)
    : 0;

$acaraList = [];

$sqlAcara = "
    SELECT
        a.id,
        a.judul,
        a.fakultas,
        a.lokasi,
        a.tanggal_mulai,
        a.status,
        COUNT(DISTINCT p.id) AS jml_terdaftar,
        COUNT(DISTINCT CASE
            WHEN ab.status_kehadiran IN ('hadir','koreksi')
            THEN ab.pendaftaran_id
        END) AS jml_hadir
    FROM acara a
    LEFT JOIN pendaftaran p
        ON p.acara_id = a.id
        AND p.status_pendaftaran = 'terdaftar'
    LEFT JOIN sesi_absensi sa
        ON sa.acara_id = a.id
    LEFT JOIN absensi ab
        ON ab.sesi_absensi_id = sa.id
        AND ab.pendaftaran_id = p.id
    GROUP BY
        a.id, a.judul, a.fakultas, a.lokasi,
        a.tanggal_mulai, a.status
    ORDER BY a.tanggal_mulai DESC
    LIMIT 12
";

if ($resAcara = mysqli_query($koneksi, $sqlAcara)) {
    while ($row = mysqli_fetch_assoc($resAcara)) {
        $acaraList[] = $row;
    }
}

$sesiAktif = [];

$sqlSesi = "
    SELECT
        sa.id,
        sa.nama_sesi,
        sa.waktu_buka,
        sa.waktu_tutup,
        a.judul AS nama_acara
    FROM sesi_absensi sa
    INNER JOIN acara a ON a.id = sa.acara_id
    WHERE sa.is_open = 1
    ORDER BY sa.waktu_buka DESC
    LIMIT 5
";

if ($resSesi = mysqli_query($koneksi, $sqlSesi)) {
    while ($row = mysqli_fetch_assoc($resSesi)) {
        $sesiAktif[] = $row;
    }
}

$chartLabels = array_map(
    fn($r) => $r['judul'],
    $acaraList
);

$chartTerdaftar = array_map(
    fn($r) => (int) $r['jml_terdaftar'],
    $acaraList
);

$chartHadir = array_map(
    fn($r) => (int) $r['jml_hadir'],
    $acaraList
);

require_once __DIR__ . '/../header.php';
?>

<style>

/* =====================================
   HERO BANNER
===================================== */

.hero-motif {
    background-image:
        radial-gradient(
            circle at 12% 20%,
            rgba(163, 230, 53, 0.16) 0%,
            transparent 40%
        ),
        radial-gradient(
            circle at 88% 75%,
            rgba(45, 212, 191, 0.22) 0%,
            transparent 45%
        ),
        linear-gradient(
            125deg,
            #065f46 0%,
            #064e3b 48%,
            #134e4a 100%
        );
}

/* =====================================
   ANIMASI DASHBOARD
===================================== */

@keyframes dashRise {
    from {
        opacity: 0;
        transform: translateY(12px);
    }

    to {
        opacity: 1;
        transform: translateY(0);
    }
}

@keyframes floatSlow {
    0%, 100% {
        transform: translateY(0);
    }

    50% {
        transform: translateY(-6px);
    }
}

@keyframes driftRotate {
    from {
        transform: rotate(0deg);
    }

    to {
        transform: rotate(360deg);
    }
}

@keyframes barPulse {
    0%, 100% {
        transform: scaleY(1);
        opacity: 0.85;
    }

    50% {
        transform: scaleY(0.68);
        opacity: 1;
    }
}

@keyframes scanSweep {
    0% {
        transform: translateY(-100%);
        opacity: 0;
    }

    20%, 80% {
        opacity: 0.7;
    }

    100% {
        transform: translateY(260%);
        opacity: 0;
    }
}

/* =====================================
   GELOMBANG KARTU STATISTIK
===================================== */

@keyframes waveMotion {
    0%, 100% {
        transform: translateY(0);
    }

    25% {
        transform: translateY(-12px);
    }

    50% {
        transform: translateY(0);
    }

    75% {
        transform: translateY(6px);
    }
}

.anim-wave-card {
    animation: waveMotion 3s ease-in-out infinite;
    transition:
        box-shadow 0.3s ease,
        border-color 0.3s ease;
    will-change: transform;
}

/* Jeda setiap kartu agar gerakannya berurutan */

.anim-wave-card.wave-1 {
    animation-delay: 0s;
}

.anim-wave-card.wave-2 {
    animation-delay: 0.4s;
}

.anim-wave-card.wave-3 {
    animation-delay: 0.8s;
}

.anim-wave-card.wave-4 {
    animation-delay: 1.2s;
}

.anim-wave-card:hover {
    border-color: rgba(16, 185, 129, 0.5);
    box-shadow: 0 15px 30px rgba(5, 150, 105, 0.15);
}

/* =====================================
   RESPONSIVE & REDUCED MOTION
===================================== */

@media (max-width: 640px) {
    .anim-wave-card:hover {
        box-shadow: none;
    }
}

@media (prefers-reduced-motion: reduce) {
    .anim-dash-enter,
    .anim-float-soft,
    .anim-drift-slow,
    .anim-mini-bar,
    .anim-scan-line,
    .anim-wave-card,
    .dash-row {
        animation: none !important;
        transition: none !important;
        transform: none !important;
    }
}

</style>


<!-- =====================================
     HERO BANNER
===================================== -->

<div class="hero-motif anim-dash-enter relative overflow-hidden rounded-3xl text-white p-6 sm:p-7 mb-6 shadow-xl border border-emerald-600/40"
     style="--dash-idx: 0;">

    <svg class="pointer-events-none absolute inset-0 w-full h-full opacity-20"
         viewBox="0 0 900 260"
         preserveAspectRatio="xMidYMid slice"
         xmlns="http://www.w3.org/2000/svg">

        <defs>
            <pattern id="heroDots" width="24" height="24"
                     patternUnits="userSpaceOnUse">
                <circle cx="4" cy="4" r="1.4" fill="#d9f99d"/>
            </pattern>
        </defs>

        <rect width="900" height="260" fill="url(#heroDots)"/>

        <circle cx="760" cy="45" r="85"
                fill="none"
                stroke="#6ee7b7"
                stroke-width="1.5"
                stroke-dasharray="7 7"
                class="anim-drift-slow"/>

        <rect x="610" y="165" width="76" height="76"
              rx="18"
              fill="#34d399"
              fill-opacity="0.14"
              transform="rotate(-12 648 203)"
              class="anim-float-soft"/>
    </svg>

    <div class="relative z-10 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-6">

        <div class="max-w-2xl">

            <span class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-white/10 backdrop-blur-xs border border-white/20 text-xs font-semibold text-lime-200">
                <span class="w-2 h-2 rounded-full bg-lime-300 animate-ping"></span>
                Pusat Kendali Acara UNWAHAS
            </span>

            <h2 class="text-2xl sm:text-3xl font-extrabold tracking-tight mt-3 text-white">
                Halo, <?= htmlspecialchars($_SESSION['name'] ?? 'Admin', ENT_QUOTES, 'UTF-8') ?>!
            </h2>

            <p class="text-xs sm:text-sm text-emerald-100/95 mt-1.5 leading-relaxed">
                Pantau seluruh acara, buka sesi check-in, tinjau kehadiran peserta secara langsung, dan kelola laporan kegiatan kampus.
            </p>

            <div class="mt-5 flex flex-wrap items-center gap-2.5">

                <a href="<?= htmlspecialchars(baseUrl('admin/acara.php'), ENT_QUOTES, 'UTF-8') ?>"
                   class="px-4 py-2.5 rounded-xl bg-lime-400 hover:bg-lime-300 text-emerald-950 text-xs sm:text-sm font-extrabold shadow-md transition transform hover:-translate-y-0.5 active:scale-[0.99]">
                    + Buat Acara Baru
                </a>

                <a href="<?= htmlspecialchars(baseUrl('admin/scan_absensi.php'), ENT_QUOTES, 'UTF-8') ?>"
                   class="px-4 py-2.5 rounded-xl bg-white/10 hover:bg-white/20 border border-white/20 text-white text-xs sm:text-sm font-bold backdrop-blur-xs transition transform hover:-translate-y-0.5 active:scale-[0.99]">
                    Scan QR / KTM
                </a>

            </div>
        </div>

        <div class="hidden sm:flex items-center justify-center shrink-0 anim-float-soft">

            <div class="relative overflow-hidden w-44 h-36 rounded-2xl bg-white/10 backdrop-blur-xs border border-white/20 p-3.5 shadow-lg flex flex-col justify-between">

                <div class="anim-scan-line pointer-events-none absolute inset-x-0 top-0 h-8 bg-gradient-to-b from-lime-300/25 to-transparent"></div>

                <div class="relative z-10 flex items-center justify-between">

                    <span class="w-7 h-7 rounded-lg bg-lime-300/20 border border-lime-300/40 flex items-center justify-center text-lime-300 font-extrabold text-xs">
                        QR
                    </span>

                    <span class="inline-flex items-center gap-1 text-[10px] font-bold uppercase tracking-wider text-emerald-200 bg-emerald-950/50 px-2 py-0.5 rounded-full">
                        <span class="w-1.5 h-1.5 rounded-full bg-lime-300 animate-pulse"></span>
                        Live
                    </span>

                </div>

                <div class="relative z-10 grid grid-cols-4 gap-1.5 items-end h-12 pt-1">

                    <span class="anim-mini-bar bg-emerald-300/40 rounded-t h-5" style="animation-delay: 0ms;"></span>

                    <span class="anim-mini-bar bg-emerald-300/65 rounded-t h-8" style="animation-delay: 180ms;"></span>

                    <span class="anim-mini-bar bg-lime-300 rounded-t h-11" style="animation-delay: 360ms;"></span>

                    <span class="anim-mini-bar bg-teal-300/75 rounded-t h-7" style="animation-delay: 540ms;"></span>

                </div>

                <div class="relative z-10 text-[11px] font-semibold text-emerald-100 truncate">
                    Monitoring HadirAcara
                </div>

            </div>
        </div>

    </div>
</div>


<!-- =====================================
     4 KARTU STATISTIK BERGELOMBANG
===================================== -->

<div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 mb-6">

    <!-- TOTAL ACARA -->

    <div class="anim-dash-enter anim-wave-card wave-1 bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs"
         style="--dash-idx: 1;">

        <div class="text-xs font-bold uppercase tracking-wider text-slate-400">
            Total Acara
        </div>

        <div class="mt-2 text-3xl font-extrabold text-slate-900">
            <?= $totalAcara ?>
        </div>

        <div class="mt-1.5 text-xs font-medium text-emerald-700">
            Seluruh kegiatan UNWAHAS
        </div>

    </div>


    <!-- PESERTA TERDAFTAR -->

    <div class="anim-dash-enter anim-wave-card wave-2 bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs"
         style="--dash-idx: 2;">

        <div class="text-xs font-bold uppercase tracking-wider text-slate-400">
            Peserta Terdaftar
        </div>

        <div class="mt-2 text-3xl font-extrabold text-slate-900">
            <?= $totalPendaftar ?>
        </div>

        <div class="mt-1.5 text-xs font-medium text-slate-500">
            Status pendaftaran aktif
        </div>

    </div>


    <!-- SUDAH CHECK-IN -->

    <div class="anim-dash-enter anim-wave-card wave-3 bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs"
         style="--dash-idx: 3;">

        <div class="text-xs font-bold uppercase tracking-wider text-slate-400">
            Sudah Check-In
        </div>

        <div class="mt-2 text-3xl font-extrabold text-emerald-700">
            <?= $totalHadir ?>
        </div>

        <div class="mt-1.5 text-xs font-medium text-slate-500">
            Kehadiran tervalidasi
        </div>

    </div>


    <!-- PERSENTASE HADIR -->

    <div class="anim-dash-enter anim-wave-card wave-4 bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs"
         style="--dash-idx: 4;">

        <div class="text-xs font-bold uppercase tracking-wider text-slate-400">
            Persentase Hadir
        </div>

        <div class="mt-2 text-3xl font-extrabold text-teal-700">
            <?= $persenHadir ?>%
        </div>

        <div class="w-full bg-slate-100 h-2 rounded-full mt-2.5 overflow-hidden">

            <div class="bg-gradient-to-r from-emerald-600 to-teal-500 h-2 rounded-full transition-all duration-700"
                 style="width: <?= min(100, $persenHadir) ?>%">
            </div>

        </div>

    </div>

</div>


<!-- =====================================
     GRAFIK DAN SESI AKTIF
===================================== -->

<div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-6">

    <!-- GRAFIK -->

    <div class="lg:col-span-2 anim-dash-enter bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs hover:shadow-md transition"
         style="--dash-idx: 5;">

        <div class="flex items-center justify-between gap-2 mb-4">

            <div>
                <h2 class="font-extrabold text-slate-900">
                    Grafik Pendaftar vs Kehadiran
                </h2>

                <p class="text-xs text-slate-500">
                    Perbandingan jumlah terdaftar dan hadir per acara
                </p>
            </div>

            <span class="inline-flex items-center gap-1.5 text-xs font-bold px-3 py-1 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200/70">
                <span class="w-1.5 h-1.5 rounded-full bg-emerald-600 animate-pulse"></span>
                Real-Time
            </span>

        </div>

        <div class="relative h-64">
            <canvas id="adminChart"></canvas>
        </div>

    </div>


    <!-- SESI AKTIF -->

    <div class="anim-dash-enter bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs hover:shadow-md transition flex flex-col justify-between"
         style="--dash-idx: 6;">

        <div>

            <div class="flex items-center justify-between gap-2 mb-3">

                <h2 class="font-extrabold text-slate-900">
                    Sesi Absensi Aktif
                </h2>

                <span class="inline-flex items-center gap-1.5 text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-lime-100 text-emerald-900">

                    <?php if (!empty($sesiAktif)): ?>
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-600 animate-ping"></span>
                    <?php endif; ?>

                    <?= count($sesiAktif) ?> Buka

                </span>

            </div>

            <?php if (empty($sesiAktif)): ?>

                <div class="p-4 rounded-xl bg-slate-50 border border-dashed border-slate-200 text-xs text-slate-500 text-center my-4">
                    Belum ada sesi absensi yang sedang dibuka saat ini.
                </div>

            <?php else: ?>

                <div class="space-y-2.5">

                    <?php foreach ($sesiAktif as $sa): ?>

                        <div class="p-3 rounded-xl bg-emerald-50/70 border border-emerald-200/70 transition hover:bg-emerald-50 hover:translate-x-0.5">

                            <div class="flex items-center gap-1.5">

                                <span class="w-2 h-2 rounded-full bg-emerald-600 animate-pulse shrink-0"></span>

                                <div class="text-xs font-extrabold text-emerald-950 truncate">
                                    <?= htmlspecialchars($sa['nama_sesi'], ENT_QUOTES, 'UTF-8') ?>
                                </div>

                            </div>

                            <div class="text-[11px] text-emerald-800 truncate mt-0.5 pl-3.5">
                                <?= htmlspecialchars($sa['nama_acara'], ENT_QUOTES, 'UTF-8') ?>
                            </div>

                            <div class="text-[10px] text-slate-500 mt-1 pl-3.5">
                                <?= date('d M H:i', strtotime($sa['waktu_buka'])) ?>
                                –
                                <?= date('H:i', strtotime($sa['waktu_tutup'])) ?>
                            </div>

                        </div>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

        </div>

        <a href="<?= htmlspecialchars(baseUrl('admin/acara.php'), ENT_QUOTES, 'UTF-8') ?>"
           class="mt-4 block w-full text-center py-2.5 px-4 rounded-xl bg-emerald-800 hover:bg-emerald-700 text-white text-xs font-bold transition transform hover:-translate-y-0.5">
            Atur Sesi & Acara →
        </a>

    </div>

</div>


<!-- =====================================
     TABEL ACARA
===================================== -->

<div class="anim-dash-enter bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs"
     style="--dash-idx: 7;">

    <div class="flex flex-col md:flex-row md:items-center justify-between gap-3 mb-4">

        <div>
            <h2 class="font-extrabold text-slate-900">
                Daftar Kehadiran Acara
            </h2>

            <p class="text-xs text-slate-500">
                Cari berdasarkan judul acara, fakultas, atau lokasi
            </p>
        </div>

        <div class="flex flex-col sm:flex-row gap-2.5">

            <input
                type="text"
                id="cariAcara"
                onkeyup="filterAcara()"
                placeholder="Cari acara, fakultas, lokasi..."
                class="w-full sm:w-64 px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition"
            >

            <select
                id="filterStatus"
                onchange="filterAcara()"
                class="w-full sm:w-44 px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition"
            >
                <option value="">Semua Status</option>
                <option value="draft">Draft</option>
                <option value="pendaftaran_dibuka">Pendaftaran Dibuka</option>
                <option value="pendaftaran_ditutup">Pendaftaran Ditutup</option>
                <option value="sedang_berlangsung">Sedang Berlangsung</option>
                <option value="selesai">Selesai</option>
                <option value="dibatalkan">Dibatalkan</option>
            </select>

        </div>

    </div>

    <div class="overflow-x-auto">

        <table id="tabelAcara" class="w-full text-left border-collapse text-sm">

            <thead>
                <tr class="border-b border-slate-200 text-xs uppercase text-slate-500 bg-slate-50/90">
                    <th class="py-3 px-4">Nama Acara</th>
                    <th class="py-3 px-4">Fakultas & Lokasi</th>
                    <th class="py-3 px-4">Jadwal</th>
                    <th class="py-3 px-4">Hadir / Terdaftar</th>
                    <th class="py-3 px-4">Status</th>
                </tr>
            </thead>

            <tbody class="divide-y divide-slate-100">

                <?php if (empty($acaraList)): ?>

                    <tr>
                        <td colspan="5" class="py-7 px-4 text-center text-slate-500">
                            Belum ada data acara.
                            Klik
                            <a href="<?= htmlspecialchars(baseUrl('admin/acara.php'), ENT_QUOTES, 'UTF-8') ?>"
                               class="text-emerald-700 font-bold underline">
                                Buat Acara Baru
                            </a>
                            untuk memulai.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($acaraList as $ac): ?>

                        <?php $st = $ac['status']; ?>

                        <tr class="dash-row"
                            data-status="<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>">

                            <td class="py-3 px-4 font-bold text-slate-900">
                                <?= htmlspecialchars($ac['judul'], ENT_QUOTES, 'UTF-8') ?>
                            </td>

                            <td class="py-3 px-4 text-slate-600">

                                <div class="font-medium text-slate-700">
                                    <?= htmlspecialchars($ac['fakultas'] ?: 'Universitas', ENT_QUOTES, 'UTF-8') ?>
                                </div>

                                <div class="text-xs text-slate-400">
                                    <?= htmlspecialchars($ac['lokasi'], ENT_QUOTES, 'UTF-8') ?>
                                </div>

                            </td>

                            <td class="py-3 px-4 text-slate-600 whitespace-nowrap">
                                <?= date('d M Y H:i', strtotime($ac['tanggal_mulai'])) ?>
                            </td>

                            <td class="py-3 px-4 font-bold text-slate-800">

                                <span class="text-emerald-700">
                                    <?= (int) $ac['jml_hadir'] ?>
                                </span>

                                <span class="text-slate-400 font-normal">/</span>

                                <?= (int) $ac['jml_terdaftar'] ?>

                            </td>

                            <td class="py-3 px-4">

                                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200/60">

                                    <?php if ($st === 'sedang_berlangsung' || $st === 'pendaftaran_dibuka'): ?>
                                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-600 animate-pulse"></span>
                                    <?php endif; ?>

                                    <?= htmlspecialchars(str_replace('_', ' ', $st), ENT_QUOTES, 'UTF-8') ?>

                                </span>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

            </tbody>

        </table>

    </div>

</div>


<!-- =====================================
     JAVASCRIPT
===================================== -->

<script>

const ctxAdmin = document.getElementById('adminChart');

if (ctxAdmin) {

    new Chart(ctxAdmin, {

        type: 'bar',

        data: {

            labels: <?= json_encode($chartLabels, JSON_UNESCAPED_UNICODE) ?>,

            datasets: [

                {
                    label: 'Terdaftar',
                    data: <?= json_encode($chartTerdaftar) ?>,
                    backgroundColor: '#cbd5e1',
                    borderRadius: 8
                },

                {
                    label: 'Hadir',
                    data: <?= json_encode($chartHadir) ?>,
                    backgroundColor: '#059669',
                    borderRadius: 8
                }

            ]

        },

        options: {

            responsive: true,
            maintainAspectRatio: false,

            animation: {
                duration: 750
            },

            scales: {

                y: {
                    beginAtZero: true,

                    ticks: {
                        precision: 0
                    }
                }

            }

        }

    });

}


function filterAcara() {

    const q = (
        document.getElementById('cariAcara')?.value || ''
    ).toLowerCase();

    const status = (
        document.getElementById('filterStatus')?.value || ''
    ).toLowerCase();

    const rows = document.querySelectorAll(
        '#tabelAcara tbody tr[data-status]'
    );

    rows.forEach(row => {

        const text = row.textContent.toLowerCase();

        const st = (
            row.getAttribute('data-status') || ''
        ).toLowerCase();

        row.style.display =
            text.includes(q) &&
            (status === '' || st === status)
                ? ''
                : 'none';

    });

}

</script>

<?php require_once __DIR__ . '/../footer.php'; ?>