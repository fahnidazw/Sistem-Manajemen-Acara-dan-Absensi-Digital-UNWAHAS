<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Manajemen Acara';
$activeNav = 'acara';
$subLabel  = 'Kelola acara dalam bentuk card dan atur aksi klik lewat mode kelola data';

function tableExistsAcara(mysqli $koneksi, string $table): bool
{
    $esc = mysqli_real_escape_string($koneksi, $table);
    $res = mysqli_query($koneksi, "SHOW TABLES LIKE '{$esc}'");
    return $res && mysqli_num_rows($res) > 0;
}

function columnExistsAcara(mysqli $koneksi, string $table, string $column): bool
{
    $tEsc = mysqli_real_escape_string($koneksi, $table);
    $cEsc = mysqli_real_escape_string($koneksi, $column);
    $res  = mysqli_query($koneksi, "SHOW COLUMNS FROM `{$tEsc}` LIKE '{$cEsc}'");
    return $res && mysqli_num_rows($res) > 0;
}

function toDatetimeLocalVal(?string $dbVal): string
{
    if (empty($dbVal)) {
        return '';
    }
    $ts = strtotime($dbVal);
    return $ts ? date('Y-m-d\TH:i', $ts) : '';
}

function fromDatetimeLocalVal(?string $inputVal): ?string
{
    $raw = trim((string) $inputVal);
    if ($raw === '') {
        return null;
    }
    $ts = strtotime($raw);
    return $ts ? date('Y-m-d H:i:s', $ts) : null;
}

function labelStatusAcara(string $st): string
{
    return match ($st) {
        'pendaftaran_dibuka'  => 'Pendaftaran Dibuka',
        'pendaftaran_ditutup' => 'Pendaftaran Ditutup',
        'sedang_berlangsung'  => 'Sedang Berlangsung',
        'aktif'               => 'Aktif',
        'selesai'             => 'Selesai',
        'dibatalkan'          => 'Dibatalkan',
        default               => ucfirst(str_replace('_', ' ', $st ?: 'draft')),
    };
}

$hasKategori      = columnExistsAcara($koneksi, 'acara', 'kategori');
$hasFakultas      = columnExistsAcara($koneksi, 'acara', 'fakultas');
$hasProdi         = columnExistsAcara($koneksi, 'acara', 'program_studi');
$hasPenyelenggara = columnExistsAcara($koneksi, 'acara', 'penyelenggara');
$hasDeskripsi     = columnExistsAcara($koneksi, 'acara', 'deskripsi');
$hasKuota         = columnExistsAcara($koneksi, 'acara', 'kuota');
$hasTglSelesai    = columnExistsAcara($koneksi, 'acara', 'tanggal_selesai');

$allowedStatus = [
    'draft',
    'pendaftaran_dibuka',
    'pendaftaran_ditutup',
    'sedang_berlangsung',
    'aktif',
    'selesai',
    'dibatalkan',
];

$flash           = null;
$openModalOnLoad = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['act'] ?? '';

    if ($act === 'simpan_acara') {
        $editId        = (int) ($_POST['id'] ?? 0);
        $judul         = trim((string) ($_POST['judul'] ?? ''));
        $kategori      = trim((string) ($_POST['kategori'] ?? ''));
        $fakultas      = trim((string) ($_POST['fakultas'] ?? ''));
        $programStudi  = trim((string) ($_POST['program_studi'] ?? ''));
        $penyelenggara = trim((string) ($_POST['penyelenggara'] ?? ''));
        $deskripsi     = trim((string) ($_POST['deskripsi'] ?? ''));
        $lokasi        = trim((string) ($_POST['lokasi'] ?? ''));
        $tglMulai      = fromDatetimeLocalVal($_POST['tanggal_mulai'] ?? '');
        $tglSelesai    = fromDatetimeLocalVal($_POST['tanggal_selesai'] ?? '');
        $kuota         = max(0, (int) ($_POST['kuota'] ?? 0));
        $status        = trim((string) ($_POST['status'] ?? 'draft'));
        if (!in_array($status, $allowedStatus, true)) {
            $status = 'draft';
        }

        if ($judul === '' || $tglMulai === null) {
            $flash = [
                'type'  => 'error',
                'title' => 'Data Belum Lengkap',
                'msg'   => 'Judul acara dan waktu mulai wajib diisi.',
            ];
            $openModalOnLoad = true;
        } else {
            if ($editId > 0) {
                $sets   = ["judul = ?", "lokasi = ?", "tanggal_mulai = ?", "status = ?"];
                $types  = "ssss";
                $params = [$judul, $lokasi, $tglMulai, $status];

                if ($hasKategori) { $sets[] = "kategori = ?"; $types .= "s"; $params[] = $kategori; }
                if ($hasFakultas) { $sets[] = "fakultas = ?"; $types .= "s"; $params[] = $fakultas; }
                if ($hasProdi) { $sets[] = "program_studi = ?"; $types .= "s"; $params[] = $programStudi; }
                if ($hasPenyelenggara) { $sets[] = "penyelenggara = ?"; $types .= "s"; $params[] = $penyelenggara; }
                if ($hasDeskripsi) { $sets[] = "deskripsi = ?"; $types .= "s"; $params[] = $deskripsi; }
                if ($hasTglSelesai) { $sets[] = "tanggal_selesai = ?"; $types .= "s"; $params[] = $tglSelesai; }
                if ($hasKuota) { $sets[] = "kuota = ?"; $types .= "i"; $params[] = $kuota; }

                $types   .= "i";
                $params[] = $editId;

                $sqlUp  = "UPDATE acara SET " . implode(", ", $sets) . " WHERE id = ?";
                $stmtUp = mysqli_prepare($koneksi, $sqlUp);
                if ($stmtUp) {
                    mysqli_stmt_bind_param($stmtUp, $types, ...$params);
                    $ok = mysqli_stmt_execute($stmtUp);
                    mysqli_stmt_close($stmtUp);

                    if ($ok) {
                        $flash = [
                            'type'  => 'success',
                            'title' => 'Perubahan Tersimpan',
                            'msg'   => 'Data acara "' . $judul . '" berhasil diperbarui.',
                        ];
                    } else {
                        $flash = [
                            'type'  => 'error',
                            'title' => 'Gagal Memperbarui',
                            'msg'   => 'Terjadi kesalahan saat menyimpan perubahan acara.',
                        ];
                        $openModalOnLoad = true;
                    }
                }
            } else {
                $cols   = ["judul", "lokasi", "tanggal_mulai", "status"];
                $phs    = ["?", "?", "?", "?"];
                $types  = "ssss";
                $params = [$judul, $lokasi, $tglMulai, $status];

                if ($hasKategori) { $cols[] = "kategori"; $phs[] = "?"; $types .= "s"; $params[] = $kategori; }
                if ($hasFakultas) { $cols[] = "fakultas"; $phs[] = "?"; $types .= "s"; $params[] = $fakultas; }
                if ($hasProdi) { $cols[] = "program_studi"; $phs[] = "?"; $types .= "s"; $params[] = $programStudi; }
                if ($hasPenyelenggara) { $cols[] = "penyelenggara"; $phs[] = "?"; $types .= "s"; $params[] = $penyelenggara; }
                if ($hasDeskripsi) { $cols[] = "deskripsi"; $phs[] = "?"; $types .= "s"; $params[] = $deskripsi; }
                if ($hasTglSelesai) { $cols[] = "tanggal_selesai"; $phs[] = "?"; $types .= "s"; $params[] = $tglSelesai; }
                if ($hasKuota) { $cols[] = "kuota"; $phs[] = "?"; $types .= "i"; $params[] = $kuota; }

                $sqlIns  = "INSERT INTO acara (" . implode(", ", $cols) . ") VALUES (" . implode(", ", $phs) . ")";
                $stmtIns = mysqli_prepare($koneksi, $sqlIns);
                if ($stmtIns) {
                    mysqli_stmt_bind_param($stmtIns, $types, ...$params);
                    $ok = mysqli_stmt_execute($stmtIns);
                    mysqli_stmt_close($stmtIns);

                    if ($ok) {
                        $flash = [
                            'type'  => 'success',
                            'title' => 'Acara Ditambahkan',
                            'msg'   => 'Acara "' . $judul . '" berhasil ditambahkan ke sistem.',
                        ];
                    } else {
                        $flash = [
                            'type'  => 'error',
                            'title' => 'Gagal Menambah Acara',
                            'msg'   => 'Terjadi kesalahan saat menyimpan data acara baru.',
                        ];
                        $openModalOnLoad = true;
                    }
                }
            }
        }
    } elseif ($act === 'hapus_acara') {
        $delId = (int) ($_POST['id'] ?? 0);
        if ($delId > 0) {
            $hasPendaftaran = false;
            if (tableExistsAcara($koneksi, 'pendaftaran')) {
                $stmtCek = mysqli_prepare($koneksi, "SELECT COUNT(*) AS cnt FROM pendaftaran WHERE acara_id = ?");
                if ($stmtCek) {
                    mysqli_stmt_bind_param($stmtCek, 'i', $delId);
                    mysqli_stmt_execute($stmtCek);
                    $cRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCek));
                    $hasPendaftaran = ((int) ($cRow['cnt'] ?? 0)) > 0;
                    mysqli_stmt_close($stmtCek);
                }
            }

            if ($hasPendaftaran) {
                $flash = [
                    'type'  => 'error',
                    'title' => 'Tidak Dapat Dihapus',
                    'msg'   => 'Acara sudah memiliki data pendaftaran. Ubah status menjadi "dibatalkan" atau "selesai".',
                ];
            } else {
                $stmtDel = mysqli_prepare($koneksi, "DELETE FROM acara WHERE id = ?");
                if ($stmtDel) {
                    mysqli_stmt_bind_param($stmtDel, 'i', $delId);
                    $ok = mysqli_stmt_execute($stmtDel);
                    mysqli_stmt_close($stmtDel);

                    if ($ok) {
                        $flash = [
                            'type'  => 'success',
                            'title' => 'Acara Dihapus',
                            'msg'   => 'Data acara berhasil dihapus dari database.',
                        ];
                    } else {
                        $flash = [
                            'type'  => 'error',
                            'title' => 'Gagal Menghapus',
                            'msg'   => 'Data acara tidak dapat dihapus.',
                        ];
                    }
                }
            }
        }
    }
}

$editId   = (int) ($_GET['edit'] ?? 0);
$formData = [
    'id'              => 0,
    'judul'           => '',
    'kategori'        => '',
    'fakultas'        => '',
    'program_studi'   => '',
    'penyelenggara'   => '',
    'deskripsi'       => '',
    'lokasi'          => '',
    'tanggal_mulai'   => '',
    'tanggal_selesai' => '',
    'kuota'           => 100,
    'status'          => 'draft',
];

if ($editId > 0) {
    $stmtEdit = mysqli_prepare($koneksi, "SELECT * FROM acara WHERE id = ? LIMIT 1");
    if ($stmtEdit) {
        mysqli_stmt_bind_param($stmtEdit, 'i', $editId);
        mysqli_stmt_execute($stmtEdit);
        $rowEd = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtEdit));
        mysqli_stmt_close($stmtEdit);

        if ($rowEd) {
            $formData = [
                'id'              => (int) $rowEd['id'],
                'judul'           => (string) ($rowEd['judul'] ?? ''),
                'kategori'        => (string) ($rowEd['kategori'] ?? ''),
                'fakultas'        => (string) ($rowEd['fakultas'] ?? ''),
                'program_studi'   => (string) ($rowEd['program_studi'] ?? ''),
                'penyelenggara'   => (string) ($rowEd['penyelenggara'] ?? ''),
                'deskripsi'       => (string) ($rowEd['deskripsi'] ?? ''),
                'lokasi'          => (string) ($rowEd['lokasi'] ?? ''),
                'tanggal_mulai'   => toDatetimeLocalVal($rowEd['tanggal_mulai'] ?? null),
                'tanggal_selesai' => toDatetimeLocalVal($rowEd['tanggal_selesai'] ?? null),
                'kuota'           => (int) ($rowEd['kuota'] ?? 0),
                'status'          => (string) ($rowEd['status'] ?? 'draft'),
            ];
            $openModalOnLoad = true;
        }
    }
}

$filterStatus = trim((string) ($_GET['status'] ?? ''));
if (!in_array($filterStatus, array_merge([''], $allowedStatus), true)) {
    $filterStatus = '';
}
$searchQuery = trim((string) ($_GET['q'] ?? ''));

$whereParts = [];
$typesList  = '';
$paramsList = [];

if ($filterStatus !== '') {
    $whereParts[] = "a.status = ?";
    $typesList   .= "s";
    $paramsList[] = $filterStatus;
}

if ($searchQuery !== '') {
    $whereParts[] = "(a.judul LIKE ? OR COALESCE(a.lokasi, '') LIKE ? OR COALESCE(a.kategori, '') LIKE ? OR COALESCE(a.fakultas, '') LIKE ?)";
    $typesList   .= "ssss";
    $like         = '%' . $searchQuery . '%';
    array_push($paramsList, $like, $like, $like, $like);
}

$whereSql = !empty($whereParts) ? ("WHERE " . implode(" AND ", $whereParts)) : "";

$pendaftarJoin = tableExistsAcara($koneksi, 'pendaftaran')
    ? "LEFT JOIN (SELECT acara_id, COUNT(*) AS jml_pendaftar FROM pendaftaran GROUP BY acara_id) pd ON pd.acara_id = a.id"
    : "";
$pendaftarCol  = tableExistsAcara($koneksi, 'pendaftaran') ? "COALESCE(pd.jml_pendaftar, 0)" : "0";

$hadirJoin = (tableExistsAcara($koneksi, 'sesi_absensi') && tableExistsAcara($koneksi, 'absensi'))
    ? "LEFT JOIN (
        SELECT sa.acara_id, COUNT(DISTINCT CASE WHEN ab.status_kehadiran IN ('hadir','koreksi') THEN ab.id END) AS jml_hadir
        FROM sesi_absensi sa
        LEFT JOIN absensi ab ON ab.sesi_absensi_id = sa.id
        GROUP BY sa.acara_id
       ) hd ON hd.acara_id = a.id"
    : "";
$hadirCol  = (tableExistsAcara($koneksi, 'sesi_absensi') && tableExistsAcara($koneksi, 'absensi'))
    ? "COALESCE(hd.jml_hadir, 0)"
    : "0";

$sqlList = "
    SELECT
        a.*,
        {$pendaftarCol} AS jml_pendaftar,
        {$hadirCol} AS jml_hadir
    FROM acara a
    {$pendaftarJoin}
    {$hadirJoin}
    {$whereSql}
    ORDER BY a.tanggal_mulai DESC, a.id DESC
";

$acaraList = [];
if (!empty($paramsList)) {
    $stmtL = mysqli_prepare($koneksi, $sqlList);
    if ($stmtL) {
        mysqli_stmt_bind_param($stmtL, $typesList, ...$paramsList);
        mysqli_stmt_execute($stmtL);
        $resL = mysqli_stmt_get_result($stmtL);
        while ($rL = mysqli_fetch_assoc($resL)) {
            $acaraList[] = $rL;
        }
        mysqli_stmt_close($stmtL);
    }
} else {
    if ($resL = mysqli_query($koneksi, $sqlList)) {
        while ($rL = mysqli_fetch_assoc($resL)) {
            $acaraList[] = $rL;
        }
    }
}

$totalSemuaAcara   = 0;
$totalAktifAcara   = 0;
$totalSelesaiAcara = 0;
if ($resStat = mysqli_query($koneksi, "
    SELECT
        COUNT(*) AS tot_all,
        SUM(CASE WHEN status IN ('aktif', 'pendaftaran_dibuka', 'sedang_berlangsung') THEN 1 ELSE 0 END) AS tot_aktif,
        SUM(CASE WHEN status = 'selesai' THEN 1 ELSE 0 END) AS tot_selesai
    FROM acara
")) {
    $stRow = mysqli_fetch_assoc($resStat);
    $totalSemuaAcara   = (int) ($stRow['tot_all'] ?? 0);
    $totalAktifAcara   = (int) ($stRow['tot_aktif'] ?? 0);
    $totalSelesaiAcara = (int) ($stRow['tot_selesai'] ?? 0);
}

require_once __DIR__ . '/../header.php';
?>

<style>
    .soft-top-strip {
        background: linear-gradient(110deg, #ecfdf5 0%, #f0fdfa 55%, #f7fee7 100%);
        position: relative;
        overflow: hidden;
    }

    @keyframes acaraFadeUp {
        from { opacity: 0; transform: translateY(10px); }
        to   { opacity: 1; transform: translateY(0); }
    }

    @keyframes modalPopIn {
        from { opacity: 0; transform: translateY(12px) scale(0.98); }
        to   { opacity: 1; transform: translateY(0) scale(1); }
    }

    @keyframes orbFloat {
        0%, 100% { transform: translateY(0px) scale(1); }
        50%      { transform: translateY(-7px) scale(1.04); }
    }

    @keyframes barGrow {
        from { transform: scaleX(0); }
        to   { transform: scaleX(1); }
    }

    .anim-acara-enter  { animation: acaraFadeUp 0.42s cubic-bezier(0.22, 1, 0.36, 1) both; }
    .anim-item-stagger { animation: acaraFadeUp 0.35s cubic-bezier(0.22, 1, 0.36, 1) both; animation-delay: calc(var(--idx, 0) * 35ms); }
    .anim-modal-card   { animation: modalPopIn 0.22s cubic-bezier(0.22, 1, 0.36, 1) both; }
    .anim-orb          { animation: orbFloat 5.5s ease-in-out infinite; }
    .anim-bar          { transform-origin: left center; animation: barGrow 0.75s cubic-bezier(0.22, 1, 0.36, 1) both; }

    .acara-modal-backdrop {
        position: fixed !important;
        inset: 0 !important;
        left: 0 !important;
        right: 0 !important;
        top: 0 !important;
        bottom: 0 !important;
        width: 100vw !important;
        height: 100vh !important;
        z-index: 9999 !important;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 1rem;
        background-color: rgba(15, 23, 42, 0.56);
        backdrop-filter: blur(2px);
        overflow-y: auto;
    }

    .acara-modal-backdrop.hidden {
        display: none !important;
    }

    .acara-modal-panel {
        position: relative;
        width: 100%;
        max-width: 42rem;
        max-height: calc(100vh - 2rem);
        display: flex;
        flex-direction: column;
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 1rem;
        box-shadow: 0 25px 50px -12px rgba(15, 23, 42, 0.35);
        overflow: hidden;
    }

    .acara-modal-scroll {
        overflow-y: auto;
        padding: 1rem 1.25rem;
        flex: 1 1 auto;
    }

    @media (min-width: 640px) {
        .acara-modal-backdrop {
            padding: 1.5rem;
        }
        .acara-modal-panel {
            max-height: calc(100vh - 3rem);
        }
        .acara-modal-scroll {
            padding: 1.25rem 1.5rem;
        }
    }

    .acara-card {
        transition: transform 0.22s ease, box-shadow 0.22s ease, border-color 0.22s ease, background-color 0.22s ease;
    }
    .acara-card:hover {
        transform: translateY(-3px);
        background-color: #ffffff;
        box-shadow: 0 12px 24px -14px rgba(6, 95, 70, 0.25);
    }
    body[data-mode-kelola="scan"] .acara-card:hover {
        border-color: rgba(5, 150, 105, 0.65);
    }
    body[data-mode-kelola="edit"] .acara-card:hover {
        border-color: rgba(2, 132, 199, 0.65);
    }
    body[data-mode-kelola="hapus"] .acara-card:hover {
        border-color: rgba(225, 29, 72, 0.65);
    }

    @media (prefers-reduced-motion: reduce) {
        .anim-acara-enter, .anim-item-stagger, .anim-modal-card, .anim-orb, .anim-bar, .acara-card {
            animation: none !important;
            transition: none !important;
            transform: none !important;
        }
    }
</style>

<!-- BANNER ATAS + TOMBOL TAMBAH ACARA -->
<div class="soft-top-strip anim-acara-enter rounded-2xl border border-emerald-200/70 p-4 sm:p-6 mb-5 shadow-2xs">
    <div class="anim-orb pointer-events-none hidden sm:block absolute -right-6 -top-8 w-36 h-36 rounded-full bg-emerald-300/20 blur-xl"></div>

    <div class="relative z-10 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div class="min-w-0">
            <div class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white border border-emerald-200 text-[11px] font-bold text-emerald-800 shadow-2xs">
                <span class="relative flex h-2 w-2">
                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-500 opacity-75"></span>
                    <span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-600"></span>
                </span>
                Pengaturan Kegiatan • HadirAcara UNWAHAS
            </div>
            <h2 class="text-xl sm:text-2xl font-extrabold text-slate-900 mt-2 break-words">
                Manajemen Acara
            </h2>
            <p class="text-xs sm:text-sm text-slate-600 mt-0.5">
                Klik card acara sesuai mode yang dipilih di filter kelola data.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <span class="px-3 py-1.5 rounded-xl bg-white border border-slate-200 text-xs font-bold text-slate-700">
                <?= $totalSemuaAcara ?> Total Acara
            </span>
            <span class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-emerald-50 border border-emerald-200/80 text-emerald-800 text-xs font-bold">
                <span class="w-1.5 h-1.5 rounded-full bg-emerald-600 animate-pulse"></span>
                <?= $totalAktifAcara ?> Aktif
            </span>
            <span class="px-3 py-1.5 rounded-xl bg-white border border-slate-200 text-xs font-bold text-slate-600">
                <?= $totalSelesaiAcara ?> Selesai
            </span>

            <button type="button" onclick="bukaModalTambahAcara()"
                    class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 active:scale-[0.99] text-white text-xs sm:text-sm font-extrabold shadow-xs transition hover:-translate-y-0.5 cursor-pointer">
                <span>+ Tambah Acara</span>
            </button>
        </div>
    </div>
</div>

<?php if ($flash): ?>
    <?php
    $isOk   = ($flash['type'] === 'success');
    $boxCls = $isOk ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-rose-50 border-rose-200 text-rose-900';
    $tagCls = $isOk ? 'bg-emerald-700 text-white' : 'bg-rose-700 text-white';
    ?>
    <div class="anim-acara-enter rounded-2xl border p-4 mb-5 flex flex-col sm:flex-row sm:items-center justify-between gap-2 <?= $boxCls ?>">
        <div class="flex items-start sm:items-center gap-2.5 min-w-0">
            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold shrink-0 <?= $tagCls ?>">
                <?= htmlspecialchars($flash['title'], ENT_QUOTES, 'UTF-8') ?>
            </span>
            <p class="text-xs sm:text-sm font-medium break-words">
                <?= htmlspecialchars($flash['msg'], ENT_QUOTES, 'UTF-8') ?>
            </p>
        </div>
    </div>
<?php endif; ?>

<!-- FILTER KELOLA DATA + STATUS + PENCARIAN -->
<div class="anim-acara-enter bg-white rounded-2xl border border-slate-200/90 p-4 mb-5 shadow-2xs">
    <form method="GET" action="acara.php" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3 items-end">
        <div class="lg:col-span-3">
            <label for="selectKelolaData" class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                Kelola Data (Aksi Klik Card)
            </label>
            <select id="selectKelolaData" onchange="ubahModeKelolaData(this.value)"
                    class="w-full px-3.5 py-2 text-xs sm:text-sm font-bold rounded-xl border border-emerald-200 bg-emerald-50/60 text-emerald-950 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                <option value="scan">Masuk Ruang Scan</option>
                <option value="edit">Edit Data Acara</option>
                <option value="hapus">Hapus Acara</option>
            </select>
        </div>

        <div class="lg:col-span-3">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Status Acara</label>
            <select name="status" onchange="this.form.submit()"
                    class="w-full px-3.5 py-2 text-xs sm:text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                <option value="">Semua Status</option>
                <?php foreach ($allowedStatus as $stFilter): ?>
                    <option value="<?= $stFilter ?>" <?= $filterStatus === $stFilter ? 'selected' : '' ?>>
                        <?= htmlspecialchars(labelStatusAcara($stFilter), ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="lg:col-span-4">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Cari Acara</label>
            <input type="text" id="cariAcaraLive" name="q"
                   value="<?= htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8') ?>"
                   placeholder="Cari judul, lokasi, kategori..."
                   class="w-full px-3.5 py-2 text-xs sm:text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
        </div>

        <div class="lg:col-span-2 flex items-center gap-2">
            <button type="submit"
                    class="flex-1 px-3.5 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition cursor-pointer">
                Terapkan
            </button>
            <?php if ($filterStatus !== '' || $searchQuery !== ''): ?>
                <a href="acara.php"
                   class="px-3 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold transition">
                    Reset
                </a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- DAFTAR CARD ACARA -->
<div class="anim-acara-enter bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-2xs">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-4 pb-3 border-b border-slate-100">
        <div>
            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Daftar Acara</h3>
            <p id="infoJumlahAcara" class="text-xs text-slate-500">Menampilkan <?= count($acaraList) ?> acara</p>
        </div>

        <div id="badgeModeAktif"
             class="inline-flex items-center gap-1.5 self-start sm:self-auto px-3 py-1 rounded-full text-xs font-bold bg-emerald-50 text-emerald-800 border border-emerald-200/80">
            Mode: Masuk Ruang Scan
        </div>
    </div>

    <?php if (empty($acaraList)): ?>
        <div class="py-9 px-4 text-center text-xs sm:text-sm text-slate-500 rounded-2xl border border-dashed border-slate-200">
            Belum ada data acara. Klik <strong>+ Tambah Acara</strong> untuk membuat acara baru.
        </div>
    <?php else: ?>
        <div id="gridCardAcara" class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
            <?php foreach ($acaraList as $idxCard => $ac): ?>
                <?php
                $aid       = (int) $ac['id'];
                $stVal     = (string) ($ac['status'] ?? 'draft');
                $isAktif   = in_array($stVal, ['aktif', 'pendaftaran_dibuka', 'sedang_berlangsung'], true);
                $badgeCls  = match ($stVal) {
                    'aktif', 'pendaftaran_dibuka', 'sedang_berlangsung' => 'bg-emerald-50 text-emerald-800 border-emerald-200/80',
                    'pendaftaran_ditutup' => 'bg-amber-50 text-amber-800 border-amber-200/80',
                    'selesai'    => 'bg-sky-50 text-sky-800 border-sky-200/80',
                    'dibatalkan' => 'bg-rose-50 text-rose-800 border-rose-200/80',
                    default      => 'bg-slate-100 text-slate-700 border-slate-200',
                };
                $pDf       = (int) ($ac['jml_pendaftar'] ?? 0);
                $kuotaVal  = (int) ($ac['kuota'] ?? 0);
                $pctKuota  = $kuotaVal > 0 ? min(100, (int) round(($pDf / $kuotaVal) * 100)) : ($pDf > 0 ? 100 : 0);
                $tglMulai  = !empty($ac['tanggal_mulai']) ? date('d M Y H:i', strtotime($ac['tanggal_mulai'])) : '-';
                $katTxt    = trim((string) ($ac['kategori'] ?? '')) ?: 'Umum';
                $itemJson  = json_encode([
                    'id'              => $aid,
                    'judul'           => (string) ($ac['judul'] ?? ''),
                    'kategori'        => (string) ($ac['kategori'] ?? ''),
                    'fakultas'        => (string) ($ac['fakultas'] ?? ''),
                    'program_studi'   => (string) ($ac['program_studi'] ?? ''),
                    'penyelenggara'   => (string) ($ac['penyelenggara'] ?? ''),
                    'deskripsi'       => (string) ($ac['deskripsi'] ?? ''),
                    'lokasi'          => (string) ($ac['lokasi'] ?? ''),
                    'tanggal_mulai'   => toDatetimeLocalVal($ac['tanggal_mulai'] ?? null),
                    'tanggal_selesai' => toDatetimeLocalVal($ac['tanggal_selesai'] ?? null),
                    'kuota'           => $kuotaVal,
                    'status'          => $stVal,
                ], JSON_UNESCAPED_UNICODE);
                ?>
                <div role="button" tabindex="0"
                     data-acara="<?= htmlspecialchars((string) $itemJson, ENT_QUOTES, 'UTF-8') ?>"
                     data-ruang-url="<?= htmlspecialchars('ruang_absensi.php?acara_id=' . $aid, ENT_QUOTES, 'UTF-8') ?>"
                     onclick="klikCardAcara(this)"
                     onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();klikCardAcara(this);}"
                     class="acara-card anim-item-stagger flex flex-col justify-between gap-4 rounded-2xl border border-slate-200/90 bg-slate-50/40 p-4 sm:p-5 cursor-pointer select-none"
                     style="--idx: <?= min($idxCard, 15) ?>;">
                    <div>
                        <div class="flex items-start justify-between gap-2.5">
                            <div class="min-w-0">
                                <div class="flex items-center gap-1.5 text-[11px] text-slate-400">
                                    <span class="font-mono">#<?= $aid ?></span>
                                    <span>•</span>
                                    <span class="font-semibold text-slate-600"><?= htmlspecialchars($katTxt, ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                                <h4 class="text-base font-extrabold text-slate-900 truncate mt-1">
                                    <?= htmlspecialchars($ac['judul'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                </h4>
                            </div>

                            <span class="shrink-0 inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-bold border <?= $badgeCls ?>">
                                <?php if ($isAktif): ?>
                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-600 animate-ping"></span>
                                <?php endif; ?>
                                <?= htmlspecialchars(labelStatusAcara($stVal), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>

                        <div class="mt-2.5 space-y-1 text-xs text-slate-500">
                            <div class="truncate">Jadwal: <span class="font-medium text-slate-700"><?= htmlspecialchars($tglMulai, ENT_QUOTES, 'UTF-8') ?></span></div>
                            <div class="truncate">Lokasi: <span class="font-medium text-slate-700"><?= htmlspecialchars($ac['lokasi'] ?: '-', ENT_QUOTES, 'UTF-8') ?></span></div>
                        </div>
                    </div>

                    <div class="pt-3 border-t border-slate-200/75">
                        <div class="flex items-center justify-between text-xs mb-1.5">
                            <span class="text-slate-600">
                                <strong class="font-extrabold text-slate-900"><?= $pDf ?></strong>
                                <span class="text-slate-400">/ <?= $kuotaVal > 0 ? $kuotaVal : '∞' ?> peserta</span>
                            </span>
                            <span class="card-aksi-hint font-bold text-emerald-700">Buka Ruang Scan →</span>
                        </div>
                        <div class="w-full h-1.5 rounded-full bg-slate-200/85 overflow-hidden">
                            <div class="anim-bar h-full rounded-full bg-emerald-600"
                                 style="width: <?= $pctKuota ?>%; animation-delay: <?= min($idxCard, 15) * 35 + 100 ?>ms;"></div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<!-- POP-UP / MODAL TAMBAH & EDIT ACARA -->
<div id="modalFormAcara"
     class="acara-modal-backdrop hidden"
     role="dialog" aria-modal="true" aria-labelledby="modalAcaraTitle">
    <div id="modalFormAcaraCard" class="acara-modal-panel anim-modal-card">
        <div class="flex items-start justify-between gap-3 px-5 py-3.5 border-b border-slate-100 bg-white shrink-0">
            <div>
                <h3 id="modalAcaraTitle" class="text-base sm:text-lg font-extrabold text-slate-900">
                    <?= $formData['id'] > 0 ? 'Edit Data Acara' : 'Tambah Acara Baru' ?>
                </h3>
                <p id="modalAcaraSub" class="text-xs text-slate-500 mt-0.5">
                    <?= $formData['id'] > 0 ? 'Perbarui informasi acara #' . (int) $formData['id'] : 'Lengkapi detail acara baru lalu simpan' ?>
                </p>
            </div>
            <button type="button" onclick="tutupModalAcara()"
                    aria-label="Tutup modal"
                    class="w-8 h-8 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-600 font-bold text-sm flex items-center justify-center transition cursor-pointer shrink-0">
                ✕
            </button>
        </div>

        <form id="formAcaraModal" method="POST" action="acara.php" class="flex flex-col flex-1 min-h-0 text-xs sm:text-sm">
            <input type="hidden" name="act" value="simpan_acara">
            <input type="hidden" id="fieldAcaraId" name="id" value="<?= (int) $formData['id'] ?>">

            <div class="acara-modal-scroll space-y-3">
                <div>
                    <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                        Judul Acara <span class="text-rose-600">*</span>
                    </label>
                    <input type="text" id="fieldJudul" name="judul" required
                           value="<?= htmlspecialchars($formData['judul'], ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="Contoh: Seminar Literasi Digital"
                           class="w-full px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">Kategori</label>
                        <input type="text" id="fieldKategori" name="kategori"
                               value="<?= htmlspecialchars($formData['kategori'], ENT_QUOTES, 'UTF-8') ?>"
                               placeholder="Seminar / Workshop"
                               class="w-full px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">Status</label>
                        <select id="fieldStatus" name="status"
                                class="w-full px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                            <?php foreach ($allowedStatus as $stOpt): ?>
                                <option value="<?= $stOpt ?>" <?= $formData['status'] === $stOpt ? 'selected' : '' ?>>
                                    <?= htmlspecialchars(labelStatusAcara($stOpt), ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">Fakultas</label>
                        <input type="text" id="fieldFakultas" name="fakultas"
                               value="<?= htmlspecialchars($formData['fakultas'], ENT_QUOTES, 'UTF-8') ?>"
                               placeholder="Fakultas..."
                               class="w-full px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">Program Studi</label>
                        <input type="text" id="fieldProdi" name="program_studi"
                               value="<?= htmlspecialchars($formData['program_studi'], ENT_QUOTES, 'UTF-8') ?>"
                               placeholder="Prodi / Unit"
                               class="w-full px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">Lokasi</label>
                        <input type="text" id="fieldLokasi" name="lokasi"
                               value="<?= htmlspecialchars($formData['lokasi'], ENT_QUOTES, 'UTF-8') ?>"
                               placeholder="Aula Utama / Ruang..."
                               class="w-full px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">Kuota Peserta</label>
                        <input type="number" id="fieldKuota" name="kuota" min="0"
                               value="<?= (int) $formData['kuota'] ?>"
                               class="w-full px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                    </div>
                </div>

                <div>
                    <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">Penyelenggara</label>
                    <input type="text" id="fieldPenyelenggara" name="penyelenggara"
                           value="<?= htmlspecialchars($formData['penyelenggara'], ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="Panitia / BEM / Fakultas"
                           class="w-full px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                            Waktu Mulai <span class="text-rose-600">*</span>
                        </label>
                        <input type="datetime-local" id="fieldTglMulai" name="tanggal_mulai" required
                               value="<?= htmlspecialchars($formData['tanggal_mulai'], ENT_QUOTES, 'UTF-8') ?>"
                               class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">Waktu Selesai</label>
                        <input type="datetime-local" id="fieldTglSelesai" name="tanggal_selesai"
                               value="<?= htmlspecialchars($formData['tanggal_selesai'], ENT_QUOTES, 'UTF-8') ?>"
                               class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                    </div>
                </div>

                <div>
                    <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">Deskripsi Kegiatan</label>
                    <textarea id="fieldDeskripsi" name="deskripsi" rows="2"
                              placeholder="Ringkasan agenda atau catatan acara..."
                              class="w-full px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition"><?= htmlspecialchars($formData['deskripsi'], ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
            </div>

            <div class="px-5 py-3.5 border-t border-slate-100 bg-slate-50/80 flex items-center justify-end gap-2 shrink-0">
                <button type="button" onclick="tutupModalAcara()"
                        class="px-4 py-2 rounded-xl bg-white hover:bg-slate-100 text-slate-700 border border-slate-200 text-xs sm:text-sm font-bold transition cursor-pointer">
                    Batal
                </button>
                <button type="submit" id="btnSubmitAcara"
                        class="px-5 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 active:scale-[0.99] text-white text-xs sm:text-sm font-extrabold shadow-2xs transition cursor-pointer">
                    <?= $formData['id'] > 0 ? 'Simpan Perubahan' : 'Simpan Acara' ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- POP-UP KONFIRMASI HAPUS ACARA -->
<div id="modalHapusAcara"
     class="acara-modal-backdrop hidden"
     role="dialog" aria-modal="true" aria-labelledby="modalHapusTitle">
    <div id="modalHapusCard" class="acara-modal-panel anim-modal-card" style="max-width: 28rem;">
        <div class="flex items-start justify-between gap-3 px-5 py-3.5 border-b border-slate-100 bg-white">
            <div>
                <h3 id="modalHapusTitle" class="text-base sm:text-lg font-extrabold text-rose-800">
                    Yakin ingin menghapus acara ini?
                </h3>
                <p class="text-xs text-slate-500 mt-0.5">Tindakan ini akan menghapus data acara yang dipilih.</p>
            </div>
            <button type="button" onclick="tutupModalHapus()"
                    class="w-8 h-8 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-600 font-bold text-sm flex items-center justify-center transition cursor-pointer">
                ✕
            </button>
        </div>

        <div class="p-5">
            <p id="hapusNamaAcara" class="text-sm font-bold text-slate-900 bg-rose-50/70 border border-rose-200/70 rounded-xl px-3.5 py-2.5 mb-4"></p>

            <form method="POST" action="acara.php" class="flex items-center justify-end gap-2">
                <input type="hidden" name="act" value="hapus_acara">
                <input type="hidden" id="hapusAcaraId" name="id" value="0">
                <button type="button" onclick="tutupModalHapus()"
                        class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs sm:text-sm font-bold transition cursor-pointer">
                    Batal
                </button>
                <button type="submit"
                        class="px-4 py-2 rounded-xl bg-rose-700 hover:bg-rose-600 text-white text-xs sm:text-sm font-bold transition cursor-pointer">
                    Ya, Hapus
                </button>
            </form>
        </div>
    </div>
</div>

<script>
let modeKelolaData = 'scan';

function pindahKeBody(el) {
    if (el && el.parentElement !== document.body) {
        document.body.appendChild(el);
    }
}

function ubahModeKelolaData(mode) {
    modeKelolaData = ['scan', 'edit', 'hapus'].includes(mode) ? mode : 'scan';
    document.body.setAttribute('data-mode-kelola', modeKelolaData);

    const badge = document.getElementById('badgeModeAktif');
    const hints = document.querySelectorAll('.card-aksi-hint');

    if (modeKelolaData === 'edit') {
        if (badge) {
            badge.className = 'inline-flex items-center gap-1.5 self-start sm:self-auto px-3 py-1 rounded-full text-xs font-bold bg-sky-50 text-sky-800 border border-sky-200/80';
            badge.textContent = 'Mode: Edit Data Acara (Klik Card)';
        }
        hints.forEach(h => {
            h.className = 'card-aksi-hint font-bold text-sky-700';
            h.textContent = 'Klik untuk Edit ✎';
        });
    } else if (modeKelolaData === 'hapus') {
        if (badge) {
            badge.className = 'inline-flex items-center gap-1.5 self-start sm:self-auto px-3 py-1 rounded-full text-xs font-bold bg-rose-50 text-rose-800 border border-rose-200/80';
            badge.textContent = 'Mode: Hapus Acara (Klik Card)';
        }
        hints.forEach(h => {
            h.className = 'card-aksi-hint font-bold text-rose-700';
            h.textContent = 'Klik untuk Hapus';
        });
    } else {
        if (badge) {
            badge.className = 'inline-flex items-center gap-1.5 self-start sm:self-auto px-3 py-1 rounded-full text-xs font-bold bg-emerald-50 text-emerald-800 border border-emerald-200/80';
            badge.textContent = 'Mode: Masuk Ruang Scan';
        }
        hints.forEach(h => {
            h.className = 'card-aksi-hint font-bold text-emerald-700';
            h.textContent = 'Buka Ruang Scan →';
        });
    }
}

function tampilkanModalAcara() {
    const modal = document.getElementById('modalFormAcara');
    const card  = document.getElementById('modalFormAcaraCard');
    if (!modal) return;
    pindahKeBody(modal);
    modal.classList.remove('hidden');
    document.body.classList.add('overflow-hidden');
    if (card) {
        card.classList.remove('anim-modal-card');
        void card.offsetWidth;
        card.classList.add('anim-modal-card');
    }
}

function tutupModalAcara() {
    const modal = document.getElementById('modalFormAcara');
    if (!modal) return;
    modal.classList.add('hidden');
    document.body.classList.remove('overflow-hidden');
}

function pastikanOpsiStatus(val) {
    const sel = document.getElementById('fieldStatus');
    if (!sel || !val) return;
    const exists = Array.from(sel.options).some(opt => opt.value === val);
    if (!exists) {
        const opt = document.createElement('option');
        opt.value = val;
        opt.textContent = val.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
        sel.appendChild(opt);
    }
    sel.value = val;
}

function bukaModalTambahAcara() {
    document.getElementById('modalAcaraTitle').textContent = 'Tambah Acara Baru';
    document.getElementById('modalAcaraSub').textContent   = 'Lengkapi detail acara baru lalu simpan';
    document.getElementById('btnSubmitAcara').textContent  = 'Simpan Acara';

    document.getElementById('fieldAcaraId').value       = '0';
    document.getElementById('fieldJudul').value          = '';
    document.getElementById('fieldKategori').value       = '';
    pastikanOpsiStatus('draft');
    document.getElementById('fieldFakultas').value       = '';
    document.getElementById('fieldProdi').value          = '';
    document.getElementById('fieldLokasi').value         = '';
    document.getElementById('fieldKuota').value          = '100';
    document.getElementById('fieldPenyelenggara').value  = '';
    document.getElementById('fieldTglMulai').value       = '';
    document.getElementById('fieldTglSelesai').value     = '';
    document.getElementById('fieldDeskripsi').value      = '';

    tampilkanModalAcara();
    setTimeout(() => document.getElementById('fieldJudul')?.focus(), 60);
}

function bukaModalEditDariData(data) {
    if (!data) return;
    document.getElementById('modalAcaraTitle').textContent = 'Edit Data Acara';
    document.getElementById('modalAcaraSub').textContent   = 'Mengubah acara #' + (data.id || '');
    document.getElementById('btnSubmitAcara').textContent  = 'Simpan Perubahan';

    document.getElementById('fieldAcaraId').value       = data.id || 0;
    document.getElementById('fieldJudul').value          = data.judul || '';
    document.getElementById('fieldKategori').value       = data.kategori || '';
    pastikanOpsiStatus(data.status || 'draft');
    document.getElementById('fieldFakultas').value       = data.fakultas || '';
    document.getElementById('fieldProdi').value          = data.program_studi || '';
    document.getElementById('fieldLokasi').value         = data.lokasi || '';
    document.getElementById('fieldKuota').value          = data.kuota ?? 0;
    document.getElementById('fieldPenyelenggara').value  = data.penyelenggara || '';
    document.getElementById('fieldTglMulai').value       = data.tanggal_mulai || '';
    document.getElementById('fieldTglSelesai').value     = data.tanggal_selesai || '';
    document.getElementById('fieldDeskripsi').value      = data.deskripsi || '';

    tampilkanModalAcara();
    setTimeout(() => document.getElementById('fieldJudul')?.focus(), 60);
}

function bukaModalHapusDariData(data) {
    if (!data) return;
    document.getElementById('hapusAcaraId').value = data.id || 0;
    document.getElementById('hapusNamaAcara').textContent = (data.judul || 'Acara #' + (data.id || '')) + ' (#' + (data.id || '') + ')';

    const modal = document.getElementById('modalHapusAcara');
    const card  = document.getElementById('modalHapusCard');
    if (!modal) return;
    pindahKeBody(modal);
    modal.classList.remove('hidden');
    document.body.classList.add('overflow-hidden');
    if (card) {
        card.classList.remove('anim-modal-card');
        void card.offsetWidth;
        card.classList.add('anim-modal-card');
    }
}

function tutupModalHapus() {
    const modal = document.getElementById('modalHapusAcara');
    if (!modal) return;
    modal.classList.add('hidden');
    document.body.classList.remove('overflow-hidden');
}

function klikCardAcara(cardEl) {
    if (!cardEl) return;

    if (modeKelolaData === 'edit') {
        try {
            const data = JSON.parse(cardEl.getAttribute('data-acara') || '{}');
            bukaModalEditDariData(data);
        } catch (e) {}
        return;
    }

    if (modeKelolaData === 'hapus') {
        try {
            const data = JSON.parse(cardEl.getAttribute('data-acara') || '{}');
            bukaModalHapusDariData(data);
        } catch (e) {}
        return;
    }

    const url = cardEl.getAttribute('data-ruang-url');
    if (url) {
        window.location.href = url;
    }
}

window.addEventListener('DOMContentLoaded', function () {
    pindahKeBody(document.getElementById('modalFormAcara'));
    pindahKeBody(document.getElementById('modalHapusAcara'));
    ubahModeKelolaData('scan');
    <?php if ($openModalOnLoad): ?>
    tampilkanModalAcara();
    <?php endif; ?>
});

document.getElementById('modalFormAcara')?.addEventListener('click', function (e) {
    if (e.target === this) tutupModalAcara();
});

document.getElementById('modalHapusAcara')?.addEventListener('click', function (e) {
    if (e.target === this) tutupModalHapus();
});

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
        tutupModalAcara();
        tutupModalHapus();
    }
});

(function initLiveFilterAcara() {
    const input = document.getElementById('cariAcaraLive');
    const info  = document.getElementById('infoJumlahAcara');
    const cards = document.querySelectorAll('#gridCardAcara .acara-card');
    if (!input || !cards.length) return;

    input.addEventListener('input', function () {
        const q = input.value.trim().toLowerCase();
        let visible = 0;

        cards.forEach(card => {
            const match = !q || card.textContent.toLowerCase().includes(q);
            card.style.display = match ? '' : 'none';
            if (match) visible++;
        });

        if (info) {
            info.textContent = q
                ? `Menampilkan ${visible} dari ${cards.length} acara`
                : `Menampilkan ${cards.length} acara`;
        }
    });
})();
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
