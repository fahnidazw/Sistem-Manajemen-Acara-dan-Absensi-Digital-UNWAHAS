<?php
require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Daftar Hadir';
$activeNav = 'daftar_hadir';
$subLabel  = 'Rekap kehadiran peserta, dokumentasi acara, & ekspor data Excel';

$selectedAcaraId = isset($_GET['acara_id']) ? (int) $_GET['acara_id'] : 0;
$activeTab       = $_GET['tab'] ?? 'daftar_hadir';
$allowedTabs     = ['daftar_hadir', 'dokumentasi'];
if (!in_array($activeTab, $allowedTabs, true)) {
    $activeTab = 'daftar_hadir';
}

$flashSuccess = '';
$flashError   = '';

// Proses hapus data kehadiran
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'hapus_absensi') {
    $absensiId = (int) ($_POST['absensi_id'] ?? 0);
    $acaraPost = (int) ($_POST['acara_id'] ?? $selectedAcaraId);

    if ($absensiId > 0) {
        $stmtDel = mysqli_prepare($koneksi, "DELETE FROM absensi WHERE id = ? LIMIT 1");
        if ($stmtDel) {
            mysqli_stmt_bind_param($stmtDel, 'i', $absensiId);
            if (mysqli_stmt_execute($stmtDel)) {
                $flashSuccess = 'Data kehadiran berhasil dihapus.';

                $uid = (int) ($_SESSION['user_id'] ?? 0);
                $ip  = $_SERVER['REMOTE_ADDR'] ?? null;
                $logSql = "INSERT INTO log_aktivitas (user_id, aksi, deskripsi, ip_address) VALUES (?, 'HAPUS_ABSENSI', ?, ?)";
                $stmtLog = mysqli_prepare($koneksi, $logSql);
                if ($stmtLog) {
                    $desc = "Menghapus data absensi ID #{$absensiId}";
                    mysqli_stmt_bind_param($stmtLog, 'iss', $uid, $desc, $ip);
                    mysqli_stmt_execute($stmtLog);
                    mysqli_stmt_close($stmtLog);
                }
            } else {
                $flashError = 'Gagal menghapus data kehadiran.';
            }
            mysqli_stmt_close($stmtDel);
        }
    }

    header('Location: ' . baseUrl('admin/daftar_hadir.php?acara_id=' . $acaraPost . '&tab=daftar_hadir' . ($flashSuccess ? '&msg=dihapus' : '&err=gagal')));
    exit;
}

if (($_GET['msg'] ?? '') === 'dihapus') {
    $flashSuccess = 'Data kehadiran peserta berhasil dihapus.';
}
if (($_GET['err'] ?? '') === 'gagal') {
    $flashError = 'Tidak dapat menghapus data kehadiran.';
}

// Ambil daftar acara
$acaraOptions = [];
$resOpts = mysqli_query($koneksi, "SELECT id, judul, tanggal_mulai, lokasi, status FROM acara ORDER BY tanggal_mulai DESC");
if ($resOpts) {
    while ($r = mysqli_fetch_assoc($resOpts)) {
        $acaraOptions[] = $r;
    }
}

if ($selectedAcaraId <= 0 && !empty($acaraOptions)) {
    $selectedAcaraId = (int) $acaraOptions[0]['id'];
}

$acaraAktif = null;
foreach ($acaraOptions as $opt) {
    if ((int) $opt['id'] === $selectedAcaraId) {
        $acaraAktif = $opt;
        break;
    }
}

// Ambil daftar kehadiran sesuai skema tabel Anda
$daftarHadir = [];
if ($selectedAcaraId > 0) {
    $sqlHadir = "
        SELECT
            ab.id AS absensi_id,
            COALESCE(NULLIF(u.nim_nik, ''), NULLIF(p.nim_nik, ''), '-') AS nim_nik,
            COALESCE(NULLIF(u.name, ''), p.nama_lengkap) AS nama_peserta,
            COALESCE(
                NULLIF(CONCAT_WS(' - ', NULLIF(u.program_studi, ''), NULLIF(u.fakultas, '')), ''),
                NULLIF(CONCAT_WS(' - ', NULLIF(p.program_studi, ''), NULLIF(p.fakultas, '')), ''),
                '-'
            ) AS instansi_prodi,
            ab.metode,
            ab.waktu_checkin,
            ab.status_kehadiran
        FROM absensi ab
        INNER JOIN sesi_absensi sa ON sa.id = ab.sesi_absensi_id
        INNER JOIN pendaftaran p ON p.id = ab.pendaftaran_id
        LEFT JOIN users u ON u.id = p.user_id
        WHERE sa.acara_id = ?
        ORDER BY ab.waktu_checkin DESC, ab.id DESC
    ";
    $stmtHadir = mysqli_prepare($koneksi, $sqlHadir);
    if ($stmtHadir) {
        mysqli_stmt_bind_param($stmtHadir, 'i', $selectedAcaraId);
        mysqli_stmt_execute($stmtHadir);
        $resHadir = mysqli_stmt_get_result($stmtHadir);
        while ($row = mysqli_fetch_assoc($resHadir)) {
            $daftarHadir[] = $row;
        }
        mysqli_stmt_close($stmtHadir);
    }
}

// Fitur Ekspor ke Excel (.xls)
if (($_GET['export'] ?? '') === 'excel' && $selectedAcaraId > 0) {
    $judulAcara = $acaraAktif['judul'] ?? 'Acara';
    $safeSlug   = preg_replace('/[^A-Za-z0-9_-]+/', '_', strtolower($judulAcara));
    $filename   = 'daftar_hadir_' . trim($safeSlug, '_') . '_' . date('Ymd_His') . '.xls';

    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    echo "\xEF\xBB\xBF";
    ?>
    <html>
    <head>
        <meta charset="UTF-8">
        <style>
            table { border-collapse: collapse; width: 100%; font-family: Arial, sans-serif; font-size: 12px; }
            th, td { border: 1px solid #cbd5e1; padding: 7px 10px; text-align: left; }
            th { background-color: #065f46; color: #ffffff; font-weight: bold; }
            .title { font-size: 16px; font-weight: bold; margin-bottom: 4px; color: #064e3b; }
            .meta { font-size: 12px; color: #475569; margin-bottom: 12px; }
        </style>
    </head>
    <body>
        <div class="title">DAFTAR HADIR PESERTA — <?= htmlspecialchars($judulAcara, ENT_QUOTES, 'UTF-8') ?></div>
        <div class="meta">
            Lokasi: <?= htmlspecialchars($acaraAktif['lokasi'] ?? '-', ENT_QUOTES, 'UTF-8') ?> |
            Tanggal: <?= !empty($acaraAktif['tanggal_mulai']) ? htmlspecialchars(date('d M Y H:i', strtotime($acaraAktif['tanggal_mulai'])), ENT_QUOTES, 'UTF-8') : '-' ?> |
            Total Hadir: <?= count($daftarHadir) ?>
        </div>
        <table>
            <thead>
                <tr>
                    <th>NO</th>
                    <th>NIM / ID</th>
                    <th>NAMA PESERTA</th>
                    <th>INSTANSI / PRODI</th>
                    <th>METODE</th>
                    <th>WAKTU</th>
                    <th>STATUS</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarHadir)): ?>
                    <tr><td colspan="7">Belum ada data kehadiran.</td></tr>
                <?php else: ?>
                    <?php foreach ($daftarHadir as $idx => $dh): ?>
                        <tr>
                            <td><?= $idx + 1 ?></td>
                            <td><?= htmlspecialchars($dh['nim_nik'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($dh['nama_peserta'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($dh['instansi_prodi'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars(str_replace('_', ' ', $dh['metode'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= !empty($dh['waktu_checkin']) ? htmlspecialchars(date('d/m/Y H:i', strtotime($dh['waktu_checkin'])), ENT_QUOTES, 'UTF-8') : '-' ?></td>
                            <td><?= htmlspecialchars($dh['status_kehadiran'] ?? 'hadir', ENT_QUOTES, 'UTF-8') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </body>
    </html>
    <?php
    exit;
}

require_once __DIR__ . '/../header.php';
?>

<!-- KARTU HEADER ACARA & EXPORT EXCEL -->
<div class="bg-white rounded-3xl border border-slate-200/90 p-5 sm:p-6 shadow-xs mb-6">
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 pb-4 border-b border-slate-100">
        <form method="GET" class="flex flex-col sm:flex-row sm:items-center gap-2.5 flex-1">
            <input type="hidden" name="tab" value="<?= htmlspecialchars($activeTab, ENT_QUOTES, 'UTF-8') ?>">
            <label for="acara_id" class="text-xs font-bold uppercase tracking-wider text-slate-500 shrink-0">
                Pilih Acara:
            </label>
            <select id="acara_id" name="acara_id" onchange="this.form.submit()"
                    class="w-full sm:max-w-md px-3.5 py-2 text-sm font-semibold rounded-xl border border-slate-300 bg-slate-50/70 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                <?php if (empty($acaraOptions)): ?>
                    <option value="0">Belum ada acara tersedia</option>
                <?php else: ?>
                    <?php foreach ($acaraOptions as $opt): ?>
                        <option value="<?= (int) $opt['id'] ?>" <?= (int) $opt['id'] === $selectedAcaraId ? 'selected' : '' ?>>
                            <?= htmlspecialchars($opt['judul'], ENT_QUOTES, 'UTF-8') ?> (<?= date('d M Y', strtotime($opt['tanggal_mulai'])) ?>)
                        </option>
                    <?php endforeach; ?>
                <?php endif; ?>
            </select>
        </form>

        <div class="flex flex-wrap items-center gap-2.5">
            <?php if ($selectedAcaraId > 0): ?>
                <a href="<?= htmlspecialchars(baseUrl('admin/daftar_hadir.php?acara_id=' . $selectedAcaraId . '&export=excel'), ENT_QUOTES, 'UTF-8') ?>"
                   class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-600 active:scale-[0.99] text-white text-xs sm:text-sm font-bold shadow-sm shadow-emerald-700/20 transition">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                    </svg>
                    <span>Export Excel</span>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flashSuccess !== ''): ?>
        <div class="mt-4 px-4 py-3 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs sm:text-sm font-semibold">
            <?= htmlspecialchars($flashSuccess, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>
    <?php if ($flashError !== ''): ?>
        <div class="mt-4 px-4 py-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs sm:text-sm font-semibold">
            <?= htmlspecialchars($flashError, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($acaraAktif): ?>
        <div class="mt-4 flex flex-col md:flex-row md:items-center md:justify-between gap-3">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200/80">
                        <?= htmlspecialchars(str_replace('_', ' ', $acaraAktif['status'] ?? 'aktif'), ENT_QUOTES, 'UTF-8') ?>
                    </span>
                    <span class="text-xs font-mono text-slate-400">EVT-<?= (int) $acaraAktif['id'] ?></span>
                </div>
                <h2 class="text-xl sm:text-2xl font-extrabold text-slate-900 mt-1.5">
                    <?= htmlspecialchars($acaraAktif['judul'], ENT_QUOTES, 'UTF-8') ?>
                </h2>
                <div class="mt-2 flex flex-wrap items-center gap-x-5 gap-y-1.5 text-xs text-slate-600 font-medium">
                    <span>Jadwal: <strong><?= htmlspecialchars(date('Y-m-d H:i', strtotime($acaraAktif['tanggal_mulai'])), ENT_QUOTES, 'UTF-8') ?></strong></span>
                    <span>Lokasi: <strong><?= htmlspecialchars($acaraAktif['lokasi'] ?: '-', ENT_QUOTES, 'UTF-8') ?></strong></span>
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-teal-50 text-teal-800 font-bold border border-teal-200/70">
                        <?= count($daftarHadir) ?> Hadir
                    </span>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- PANEL 2 TAB: DAFTAR HADIR & DOKUMENTASI -->
<div class="bg-white rounded-3xl border border-slate-200/90 shadow-xs overflow-hidden">
    <div class="grid grid-cols-2 border-b border-slate-200 bg-slate-50/60 text-xs sm:text-sm font-bold">
        <a href="<?= htmlspecialchars(baseUrl('admin/daftar_hadir.php?acara_id=' . $selectedAcaraId . '&tab=daftar_hadir'), ENT_QUOTES, 'UTF-8') ?>"
           class="py-3.5 px-4 text-center <?= $activeTab === 'daftar_hadir' ? 'text-emerald-800 bg-white border-b-2 border-emerald-700' : 'text-slate-600 hover:text-emerald-800 hover:bg-emerald-50/60 border-b-2 border-transparent' ?> transition">
            Daftar Hadir
        </a>
        <a href="<?= htmlspecialchars(baseUrl('admin/dokumentasi.php?acara_id=' . $selectedAcaraId), ENT_QUOTES, 'UTF-8') ?>"
           class="py-3.5 px-4 text-center text-slate-600 hover:text-emerald-800 hover:bg-emerald-50/60 border-b-2 border-transparent transition">
            Dokumentasi
        </a>
    </div>

    <!-- Filter Pencarian Cepat -->
    <div class="p-5 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div>
            <h3 class="font-extrabold text-slate-900">Rekap Kehadiran Peserta</h3>
            <p class="text-xs text-slate-500">Data kehadiran yang sudah tercatat pada sesi acara ini</p>
        </div>
        <input type="text" id="cariPeserta" onkeyup="filterDaftarHadir()"
               placeholder="Cari NIM, nama peserta, atau prodi/fakultas..."
               class="w-full sm:w-72 px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
    </div>

    <!-- Tabel -->
    <div class="overflow-x-auto">
        <table id="tabelDaftarHadir" class="w-full text-left border-collapse text-sm">
            <thead>
                <tr class="border-b border-slate-200 text-[11px] uppercase tracking-wider text-slate-500 bg-slate-50/80">
                    <th class="py-3.5 px-4">NO</th>
                    <th class="py-3.5 px-4">NIM / ID</th>
                    <th class="py-3.5 px-4">NAMA PESERTA</th>
                    <th class="py-3.5 px-4">INSTANSI / PRODI</th>
                    <th class="py-3.5 px-4">METODE</th>
                    <th class="py-3.5 px-4">WAKTU</th>
                    <th class="py-3.5 px-4">TANDA TANGAN</th>
                    <th class="py-3.5 px-4 text-center">AKSI</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                <?php if (empty($daftarHadir)): ?>
                    <tr>
                        <td colspan="8" class="py-8 px-4 text-center text-slate-500 text-xs sm:text-sm">
                            Belum ada peserta yang tercatat hadir pada acara ini.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarHadir as $i => $row): ?>
                        <tr class="hover:bg-emerald-50/40 transition">
                            <td class="py-3.5 px-4 text-slate-600 font-medium"><?= $i + 1 ?></td>
                            <td class="py-3.5 px-4 font-mono text-xs sm:text-sm text-slate-700">
                                <?= htmlspecialchars($row['nim_nik'] ?? '-', ENT_QUOTES, 'UTF-8') ?>
                            </td>
                            <td class="py-3.5 px-4 font-bold text-slate-900">
                                <?= htmlspecialchars($row['nama_peserta'] ?? '-', ENT_QUOTES, 'UTF-8') ?>
                            </td>
                            <td class="py-3.5 px-4 text-slate-600">
                                <?= htmlspecialchars($row['instansi_prodi'] ?? '-', ENT_QUOTES, 'UTF-8') ?>
                            </td>
                            <td class="py-3.5 px-4">
                                <span class="inline-block px-2.5 py-1 rounded-full text-xs font-bold bg-emerald-50 text-emerald-800 border border-emerald-200/70">
                                    <?= htmlspecialchars(str_replace('_', ' ', $row['metode'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </td>
                            <td class="py-3.5 px-4 text-slate-600 whitespace-nowrap">
                                <?= !empty($row['waktu_checkin']) ? htmlspecialchars(date('H:i', strtotime($row['waktu_checkin'])), ENT_QUOTES, 'UTF-8') : '-' ?>
                            </td>
                            <td class="py-3.5 px-4 text-slate-400">-</td>
                            <td class="py-3.5 px-4 text-center">
                                <form method="POST" onsubmit="return confirm('Hapus data kehadiran peserta ini?');" class="inline">
                                    <input type="hidden" name="action" value="hapus_absensi">
                                    <input type="hidden" name="absensi_id" value="<?= (int) $row['absensi_id'] ?>">
                                    <input type="hidden" name="acara_id" value="<?= $selectedAcaraId ?>">
                                    <button type="submit"
                                            title="Hapus kehadiran"
                                            class="inline-flex items-center justify-center w-8 h-8 rounded-lg text-rose-600 hover:bg-rose-50 hover:text-rose-700 transition cursor-pointer">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                                        </svg>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
function filterDaftarHadir() {
    const q = (document.getElementById('cariPeserta')?.value || '').toLowerCase().trim();
    const rows = document.querySelectorAll('#tabelDaftarHadir tbody tr');
    rows.forEach(row => {
        if (row.children.length === 1) return;
        const text = row.textContent.toLowerCase();
        row.style.display = text.includes(q) ? '' : 'none';
    });
}
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>