<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Ruang Scan & Absensi';
$activeNav = 'scan_absensi';
$subLabel  = 'QR acara dinamis tiap 5 detik, input cepat, absensi manual + TTD, daftar hadir, dan dokumentasi';

const QR_ROTATION_SECONDS = 5;

function tableExistsRuang(mysqli $koneksi, string $table): bool
{
    $esc = mysqli_real_escape_string($koneksi, $table);
    $res = mysqli_query($koneksi, "SHOW TABLES LIKE '{$esc}'");
    return $res && mysqli_num_rows($res) > 0;
}

function getQrSecretKey(mysqli $koneksi): string
{
    $dbName = '';
    if ($resDb = mysqli_query($koneksi, "SELECT DATABASE() AS dbname")) {
        if ($rDb = mysqli_fetch_assoc($resDb)) {
            $dbName = (string) ($rDb['dbname'] ?? '');
        }
    }
    return hash('sha256', 'HADIRA_UNWAHAS_QR_5S|' . __FILE__ . '|' . $dbName);
}

function buildRotatingQrPayload(mysqli $koneksi, int $acaraId, ?int $atTimestamp = null): array
{
    $nowTs   = $atTimestamp ?? time();
    $slot    = (int) floor($nowTs / QR_ROTATION_SECONDS);
    $remSec  = QR_ROTATION_SECONDS - ($nowTs % QR_ROTATION_SECONDS);
    $secret  = getQrSecretKey($koneksi);
    $sigFull = hash_hmac('sha256', $acaraId . ':' . $slot, $secret);
    $token   = substr($sigFull, 0, 16);

    $formUrl = baseUrl('absen_acara.php?acara_id=' . $acaraId . '&slot=' . $slot . '&token=' . $token);

    return [
        'slot'          => $slot,
        'token'         => $token,
        'remaining_sec' => $remSec,
        'interval_sec'  => QR_ROTATION_SECONDS,
        'payload'       => $formUrl,
        'code_label'    => 'EVT-' . str_pad((string) $acaraId, 3, '0', STR_PAD_LEFT) . '#S' . $slot . '-' . strtoupper(substr($token, 0, 6)),
    ];
}

function resolveUploaderUserId(mysqli $koneksi, int $sessionUserId): int
{
    if ($sessionUserId > 0) {
        $stmt = mysqli_prepare($koneksi, "SELECT id FROM users WHERE id = ? LIMIT 1");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'i', $sessionUserId);
            mysqli_stmt_execute($stmt);
            $r = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);
            if (!empty($r['id'])) {
                return (int) $r['id'];
            }
        }
    }

    if ($res = mysqli_query($koneksi, "SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")) {
        if ($row = mysqli_fetch_assoc($res)) {
            return (int) $row['id'];
        }
    }

    if ($resAny = mysqli_query($koneksi, "SELECT id FROM users ORDER BY id ASC LIMIT 1")) {
        if ($rowAny = mysqli_fetch_assoc($resAny)) {
            return (int) $rowAny['id'];
        }
    }

    return 0;
}

function parseKodeDariScan(string $raw): string
{
    $clean = trim($raw);
    if ($clean === '') {
        return '';
    }

    if (stripos($clean, 'NIM:') === 0) {
        return trim(substr($clean, 4));
    }
    if (strpos($clean, '|') !== false) {
        $parts = explode('|', $clean);
        foreach ($parts as $part) {
            $p = trim($part);
            if ($p !== '' && strtoupper($p) !== 'PESERTA' && stripos($p, 'ACARA:') !== 0) {
                return $p;
            }
        }
    }

    return $clean;
}

function getOrCreateDefaultSesi(mysqli $koneksi, int $acaraId): int
{
    if (!tableExistsRuang($koneksi, 'sesi_absensi') || $acaraId <= 0) {
        return 0;
    }
    $stmt = mysqli_prepare($koneksi, "SELECT id FROM sesi_absensi WHERE acara_id = ? ORDER BY is_open DESC, id ASC LIMIT 1");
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

function resolvePendaftaranRefId(mysqli $koneksi, int $acaraId, int $sesiId, string $kode = ''): int
{
    if (!tableExistsRuang($koneksi, 'pendaftaran')) {
        return 0;
    }

    $usedIds = [];
    if ($sesiId > 0 && tableExistsRuang($koneksi, 'absensi')) {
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
    }

    $notInSql = !empty($usedIds)
        ? ' AND id NOT IN (' . implode(',', array_map('intval', array_keys($usedIds))) . ')'
        : '';

    if ($kode !== '') {
        $stmt = mysqli_prepare(
            $koneksi,
            "SELECT id FROM pendaftaran WHERE acara_id = ? AND (nim_nik = ? OR CAST(id AS CHAR) = ?){$notInSql} ORDER BY id ASC LIMIT 1"
        );
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'iss', $acaraId, $kode, $kode);
            mysqli_stmt_execute($stmt);
            $r = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);
            if (!empty($r['id'])) {
                return (int) $r['id'];
            }
        }
    }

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

    $sqlAny = "SELECT id FROM pendaftaran" . (!empty($usedIds) ? ' WHERE id NOT IN (' . implode(',', array_map('intval', array_keys($usedIds))) . ')' : '') . " ORDER BY id ASC LIMIT 1";
    if ($resAny = mysqli_query($koneksi, $sqlAny)) {
        if ($rAny = mysqli_fetch_assoc($resAny)) {
            return (int) $rAny['id'];
        }
    }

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

    if ($resGlobal = mysqli_query($koneksi, "SELECT id FROM pendaftaran ORDER BY id ASC LIMIT 1")) {
        if ($rG = mysqli_fetch_assoc($resGlobal)) {
            return (int) $rG['id'];
        }
    }

    return 0;
}

function packCatatanAbsensi(array $meta, string $existingRaw = ''): string
{
    $existingMeta = [];
    if ($existingRaw !== '' && str_starts_with($existingRaw, 'ABS_META:')) {
        $decoded = json_decode(substr($existingRaw, strlen('ABS_META:')), true);
        if (is_array($decoded)) {
            $existingMeta = $decoded;
        }
    } elseif ($existingRaw !== '' && str_starts_with($existingRaw, 'TTD:')) {
        $existingMeta['ttd'] = trim(substr($existingRaw, 4));
    } elseif ($existingRaw !== '') {
        $existingMeta['catatan'] = $existingRaw;
    }

    foreach ($meta as $k => $v) {
        if ($v !== null && $v !== '') {
            $existingMeta[$k] = $v;
        }
    }

    return 'ABS_META:' . json_encode($existingMeta, JSON_UNESCAPED_UNICODE);
}

function unpackCatatanAbsensi(?string $raw): array
{
    $out = [
        'nim_id'         => '',
        'nama_peserta' => '',
        'instansi_prodi' => '',
        'no_hp'          => '',
        'ttd'            => '',
        'catatan'        => '',
    ];
    if (!$raw) {
        return $out;
    }

    if (str_starts_with($raw, 'ABS_META:')) {
        $decoded = json_decode(substr($raw, strlen('ABS_META:')), true);
        if (is_array($decoded)) {
            return array_merge($out, array_intersect_key($decoded, $out));
        }
    } elseif (str_starts_with($raw, 'TTD:')) {
        $out['ttd'] = trim(substr($raw, 4));
    } else {
        $out['catatan'] = $raw;
    }

    return $out;
}

$acaraId   = (int) ($_GET['acara_id'] ?? $_POST['acara_id'] ?? 0);
$activeTab = trim((string) ($_GET['tab'] ?? $_POST['tab'] ?? 'scan'));
if (!in_array($activeTab, ['scan', 'manual', 'daftar', 'dokumentasi'], true)) {
    $activeTab = 'scan';
}

// Endpoint AJAX ringan untuk menyinkronkan QR dinamis tiap 5 detik pada acara ini
if (isset($_GET['ajax_qr']) && $_GET['ajax_qr'] === '1' && $acaraId > 0) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode(buildRotatingQrPayload($koneksi, $acaraId), JSON_UNESCAPED_UNICODE);
    exit;
}

$acara = null;
if ($acaraId > 0 && tableExistsRuang($koneksi, 'acara')) {
    $stmtAc = mysqli_prepare($koneksi, "SELECT * FROM acara WHERE id = ? LIMIT 1");
    if ($stmtAc) {
        mysqli_stmt_bind_param($stmtAc, 'i', $acaraId);
        mysqli_stmt_execute($stmtAc);
        $acara = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAc));
        mysqli_stmt_close($stmtAc);
    }
}

$flash         = null;
$sessionUserId = (int) ($_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);
$petugasId     = resolveUploaderUserId($koneksi, $sessionUserId);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $acaraId > 0 && $acara !== null) {
    $act = $_POST['act'] ?? '';

    if ($act === 'hapus_acara') {
        $stmtDel = mysqli_prepare($koneksi, "DELETE FROM acara WHERE id = ?");
        if ($stmtDel) {
            mysqli_stmt_bind_param($stmtDel, 'i', $acaraId);
            mysqli_stmt_execute($stmtDel);
            mysqli_stmt_close($stmtDel);
        }
        header('Location: scan_absensi.php');
        exit;
    }

    if ($act === 'scan_hadir') {
        $activeTab = 'scan';
        $rawKode   = trim((string) ($_POST['kode_scan'] ?? ''));
        $kode      = parseKodeDariScan($rawKode);
        $metode    = trim((string) ($_POST['metode'] ?? 'qr_code'));
        if (!in_array($metode, ['qr_code', 'barcode_ktm', 'manual'], true)) {
            $metode = 'qr_code';
        }
        $sesiId = getOrCreateDefaultSesi($koneksi, $acaraId);

        if ($kode === '') {
            $flash = ['type' => 'error', 'title' => 'Kode Kosong', 'msg' => 'Masukkan atau scan NIM / Kode terlebih dahulu.'];
        } elseif ($sesiId <= 0 || !tableExistsRuang($koneksi, 'absensi')) {
            $flash = ['type' => 'error', 'title' => 'Sesi Tidak Tersedia', 'msg' => 'Sesi absensi belum dapat disiapkan.'];
        } else {
            $pendaftaranRefId = resolvePendaftaranRefId($koneksi, $acaraId, $sesiId, $kode);
            if ($pendaftaranRefId <= 0) {
                $flash = [
                    'type'  => 'error',
                    'title' => 'Referensi Absensi Kosong',
                    'msg'   => 'Tabel absensi membutuhkan minimal 1 data referensi pendaftaran di database.',
                ];
            } else {
                $catatanScan = packCatatanAbsensi([
                    'nim_id'       => $kode,
                    'nama_peserta' => 'Peserta ' . $kode,
                ]);

                $stmtCek = mysqli_prepare(
                    $koneksi,
                    "SELECT id, catatan FROM absensi
                     WHERE sesi_absensi_id = ?
                       AND catatan LIKE ?
                     ORDER BY id DESC LIMIT 1"
                );
                $likeKode = '%"nim_id":"' . mysqli_real_escape_string($koneksi, $kode) . '"%';
                $absId    = 0;
                $catLama  = '';
                if ($stmtCek) {
                    mysqli_stmt_bind_param($stmtCek, 'is', $sesiId, $likeKode);
                    mysqli_stmt_execute($stmtCek);
                    $rCek    = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCek));
                    $absId   = (int) ($rCek['id'] ?? 0);
                    $catLama = (string) ($rCek['catatan'] ?? '');
                    mysqli_stmt_close($stmtCek);
                }

                $catFinal = packCatatanAbsensi([
                    'nim_id'       => $kode,
                    'nama_peserta' => 'Peserta ' . $kode,
                ], $catLama);

                try {
                    if ($absId > 0) {
                        $stmtU = mysqli_prepare($koneksi, "UPDATE absensi SET status_kehadiran = 'hadir', metode = ?, catatan = ?, waktu_checkin = NOW(), petugas_id = NULLIF(?, 0) WHERE id = ?");
                        if ($stmtU) {
                            mysqli_stmt_bind_param($stmtU, 'ssii', $metode, $catFinal, $petugasId, $absId);
                            $ok = mysqli_stmt_execute($stmtU);
                            mysqli_stmt_close($stmtU);
                        } else {
                            $ok = false;
                        }
                    } else {
                        $sqlUpsert = "INSERT INTO absensi (sesi_absensi_id, pendaftaran_id, waktu_checkin, metode, status_kehadiran, catatan, petugas_id)
                                      VALUES (?, ?, NOW(), ?, 'hadir', ?, NULLIF(?, 0))
                                      ON DUPLICATE KEY UPDATE
                                          waktu_checkin = NOW(),
                                          metode = VALUES(metode),
                                          status_kehadiran = 'hadir',
                                          catatan = VALUES(catatan),
                                          petugas_id = VALUES(petugas_id)";
                        $stmtI = mysqli_prepare($koneksi, $sqlUpsert);
                        if ($stmtI) {
                            mysqli_stmt_bind_param($stmtI, 'iissi', $sesiId, $pendaftaranRefId, $metode, $catatanScan, $petugasId);
                            $ok = mysqli_stmt_execute($stmtI);
                            mysqli_stmt_close($stmtI);
                        } else {
                            $ok = false;
                        }
                    }
                } catch (mysqli_sql_exception $ex) {
                    $ok = false;
                }

                if ($ok) {
                    $flash = [
                        'type'  => 'success',
                        'title' => 'Absensi Tercatat',
                        'msg'   => 'Kode/NIM ' . $kode . ' tercatat hadir pada acara ini.',
                    ];
                } else {
                    $flash = [
                        'type'  => 'error',
                        'title' => 'Gagal Mencatat',
                        'msg'   => 'Tidak dapat menyimpan data absensi.',
                    ];
                }
            }
        }
    }

    if ($act === 'absen_manual') {
        $activeTab   = 'manual';
        $nimManual   = trim((string) ($_POST['nim_id'] ?? ''));
        $namaManual  = trim((string) ($_POST['nama_lengkap'] ?? ''));
        $prodiManual = trim((string) ($_POST['instansi_prodi'] ?? ''));
        $hpManual    = trim((string) ($_POST['no_hp'] ?? ''));
        $ttdDataUrl  = trim((string) ($_POST['tanda_tangan'] ?? ''));

        if ($nimManual === '' || $namaManual === '' || $prodiManual === '') {
            $flash = [
                'type'  => 'error',
                'title' => 'Kolom Wajib Belum Lengkap',
                'msg'   => 'NIM / ID Peserta, Nama Lengkap, dan Instansi / Prodi wajib diisi.',
            ];
        } else {
            $sesiId           = getOrCreateDefaultSesi($koneksi, $acaraId);
            $pendaftaranRefId = resolvePendaftaranRefId($koneksi, $acaraId, $sesiId, $nimManual);

            if ($sesiId <= 0 || $pendaftaranRefId <= 0 || !tableExistsRuang($koneksi, 'absensi')) {
                $flash = [
                    'type'  => 'error',
                    'title' => 'Gagal Menyimpan',
                    'msg'   => 'Sesi atau data referensi pendaftaran belum tersedia di database.',
                ];
            } else {
                $ttdRelPath = null;
                if ($ttdDataUrl !== '' && str_starts_with($ttdDataUrl, 'data:image/png;base64,')) {
                    $ttdDir = __DIR__ . '/../uploads/ttd';
                    if (!is_dir($ttdDir)) {
                        @mkdir($ttdDir, 0775, true);
                    }
                    $rawBase64 = substr($ttdDataUrl, strlen('data:image/png;base64,'));
                    $binPng    = base64_decode($rawBase64, true);
                    if ($binPng !== false) {
                        $fileName = 'ttd_acara_' . $acaraId . '_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $nimManual) . '_' . time() . '.png';
                        if (@file_put_contents($ttdDir . '/' . $fileName, $binPng) !== false) {
                            $ttdRelPath = 'uploads/ttd/' . $fileName;
                        }
                    }
                }

                $catatanBaru = packCatatanAbsensi([
                    'nim_id'         => $nimManual,
                    'nama_peserta' => $namaManual,
                    'instansi_prodi' => $prodiManual,
                    'no_hp'          => $hpManual,
                    'ttd'            => $ttdRelPath,
                ]);

                $sqlUpsertManual = "INSERT INTO absensi (sesi_absensi_id, pendaftaran_id, waktu_checkin, metode, status_kehadiran, catatan, petugas_id)
                                    VALUES (?, ?, NOW(), 'manual', 'hadir', ?, NULLIF(?, 0))
                                    ON DUPLICATE KEY UPDATE
                                        waktu_checkin = NOW(),
                                        metode = 'manual',
                                        status_kehadiran = 'hadir',
                                        catatan = VALUES(catatan),
                                        petugas_id = VALUES(petugas_id)";
                $stmtIn = mysqli_prepare($koneksi, $sqlUpsertManual);
                $okAbs  = false;
                if ($stmtIn) {
                    mysqli_stmt_bind_param($stmtIn, 'iisi', $sesiId, $pendaftaranRefId, $catatanBaru, $petugasId);
                    try {
                        $okAbs = mysqli_stmt_execute($stmtIn);
                    } catch (mysqli_sql_exception $ex) {
                        $okAbs = false;
                    }
                    mysqli_stmt_close($stmtIn);
                }

                if ($okAbs) {
                    $flash = [
                        'type'  => 'success',
                        'title' => 'Kehadiran Manual Tersimpan',
                        'msg'   => $namaManual . ' (' . $nimManual . ') berhasil dicatat hadir.',
                    ];
                } else {
                    $flash = [
                        'type'  => 'error',
                        'title' => 'Gagal Menyimpan',
                        'msg'   => 'Terjadi kesalahan saat menyimpan kehadiran manual.',
                    ];
                }
            }
        }
    }

    if ($act === 'hapus_kehadiran') {
        $activeTab = 'daftar';
        $absIdDel  = (int) ($_POST['absensi_id'] ?? 0);
        if ($absIdDel > 0 && tableExistsRuang($koneksi, 'absensi')) {
            $stmtD = mysqli_prepare($koneksi, "DELETE FROM absensi WHERE id = ?");
            if ($stmtD) {
                mysqli_stmt_bind_param($stmtD, 'i', $absIdDel);
                mysqli_stmt_execute($stmtD);
                mysqli_stmt_close($stmtD);
            }
            $flash = ['type' => 'success', 'title' => 'Data Dihapus', 'msg' => 'Catatan kehadiran telah dihapus.'];
        }
    }

    if ($act === 'hapus_dokumentasi') {
        $activeTab = 'dokumentasi';
        $dokIdDel  = (int) ($_POST['dokumentasi_id'] ?? 0);
        if ($dokIdDel > 0 && tableExistsRuang($koneksi, 'dokumentasi')) {
            $stmtGet = mysqli_prepare($koneksi, "SELECT file_path FROM dokumentasi WHERE id = ? AND acara_id = ? LIMIT 1");
            $oldPath = '';
            if ($stmtGet) {
                mysqli_stmt_bind_param($stmtGet, 'ii', $dokIdDel, $acaraId);
                mysqli_stmt_execute($stmtGet);
                $rDok    = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtGet));
                $oldPath = (string) ($rDok['file_path'] ?? '');
                mysqli_stmt_close($stmtGet);
            }

            $stmtDelDok = mysqli_prepare($koneksi, "DELETE FROM dokumentasi WHERE id = ? AND acara_id = ?");
            if ($stmtDelDok) {
                mysqli_stmt_bind_param($stmtDelDok, 'ii', $dokIdDel, $acaraId);
                if (mysqli_stmt_execute($stmtDelDok)) {
                    if ($oldPath !== '' && str_starts_with($oldPath, 'uploads/dokumentasi/')) {
                        $absFile = realpath(__DIR__ . '/../' . $oldPath);
                        $baseDok = realpath(__DIR__ . '/../uploads/dokumentasi');
                        if ($absFile && $baseDok && str_starts_with($absFile, $baseDok) && is_file($absFile)) {
                            @unlink($absFile);
                        }
                    }
                    $flash = ['type' => 'success', 'title' => 'Foto Dihapus', 'msg' => 'Foto dokumentasi acara berhasil dihapus.'];
                }
                mysqli_stmt_close($stmtDelDok);
            }
        }
    }

    if ($act === 'upload_dokumentasi') {
        $activeTab  = 'dokumentasi';
        $keterangan = trim((string) ($_POST['keterangan'] ?? ''));

        $names = $_FILES['foto_dokumentasi']['name'] ?? [];
        $tmps  = $_FILES['foto_dokumentasi']['tmp_name'] ?? [];
        $errs  = $_FILES['foto_dokumentasi']['error'] ?? [];
        $sizes = $_FILES['foto_dokumentasi']['size'] ?? [];

        if (!is_array($names)) {
            $names = [$names];
            $tmps  = [$tmps];
            $errs  = [$errs];
            $sizes = [$sizes];
        }

        $validIndices = [];
        foreach ($names as $i => $n) {
            if (($errs[$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE && trim((string) $n) !== '') {
                $validIndices[] = $i;
            }
        }

        $minFoto    = 1;
        $maxFoto    = 5;
        $jmlDipilih = count($validIndices);

        if ($jmlDipilih < $minFoto) {
            $flash = [
                'type'  => 'error',
                'title' => 'Minimal 1 Foto',
                'msg'   => 'Unggah minimal ' . $minFoto . ' foto dokumentasi acara.',
            ];
        } elseif ($jmlDipilih > $maxFoto) {
            $flash = [
                'type'  => 'error',
                'title' => 'Maksimal ' . $maxFoto . ' Foto',
                'msg'   => 'Anda memilih ' . $jmlDipilih . ' foto. Maksimal upload dokumentasi per kali kirim adalah ' . $maxFoto . ' foto.',
            ];
        } elseif ($petugasId <= 0) {
            $flash = [
                'type'  => 'error',
                'title' => 'Akun Pengunggah Tidak Ditemukan',
                'msg'   => 'Tidak dapat menemukan data pengguna aktif untuk kolom uploaded_by.',
            ];
        } else {
            $allowedMime = ['image/jpeg', 'image/png', 'image/webp'];
            $maxBytes    = 6 * 1024 * 1024;
            $uploadDir   = __DIR__ . '/../uploads/dokumentasi';
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0775, true);
            }

            $berhasilUpload = 0;
            $gagalPesan     = [];

            foreach ($validIndices as $idxF) {
                $errCode = (int) ($errs[$idxF] ?? UPLOAD_ERR_NO_FILE);
                $tmpPath = (string) ($tmps[$idxF] ?? '');
                $fSize   = (int) ($sizes[$idxF] ?? 0);
                $orig    = (string) ($names[$idxF] ?? 'foto');

                if ($errCode !== UPLOAD_ERR_OK || !is_uploaded_file($tmpPath)) {
                    $gagalPesan[] = $orig . ' gagal diunggah.';
                    continue;
                }
                if ($fSize > $maxBytes) {
                    $gagalPesan[] = $orig . ' melebihi batas 6MB.';
                    continue;
                }

                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime  = $finfo ? finfo_file($finfo, $tmpPath) : '';
                if ($finfo) {
                    finfo_close($finfo);
                }

                if (!in_array($mime, $allowedMime, true)) {
                    $gagalPesan[] = $orig . ' harus berformat JPG, PNG, atau WEBP.';
                    continue;
                }

                $ext = match ($mime) {
                    'image/png'  => 'png',
                    'image/webp' => 'webp',
                    default      => 'jpg',
                };

                $newFile = 'dok_' . $acaraId . '_' . uniqid('', true) . '.' . $ext;
                $dest    = $uploadDir . '/' . $newFile;

                if (move_uploaded_file($tmpPath, $dest)) {
                    $relPath = 'uploads/dokumentasi/' . $newFile;
                    $stmtDok = mysqli_prepare(
                        $koneksi,
                        "INSERT INTO dokumentasi (acara_id, uploaded_by, file_path, keterangan) VALUES (?, ?, ?, ?)"
                    );
                    if ($stmtDok) {
                        mysqli_stmt_bind_param($stmtDok, 'iiss', $acaraId, $petugasId, $relPath, $keterangan);
                        if (mysqli_stmt_execute($stmtDok)) {
                            $berhasilUpload++;
                        } else {
                            $gagalPesan[] = $orig . ' gagal dicatat ke database.';
                        }
                        mysqli_stmt_close($stmtDok);
                    }
                } else {
                    $gagalPesan[] = $orig . ' gagal dipindahkan ke folder penyimpanan.';
                }
            }

            if ($berhasilUpload > 0 && empty($gagalPesan)) {
                $flash = [
                    'type'  => 'success',
                    'title' => 'Dokumentasi Terunggah',
                    'msg'   => $berhasilUpload . ' foto dokumentasi acara berhasil diunggah (batas maks. ' . $maxFoto . ' foto).',
                ];
            } elseif ($berhasilUpload > 0) {
                $flash = [
                    'type'  => 'error',
                    'title' => 'Sebagian Berhasil',
                    'msg'   => $berhasilUpload . ' foto terunggah. Kendala: ' . implode(' ', $gagalPesan),
                ];
            } else {
                $flash = [
                    'type'  => 'error',
                    'title' => 'Gagal Mengunggah',
                    'msg'   => !empty($gagalPesan) ? implode(' ', $gagalPesan) : 'Tidak ada foto yang valid untuk diunggah.',
                ];
            }
        }
    }
}

$daftarHadir = [];
if ($acaraId > 0 && tableExistsRuang($koneksi, 'absensi')) {
    $sqlDh = "
        SELECT
            ab.id AS absensi_id,
            ab.waktu_checkin,
            ab.metode,
            ab.status_kehadiran,
            ab.catatan,
            p.nim_nik AS p_nim,
            p.nama_lengkap AS p_nama,
            p.fakultas AS p_fakultas,
            u.nim_nik AS u_nim,
            u.name AS u_nama,
            u.fakultas AS u_fakultas
        FROM absensi ab
        INNER JOIN sesi_absensi sa ON sa.id = ab.sesi_absensi_id
        LEFT JOIN pendaftaran p ON p.id = ab.pendaftaran_id
        LEFT JOIN users u ON u.id = p.user_id
        WHERE sa.acara_id = ?
        ORDER BY ab.waktu_checkin DESC, ab.id DESC
    ";
    $stmtDh = mysqli_prepare($koneksi, $sqlDh);
    if ($stmtDh) {
        mysqli_stmt_bind_param($stmtDh, 'i', $acaraId);
        mysqli_stmt_execute($stmtDh);
        $resDh = mysqli_stmt_get_result($stmtDh);
        while ($rowDh = mysqli_fetch_assoc($resDh)) {
            $meta = unpackCatatanAbsensi($rowDh['catatan'] ?? '');
            $nimTampil   = $meta['nim_id'] ?: ($rowDh['p_nim'] ?: ($rowDh['u_nim'] ?: '-'));
            $namaTampil  = $meta['nama_peserta'] ?: ($rowDh['p_nama'] ?: ($rowDh['u_nama'] ?: 'Peserta Hadir'));
            $prodiTampil = $meta['instansi_prodi'] ?: ($rowDh['p_fakultas'] ?: ($rowDh['u_fakultas'] ?: '-'));
            $ttdPath     = $meta['ttd'] ?: '';

            $daftarHadir[] = [
                'absensi_id'       => (int) $rowDh['absensi_id'],
                'waktu_checkin'    => $rowDh['waktu_checkin'],
                'metode'           => $rowDh['metode'],
                'status_kehadiran' => $rowDh['status_kehadiran'],
                'nim_id'           => $nimTampil,
                'nama_peserta'     => $namaTampil,
                'instansi_prodi'   => $prodiTampil,
                'ttd_path'         => $ttdPath,
            ];
        }
        mysqli_stmt_close($stmtDh);
    }
}

$dokumentasiList = [];
if ($acaraId > 0 && tableExistsRuang($koneksi, 'dokumentasi')) {
    $stmtDk = mysqli_prepare(
        $koneksi,
        "SELECT d.id, d.file_path, d.keterangan, d.uploaded_at, u.name AS nama_pengunggah
         FROM dokumentasi d
         LEFT JOIN users u ON u.id = d.uploaded_by
         WHERE d.acara_id = ?
         ORDER BY d.id DESC"
    );
    if ($stmtDk) {
        mysqli_stmt_bind_param($stmtDk, 'i', $acaraId);
        mysqli_stmt_execute($stmtDk);
        $resDk = mysqli_stmt_get_result($stmtDk);
        while ($rowDk = mysqli_fetch_assoc($resDk)) {
            $dokumentasiList[] = $rowDk;
        }
        mysqli_stmt_close($stmtDk);
    }
}

$totalHadirAcara = count($daftarHadir);
$totalDokAcara   = count($dokumentasiList);

$qrInit          = buildRotatingQrPayload($koneksi, $acaraId);
$kodeAcaraBadge  = 'EVT-' . str_pad((string) $acaraId, 3, '0', STR_PAD_LEFT);
$fakultasSingkat = !empty($acara['fakultas']) ? strtolower((string) $acara['fakultas']) : 'unwahas';
$tanggalAcaraStr = !empty($acara['tanggal_mulai']) ? date('Y-m-d', strtotime($acara['tanggal_mulai'])) : date('Y-m-d');
$lokasiAcaraStr  = !empty($acara['lokasi']) ? (string) $acara['lokasi'] : '-';
$judulAcaraStr   = !empty($acara['judul']) ? (string) $acara['judul'] : 'Acara Tidak Ditemukan';

require_once __DIR__ . '/../header.php';
?>

<style>
    @keyframes ruangFade {
        from { opacity: 0; transform: translateY(8px); }
        to   { opacity: 1; transform: translateY(0); }
    }

    @keyframes pulseDot {
        0%, 100% { transform: scale(1); opacity: 0.9; }
        50%      { transform: scale(1.25); opacity: 0.5; }
    }

    .anim-ruang-panel { animation: ruangFade 0.32s cubic-bezier(0.22, 1, 0.36, 1) both; }
    .anim-dot-live  { animation: pulseDot 1.8s ease-in-out infinite; }

    .ruang-tab-btn {
        position: relative;
        transition: color 0.2s ease, background-color 0.2s ease;
    }

    #qrCodeAsliBox img,
    #qrCodeAsliBox canvas {
        display: block;
        width: 164px;
        height: 164px;
        margin: 0 auto;
    }

    #kopCetakDaftarHadir { display: none; }

    @media print {
        body * { visibility: hidden !important; }
        #areaCetakPdf, #areaCetakPdf * { visibility: visible !important; }
        #areaCetakPdf {
            position: fixed !important;
            inset: 0 !important;
            width: 100% !important;
            background: #ffffff !important;
            padding: 18px !important;
            border: none !important;
            box-shadow: none !important;
        }
        #kopCetakDaftarHadir { display: block !important; }
        #cariDaftarHadirTabel,
        .no-print-col { display: none !important; }
    }

    @media (prefers-reduced-motion: reduce) {
        .anim-ruang-panel, .anim-dot-live, .ruang-tab-btn {
            animation: none !important;
            transition: none !important;
        }
    }
</style>

<!-- BAR ATAS: KEMBALI KE DAFTAR ACARA (KHUSUS SATU ACARA) -->
<div class="flex items-center justify-between gap-2 mb-3">
    <a href="scan_absensi.php"
       class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl bg-white hover:bg-slate-50 text-slate-700 border border-slate-200 text-xs font-bold shadow-2xs transition">
        <span>← Daftar Acara</span>
    </a>

    <span class="px-2.5 py-1 rounded-lg bg-emerald-50 text-emerald-900 border border-emerald-200/80 text-[11px] font-mono font-bold">
        <?= htmlspecialchars($kodeAcaraBadge, ENT_QUOTES, 'UTF-8') ?>
    </span>
</div>

<?php if ($flash): ?>
    <?php
    $isOk   = ($flash['type'] === 'success');
    $boxCls = $isOk ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-rose-50 border-rose-200 text-rose-900';
    $tagCls = $isOk ? 'bg-emerald-700 text-white' : 'bg-rose-700 text-white';
    ?>
    <div class="anim-ruang-panel rounded-xl border px-4 py-3 mb-4 flex items-center gap-2.5 <?= $boxCls ?>">
        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold shrink-0 <?= $tagCls ?>">
            <?= htmlspecialchars($flash['title'], ENT_QUOTES, 'UTF-8') ?>
        </span>
        <p class="text-xs font-medium break-words">
            <?= htmlspecialchars($flash['msg'], ENT_QUOTES, 'UTF-8') ?>
        </p>
    </div>
<?php endif; ?>

<!-- BANNER RINGKAS HEADER ACARA & NAVIGASI 4 TAB -->
<div class="rounded-2xl bg-gradient-to-r from-[#f2fdf4] via-[#eefcf2] to-[#e9faee] border border-emerald-200/85 shadow-2xs mb-4">
    <div class="px-4 pt-3.5 pb-0 sm:px-5 sm:pt-4">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
            <div class="min-w-0">
                <div class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-white/90 border border-emerald-200/90 text-[11px] font-bold text-emerald-800">
                    <span class="anim-dot-live w-1.5 h-1.5 rounded-full bg-emerald-600"></span>
                    <span>Ruang Absensi • Hadira UNWAHAS</span>
                </div>

                <h1 class="text-lg sm:text-xl font-extrabold text-slate-900 mt-1.5 tracking-tight break-words">
                    <?= htmlspecialchars($judulAcaraStr, ENT_QUOTES, 'UTF-8') ?>
                </h1>

                <p class="mt-1 text-xs text-slate-600 flex flex-wrap items-center gap-x-2.5 gap-y-0.5">
                    <span>Tanggal: <strong class="font-semibold text-slate-800"><?= htmlspecialchars($tanggalAcaraStr, ENT_QUOTES, 'UTF-8') ?></strong></span>
                    <span>•</span>
                    <span>Lokasi: <strong class="font-semibold text-slate-800"><?= htmlspecialchars($lokasiAcaraStr, ENT_QUOTES, 'UTF-8') ?></strong></span>
                    <span>•</span>
                    <span class="font-bold text-emerald-800"><?= $totalHadirAcara ?> Hadir</span>
                </p>
            </div>

            <div class="flex items-center gap-2 shrink-0 self-start md:self-center">
                <!-- DROPDOWN PRINT / DOWNLOAD -->
                <div id="wrapPrintDownloadMenu" class="relative">
                    <button type="button" onclick="togglePrintDownloadMenu(event)"
                            class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-[#046c4e] hover:bg-[#03543f] text-white text-xs font-bold shadow-2xs transition cursor-pointer">
                        <span>Print / Download</span>
                        <span class="text-[10px]">▾</span>
                    </button>

                    <div id="menuPrintDownload"
                         class="hidden absolute right-0 mt-1.5 w-52 rounded-2xl bg-white border border-slate-200/90 shadow-xl p-1.5 z-40">
                        <button type="button" onclick="pilihAksiExport('pdf')"
                                class="w-full flex items-center justify-between gap-2 px-3 py-2 rounded-xl hover:bg-slate-50 text-left text-xs font-semibold text-slate-800 transition cursor-pointer">
                            <span>Print / Simpan PDF</span>
                            <span class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-600 text-[10px] font-extrabold tracking-wide">
                                PDF
                            </span>
                        </button>

                        <button type="button" onclick="pilihAksiExport('excel')"
                                class="w-full flex items-center justify-between gap-2 px-3 py-2 rounded-xl hover:bg-emerald-50/70 text-left text-xs font-semibold text-slate-800 transition cursor-pointer">
                            <span>Download Excel</span>
                            <span class="px-2 py-0.5 rounded-md bg-emerald-100 text-emerald-800 text-[10px] font-extrabold tracking-wide">
                                .XLS
                            </span>
                        </button>
                    </div>
                </div>

                <form method="POST" action="ruang_absensi.php?acara_id=<?= $acaraId ?>"
                      onsubmit="return confirm('Hapus acara ini secara permanen?');">
                    <input type="hidden" name="act" value="hapus_acara">
                    <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                    <button type="submit"
                            class="px-3 py-2 rounded-xl bg-white/90 hover:bg-rose-50 text-rose-700 border border-rose-200 text-xs font-bold transition cursor-pointer">
                        Hapus
                    </button>
                </form>
            </div>
        </div>

        <!-- 4 TAB -->
        <div class="mt-3.5 border-t border-emerald-200/70 flex items-center gap-5 overflow-x-auto text-xs">
            <button type="button" data-tab="scan" onclick="gantiTabRuang('scan')"
                    class="ruang-tab-btn py-2 font-bold whitespace-nowrap cursor-pointer border-b-2 <?= $activeTab === 'scan' ? 'border-emerald-700 text-emerald-900' : 'border-transparent text-slate-600 hover:text-slate-900' ?>">
                QR Acara (5 Detik) & Input
            </button>

            <button type="button" data-tab="manual" onclick="gantiTabRuang('manual')"
                    class="ruang-tab-btn py-2 font-bold whitespace-nowrap cursor-pointer border-b-2 <?= $activeTab === 'manual' ? 'border-emerald-700 text-emerald-900' : 'border-transparent text-slate-600 hover:text-slate-900' ?>">
                Absensi Manual
            </button>

            <button type="button" data-tab="daftar" onclick="gantiTabRuang('daftar')"
                    class="ruang-tab-btn py-2 font-bold whitespace-nowrap cursor-pointer border-b-2 <?= $activeTab === 'daftar' ? 'border-emerald-700 text-emerald-900' : 'border-transparent text-slate-600 hover:text-slate-900' ?>">
                Daftar Hadir (<?= $totalHadirAcara ?>)
            </button>

            <button type="button" data-tab="dokumentasi" onclick="gantiTabRuang('dokumentasi')"
                    class="ruang-tab-btn py-2 font-bold whitespace-nowrap cursor-pointer border-b-2 <?= $activeTab === 'dokumentasi' ? 'border-emerald-700 text-emerald-900' : 'border-transparent text-slate-600 hover:text-slate-900' ?>">
                Dokumentasi (<?= $totalDokAcara ?>)
            </button>
        </div>
    </div>
</div>

<!-- TAB 1: QR ACARA BEROTASI 5 DETIK & INPUT CEPAT -->
<div id="panel-scan" class="ruang-panel anim-ruang-panel <?= $activeTab === 'scan' ? '' : 'hidden' ?>">
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
        <div class="lg:col-span-7 space-y-5">
            <div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-2xs">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-2.5">
                    <div class="inline-flex items-center gap-2 text-xs sm:text-sm font-extrabold text-slate-900">
                        <span class="anim-dot-live w-2.5 h-2.5 rounded-full bg-emerald-600"></span>
                        <span>Rotasi QR Otomatis Tiap <?= QR_ROTATION_SECONDS ?> Detik</span>
                    </div>
                    <span id="badgeCountdownQr"
                          class="px-3 py-1 rounded-full text-xs font-extrabold bg-emerald-50 text-emerald-800 border border-emerald-200/80">
                        Berganti dalam <?= (int) $qrInit['remaining_sec'] ?>d
                    </span>
                </div>

                <p class="text-xs sm:text-sm text-slate-600 leading-relaxed">
                    Satu QR Code berlaku untuk seluruh peserta pada acara ini dan diperbarui setiap <strong><?= QR_ROTATION_SECONDS ?> detik</strong>. Peserta yang tidak hadir tidak tercatat di daftar hadir.
                </p>

                <div class="mt-3.5 flex flex-wrap items-center gap-2">
                    <button type="button" onclick="salinLinkQrAcara()"
                            class="px-3.5 py-1.5 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-bold transition cursor-pointer">
                        Salin Link Form Aktif
                    </button>
                    <a id="linkBukaFormQr" href="<?= htmlspecialchars($qrInit['payload'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener"
                       class="px-3.5 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold transition">
                        Buka Form Peserta ↗
                    </a>
                    <span id="statusSalinLink" class="text-xs font-semibold text-emerald-700"></span>
                </div>
            </div>

            <div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-2xs">
                <h3 class="text-sm sm:text-base font-extrabold text-slate-900 mb-3">
                    Input Cepat NIM / ID Peserta (Petugas)
                </h3>

                <form id="formScanCepat" method="POST" action="ruang_absensi.php?acara_id=<?= $acaraId ?>&tab=scan"
                      class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5">
                    <input type="hidden" name="act" value="scan_hadir">
                    <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                    <input type="hidden" name="tab" value="scan">
                    <input type="hidden" id="fieldMetodeScan" name="metode" value="qr_code">

                    <input type="text" id="inputScanCepat" name="kode_scan" required
                           placeholder="Ketik NIM / ID peserta (cth: 230411001)..."
                           class="flex-1 px-4 py-2.5 rounded-xl border border-emerald-500 bg-white text-xs sm:text-sm focus:outline-none focus:ring-2 focus:ring-emerald-600">

                    <button type="submit"
                            class="px-5 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition cursor-pointer shrink-0">
                        Absen
                    </button>
                </form>

                <div class="mt-3">
                    <div class="text-[11px] text-slate-400 mb-1.5">Klik cepat NIM:</div>
                    <div class="flex flex-wrap gap-2">
                        <?php
                        $contohKode = [
                            ['nim' => '230411001', 'nama' => 'Rina Puspita'],
                            ['nim' => '230411002', 'nama' => 'Ahmad Fauzi'],
                            ['nim' => '230411003', 'nama' => 'Siti Aisyah'],
                        ];
                        foreach ($contohKode as $cp):
                        ?>
                            <button type="button"
                                    onclick="isiCepatNim('<?= htmlspecialchars($cp['nim'], ENT_QUOTES, 'UTF-8') ?>')"
                                    class="px-3 py-1 rounded-lg bg-slate-100 hover:bg-emerald-50 text-slate-700 hover:text-emerald-800 text-[11px] font-semibold transition cursor-pointer">
                                <?= htmlspecialchars($cp['nim'] . ' • ' . $cp['nama'], ENT_QUOTES, 'UTF-8') ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="lg:col-span-5 bg-white rounded-2xl border border-slate-200/90 p-5 sm:p-6 shadow-2xs text-center">
            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">QR Code Check-In Acara</h3>
            <p class="text-xs text-slate-500 mt-1 max-w-xs mx-auto">
                Tampilkan QR ini di layar/meja acara. Otomatis berganti setiap <?= QR_ROTATION_SECONDS ?> detik.
            </p>

            <div class="mt-5 inline-flex items-center justify-center p-4 rounded-2xl border border-slate-200 bg-white">
                <div id="qrCodeAsliBox"></div>
            </div>

            <div class="mt-3 flex flex-col items-center gap-1.5">
                <span id="labelKodeQrAktif" class="inline-block px-3 py-1 rounded-lg bg-slate-100 font-mono text-xs font-bold text-slate-700">
                    <?= htmlspecialchars($qrInit['code_label'], ENT_QUOTES, 'UTF-8') ?>
                </span>
                <span id="labelTimerQr" class="text-[11px] font-semibold text-emerald-700">
                    Perubahan berikutnya: <?= (int) $qrInit['remaining_sec'] ?> detik
                </span>
            </div>

            <div class="mt-4">
                <button type="button" onclick="unduhQrAcara()"
                        class="inline-flex items-center justify-center gap-1.5 px-5 py-2.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs sm:text-sm font-bold transition cursor-pointer">
                    <span>↓ Unduh QR Saat Ini</span>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- TAB 2: ABSENSI MANUAL -->
<div id="panel-manual" class="ruang-panel anim-ruang-panel <?= $activeTab === 'manual' ? '' : 'hidden' ?>">
    <div class="bg-white rounded-2xl border border-slate-200/90 p-5 sm:p-6 shadow-2xs">
        <div class="mb-5">
            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Input Kehadiran Manual</h3>
            <p class="text-xs text-slate-500 mt-0.5">Catat kehadiran langsung beserta tanda tangan digital</p>
        </div>

        <form id="formAbsensiManual" method="POST" action="ruang_absensi.php?acara_id=<?= $acaraId ?>&tab=manual"
              onsubmit="lampirkanTandaTangan()" class="space-y-4 text-xs sm:text-sm">
            <input type="hidden" name="act" value="absen_manual">
            <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
            <input type="hidden" name="tab" value="manual">
            <input type="hidden" id="inputTandaTangan" name="tanda_tangan" value="">

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-bold text-slate-800 mb-1.5">
                        NIM / ID <span class="text-rose-600">*</span>
                    </label>
                    <input type="text" name="nim_id" required
                           placeholder="cth: 230411005"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-800 mb-1.5">
                        Nama Lengkap <span class="text-rose-600">*</span>
                    </label>
                    <input type="text" name="nama_lengkap" required
                           placeholder="Nama lengkap"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-bold text-slate-800 mb-1.5">
                        Instansi / Prodi <span class="text-rose-600">*</span>
                    </label>
                    <input type="text" name="instansi_prodi" required
                           placeholder="cth: Teknik Informatika / Univ. X"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-800 mb-1.5">
                        No. HP / WhatsApp
                    </label>
                    <input type="text" name="no_hp"
                           placeholder="08xxxxxxxxxxx"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
            </div>

            <div>
                <div class="flex items-center justify-between gap-2 mb-1.5">
                    <label class="text-xs font-bold text-slate-800">Tanda Tangan Digital</label>
                    <button type="button" onclick="hapusTandaTangan()"
                            class="text-xs font-bold text-rose-600 hover:text-rose-700 cursor-pointer">
                        Hapus Tanda Tangan
                    </button>
                </div>

                <div class="rounded-2xl border border-dashed border-slate-300 bg-white overflow-hidden">
                    <canvas id="canvasTtd" class="w-full h-44 block touch-none cursor-crosshair"></canvas>
                </div>
                <p class="text-[11px] text-slate-400 mt-1">
                    Goreskan tanda tangan menggunakan mouse atau jari pada layar sentuh.
                </p>
            </div>

            <button type="submit"
                    class="w-full py-3 px-4 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-extrabold shadow-2xs transition cursor-pointer">
                ✓ Simpan Kehadiran
            </button>
        </form>
    </div>
</div>

<!-- TAB 3: DAFTAR HADIR (AKSI HANYA HAPUS) -->
<div id="panel-daftar" class="ruang-panel anim-ruang-panel <?= $activeTab === 'daftar' ? '' : 'hidden' ?>">
    <div id="areaCetakPdf" class="bg-white rounded-2xl border border-slate-200/90 p-5 sm:p-6 shadow-2xs">
        <div id="kopCetakDaftarHadir" class="mb-4 pb-3 border-b border-slate-300">
            <h2 style="font-size:16px;font-weight:800;margin:0;color:#064e3b;">DAFTAR HADIR ACARA — HADIRA UNWAHAS</h2>
            <p style="font-size:12px;margin:4px 0 0;color:#1e293b;">
                <strong><?= htmlspecialchars($judulAcaraStr, ENT_QUOTES, 'UTF-8') ?></strong> (<?= htmlspecialchars($kodeAcaraBadge, ENT_QUOTES, 'UTF-8') ?>)
            </p>
            <p style="font-size:11px;margin:2px 0 0;color:#475569;">
                Tanggal: <?= htmlspecialchars($tanggalAcaraStr, ENT_QUOTES, 'UTF-8') ?> • Lokasi: <?= htmlspecialchars($lokasiAcaraStr, ENT_QUOTES, 'UTF-8') ?> • Total Hadir: <?= $totalHadirAcara ?>
            </p>
        </div>

        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
            <div>
                <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Daftar Hadir</h3>
                <p class="text-xs text-slate-500 mt-0.5">
                    Total hadir tercatat: <strong><?= $totalHadirAcara ?></strong> peserta
                </p>
            </div>

            <input type="text" id="cariDaftarHadirTabel"
                   placeholder="Cari nama, NIM/ID, instansi/prodi..."
                   class="w-full sm:w-64 px-3.5 py-2 text-xs sm:text-sm rounded-xl border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
        </div>

        <div class="overflow-x-auto">
            <table id="tabelDaftarHadirAcara" class="w-full text-left border-collapse text-xs sm:text-sm">
                <thead>
                    <tr class="bg-slate-50/90 border-b border-slate-200 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                        <th class="py-3 px-3">NO</th>
                        <th class="py-3 px-3">NIM / ID</th>
                        <th class="py-3 px-3">NAMA</th>
                        <th class="py-3 px-3">INSTANSI / PRODI</th>
                        <th class="py-3 px-3">METODE</th>
                        <th class="py-3 px-3">WAKTU</th>
                        <th class="py-3 px-3">TANDA TANGAN</th>
                        <th class="py-3 px-3 text-right no-print-col">AKSI</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($daftarHadir)): ?>
                        <tr>
                            <td colspan="8" class="py-10 px-4 text-center text-xs sm:text-sm text-slate-400">
                                Belum ada catatan kehadiran pada acara ini.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($daftarHadir as $idxH => $dh): ?>
                            <?php
                            $relTtd = (string) ($dh['ttd_path'] ?? '');
                            $ttdUrl = ($relTtd !== '' && str_starts_with($relTtd, 'uploads/ttd/')) ? baseUrl($relTtd) : '';
                            ?>
                            <tr class="dh-row hover:bg-emerald-50/40 transition">
                                <td class="py-3 px-3 text-slate-500"><?= $idxH + 1 ?></td>
                                <td class="py-3 px-3 font-mono text-xs text-slate-700 whitespace-nowrap"><?= htmlspecialchars($dh['nim_id'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="py-3 px-3 font-bold text-slate-900"><?= htmlspecialchars($dh['nama_peserta'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="py-3 px-3 text-slate-600"><?= htmlspecialchars($dh['instansi_prodi'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="py-3 px-3 whitespace-nowrap">
                                    <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-slate-100 text-slate-700">
                                        <?= htmlspecialchars($dh['metode'] ?: 'manual', ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                                <td class="py-3 px-3 text-xs text-slate-500 whitespace-nowrap">
                                    <?= !empty($dh['waktu_checkin']) ? date('d M Y H:i', strtotime($dh['waktu_checkin'])) : '-' ?>
                                </td>
                                <td class="py-3 px-3 text-xs whitespace-nowrap">
                                    <?php if ($ttdUrl !== ''): ?>
                                        <button type="button"
                                                onclick="lihatTandaTanganModal('<?= htmlspecialchars($ttdUrl, ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars($dh['nama_peserta'], ENT_QUOTES, 'UTF-8') ?>')"
                                                class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold cursor-pointer">
                                            Lihat TTD
                                        </button>
                                    <?php else: ?>
                                        <span class="text-slate-400">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3 px-3 text-right whitespace-nowrap no-print-col">
                                    <form method="POST" action="ruang_absensi.php?acara_id=<?= $acaraId ?>&tab=daftar" class="inline"
                                          onsubmit="return confirm('Hapus catatan kehadiran ini?');">
                                        <input type="hidden" name="act" value="hapus_kehadiran">
                                        <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                                        <input type="hidden" name="tab" value="daftar">
                                        <input type="hidden" name="absensi_id" value="<?= (int) $dh['absensi_id'] ?>">
                                        <button type="submit"
                                                class="px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-bold cursor-pointer">
                                            Hapus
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
</div>

<!-- TAB 4: DOKUMENTASI (MIN 1, MAX 5 FOTO + HAPUS FOTO) -->
<div id="panel-dokumentasi" class="ruang-panel anim-ruang-panel <?= $activeTab === 'dokumentasi' ? '' : 'hidden' ?>">
    <div class="bg-white rounded-2xl border border-slate-200/90 p-5 sm:p-6 shadow-2xs">
        <form id="formUploadDokumentasi" method="POST"
              action="ruang_absensi.php?acara_id=<?= $acaraId ?>&tab=dokumentasi"
              enctype="multipart/form-data">
            <input type="hidden" name="act" value="upload_dokumentasi">
            <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
            <input type="hidden" name="tab" value="dokumentasi">
            <input type="file" id="inputFotoDokumentasi" name="foto_dokumentasi[]"
                   accept="image/jpeg,image/png,image/webp" multiple class="hidden"
                   onchange="validasiPreviewDokumentasi(this)">

            <div class="rounded-2xl border border-dashed border-slate-300 bg-slate-50/40 p-6 sm:p-8 text-center">
                <div class="w-9 h-9 rounded-xl bg-emerald-700 text-white font-bold text-base flex items-center justify-center mx-auto mb-3">
                    ↑
                </div>

                <h3 class="text-base font-extrabold text-slate-900">Unggah Foto Dokumentasi Acara</h3>
                <p class="text-xs text-slate-400 mt-1">
                    Minimal 1 foto, maksimal 5 foto per unggahan (JPG, PNG, WEBP • maks. 6MB per file)
                </p>

                <div class="mt-4 max-w-lg mx-auto flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5">
                    <input type="text" name="keterangan"
                           placeholder="Keterangan foto (opsional)"
                           class="flex-1 px-3.5 py-2 rounded-xl border border-slate-200 bg-white text-xs sm:text-sm focus:outline-none focus:ring-2 focus:ring-emerald-600">

                    <button type="button" onclick="document.getElementById('inputFotoDokumentasi').click()"
                            class="px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition cursor-pointer shrink-0">
                        ↑ Pilih Foto
                    </button>
                </div>

                <div id="infoFileTerpilih" class="mt-3 text-xs font-semibold text-slate-600"></div>
                <div id="previewFotoDokumentasi" class="mt-3 grid grid-cols-2 sm:grid-cols-5 gap-2.5 max-w-2xl mx-auto"></div>

                <div id="wrapBtnKirimDokumentasi" class="hidden mt-4">
                    <button type="submit"
                            class="px-5 py-2 rounded-xl bg-emerald-800 hover:bg-emerald-700 text-white text-xs sm:text-sm font-extrabold transition cursor-pointer">
                        Simpan Dokumentasi
                    </button>
                </div>
            </div>
        </form>

        <div class="mt-6">
            <?php if (empty($dokumentasiList)): ?>
                <p class="py-6 text-center text-xs sm:text-sm text-slate-400">
                    Belum ada foto dokumentasi untuk acara ini.
                </p>
            <?php else: ?>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
                    <?php foreach ($dokumentasiList as $dok): ?>
                        <div class="rounded-xl border border-slate-200 overflow-hidden bg-slate-50/40 flex flex-col justify-between">
                            <img src="<?= htmlspecialchars(baseUrl($dok['file_path']), ENT_QUOTES, 'UTF-8') ?>"
                                 alt="Dokumentasi Acara"
                                 class="w-full h-36 object-cover">
                            <div class="p-2.5 text-xs space-y-2">
                                <div>
                                    <div class="font-semibold text-slate-800 truncate">
                                        <?= htmlspecialchars($dok['keterangan'] ?: 'Dokumentasi Acara', ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                    <div class="text-[10px] text-slate-400 mt-0.5">
                                        <?= !empty($dok['uploaded_at']) ? date('d M Y H:i', strtotime($dok['uploaded_at'])) : '' ?>
                                        <?php if (!empty($dok['nama_pengunggah'])): ?>
                                            • <?= htmlspecialchars($dok['nama_pengunggah'], ENT_QUOTES, 'UTF-8') ?>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <form method="POST" action="ruang_absensi.php?acara_id=<?= $acaraId ?>&tab=dokumentasi"
                                      onsubmit="return confirm('Hapus foto dokumentasi ini?');">
                                    <input type="hidden" name="act" value="hapus_dokumentasi">
                                    <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                                    <input type="hidden" name="tab" value="dokumentasi">
                                    <input type="hidden" name="dokumentasi_id" value="<?= (int) $dok['id'] ?>">
                                    <button type="submit"
                                            class="w-full py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 text-[11px] font-bold transition cursor-pointer">
                                        Hapus Foto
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

<!-- MODAL LIHAT TANDA TANGAN DIGITAL -->
<div id="modalLihatTtd"
     class="hidden fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/55"
     role="dialog" aria-modal="true" onclick="if(event.target===this)tutupModalTtd()">
    <div class="w-full max-w-md rounded-2xl bg-white border border-slate-200 shadow-2xl p-5">
        <div class="flex items-center justify-between gap-2 pb-3 mb-3 border-b border-slate-100">
            <h4 id="judulModalTtd" class="text-sm sm:text-base font-extrabold text-slate-900 truncate">Tanda Tangan Digital</h4>
            <button type="button" onclick="tutupModalTtd()"
                    class="w-8 h-8 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-600 font-bold text-sm cursor-pointer">
                ✕
            </button>
        </div>
        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3 flex items-center justify-center">
            <img id="imgPreviewTtd" src="" alt="Tanda Tangan" class="max-h-52 object-contain">
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
<script>
const QR_INTERVAL_SEC = <?= (int) QR_ROTATION_SECONDS ?>;
const ACARA_ID_AKTIF  = <?= (int) $acaraId ?>;
const META_ACARA_EXPORT = {
    judul: <?= json_encode($judulAcaraStr, JSON_UNESCAPED_UNICODE) ?>,
    kode: <?= json_encode($kodeAcaraBadge, JSON_UNESCAPED_UNICODE) ?>,
    tanggal: <?= json_encode($tanggalAcaraStr, JSON_UNESCAPED_UNICODE) ?>,
    lokasi: <?= json_encode($lokasiAcaraStr, JSON_UNESCAPED_UNICODE) ?>,
    fakultas: <?= json_encode($fakultasSingkat, JSON_UNESCAPED_UNICODE) ?>
};

let qrDataAktif = <?= json_encode($qrInit, JSON_UNESCAPED_UNICODE) ?>;
let qrTimerHandle = null;

function togglePrintDownloadMenu(ev) {
    if (ev) ev.stopPropagation();
    const menu = document.getElementById('menuPrintDownload');
    if (!menu) return;
    menu.classList.toggle('hidden');
}

function tutupPrintDownloadMenu() {
    const menu = document.getElementById('menuPrintDownload');
    if (menu) menu.classList.add('hidden');
}

function pilihAksiExport(tipe) {
    tutupPrintDownloadMenu();
    if (tipe === 'pdf') {
        bukaHalamanPrintPdf();
    } else if (tipe === 'excel') {
        downloadExcelBerstyle();
    }
}

document.addEventListener('click', function (ev) {
    const wrap = document.getElementById('wrapPrintDownloadMenu');
    if (wrap && !wrap.contains(ev.target)) {
        tutupPrintDownloadMenu();
    }
});

function gantiTabRuang(tab) {
    const valid = ['scan', 'manual', 'daftar', 'dokumentasi'];
    const target = valid.includes(tab) ? tab : 'scan';

    document.querySelectorAll('.ruang-panel').forEach(p => p.classList.add('hidden'));
    const activePanel = document.getElementById('panel-' + target);
    if (activePanel) {
        activePanel.classList.remove('hidden');
        activePanel.classList.remove('anim-ruang-panel');
        void activePanel.offsetWidth;
        activePanel.classList.add('anim-ruang-panel');
    }

    document.querySelectorAll('.ruang-tab-btn').forEach(btn => {
        const isCurrent = btn.getAttribute('data-tab') === target;
        btn.classList.toggle('border-emerald-700', isCurrent);
        btn.classList.toggle('text-emerald-900', isCurrent);
        btn.classList.toggle('border-transparent', !isCurrent);
        btn.classList.toggle('text-slate-600', !isCurrent);
    });

    if (target === 'manual') {
        setTimeout(resizeCanvasTtd, 40);
    }
}

function renderQrDariData(data) {
    const box = document.getElementById('qrCodeAsliBox');
    const lblCode = document.getElementById('labelKodeQrAktif');
    const linkForm = document.getElementById('linkBukaFormQr');
    if (!box || typeof window.QRCode !== 'function' || !data || !data.payload) return;

    box.innerHTML = '';
    new QRCode(box, {
        text: String(data.payload),
        width: 164,
        height: 164,
        colorDark: '#0f172a',
        colorLight: '#ffffff',
        correctLevel: QRCode.CorrectLevel.M
    });

    if (lblCode && data.code_label) {
        lblCode.textContent = String(data.code_label);
    }
    if (linkForm && data.payload) {
        linkForm.href = String(data.payload);
    }
}

function updateTampilanCountdown(sisaDetik) {
    const sec = Math.max(1, Number(sisaDetik) || QR_INTERVAL_SEC);
    const badge = document.getElementById('badgeCountdownQr');
    const timer = document.getElementById('labelTimerQr');
    if (badge) badge.textContent = `Berganti dalam ${sec}d`;
    if (timer) timer.textContent = `Perubahan berikutnya: ${sec} detik`;
}

async function sinkronkanQrKeServer() {
    if (!ACARA_ID_AKTIF) return;
    try {
        const res = await fetch(`ruang_absensi.php?acara_id=${ACARA_ID_AKTIF}&ajax_qr=1&_=${Date.now()}`, {
            cache: 'no-store'
        });
        if (!res.ok) return;
        const json = await res.json();
        if (json && json.payload) {
            const slotBerubah = Number(json.slot) !== Number(qrDataAktif.slot);
            qrDataAktif = json;
            if (slotBerubah) {
                renderQrDariData(qrDataAktif);
            }
            updateTampilanCountdown(json.remaining_sec);
        }
    } catch (e) {
        // Pertahankan tampilan saat koneksi sesaat terputus
    }
}

function mulaiRotasiQr5Detik() {
    if (!ACARA_ID_AKTIF) return;
    renderQrDariData(qrDataAktif);
    updateTampilanCountdown(qrDataAktif.remaining_sec);

    if (qrTimerHandle) clearInterval(qrTimerHandle);
    qrTimerHandle = setInterval(() => {
        const nowSec = Math.floor(Date.now() / 1000);
        const rem = QR_INTERVAL_SEC - (nowSec % QR_INTERVAL_SEC);
        updateTampilanCountdown(rem);

        if (rem === QR_INTERVAL_SEC) {
            sinkronkanQrKeServer();
        }
    }, 1000);
}

async function salinLinkQrAcara() {
    const url = qrDataAktif && qrDataAktif.payload ? String(qrDataAktif.payload) : '';
    const statusEl = document.getElementById('statusSalinLink');
    if (!url) return;

    try {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            await navigator.clipboard.writeText(url);
        }
        if (statusEl) {
            statusEl.textContent = 'Link form aktif tersalin';
            setTimeout(() => { statusEl.textContent = ''; }, 2500);
        }
    } catch (e) {
        if (statusEl) {
            statusEl.textContent = 'Salin manual dari tombol Buka Form Peserta';
            setTimeout(() => { statusEl.textContent = ''; }, 3000);
        }
    }
}

function isiCepatNim(nim) {
    const inp = document.getElementById('inputScanCepat');
    if (inp) {
        inp.value = nim;
        inp.focus();
    }
}

function unduhQrAcara() {
    const box = document.getElementById('qrCodeAsliBox');
    if (!box) return;

    const canvas = box.querySelector('canvas');
    const img = box.querySelector('img');

    let dataUrl = '';
    if (canvas) {
        dataUrl = canvas.toDataURL('image/png');
    } else if (img && img.src) {
        dataUrl = img.src;
    }

    if (!dataUrl) return;
    const link = document.createElement('a');
    const slotTag = qrDataAktif && qrDataAktif.slot ? `-s${qrDataAktif.slot}` : '';
    link.download = 'qr-<?= htmlspecialchars(strtolower($kodeAcaraBadge), ENT_QUOTES, 'UTF-8') ?>' + slotTag + '.png';
    link.href = dataUrl;
    link.click();
}

function ambilDataTabelDaftarHadir() {
    const rows = document.querySelectorAll('#tabelDaftarHadirAcara tbody tr.dh-row');
    const list = [];
    rows.forEach((tr, index) => {
        if (tr.style.display === 'none') return;
        const tds = tr.querySelectorAll('td');
        if (tds.length < 7) return;
        const hasTtd = tds[6].querySelector('button') !== null;
        list.push({
            no: index + 1,
            nimId: tds[1].textContent.trim(),
            nama: tds[2].textContent.trim(),
            instansi: tds[3].textContent.trim(),
            metode: tds[4].textContent.trim(),
            waktu: tds[5].textContent.trim(),
            ttd: hasTtd ? 'Ada' : '-'
        });
    });
    return list;
}

function escHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

// Masuk ke halaman print browser agar pengguna bisa pilih Print atau Simpan PDF
function bukaHalamanPrintPdf() {
    gantiTabRuang('daftar');
    setTimeout(() => {
        window.print();
    }, 120);
}

// Download Excel (.XLS) ber-style via data URI HTML table (tidak diblokir browser)
function downloadExcelBerstyle() {
    const dataRows = ambilDataTabelDaftarHadir();
    const fileName = 'daftar-hadir-<?= htmlspecialchars(strtolower($kodeAcaraBadge), ENT_QUOTES, 'UTF-8') ?>.xls';

    const bodyRowsHtml = dataRows.length > 0
        ? dataRows.map((r, idx) => {
            const bg = idx % 2 === 1 ? '#f0fdf4' : '#ffffff';
            return `<tr style="background:${bg};">
                <td style="border:1px solid #cbd5e1;padding:6px 8px;text-align:center;">${r.no}</td>
                <td style="border:1px solid #cbd5e1;padding:6px 8px;mso-number-format:'\\@';">${escHtml(r.nimId)}</td>
                <td style="border:1px solid #cbd5e1;padding:6px 8px;font-weight:bold;color:#0f172a;">${escHtml(r.nama)}</td>
                <td style="border:1px solid #cbd5e1;padding:6px 8px;color:#334155;">${escHtml(r.instansi)}</td>
                <td style="border:1px solid #cbd5e1;padding:6px 8px;text-align:center;">${escHtml(r.metode)}</td>
                <td style="border:1px solid #cbd5e1;padding:6px 8px;">${escHtml(r.waktu)}</td>
                <td style="border:1px solid #cbd5e1;padding:6px 8px;text-align:center;">${escHtml(r.ttd)}</td>
            </tr>`;
        }).join('')
        : `<tr>
            <td colspan="7" style="border:1px solid #cbd5e1;padding:12px;text-align:center;color:#64748b;font-style:italic;">
                Belum ada peserta yang tercatat hadir pada acara ini.
            </td>
        </tr>`;

    const htmlExcel = `<html xmlns:o="urn:schemas-microsoft-com:office:office"
        xmlns:x="urn:schemas-microsoft-com:office:excel"
        xmlns="http://www.w3.org/TR/REC-html40">
    <head>
        <meta charset="UTF-8">
        <!--[if gte mso 9]><xml><x:ExcelWorkbook><x:ExcelWorksheets><x:ExcelWorksheet>
        <x:Name>Daftar Hadir</x:Name>
        <x:WorksheetOptions><x:DisplayGridlines/></x:WorksheetOptions>
        </x:ExcelWorksheet></x:ExcelWorksheets></x:ExcelWorkbook></xml><![endif]-->
    </head>
    <body style="font-family:Calibri,Arial,sans-serif;">
        <table style="border-collapse:collapse;width:100%;">
            <tr>
                <td colspan="7" style="font-size:15pt;font-weight:bold;color:#064e3b;padding:4px 0;">
                    REKAP DAFTAR HADIR — HADIRA UNWAHAS
                </td>
            </tr>
            <tr>
                <td colspan="7" style="font-size:10.5pt;font-weight:bold;color:#1e293b;padding:2px 0;">
                    Acara: ${escHtml(META_ACARA_EXPORT.judul)} (${escHtml(META_ACARA_EXPORT.kode)})
                </td>
            </tr>
            <tr>
                <td colspan="7" style="font-size:10pt;color:#475569;padding:2px 0 10px;">
                    Tanggal: ${escHtml(META_ACARA_EXPORT.tanggal)} &nbsp;|&nbsp; Lokasi: ${escHtml(META_ACARA_EXPORT.lokasi)} &nbsp;|&nbsp; Total Hadir: ${dataRows.length}
                </td>
            </tr>
            <thead>
                <tr style="background:#047857;color:#ffffff;font-size:10pt;font-weight:bold;">
                    <th style="border:1px solid #047857;padding:8px;text-align:center;">NO</th>
                    <th style="border:1px solid #047857;padding:8px;text-align:left;">NIM / ID</th>
                    <th style="border:1px solid #047857;padding:8px;text-align:left;">NAMA LENGKAP</th>
                    <th style="border:1px solid #047857;padding:8px;text-align:left;">INSTANSI / PRODI</th>
                    <th style="border:1px solid #047857;padding:8px;text-align:center;">METODE</th>
                    <th style="border:1px solid #047857;padding:8px;text-align:left;">WAKTU CHECK-IN</th>
                    <th style="border:1px solid #047857;padding:8px;text-align:center;">TTD</th>
                </tr>
            </thead>
            <tbody style="font-size:10pt;">
                ${bodyRowsHtml}
            </tbody>
        </table>
    </body>
    </html>`;

    const link = document.createElement('a');
    link.href = 'data:application/vnd.ms-excel;charset=utf-8,' + encodeURIComponent(htmlExcel);
    link.download = fileName;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

let ttdCtx = null;
let sedangMenggambar = false;
let sudahAdaTtd = false;

function resizeCanvasTtd() {
    const canvas = document.getElementById('canvasTtd');
    if (!canvas) return;
    const rect = canvas.getBoundingClientRect();
    if (rect.width <= 0 || rect.height <= 0) return;

    const prevData = sudahAdaTtd ? canvas.toDataURL('image/png') : null;
    canvas.width = Math.floor(rect.width);
    canvas.height = Math.floor(rect.height);

    ttdCtx = canvas.getContext('2d');
    ttdCtx.lineCap = 'round';
    ttdCtx.lineJoin = 'round';
    ttdCtx.lineWidth = 2.4;
    ttdCtx.strokeStyle = '#0f172a';

    if (prevData) {
        const img = new Image();
        img.onload = () => ttdCtx.drawImage(img, 0, 0, canvas.width, canvas.height);
        img.src = prevData;
    }
}

function posisiTtd(e, canvas) {
    const rect = canvas.getBoundingClientRect();
    const clientX = e.touches ? e.touches[0].clientX : e.clientX;
    const clientY = e.touches ? e.touches[0].clientY : e.clientY;
    return {
        x: clientX - rect.left,
        y: clientY - rect.top
    };
}

function initTtdCanvas() {
    const canvas = document.getElementById('canvasTtd');
    if (!canvas) return;
    resizeCanvasTtd();

    const mulai = (e) => {
        if (!ttdCtx) resizeCanvasTtd();
        sedangMenggambar = true;
        sudahAdaTtd = true;
        const p = posisiTtd(e, canvas);
        ttdCtx.beginPath();
        ttdCtx.moveTo(p.x, p.y);
    };

    const gerak = (e) => {
        if (!sedangMenggambar || !ttdCtx) return;
        const p = posisiTtd(e, canvas);
        ttdCtx.lineTo(p.x, p.y);
        ttdCtx.stroke();
    };

    const selesai = () => {
        if (!sedangMenggambar || !ttdCtx) return;
        sedangMenggambar = false;
        ttdCtx.closePath();
    };

    canvas.addEventListener('mousedown', mulai);
    canvas.addEventListener('mousemove', gerak);
    window.addEventListener('mouseup', selesai);

    canvas.addEventListener('touchstart', (e) => { e.preventDefault(); mulai(e); }, { passive: false });
    canvas.addEventListener('touchmove', (e) => { e.preventDefault(); gerak(e); }, { passive: false });
    window.addEventListener('touchend', selesai);
    window.addEventListener('resize', resizeCanvasTtd);
}

function hapusTandaTangan() {
    const canvas = document.getElementById('canvasTtd');
    if (!canvas || !ttdCtx) return;
    ttdCtx.clearRect(0, 0, canvas.width, canvas.height);
    sudahAdaTtd = false;
    const hid = document.getElementById('inputTandaTangan');
    if (hid) hid.value = '';
}

function lampirkanTandaTangan() {
    const canvas = document.getElementById('canvasTtd');
    const hid = document.getElementById('inputTandaTangan');
    if (canvas && hid && sudahAdaTtd) {
        hid.value = canvas.toDataURL('image/png');
    }
}

function lihatTandaTanganModal(url, nama) {
    const modal = document.getElementById('modalLihatTtd');
    const img = document.getElementById('imgPreviewTtd');
    const title = document.getElementById('judulModalTtd');
    if (img) img.src = url;
    if (title) title.textContent = 'Tanda Tangan • ' + nama;
    if (modal) {
        if (modal.parentElement !== document.body) document.body.appendChild(modal);
        modal.classList.remove('hidden');
    }
}

function tutupModalTtd() {
    const modal = document.getElementById('modalLihatTtd');
    if (modal) modal.classList.add('hidden');
}

function validasiPreviewDokumentasi(input) {
    const minFoto = 1;
    const maxFoto = 5;
    const files = Array.from(input.files || []);
    const info = document.getElementById('infoFileTerpilih');
    const prev = document.getElementById('previewFotoDokumentasi');
    const btnWrap = document.getElementById('wrapBtnKirimDokumentasi');

    if (prev) prev.innerHTML = '';

    if (files.length === 0) {
        if (info) info.textContent = '';
        if (btnWrap) btnWrap.classList.add('hidden');
        return;
    }

    if (files.length > maxFoto) {
        alert(`Maksimal upload ${maxFoto} foto dokumentasi dalam satu kali kirim.`);
        input.value = '';
        if (info) info.textContent = `Dipilih ${files.length} foto (melebihi batas maksimal ${maxFoto} foto).`;
        if (btnWrap) btnWrap.classList.add('hidden');
        return;
    }

    if (info) {
        info.className = 'mt-3 text-xs font-bold text-emerald-800';
        info.textContent = `${files.length} foto dipilih (memenuhi syarat min. ${minFoto} & maks. ${maxFoto} foto).`;
    }
    if (btnWrap) btnWrap.classList.remove('hidden');

    files.forEach(file => {
        const reader = new FileReader();
        reader.onload = (ev) => {
            if (!prev) return;
            const box = document.createElement('div');
            box.className = 'rounded-xl overflow-hidden border border-slate-200 bg-white h-24';
            const img = document.createElement('img');
            img.src = ev.target.result;
            img.alt = file.name;
            img.className = 'w-full h-full object-cover';
            box.appendChild(img);
            prev.appendChild(box);
        };
        reader.readAsDataURL(file);
    });
}

(function initCariDaftarHadir() {
    const inp = document.getElementById('cariDaftarHadirTabel');
    const rows = document.querySelectorAll('#tabelDaftarHadirAcara tbody tr.dh-row');
    if (!inp || !rows.length) return;

    inp.addEventListener('input', function () {
        const q = inp.value.trim().toLowerCase();
        rows.forEach(r => {
            r.style.display = (!q || r.textContent.toLowerCase().includes(q)) ? '' : 'none';
        });
    });
})();

window.addEventListener('beforeunload', function () {
    if (qrTimerHandle) clearInterval(qrTimerHandle);
});

window.addEventListener('DOMContentLoaded', function () {
    mulaiRotasiQr5Detik();
    initTtdCanvas();
});
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
