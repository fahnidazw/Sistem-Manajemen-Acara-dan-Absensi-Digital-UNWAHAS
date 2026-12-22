<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/auth_helper.php';

const QR_ROTATION_SECONDS = 5;
const FORM_TICKET_TTL_SECONDS = 900; // 15 menit untuk mengisi form setelah scan berhasil

function absenTableExists(mysqli $koneksi, string $table): bool
{
    $esc = mysqli_real_escape_string($koneksi, $table);
    $res = mysqli_query($koneksi, "SHOW TABLES LIKE '{$esc}'");
    return $res && mysqli_num_rows($res) > 0;
}

function absenGetSecretKey(mysqli $koneksi): string
{
    $dbName = '';
    if ($resDb = mysqli_query($koneksi, "SELECT DATABASE() AS dbname")) {
        if ($rDb = mysqli_fetch_assoc($resDb)) {
            $dbName = (string) ($rDb['dbname'] ?? '');
        }
    }
    $refFile = realpath(__DIR__ . '/admin/ruang_absensi.php') ?: (__DIR__ . '/admin/ruang_absensi.php');
    return hash('sha256', 'HADIRA_UNWAHAS_QR_5S|' . $refFile . '|' . $dbName);
}

function absenVerifyQrToken(mysqli $koneksi, int $acaraId, int $slot, string $token): bool
{
    if ($acaraId <= 0 || $slot <= 0 || $token === '') {
        return false;
    }

    $nowSlot = (int) floor(time() / QR_ROTATION_SECONDS);
    if ($slot < ($nowSlot - 2) || $slot > ($nowSlot + 1)) {
        return false;
    }

    $secret   = absenGetSecretKey($koneksi);
    $expected = substr(hash_hmac('sha256', $acaraId . ':' . $slot, $secret), 0, 16);
    return hash_equals($expected, $token);
}

function absenIssueFormTicket(int $acaraId): string
{
    if (!isset($_SESSION['hadira_form_tickets']) || !is_array($_SESSION['hadira_form_tickets'])) {
        $_SESSION['hadira_form_tickets'] = [];
    }

    $now = time();
    foreach ($_SESSION['hadira_form_tickets'] as $k => $t) {
        if (!is_array($t) || (($t['expires_at'] ?? 0) < $now) || !empty($t['used'])) {
            unset($_SESSION['hadira_form_tickets'][$k]);
        }
    }

    $ticketId = bin2hex(random_bytes(16));
    $_SESSION['hadira_form_tickets'][$ticketId] = [
        'acara_id'   => $acaraId,
        'expires_at' => $now + FORM_TICKET_TTL_SECONDS,
        'used'       => false,
    ];

    return $ticketId;
}

function absenHasValidFormTicket(int $acaraId, string $ticketId): bool
{
    if ($acaraId <= 0 || $ticketId === '') {
        return false;
    }
    $tickets = $_SESSION['hadira_form_tickets'] ?? [];
    if (!is_array($tickets) || !isset($tickets[$ticketId]) || !is_array($tickets[$ticketId])) {
        return false;
    }
    $t = $tickets[$ticketId];
    if (!empty($t['used'])) {
        return false;
    }
    if ((int) ($t['acara_id'] ?? 0) !== $acaraId) {
        return false;
    }
    if ((int) ($t['expires_at'] ?? 0) < time()) {
        return false;
    }
    return true;
}

function absenConsumeFormTicket(string $ticketId): void
{
    if ($ticketId !== '' && isset($_SESSION['hadira_form_tickets'][$ticketId])) {
        $_SESSION['hadira_form_tickets'][$ticketId]['used'] = true;
    }
}

function absenGetOrCreateSesi(mysqli $koneksi, int $acaraId): int
{
    if (!absenTableExists($koneksi, 'sesi_absensi') || $acaraId <= 0) {
        return 0;
    }

    $stmt = mysqli_prepare(
        $koneksi,
        "SELECT id FROM sesi_absensi WHERE acara_id = ? ORDER BY is_open DESC, id ASC LIMIT 1"
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $acaraId);
        mysqli_stmt_execute($stmt);
        $r = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (!empty($r['id'])) {
            return (int) $r['id'];
        }
    }

    $namaSesi = 'Sesi Utama';
    $stmtIns  = mysqli_prepare(
        $koneksi,
        "INSERT INTO sesi_absensi (acara_id, nama_sesi, waktu_buka, waktu_tutup, is_open)
         VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 6 HOUR), 1)"
    );
    if ($stmtIns) {
        mysqli_stmt_bind_param($stmtIns, 'is', $acaraId, $namaSesi);
        mysqli_stmt_execute($stmtIns);
        $newId = (int) mysqli_insert_id($koneksi);
        mysqli_stmt_close($stmtIns);
        return $newId;
    }

    return 0;
}

/**
 * Cari pendaftaran_id yang belum dipakai pada sesi_absensi_id tertentu.
 * Jika semua baris pendaftaran sudah dipakai di sesi ini, kembalikan pendaftaran_id
 * milik acara ini (atau pertama yang ada) agar bisa ditangani tanpa bentrok fatal.
 */
function absenResolvePendaftaranIdForSesi(mysqli $koneksi, int $acaraId, int $sesiId, string $nimId): int
{
    if (!absenTableExists($koneksi, 'pendaftaran')) {
        return 0;
    }

    $usedIds = [];
    $stmtUsed = mysqli_prepare($koneksi, "SELECT pendaftaran_id FROM absensi WHERE sesi_absensi_id = ?");
    if ($stmtUsed) {
        mysqli_stmt_bind_param($stmtUsed, 'i', $sesiId);
        mysqli_stmt_execute($stmtUsed);
        $resUsed = mysqli_stmt_get_result($stmtUsed);
        while ($ru = mysqli_fetch_assoc($resUsed)) {
            if (!empty($ru['pendaftaran_id'])) {
                $usedIds[(int) $ru['pendaftaran_id']] = true;
            }
        }
        mysqli_stmt_close($stmtUsed);
    }

    $notInSql = '';
    if (!empty($usedIds)) {
        $notInSql = ' AND id NOT IN (' . implode(',', array_map('intval', array_keys($usedIds))) . ')';
    }

    // 1. Cek kecocokan NIM/ID di acara ini yang belum dipakai di sesi ini
    if ($nimId !== '') {
        $stmt = mysqli_prepare(
            $koneksi,
            "SELECT id FROM pendaftaran WHERE acara_id = ? AND (nim_nik = ? OR CAST(id AS CHAR) = ?){$notInSql} ORDER BY id ASC LIMIT 1"
        );
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'iss', $acaraId, $nimId, $nimId);
            mysqli_stmt_execute($stmt);
            $r = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);
            if (!empty($r['id'])) {
                return (int) $r['id'];
            }
        }
    }

    // 2. Pendaftaran lain pada acara ini yang belum dipakai di sesi ini
    $stmtAc = mysqli_prepare(
        $koneksi,
        "SELECT id FROM pendaftaran WHERE acara_id = ?{$notInSql} ORDER BY id ASC LIMIT 1"
    );
    if ($stmtAc) {
        mysqli_stmt_bind_param($stmtAc, 'i', $acaraId);
        mysqli_stmt_execute($stmtAc);
        $rAc = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAc));
        mysqli_stmt_close($stmtAc);
        if (!empty($rAc['id'])) {
            return (int) $rAc['id'];
        }
    }

    // 3. Pendaftaran mana pun yang belum dipakai di sesi ini
    $sqlAny = "SELECT id FROM pendaftaran" . (!empty($usedIds) ? ' WHERE id NOT IN (' . implode(',', array_map('intval', array_keys($usedIds))) . ')' : '') . " ORDER BY id ASC LIMIT 1";
    if ($resAny = mysqli_query($koneksi, $sqlAny)) {
        if ($rAny = mysqli_fetch_assoc($resAny)) {
            return (int) $rAny['id'];
        }
    }

    // 4. Fallback terakhir: pendaftaran pertama di acara atau tabel
    $stmtFb = mysqli_prepare($koneksi, "SELECT id FROM pendaftaran WHERE acara_id = ? ORDER BY id ASC LIMIT 1");
    if ($stmtFb) {
        mysqli_stmt_bind_param($stmtFb, 'i', $acaraId);
        mysqli_stmt_execute($stmtFb);
        $rFb = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtFb));
        mysqli_stmt_close($stmtFb);
        if (!empty($rFb['id'])) {
            return (int) $rFb['id'];
        }
    }

    if ($resGlob = mysqli_query($koneksi, "SELECT id FROM pendaftaran ORDER BY id ASC LIMIT 1")) {
        if ($rG = mysqli_fetch_assoc($resGlob)) {
            return (int) $rG['id'];
        }
    }

    return 0;
}

function absenPackCatatan(array $meta): string
{
    $cleanMeta = [];
    foreach ($meta as $k => $v) {
        if ($v !== null && $v !== '') {
            $cleanMeta[$k] = $v;
        }
    }
    return 'ABS_META:' . json_encode($cleanMeta, JSON_UNESCAPED_UNICODE);
}

$acaraId    = (int) ($_GET['acara_id'] ?? $_POST['acara_id'] ?? 0);
$slot       = (int) ($_GET['slot'] ?? $_POST['slot'] ?? 0);
$token      = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
$formTicket = trim((string) ($_POST['form_ticket'] ?? ''));

$acara = null;
if ($acaraId > 0 && absenTableExists($koneksi, 'acara')) {
    $stmtAc = mysqli_prepare($koneksi, "SELECT * FROM acara WHERE id = ? LIMIT 1");
    if ($stmtAc) {
        mysqli_stmt_bind_param($stmtAc, 'i', $acaraId);
        mysqli_stmt_execute($stmtAc);
        $acara = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAc));
        mysqli_stmt_close($stmtAc);
    }
}

$asalPeserta = trim((string) ($_POST['asal_peserta'] ?? 'unwahas'));
if (!in_array($asalPeserta, ['unwahas', 'luar_kampus'], true)) {
    $asalPeserta = 'unwahas';
}
$nimId         = trim((string) ($_POST['nim_id'] ?? ''));
$namaLengkap   = trim((string) ($_POST['nama_lengkap'] ?? ''));
$instansiProdi = trim((string) ($_POST['instansi_prodi'] ?? ''));
$noHp          = trim((string) ($_POST['no_hp'] ?? ''));
$ttdDataUrl    = trim((string) ($_POST['tanda_tangan'] ?? ''));

$errorMsg      = '';
$berhasilAbs   = false;
$formDiizinkan = false;

if ($acara !== null) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!absenHasValidFormTicket($acaraId, $formTicket)) {
            $errorMsg = 'Sesi pengisian form sudah berakhir atau sudah dikirim. Silakan scan ulang QR terbaru di layar acara.';
        } elseif ($nimId === '' || $namaLengkap === '' || $instansiProdi === '') {
            $formDiizinkan = true;
            $errorMsg = 'NIM / ID Peserta, Nama Lengkap, dan Program Studi / Instansi wajib diisi.';
        } elseif (!preg_match('/^[0-9]+$/', $nimId)) {
            $formDiizinkan = true;
            $errorMsg = 'NIM / ID Peserta harus berupa angka saja (tidak boleh huruf, spasi, atau simbol).';
        } elseif ($noHp !== '' && !preg_match('/^[0-9]+$/', $noHp)) {
            $formDiizinkan = true;
            $errorMsg = 'No. HP / WhatsApp harus berupa angka saja (tidak boleh huruf, spasi, atau simbol).';
        } elseif (!absenTableExists($koneksi, 'absensi')) {
            $formDiizinkan = true;
            $errorMsg = 'Tabel absensi belum tersedia di database.';
        } else {
            $sesiId           = absenGetOrCreateSesi($koneksi, $acaraId);
            $pendaftaranRefId = absenResolvePendaftaranIdForSesi($koneksi, $acaraId, $sesiId, $nimId);

            if ($sesiId <= 0 || $pendaftaranRefId <= 0) {
                $formDiizinkan = true;
                $errorMsg = 'Sesi absensi atau data referensi pendaftaran belum tersedia di sistem.';
            } else {
                $sudahAbsen = false;
                $likeNim    = '%"nim_id":"' . mysqli_real_escape_string($koneksi, $nimId) . '"%';
                $stmtDup    = mysqli_prepare(
                    $koneksi,
                    "SELECT id FROM absensi WHERE sesi_absensi_id = ? AND catatan LIKE ? LIMIT 1"
                );
                if ($stmtDup) {
                    mysqli_stmt_bind_param($stmtDup, 'is', $sesiId, $likeNim);
                    mysqli_stmt_execute($stmtDup);
                    $rDup = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDup));
                    mysqli_stmt_close($stmtDup);
                    if (!empty($rDup['id'])) {
                        $sudahAbsen = true;
                    }
                }

                if ($sudahAbsen) {
                    $formDiizinkan = true;
                    $errorMsg = 'NIM / ID ' . $nimId . ' sudah tercatat hadir pada acara ini.';
                } else {
                    $ttdRelPath = null;
                    if ($ttdDataUrl !== '' && str_starts_with($ttdDataUrl, 'data:image/png;base64,')) {
                        $ttdDir = __DIR__ . '/uploads/ttd';
                        if (!is_dir($ttdDir)) {
                            @mkdir($ttdDir, 0775, true);
                        }
                        $rawBase64 = substr($ttdDataUrl, strlen('data:image/png;base64,'));
                        $binPng    = base64_decode($rawBase64, true);
                        if ($binPng !== false) {
                            $fileName = 'ttd_qr_' . $acaraId . '_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $nimId) . '_' . time() . '.png';
                            if (@file_put_contents($ttdDir . '/' . $fileName, $binPng) !== false) {
                                $ttdRelPath = 'uploads/ttd/' . $fileName;
                            }
                        }
                    }

                    $labelAsal = ($asalPeserta === 'luar_kampus') ? 'Luar Kampus' : 'UNWAHAS';
                    $catatan   = absenPackCatatan([
                        'nim_id'         => $nimId,
                        'nama_peserta' => $namaLengkap,
                        'instansi_prodi' => $instansiProdi . ' (' . $labelAsal . ')',
                        'no_hp'          => $noHp,
                        'ttd'            => $ttdRelPath,
                    ]);

                    $sqlUpsert = "INSERT INTO absensi (sesi_absensi_id, pendaftaran_id, waktu_checkin, metode, status_kehadiran, catatan, petugas_id)
                                  VALUES (?, ?, NOW(), 'qr_code', 'hadir', ?, NULL)
                                  ON DUPLICATE KEY UPDATE
                                      waktu_checkin = NOW(),
                                      metode = 'qr_code',
                                      status_kehadiran = 'hadir',
                                      catatan = VALUES(catatan)";
                    $stmtInsAbs = mysqli_prepare($koneksi, $sqlUpsert);
                    if ($stmtInsAbs) {
                        mysqli_stmt_bind_param($stmtInsAbs, 'iis', $sesiId, $pendaftaranRefId, $catatan);
                        try {
                            if (mysqli_stmt_execute($stmtInsAbs)) {
                                absenConsumeFormTicket($formTicket);
                                $berhasilAbs = true;
                            } else {
                                $formDiizinkan = true;
                                $errorMsg = 'Gagal menyimpan kehadiran ke database.';
                            }
                        } catch (mysqli_sql_exception $ex) {
                            $formDiizinkan = true;
                            $errorMsg = 'Gagal menyimpan kehadiran: ' . $ex->getMessage();
                        }
                        mysqli_stmt_close($stmtInsAbs);
                    } else {
                        $formDiizinkan = true;
                        $errorMsg = 'Gagal menyiapkan penyimpanan kehadiran.';
                    }
                }
            }
        }
    } else {
        if (absenVerifyQrToken($koneksi, $acaraId, $slot, $token)) {
            $formDiizinkan = true;
            $formTicket    = absenIssueFormTicket($acaraId);
        }
    }
}

$logoUnwahasUrl = htmlspecialchars(baseUrl('asset/img/Unwahas.png'), ENT_QUOTES, 'UTF-8');
$judulAcara     = !empty($acara['judul']) ? (string) $acara['judul'] : 'Acara Tidak Ditemukan';
$lokasiAcara    = !empty($acara['lokasi']) ? (string) $acara['lokasi'] : '-';
$tanggalAcara   = !empty($acara['tanggal_mulai']) ? date('d M Y', strtotime($acara['tanggal_mulai'])) : '-';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Form Absen Acara — Hadira UNWAHAS</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-gradient-to-br from-emerald-50/90 via-white to-teal-50/80 text-slate-800 flex items-center justify-center p-3 sm:p-6">

<div class="w-full max-w-xl bg-white rounded-3xl shadow-xl border border-emerald-100 overflow-hidden">
    <div class="h-1.5 w-full bg-gradient-to-r from-emerald-600 via-teal-500 to-lime-400"></div>

    <div class="p-5 sm:p-7">
        <div class="flex items-start gap-3 pb-4 border-b border-slate-100">
            <img src="<?= $logoUnwahasUrl ?>" alt="Logo UNWAHAS" class="w-11 h-11 object-contain shrink-0 mt-0.5">
            <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center justify-between gap-x-2 gap-y-1">
                    <span class="text-[11px] font-bold uppercase tracking-wider text-emerald-700">
                        Hadira • Daftar Hadir Acara
                    </span>
                    <span class="px-2.5 py-0.5 rounded-full bg-emerald-50 border border-emerald-200/80 text-[11px] font-semibold text-emerald-800 shrink-0">
                        <?= htmlspecialchars($tanggalAcara, ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </div>
                <h1 class="mt-1 text-base sm:text-lg font-extrabold text-slate-900 leading-snug break-words">
                    <?= htmlspecialchars($judulAcara, ENT_QUOTES, 'UTF-8') ?>
                </h1>
            </div>
        </div>

        <div class="mt-2.5 text-xs text-slate-500 flex flex-wrap items-center justify-between gap-2">
            <span class="break-words">Lokasi: <strong class="text-slate-700"><?= htmlspecialchars($lokasiAcara, ENT_QUOTES, 'UTF-8') ?></strong></span>
            <span>Terbuka untuk UNWAHAS & Tamu Luar</span>
        </div>

        <?php if ($berhasilAbs): ?>
            <div class="mt-5 rounded-2xl border border-emerald-200 bg-emerald-50/80 p-5 sm:p-6 text-center">
                <div class="w-12 h-12 rounded-2xl bg-emerald-700 text-white font-extrabold text-xl flex items-center justify-center mx-auto mb-3">
                    ✓
                </div>
                <h2 class="text-base sm:text-lg font-extrabold text-emerald-950">
                    Terima Kasih Sudah Mengisi Daftar Hadir
                </h2>
                <p class="text-xs sm:text-sm text-emerald-800 mt-1.5 leading-relaxed break-words">
                    <strong><?= htmlspecialchars($namaLengkap, ENT_QUOTES, 'UTF-8') ?></strong> (<?= htmlspecialchars($nimId, ENT_QUOTES, 'UTF-8') ?>) telah tercatat hadir pada acara ini. Silakan simpan HP Anda dan nikmati rangkaian acara.
                </p>
                <p id="infoTutupHalaman" class="hidden mt-2.5 text-[11px] text-emerald-700 font-medium">
                    Halaman ini dapat ditutup langsung dari browser atau aplikasi pemindai QR Anda.
                </p>
            </div>

        <?php elseif (!$formDiizinkan): ?>
            <div class="mt-5 rounded-2xl border border-rose-200 bg-rose-50/80 p-5 text-center">
                <h2 class="text-base font-extrabold text-rose-900">
                    <?= $errorMsg !== '' ? 'Sesi Form Berakhir' : 'QR Code Tidak Berlaku / Kedaluwarsa' ?>
                </h2>
                <p class="text-xs sm:text-sm text-rose-700 mt-1.5 leading-relaxed">
                    <?= $errorMsg !== ''
                        ? htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8')
                        : 'QR Code acara berganti otomatis setiap ' . QR_ROTATION_SECONDS . ' detik. Silakan arahkan kamera HP ke QR Code terbaru yang sedang tampil di layar acara.' ?>
                </p>
            </div>

        <?php else: ?>
            <?php if ($errorMsg !== ''): ?>
                <div class="mt-4 rounded-2xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs sm:text-sm font-semibold text-rose-800">
                    <?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="" onsubmit="lampirkanTtdPeserta()" class="mt-5 space-y-4 text-xs sm:text-sm">
                <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                <input type="hidden" name="form_ticket" value="<?= htmlspecialchars($formTicket, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" id="inputTtdPeserta" name="tanda_tangan" value="">

                <div>
                    <label class="block text-xs font-bold text-slate-800 mb-1.5">
                        Status / Asal Peserta <span class="text-rose-600">*</span>
                    </label>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                        <label class="flex items-center gap-2 p-2.5 rounded-xl border border-slate-200 bg-slate-50/60 cursor-pointer">
                            <input type="radio" name="asal_peserta" value="unwahas" <?= $asalPeserta === 'unwahas' ? 'checked' : '' ?>
                                   class="text-emerald-700 focus:ring-emerald-600">
                            <span class="font-semibold text-slate-700">Mahasiswa UNWAHAS</span>
                        </label>
                        <label class="flex items-center gap-2 p-2.5 rounded-xl border border-slate-200 bg-slate-50/60 cursor-pointer">
                            <input type="radio" name="asal_peserta" value="luar_kampus" <?= $asalPeserta === 'luar_kampus' ? 'checked' : '' ?>
                                   class="text-emerald-700 focus:ring-emerald-600">
                            <span class="font-semibold text-slate-700">Kampus Lain / Umum</span>
                        </label>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div>
                        <label class="block text-xs font-bold text-slate-800 mb-1.5">
                            NIM / ID Peserta <span class="text-rose-600">*</span>
                        </label>
                        <input type="text" name="nim_id" required
                               inputmode="numeric" pattern="[0-9]+"
                               title="NIM / ID Peserta harus berupa angka saja"
                               value="<?= htmlspecialchars($nimId, ENT_QUOTES, 'UTF-8') ?>"
                               placeholder="cth: 230411005 (angka saja)"
                               class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                        <p class="mt-1 text-[11px] text-slate-400">Hanya angka (0-9).</p>
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-slate-800 mb-1.5">
                            Nama Lengkap <span class="text-rose-600">*</span>
                        </label>
                        <input type="text" name="nama_lengkap" required
                               value="<?= htmlspecialchars($namaLengkap, ENT_QUOTES, 'UTF-8') ?>"
                               placeholder="Nama lengkap Anda"
                               class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div>
                        <label class="block text-xs font-bold text-slate-800 mb-1.5">
                            Program Studi / Instansi <span class="text-rose-600">*</span>
                        </label>
                        <input type="text" name="instansi_prodi" required
                               value="<?= htmlspecialchars($instansiProdi, ENT_QUOTES, 'UTF-8') ?>"
                               placeholder="cth: Teknik Informatika / Univ. lain"
                               class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-slate-800 mb-1.5">
                            No. HP / WhatsApp
                        </label>
                        <input type="text" name="no_hp"
                               inputmode="numeric" pattern="[0-9]+"
                               title="No. HP / WhatsApp harus berupa angka saja"
                               value="<?= htmlspecialchars($noHp, ENT_QUOTES, 'UTF-8') ?>"
                               placeholder="08xxxxxxxxxx (angka saja)"
                               class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                        <p class="mt-1 text-[11px] text-slate-400">Opsional • hanya angka (0-9).</p>
                    </div>
                </div>

                <div>
                    <div class="flex items-center justify-between gap-2 mb-1.5">
                        <label class="text-xs font-bold text-slate-800">Tanda Tangan (Opsional)</label>
                        <button type="button" onclick="hapusTtdPeserta()"
                                class="text-xs font-bold text-rose-600 hover:text-rose-700 cursor-pointer">
                            Hapus
                        </button>
                    </div>
                    <div class="rounded-2xl border border-dashed border-slate-300 bg-slate-50/40 overflow-hidden">
                        <canvas id="canvasTtdPeserta" class="w-full h-36 block touch-none cursor-crosshair"></canvas>
                    </div>
                </div>

                <button type="submit"
                        class="w-full py-3 px-4 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-extrabold shadow-md shadow-emerald-700/20 transition cursor-pointer">
                    ✓ Kirim Daftar Hadir
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>

<script>
window.tutupHalamanAbsen = function () {
    window.close();
    const info = document.getElementById('infoTutupHalaman');
    if (info) {
        info.classList.remove('hidden');
    }
};

(function initTtdPeserta() {
    const canvas = document.getElementById('canvasTtdPeserta');
    if (!canvas) return;

    let ctx = null;
    let menggambar = false;
    let adaTtd = false;

    function resize() {
        const rect = canvas.getBoundingClientRect();
        if (rect.width <= 0 || rect.height <= 0) return;
        const prev = adaTtd ? canvas.toDataURL('image/png') : null;
        canvas.width = Math.floor(rect.width);
        canvas.height = Math.floor(rect.height);
        ctx = canvas.getContext('2d');
        ctx.lineCap = 'round';
        ctx.lineJoin = 'round';
        ctx.lineWidth = 2.4;
        ctx.strokeStyle = '#0f172a';
        if (prev) {
            const img = new Image();
            img.onload = () => ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
            img.src = prev;
        }
    }

    function getPt(e) {
        const rect = canvas.getBoundingClientRect();
        const cx = e.touches ? e.touches[0].clientX : e.clientX;
        const cy = e.touches ? e.touches[0].clientY : e.clientY;
        return { x: cx - rect.left, y: cy - rect.top };
    }

    resize();
    window.addEventListener('resize', resize);

    canvas.addEventListener('mousedown', (e) => {
        if (!ctx) resize();
        menggambar = true;
        adaTtd = true;
        const p = getPt(e);
        ctx.beginPath();
        ctx.moveTo(p.x, p.y);
    });
    canvas.addEventListener('mousemove', (e) => {
        if (!menggambar || !ctx) return;
        const p = getPt(e);
        ctx.lineTo(p.x, p.y);
        ctx.stroke();
    });
    window.addEventListener('mouseup', () => {
        if (!menggambar) return;
        menggambar = false;
        ctx.closePath();
    });

    canvas.addEventListener('touchstart', (e) => {
        e.preventDefault();
        if (!ctx) resize();
        menggambar = true;
        adaTtd = true;
        const p = getPt(e);
        ctx.beginPath();
        ctx.moveTo(p.x, p.y);
    }, { passive: false });
    canvas.addEventListener('touchmove', (e) => {
        e.preventDefault();
        if (!menggambar || !ctx) return;
        const p = getPt(e);
        ctx.lineTo(p.x, p.y);
        ctx.stroke();
    }, { passive: false });
    window.addEventListener('touchend', () => {
        if (!menggambar) return;
        menggambar = false;
        ctx.closePath();
    });

    window.hapusTtdPeserta = function () {
        if (!ctx) return;
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        adaTtd = false;
        const hid = document.getElementById('inputTtdPeserta');
        if (hid) hid.value = '';
    };

    window.lampirkanTtdPeserta = function () {
        const hid = document.getElementById('inputTtdPeserta');
        if (hid && adaTtd) {
            hid.value = canvas.toDataURL('image/png');
        }
    };
})();
</script>
</body>
</html>
