<?php
require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Manajemen Acara & Sesi Absensi';
$activeNav = 'acara';
$subLabel  = 'Kelola kegiatan UNWAHAS, status acara, dan sesi check-in peserta';

$adminId = (int) ($_SESSION['user_id'] ?? 0);
$flash   = null;

$allowedStatus = [
    'draft',
    'pendaftaran_dibuka',
    'pendaftaran_ditutup',
    'sedang_berlangsung',
    'selesai',
    'dibatalkan',
];

function catatLogAcara(mysqli $koneksi, int $userId, string $aksi, string $deskripsi): void
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $stmt = mysqli_prepare(
        $koneksi,
        "INSERT INTO log_aktivitas (user_id, aksi, deskripsi, ip_address) VALUES (?, ?, ?, ?)"
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'isss', $userId, $aksi, $deskripsi, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

function normalizeDatetimeLocal(?string $val): ?string
{
    $val = trim((string) $val);
    if ($val === '') {
        return null;
    }
    $clean = str_replace('T', ' ', $val);
    if (strlen($clean) === 16) {
        $clean .= ':00';
    }
    $ts = strtotime($clean);
    return $ts ? date('Y-m-d H:i:s', $ts) : null;
}

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="daftar_acara_unwahas_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['ID', 'Judul Acara', 'Fakultas', 'Lokasi', 'Tanggal Mulai', 'Tanggal Selesai', 'Kuota', 'Terdaftar', 'Status']);

    $sqlCsv = "
        SELECT a.id, a.judul, a.fakultas, a.lokasi, a.tanggal_mulai, a.tanggal_selesai, a.kuota, a.status,
               COUNT(DISTINCT p.id) AS jml_terdaftar
        FROM acara a
        LEFT JOIN pendaftaran p ON p.acara_id = a.id AND p.status_pendaftaran = 'terdaftar'
        GROUP BY a.id
        ORDER BY a.tanggal_mulai DESC
    ";
    if ($resCsv = mysqli_query($koneksi, $sqlCsv)) {
        while ($c = mysqli_fetch_assoc($resCsv)) {
            fputcsv($out, [
                $c['id'],
                $c['judul'],
                $c['fakultas'] ?: 'Universitas',
                $c['lokasi'],
                $c['tanggal_mulai'],
                $c['tanggal_selesai'] ?: '-',
                $c['kuota'],
                $c['jml_terdaftar'],
                $c['status'],
            ]);
        }
    }
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = $_POST['aksi'] ?? '';

    if ($aksi === 'simpan_acara') {
        $acaraId        = (int) ($_POST['acara_id'] ?? 0);
        $judul          = trim($_POST['judul'] ?? '');
        $fakultas       = trim($_POST['fakultas'] ?? '');
        $lokasi         = trim($_POST['lokasi'] ?? '');
        $tanggalMulai   = normalizeDatetimeLocal($_POST['tanggal_mulai'] ?? '');
        $tanggalSelesai = normalizeDatetimeLocal($_POST['tanggal_selesai'] ?? '');
        $kuota          = max(0, (int) ($_POST['kuota'] ?? 0));
        $status         = $_POST['status'] ?? 'draft';
        $deskripsi      = trim($_POST['deskripsi'] ?? '');

        if (!in_array($status, $allowedStatus, true)) {
            $status = 'draft';
        }

        if ($judul === '' || $lokasi === '' || !$tanggalMulai) {
            $flash = ['type' => 'error', 'text' => 'Judul acara, lokasi, dan tanggal mulai wajib diisi.'];
        } elseif ($adminId <= 0) {
            $flash = ['type' => 'error', 'text' => 'Sesi admin tidak valid. Silakan login ulang.'];
        } else {
            if ($acaraId > 0) {
                $stmt = mysqli_prepare(
                    $koneksi,
                    "UPDATE acara
                     SET judul = ?, fakultas = ?, lokasi = ?, tanggal_mulai = ?, tanggal_selesai = ?, kuota = ?, status = ?, deskripsi = ?
                     WHERE id = ?"
                );
                if ($stmt) {
                    mysqli_stmt_bind_param(
                        $stmt,
                        'sssssissi',
                        $judul,
                        $fakultas,
                        $lokasi,
                        $tanggalMulai,
                        $tanggalSelesai,
                        $kuota,
                        $status,
                        $deskripsi,
                        $acaraId
                    );
                    $ok = mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);

                    if ($ok) {
                        catatLogAcara($koneksi, $adminId, 'UPDATE_ACARA', "Memperbarui acara: {$judul}");
                        $flash = ['type' => 'success', 'text' => 'Data acara berhasil diperbarui.'];
                    } else {
                        $flash = ['type' => 'error', 'text' => 'Gagal memperbarui acara.'];
                    }
                }
            } else {
                $stmt = mysqli_prepare(
                    $koneksi,
                    "INSERT INTO acara (admin_id, judul, fakultas, lokasi, tanggal_mulai, tanggal_selesai, kuota, status, deskripsi)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                if ($stmt) {
                    mysqli_stmt_bind_param(
                        $stmt,
                        'isssssiss',
                        $adminId,
                        $judul,
                        $fakultas,
                        $lokasi,
                        $tanggalMulai,
                        $tanggalSelesai,
                        $kuota,
                        $status,
                        $deskripsi
                    );
                    $ok = mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);

                    if ($ok) {
                        catatLogAcara($koneksi, $adminId, 'CREATE_ACARA', "Menambahkan acara baru: {$judul}");
                        $flash = ['type' => 'success', 'text' => 'Acara baru berhasil ditambahkan.'];
                    } else {
                        $flash = ['type' => 'error', 'text' => 'Gagal menyimpan acara baru.'];
                    }
                }
            }
        }
    } elseif ($aksi === 'quick_status') {
        $acaraId = (int) ($_POST['acara_id'] ?? 0);
        $newStatus = $_POST['status'] ?? '';
        if ($acaraId > 0 && in_array($newStatus, $allowedStatus, true)) {
            $stmt = mysqli_prepare($koneksi, "UPDATE acara SET status = ? WHERE id = ?");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'si', $newStatus, $acaraId);
                $ok = mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                if ($ok) {
                    catatLogAcara($koneksi, $adminId, 'STATUS_ACARA', "Mengubah status acara #{$acaraId} menjadi {$newStatus}");
                    $flash = ['type' => 'success', 'text' => 'Status acara berhasil diperbarui.'];
                }
            }
        }
    } elseif ($aksi === 'duplikat_acara') {
        $acaraId = (int) ($_POST['acara_id'] ?? 0);
        if ($acaraId > 0 && $adminId > 0) {
            $stmtSrc = mysqli_prepare($koneksi, "SELECT * FROM acara WHERE id = ? LIMIT 1");
            if ($stmtSrc) {
                mysqli_stmt_bind_param($stmtSrc, 'i', $acaraId);
                mysqli_stmt_execute($stmtSrc);
                $src = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtSrc));
                mysqli_stmt_close($stmtSrc);

                if ($src) {
                    $judulCopy = $src['judul'] . ' (Salinan)';
                    $draftSt = 'draft';
                    $stmtIns = mysqli_prepare(
                        $koneksi,
                        "INSERT INTO acara (admin_id, judul, fakultas, lokasi, tanggal_mulai, tanggal_selesai, kuota, status, deskripsi)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
                    );
                    if ($stmtIns) {
                        mysqli_stmt_bind_param(
                            $stmtIns,
                            'isssssiss',
                            $adminId,
                            $judulCopy,
                            $src['fakultas'],
                            $src['lokasi'],
                            $src['tanggal_mulai'],
                            $src['tanggal_selesai'],
                            $src['kuota'],
                            $draftSt,
                            $src['deskripsi']
                        );
                        $ok = mysqli_stmt_execute($stmtIns);
                        mysqli_stmt_close($stmtIns);
                        if ($ok) {
                            catatLogAcara($koneksi, $adminId, 'DUPLICATE_ACARA', "Menduplikasi acara #{$acaraId} menjadi '{$judulCopy}'");
                            $flash = ['type' => 'success', 'text' => 'Acara berhasil diduplikasi sebagai Draft.'];
                        }
                    }
                }
            }
        }
    } elseif ($aksi === 'hapus_acara') {
        $acaraId = (int) ($_POST['acara_id'] ?? 0);
        if ($acaraId > 0) {
            $stmt = mysqli_prepare($koneksi, "DELETE FROM acara WHERE id = ?");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'i', $acaraId);
                $ok = mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                if ($ok) {
                    catatLogAcara($koneksi, $adminId, 'DELETE_ACARA', "Menghapus acara ID #{$acaraId}");
                    $flash = ['type' => 'success', 'text' => 'Acara berhasil dihapus.'];
                } else {
                    $flash = ['type' => 'error', 'text' => 'Acara tidak dapat dihapus karena masih memiliki data terkait.'];
                }
            }
        }
    } elseif ($aksi === 'tambah_sesi') {
        $acaraId    = (int) ($_POST['acara_id'] ?? 0);
        $namaSesi   = trim($_POST['nama_sesi'] ?? '');
        $waktuBuka  = normalizeDatetimeLocal($_POST['waktu_buka'] ?? '');
        $waktuTutup = normalizeDatetimeLocal($_POST['waktu_tutup'] ?? '');
        $isOpen     = isset($_POST['is_open']) ? 1 : 0;

        if ($acaraId <= 0 || $namaSesi === '' || !$waktuBuka || !$waktuTutup) {
            $flash = ['type' => 'error', 'text' => 'Pilih acara, isi nama sesi, waktu buka, dan waktu tutup.'];
        } else {
            $stmt = mysqli_prepare(
                $koneksi,
                "INSERT INTO sesi_absensi (acara_id, nama_sesi, waktu_buka, waktu_tutup, is_open)
                 VALUES (?, ?, ?, ?, ?)"
            );
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'isssi', $acaraId, $namaSesi, $waktuBuka, $waktuTutup, $isOpen);
                $ok = mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                if ($ok) {
                    catatLogAcara($koneksi, $adminId, 'CREATE_SESI', "Menambah sesi absensi '{$namaSesi}' pada acara ID #{$acaraId}");
                    $flash = ['type' => 'success', 'text' => 'Sesi absensi berhasil ditambahkan.'];
                } else {
                    $flash = ['type' => 'error', 'text' => 'Gagal menambah sesi absensi.'];
                }
            }
        }
    } elseif ($aksi === 'toggle_sesi') {
        $sesiId = (int) ($_POST['sesi_id'] ?? 0);
        $newOpen = (int) ($_POST['new_open'] ?? 0) === 1 ? 1 : 0;

        if ($sesiId > 0) {
            $stmt = mysqli_prepare($koneksi, "UPDATE sesi_absensi SET is_open = ? WHERE id = ?");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'ii', $newOpen, $sesiId);
                $ok = mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                if ($ok) {
                    $label = $newOpen === 1 ? 'dibuka' : 'ditutup';
                    catatLogAcara($koneksi, $adminId, 'TOGGLE_SESI', "Sesi absensi ID #{$sesiId} {$label}");
                    $flash = ['type' => 'success', 'text' => "Status sesi absensi berhasil {$label}."];
                }
            }
        }
    } elseif ($aksi === 'hapus_sesi') {
        $sesiId = (int) ($_POST['sesi_id'] ?? 0);
        if ($sesiId > 0) {
            $stmt = mysqli_prepare($koneksi, "DELETE FROM sesi_absensi WHERE id = ?");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'i', $sesiId);
                $ok = mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                if ($ok) {
                    catatLogAcara($koneksi, $adminId, 'DELETE_SESI', "Menghapus sesi absensi ID #{$sesiId}");
                    $flash = ['type' => 'success', 'text' => 'Sesi absensi berhasil dihapus.'];
                } else {
                    $flash = ['type' => 'error', 'text' => 'Sesi tidak dapat dihapus karena sudah dipakai absensi.'];
                }
            }
        }
    }
}

$selectedAcaraId = (int) ($_GET['acara_id'] ?? ($_POST['acara_id'] ?? 0));
$editAcara = null;
if (isset($_GET['edit']) && (int) $_GET['edit'] > 0) {
    $editId = (int) $_GET['edit'];
    $stmtEdit = mysqli_prepare($koneksi, "SELECT * FROM acara WHERE id = ? LIMIT 1");
    if ($stmtEdit) {
        mysqli_stmt_bind_param($stmtEdit, 'i', $editId);
        mysqli_stmt_execute($stmtEdit);
        $resEdit = mysqli_stmt_get_result($stmtEdit);
        $editAcara = mysqli_fetch_assoc($resEdit) ?: null;
        mysqli_stmt_close($stmtEdit);
    }
}

$acaraRows = [];
$sqlList = "
    SELECT
        a.*,
        COUNT(DISTINCT sa.id) AS jml_sesi,
        COUNT(DISTINCT CASE WHEN sa.is_open = 1 THEN sa.id END) AS sesi_buka,
        COUNT(DISTINCT p.id) AS jml_pendaftar
    FROM acara a
    LEFT JOIN sesi_absensi sa ON sa.acara_id = a.id
    LEFT JOIN pendaftaran p ON p.acara_id = a.id AND p.status_pendaftaran = 'terdaftar'
    GROUP BY a.id
    ORDER BY a.tanggal_mulai DESC
";
if ($resList = mysqli_query($koneksi, $sqlList)) {
    while ($row = mysqli_fetch_assoc($resList)) {
        $acaraRows[] = $row;
    }
}

$totalAcaraKpi = count($acaraRows);
$totalBukaDaftar = count(array_filter($acaraRows, fn($r) => ($r['status'] ?? '') === 'pendaftaran_dibuka'));
$totalSesiBuka = array_sum(array_map(fn($r) => (int) ($r['sesi_buka'] ?? 0), $acaraRows));
$totalKuotaKpi = array_sum(array_map(fn($r) => (int) ($r['kuota'] ?? 0), $acaraRows));

if ($selectedAcaraId <= 0 && !empty($acaraRows)) {
    $selectedAcaraId = (int) $acaraRows[0]['id'];
}

$sesiRows = [];
if ($selectedAcaraId > 0) {
    $stmtSesi = mysqli_prepare(
        $koneksi,
        "SELECT id, nama_sesi, waktu_buka, waktu_tutup, is_open
         FROM sesi_absensi
         WHERE acara_id = ?
         ORDER BY waktu_buka ASC"
    );
    if ($stmtSesi) {
        mysqli_stmt_bind_param($stmtSesi, 'i', $selectedAcaraId);
        mysqli_stmt_execute($stmtSesi);
        $resSesi = mysqli_stmt_get_result($stmtSesi);
        while ($sRow = mysqli_fetch_assoc($resSesi)) {
            $sesiRows[] = $sRow;
        }
        mysqli_stmt_close($stmtSesi);
    }
}

require_once __DIR__ . '/../header.php';
?>

<style>
    .acara-banner-bg {
        background-image:
            radial-gradient(circle at 15% 20%, rgba(163, 230, 53, 0.16) 0%, transparent 40%),
            radial-gradient(circle at 85% 75%, rgba(45, 212, 191, 0.22) 0%, transparent 45%),
            linear-gradient(125deg, #065f46 0%, #064e3b 50%, #115e59 100%);
    }
</style>

<div class="acara-banner-bg relative overflow-hidden rounded-2xl sm:rounded-3xl text-white p-5 sm:p-7 mb-5 sm:mb-6 shadow-xl border border-emerald-500/35">
    <svg class="pointer-events-none absolute inset-0 w-full h-full opacity-20" viewBox="0 0 900 220" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
        <circle cx="770" cy="40" r="80" fill="none" stroke="#a7f3d0" stroke-width="1.5" stroke-dasharray="6 6" class="anim-drift-slow"/>
        <rect x="640" y="130" width="66" height="66" rx="16" fill="#34d399" fill-opacity="0.18" transform="rotate(14 673 163)" class="anim-float-soft"/>
    </svg>

    <div class="relative z-10 flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div class="min-w-0">
            <span class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-white/10 border border-white/20 text-[11px] sm:text-xs font-semibold text-lime-200">
                <span class="w-2 h-2 rounded-full bg-lime-300 animate-ping"></span>
                Event & Session Builder
            </span>
            <h2 class="text-xl sm:text-3xl font-extrabold tracking-tight mt-2.5 break-words">
                Manajemen Acara & Sesi Absensi
            </h2>
            <p class="text-xs sm:text-sm text-emerald-100/90 mt-1 max-w-2xl">
                Buat atau ubah jadwal kegiatan UNWAHAS, atur status pendaftaran, duplikasi template acara, dan kelola sesi check-in peserta.
            </p>
        </div>

        <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5 shrink-0">
            <a href="?export=csv"
               class="inline-flex items-center justify-center px-4 py-2.5 rounded-xl bg-white/15 hover:bg-white/25 border border-white/20 text-white text-xs sm:text-sm font-bold backdrop-blur-xs transition text-center">
                Export CSV
            </a>
            <a href="#form-acara-box"
               class="inline-flex items-center justify-center px-5 py-2.5 rounded-xl bg-lime-400 hover:bg-lime-300 text-emerald-950 text-xs sm:text-sm font-extrabold shadow-md transition text-center">
                + <?= $editAcara ? 'Edit Acara #' . (int) $editAcara['id'] : 'Tambah Acara' ?>
            </a>
        </div>
    </div>
</div>

<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4 mb-5 sm:mb-6">
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Total Acara</div>
        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-slate-900"><?= $totalAcaraKpi ?></div>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Pendaftaran Buka</div>
        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-emerald-700"><?= $totalBukaDaftar ?></div>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Sesi Check-In Buka</div>
        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-teal-700"><?= $totalSesiBuka ?></div>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">
        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">Akumulasi Kuota</div>
        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-slate-900"><?= $totalKuotaKpi ?></div>
    </div>
</div>

<?php if ($flash): ?>
    <?php $isOk = $flash['type'] === 'success'; ?>
    <div class="mb-5 sm:mb-6 px-4 py-3.5 rounded-2xl border text-xs sm:text-sm font-semibold <?= $isOk ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-rose-50 border-rose-200 text-rose-700' ?>">
        <?= htmlspecialchars($flash['text'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<div class="grid grid-cols-1 lg:grid-cols-12 gap-5 sm:gap-6 mb-5 sm:mb-6">
    <div id="form-acara-box" class="lg:col-span-7 bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-xs">
        <div class="flex items-center justify-between gap-2 mb-4">
            <div>
                <h3 class="text-base sm:text-lg font-extrabold text-slate-900">
                    <?= $editAcara ? 'Edit Data Acara' : 'Buat Acara Baru' ?>
                </h3>
                <p class="text-xs text-slate-500">Lengkapi detail kegiatan kampus UNWAHAS</p>
            </div>
            <?php if ($editAcara): ?>
                <a href="<?= htmlspecialchars(baseUrl('admin/acara.php'), ENT_QUOTES, 'UTF-8') ?>"
                   class="text-xs font-bold text-slate-500 hover:text-slate-800 underline shrink-0">
                    Batal Edit
                </a>
            <?php endif; ?>
        </div>

        <form method="POST" action="" class="space-y-3.5 sm:space-y-4">
            <input type="hidden" name="aksi" value="simpan_acara">
            <input type="hidden" name="acara_id" value="<?= (int) ($editAcara['id'] ?? 0) ?>">

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Judul Acara *</label>
                <input type="text" name="judul" required
                       value="<?= htmlspecialchars($editAcara['judul'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="Contoh: Seminar Nasional Teknologi & AI UNWAHAS"
                       class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Fakultas / Unit</label>
                    <input type="text" name="fakultas"
                           value="<?= htmlspecialchars($editAcara['fakultas'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="Contoh: Fakultas Teknik"
                           class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Lokasi / Ruang *</label>
                    <input type="text" name="lokasi" required
                           value="<?= htmlspecialchars($editAcara['lokasi'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="Contoh: Auditorium Kampus 1"
                           class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Tanggal & Jam Mulai *</label>
                    <input type="datetime-local" name="tanggal_mulai" required
                           value="<?= !empty($editAcara['tanggal_mulai']) ? date('Y-m-d\TH:i', strtotime($editAcara['tanggal_mulai'])) : '' ?>"
                           class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Tanggal & Jam Selesai</label>
                    <input type="datetime-local" name="tanggal_selesai"
                           value="<?= !empty($editAcara['tanggal_selesai']) ? date('Y-m-d\TH:i', strtotime($editAcara['tanggal_selesai'])) : '' ?>"
                           class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Kuota Peserta (0 = tak terbatas)</label>
                    <input type="number" name="kuota" min="0"
                           value="<?= (int) ($editAcara['kuota'] ?? 0) ?>"
                           class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Status Acara</label>
                    <?php $curStatus = $editAcara['status'] ?? 'pendaftaran_dibuka'; ?>
                    <select name="status"
                            class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                        <?php foreach ($allowedStatus as $stOpt): ?>
                            <option value="<?= htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8') ?>" <?= $curStatus === $stOpt ? 'selected' : '' ?>>
                                <?= htmlspecialchars(str_replace('_', ' ', $stOpt), ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Deskripsi Singkat</label>
                <textarea name="deskripsi" rows="2"
                          placeholder="Informasi tambahan acara..."
                          class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition"><?= htmlspecialchars($editAcara['deskripsi'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
            </div>

            <button type="submit"
                    class="w-full sm:w-auto px-6 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-600 active:scale-[0.99] text-white text-sm font-bold shadow-sm transition cursor-pointer">
                <?= $editAcara ? 'Simpan Perubahan Acara' : 'Simpan Acara Baru' ?>
            </button>
        </form>
    </div>

    <div class="lg:col-span-5 bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-xs flex flex-col justify-between">
        <div>
            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Sesi Absensi</h3>
            <p class="text-xs text-slate-500 mb-4">Kelola sesi check-in per acara & buka/tutup akses scan</p>

            <?php if (empty($acaraRows)): ?>
                <div class="p-4 rounded-xl bg-slate-50 border border-dashed border-slate-200 text-xs text-slate-500 text-center">
                    Tambahkan acara terlebih dahulu untuk membuat sesi absensi.
                </div>
            <?php else: ?>
                <form method="GET" action="" class="mb-4">
                    <label class="block text-xs font-bold text-slate-700 mb-1">Pilih Acara</label>
                    <select name="acara_id" onchange="this.form.submit()"
                            class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                        <?php foreach ($acaraRows as $acOpt): ?>
                            <option value="<?= (int) $acOpt['id'] ?>" <?= (int) $acOpt['id'] === $selectedAcaraId ? 'selected' : '' ?>>
                                <?= htmlspecialchars($acOpt['judul'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>

                <form method="POST" action="" class="space-y-3 p-3.5 rounded-2xl bg-emerald-50/60 border border-emerald-200/70 mb-4">
                    <input type="hidden" name="aksi" value="tambah_sesi">
                    <input type="hidden" name="acara_id" value="<?= $selectedAcaraId ?>">

                    <div class="text-xs font-extrabold text-emerald-950">Tambah Sesi Baru</div>
                    <input type="text" name="nama_sesi" required
                           placeholder="Contoh: Sesi Pagi / Registrasi Ulang"
                           class="w-full px-3 py-2 text-xs rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-600 mb-0.5">Waktu Buka</label>
                            <input type="datetime-local" name="waktu_buka" required
                                   class="w-full px-2.5 py-1.5 text-xs rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-600 mb-0.5">Waktu Tutup</label>
                            <input type="datetime-local" name="waktu_tutup" required
                                   class="w-full px-2.5 py-1.5 text-xs rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                        <label class="inline-flex items-center gap-2 text-xs font-semibold text-slate-700 cursor-pointer">
                            <input type="checkbox" name="is_open" value="1" checked class="rounded text-emerald-700 focus:ring-emerald-600">
                            <span>Langsung buka sesi</span>
                        </label>
                        <button type="submit"
                                class="w-full sm:w-auto px-3.5 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-bold transition cursor-pointer">
                            + Sesi
                        </button>
                    </div>
                </form>

                <div class="space-y-2 max-h-64 overflow-y-auto pr-1">
                    <?php if (empty($sesiRows)): ?>
                        <div class="text-xs text-slate-500 text-center py-3">Belum ada sesi absensi pada acara ini.</div>
                    <?php else: ?>
                        <?php foreach ($sesiRows as $sr): ?>
                            <?php $isOpen = (int) ($sr['is_open'] ?? 0) === 1; ?>
                            <div class="p-3 rounded-xl border border-slate-200 bg-slate-50/70 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="text-xs font-bold text-slate-900 truncate"><?= htmlspecialchars($sr['nama_sesi'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <div class="text-[11px] text-slate-500">
                                        <?= date('d M H:i', strtotime($sr['waktu_buka'])) ?> – <?= date('H:i', strtotime($sr['waktu_tutup'])) ?>
                                    </div>
                                </div>
                                <div class="flex items-center gap-1.5 shrink-0">
                                    <form method="POST" action="" class="inline">
                                        <input type="hidden" name="aksi" value="toggle_sesi">
                                        <input type="hidden" name="acara_id" value="<?= $selectedAcaraId ?>">
                                        <input type="hidden" name="sesi_id" value="<?= (int) $sr['id'] ?>">
                                        <input type="hidden" name="new_open" value="<?= $isOpen ? 0 : 1 ?>">
                                        <button type="submit"
                                                class="px-2.5 py-1 rounded-lg text-[11px] font-bold transition cursor-pointer <?= $isOpen ? 'bg-lime-300 text-emerald-950 hover:bg-lime-200' : 'bg-slate-200 text-slate-700 hover:bg-slate-300' ?>">
                                            <?= $isOpen ? 'Buka' : 'Tutup' ?>
                                        </button>
                                    </form>
                                    <form method="POST" action="" class="inline" onsubmit="return confirm('Hapus sesi ini?');">
                                        <input type="hidden" name="aksi" value="hapus_sesi">
                                        <input type="hidden" name="acara_id" value="<?= $selectedAcaraId ?>">
                                        <input type="hidden" name="sesi_id" value="<?= (int) $sr['id'] ?>">
                                        <button type="submit"
                                                class="px-2 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 text-[11px] font-bold transition cursor-pointer"
                                                title="Hapus Sesi">
                                            ✕
                                        </button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-xs">
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-3 mb-4">
        <div>
            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Daftar Semua Acara</h3>
            <p class="text-xs text-slate-500">Ubah status cepat, duplikasi acara, kelola sesi, atau edit detail</p>
        </div>
        <div class="flex flex-col sm:flex-row gap-2.5 w-full md:w-auto">
            <input type="text" id="cariAcaraManajemen" onkeyup="filterAcaraManajemen()"
                   placeholder="Cari judul, fakultas, lokasi..."
                   class="w-full sm:w-64 px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
            <select id="filterStatusManajemen" onchange="filterAcaraManajemen()"
                    class="w-full sm:w-44 px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                <option value="">Semua Status</option>
                <?php foreach ($allowedStatus as $stOpt): ?>
                    <option value="<?= htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars(str_replace('_', ' ', $stOpt), ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>

    <div class="overflow-x-auto -mx-4 sm:mx-0">
        <div class="inline-block min-w-full align-middle px-4 sm:px-0">
            <table id="tabelAcaraManajemen" class="w-full text-left border-collapse text-xs sm:text-sm">
                <thead>
                    <tr class="border-b border-slate-200 text-[11px] uppercase text-slate-500 bg-slate-50/90">
                        <th class="py-3 px-3 sm:px-4">Acara</th>
                        <th class="py-3 px-3 sm:px-4">Lokasi & Fakultas</th>
                        <th class="py-3 px-3 sm:px-4">Jadwal</th>
                        <th class="py-3 px-3 sm:px-4">Sesi / Daftar / Kuota</th>
                        <th class="py-3 px-3 sm:px-4">Status Cepat</th>
                        <th class="py-3 px-3 sm:px-4 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($acaraRows)): ?>
                        <tr>
                            <td colspan="6" class="py-7 px-4 text-center text-slate-500">Belum ada acara terdaftar.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($acaraRows as $ac): ?>
                            <?php $st = $ac['status'] ?? 'draft'; ?>
                            <?php $kuotaLabel = (int) ($ac['kuota'] ?? 0) > 0 ? (int) $ac['kuota'] : '∞'; ?>
                            <tr class="hover:bg-emerald-50/40 transition" data-status="<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>">
                                <td class="py-3 px-3 sm:px-4 font-bold text-slate-900">
                                    <div><?= htmlspecialchars($ac['judul'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <?php if (!empty($ac['deskripsi'])): ?>
                                        <div class="text-xs font-normal text-slate-400 truncate max-w-[200px] sm:max-w-xs"><?= htmlspecialchars($ac['deskripsi'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3 px-3 sm:px-4 text-slate-600">
                                    <div class="font-medium text-slate-700"><?= htmlspecialchars($ac['lokasi'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <div class="text-xs text-slate-400"><?= htmlspecialchars($ac['fakultas'] ?: 'Universitas', ENT_QUOTES, 'UTF-8') ?></div>
                                </td>
                                <td class="py-3 px-3 sm:px-4 text-slate-600 whitespace-nowrap">
                                    <?= date('d M Y H:i', strtotime($ac['tanggal_mulai'])) ?>
                                </td>
                                <td class="py-3 px-3 sm:px-4 text-xs font-semibold text-slate-700 whitespace-nowrap">
                                    <span class="text-emerald-700 font-bold"><?= (int) $ac['sesi_buka'] ?>/<?= (int) $ac['jml_sesi'] ?></span> sesi
                                    <span class="text-slate-300 mx-1">•</span>
                                    <span><?= (int) $ac['jml_pendaftar'] ?>/<?= $kuotaLabel ?></span> daftar
                                </td>
                                <td class="py-3 px-3 sm:px-4">
                                    <form method="POST" action="" class="inline">
                                        <input type="hidden" name="aksi" value="quick_status">
                                        <input type="hidden" name="acara_id" value="<?= (int) $ac['id'] ?>">
                                        <select name="status" onchange="this.form.submit()"
                                                class="px-2.5 py-1 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-900 border border-emerald-200/80 focus:outline-none focus:ring-2 focus:ring-emerald-600 cursor-pointer">
                                            <?php foreach ($allowedStatus as $stOpt): ?>
                                                <option value="<?= htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8') ?>" <?= $st === $stOpt ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars(str_replace('_', ' ', $stOpt), ENT_QUOTES, 'UTF-8') ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </form>
                                </td>
                                <td class="py-3 px-3 sm:px-4 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1 sm:gap-1.5">
                                        <a href="?acara_id=<?= (int) $ac['id'] ?>"
                                           class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold transition">
                                            Sesi
                                        </a>
                                        <a href="?edit=<?= (int) $ac['id'] ?>&acara_id=<?= (int) $ac['id'] ?>#form-acara-box"
                                           class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 text-xs font-bold transition">
                                            Edit
                                        </a>
                                        <form method="POST" action="" class="inline">
                                            <input type="hidden" name="aksi" value="duplikat_acara">
                                            <input type="hidden" name="acara_id" value="<?= (int) $ac['id'] ?>">
                                            <button type="submit"
                                                    class="px-2.5 py-1 rounded-lg bg-teal-50 hover:bg-teal-100 text-teal-800 text-xs font-bold transition cursor-pointer">
                                                Salin
                                            </button>
                                        </form>
                                        <form method="POST" action="" class="inline" onsubmit="return confirm('Hapus acara ini?');">
                                            <input type="hidden" name="aksi" value="hapus_acara">
                                            <input type="hidden" name="acara_id" value="<?= (int) $ac['id'] ?>">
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
</div>

<script>
function filterAcaraManajemen() {
    const q = (document.getElementById('cariAcaraManajemen')?.value || '').toLowerCase();
    const stFilter = (document.getElementById('filterStatusManajemen')?.value || '').toLowerCase();
    const rows = document.querySelectorAll('#tabelAcaraManajemen tbody tr[data-status]');

    rows.forEach(row => {
        const text = row.textContent.toLowerCase();
        const st = (row.getAttribute('data-status') || '').toLowerCase();
        row.style.display = (text.includes(q) && (stFilter === '' || st === stFilter)) ? '' : 'none';
    });
}
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
