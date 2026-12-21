<?php
require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['petugas']);

$pageTitle = 'Dashboard Petugas';
$activeNav = 'dashboard';
$petugasId = (int) ($_SESSION['user_id'] ?? 0);

$acaraTugas = [];
$sqlTugas = "
    SELECT
        a.id,
        a.judul,
        a.lokasi,
        a.tanggal_mulai,
        a.status,
        COUNT(DISTINCT p.id) AS jml_terdaftar,
        COUNT(DISTINCT CASE WHEN ab.status_kehadiran IN ('hadir','koreksi') THEN ab.pendaftaran_id END) AS jml_hadir
    FROM petugas_acara pa
    INNER JOIN acara a ON a.id = pa.acara_id
    LEFT JOIN pendaftaran p ON p.acara_id = a.id AND p.status_pendaftaran = 'terdaftar'
    LEFT JOIN sesi_absensi sa ON sa.acara_id = a.id
    LEFT JOIN absensi ab ON ab.sesi_absensi_id = sa.id AND ab.pendaftaran_id = p.id
    WHERE pa.user_id = ?
    GROUP BY a.id, a.judul, a.lokasi, a.tanggal_mulai, a.status
    ORDER BY a.tanggal_mulai DESC
";

$stmt = mysqli_prepare($koneksi, $sqlTugas);
if ($stmt) {
    mysqli_stmt_bind_param($stmt, 'i', $petugasId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($res)) {
        $acaraTugas[] = $row;
    }
    mysqli_stmt_close($stmt);
}

$totalTugasAcara = count($acaraTugas);
$totalTerdaftar  = array_sum(array_map(fn($r) => (int) $r['jml_terdaftar'], $acaraTugas));
$totalHadir      = array_sum(array_map(fn($r) => (int) $r['jml_hadir'], $acaraTugas));
$persenHadir     = $totalTerdaftar > 0 ? round(($totalHadir / $totalTerdaftar) * 100, 1) : 0;

$chartLabels    = array_map(fn($r) => $r['judul'], $acaraTugas);
$chartTerdaftar = array_map(fn($r) => (int) $r['jml_terdaftar'], $acaraTugas);
$chartHadir     = array_map(fn($r) => (int) $r['jml_hadir'], $acaraTugas);

require_once __DIR__ . '/../header.php';
?>

<!-- Kartu Ringkasan Petugas -->
<div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 mb-6">
    <div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-xs">
        <div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Acara Ditugaskan</div>
        <div class="mt-2 text-3xl font-bold text-slate-900"><?= $totalTugasAcara ?></div>
        <div class="mt-1 text-xs text-emerald-700">Sesuai penugasan akun</div>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-xs">
        <div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Peserta Terdaftar</div>
        <div class="mt-2 text-3xl font-bold text-slate-900"><?= $totalTerdaftar ?></div>
        <div class="mt-1 text-xs text-slate-500">Pada acara yang ditugaskan</div>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-xs">
        <div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Sudah Hadir</div>
        <div class="mt-2 text-3xl font-bold text-emerald-700"><?= $totalHadir ?></div>
        <div class="mt-1 text-xs text-slate-500">Tercatat check-in</div>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-xs">
        <div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Persentase Hadir</div>
        <div class="mt-2 text-3xl font-bold text-indigo-700"><?= $persenHadir ?>%</div>
        <div class="w-full bg-slate-100 h-2 rounded-full mt-2.5 overflow-hidden">
            <div class="bg-indigo-600 h-2 rounded-full" style="width: <?= min(100, $persenHadir) ?>%"></div>
        </div>
    </div>
</div>

<!-- Grafik & Tombol Scan -->
<div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-6">
    <div class="lg:col-span-2 bg-white rounded-2xl border border-slate-200 p-5 shadow-xs">
        <div class="flex items-center justify-between gap-2 mb-4">
            <h2 class="font-bold text-slate-800">Grafik Kehadiran Acara Tugas</h2>
            <span class="text-xs px-2.5 py-1 rounded-full bg-slate-100 text-slate-700 font-semibold">Petugas</span>
        </div>
        <div class="relative h-64">
            <canvas id="petugasKehadiranChart"></canvas>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-xs flex flex-col justify-between">
        <div>
            <h2 class="font-bold text-slate-800 mb-1">Aksi Check-In</h2>
            <p class="text-xs text-slate-500 mb-4">Scan QR Code peserta, barcode KTM, atau input manual.</p>
            <div class="space-y-2.5">
                <a href="<?= htmlspecialchars(baseUrl('petugas/scan_absensi.php'), ENT_QUOTES, 'UTF-8') ?>"
                   class="block w-full text-center py-2.5 px-4 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-sm font-semibold transition">
                    Mulai Scan Absensi
                </a>
                <a href="<?= htmlspecialchars(baseUrl('petugas/daftar_hadir.php'), ENT_QUOTES, 'UTF-8') ?>"
                   class="block w-full text-center py-2.5 px-4 rounded-xl border border-slate-300 hover:bg-slate-50 text-slate-700 text-sm font-semibold transition">
                    Lihat Daftar Hadir
                </a>
            </div>
        </div>
        <div class="mt-5 pt-4 border-t border-slate-100 text-xs text-slate-500">
            Jika kamera bermasalah, gunakan fitur barcode KTM atau absensi manual dengan alasan.
        </div>
    </div>
</div>

<!-- Pencarian Acara Tugas -->
<div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-xs">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
        <h2 class="font-bold text-slate-800">Acara yang Ditugaskan</h2>
        <input type="text" id="cariAcaraPetugas" onkeyup="filterAcaraPetugas()"
               placeholder="Cari nama acara atau lokasi..."
               class="w-full sm:w-64 px-3.5 py-2 text-sm border border-slate-300 rounded-xl focus:outline-none focus:ring-2 focus:ring-emerald-600">
    </div>

    <div class="overflow-x-auto">
        <table id="tabelAcaraPetugas" class="w-full text-left border-collapse text-sm">
            <thead>
                <tr class="border-b border-slate-200 text-xs uppercase text-slate-500 bg-slate-50">
                    <th class="py-3 px-4">Nama Acara</th>
                    <th class="py-3 px-4">Lokasi</th>
                    <th class="py-3 px-4">Jadwal</th>
                    <th class="py-3 px-4">Hadir / Terdaftar</th>
                    <th class="py-3 px-4">Status</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                <?php if (empty($acaraTugas)): ?>
                    <tr>
                        <td colspan="5" class="py-6 px-4 text-center text-slate-500">Belum ada acara yang ditugaskan ke akun Anda.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($acaraTugas as $ac): ?>
                        <tr class="hover:bg-slate-50/80">
                            <td class="py-3 px-4 font-semibold text-slate-800"><?= htmlspecialchars($ac['judul'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="py-3 px-4 text-slate-600"><?= htmlspecialchars($ac['lokasi'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="py-3 px-4 text-slate-600 whitespace-nowrap"><?= date('d M Y H:i', strtotime($ac['tanggal_mulai'])) ?></td>
                            <td class="py-3 px-4 font-semibold text-slate-800">
                                <?= (int) $ac['jml_hadir'] ?> <span class="text-slate-400 font-normal">/</span> <?= (int) $ac['jml_terdaftar'] ?>
                            </td>
                            <td class="py-3 px-4">
                                <span class="inline-block px-2.5 py-1 rounded-full text-xs font-medium bg-emerald-50 text-emerald-700">
                                    <?= htmlspecialchars(str_replace('_', ' ', $ac['status']), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
const petugasChartEl = document.getElementById('petugasKehadiranChart');
if (petugasChartEl) {
    new Chart(petugasChartEl, {
        type: 'bar',
        data: {
            labels: <?= json_encode($chartLabels, JSON_UNESCAPED_UNICODE) ?>,
            datasets: [
                {
                    label: 'Terdaftar',
                    data: <?= json_encode($chartTerdaftar) ?>,
                    backgroundColor: '#cbd5e1',
                    borderRadius: 6
                },
                {
                    label: 'Hadir',
                    data: <?= json_encode($chartHadir) ?>,
                    backgroundColor: '#047857',
                    borderRadius: 6
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
        }
    });
}

function filterAcaraPetugas() {
    const q = (document.getElementById('cariAcaraPetugas')?.value || '').toLowerCase();
    const rows = document.querySelectorAll('#tabelAcaraPetugas tbody tr');
    rows.forEach(row => {
        const text = row.textContent.toLowerCase();
        row.style.display = text.includes(q) ? '' : 'none';
    });
}
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
