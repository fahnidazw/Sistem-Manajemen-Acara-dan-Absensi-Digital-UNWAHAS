<?php
require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin', 'petugas']);

$role      = $_SESSION['role'] ?? 'petugas';
$pageTitle = 'Scan & Input Absensi Digital';
$activeNav = 'scan';
$subLabel  = 'Check-in peserta via kamera QR/barcode, scanner fisik, atau input manual';

$operatorId = (int) ($_SESSION['user_id'] ?? 0);
$flash      = null;

function catatLogAbsensi(mysqli $koneksi, int $userId, string $aksi, string $deskripsi): void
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

/**
 * Mencari data peserta & pendaftaran berdasarkan kode hasil scan atau input manual.
 * Mendukung format: NIM/NIK, kode_tiket/token/kode_pendaftaran jika ada, atau ID pendaftaran.
 */
function cariPendaftaranPeserta(mysqli $koneksi, int $acaraId, string $kodeInput): ?array
{
    $kodeTrim = trim($kodeInput);
    if ($kodeTrim === '' || $acaraId <= 0) {
        return null;
    }

    // Jika hasil scan berbentuk JSON atau URL dengan parameter kode/nim/token
    if (str_starts_with($kodeTrim, '{') && str_ends_with($kodeTrim, '}')) {
        $decoded = json_decode($kodeTrim, true);
        if (is_array($decoded)) {
            $kodeTrim = trim((string) ($decoded['nim_nik'] ?? $decoded['nim'] ?? $decoded['kode'] ?? $decoded['pendaftaran_id'] ?? $kodeTrim));
        }
    } elseif (filter_var($kodeTrim, FILTER_VALIDATE_URL)) {
        $parsedQuery = [];
        parse_str((string) parse_url($kodeTrim, PHP_URL_QUERY), $parsedQuery);
        if (!empty($parsedQuery['kode']) || !empty($parsedQuery['nim']) || !empty($parsedQuery['nim_nik'])) {
            $kodeTrim = trim((string) ($parsedQuery['kode'] ?? $parsedQuery['nim'] ?? $parsedQuery['nim_nik']));
        }
    }

    $numericId = ctype_digit($kodeTrim) ? (int) $kodeTrim : 0;

    $sql = "
        SELECT
            p.id AS pendaftaran_id,
            p.user_id,
            p.acara_id,
            p.status_pendaftaran,
            u.name AS nama_peserta,
            u.nim_nik,
            u.email
        FROM pendaftaran p
        INNER JOIN users u ON u.id = p.user_id
        WHERE p.acara_id = ?
          AND (
              u.nim_nik = ?
              OR (? > 0 AND (p.id = ? OR u.id = ?))
          )
        LIMIT 1
    ";

    $stmt = mysqli_prepare($koneksi, $sql);
    if (!$stmt) {
        return null;
    }

    mysqli_stmt_bind_param($stmt, 'isiii', $acaraId, $kodeTrim, $numericId, $numericId, $numericId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($res) ?: null;
    mysqli_stmt_close($stmt);

    return $row;
}

// Ambil daftar acara
$acaraList = [];
$sqlAcara = "SELECT id, judul, lokasi, tanggal_mulai, status FROM acara ORDER BY tanggal_mulai DESC";
if ($resAcara = mysqli_query($koneksi, $sqlAcara)) {
    while ($a = mysqli_fetch_assoc($resAcara)) {
        $acaraList[] = $a;
    }
}

$selectedAcaraId = (int) ($_GET['acara_id'] ?? ($_POST['acara_id'] ?? 0));
if ($selectedAcaraId <= 0 && !empty($acaraList)) {
    $selectedAcaraId = (int) $acaraList[0]['id'];
}

// Ambil daftar sesi untuk acara terpilih
$sesiList = [];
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
        while ($s = mysqli_fetch_assoc($resSesi)) {
            $sesiList[] = $s;
        }
        mysqli_stmt_close($stmtSesi);
    }
}

$selectedSesiId = (int) ($_GET['sesi_id'] ?? ($_POST['sesi_id'] ?? 0));
if ($selectedSesiId <= 0 && !empty($sesiList)) {
    foreach ($sesiList as $sItem) {
        if ((int) ($sItem['is_open'] ?? 0) === 1) {
            $selectedSesiId = (int) $sItem['id'];
            break;
        }
    }
    if ($selectedSesiId <= 0) {
        $selectedSesiId = (int) $sesiList[0]['id'];
    }
}

// Proses simpan absensi
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'catat_absensi') {
    $acaraId = (int) ($_POST['acara_id'] ?? 0);
    $sesiId  = (int) ($_POST['sesi_id'] ?? 0);
    $metode  = $_POST['metode'] ?? 'manual';
    $kodeRaw = trim($_POST['kode_peserta'] ?? '');

    $metodeValid = ['qr', 'barcode', 'manual'];
    if (!in_array($metode, $metodeValid, true)) {
        $metode = 'manual';
    }

    $sesiAktif = null;
    foreach ($sesiList as $sCheck) {
        if ((int) $sCheck['id'] === $sesiId) {
            $sesiAktif = $sCheck;
            break;
        }
    }

    if ($acaraId <= 0 || $sesiId <= 0 || !$sesiAktif) {
        $flash = ['type' => 'error', 'text' => 'Pilih acara dan sesi absensi yang valid terlebih dahulu.'];
    } elseif ((int) ($sesiAktif['is_open'] ?? 0) !== 1) {
        $flash = ['type' => 'error', 'text' => 'Sesi absensi ini sedang ditutup. Buka sesi terlebih dahulu di Manajemen Acara.'];
    } elseif ($kodeRaw === '') {
        $flash = ['type' => 'error', 'text' => 'Masukkan atau pindai NIM/NIK/ID peserta terlebih dahulu.'];
    } else {
        $peserta = cariPendaftaranPeserta($koneksi, $acaraId, $kodeRaw);
        if (!$peserta) {
            $flash = ['type' => 'error', 'text' => "Peserta dengan kode '{$kodeRaw}' tidak terdaftar pada acara ini."];
        } elseif (($peserta['status_pendaftaran'] ?? '') !== 'terdaftar') {
            $flash = ['type' => 'error', 'text' => "Status pendaftaran {$peserta['nama_peserta']} bukan 'terdaftar'."];
        } else {
            $pendaftaranId = (int) $peserta['pendaftaran_id'];

            // Cek apakah sudah absen pada sesi ini
            $stmtCek = mysqli_prepare(
                $koneksi,
                "SELECT id, waktu_absen FROM absensi WHERE pendaftaran_id = ? AND sesi_id = ? LIMIT 1"
            );
            $sudahAbsen = null;
            if ($stmtCek) {
                mysqli_stmt_bind_param($stmtCek, 'ii', $pendaftaranId, $sesiId);
                mysqli_stmt_execute($stmtCek);
                $sudahAbsen = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCek)) ?: null;
                mysqli_stmt_close($stmtCek);
            }

            if ($sudahAbsen) {
                $jamSudah = !empty($sudahAbsen['waktu_absen']) ? date('H:i:s', strtotime($sudahAbsen['waktu_absen'])) : '-';
                $flash = [
                    'type' => 'warning',
                    'text' => "{$peserta['nama_peserta']} ({$peserta['nim_nik']}) sudah tercatat hadir pada sesi ini pukul {$jamSudah}."
                ];
            } else {
                $statusHadir = 'hadir';
                $stmtIns = mysqli_prepare(
                    $koneksi,
                    "INSERT INTO absensi (pendaftaran_id, sesi_id, metode, status_kehadiran, dicatat_oleh)
                     VALUES (?, ?, ?, ?, ?)"
                );
                if ($stmtIns) {
                    mysqli_stmt_bind_param($stmtIns, 'iissi', $pendaftaranId, $sesiId, $metode, $statusHadir, $operatorId);
                    $ok = mysqli_stmt_execute($stmtIns);
                    mysqli_stmt_close($stmtIns);

                    if ($ok) {
                        catatLogAbsensi(
                            $koneksi,
                            $operatorId,
                            'CHECKIN_ABSENSI',
                            "Check-in {$peserta['nama_peserta']} ({$peserta['nim_nik']}) via {$metode} pada sesi #{$sesiId}"
                        );
                        $flash = [
                            'type' => 'success',
                            'text' => "Check-in berhasil: {$peserta['nama_peserta']} ({$peserta['nim_nik']}) • Metode: " . strtoupper($metode)
                        ];
                    } else {
                        $flash = ['type' => 'error', 'text' => 'Gagal menyimpan data absensi.'];
                    }
                }
            }
        }
    }
}

// Ambil riwayat check-in sesi aktif
$riwayatAbsensi = [];
if ($selectedAcaraId > 0 && $selectedSesiId > 0) {
    $stmtRiwayat = mysqli_prepare(
        $koneksi,
        "SELECT
            ab.id,
            ab.waktu_absen,
            ab.metode,
            ab.status_kehadiran,
            u.name AS nama_peserta,
            u.nim_nik,
            sa.nama_sesi
         FROM absensi ab
         INNER JOIN pendaftaran p ON p.id = ab.pendaftaran_id
         INNER JOIN users u ON u.id = p.user_id
         INNER JOIN sesi_absensi sa ON sa.id = ab.sesi_id
         WHERE p.acara_id = ? AND ab.sesi_id = ?
         ORDER BY ab.waktu_absen DESC, ab.id DESC
         LIMIT 50"
    );
    if ($stmtRiwayat) {
        mysqli_stmt_bind_param($stmtRiwayat, 'ii', $selectedAcaraId, $selectedSesiId);
        mysqli_stmt_execute($stmtRiwayat);
        $resRiwayat = mysqli_stmt_get_result($stmtRiwayat);
        while ($r = mysqli_fetch_assoc($resRiwayat)) {
            $riwayatAbsensi[] = $r;
        }
        mysqli_stmt_close($stmtRiwayat);
    }
}

// Hitung total pendaftar terdaftar di acara aktif
$totalTerdaftarAcara = 0;
if ($selectedAcaraId > 0) {
    $stmtTot = mysqli_prepare(
        $koneksi,
        "SELECT COUNT(*) AS jml FROM pendaftaran WHERE acara_id = ? AND status_pendaftaran = 'terdaftar'"
    );
    if ($stmtTot) {
        mysqli_stmt_bind_param($stmtTot, 'i', $selectedAcaraId);
        mysqli_stmt_execute($stmtTot);
        $rowTot = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtTot));
        $totalTerdaftarAcara = (int) ($rowTot['jml'] ?? 0);
        mysqli_stmt_close($stmtTot);
    }
}

$jumlahHadirSesi = count($riwayatAbsensi);
$persenHadirSesi = $totalTerdaftarAcara > 0 ? min(100, round(($jumlahHadirSesi / $totalTerdaftarAcara) * 100)) : 0;

$sesiTerpilihInfo = null;
foreach ($sesiList as $sInfo) {
    if ((int) $sInfo['id'] === $selectedSesiId) {
        $sesiTerpilihInfo = $sInfo;
        break;
    }
}

require_once __DIR__ . '/../header.php';
?>

<script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>

<style>
    @keyframes scanLaser {
        0%, 100% { top: 10%; opacity: 0.75; }
        50% { top: 86%; opacity: 1; }
    }
    .scanner-banner-bg {
        background-image:
            radial-gradient(circle at 14% 20%, rgba(163, 230, 53, 0.18) 0%, transparent 42%),
            radial-gradient(circle at 86% 78%, rgba(45, 212, 191, 0.24) 0%, transparent 45%),
            linear-gradient(125deg, #065f46 0%, #064e3b 50%, #115e59 100%);
    }
    .laser-line {
        animation: scanLaser 2.2s ease-in-out infinite;
    }
</style>

<!-- HERO BANNER SCANNER -->
<div class="scanner-banner-bg relative overflow-hidden rounded-3xl text-white p-6 sm:p-7 mb-6 shadow-xl border border-emerald-500/35">
    <svg class="pointer-events-none absolute inset-0 w-full h-full opacity-20" viewBox="0 0 900 220" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
        <circle cx="780" cy="48" r="76" fill="none" stroke="#a7f3d0" stroke-width="1.5" stroke-dasharray="6 6" class="anim-drift-slow"/>
        <rect x="650" y="120" width="64" height="64" rx="16" fill="#34d399" fill-opacity="0.18" transform="rotate(14 682 152)" class="anim-float-soft"/>
    </svg>

    <div class="relative z-10 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div>
            <span class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-white/10 border border-white/20 text-xs font-semibold text-lime-200">
                <span class="w-2 h-2 rounded-full bg-lime-300 animate-ping"></span>
                Live Check-In Console
            </span>
            <h2 class="text-2xl sm:text-3xl font-extrabold tracking-tight mt-2.5">
                Scan & Input Absensi Digital
            </h2>
            <p class="text-xs sm:text-sm text-emerald-100/90 mt-1 max-w-2xl">
                Pindai QR atau barcode KTM peserta lewat kamera, gunakan barcode reader, atau input manual NIM/NIK secara instan.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5 shrink-0">
            <span class="px-4 py-2 rounded-xl bg-slate-950/35 border border-white/15 text-xs font-bold text-lime-200">
                Hadir Sesi Ini: <?= $jumlahHadirSesi ?> / <?= $totalTerdaftarAcara ?> (<?= $persenHadirSesi ?>%)
            </span>
        </div>
    </div>
</div>

<!-- SELECTOR ACARA & SESI -->
<div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 mb-6 shadow-xs">
    <form method="GET" action="" class="grid grid-cols-1 md:grid-cols-12 gap-3.5 items-end">
        <div class="md:col-span-6">
            <label class="block text-xs font-bold text-slate-700 mb-1">Pilih Acara</label>
            <select name="acara_id" onchange="this.form.submit()"
                    class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/70 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                <?php if (empty($acaraList)): ?>
                    <option value="0">Belum ada acara tersedia</option>
                <?php else: ?>
                    <?php foreach ($acaraList as $ac): ?>
                        <option value="<?= (int) $ac['id'] ?>" <?= (int) $ac['id'] === $selectedAcaraId ? 'selected' : '' ?>>
                            <?= htmlspecialchars($ac['judul'], ENT_QUOTES, 'UTF-8') ?> (<?= date('d M Y', strtotime($ac['tanggal_mulai'])) ?>)
                        </option>
                    <?php endforeach; ?>
                <?php endif; ?>
            </select>
        </div>

        <div class="md:col-span-4">
            <label class="block text-xs font-bold text-slate-700 mb-1">Pilih Sesi Absensi</label>
            <select name="sesi_id" onchange="this.form.submit()"
                    class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/70 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                <?php if (empty($sesiList)): ?>
                    <option value="0">Belum ada sesi untuk acara ini</option>
                <?php else: ?>
                    <?php foreach ($sesiList as $s): ?>
                        <?php $buka = (int) ($s['is_open'] ?? 0) === 1; ?>
                        <option value="<?= (int) $s['id'] ?>" <?= (int) $s['id'] === $selectedSesiId ? 'selected' : '' ?>>
                            <?= htmlspecialchars($s['nama_sesi'], ENT_QUOTES, 'UTF-8') ?> — <?= $buka ? 'BUKA' : 'TUTUP' ?>
                        </option>
                    <?php endforeach; ?>
                <?php endif; ?>
            </select>
        </div>

        <div class="md:col-span-2 flex items-center justify-start md:justify-end">
            <?php if ($sesiTerpilihInfo): ?>
                <?php $isSesiBuka = (int) ($sesiTerpilihInfo['is_open'] ?? 0) === 1; ?>
                <span class="w-full text-center px-3 py-2.5 rounded-xl text-xs font-extrabold <?= $isSesiBuka ? 'bg-lime-300 text-emerald-950' : 'bg-rose-100 text-rose-700' ?>">
                    <?= $isSesiBuka ? 'SESI DIBUKA' : 'SESI DITUTUP' ?>
                </span>
            <?php endif; ?>
        </div>
    </form>
</div>

<?php if ($flash): ?>
    <?php
    $flashType = $flash['type'] ?? 'success';
    $flashClass = match ($flashType) {
        'success' => 'bg-emerald-50 border-emerald-200 text-emerald-800',
        'warning' => 'bg-amber-50 border-amber-200 text-amber-800',
        default   => 'bg-rose-50 border-rose-200 text-rose-700',
    };
    ?>
    <div id="flash-alert" data-flash-type="<?= htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8') ?>"
         class="mb-6 px-4 py-3.5 rounded-2xl border text-sm font-bold shadow-2xs <?= $flashClass ?>">
        <?= htmlspecialchars($flash['text'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<!-- AREA SCANNER KAMERA & FORM INPUT MANUAL -->
<div class="grid grid-cols-1 lg:grid-cols-12 gap-6 mb-6">
    <!-- Kamera Scanner QR / Barcode -->
    <div class="lg:col-span-6 bg-white rounded-2xl border border-slate-200/90 p-5 sm:p-6 shadow-xs flex flex-col justify-between">
        <div>
            <div class="flex items-center justify-between gap-2 mb-3">
                <div>
                    <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Kamera Scan QR / Barcode</h3>
                    <p class="text-xs text-slate-500">Arahkan kode QR atau barcode KTM peserta ke frame kamera</p>
                </div>
                <span class="px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-800 text-[11px] font-bold border border-emerald-200/70">
                    Camera Live
                </span>
            </div>

            <div class="relative rounded-2xl overflow-hidden bg-slate-950 border border-slate-800 min-h-[260px] flex items-center justify-center">
                <div id="qr-reader" class="w-full"></div>
                <div id="qr-placeholder" class="text-center p-6 text-slate-300">
                    <div class="w-12 h-12 mx-auto mb-2.5 rounded-2xl bg-emerald-500/20 border border-emerald-400/30 flex items-center justify-center text-lime-300 font-extrabold text-lg anim-float-soft">
                        QR
                    </div>
                    <p class="text-xs font-semibold text-white">Kamera belum aktif</p>
                    <p class="text-[11px] text-slate-400 mt-1">Klik tombol "Mulai Kamera" di bawah untuk memindai QR/Barcode.</p>
                </div>
                <div id="scanner-laser" class="hidden pointer-events-none absolute inset-x-8 h-0.5 bg-lime-300 shadow-[0_0_12px_#bef264] laser-line"></div>
            </div>
        </div>

        <div class="mt-4 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <button type="button" id="btn-start-cam" onclick="startQrCamera()"
                            class="px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-bold transition cursor-pointer">
                        Mulai Kamera
                    </button>
                    <button type="button" id="btn-stop-cam" onclick="stopQrCamera()" disabled
                            class="px-4 py-2 rounded-xl bg-slate-200 hover:bg-slate-300 disabled:opacity-45 text-slate-800 text-xs font-bold transition cursor-pointer">
                        Stop
                    </button>
                </div>

                <label class="inline-flex items-center gap-2 text-xs font-semibold text-slate-700 cursor-pointer">
                    <input type="checkbox" id="auto-submit-scan" checked class="rounded text-emerald-700 focus:ring-emerald-600">
                    <span>Auto-submit saat terdeteksi</span>
                </label>
            </div>
            <div id="last-scan-info" class="text-[11px] text-slate-500">
                Hasil scan terakhir: <span class="font-semibold text-slate-700">-</span>
            </div>
        </div>
    </div>

    <!-- Form Input Cepat / Barcode USB / Manual -->
    <div class="lg:col-span-6 bg-white rounded-2xl border border-slate-200/90 p-5 sm:p-6 shadow-xs flex flex-col justify-between">
        <div>
            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Input Cepat & Barcode Scanner</h3>
            <p class="text-xs text-slate-500 mb-4">Cocok untuk barcode reader USB/Bluetooth maupun input manual NIM/NIK</p>

            <form id="form-absensi-cepat" method="POST" action="" class="space-y-4">
                <input type="hidden" name="aksi" value="catat_absensi">
                <input type="hidden" name="acara_id" value="<?= $selectedAcaraId ?>">
                <input type="hidden" name="sesi_id" value="<?= $selectedSesiId ?>">

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Metode Pencatatan</label>
                    <div class="grid grid-cols-3 gap-2">
                        <label class="flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl border border-slate-300 has-[:checked]:bg-emerald-700 has-[:checked]:text-white has-[:checked]:border-emerald-700 text-xs font-bold text-slate-700 cursor-pointer transition">
                            <input type="radio" name="metode" value="manual" checked class="sr-only">
                            <span>Manual</span>
                        </label>
                        <label class="flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl border border-slate-300 has-[:checked]:bg-emerald-700 has-[:checked]:text-white has-[:checked]:border-emerald-700 text-xs font-bold text-slate-700 cursor-pointer transition">
                            <input type="radio" name="metode" value="qr" class="sr-only">
                            <span>QR Code</span>
                        </label>
                        <label class="flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl border border-slate-300 has-[:checked]:bg-emerald-700 has-[:checked]:text-white has-[:checked]:border-emerald-700 text-xs font-bold text-slate-700 cursor-pointer transition">
                            <input type="radio" name="metode" value="barcode" class="sr-only">
                            <span>Barcode</span>
                        </label>
                    </div>
                </div>

                <div>
                    <div class="flex items-center justify-between mb-1">
                        <label for="kode_peserta" class="text-xs font-bold text-slate-700">NIM / NIK / ID Pendaftaran *</label>
                        <button type="button" onclick="clearKodeInput()" class="text-[11px] font-bold text-emerald-700 hover:underline cursor-pointer">
                            Bersihkan
                        </button>
                    </div>
                    <input type="text" id="kode_peserta" name="kode_peserta" required autofocus autocomplete="off"
                           placeholder="Ketik atau scan NIM/NIK peserta lalu tekan Enter..."
                           class="w-full px-4 py-3 text-sm font-semibold rounded-xl border border-slate-300 bg-slate-50/70 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                </div>

                <button type="submit"
                        class="w-full py-3 rounded-xl bg-emerald-700 hover:bg-emerald-600 active:scale-[0.99] text-white text-sm font-extrabold shadow-sm transition cursor-pointer">
                    Catat Kehadiran Sekarang
                </button>
            </form>
        </div>

        <div class="mt-5 p-3.5 rounded-2xl bg-emerald-50/70 border border-emerald-200/70 text-xs text-emerald-950">
            <div class="font-bold">Tips Cepat Panitia:</div>
            <p class="text-[11px] text-emerald-900/85 mt-0.5 leading-relaxed">
                Pastikan sesi absensi berstatus <span class="font-bold">BUKA</span> dan peserta sudah terdaftar pada acara terpilih agar check-in otomatis tercatat tanpa duplikat.
            </p>
        </div>
    </div>
</div>

<!-- RIWAYAT CHECK-IN SESI AKTIF -->
<div class="bg-white rounded-2xl border border-slate-200/90 p-5 sm:p-6 shadow-xs">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
        <div>
            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Riwayat Check-In Sesi Aktif</h3>
            <p class="text-xs text-slate-500">Daftar peserta yang sudah tercatat hadir pada sesi terpilih</p>
        </div>
        <input type="text" id="cariRiwayatAbsen" onkeyup="filterRiwayatAbsen()"
               placeholder="Cari nama, NIM/NIK, metode..."
               class="w-full sm:w-64 px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
    </div>

    <div class="overflow-x-auto">
        <table id="tabelRiwayatAbsen" class="w-full text-left border-collapse text-sm">
            <thead>
                <tr class="border-b border-slate-200 text-xs uppercase text-slate-500 bg-slate-50/90">
                    <th class="py-3 px-4">Waktu</th>
                    <th class="py-3 px-4">Peserta</th>
                    <th class="py-3 px-4">NIM / NIK</th>
                    <th class="py-3 px-4">Sesi</th>
                    <th class="py-3 px-4">Metode</th>
                    <th class="py-3 px-4">Status</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                <?php if (empty($riwayatAbsensi)): ?>
                    <tr>
                        <td colspan="6" class="py-7 px-4 text-center text-slate-500">Belum ada peserta yang check-in pada sesi ini.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($riwayatAbsensi as $row): ?>
                        <tr class="hover:bg-emerald-50/40 transition">
                            <td class="py-3 px-4 text-slate-600 whitespace-nowrap font-medium">
                                <?= !empty($row['waktu_absen']) ? date('d M Y H:i:s', strtotime($row['waktu_absen'])) : '-' ?>
                            </td>
                            <td class="py-3 px-4 font-bold text-slate-900">
                                <?= htmlspecialchars($row['nama_peserta'], ENT_QUOTES, 'UTF-8') ?>
                            </td>
                            <td class="py-3 px-4 text-slate-600 font-mono text-xs">
                                <?= htmlspecialchars($row['nim_nik'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                            </td>
                            <td class="py-3 px-4 text-slate-600">
                                <?= htmlspecialchars($row['nama_sesi'], ENT_QUOTES, 'UTF-8') ?>
                            </td>
                            <td class="py-3 px-4">
                                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold uppercase bg-slate-100 text-slate-700">
                                    <?= htmlspecialchars($row['metode'] ?: 'manual', ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </td>
                            <td class="py-3 px-4">
                                <span class="px-2.5 py-1 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200/70">
                                    <?= htmlspecialchars($row['status_kehadiran'] ?: 'hadir', ENT_QUOTES, 'UTF-8') ?>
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
let html5QrInstance = null;
let isScanningActive = false;
let lastDecodedText = '';
let lastDecodedTime = 0;

function playFeedbackTone(type) {
    try {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return;
        const ctx = new AudioCtx();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.value = type === 'success' ? 880 : 330;
        gain.gain.value = 0.08;
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.start();
        setTimeout(() => {
            osc.stop();
            ctx.close();
        }, 140);
    } catch (e) {}
}

(function initFlashFeedback() {
    const alertEl = document.getElementById('flash-alert');
    if (!alertEl) return;
    const fType = alertEl.getAttribute('data-flash-type');
    if (fType === 'success') {
        playFeedbackTone('success');
        if (navigator.vibrate) navigator.vibrate(120);
    } else if (fType === 'error' || fType === 'warning') {
        playFeedbackTone('error');
        if (navigator.vibrate) navigator.vibrate([70, 50, 70]);
    }
})();

function selectMetodeRadio(val) {
    const radio = document.querySelector(`#form-absensi-cepat input[name="metode"][value="${val}"]`);
    if (radio) radio.checked = true;
}

function submitKodeAbsensi(kode, metode = 'qr') {
    const input = document.getElementById('kode_peserta');
    const form = document.getElementById('form-absensi-cepat');
    if (!input || !form) return;
    selectMetodeRadio(metode);
    input.value = kode.trim();
    form.submit();
}

async function startQrCamera() {
    if (isScanningActive) return;
    if (typeof Html5Qrcode === 'undefined') {
        alert('Library kamera html5-qrcode gagal dimuat. Periksa koneksi internet atau gunakan input manual.');
        return;
    }

    const placeholder = document.getElementById('qr-placeholder');
    const laser = document.getElementById('scanner-laser');
    const btnStart = document.getElementById('btn-start-cam');
    const btnStop = document.getElementById('btn-stop-cam');

    try {
        if (!html5QrInstance) {
            html5QrInstance = new Html5Qrcode('qr-reader');
        }
        if (placeholder) placeholder.classList.add('hidden');
        if (laser) laser.classList.remove('hidden');

        await html5QrInstance.start(
            { facingMode: 'environment' },
            { fps: 10, qrbox: { width: 220, height: 220 } },
            (decodedText) => {
                const now = Date.now();
                const cleanText = String(decodedText || '').trim();
                if (!cleanText) return;
                if (cleanText === lastDecodedText && (now - lastDecodedTime) < 2500) return;

                lastDecodedText = cleanText;
                lastDecodedTime = now;

                const infoEl = document.getElementById('last-scan-info');
                if (infoEl) {
                    infoEl.innerHTML = `Hasil scan terakhir: <span class="font-bold text-emerald-700">${cleanText}</span>`;
                }

                const autoSubmit = document.getElementById('auto-submit-scan')?.checked ?? true;
                const input = document.getElementById('kode_peserta');
                selectMetodeRadio('qr');
                if (input) input.value = cleanText;

                playFeedbackTone('success');
                if (autoSubmit) {
                    stopQrCamera().finally(() => {
                        document.getElementById('form-absensi-cepat')?.submit();
                    });
                }
            },
            () => {}
        );

        isScanningActive = true;
        if (btnStart) btnStart.disabled = true;
        if (btnStop) btnStop.disabled = false;
    } catch (err) {
        if (laser) laser.classList.add('hidden');
        if (placeholder) placeholder.classList.remove('hidden');
        alert('Tidak dapat mengakses kamera. Pastikan izin kamera diizinkan di browser.');
    }
}

async function stopQrCamera() {
    const laser = document.getElementById('scanner-laser');
    const placeholder = document.getElementById('qr-placeholder');
    const btnStart = document.getElementById('btn-start-cam');
    const btnStop = document.getElementById('btn-stop-cam');

    if (html5QrInstance && isScanningActive) {
        try {
            await html5QrInstance.stop();
            await html5QrInstance.clear();
        } catch (e) {}
    }
    isScanningActive = false;
    if (laser) laser.classList.add('hidden');
    if (placeholder) placeholder.classList.remove('hidden');
    if (btnStart) btnStart.disabled = false;
    if (btnStop) btnStop.disabled = true;
}

function clearKodeInput() {
    const input = document.getElementById('kode_peserta');
    if (input) {
        input.value = '';
        input.focus();
    }
}

function filterRiwayatAbsen() {
    const q = (document.getElementById('cariRiwayatAbsen')?.value || '').toLowerCase();
    const rows = document.querySelectorAll('#tabelRiwayatAbsen tbody tr');
    rows.forEach(row => {
        if (row.children.length === 1) return;
        row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
}
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
