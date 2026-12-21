<?php
require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Dokumentasi';
$activeNav = 'dokumentasi';
$subLabel  = 'Unggah, lihat, & kelola foto dokumentasi kegiatan acara';

$maxFilesPerUpload = 5;

$selectedAcaraId = isset($_GET['acara_id']) ? (int) $_GET['acara_id'] : 0;
$activeTab       = 'dokumentasi';

$flashSuccess = '';
$flashError   = '';

// Ambil daftar acara
$acaraOptions = [];
$resOpts = mysqli_query($koneksi, "SELECT id, judul, tanggal_mulai, lokasi, status FROM acara ORDER BY id DESC");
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

// Folder penyimpanan dokumentasi: asset/dokumentasi
$uploadDirFs  = __DIR__ . '/../asset/dokumentasi';
$uploadDirWeb = 'asset/dokumentasi';
if (!is_dir($uploadDirFs)) {
    @mkdir($uploadDirFs, 0775, true);
}

// Proses unggah foto dokumentasi (maksimal 5 foto per unggah)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_dokumentasi') {
    $acaraPost = (int) ($_POST['acara_id'] ?? 0);
    if ($acaraPost <= 0 && $selectedAcaraId > 0) {
        $acaraPost = $selectedAcaraId;
    }

    $keterangan = trim((string) ($_POST['keterangan'] ?? ''));
    $keterangan = $keterangan !== '' ? mb_substr($keterangan, 0, 255) : null;
    $uid        = (int) ($_SESSION['user_id'] ?? 0);

    $allowedMime = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    $maxBytes = 5 * 1024 * 1024; // 5 MB per foto

    $uploadedCount = 0;
    $errors        = [];

    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    $postMaxBytes  = ini_get('post_max_size');
    $postMaxNum    = (int) $postMaxBytes;
    $unit          = strtoupper(substr((string) $postMaxBytes, -1));
    if ($unit === 'G') $postMaxNum *= 1024 * 1024 * 1024;
    elseif ($unit === 'M') $postMaxNum *= 1024 * 1024;
    elseif ($unit === 'K') $postMaxNum *= 1024;

    if ($contentLength > 0 && $postMaxNum > 0 && $contentLength > $postMaxNum) {
        $errors[] = "Ukuran total unggahan melebihi batas post_max_size PHP ({$postMaxBytes}). Kurangi jumlah/ukuran foto.";
    } elseif ($acaraPost <= 0) {
        $errors[] = 'Belum ada acara aktif yang dipilih. Buat atau pilih acara terlebih dahulu.';
    } elseif (!isset($_FILES['fotos']) || !is_array($_FILES['fotos']['name'])) {
        $errors[] = 'File foto tidak terkirim. Silakan pilih minimal 1 foto (maksimal 5 foto).';
    } else {
        $selectedIndices = [];
        foreach ($_FILES['fotos']['error'] as $idx => $errVal) {
            if ((int) $errVal !== UPLOAD_ERR_NO_FILE) {
                $selectedIndices[] = $idx;
            }
        }

        if (empty($selectedIndices)) {
            $errors[] = 'Silakan pilih minimal 1 foto dokumentasi (maksimal 5 foto).';
        } elseif (count($selectedIndices) > $maxFilesPerUpload) {
            $errors[] = "Maksimal {$maxFilesPerUpload} foto dalam satu kali unggah. Anda memilih " . count($selectedIndices) . " foto.";
        } else {
            if (!is_dir($uploadDirFs)) {
                @mkdir($uploadDirFs, 0775, true);
            }
            if (!is_writable($uploadDirFs)) {
                $errors[] = 'Folder asset/dokumentasi tidak dapat ditulisi oleh server.';
            } else {
                $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;

                foreach ($selectedIndices as $i) {
                    $errCode = (int) ($_FILES['fotos']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                    if ($errCode !== UPLOAD_ERR_OK) {
                        $errors[] = 'Gagal mengunggah salah satu file (kode error ' . $errCode . ').';
                        continue;
                    }

                    $tmpName  = $_FILES['fotos']['tmp_name'][$i] ?? '';
                    $size     = (int) ($_FILES['fotos']['size'][$i] ?? 0);
                    $origName = $_FILES['fotos']['name'][$i] ?? 'foto';

                    if (!is_uploaded_file($tmpName) || $size <= 0) {
                        $errors[] = "File '{$origName}' tidak valid.";
                        continue;
                    }
                    if ($size > $maxBytes) {
                        $errors[] = "Ukuran '{$origName}' melebihi batas 5 MB.";
                        continue;
                    }

                    $mime = '';
                    if ($finfo) {
                        $mime = (string) finfo_file($finfo, $tmpName);
                    } elseif (function_exists('mime_content_type')) {
                        $mime = (string) mime_content_type($tmpName);
                    }

                    if (!isset($allowedMime[$mime])) {
                        $errors[] = "Format '{$origName}' tidak didukung (gunakan JPG, PNG, atau WEBP).";
                        continue;
                    }

                    $ext      = $allowedMime[$mime];
                    $fileName = 'dok_' . $acaraPost . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(5)) . '.' . $ext;
                    $destFs   = $uploadDirFs . '/' . $fileName;
                    $destWeb  = $uploadDirWeb . '/' . $fileName;

                    if (!move_uploaded_file($tmpName, $destFs)) {
                        $errors[] = "Gagal memindahkan file '{$origName}' ke asset/dokumentasi.";
                        continue;
                    }

                    $stmtIns = mysqli_prepare(
                        $koneksi,
                        "INSERT INTO dokumentasi (acara_id, uploaded_by, file_path, keterangan) VALUES (?, ?, ?, ?)"
                    );
                    if ($stmtIns) {
                        mysqli_stmt_bind_param($stmtIns, 'iiss', $acaraPost, $uid, $destWeb, $keterangan);
                        if (mysqli_stmt_execute($stmtIns)) {
                            $uploadedCount++;
                        } else {
                            @unlink($destFs);
                            $errors[] = "Gagal menyimpan data '{$origName}' ke database.";
                        }
                        mysqli_stmt_close($stmtIns);
                    } else {
                        @unlink($destFs);
                        $errors[] = 'Query insert dokumentasi gagal disiapkan.';
                    }
                }

                if ($finfo) {
                    finfo_close($finfo);
                }

                if ($uploadedCount > 0) {
                    $ip     = $_SERVER['REMOTE_ADDR'] ?? null;
                    $logSql = "INSERT INTO log_aktivitas (user_id, aksi, deskripsi, ip_address) VALUES (?, 'UPLOAD_DOKUMENTASI', ?, ?)";
                    $stmtLog = mysqli_prepare($koneksi, $logSql);
                    if ($stmtLog) {
                        $desc = "Mengunggah {$uploadedCount} foto dokumentasi untuk acara ID #{$acaraPost}";
                        mysqli_stmt_bind_param($stmtLog, 'iss', $uid, $desc, $ip);
                        mysqli_stmt_execute($stmtLog);
                        mysqli_stmt_close($stmtLog);
                    }
                }
            }
        }
    }

    $_SESSION['flash_dok'] = [
        'uploaded' => $uploadedCount,
        'errors'   => $errors,
    ];
    $redirectUrl = baseUrl('admin/dokumentasi.php' . ($acaraPost > 0 ? '?acara_id=' . $acaraPost : ''));
    header('Location: ' . $redirectUrl);
    exit;
}

// Proses hapus foto dokumentasi
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'hapus_dokumentasi') {
    $dokId     = (int) ($_POST['dok_id'] ?? 0);
    $acaraPost = (int) ($_POST['acara_id'] ?? $selectedAcaraId);

    if ($dokId > 0) {
        $stmtGet = mysqli_prepare($koneksi, "SELECT file_path FROM dokumentasi WHERE id = ? LIMIT 1");
        $relPath = '';
        if ($stmtGet) {
            mysqli_stmt_bind_param($stmtGet, 'i', $dokId);
            mysqli_stmt_execute($stmtGet);
            $resGet = mysqli_stmt_get_result($stmtGet);
            if ($rowGet = mysqli_fetch_assoc($resGet)) {
                $relPath = (string) ($rowGet['file_path'] ?? '');
            }
            mysqli_stmt_close($stmtGet);
        }

        $stmtDel = mysqli_prepare($koneksi, "DELETE FROM dokumentasi WHERE id = ? LIMIT 1");
        if ($stmtDel) {
            mysqli_stmt_bind_param($stmtDel, 'i', $dokId);
            if (mysqli_stmt_execute($stmtDel) && mysqli_stmt_affected_rows($stmtDel) > 0) {
                if ($relPath !== '') {
                    $cleanRel = ltrim(str_replace(['..', '\\'], ['', '/'], $relPath), '/');
                    if (str_starts_with($cleanRel, 'asset/dokumentasi/')) {
                        $fullFile = __DIR__ . '/../' . $cleanRel;
                        if (is_file($fullFile)) {
                            @unlink($fullFile);
                        }
                    }
                }
                $_SESSION['flash_dok'] = [
                    'uploaded' => 0,
                    'deleted'  => true,
                    'errors'   => [],
                ];
            }
            mysqli_stmt_close($stmtDel);
        }
    }

    $redirectUrl = baseUrl('admin/dokumentasi.php' . ($acaraPost > 0 ? '?acara_id=' . $acaraPost : ''));
    header('Location: ' . $redirectUrl);
    exit;
}

if (isset($_SESSION['flash_dok'])) {
    $fd = $_SESSION['flash_dok'];
    unset($_SESSION['flash_dok']);
    if (!empty($fd['uploaded'])) {
        $flashSuccess = (int) $fd['uploaded'] . ' foto dokumentasi berhasil diunggah ke asset/dokumentasi.';
    } elseif (!empty($fd['deleted'])) {
        $flashSuccess = 'Foto dokumentasi berhasil dihapus.';
    }
    if (!empty($fd['errors'])) {
        $flashError = implode(' ', $fd['errors']);
    }
}

// Ambil daftar dokumentasi acara terpilih & kelompokkan jika user, waktu, dan keterangan sama
$dokumentasiGroups = [];
$totalFotoCount    = 0;

if ($selectedAcaraId > 0) {
    $sqlDok = "
        SELECT d.id, d.uploaded_by, d.file_path, d.keterangan, d.uploaded_at, u.name AS uploader_name
        FROM dokumentasi d
        LEFT JOIN users u ON u.id = d.uploaded_by
        WHERE d.acara_id = ?
        ORDER BY d.id DESC
    ";
    $stmtDok = mysqli_prepare($koneksi, $sqlDok);
    if ($stmtDok) {
        mysqli_stmt_bind_param($stmtDok, 'i', $selectedAcaraId);
        mysqli_stmt_execute($stmtDok);
        $resDok = mysqli_stmt_get_result($stmtDok);
        while ($rowDok = mysqli_fetch_assoc($resDok)) {
            $totalFotoCount++;
            $imgRel = ltrim(str_replace(['..', '\\'], ['', '/'], (string) ($rowDok['file_path'] ?? '')), '/');
            $imgUrl = baseUrl($imgRel);
            $tsDok  = !empty($rowDok['uploaded_at']) ? strtotime((string) $rowDok['uploaded_at']) : false;
            $waktuLabel = $tsDok ? date('d M Y H:i', $tsDok) : '-';
            $userLabel  = $rowDok['uploader_name'] ?: 'Admin';
            $ketLabel   = trim((string) ($rowDok['keterangan'] ?? '')) !== '' ? (string) $rowDok['keterangan'] : 'Dokumentasi Kegiatan';

            $groupKey = md5(
                (string) ($rowDok['uploaded_by'] ?? '0') . '|' .
                $userLabel . '|' .
                (string) ($rowDok['uploaded_at'] ?? '') . '|' .
                $ketLabel
            );

            if (!isset($dokumentasiGroups[$groupKey])) {
                $dokumentasiGroups[$groupKey] = [
                    'keterangan' => $ketLabel,
                    'waktu'      => $waktuLabel,
                    'uploader'   => $userLabel,
                    'items'      => [],
                ];
            }

            $dokumentasiGroups[$groupKey]['items'][] = [
                'id'      => (int) $rowDok['id'],
                'img_url' => $imgUrl,
            ];
        }
        mysqli_stmt_close($stmtDok);
    }
}

$dokumentasiGroups = array_values($dokumentasiGroups);

require_once __DIR__ . '/../header.php';
?>

<!-- KARTU HEADER ACARA -->
<div class="bg-white rounded-3xl border border-slate-200/90 p-5 sm:p-6 shadow-xs mb-6">
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 pb-4 border-b border-slate-100">
        <form method="GET" class="flex flex-col sm:flex-row sm:items-center gap-2.5 flex-1">
            <label for="acara_id" class="text-xs font-bold uppercase tracking-wider text-slate-500 shrink-0">
                Pilih Acara:
            </label>
            <select id="acara_id" name="acara_id" onchange="this.form.submit()"
                    class="w-full sm:max-w-md px-3.5 py-2 text-sm font-semibold rounded-xl border border-slate-300 bg-slate-50/70 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                <?php if (empty($acaraOptions)): ?>
                    <option value="0">Belum ada acara tersedia</option>
                <?php else: ?>
                    <?php foreach ($acaraOptions as $opt): ?>
                        <?php $tsMulai = !empty($opt['tanggal_mulai']) ? strtotime((string) $opt['tanggal_mulai']) : false; ?>
                        <option value="<?= (int) $opt['id'] ?>" <?= (int) $opt['id'] === $selectedAcaraId ? 'selected' : '' ?>>
                            <?= htmlspecialchars($opt['judul'], ENT_QUOTES, 'UTF-8') ?><?= $tsMulai ? ' (' . date('d M Y', $tsMulai) . ')' : '' ?>
                        </option>
                    <?php endforeach; ?>
                <?php endif; ?>
            </select>
        </form>

        <?php if ($selectedAcaraId > 0): ?>
            <a href="<?= htmlspecialchars(baseUrl('admin/daftar_hadir.php?acara_id=' . $selectedAcaraId . '&export=excel'), ENT_QUOTES, 'UTF-8') ?>"
               class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-600 active:scale-[0.99] text-white text-xs sm:text-sm font-bold shadow-sm shadow-emerald-700/20 transition self-start lg:self-auto">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                </svg>
                <span>Export Excel</span>
            </a>
        <?php endif; ?>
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

    <div id="clientDokAlert" class="hidden mt-4 px-4 py-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs sm:text-sm font-semibold"></div>

    <?php if ($acaraAktif): ?>
        <?php $tsAktif = !empty($acaraAktif['tanggal_mulai']) ? strtotime((string) $acaraAktif['tanggal_mulai']) : false; ?>
        <div class="mt-4">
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
                <span>Jadwal: <strong><?= $tsAktif ? htmlspecialchars(date('Y-m-d H:i', $tsAktif), ENT_QUOTES, 'UTF-8') : '-' ?></strong></span>
                <span>Lokasi: <strong><?= htmlspecialchars($acaraAktif['lokasi'] ?: '-', ENT_QUOTES, 'UTF-8') ?></strong></span>
                <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-teal-50 text-teal-800 font-bold border border-teal-200/70">
                    <?= $totalFotoCount ?> Foto Dokumentasi
                </span>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- PANEL 2 TAB: DAFTAR HADIR & DOKUMENTASI -->
<div class="bg-white rounded-3xl border border-slate-200/90 shadow-xs overflow-hidden">
    <div class="grid grid-cols-2 border-b border-slate-200 bg-slate-50/60 text-xs sm:text-sm font-bold">
        <a href="<?= htmlspecialchars(baseUrl('admin/daftar_hadir.php?acara_id=' . $selectedAcaraId . '&tab=daftar_hadir'), ENT_QUOTES, 'UTF-8') ?>"
           class="py-3.5 px-4 text-center text-slate-600 hover:text-emerald-800 hover:bg-emerald-50/60 border-b-2 border-transparent transition">
            Daftar Hadir
        </a>
        <a href="<?= htmlspecialchars(baseUrl('admin/dokumentasi.php?acara_id=' . $selectedAcaraId), ENT_QUOTES, 'UTF-8') ?>"
           class="py-3.5 px-4 text-center text-emerald-800 bg-white border-b-2 border-emerald-700 transition">
            Dokumentasi
        </a>
    </div>

    <div class="p-5 sm:p-7">
        <form action="<?= htmlspecialchars(baseUrl('admin/dokumentasi.php?acara_id=' . $selectedAcaraId), ENT_QUOTES, 'UTF-8') ?>"
              method="POST"
              enctype="multipart/form-data"
              id="formUploadDok"
              onsubmit="return validateUploadForm()"
              class="rounded-3xl border-2 border-dashed border-emerald-200 hover:border-emerald-400 bg-emerald-50/35 p-6 sm:p-8 text-center transition">
            <input type="hidden" name="action" value="upload_dokumentasi">
            <input type="hidden" name="acara_id" value="<?= $selectedAcaraId ?>">

            <div class="mx-auto w-14 h-14 rounded-2xl bg-emerald-100/80 text-emerald-700 flex items-center justify-center mb-3.5">
                <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12"/>
                </svg>
            </div>

            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">
                Unggah Foto Dokumentasi Acara
            </h3>
            <p class="text-xs sm:text-sm text-slate-500 mt-1 max-w-xl mx-auto">
                Klik <span class="font-bold text-emerald-800">+ Tambah Foto</span> untuk menambah slot foto (<span class="font-bold text-emerald-800">maksimal 5 foto</span> per unggah • JPG, PNG, WEBP • maks. 5 MB/foto).
            </p>

            <div class="mt-5 flex flex-col sm:flex-row items-stretch sm:items-center justify-center gap-2.5 max-w-2xl mx-auto">
                <input type="text"
                       name="keterangan"
                       maxlength="255"
                       placeholder="Keterangan foto (opsional)"
                       class="flex-1 px-4 py-2.5 text-sm rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">

                <button type="button"
                        id="btnTambahSlot"
                        onclick="addPhotoSlot()"
                        title="Tambah foto (maksimal 5)"
                        class="inline-flex items-center justify-center gap-1.5 px-4 py-2.5 rounded-xl bg-white hover:bg-emerald-50 disabled:opacity-40 text-emerald-800 text-sm font-extrabold border border-emerald-300 shadow-2xs transition cursor-pointer shrink-0">
                    <span class="text-base leading-none">+</span>
                    <span>Tambah Foto</span>
                </button>

                <button type="submit"
                        id="btnSimpanDok"
                        <?= $selectedAcaraId <= 0 ? 'disabled' : '' ?>
                        class="inline-flex items-center justify-center gap-1.5 px-5 py-2.5 rounded-xl bg-lime-400 hover:bg-lime-300 disabled:opacity-50 text-emerald-950 text-sm font-extrabold shadow-xs transition cursor-pointer shrink-0">
                    <span>Kirim Foto</span>
                </button>
            </div>

            <!-- Grid kartu slot foto (maksimal 5 slot) -->
            <div id="photoSlotsContainer" class="mt-6 max-w-3xl mx-auto grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 text-left"></div>
        </form>

        <!-- Galeri Dokumentasi Tersimpan -->
        <div class="mt-8">
            <div class="flex items-center justify-between gap-2 mb-4">
                <div>
                    <h4 class="font-extrabold text-slate-900 text-sm sm:text-base">Galeri Dokumentasi Acara</h4>
                    <p class="text-xs text-slate-500">Klik foto untuk melihat pratinjau di halaman ini; gunakan panah kiri/kanan jika ada beberapa foto dalam 1 unggahan</p>
                </div>
            </div>

            <?php if (empty($dokumentasiGroups)): ?>
                <div class="rounded-2xl border border-slate-100 bg-slate-50/60 py-12 px-4 text-center">
                    <div class="mx-auto w-11 h-11 rounded-2xl bg-slate-200/70 text-slate-400 flex items-center justify-center mb-2.5">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                        </svg>
                    </div>
                    <p class="text-xs sm:text-sm font-medium text-slate-500">
                        Belum ada foto dokumentasi untuk acara ini.
                    </p>
                </div>
            <?php else: ?>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                    <?php foreach ($dokumentasiGroups as $gIdx => $grp): ?>
                        <?php
                        $items     = $grp['items'];
                        $itemCount = count($items);
                        $ketDok    = $grp['keterangan'];
                        $metaDok   = $grp['waktu'] . ' • ' . $grp['uploader'];
                        ?>
                        <div class="group rounded-2xl border border-slate-200/90 bg-white overflow-hidden shadow-2xs hover:shadow-md transition flex flex-col">
                            <!-- Area Carousel / Gulir ke Samping -->
                            <div class="relative aspect-video bg-slate-100 overflow-hidden">
                                <div id="carouselTrack-<?= $gIdx ?>"
                                     data-index="0"
                                     data-count="<?= $itemCount ?>"
                                     class="flex h-full w-full transition-transform duration-300 ease-out">
                                    <?php foreach ($items as $pIdx => $it): ?>
                                        <button type="button"
                                                onclick="openCurrentGroupFoto(<?= $gIdx ?>, <?= $pIdx ?>)"
                                                class="w-full h-full shrink-0 block overflow-hidden cursor-pointer text-left">
                                            <img src="<?= htmlspecialchars($it['img_url'], ENT_QUOTES, 'UTF-8') ?>"
                                                 alt="<?= htmlspecialchars($ketDok, ENT_QUOTES, 'UTF-8') ?>"
                                                 class="w-full h-full object-cover">
                                        </button>
                                    <?php endforeach; ?>
                                </div>

                                <?php if ($itemCount > 1): ?>
                                    <button type="button"
                                            onclick="slideGroup(<?= $gIdx ?>, -1)"
                                            aria-label="Foto sebelumnya"
                                            class="absolute left-2 top-1/2 -translate-y-1/2 w-8 h-8 rounded-full bg-white/90 hover:bg-white text-slate-800 border border-slate-200/90 shadow-xs flex items-center justify-center text-sm font-extrabold transition cursor-pointer">
                                        ‹
                                    </button>
                                    <button type="button"
                                            onclick="slideGroup(<?= $gIdx ?>, 1)"
                                            aria-label="Foto berikutnya"
                                            class="absolute right-2 top-1/2 -translate-y-1/2 w-8 h-8 rounded-full bg-white/90 hover:bg-white text-slate-800 border border-slate-200/90 shadow-xs flex items-center justify-center text-sm font-extrabold transition cursor-pointer">
                                        ›
                                    </button>
                                    <span id="carouselBadge-<?= $gIdx ?>"
                                          class="absolute bottom-2 right-2 px-2 py-0.5 rounded-full bg-slate-900/75 text-white text-[10px] font-bold">
                                        1 / <?= $itemCount ?>
                                    </span>
                                <?php endif; ?>
                            </div>

                            <!-- Footer Kartu: Keterangan + Waktu & Username Sama + Hapus Foto Aktif -->
                            <div class="p-3.5 flex-1 flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <button type="button"
                                            id="carouselModalTrigger-<?= $gIdx ?>"
                                            onclick="openCurrentGroupFoto(<?= $gIdx ?>)"
                                            class="text-xs sm:text-sm font-bold text-slate-800 hover:text-emerald-700 truncate block text-left w-full cursor-pointer">
                                        <?= htmlspecialchars($ketDok, ENT_QUOTES, 'UTF-8') ?>
                                    </button>
                                    <p class="text-[11px] text-slate-500 mt-0.5 truncate">
                                        <?= htmlspecialchars($metaDok, ENT_QUOTES, 'UTF-8') ?>
                                    </p>
                                </div>

                                <form method="POST"
                                      action="<?= htmlspecialchars(baseUrl('admin/dokumentasi.php?acara_id=' . $selectedAcaraId), ENT_QUOTES, 'UTF-8') ?>"
                                      onsubmit="return confirm('Hapus foto yang sedang ditampilkan ini?');"
                                      class="shrink-0">
                                    <input type="hidden" name="action" value="hapus_dokumentasi">
                                    <input type="hidden" id="deleteDokId-<?= $gIdx ?>" name="dok_id" value="<?= (int) $items[0]['id'] ?>">
                                    <input type="hidden" name="acara_id" value="<?= $selectedAcaraId ?>">
                                    <button type="submit"
                                            title="Hapus foto aktif"
                                            class="inline-flex items-center justify-center w-8 h-8 rounded-lg text-rose-600 hover:bg-rose-50 hover:text-rose-700 transition cursor-pointer">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                                        </svg>
                                    </button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- MODAL LIHAT FOTO RAPI (TIDAK BUKA TAB BARU) -->
<div id="modalLihatFoto"
     onclick="if (event.target === this) closeFotoModal()"
     class="hidden fixed inset-0 z-50 bg-slate-900/55 backdrop-blur-xs p-4 sm:p-6 flex items-center justify-center">
    <div class="bg-white rounded-3xl max-w-2xl w-full overflow-hidden shadow-2xl border border-slate-200/90">
        <div class="px-5 py-4 bg-linear-to-r from-emerald-50/80 via-white to-teal-50/70 border-b border-slate-100 flex items-center justify-between gap-3">
            <div class="min-w-0">
                <span class="inline-block px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider bg-emerald-100/80 text-emerald-800 mb-1">
                    Pratinjau Dokumentasi
                </span>
                <h5 id="modalFotoTitle" class="text-sm sm:text-base font-extrabold text-slate-900 truncate">Dokumentasi</h5>
                <p id="modalFotoMeta" class="text-xs text-slate-500 truncate mt-0.5"></p>
            </div>
            <div class="flex items-center gap-1.5 shrink-0">
                <button type="button"
                        id="modalPrevBtn"
                        onclick="stepModalPhoto(-1)"
                        aria-label="Foto sebelumnya"
                        class="hidden w-9 h-9 rounded-xl bg-white hover:bg-slate-100 text-slate-700 border border-slate-200 font-extrabold flex items-center justify-center transition cursor-pointer">
                    ‹
                </button>
                <button type="button"
                        id="modalNextBtn"
                        onclick="stepModalPhoto(1)"
                        aria-label="Foto berikutnya"
                        class="hidden w-9 h-9 rounded-xl bg-white hover:bg-slate-100 text-slate-700 border border-slate-200 font-extrabold flex items-center justify-center transition cursor-pointer">
                    ›
                </button>
                <button type="button"
                        onclick="closeFotoModal()"
                        aria-label="Tutup"
                        class="w-9 h-9 rounded-xl bg-white hover:bg-slate-100 text-slate-600 border border-slate-200 font-bold flex items-center justify-center transition cursor-pointer">
                    ✕
                </button>
            </div>
        </div>
        <div class="p-4 sm:p-5 bg-slate-50/70">
            <div class="rounded-2xl overflow-hidden border border-slate-200/80 bg-white shadow-2xs flex items-center justify-center">
                <img id="modalFotoImg"
                     src=""
                     alt=""
                     onclick="stepModalPhoto(1)"
                     class="max-h-[62vh] w-full object-contain cursor-pointer">
            </div>
        </div>
    </div>
</div>

<script>
const MAX_FOTO_UPLOAD = 5;
const DOK_GROUPS = <?= json_encode($dokumentasiGroups, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

let ACTIVE_MODAL_GROUP = null;
let ACTIVE_MODAL_INDEX = 0;

function setGroupIndex(groupIdx, nextIdx) {
    const track = document.getElementById(`carouselTrack-${groupIdx}`);
    const grp = DOK_GROUPS[groupIdx];
    if (!track || !grp || !Array.isArray(grp.items) || !grp.items.length) return;

    const count = grp.items.length;
    const normalized = ((nextIdx % count) + count) % count;

    track.dataset.index = String(normalized);
    track.style.transform = `translateX(-${normalized * 100}%)`;

    const badge = document.getElementById(`carouselBadge-${groupIdx}`);
    if (badge) badge.textContent = `${normalized + 1} / ${count}`;

    const delInput = document.getElementById(`deleteDokId-${groupIdx}`);
    if (delInput && grp.items[normalized]) {
        delInput.value = String(grp.items[normalized].id);
    }
}

function slideGroup(groupIdx, delta) {
    const track = document.getElementById(`carouselTrack-${groupIdx}`);
    const grp = DOK_GROUPS[groupIdx];
    if (!track || !grp || !Array.isArray(grp.items) || grp.items.length <= 1) return;

    const cur = parseInt(track.dataset.index || '0', 10);
    setGroupIndex(groupIdx, cur + delta);
}

function openCurrentGroupFoto(groupIdx, explicitIdx = null) {
    const track = document.getElementById(`carouselTrack-${groupIdx}`);
    const grp = DOK_GROUPS[groupIdx];
    if (!grp || !Array.isArray(grp.items) || !grp.items.length) return;

    const idx = explicitIdx !== null
        ? explicitIdx
        : (track ? parseInt(track.dataset.index || '0', 10) : 0);

    ACTIVE_MODAL_GROUP = groupIdx;
    ACTIVE_MODAL_INDEX = idx;
    setGroupIndex(groupIdx, idx);
    renderModalFromGroup();
}

function stepModalPhoto(delta) {
    if (ACTIVE_MODAL_GROUP === null) return;
    const grp = DOK_GROUPS[ACTIVE_MODAL_GROUP];
    if (!grp || !Array.isArray(grp.items) || grp.items.length <= 1) return;

    const count = grp.items.length;
    ACTIVE_MODAL_INDEX = (ACTIVE_MODAL_INDEX + delta + count) % count;
    setGroupIndex(ACTIVE_MODAL_GROUP, ACTIVE_MODAL_INDEX);
    renderModalFromGroup();
}

function renderModalFromGroup() {
    const grp = DOK_GROUPS[ACTIVE_MODAL_GROUP];
    if (!grp || !Array.isArray(grp.items) || !grp.items.length) return;

    const item = grp.items[ACTIVE_MODAL_INDEX] || grp.items[0];
    const title = grp.keterangan + (grp.items.length > 1 ? ` (${ACTIVE_MODAL_INDEX + 1}/${grp.items.length})` : '');
    const meta = `${grp.waktu} • ${grp.uploader}`;

    const prevBtn = document.getElementById('modalPrevBtn');
    const nextBtn = document.getElementById('modalNextBtn');
    const hasMany = grp.items.length > 1;
    if (prevBtn) prevBtn.classList.toggle('hidden', !hasMany);
    if (nextBtn) nextBtn.classList.toggle('hidden', !hasMany);

    openFotoModal(item.img_url, title, meta);
}

function showClientDokError(msg) {
    const el = document.getElementById('clientDokAlert');
    if (!el) return;
    if (!msg) {
        el.classList.add('hidden');
        el.textContent = '';
        return;
    }
    el.textContent = msg;
    el.classList.remove('hidden');
}

function getAllSelectedFiles() {
    const inputs = document.querySelectorAll('#photoSlotsContainer input[type="file"]');
    const all = [];
    inputs.forEach(inp => {
        Array.from(inp.files || []).forEach(f => all.push(f));
    });
    return all;
}

function updateSlotControls() {
    const container = document.getElementById('photoSlotsContainer');
    const btnAdd = document.getElementById('btnTambahSlot');
    if (!container) return;

    const slots = container.querySelectorAll('.photo-slot');
    const totalFiles = getAllSelectedFiles().length;

    if (btnAdd) {
        btnAdd.disabled = slots.length >= MAX_FOTO_UPLOAD || totalFiles >= MAX_FOTO_UPLOAD;
    }

    slots.forEach((slot, idx) => {
        const badge = slot.querySelector('.slot-label');
        if (badge) badge.textContent = `Foto ${idx + 1}`;
        const btnRemove = slot.querySelector('.btn-remove-slot');
        if (btnRemove) {
            btnRemove.classList.toggle('hidden', slots.length <= 1);
        }
    });
}

function addPhotoSlot(openPicker = false) {
    const container = document.getElementById('photoSlotsContainer');
    if (!container) return;

    const currentSlots = container.querySelectorAll('.photo-slot').length;
    if (currentSlots >= MAX_FOTO_UPLOAD) {
        showClientDokError(`Maksimal ${MAX_FOTO_UPLOAD} foto dalam satu kali unggah.`);
        return;
    }

    showClientDokError('');

    const slot = document.createElement('div');
    slot.className = 'photo-slot relative rounded-2xl bg-white border border-emerald-200/90 hover:border-emerald-400 p-3 shadow-2xs transition flex flex-col justify-between gap-2.5';

    slot.innerHTML = `
        <div class="flex items-center justify-between gap-2">
            <span class="slot-label px-2 py-0.5 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-emerald-50 text-emerald-800 border border-emerald-200/70">Foto</span>
            <button type="button"
                    onclick="removePhotoSlot(this)"
                    title="Hapus slot"
                    class="btn-remove-slot hidden w-6 h-6 rounded-lg text-rose-600 hover:bg-rose-50 text-xs font-bold flex items-center justify-center transition cursor-pointer">
                ✕
            </button>
        </div>

        <label class="slot-dropzone rounded-xl border border-dashed border-emerald-200 hover:border-emerald-400 bg-emerald-50/40 p-3 flex flex-col items-center justify-center text-center cursor-pointer transition min-h-28">
            <div class="slot-thumb w-full h-20 rounded-lg flex flex-col items-center justify-center overflow-hidden text-emerald-700">
                <svg class="w-6 h-6 text-emerald-600/80 mb-1" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                </svg>
                <span class="slot-filename text-[11px] font-semibold text-slate-600 px-2 truncate max-w-full">Klik pilih gambar</span>
            </div>
            <input type="file"
                   name="fotos[]"
                   accept="image/jpeg,image/png,image/webp"
                   multiple
                   onchange="handleSlotFileChange(this)"
                   class="sr-only">
        </label>
    `;

    container.appendChild(slot);
    updateSlotControls();

    const fileInput = slot.querySelector('input[type="file"]');
    if (fileInput && openPicker) {
        fileInput.click();
    }
}

function removePhotoSlot(btn) {
    const slot = btn.closest('.photo-slot');
    if (slot) slot.remove();
    showClientDokError('');
    updateSlotControls();
}

function handleSlotFileChange(input) {
    const slot = input.closest('.photo-slot');
    if (!slot) return;

    const thumb = slot.querySelector('.slot-thumb');
    const files = Array.from(input.files || []);

    if (!files.length) {
        if (thumb) {
            thumb.innerHTML = `
                <svg class="w-6 h-6 text-emerald-600/80 mb-1" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                </svg>
                <span class="slot-filename text-[11px] font-semibold text-slate-600 px-2 truncate max-w-full">Klik pilih gambar</span>
            `;
        }
        updateSlotControls();
        return;
    }

    const labelText = files.length === 1 ? files[0].name : `${files.length} file dipilih`;

    if (thumb && files[0]) {
        const reader = new FileReader();
        reader.onload = (e) => {
            thumb.innerHTML = `
                <img src="${e.target?.result || ''}" alt="" class="w-full h-14 object-cover rounded-md">
                <span class="slot-filename text-[10px] font-semibold text-emerald-900 mt-1 px-1 truncate max-w-full">${labelText}</span>
            `;
        };
        reader.readAsDataURL(files[0]);
    }

    const total = getAllSelectedFiles().length;
    if (total > MAX_FOTO_UPLOAD) {
        showClientDokError(`Maksimal ${MAX_FOTO_UPLOAD} foto per sekali unggah. Saat ini ada ${total} file dipilih.`);
    } else {
        showClientDokError('');
    }
    updateSlotControls();
}

function validateUploadForm() {
    const allFiles = getAllSelectedFiles();
    if (!allFiles.length) {
        showClientDokError('Silakan pilih minimal 1 foto dokumentasi (maksimal 5 foto) terlebih dahulu.');
        return false;
    }
    if (allFiles.length > MAX_FOTO_UPLOAD) {
        showClientDokError(`Maksimal ${MAX_FOTO_UPLOAD} foto dalam satu kali unggah.`);
        return false;
    }
    return true;
}

function openFotoModal(src, title, meta) {
    const modal = document.getElementById('modalLihatFoto');
    const img = document.getElementById('modalFotoImg');
    const tEl = document.getElementById('modalFotoTitle');
    const mEl = document.getElementById('modalFotoMeta');
    if (!modal || !img) return;

    img.src = src || '';
    img.alt = title || 'Dokumentasi';
    if (tEl) tEl.textContent = title || 'Dokumentasi';
    if (mEl) mEl.textContent = meta || '';
    modal.classList.remove('hidden');
}

function closeFotoModal() {
    const modal = document.getElementById('modalLihatFoto');
    const img = document.getElementById('modalFotoImg');
    if (modal) modal.classList.add('hidden');
    if (img) img.src = '';
    ACTIVE_MODAL_GROUP = null;
    ACTIVE_MODAL_INDEX = 0;
}

document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') closeFotoModal();
});

document.addEventListener('DOMContentLoaded', () => {
    addPhotoSlot(false);
    const btnTambah = document.getElementById('btnTambahSlot');
    if (btnTambah) {
        btnTambah.onclick = () => addPhotoSlot(true);
    }
});
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>