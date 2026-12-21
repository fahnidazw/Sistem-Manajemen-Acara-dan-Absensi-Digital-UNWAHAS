<?php
require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin', 'peserta']);

$role      = $_SESSION['role'] ?? 'peserta';
$userId    = (int) ($_SESSION['user_id'] ?? 0);
$pageTitle = $role === 'admin' ? 'Manajemen Pendaftaran Acara' : 'Pendaftaran Acara';
$activeNav = 'pendaftaran';
$subLabel  = $role === 'admin'
    ? 'Kelola peserta terdaftar, status pendaftaran, dan kuota kegiatan UNWAHAS'
    : 'Daftar ke berbagai kegiatan dan seminar kampus UNWAHAS';

$flash = null;

function catatLogPendaftaran(mysqli $koneksi, int $userId, string $aksi, string $deskripsi): void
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = $_POST['aksi'] ?? '';

    if ($aksi === 'daftar_acara' && $role === 'peserta') {
        $acaraId = (int) ($_POST['acara_id'] ?? 0);

        if ($acaraId <= 0 || $userId <= 0) {
            $flash = ['type' => 'error', 'text' => 'Pilih acara yang valid terlebih dahulu.'];
        } else {
            $stmtAc = mysqli_prepare(
                $koneksi,
                "SELECT
                    a.id,
                    a.judul,
                    a.kuota,
                    a.status,
                    COUNT(DISTINCT p.id) AS jml_terdaftar
                 FROM acara a
                 LEFT JOIN pendaftaran p ON p.acara_id = a.id AND p.status_pendaftaran = 'terdaftar'
                 WHERE a.id = ?
                 GROUP BY a.id
                 LIMIT 1"
            );
            $acaraData = null;
            if ($stmtAc) {
                mysqli_stmt_bind_param($stmtAc, 'i', $acaraId);
                mysqli_stmt_execute($stmtAc);
                $acaraData = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAc)) ?: null;
                mysqli_stmt_close($stmtAc);
            }

            if (!$acaraData) {
                $flash = ['type' => 'error', 'text' => 'Acara tidak ditemukan.'];
            } elseif (($acaraData['status'] ?? '') !== 'pendaftaran_dibuka') {
                $flash = ['type' => 'error', 'text' => 'Pendaftaran untuk acara ini sedang ditutup.'];
            } else {
                $kuota = (int) ($acaraData['kuota'] ?? 0);
                $terdaftar = (int) ($acaraData['jml_terdaftar'] ?? 0);

                if ($kuota > 0 && $terdaftar >= $kuota) {
                    $flash = ['type' => 'error', 'text' => 'Maaf, kuota peserta untuk acara ini sudah penuh.'];
                } else {
                    $stmtCek = mysqli_prepare(
                        $koneksi,
                        "SELECT id, status_pendaftaran FROM pendaftaran WHERE acara_id = ? AND user_id = ? LIMIT 1"
                    );
                    $existing = null;
                    if ($stmtCek) {
                        mysqli_stmt_bind_param($stmtCek, 'ii', $acaraId, $userId);
                        mysqli_stmt_execute($stmtCek);
                        $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCek)) ?: null;
                        mysqli_stmt_close($stmtCek);
                    }

                    if ($existing && ($existing['status_pendaftaran'] ?? '') === 'terdaftar') {
                        $flash = ['type' => 'warning', 'text' => 'Kamu sudah terdaftar pada acara ini.'];
                    } elseif ($existing) {
                        $pid = (int) $existing['id'];
                        $statusAktif = 'terdaftar';
                        $stmtUpd = mysqli_prepare(
                            $koneksi,
                            "UPDATE pendaftaran SET status_pendaftaran = ? WHERE id = ?"
                        );
                        if ($stmtUpd) {
                            mysqli_stmt_bind_param($stmtUpd, 'si', $statusAktif, $pid);
                            $ok = mysqli_stmt_execute($stmtUpd);
                            mysqli_stmt_close($stmtUpd);
                            if ($ok) {
                                catatLogPendaftaran($koneksi, $userId, 'DAFTAR_ACARA', "Mendaftar ulang acara: {$acaraData['judul']}");
                                $flash = ['type' => 'success', 'text' => "Pendaftaran berhasil diaktifkan untuk acara {$acaraData['judul']}."];
                            }
                        }
                    } else {
                        $statusAktif = 'terdaftar';
                        $stmtIns = mysqli_prepare(
                            $koneksi,
                            "INSERT INTO pendaftaran (acara_id, user_id, status_pendaftaran) VALUES (?, ?, ?)"
                        );
                        if ($stmtIns) {
                            mysqli_stmt_bind_param($stmtIns, 'iis', $acaraId, $userId, $statusAktif);
                            $ok = mysqli_stmt_execute($stmtIns);
                            mysqli_stmt_close($stmtIns);
                            if ($ok) {
                                catatLogPendaftaran($koneksi, $userId, 'DAFTAR_ACARA', "Mendaftar acara: {$acaraData['judul']}");
                                $flash = ['type' => 'success', 'text' => "Selamat! Kamu resmi terdaftar pada acara {$acaraData['judul']}."];
                            } else {
                                $flash = ['type' => 'error', 'text' => 'Gagal memproses pendaftaran acara.'];
                            }
                        }
                    }
                }
            }
        }
    } elseif ($aksi === 'batal_daftar' && $role === 'peserta') {
        $pendaftaranId = (int) ($_POST['pendaftaran_id'] ?? 0);
        if ($pendaftaranId > 0 && $userId > 0) {
            $statusBatal = 'dibatalkan';
            $stmtBatal = mysqli_prepare(
                $koneksi,
                "UPDATE pendaftaran SET status_pendaftaran = ? WHERE id = ? AND user_id = ?"
            );
            if ($stmtBatal) {
                mysqli_stmt_bind_param($stmtBatal, 'sii', $statusBatal, $pendaftaranId, $userId);
                $ok = mysqli_stmt_execute($stmtBatal);
                mysqli_stmt_close($stmtBatal);
                if ($ok && mysqli_affected_rows($koneksi) > 0) {
                    catatLogPendaftaran($koneksi, $userId, 'BATAL_DAFTAR', "Membatalkan pendaftaran ID #{$pendaftaranId}");
                    $flash = ['type' => 'success', 'text' => 'Pendaftaran acara berhasil dibatalkan.'];
                } else {
                    $flash = ['type' => 'error', 'text' => 'Tidak dapat membatalkan pendaftaran tersebut.'];
                }
            }
        }
    } elseif ($aksi === 'admin_tambah_daftar' && $role === 'admin') {
        $acaraId = (int) ($_POST['acara_id'] ?? 0);
        $targetUserId = (int) ($_POST['target_user_id'] ?? 0);
        $statusDaftar = $_POST['status_pendaftaran'] ?? 'terdaftar';
        $validStatusDaftar = ['terdaftar', 'menunggu', 'dibatalkan'];
        if (!in_array($statusDaftar, $validStatusDaftar, true)) {
            $statusDaftar = 'terdaftar';
        }

        if ($acaraId <= 0 || $targetUserId <= 0) {
            $flash = ['type' => 'error', 'text' => 'Pilih acara dan peserta terlebih dahulu.'];
        } else {
            $stmtCek = mysqli_prepare($koneksi, "SELECT id FROM pendaftaran WHERE acara_id = ? AND user_id = ? LIMIT 1");
            $ada = null;
            if ($stmtCek) {
                mysqli_stmt_bind_param($stmtCek, 'ii', $acaraId, $targetUserId);
                mysqli_stmt_execute($stmtCek);
                $ada = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCek));
                mysqli_stmt_close($stmtCek);
            }

            if ($ada) {
                $pid = (int) $ada['id'];
                $stmtUpd = mysqli_prepare($koneksi, "UPDATE pendaftaran SET status_pendaftaran = ? WHERE id = ?");
                if ($stmtUpd) {
                    mysqli_stmt_bind_param($stmtUpd, 'si', $statusDaftar, $pid);
                    $ok = mysqli_stmt_execute($stmtUpd);
                    mysqli_stmt_close($stmtUpd);
                    if ($ok) {
                        catatLogPendaftaran($koneksi, $userId, 'UPDATE_PENDAFTARAN', "Mengubah status pendaftaran #{$pid} menjadi {$statusDaftar}");
                        $flash = ['type' => 'success', 'text' => 'Status pendaftaran peserta berhasil diperbarui.'];
                    }
                }
            } else {
                $stmtIns = mysqli_prepare($koneksi, "INSERT INTO pendaftaran (acara_id, user_id, status_pendaftaran) VALUES (?, ?, ?)");
                if ($stmtIns) {
                    mysqli_stmt_bind_param($stmtIns, 'iis', $acaraId, $targetUserId, $statusDaftar);
                    $ok = mysqli_stmt_execute($stmtIns);
                    mysqli_stmt_close($stmtIns);
                    if ($ok) {
                        catatLogPendaftaran($koneksi, $userId, 'TAMBAH_PENDAFTARAN', "Mendaftarkan user #{$targetUserId} ke acara #{$acaraId}");
                        $flash = ['type' => 'success', 'text' => 'Peserta berhasil didaftarkan ke acara.'];
                    }
                }
            }
        }
    } elseif ($aksi === 'admin_ubah_status' && $role === 'admin') {
        $pendaftaranId = (int) ($_POST['pendaftaran_id'] ?? 0);
        $statusDaftar = $_POST['status_pendaftaran'] ?? 'terdaftar';
        $validStatusDaftar = ['terdaftar', 'menunggu', 'dibatalkan'];
        if ($pendaftaranId > 0 && in_array($statusDaftar, $validStatusDaftar, true)) {
            $stmt = mysqli_prepare($koneksi, "UPDATE pendaftaran SET status_pendaftaran = ? WHERE id = ?");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'si', $statusDaftar, $pendaftaranId);
                $ok = mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                if ($ok) {
                    catatLogPendaftaran($koneksi, $userId, 'STATUS_PENDAFTARAN', "Status pendaftaran #{$pendaftaranId} -> {$statusDaftar}");
                    $flash = ['type' => 'success', 'text' => 'Status pendaftaran diperbarui.'];
                }
            }
        }
    } elseif ($aksi === 'admin_hapus_daftar' && $role === 'admin') {
        $pendaftaranId = (int) ($_POST['pendaftaran_id'] ?? 0);
        if ($pendaftaranId > 0) {
            $stmt = mysqli_prepare($koneksi, "DELETE FROM pendaftaran WHERE id = ?");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'i', $pendaftaranId);
                $ok = mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                if ($ok) {
                    catatLogPendaftaran($koneksi, $userId, 'HAPUS_PENDAFTARAN', "Menghapus pendaftaran ID #{$pendaftaranId}");
                    $flash = ['type' => 'success', 'text' => 'Data pendaftaran berhasil dihapus.'];
                } else {
                    $flash = ['type' => 'error', 'text' => 'Data pendaftaran tidak dapat dihapus karena sudah terhubung ke absensi.'];
                }
            }
        }
    }
}

// Ambil daftar acara beserta jumlah pendaftar aktif & status pendaftaran user saat ini
$acaraTersedia = [];
$sqlAcara = "
    SELECT
        a.id,
        a.judul,
        a.fakultas,
        a.lokasi,
        a.tanggal_mulai,
        a.tanggal_selesai,
        a.kuota,
        a.status,
        a.deskripsi,
        COUNT(DISTINCT CASE WHEN p.status_pendaftaran = 'terdaftar' THEN p.id END) AS jml_terdaftar,
        MAX(CASE WHEN p.user_id = ? THEN p.status_pendaftaran ELSE NULL END) AS status_user
    FROM acara a
    LEFT JOIN pendaftaran p ON p.acara_id = a.id
    GROUP BY a.id
    ORDER BY a.tanggal_mulai ASC
";
$stmtAcara = mysqli_prepare($koneksi, $sqlAcara);
if ($stmtAcara) {
    mysqli_stmt_bind_param($stmtAcara, 'i', $userId);
    mysqli_stmt_execute($stmtAcara);
    $resAcara = mysqli_stmt_get_result($stmtAcara);
    while ($row = mysqli_fetch_assoc($resAcara)) {
        $acaraTersedia[] = $row;
    }
    mysqli_stmt_close($stmtAcara);
}

// Untuk admin: ambil daftar peserta & daftar semua pendaftaran
$daftarPeserta = [];
$riwayatPendaftaran = [];
if ($role === 'admin') {
    if ($resU = mysqli_query($koneksi, "SELECT id, name, nim_nik, email FROM users WHERE role = 'peserta' ORDER BY name ASC")) {
        while ($u = mysqli_fetch_assoc($resU)) {
            $daftarPeserta[] = $u;
        }
    }

    $sqlDaftarAdmin = "
        SELECT
            p.id,
            p.status_pendaftaran,
            p.created_at,
            u.name AS nama_peserta,
            u.nim_nik,
            a.judul AS judul_acara,
            a.tanggal_mulai
        FROM pendaftaran p
        INNER JOIN users u ON u.id = p.user_id
        INNER JOIN acara a ON a.id = p.acara_id
        ORDER BY p.id DESC
        LIMIT 100
    ";
    if ($resD = mysqli_query($koneksi, $sqlDaftarAdmin)) {
        while ($d = mysqli_fetch_assoc($resD)) {
            $riwayatPendaftaran[] = $d;
        }
    }
} else {
    $stmtMy = mysqli_prepare(
        $koneksi,
        "SELECT
            p.id,
            p.status_pendaftaran,
            p.created_at,
            a.judul AS judul_acara,
            a.lokasi,
            a.tanggal_mulai
         FROM pendaftaran p
         INNER JOIN acara a ON a.id = p.acara_id
         WHERE p.user_id = ?
         ORDER BY p.id DESC"
    );
    if ($stmtMy) {
        mysqli_stmt_bind_param($stmtMy, 'i', $userId);
        mysqli_stmt_execute($stmtMy);
        $resMy = mysqli_stmt_get_result($stmtMy);
        while ($m = mysqli_fetch_assoc($resMy)) {
            $riwayatPendaftaran[] = $m;
        }
        mysqli_stmt_close($stmtMy);
    }
}

$jmlBukaDaftar = count(array_filter($acaraTersedia, fn($item) => ($item['status'] ?? '') === 'pendaftaran_dibuka'));
$jmlTerdaftarSaya = count(array_filter($riwayatPendaftaran, fn($item) => ($item['status_pendaftaran'] ?? '') === 'terdaftar'));

require_once __DIR__ . '/../header.php';
?>

<style>
    .daftar-banner-bg {
        background-image:
            radial-gradient(circle at 14% 20%, rgba(163, 230, 53, 0.16) 0%, transparent 42%),
            radial-gradient(circle at 86% 78%, rgba(45, 212, 191, 0.24) 0%, transparent 45%),
            linear-gradient(125deg, #065f46 0%, #064e3b 50%, #115e59 100%);
    }
</style>

<!-- BANNER BERGERAK PENDAFTARAN -->
<div class="daftar-banner-bg relative overflow-hidden rounded-3xl text-white p-6 sm:p-7 mb-6 shadow-xl border border-emerald-500/35">
    <svg class="pointer-events-none absolute inset-0 w-full h-full opacity-20" viewBox="0 0 900 220" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
        <circle cx="775" cy="44" r="78" fill="none" stroke="#a7f3d0" stroke-width="1.5" stroke-dasharray="6 6" class="anim-drift-slow"/>
        <rect x="645" y="124" width="64" height="64" rx="16" fill="#34d399" fill-opacity="0.18" transform="rotate(14 677 156)" class="anim-float-soft"/>
    </svg>

    <div class="relative z-10 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div>
            <span class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-white/10 border border-white/20 text-xs font-semibold text-lime-200">
                <span class="w-2 h-2 rounded-full bg-lime-300 animate-ping"></span>
                Event Registration Portal
            </span>
            <h2 class="text-2xl sm:text-3xl font-extrabold tracking-tight mt-2.5">
                <?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?>
            </h2>
            <p class="text-xs sm:text-sm text-emerald-100/90 mt-1 max-w-2xl">
                <?= htmlspecialchars($subLabel, ENT_QUOTES, 'UTF-8') ?>
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5 shrink-0">
            <span class="px-4 py-2 rounded-xl bg-slate-950/35 border border-white/15 text-xs font-bold text-lime-200">
                Pendaftaran Dibuka: <?= $jmlBukaDaftar ?> Acara
            </span>
            <span class="px-4 py-2 rounded-xl bg-lime-400 text-emerald-950 text-xs font-extrabold shadow-md">
                <?= $role === 'admin' ? 'Total Data: ' . count($riwayatPendaftaran) : 'Terdaftar: ' . $jmlTerdaftarSaya ?>
            </span>
        </div>
    </div>
</div>

<?php if ($flash): ?>
    <?php
    $fType = $flash['type'] ?? 'success';
    $fClass = match ($fType) {
        'success' => 'bg-emerald-50 border-emerald-200 text-emerald-800',
        'warning' => 'bg-amber-50 border-amber-200 text-amber-800',
        default   => 'bg-rose-50 border-rose-200 text-rose-700',
    };
    ?>
    <div class="mb-6 px-4 py-3.5 rounded-2xl border text-sm font-bold shadow-2xs <?= $fClass ?>">
        <?= htmlspecialchars($flash['text'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<?php if ($role === 'admin'): ?>
    <!-- FORM ADMIN TAMBAH / ATUR PENDAFTARAN -->
    <div class="bg-white rounded-2xl border border-slate-200/90 p-5 sm:p-6 mb-6 shadow-xs">
        <h3 class="text-base sm:text-lg font-extrabold text-slate-900 mb-1">Daftarkan Peserta Manual</h3>
        <p class="text-xs text-slate-500 mb-4">Tambahkan atau perbarui status pendaftaran peserta ke acara tertentu</p>

        <form method="POST" action="" class="grid grid-cols-1 md:grid-cols-12 gap-3.5 items-end">
            <input type="hidden" name="aksi" value="admin_tambah_daftar">

            <div class="md:col-span-5">
                <label class="block text-xs font-bold text-slate-700 mb-1">Pilih Acara</label>
                <select name="acara_id" required
                        class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/70 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                    <option value="">-- Pilih Acara --</option>
                    <?php foreach ($acaraTersedia as $ac): ?>
                        <option value="<?= (int) $ac['id'] ?>">
                            <?= htmlspecialchars($ac['judul'], ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="md:col-span-4">
                <label class="block text-xs font-bold text-slate-700 mb-1">Pilih Peserta</label>
                <select name="target_user_id" required
                        class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/70 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                    <option value="">-- Pilih Peserta --</option>
                    <?php foreach ($daftarPeserta as $usr): ?>
                        <option value="<?= (int) $usr['id'] ?>">
                            <?= htmlspecialchars($usr['name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($usr['nim_nik'] ?: '-', ENT_QUOTES, 'UTF-8') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="md:col-span-3 flex gap-2">
                <select name="status_pendaftaran"
                        class="w-full px-3 py-2.5 text-sm rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                    <option value="terdaftar">terdaftar</option>
                    <option value="menunggu">menunggu</option>
                    <option value="dibatalkan">dibatalkan</option>
                </select>
                <button type="submit"
                        class="px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-extrabold whitespace-nowrap transition cursor-pointer">
                    Simpan
                </button>
            </div>
        </form>
    </div>
<?php endif; ?>

<!-- KATALOG ACARA & TOMBOL PENDAFTARAN -->
<div class="bg-white rounded-2xl border border-slate-200/90 p-5 sm:p-6 mb-6 shadow-xs">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
        <div>
            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Katalog Acara UNWAHAS</h3>
            <p class="text-xs text-slate-500">Pantau ketersediaan kuota dan status pendaftaran tiap kegiatan</p>
        </div>
        <input type="text" id="cariKatalogAcara" onkeyup="filterKatalogAcara()"
               placeholder="Cari nama acara, lokasi, fakultas..."
               class="w-full sm:w-64 px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
    </div>

    <div id="gridKatalogAcara" class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
        <?php if (empty($acaraTersedia)): ?>
            <div class="col-span-full py-8 text-center text-sm text-slate-500">Belum ada acara tersedia.</div>
        <?php else: ?>
            <?php foreach ($acaraTersedia as $ac): ?>
                <?php
                $kuota = (int) ($ac['kuota'] ?? 0);
                $terdaftar = (int) ($ac['jml_terdaftar'] ?? 0);
                $kuotaPenuh = ($kuota > 0 && $terdaftar >= $kuota);
                $statusAcara = $ac['status'] ?? 'draft';
                $bisaDaftar = ($statusAcara === 'pendaftaran_dibuka' && !$kuotaPenuh);
                $statusUser = $ac['status_user'] ?? null;
                ?>
                <div class="acara-card rounded-2xl border border-slate-200/90 p-4 bg-slate-50/40 hover:bg-white hover:shadow-md hover:-translate-y-0.5 transition-all flex flex-col justify-between">
                    <div>
                        <div class="flex items-center justify-between gap-2 mb-2">
                            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200/70">
                                <?= htmlspecialchars(str_replace('_', ' ', $statusAcara), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <span class="text-xs font-bold text-slate-600">
                                <?= $terdaftar ?> / <?= $kuota > 0 ? $kuota : '∞' ?> peserta
                            </span>
                        </div>

                        <h4 class="text-sm sm:text-base font-extrabold text-slate-900 leading-snug">
                            <?= htmlspecialchars($ac['judul'], ENT_QUOTES, 'UTF-8') ?>
                        </h4>
                        <?php if (!empty($ac['deskripsi'])): ?>
                            <p class="text-xs text-slate-500 mt-1 line-clamp-2">
                                <?= htmlspecialchars($ac['deskripsi'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        <?php endif; ?>

                        <div class="mt-3 space-y-1 text-xs text-slate-600">
                            <div><span class="font-semibold text-slate-700">Jadwal:</span> <?= date('d M Y H:i', strtotime($ac['tanggal_mulai'])) ?></div>
                            <div><span class="font-semibold text-slate-700">Lokasi:</span> <?= htmlspecialchars($ac['lokasi'], ENT_QUOTES, 'UTF-8') ?></div>
                            <div><span class="font-semibold text-slate-700">Unit:</span> <?= htmlspecialchars($ac['fakultas'] ?: 'Universitas', ENT_QUOTES, 'UTF-8') ?></div>
                        </div>
                    </div>

                    <div class="mt-4 pt-3 border-t border-slate-200/80 flex items-center justify-between gap-2">
                        <?php if ($role === 'peserta'): ?>
                            <?php if ($statusUser === 'terdaftar'): ?>
                                <span class="px-3 py-1.5 rounded-xl bg-lime-300 text-emerald-950 text-xs font-extrabold">
                                    Sudah Terdaftar
                                </span>
                            <?php elseif ($bisaDaftar): ?>
                                <form method="POST" action="" class="w-full">
                                    <input type="hidden" name="aksi" value="daftar_acara">
                                    <input type="hidden" name="acara_id" value="<?= (int) $ac['id'] ?>">
                                    <button type="submit"
                                            class="w-full py-2 px-4 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-extrabold transition cursor-pointer">
                                        Daftar Sekarang
                                    </button>
                                </form>
                            <?php else: ?>
                                <span class="w-full text-center py-2 px-3 rounded-xl bg-slate-200/80 text-slate-600 text-xs font-bold">
                                    <?= $kuotaPenuh ? 'Kuota Penuh' : 'Pendaftaran Ditutup' ?>
                                </span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="text-xs text-slate-500 font-medium">ID Acara: #<?= (int) $ac['id'] ?></span>
                            <a href="<?= htmlspecialchars(baseUrl('admin/acara.php?acara_id=' . (int) $ac['id']), ENT_QUOTES, 'UTF-8') ?>"
                               class="px-3 py-1.5 rounded-xl bg-emerald-50 hover:bg-emerald-100 text-emerald-800 text-xs font-bold transition">
                                Kelola Acara
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<!-- TABEL RIWAYAT / DATA PENDAFTARAN -->
<div class="bg-white rounded-2xl border border-slate-200/90 p-5 sm:p-6 shadow-xs">
    <div class="mb-4">
        <h3 class="text-base sm:text-lg font-extrabold text-slate-900">
            <?= $role === 'admin' ? 'Daftar Seluruh Pendaftaran' : 'Riwayat Pendaftaran Saya' ?>
        </h3>
        <p class="text-xs text-slate-500">
            <?= $role === 'admin' ? 'Kelola status atau hapus data pendaftaran peserta' : 'Pantau status pendaftaran acara yang telah kamu ikuti' ?>
        </p>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-left border-collapse text-sm">
            <thead>
                <tr class="border-b border-slate-200 text-xs uppercase text-slate-500 bg-slate-50/90">
                    <?php if ($role === 'admin'): ?>
                        <th class="py-3 px-4">Peserta</th>
                        <th class="py-3 px-4">NIM / NIK</th>
                    <?php endif; ?>
                    <th class="py-3 px-4">Acara</th>
                    <th class="py-3 px-4">Jadwal Acara</th>
                    <th class="py-3 px-4">Status</th>
                    <th class="py-3 px-4 text-right">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                <?php if (empty($riwayatPendaftaran)): ?>
                    <tr>
                        <td colspan="<?= $role === 'admin' ? 6 : 4 ?>" class="py-7 px-4 text-center text-slate-500">
                            Belum ada data pendaftaran.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($riwayatPendaftaran as $rp): ?>
                        <?php $stDaftar = $rp['status_pendaftaran'] ?? 'terdaftar'; ?>
                        <tr class="hover:bg-emerald-50/40 transition">
                            <?php if ($role === 'admin'): ?>
                                <td class="py-3 px-4 font-bold text-slate-900">
                                    <?= htmlspecialchars($rp['nama_peserta'], ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td class="py-3 px-4 font-mono text-xs text-slate-600">
                                    <?= htmlspecialchars($rp['nim_nik'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                </td>
                            <?php endif; ?>
                            <td class="py-3 px-4 font-semibold text-slate-800">
                                <?= htmlspecialchars($rp['judul_acara'], ENT_QUOTES, 'UTF-8') ?>
                            </td>
                            <td class="py-3 px-4 text-slate-600 whitespace-nowrap">
                                <?= date('d M Y H:i', strtotime($rp['tanggal_mulai'])) ?>
                            </td>
                            <td class="py-3 px-4">
                                <span class="px-2.5 py-1 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200/70">
                                    <?= htmlspecialchars($stDaftar, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </td>
                            <td class="py-3 px-4 text-right whitespace-nowrap">
                                <?php if ($role === 'admin'): ?>
                                    <div class="inline-flex items-center gap-1.5">
                                        <form method="POST" action="" class="inline">
                                            <input type="hidden" name="aksi" value="admin_ubah_status">
                                            <input type="hidden" name="pendaftaran_id" value="<?= (int) $rp['id'] ?>">
                                            <select name="status_pendaftaran" onchange="this.form.submit()"
                                                    class="px-2 py-1 rounded-lg text-xs font-semibold border border-slate-300 bg-white cursor-pointer">
                                                <option value="terdaftar" <?= $stDaftar === 'terdaftar' ? 'selected' : '' ?>>terdaftar</option>
                                                <option value="menunggu" <?= $stDaftar === 'menunggu' ? 'selected' : '' ?>>menunggu</option>
                                                <option value="dibatalkan" <?= $stDaftar === 'dibatalkan' ? 'selected' : '' ?>>dibatalkan</option>
                                            </select>
                                        </form>
                                        <form method="POST" action="" class="inline" onsubmit="return confirm('Hapus data pendaftaran ini?');">
                                            <input type="hidden" name="aksi" value="admin_hapus_daftar">
                                            <input type="hidden" name="pendaftaran_id" value="<?= (int) $rp['id'] ?>">
                                            <button type="submit"
                                                    class="px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-bold transition cursor-pointer">
                                                Hapus
                                            </button>
                                        </form>
                                    </div>
                                <?php elseif ($stDaftar === 'terdaftar'): ?>
                                    <form method="POST" action="" class="inline" onsubmit="return confirm('Batalkan pendaftaran acara ini?');">
                                        <input type="hidden" name="aksi" value="batal_daftar">
                                        <input type="hidden" name="pendaftaran_id" value="<?= (int) $rp['id'] ?>">
                                        <button type="submit"
                                                class="px-3 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-bold transition cursor-pointer">
                                            Batalkan
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <span class="text-xs text-slate-400">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
function filterKatalogAcara() {
    const q = (document.getElementById('cariKatalogAcara')?.value || '').toLowerCase();
    const cards = document.querySelectorAll('#gridKatalogAcara .acara-card');
    cards.forEach(card => {
        card.style.display = card.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
}
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
