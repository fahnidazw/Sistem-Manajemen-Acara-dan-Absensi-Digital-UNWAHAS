<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Ruang Scan & Absensi';
$activeNav = 'scan_absensi';
$subLabel  = 'QR acara dinamis tiap 5 detik, absensi manual + TTD, daftar hadir, dan dokumentasi';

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
            if (!empty($r['id'])) return (int) $r['id'];
        }
    }

    $res = mysqli_query($koneksi, "SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");
    if ($res && ($row = mysqli_fetch_assoc($res))) return (int) $row['id'];

    $resAny = mysqli_query($koneksi, "SELECT id FROM users ORDER BY id ASC LIMIT 1");
    if ($resAny && ($rowAny = mysqli_fetch_assoc($resAny))) return (int) $rowAny['id'];

    return 0;
}

function getOrCreateDefaultSesi(mysqli $koneksi, int $acaraId): int
{
    if (!tableExistsRuang($koneksi, 'sesi_absensi') || $acaraId <= 0) return 0;

    $stmt = mysqli_prepare($koneksi, "SELECT id FROM sesi_absensi WHERE acara_id = ? ORDER BY is_open DESC, id ASC LIMIT 1");
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $acaraId);
        mysqli_stmt_execute($stmt);
        $r = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (!empty($r['id'])) return (int) $r['id'];
    }

    $namaSesi = 'Sesi Utama';
    $stmtIns = mysqli_prepare(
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
    if (!tableExistsRuang($koneksi, 'pendaftaran')) return 0;

    $usedIds = [];
    if ($sesiId > 0 && tableExistsRuang($koneksi, 'absensi')) {
        $stmtUsed = mysqli_prepare($koneksi, "SELECT pendaftaran_id FROM absensi WHERE sesi_absensi_id = ?");
        if ($stmtUsed) {
            mysqli_stmt_bind_param($stmtUsed, 'i', $sesiId);
            mysqli_stmt_execute($stmtUsed);
            $resUsed = mysqli_stmt_get_result($stmtUsed);
            while ($ru = mysqli_fetch_assoc($resUsed)) {
                if (!empty($ru['pendaftaran_id'])) $usedIds[(int) $ru['pendaftaran_id']] = true;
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
            if (!empty($r['id'])) return (int) $r['id'];
        }
    }

    $stmtAc = mysqli_prepare($koneksi, "SELECT id FROM pendaftaran WHERE acara_id = ?{$notInSql} ORDER BY id ASC LIMIT 1");
    if ($stmtAc) {
        mysqli_stmt_bind_param($stmtAc, 'i', $acaraId);
        mysqli_stmt_execute($stmtAc);
        $rAc = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAc));
        mysqli_stmt_close($stmtAc);
        if (!empty($rAc['id'])) return (int) $rAc['id'];
    }

    $sqlAny = "SELECT id FROM pendaftaran" .
        (!empty($usedIds) ? ' WHERE id NOT IN (' . implode(',', array_map('intval', array_keys($usedIds))) . ')' : '') .
        " ORDER BY id ASC LIMIT 1";

    if ($resAny = mysqli_query($koneksi, $sqlAny)) {
        if ($rAny = mysqli_fetch_assoc($resAny)) return (int) $rAny['id'];
    }

    $stmtFb = mysqli_prepare($koneksi, "SELECT id FROM pendaftaran WHERE acara_id = ? ORDER BY id ASC LIMIT 1");
    if ($stmtFb) {
        mysqli_stmt_bind_param($stmtFb, 'i', $acaraId);
        mysqli_stmt_execute($stmtFb);
        $rFb = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtFb));
        mysqli_stmt_close($stmtFb);
        if (!empty($rFb['id'])) return (int) $rFb['id'];
    }

    $resGlobal = mysqli_query($koneksi, "SELECT id FROM pendaftaran ORDER BY id ASC LIMIT 1");
    if ($resGlobal && ($rG = mysqli_fetch_assoc($resGlobal))) return (int) $rG['id'];

    return 0;
}

function packCatatanAbsensi(array $meta, string $existingRaw = ''): string
{
    $existingMeta = [];

    if ($existingRaw !== '' && str_starts_with($existingRaw, 'ABS_META:')) {
        $decoded = json_decode(substr($existingRaw, strlen('ABS_META:')), true);
        if (is_array($decoded)) $existingMeta = $decoded;
    } elseif ($existingRaw !== '' && str_starts_with($existingRaw, 'TTD:')) {
        $existingMeta['ttd'] = trim(substr($existingRaw, 4));
    } elseif ($existingRaw !== '') {
        $existingMeta['catatan'] = $existingRaw;
    }

    foreach ($meta as $k => $v) {
        if ($v !== null && $v !== '') $existingMeta[$k] = $v;
    }

    return 'ABS_META:' . json_encode($existingMeta, JSON_UNESCAPED_UNICODE);
}

function unpackCatatanAbsensi(?string $raw): array
{
    $out = [
        'nim_id' => '',
        'nama_peserta' => '',
        'instansi_prodi' => '',
        'no_hp' => '',
        'ttd' => '',
        'catatan' => '',
    ];

    if (!$raw) return $out;

    if (str_starts_with($raw, 'ABS_META:')) {
        $decoded = json_decode(substr($raw, strlen('ABS_META:')), true);
        if (is_array($decoded)) return array_merge($out, array_intersect_key($decoded, $out));
    } elseif (str_starts_with($raw, 'TTD:')) {
        $out['ttd'] = trim(substr($raw, 4));
    } else {
        $out['catatan'] = $raw;
    }

    return $out;
}

/* METADATA DOKUMENTASI DISIMPAN DI KOLOM keterangan YANG SUDAH ADA */
function encodeDokumentasiMeta(string $key, string $title, string $notes = ''): string
{
    return 'DOC|' . $key . '|' . trim($title) . '|' . trim($notes);
}

function parseDokumentasiMeta(?string $raw): array
{
    $raw = trim((string) $raw);

    if (str_starts_with($raw, 'DOC|')) {
        $parts = explode('|', $raw, 4);
        return [
            'key' => $parts[1] ?? 'tambahan',
            'title' => $parts[2] ?? 'Dokumentasi Tambahan',
            'notes' => $parts[3] ?? '',
            'legacy' => false,
        ];
    }

    return [
        'key' => 'tambahan',
        'title' => $raw !== '' ? $raw : 'Dokumentasi Acara (Dokumentasi Lama)',
        'notes' => '',
        'legacy' => true,
    ];
}

$kategoriDokumentasi = [
    'publikasi' => 'Flyer dan Poster Acara',
    'pembukaan' => 'Dokumentasi Pembukaan',
    'pelaksanaan' => 'Dokumentasi Pelaksanaan Kegiatan',
    'penutupan' => 'Dokumentasi Penutupan',
    'pendukung' => 'Bukti Pendukung dan Kehadiran',
];

$acaraId = (int) ($_GET['acara_id'] ?? $_POST['acara_id'] ?? 0);
$activeTab = trim((string) ($_GET['tab'] ?? $_POST['tab'] ?? 'scan'));

if (!in_array($activeTab, ['scan', 'manual', 'daftar', 'dokumentasi'], true)) {
    $activeTab = 'scan';
}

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

$flash = null;
$sessionUserId = (int) ($_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);
$petugasId = resolveUploaderUserId($koneksi, $sessionUserId);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $acaraId > 0 && $acara !== null) {
    $act = $_POST['act'] ?? '';

    if ($act === 'absen_manual') {
        $activeTab = 'manual';
        $nimManual = trim((string) ($_POST['nim_id'] ?? ''));
        $namaManual = trim((string) ($_POST['nama_lengkap'] ?? ''));
        $prodiManual = trim((string) ($_POST['instansi_prodi'] ?? ''));
        $hpManual = trim((string) ($_POST['no_hp'] ?? ''));
        $ttdDataUrl = trim((string) ($_POST['tanda_tangan'] ?? ''));

        if ($nimManual === '' || $namaManual === '' || $prodiManual === '') {
            $flash = [
                'type' => 'error',
                'title' => 'Kolom Wajib Belum Lengkap',
                'msg' => 'NIM / ID Peserta, Nama Lengkap, dan Instansi / Prodi wajib diisi.',
            ];
        } else {
            $sesiId = getOrCreateDefaultSesi($koneksi, $acaraId);
            $pendaftaranRefId = resolvePendaftaranRefId($koneksi, $acaraId, $sesiId, $nimManual);

            if ($sesiId <= 0 || $pendaftaranRefId <= 0 || !tableExistsRuang($koneksi, 'absensi')) {
                $flash = [
                    'type' => 'error',
                    'title' => 'Gagal Menyimpan',
                    'msg' => 'Sesi atau data referensi pendaftaran belum tersedia di database.',
                ];
            } else {
                $ttdRelPath = null;

                if ($ttdDataUrl !== '' && str_starts_with($ttdDataUrl, 'data:image/png;base64,')) {
                    $ttdDir = __DIR__ . '/../uploads/ttd';
                    if (!is_dir($ttdDir)) @mkdir($ttdDir, 0775, true);

                    $rawBase64 = substr($ttdDataUrl, strlen('data:image/png;base64,'));
                    $binPng = base64_decode($rawBase64, true);

                    if ($binPng !== false) {
                        $fileName = 'ttd_acara_' . $acaraId . '_' .
                            preg_replace('/[^a-zA-Z0-9_-]/', '', $nimManual) . '_' . time() . '.png';

                        if (@file_put_contents($ttdDir . '/' . $fileName, $binPng) !== false) {
                            $ttdRelPath = 'uploads/ttd/' . $fileName;
                        }
                    }
                }

                $catatanBaru = packCatatanAbsensi([
                    'nim_id' => $nimManual,
                    'nama_peserta' => $namaManual,
                    'instansi_prodi' => $prodiManual,
                    'no_hp' => $hpManual,
                    'ttd' => $ttdRelPath,
                ]);

                $sqlUpsertManual = "INSERT INTO absensi
                    (sesi_absensi_id, pendaftaran_id, waktu_checkin, metode, status_kehadiran, catatan, petugas_id)
                    VALUES (?, ?, NOW(), 'manual', 'hadir', ?, NULLIF(?, 0))
                    ON DUPLICATE KEY UPDATE
                    waktu_checkin = NOW(),
                    metode = 'manual',
                    status_kehadiran = 'hadir',
                    catatan = VALUES(catatan),
                    petugas_id = VALUES(petugas_id)";

                $stmtIn = mysqli_prepare($koneksi, $sqlUpsertManual);
                $okAbs = false;

                if ($stmtIn) {
                    mysqli_stmt_bind_param($stmtIn, 'iisi', $sesiId, $pendaftaranRefId, $catatanBaru, $petugasId);
                    try {
                        $okAbs = mysqli_stmt_execute($stmtIn);
                    } catch (mysqli_sql_exception $ex) {
                        $okAbs = false;
                    }
                    mysqli_stmt_close($stmtIn);
                }

                $flash = $okAbs
                    ? ['type' => 'success', 'title' => 'Kehadiran Manual Tersimpan', 'msg' => $namaManual . ' (' . $nimManual . ') berhasil dicatat hadir.']
                    : ['type' => 'error', 'title' => 'Gagal Menyimpan', 'msg' => 'Terjadi kesalahan saat menyimpan kehadiran manual.'];
            }
        }
    }

    if ($act === 'hapus_dokumentasi') {
        $activeTab = 'dokumentasi';
        $dokIdDel = (int) ($_POST['dokumentasi_id'] ?? 0);

        if ($dokIdDel > 0 && tableExistsRuang($koneksi, 'dokumentasi')) {
            $stmtGet = mysqli_prepare($koneksi, "SELECT file_path FROM dokumentasi WHERE id = ? AND acara_id = ? LIMIT 1");
            $oldPath = '';

            if ($stmtGet) {
                mysqli_stmt_bind_param($stmtGet, 'ii', $dokIdDel, $acaraId);
                mysqli_stmt_execute($stmtGet);
                $rDok = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtGet));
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

                    $flash = [
                        'type' => 'success',
                        'title' => 'Foto Dihapus',
                        'msg' => 'Foto dokumentasi acara berhasil dihapus.',
                    ];
                }
                mysqli_stmt_close($stmtDelDok);
            }
        }
    }

    if ($act === 'upload_dokumentasi') {
        $activeTab = 'dokumentasi';
        $kategori = trim((string) ($_POST['kategori_dokumentasi'] ?? ''));

        $judulTambahan = trim((string) ($_POST['judul_dokumentasi'] ?? ''));
        $catatanTambahan = trim((string) ($_POST['catatan_dokumentasi'] ?? ''));

        if (isset($kategoriDokumentasi[$kategori])) {
            $judulDok = $kategoriDokumentasi[$kategori];
            $catatanDok = '';
            $kategoriValid = true;
        } elseif ($kategori === 'tambahan' && $judulTambahan !== '') {
            $judulDok = $judulTambahan;
            $catatanDok = $catatanTambahan;
            $kategoriValid = true;
        } else {
            $judulDok = '';
            $catatanDok = '';
            $kategoriValid = false;
        }

        $names = $_FILES['foto_dokumentasi']['name'] ?? [];
        $tmps = $_FILES['foto_dokumentasi']['tmp_name'] ?? [];
        $errs = $_FILES['foto_dokumentasi']['error'] ?? [];
        $sizes = $_FILES['foto_dokumentasi']['size'] ?? [];

        if (!is_array($names)) {
            $names = [$names];
            $tmps = [$tmps];
            $errs = [$errs];
            $sizes = [$sizes];
        }

        $validIndices = [];
        foreach ($names as $i => $n) {
            if (($errs[$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE && trim((string) $n) !== '') {
                $validIndices[] = $i;
            }
        }

        $jmlDipilih = count($validIndices);
        $maxFoto = 5;

        if (!$kategoriValid) {
            $flash = [
                'type' => 'error',
                'title' => 'Kategori Belum Valid',
                'msg' => 'Pilih kategori dokumentasi yang tersedia dan isi judul untuk dokumentasi tambahan.',
            ];
        } elseif ($jmlDipilih < 1) {
            $flash = [
                'type' => 'error',
                'title' => 'Minimal 1 Foto',
                'msg' => 'Pilih minimal satu foto untuk diunggah.',
            ];
        } elseif ($jmlDipilih > $maxFoto) {
            $flash = [
                'type' => 'error',
                'title' => 'Maksimal 5 Foto',
                'msg' => 'Maksimal upload dokumentasi per kali kirim adalah 5 foto.',
            ];
        } elseif ($petugasId <= 0) {
            $flash = [
                'type' => 'error',
                'title' => 'Akun Pengunggah Tidak Ditemukan',
                'msg' => 'Tidak dapat menemukan data pengguna aktif untuk kolom uploaded_by.',
            ];
        } else {
            $allowedMime = ['image/jpeg', 'image/png', 'image/webp'];
            $maxBytes = 6 * 1024 * 1024;
            $uploadDir = __DIR__ . '/../uploads/dokumentasi';

            if (!is_dir($uploadDir)) @mkdir($uploadDir, 0775, true);

            $berhasilUpload = 0;
            $gagalPesan = [];
            $keteranganMeta = encodeDokumentasiMeta($kategori, $judulDok, $catatanDok);

            foreach ($validIndices as $idxF) {
                $errCode = (int) ($errs[$idxF] ?? UPLOAD_ERR_NO_FILE);
                $tmpPath = (string) ($tmps[$idxF] ?? '');
                $fSize = (int) ($sizes[$idxF] ?? 0);
                $orig = (string) ($names[$idxF] ?? 'foto');

                if ($errCode !== UPLOAD_ERR_OK || !is_uploaded_file($tmpPath)) {
                    $gagalPesan[] = $orig . ' gagal diunggah.';
                    continue;
                }

                if ($fSize > $maxBytes) {
                    $gagalPesan[] = $orig . ' melebihi batas 6MB.';
                    continue;
                }

                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = $finfo ? finfo_file($finfo, $tmpPath) : '';
                if ($finfo) finfo_close($finfo);

                if (!in_array($mime, $allowedMime, true)) {
                    $gagalPesan[] = $orig . ' harus berformat JPG, PNG, atau WEBP.';
                    continue;
                }

                $ext = match ($mime) {
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                    default => 'jpg',
                };

                $newFile = 'dok_' . $acaraId . '_' . uniqid('', true) . '.' . $ext;
                $dest = $uploadDir . '/' . $newFile;

                if (!move_uploaded_file($tmpPath, $dest)) {
                    $gagalPesan[] = $orig . ' gagal dipindahkan ke folder penyimpanan.';
                    continue;
                }

                $relPath = 'uploads/dokumentasi/' . $newFile;
                $stmtDok = mysqli_prepare(
                    $koneksi,
                    "INSERT INTO dokumentasi (acara_id, uploaded_by, file_path, keterangan) VALUES (?, ?, ?, ?)"
                );

                if ($stmtDok) {
                    mysqli_stmt_bind_param($stmtDok, 'iiss', $acaraId, $petugasId, $relPath, $keteranganMeta);

                    if (mysqli_stmt_execute($stmtDok)) {
                        $berhasilUpload++;
                    } else {
                        $gagalPesan[] = $orig . ' gagal dicatat ke database.';
                        @unlink($dest);
                    }
                    mysqli_stmt_close($stmtDok);
                } else {
                    $gagalPesan[] = $orig . ' gagal diproses database.';
                    @unlink($dest);
                }
            }

            if ($berhasilUpload > 0 && empty($gagalPesan)) {
                $flash = [
                    'type' => 'success',
                    'title' => 'Dokumentasi Terunggah',
                    'msg' => $berhasilUpload . ' foto berhasil ditambahkan ke ' . $judulDok . '.',
                ];
            } elseif ($berhasilUpload > 0) {
                $flash = [
                    'type' => 'error',
                    'title' => 'Sebagian Berhasil',
                    'msg' => $berhasilUpload . ' foto terunggah. Kendala: ' . implode(' ', $gagalPesan),
                ];
            } else {
                $flash = [
                    'type' => 'error',
                    'title' => 'Gagal Mengunggah',
                    'msg' => !empty($gagalPesan) ? implode(' ', $gagalPesan) : 'Tidak ada foto yang valid.',
                ];
            }
        }
    }
}

/* DATA DAFTAR HADIR */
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
            $daftarHadir[] = [
                'absensi_id' => (int) $rowDh['absensi_id'],
                'waktu_checkin' => $rowDh['waktu_checkin'],
                'metode' => $rowDh['metode'],
                'status_kehadiran' => $rowDh['status_kehadiran'],
                'nim_id' => $meta['nim_id'] ?: ($rowDh['p_nim'] ?: ($rowDh['u_nim'] ?: '-')),
                'nama_peserta' => $meta['nama_peserta'] ?: ($rowDh['p_nama'] ?: ($rowDh['u_nama'] ?: 'Peserta Hadir')),
                'instansi_prodi' => $meta['instansi_prodi'] ?: ($rowDh['p_fakultas'] ?: ($rowDh['u_fakultas'] ?: '-')),
                'ttd_path' => $meta['ttd'] ?: '',
            ];
        }
        mysqli_stmt_close($stmtDh);
    }
}

/* AMBIL DOKUMENTASI DAN KELOMPOKKAN */
$dokumentasiList = [];
$dokumentasiByKategori = [
    'publikasi' => [],
    'pembukaan' => [],
    'pelaksanaan' => [],
    'penutupan' => [],
    'pendukung' => [],
];
$dokumentasiTambahan = [];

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
            $metaDok = parseDokumentasiMeta($rowDk['keterangan'] ?? '');
            $rowDk['meta'] = $metaDok;
            $dokumentasiList[] = $rowDk;

            if (isset($dokumentasiByKategori[$metaDok['key']])) {
                $dokumentasiByKategori[$metaDok['key']][] = $rowDk;
            } else {
                $dokumentasiTambahan[] = $rowDk;
            }
        }
        mysqli_stmt_close($stmtDk);
    }
}

$totalHadirAcara = count($daftarHadir);
$totalDokAcara = count($dokumentasiList);

$qrInit = buildRotatingQrPayload($koneksi, $acaraId);
$kodeAcaraBadge = 'EVT-' . str_pad((string) $acaraId, 3, '0', STR_PAD_LEFT);
$fakultasSingkat = !empty($acara['fakultas']) ? strtolower((string) $acara['fakultas']) : 'unwahas';
$tanggalAcaraStr = !empty($acara['tanggal_mulai']) ? date('d M Y', strtotime($acara['tanggal_mulai'])) : date('d M Y');
$lokasiAcaraStr = !empty($acara['lokasi']) ? (string) $acara['lokasi'] : '-';
$judulAcaraStr = !empty($acara['judul']) ? (string) $acara['judul'] : 'Acara Tidak Ditemukan';

require_once __DIR__ . '/../header.php';
?>
<style>
@keyframes ruangFade {
    from { opacity: 0; transform: translateY(8px); }
    to { opacity: 1; transform: translateY(0); }
}
@keyframes pulseDot {
    0%,100% { transform:scale(1); opacity:.9; }
    50% { transform:scale(1.25); opacity:.5; }
}
.anim-ruang-panel { animation:ruangFade .32s ease both; }
.anim-dot-live { animation:pulseDot 1.8s ease-in-out infinite; }
.soft-top-strip {
    background:linear-gradient(110deg,#ecfdf5 0%,#f0fdfa 55%,#f7fee7 100%);
}
.ruang-tab-btn { position:relative; transition:all .2s ease; }
#qrCodeAsliBox img,#qrCodeAsliBox canvas {
    display:block;width:164px;height:164px;margin:auto;
}
#wadahCetakKhusus { display:none; }
@page { size:A4 landscape;margin:12mm; }
@media print {
    body.sedang-mencetak-daftar > *:not(#wadahCetakKhusus) { display:none!important; }
    body.sedang-mencetak-daftar { margin:0!important;padding:0!important;background:white!important; }
    #wadahCetakKhusus { display:block!important;width:100%!important;background:white!important;color:#0f172a!important;font-family:Arial,sans-serif!important; }
    .cetak-kop { border-bottom:2px solid #047857;padding-bottom:8px;margin-bottom:12px; }
    .cetak-brand { font-size:13pt;font-weight:800;color:#047857; }
    .cetak-judul { font-size:11pt;font-weight:700;margin-top:3px; }
    .cetak-meta { font-size:9pt;color:#475569;margin-top:3px; }
    .cetak-tabel { width:100%;border-collapse:collapse;font-size:9pt; }
    .cetak-tabel th { background:#047857!important;color:white!important;padding:7px 9px;border:1px solid #047857;text-align:left; }
    .cetak-tabel td { padding:6px 9px;border:1px solid #cbd5e1; }
    .cetak-center { text-align:center!important; }
    .cetak-nowrap { white-space:nowrap; }
    .cetak-footer { margin-top:10px;padding-top:6px;border-top:1px solid #cbd5e1;font-size:8.5pt;color:#475569;display:flex;justify-content:space-between; }
}
@media(prefers-reduced-motion:reduce) {
    .anim-ruang-panel,.anim-dot-live,.ruang-tab-btn { animation:none!important;transition:none!important; }
}

/* ===== DOKUMENTASI: CARD PUTIH, AKSEN MINT, COMPACT ===== */

#panel-dokumentasi {
    background: transparent !important;
}

/* Pembungkus utama */
#panel-dokumentasi > div > .bg-white {
    background: #ffffff !important;
    border: 1px solid #e2e8f0 !important;
    border-radius: 16px !important;
    box-shadow: 0 3px 12px rgba(15, 23, 42, 0.035);
}

/* Jarak antar-card kategori */
#panel-dokumentasi > div > .bg-white:first-child > .grid {
    gap: 14px !important;
    align-items: start !important;
}

/* Card kategori */
#panel-dokumentasi section {
    background: #ffffff !important;
    border: 1px solid #e2e8f0 !important;
    border-radius: 14px !important;
    overflow: hidden;
    height: fit-content !important;
    min-height: 0 !important;
    box-shadow: 0 2px 8px rgba(15, 23, 42, 0.035);
    transition: border-color .2s ease, box-shadow .2s ease;
}

#panel-dokumentasi section:hover {
    border-color: #a7d9bd !important;
    box-shadow: 0 5px 14px rgba(15, 80, 50, 0.07);
}

/* Header kategori */
#panel-dokumentasi section > div:first-child {
    background: #f8fcf9 !important;
    border-bottom: 1px solid #edf2ee !important;
    padding: 12px 14px !important;
}

/* Ikon kategori */
#panel-dokumentasi section span.w-9 {
    width: 34px !important;
    height: 34px !important;
    min-width: 34px !important;
    border-radius: 10px !important;
    background: #e3f3e9 !important;
    color: #26734d !important;
}

/* Judul kategori */
#panel-dokumentasi section h4 {
    font-size: 13px !important;
    line-height: 1.4 !important;
    color: #263b30 !important;
}

/* Deskripsi kategori */
#panel-dokumentasi section p {
    line-height: 1.45 !important;
}

/* Jumlah foto */
#panel-dokumentasi section > div:first-child > div:last-child {
    margin-top: 7px !important;
}

/* Bagian isi card */
#panel-dokumentasi section > div:nth-child(2) {
    background: #ffffff !important;
    padding: 13px 14px !important;
    flex: initial !important;
}

/* Form dokumentasi */
#panel-dokumentasi section form {
    gap: 9px !important;
}

/* Input dan textarea */
#panel-dokumentasi section input:not([type="file"]),
#panel-dokumentasi section textarea {
    border: 1px solid #dce5df !important;
    border-radius: 9px !important;
    background: #ffffff !important;
    font-size: 12px !important;
}

#panel-dokumentasi section input:focus,
#panel-dokumentasi section textarea:focus {
    border-color: #72b991 !important;
    outline: none !important;
    box-shadow: 0 0 0 3px rgba(72, 155, 105, 0.10) !important;
}

/* Tombol pilih foto */
#panel-dokumentasi section button[type="button"] {
    padding: 8px 12px !important;
    border: 1px solid #c8e5d2 !important;
    border-radius: 9px !important;
    background: #f2faf5 !important;
    color: #26734d !important;
    font-size: 11px !important;
    font-weight: 600 !important;
}

#panel-dokumentasi section button[type="button"]:hover {
    background: #e5f4ea !important;
}

/* Tombol simpan */
#panel-dokumentasi section button[type="submit"] {
    padding: 9px 13px !important;
    border-radius: 9px !important;
    background: #287b50 !important;
    color: #ffffff !important;
    font-size: 11px !important;
    font-weight: 600 !important;
    transition: background .2s ease;
}

#panel-dokumentasi section button[type="submit"]:hover {
    background: #206640 !important;
}

/* Status kategori */
#panel-dokumentasi section .bg-emerald-100 {
    background: #e5f4ea !important;
    color: #26734d !important;
}

/* Area foto kosong */
#panel-dokumentasi section .bg-slate-50 {
    padding: 12px 8px !important;
    margin-top: 10px !important;
    border: 1px dashed #dce5df !important;
    border-radius: 10px !important;
    background: #fafcfb !important;
    font-size: 10px !important;
}

/* Jarak foto tersimpan */
#panel-dokumentasi section .mt-4 {
    margin-top: 12px !important;
}

/* Dokumentasi tambahan */
#panel-dokumentasi > div > .bg-white:last-child {
    padding: 16px !important;
    background: #ffffff !important;
    border: 1px solid #e2e8f0 !important;
    border-radius: 14px !important;
}

/* Responsif HP */
@media (max-width: 640px) {
    #panel-dokumentasi > div > .bg-white:first-child {
        padding: 12px !important;
    }

    #panel-dokumentasi > div > .bg-white:first-child > .grid {
        gap: 11px !important;
    }

    #panel-dokumentasi section > div:first-child,
    #panel-dokumentasi section > div:nth-child(2) {
        padding: 11px 12px !important;
    }
}
</style>

<div class="flex items-center justify-between gap-2 mb-3">
    <a href="scan_absensi.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-white hover:bg-emerald-50 text-slate-700 border border-slate-200 text-xs font-bold">
        ← Daftar Acara
    </a>
    <span class="px-2.5 py-1 rounded-lg bg-emerald-50 text-emerald-800 border border-emerald-200 text-xs font-mono font-bold">
        <?= htmlspecialchars($kodeAcaraBadge, ENT_QUOTES, 'UTF-8') ?>
    </span>
</div>

<?php if ($flash): ?>
    <?php
    $isOk = $flash['type'] === 'success';
    $boxCls = $isOk ? 'bg-emerald-50 border-emerald-200 text-emerald-950' : 'bg-rose-50 border-rose-200 text-rose-900';
    $tagCls = $isOk ? 'bg-emerald-700' : 'bg-rose-700';
    ?>
    <div class="rounded-xl border px-4 py-3 mb-4 flex flex-wrap items-center gap-2 <?= $boxCls ?>">
        <span class="px-2 py-1 rounded-full text-[10px] font-bold text-white <?= $tagCls ?>">
            <?= htmlspecialchars($flash['title'], ENT_QUOTES, 'UTF-8') ?>
        </span>
        <p class="text-xs font-medium"><?= htmlspecialchars($flash['msg'], ENT_QUOTES, 'UTF-8') ?></p>
    </div>
<?php endif; ?>

<div class="soft-top-strip rounded-2xl border border-emerald-200 p-5 sm:p-6 mb-4 shadow-2xs">
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
            <div class="inline-flex items-center gap-2 px-2.5 py-1 rounded-full bg-white border border-emerald-200 text-[11px] font-bold text-emerald-800">
                <span class="anim-dot-live w-2 h-2 rounded-full bg-emerald-600"></span>
                Ruang Absensi • HadirAcara UNWAHAS
            </div>
            <h2 class="text-xl sm:text-2xl font-extrabold text-slate-900 mt-2">
                <?= htmlspecialchars($judulAcaraStr, ENT_QUOTES, 'UTF-8') ?>
            </h2>
            <p class="text-xs sm:text-sm text-slate-600 mt-1">
                Tanggal: <strong><?= htmlspecialchars($tanggalAcaraStr, ENT_QUOTES, 'UTF-8') ?></strong>
                <span class="mx-1">•</span>
                Lokasi: <strong><?= htmlspecialchars($lokasiAcaraStr, ENT_QUOTES, 'UTF-8') ?></strong>
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <span class="px-3 py-1.5 rounded-full bg-emerald-50 border border-emerald-200 text-xs font-extrabold text-emerald-800">
                <?= $totalHadirAcara ?> Hadir
            </span>
            <span class="px-3 py-1.5 rounded-full bg-white border border-emerald-200 text-xs font-extrabold text-slate-700">
                <?= $totalDokAcara ?> Dokumentasi
            </span>

            <div id="wrapPrintDownloadMenu" class="relative">
                <button type="button" onclick="togglePrintDownloadMenu(event)"
                    class="px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-bold">
                    Print / Download ▾
                </button>
                <div id="menuPrintDownload" class="hidden absolute right-0 mt-2 w-52 rounded-xl bg-white border border-slate-200 shadow-lg py-1 z-30">
                    <button type="button" onclick="pilihAksiExport('pdf')" class="w-full text-left px-4 py-2.5 text-xs font-semibold hover:bg-emerald-50">
                        Print / Simpan PDF
                    </button>
                    <button type="button" onclick="pilihAksiExport('excel')" class="w-full text-left px-4 py-2.5 text-xs font-semibold hover:bg-emerald-50">
                        Download Excel (.XLS)
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="bg-white rounded-2xl border border-slate-200 px-4 shadow-2xs mb-4">
    <div class="flex items-center gap-6 overflow-x-auto text-xs">
        <?php
        $tabs = [
            'scan' => 'QR Acara (5 Detik)',
            'manual' => 'Absensi Manual',
            'daftar' => 'Daftar Hadir (' . $totalHadirAcara . ')',
            'dokumentasi' => 'Dokumentasi (' . $totalDokAcara . ')',
        ];
        foreach ($tabs as $key => $label):
        ?>
            <button type="button" data-tab="<?= $key ?>" onclick="gantiTabRuang('<?= $key ?>')"
                class="ruang-tab-btn py-3 font-bold whitespace-nowrap border-b-2 <?= $activeTab === $key ? 'border-emerald-700 text-emerald-800' : 'border-transparent text-slate-600' ?>">
                <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
            </button>
        <?php endforeach; ?>
    </div>
</div>

<!-- TAB QR -->
<div id="panel-scan" class="ruang-panel anim-ruang-panel <?= $activeTab === 'scan' ? '' : 'hidden' ?>">
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
        <div class="lg:col-span-7 flex flex-col gap-5">
            <div class="bg-white rounded-2xl border border-slate-200 p-5">
                <div class="flex items-center justify-between gap-2">
                    <h3 class="text-sm font-extrabold text-slate-900">Rotasi QR Otomatis Tiap <?= QR_ROTATION_SECONDS ?> Detik</h3>
                    <span id="badgeCountdownQr" class="px-3 py-1 rounded-full text-xs font-bold bg-emerald-50 text-emerald-800">
                        Berganti dalam <?= (int) $qrInit['remaining_sec'] ?>d
                    </span>
                </div>
                <p class="text-xs text-slate-600 mt-2 leading-relaxed">
                    Token QR diperbarui otomatis setiap <?= QR_ROTATION_SECONDS ?> detik. Peserta yang memindai QR aktif mendapat sesi pengisian form kehadiran selama 15 menit.
                </p>
                <div class="mt-4 flex flex-wrap gap-2">
                    <button type="button" onclick="salinLinkQrAcara()" class="px-3.5 py-2 rounded-xl bg-emerald-700 text-white text-xs font-bold">
                        Salin Link Form Aktif
                    </button>
                    <a id="linkBukaFormQr" href="<?= htmlspecialchars($qrInit['payload'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener"
                        class="px-3.5 py-2 rounded-xl bg-slate-100 text-slate-700 text-xs font-bold">
                        Buka Form Peserta ↗
                    </a>
                    <span id="statusSalinLink" class="text-xs font-semibold text-emerald-700"></span>
                </div>
            </div>

            <div class="bg-white rounded-2xl border border-slate-200 p-5">
                <h3 class="text-sm font-extrabold text-slate-900 mb-3">Catatan Penayangan QR</h3>
                <ul class="space-y-2 text-xs text-slate-600 leading-relaxed">
                    <li>• Jaga layar atau proyektor tetap menyala agar QR aktif selalu terlihat.</li>
                    <li>• Arahkan peserta memindai QR menggunakan kamera ponsel.</li>
                    <li>• Jika koneksi peserta bermasalah, gunakan tab Absensi Manual.</li>
                    <li>• Pantau kehadiran melalui Daftar Hadir dan dokumentasikan setiap tahap acara.</li>
                </ul>
                <div class="mt-4 pt-3 border-t border-slate-100 text-[11px] text-emerald-700 font-semibold">
                    Rekap hadir tersinkron otomatis ke daftar hadir acara.
                </div>
            </div>
        </div>

        <div class="lg:col-span-5 bg-white rounded-2xl border border-slate-200 p-5 text-center">
            <h3 class="text-base font-extrabold text-slate-900">QR Code Check-In Acara</h3>
            <p class="text-xs text-slate-500 mt-1">QR otomatis berganti setiap <?= QR_ROTATION_SECONDS ?> detik.</p>
            <div class="my-4 inline-flex p-4 rounded-2xl border border-slate-200 bg-white">
                <div id="qrCodeAsliBox"></div>
            </div>
            <div class="flex flex-col items-center gap-1">
                <span id="labelKodeQrAktif" class="px-3 py-1 rounded-lg bg-slate-100 font-mono text-xs font-bold text-slate-700">
                    <?= htmlspecialchars($qrInit['code_label'], ENT_QUOTES, 'UTF-8') ?>
                </span>
                <span id="labelTimerQr" class="text-[11px] font-semibold text-emerald-700">
                    Perubahan berikutnya: <?= (int) $qrInit['remaining_sec'] ?> detik
                </span>
            </div>
            <button type="button" onclick="unduhQrAcara()" class="mt-4 px-5 py-2.5 rounded-xl bg-slate-900 text-white text-xs font-bold">
                ↓ Unduh QR Saat Ini
            </button>
        </div>
    </div>
</div>

<!-- TAB ABSENSI MANUAL -->
<div id="panel-manual" class="ruang-panel anim-ruang-panel <?= $activeTab === 'manual' ? '' : 'hidden' ?>">
    <div class="bg-white rounded-2xl border border-slate-200 p-5 sm:p-6">
        <div class="mb-5">
            <h3 class="text-base font-extrabold text-slate-900">Input Kehadiran Manual</h3>
            <p class="text-xs text-slate-500 mt-1">Catat kehadiran peserta beserta tanda tangan digital.</p>
        </div>

        <form id="formAbsensiManual" method="POST" action="ruang_absensi.php?acara_id=<?= $acaraId ?>&tab=manual"
            onsubmit="lampirkanTandaTangan()" class="space-y-4 text-xs sm:text-sm">
            <input type="hidden" name="act" value="absen_manual">
            <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
            <input type="hidden" name="tab" value="manual">
            <input type="hidden" id="inputTandaTangan" name="tanda_tangan" value="">

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block font-bold mb-1.5">NIM / ID <span class="text-rose-600">*</span></label>
                    <input type="text" name="nim_id" required placeholder="Contoh: 230411005"
                        class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
                <div>
                    <label class="block font-bold mb-1.5">Nama Lengkap <span class="text-rose-600">*</span></label>
                    <input type="text" name="nama_lengkap" required placeholder="Nama lengkap"
                        class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
                <div>
                    <label class="block font-bold mb-1.5">Instansi / Prodi <span class="text-rose-600">*</span></label>
                    <input type="text" name="instansi_prodi" required placeholder="Instansi atau program studi"
                        class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
                <div>
                    <label class="block font-bold mb-1.5">No. HP / WhatsApp</label>
                    <input type="text" name="no_hp" placeholder="08xxxxxxxxxxx"
                        class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
            </div>

            <div>
                <div class="flex items-center justify-between mb-1.5">
                    <label class="font-bold">Tanda Tangan Digital</label>
                    <button type="button" onclick="hapusTandaTangan()" class="text-xs font-bold text-rose-600">Hapus Tanda Tangan</button>
                </div>
                <div class="rounded-2xl border border-dashed border-slate-300 overflow-hidden">
                    <canvas id="canvasTtd" class="w-full h-44 block touch-none cursor-crosshair"></canvas>
                </div>
                <p class="text-[11px] text-slate-400 mt-1">Goreskan tanda tangan menggunakan mouse atau jari.</p>
            </div>

            <button type="submit" class="w-full py-3 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white font-extrabold">
                ✓ Simpan Kehadiran
            </button>
        </form>
    </div>
</div>

<!-- TAB DAFTAR HADIR -->
<div id="panel-daftar" class="ruang-panel anim-ruang-panel <?= $activeTab === 'daftar' ? '' : 'hidden' ?>">
    <div class="bg-white rounded-2xl border border-slate-200 p-5 sm:p-6">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
            <div>
                <h3 class="text-base font-extrabold text-slate-900">Daftar Hadir</h3>
                <p class="text-xs text-slate-500 mt-1">Total hadir tercatat: <strong><?= $totalHadirAcara ?></strong> peserta.</p>
            </div>
            <input type="text" id="cariDaftarHadirTabel" placeholder="Cari nama, NIM/ID, instansi/prodi..."
                class="w-full sm:w-64 px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-50 text-xs focus:outline-none focus:ring-2 focus:ring-emerald-600">
        </div>

        <div class="overflow-x-auto">
            <table id="tabelDaftarHadirAcara" class="w-full text-left border-collapse text-xs sm:text-sm">
                <thead>
                    <tr class="bg-slate-50 border-b border-slate-200 text-[11px] font-bold text-slate-500">
                        <th class="py-3 px-3">NO</th>
                        <th class="py-3 px-3">NIM / ID</th>
                        <th class="py-3 px-3">NAMA</th>
                        <th class="py-3 px-3">INSTANSI / PRODI</th>
                        <th class="py-3 px-3">METODE</th>
                        <th class="py-3 px-3">WAKTU</th>
                        <th class="py-3 px-3">TANDA TANGAN</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                <?php if (empty($daftarHadir)): ?>
                    <tr><td colspan="7" class="py-10 text-center text-slate-400">Belum ada catatan kehadiran pada acara ini.</td></tr>
                <?php else: ?>
                    <?php foreach ($daftarHadir as $idxH => $dh): ?>
                        <?php
                        $relTtd = (string) ($dh['ttd_path'] ?? '');
                        $ttdUrl = ($relTtd !== '' && str_starts_with($relTtd, 'uploads/ttd/')) ? baseUrl($relTtd) : '';
                        $hasTtd = $ttdUrl !== '';
                        ?>
                        <tr class="dh-row hover:bg-emerald-50/40">
                            <td class="py-3 px-3"><?= $idxH + 1 ?></td>
                            <td class="py-3 px-3 font-mono"><?= htmlspecialchars($dh['nim_id'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="py-3 px-3 font-bold"><?= htmlspecialchars($dh['nama_peserta'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="py-3 px-3"><?= htmlspecialchars($dh['instansi_prodi'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="py-3 px-3"><?= htmlspecialchars($dh['metode'] ?: 'manual', ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="py-3 px-3 whitespace-nowrap"><?= !empty($dh['waktu_checkin']) ? date('d M Y H:i', strtotime($dh['waktu_checkin'])) : '-' ?></td>
                            <td class="py-3 px-3 whitespace-nowrap" data-has-ttd="<?= $hasTtd ? '1' : '0' ?>">
                                <?php if ($hasTtd): ?>
                                    <button type="button"
                                        onclick='lihatTandaTanganModal(<?= json_encode($ttdUrl) ?>, <?= json_encode($dh['nama_peserta']) ?>)'
                                        class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-emerald-50 font-semibold">
                                        Lihat TTD
                                    </button>
                                <?php else: ?>
                                    <span class="text-slate-400">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- TAB DOKUMENTASI -->
<div id="panel-dokumentasi" class="ruang-panel anim-ruang-panel <?= $activeTab === 'dokumentasi' ? '' : 'hidden' ?>">
    <div class="space-y-5">

        <div class="bg-white rounded-2xl border border-slate-200 p-5 sm:p-6">
            <div class="mb-4">
                <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Dokumentasi Acara</h3>
                <p class="text-xs text-slate-500 mt-1">
                    Lengkapi dokumentasi sesuai tahapan kegiatan. Setiap kategori dapat berisi beberapa foto.
                </p>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4">
                <?php
                $deskripsiKategori = [
                    'publikasi' => 'Unggah flyer, poster, atau materi publikasi acara.',
                    'pembukaan' => 'Foto registrasi, sambutan, pembukaan, dan kegiatan awal.',
                    'pelaksanaan' => 'Foto proses kegiatan, pemateri, peserta, dan aktivitas inti.',
                    'penutupan' => 'Foto penutupan, penyerahan sertifikat, dan sesi akhir.',
                    'pendukung' => 'Foto daftar hadir, bukti pendukung, dan kelengkapan kegiatan.',
                ];
                $ikonKategori = [
                    'publikasi' => '▧',
                    'pembukaan' => '✦',
                    'pelaksanaan' => '◉',
                    'penutupan' => '✓',
                    'pendukung' => '▤',
                ];
                ?>

                <?php foreach ($kategoriDokumentasi as $keyDok => $judulDok): ?>
                    <?php
                    $fotoKategori = $dokumentasiByKategori[$keyDok];
                    $jumlahKategori = count($fotoKategori);
                    $sudahLengkap = $jumlahKategori > 0;
                    $inputId = 'inputDok_' . $keyDok;
                    ?>
                    <section class="rounded-2xl border border-slate-200 bg-white overflow-hidden flex flex-col">
                        <div class="p-4 border-b border-slate-100">
                            <div class="flex items-start justify-between gap-2">
                                <div class="flex items-center gap-2 min-w-0">
                                    <span class="w-9 h-9 shrink-0 rounded-xl bg-emerald-50 text-emerald-800 flex items-center justify-center font-extrabold">
                                        <?= $ikonKategori[$keyDok] ?>
                                    </span>
                                    <div class="min-w-0">
                                        <h4 class="text-sm font-extrabold text-slate-900"><?= htmlspecialchars($judulDok, ENT_QUOTES, 'UTF-8') ?></h4>
                                        <p class="text-[11px] text-slate-500 mt-0.5"><?= htmlspecialchars($deskripsiKategori[$keyDok], ENT_QUOTES, 'UTF-8') ?></p>
                                    </div>
                                </div>
                                <span class="shrink-0 px-2 py-1 rounded-full text-[10px] font-bold <?= $sudahLengkap ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-50 text-amber-700' ?>">
                                    <?= $sudahLengkap ? 'Lengkap' : 'Belum lengkap' ?>
                                </span>
                            </div>
                            <div class="mt-3 text-xs text-slate-600">
                                <strong><?= $jumlahKategori ?></strong> foto tersimpan
                            </div>
                        </div>

                        <div class="p-4 flex-1">
                            <form method="POST" enctype="multipart/form-data"
                                action="ruang_absensi.php?acara_id=<?= $acaraId ?>&tab=dokumentasi"
                                class="space-y-3">
                                <input type="hidden" name="act" value="upload_dokumentasi">
                                <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                                <input type="hidden" name="tab" value="dokumentasi">
                                <input type="hidden" name="kategori_dokumentasi" value="<?= htmlspecialchars($keyDok, ENT_QUOTES, 'UTF-8') ?>">

                                <input type="file" id="<?= $inputId ?>" name="foto_dokumentasi[]"
                                    accept="image/jpeg,image/png,image/webp" multiple class="hidden"
                                    onchange="validasiPreviewDokumentasi(this,'<?= $keyDok ?>')">

                                <button type="button" onclick="document.getElementById('<?= $inputId ?>').click()"
                                    class="w-full py-2.5 rounded-xl border border-dashed border-emerald-300 bg-emerald-50/50 hover:bg-emerald-50 text-emerald-800 text-xs font-bold">
                                    ↑ Pilih Foto
                                </button>

                                <p class="text-[10px] text-slate-400">JPG, PNG, WEBP • Maks. 5 foto sekali unggah • 6MB per foto</p>

                                <div id="infoDok_<?= $keyDok ?>" class="text-[11px] font-semibold text-slate-600"></div>
                                <div id="previewDok_<?= $keyDok ?>" class="grid grid-cols-3 gap-2"></div>

                                <div id="btnDok_<?= $keyDok ?>" class="hidden">
                                    <button type="submit" class="w-full py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-extrabold">
                                        Simpan <?= htmlspecialchars($judulDok, ENT_QUOTES, 'UTF-8') ?>
                                    </button>
                                </div>
                            </form>

                            <?php if (!empty($fotoKategori)): ?>
                                <div class="mt-4 pt-3 border-t border-slate-100">
                                    <p class="text-[11px] font-bold text-slate-700 mb-2">Foto tersimpan</p>
                                    <div class="grid grid-cols-2 gap-2">
                                        <?php foreach ($fotoKategori as $dok): ?>
                                            <div class="rounded-xl border border-slate-200 overflow-hidden">
                                                <img src="<?= htmlspecialchars(baseUrl($dok['file_path']), ENT_QUOTES, 'UTF-8') ?>"
                                                    alt="<?= htmlspecialchars($judulDok, ENT_QUOTES, 'UTF-8') ?>"
                                                    class="w-full h-24 object-cover">
                                                <div class="p-2">
                                                    <p class="text-[10px] text-slate-400 mb-2">
                                                        <?= !empty($dok['uploaded_at']) ? date('d M Y H:i', strtotime($dok['uploaded_at'])) : '-' ?>
                                                    </p>
                                                    <form method="POST"
                                                        action="ruang_absensi.php?acara_id=<?= $acaraId ?>&tab=dokumentasi"
                                                        onsubmit="return confirm('Hapus foto ini?')">
                                                        <input type="hidden" name="act" value="hapus_dokumentasi">
                                                        <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                                                        <input type="hidden" name="tab" value="dokumentasi">
                                                        <input type="hidden" name="dokumentasi_id" value="<?= (int) $dok['id'] ?>">
                                                        <button type="submit" class="w-full py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 text-[10px] font-bold">
                                                            Hapus Foto
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php else: ?>
                                <div class="mt-4 py-5 rounded-xl bg-slate-50 text-center text-[11px] text-slate-400">
                                    Belum ada foto pada kategori ini.
                                </div>
                            <?php endif; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- DOKUMENTASI TAMBAHAN -->
        <div class="bg-white rounded-2xl border border-slate-200 p-5 sm:p-6">
            <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-2 mb-4">
                <div>
                    <h3 class="text-base font-extrabold text-slate-900">Dokumentasi Tambahan</h3>
                    <p class="text-xs text-slate-500 mt-1">
                        Untuk kegiatan lain di luar lima kategori utama. Judul dan catatan dapat disesuaikan.
                    </p>
                </div>
                <span class="px-3 py-1 rounded-full bg-slate-100 text-slate-600 text-[11px] font-bold">
                    <?= count($dokumentasiTambahan) ?> foto
                </span>
            </div>

            <form method="POST" enctype="multipart/form-data"
                action="ruang_absensi.php?acara_id=<?= $acaraId ?>&tab=dokumentasi"
                class="rounded-2xl border border-dashed border-slate-300 bg-slate-50/50 p-4 sm:p-5">
                <input type="hidden" name="act" value="upload_dokumentasi">
                <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                <input type="hidden" name="tab" value="dokumentasi">
                <input type="hidden" name="kategori_dokumentasi" value="tambahan">

                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1.5">
                            Judul Dokumentasi <span class="text-rose-600">*</span>
                        </label>
                        <input type="text" name="judul_dokumentasi" required maxlength="150"
                            placeholder="Contoh: Rapat Koordinasi Panitia"
                            class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-white text-xs focus:outline-none focus:ring-2 focus:ring-emerald-600">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1.5">Catatan / Keterangan</label>
                        <input type="text" name="catatan_dokumentasi" maxlength="500"
                            placeholder="Keterangan tambahan (opsional)"
                            class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-white text-xs focus:outline-none focus:ring-2 focus:ring-emerald-600">
                    </div>
                </div>

                <input type="file" id="inputDok_tambahan" name="foto_dokumentasi[]"
                    accept="image/jpeg,image/png,image/webp" multiple class="hidden"
                    onchange="validasiPreviewDokumentasi(this,'tambahan')">

                <button type="button" onclick="document.getElementById('inputDok_tambahan').click()"
                    class="mt-3 px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-bold">
                    ↑ Pilih Foto Tambahan
                </button>

                <p class="text-[10px] text-slate-400 mt-2">JPG, PNG, WEBP • Maks. 5 foto sekali unggah • 6MB per foto</p>
                <div id="infoDok_tambahan" class="mt-3 text-xs font-semibold text-slate-600"></div>
                <div id="previewDok_tambahan" class="mt-3 grid grid-cols-3 sm:grid-cols-5 gap-2"></div>
                <div id="btnDok_tambahan" class="hidden mt-4">
                    <button type="submit" class="px-5 py-2.5 rounded-xl bg-emerald-700 text-white text-xs font-extrabold">
                        Simpan Dokumentasi Tambahan
                    </button>
                </div>
            </form>

            <div class="mt-5">
                <?php if (empty($dokumentasiTambahan)): ?>
                    <div class="py-8 rounded-xl bg-slate-50 text-center text-xs text-slate-400">
                        Belum ada dokumentasi tambahan.
                    </div>
                <?php else: ?>
                    <?php
                    $kelompokTambahan = [];
                    foreach ($dokumentasiTambahan as $dokTambahan) {
                        $metaTambahan = $dokTambahan['meta'];
                        $groupKey = ($metaTambahan['legacy'] ? 'legacy_' : 'custom_') . md5($metaTambahan['title'] . '|' . $metaTambahan['notes']);
                        if (!isset($kelompokTambahan[$groupKey])) {
                            $kelompokTambahan[$groupKey] = [
                                'title' => $metaTambahan['title'],
                                'notes' => $metaTambahan['notes'],
                                'items' => [],
                            ];
                        }
                        $kelompokTambahan[$groupKey]['items'][] = $dokTambahan;
                    }
                    ?>

                    <div class="space-y-4">
                        <?php foreach ($kelompokTambahan as $grup): ?>
                            <div class="rounded-2xl border border-slate-200 p-4">
                                <h4 class="text-sm font-extrabold text-slate-900">
                                    <?= htmlspecialchars($grup['title'], ENT_QUOTES, 'UTF-8') ?>
                                </h4>
                                <?php if ($grup['notes'] !== ''): ?>
                                    <p class="text-xs text-slate-500 mt-1"><?= htmlspecialchars($grup['notes'], ENT_QUOTES, 'UTF-8') ?></p>
                                <?php endif; ?>

                                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3 mt-3">
                                    <?php foreach ($grup['items'] as $dok): ?>
                                        <div class="rounded-xl border border-slate-200 overflow-hidden">
                                            <img src="<?= htmlspecialchars(baseUrl($dok['file_path']), ENT_QUOTES, 'UTF-8') ?>"
                                                alt="Dokumentasi tambahan" class="w-full h-32 object-cover">
                                            <div class="p-2">
                                                <p class="text-[10px] text-slate-400 mb-2">
                                                    <?= !empty($dok['uploaded_at']) ? date('d M Y H:i', strtotime($dok['uploaded_at'])) : '-' ?>
                                                </p>
                                                <form method="POST"
                                                    action="ruang_absensi.php?acara_id=<?= $acaraId ?>&tab=dokumentasi"
                                                    onsubmit="return confirm('Hapus foto dokumentasi ini?')">
                                                    <input type="hidden" name="act" value="hapus_dokumentasi">
                                                    <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                                                    <input type="hidden" name="tab" value="dokumentasi">
                                                    <input type="hidden" name="dokumentasi_id" value="<?= (int) $dok['id'] ?>">
                                                    <button type="submit" class="w-full py-1.5 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 text-[10px] font-bold">
                                                        Hapus Foto
                                                    </button>
                                                </form>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div id="wadahCetakKhusus"></div>

<div id="modalLihatTtd"
    class="hidden fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/55"
    role="dialog" aria-modal="true" onclick="if(event.target===this)tutupModalTtd()">
    <div class="w-full max-w-md rounded-2xl bg-white border border-slate-200 shadow-2xl p-5">
        <div class="flex items-center justify-between gap-2 pb-3 mb-3 border-b border-slate-100">
            <h4 id="judulModalTtd" class="text-sm font-extrabold text-slate-900">Tanda Tangan Digital</h4>
            <button type="button" onclick="tutupModalTtd()" class="w-8 h-8 rounded-xl bg-slate-100 text-slate-600 font-bold">✕</button>
        </div>
        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3 flex items-center justify-center">
            <img id="imgPreviewTtd" src="" alt="Tanda Tangan" class="max-h-52 object-contain">
        </div>
    </div>
</div><script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
<script>
const QR_INTERVAL_SEC = <?= (int) QR_ROTATION_SECONDS ?>;
const ACARA_ID_AKTIF = <?= (int) $acaraId ?>;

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
    document.getElementById('menuPrintDownload')?.classList.toggle('hidden');
}

function tutupPrintDownloadMenu() {
    document.getElementById('menuPrintDownload')?.classList.add('hidden');
}

function pilihAksiExport(tipe) {
    tutupPrintDownloadMenu();

    if (tipe === 'pdf') {
        bukaHalamanPrintPdf();
    } else if (tipe === 'excel') {
        downloadExcelBerstyle();
    }
}

document.addEventListener('click', function(ev) {
    const wrap = document.getElementById('wrapPrintDownloadMenu');
    if (wrap && !wrap.contains(ev.target)) tutupPrintDownloadMenu();
});

function gantiTabRuang(tab) {
    const valid = ['scan', 'manual', 'daftar', 'dokumentasi'];
    const target = valid.includes(tab) ? tab : 'scan';

    document.querySelectorAll('.ruang-panel').forEach(panel => {
        panel.classList.add('hidden');
    });

    const activePanel = document.getElementById('panel-' + target);

    if (activePanel) {
        activePanel.classList.remove('hidden');
        activePanel.classList.remove('anim-ruang-panel');
        void activePanel.offsetWidth;
        activePanel.classList.add('anim-ruang-panel');
    }

    document.querySelectorAll('.ruang-tab-btn').forEach(btn => {
        const current = btn.getAttribute('data-tab') === target;

        btn.classList.toggle('border-emerald-700', current);
        btn.classList.toggle('text-emerald-800', current);
        btn.classList.toggle('border-transparent', !current);
        btn.classList.toggle('text-slate-600', !current);
    });

    if (target === 'manual') {
        setTimeout(resizeCanvasTtd, 40);
    }
}

/* QR DINAMIS */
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
        const res = await fetch(
            `ruang_absensi.php?acara_id=${ACARA_ID_AKTIF}&ajax_qr=1&_=${Date.now()}`,
            { cache: 'no-store' }
        );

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
        // Tampilan QR dipertahankan jika koneksi terputus sementara.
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
    const url = qrDataAktif?.payload ? String(qrDataAktif.payload) : '';
    const statusEl = document.getElementById('statusSalinLink');

    if (!url) return;

    try {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            await navigator.clipboard.writeText(url);
        }

        if (statusEl) {
            statusEl.textContent = 'Link form aktif tersalin';
            setTimeout(() => statusEl.textContent = '', 2500);
        }
    } catch (e) {
        if (statusEl) {
            statusEl.textContent = 'Salin manual dari tombol Buka Form Peserta';
            setTimeout(() => statusEl.textContent = '', 3000);
        }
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
    const slotTag = qrDataAktif?.slot ? `-s${qrDataAktif.slot}` : '';

    link.download = 'qr-<?= htmlspecialchars(strtolower($kodeAcaraBadge), ENT_QUOTES, 'UTF-8') ?>' + slotTag + '.png';
    link.href = dataUrl;
    link.click();
}

/* DATA DAFTAR HADIR UNTUK EKSPOR */
function ambilDataTabelDaftarHadir() {
    const rows = document.querySelectorAll('#tabelDaftarHadirAcara tbody tr.dh-row');
    const list = [];

    rows.forEach((tr, index) => {
        if (tr.style.display === 'none') return;

        const tds = tr.querySelectorAll('td');
        if (tds.length < 7) return;

        list.push({
            no: index + 1,
            nimId: tds[1].textContent.trim(),
            nama: tds[2].textContent.trim(),
            instansi: tds[3].textContent.trim(),
            metode: tds[4].textContent.trim(),
            waktu: tds[5].textContent.trim(),
            ttd: tds[6].getAttribute('data-has-ttd') === '1' ? 'Ada' : '-'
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

function bersihkanWadahCetak() {
    document.body.classList.remove('sedang-mencetak-daftar');

    const wadah = document.getElementById('wadahCetakKhusus');

    if (wadah) {
        wadah.innerHTML = '';

        if (wadah.parentElement !== document.body) {
            document.body.appendChild(wadah);
        }
    }
}

function bukaHalamanPrintPdf() {
    gantiTabRuang('daftar');

    const rows = ambilDataTabelDaftarHadir();
    const wadah = document.getElementById('wadahCetakKhusus');

    if (!wadah) {
        window.print();
        return;
    }

    if (wadah.parentElement !== document.body) {
        document.body.appendChild(wadah);
    }

    const barisHtml = rows.length > 0
        ? rows.map(r => `
            <tr>
                <td class="cetak-center cetak-nowrap">${r.no}</td>
                <td class="cetak-nowrap">${escHtml(r.nimId)}</td>
                <td><strong>${escHtml(r.nama)}</strong></td>
                <td>${escHtml(r.instansi)}</td>
                <td class="cetak-center cetak-nowrap">${escHtml(r.metode)}</td>
                <td class="cetak-nowrap">${escHtml(r.waktu)}</td>
                <td class="cetak-center cetak-nowrap">${escHtml(r.ttd)}</td>
            </tr>
        `).join('')
        : `
            <tr>
                <td colspan="7" class="cetak-center" style="padding:14px;color:#64748b;">
                    Belum ada catatan kehadiran pada acara ini.
                </td>
            </tr>
        `;

    const waktuCetak = new Date().toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit'
    });

    wadah.innerHTML = `
        <div class="cetak-kop">
            <div class="cetak-brand">DAFTAR HADIR PESERTA — HADIRACARA UNWAHAS</div>
            <div class="cetak-judul">
                ${escHtml(META_ACARA_EXPORT.judul)}
                (${escHtml(META_ACARA_EXPORT.kode)})
            </div>
            <div class="cetak-meta">
                <strong>Tanggal:</strong> ${escHtml(META_ACARA_EXPORT.tanggal)}
                &nbsp;•&nbsp;
                <strong>Lokasi:</strong> ${escHtml(META_ACARA_EXPORT.lokasi)}
                &nbsp;•&nbsp;
                <strong>Total Hadir:</strong> ${rows.length} peserta
            </div>
        </div>

        <table class="cetak-tabel">
            <thead>
                <tr>
                    <th class="cetak-center cetak-nowrap">NO</th>
                    <th class="cetak-nowrap">NIM / ID</th>
                    <th>NAMA LENGKAP</th>
                    <th>INSTANSI / PRODI</th>
                    <th class="cetak-center cetak-nowrap">METODE</th>
                    <th class="cetak-nowrap">WAKTU CHECK-IN</th>
                    <th class="cetak-center cetak-nowrap">TANDA TANGAN</th>
                </tr>
            </thead>
            <tbody>${barisHtml}</tbody>
        </table>

        <div class="cetak-footer">
            <span>Sistem Manajemen Acara &amp; Absensi Digital — HadirAcara UNWAHAS</span>
            <span>Dicetak: ${escHtml(waktuCetak)}</span>
        </div>
    `;

    document.body.classList.add('sedang-mencetak-daftar');

    const selesaiCetak = () => {
        bersihkanWadahCetak();
        window.removeEventListener('afterprint', selesaiCetak);
    };

    window.addEventListener('afterprint', selesaiCetak);

    setTimeout(() => {
        window.print();
        setTimeout(bersihkanWadahCetak, 1200);
    }, 120);
}

function downloadExcelBerstyle() {
    const dataRows = ambilDataTabelDaftarHadir();
    const fileName = 'daftar-hadir-<?= htmlspecialchars(strtolower($kodeAcaraBadge), ENT_QUOTES, 'UTF-8') ?>.xls';

    const bodyRowsHtml = dataRows.length > 0
        ? dataRows.map((r, idx) => {
            const bg = idx % 2 === 1 ? '#f0fdf4' : '#ffffff';

            return `<tr style="background:${bg};">
                <td style="border:1px solid #cbd5e1;padding:6px 8px;text-align:center;">${r.no}</td>
                <td style="border:1px solid #cbd5e1;padding:6px 8px;mso-number-format:'\\@';">${escHtml(r.nimId)}</td>
                <td style="border:1px solid #cbd5e1;padding:6px 8px;font-weight:bold;">${escHtml(r.nama)}</td>
                <td style="border:1px solid #cbd5e1;padding:6px 8px;">${escHtml(r.instansi)}</td>
                <td style="border:1px solid #cbd5e1;padding:6px 8px;text-align:center;">${escHtml(r.metode)}</td>
                <td style="border:1px solid #cbd5e1;padding:6px 8px;">${escHtml(r.waktu)}</td>
                <td style="border:1px solid #cbd5e1;padding:6px 8px;text-align:center;">${escHtml(r.ttd)}</td>
            </tr>`;
        }).join('')
        : `<tr>
            <td colspan="7" style="border:1px solid #cbd5e1;padding:12px;text-align:center;">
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
                <td colspan="7" style="font-size:15pt;font-weight:bold;color:#047857;padding:4px 0;">
                    REKAP DAFTAR HADIR — HADIRACARA UNWAHAS
                </td>
            </tr>
            <tr>
                <td colspan="7" style="font-size:10.5pt;font-weight:bold;color:#1e293b;padding:2px 0;">
                    Acara: ${escHtml(META_ACARA_EXPORT.judul)} (${escHtml(META_ACARA_EXPORT.kode)})
                </td>
            </tr>
            <tr>
                <td colspan="7" style="font-size:10pt;color:#475569;padding:2px 0 10px;">
                    Tanggal: ${escHtml(META_ACARA_EXPORT.tanggal)}
                    &nbsp;|&nbsp; Lokasi: ${escHtml(META_ACARA_EXPORT.lokasi)}
                    &nbsp;|&nbsp; Total Hadir: ${dataRows.length}
                </td>
            </tr>
            <thead>
                <tr style="background:#047857;color:#ffffff;font-size:10pt;font-weight:bold;">
                    <th style="border:1px solid #047857;padding:8px;">NO</th>
                    <th style="border:1px solid #047857;padding:8px;">NIM / ID</th>
                    <th style="border:1px solid #047857;padding:8px;">NAMA LENGKAP</th>
                    <th style="border:1px solid #047857;padding:8px;">INSTANSI / PRODI</th>
                    <th style="border:1px solid #047857;padding:8px;">METODE</th>
                    <th style="border:1px solid #047857;padding:8px;">WAKTU CHECK-IN</th>
                    <th style="border:1px solid #047857;padding:8px;">TTD</th>
                </tr>
            </thead>
            <tbody>${bodyRowsHtml}</tbody>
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

/* TANDA TANGAN DIGITAL */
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

        img.onload = () => {
            ttdCtx.drawImage(img, 0, 0, canvas.width, canvas.height);
        };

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

    canvas.addEventListener('touchstart', e => {
        e.preventDefault();
        mulai(e);
    }, { passive: false });

    canvas.addEventListener('touchmove', e => {
        e.preventDefault();
        gerak(e);
    }, { passive: false });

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
        if (modal.parentElement !== document.body) {
            document.body.appendChild(modal);
        }
        modal.classList.remove('hidden');
    }
}

function tutupModalTtd() {
    document.getElementById('modalLihatTtd')?.classList.add('hidden');
}

/* PREVIEW DOKUMENTASI PER KATEGORI */
function validasiPreviewDokumentasi(input, kategori) {
    const maxFoto = 5;
    const files = Array.from(input.files || []);

    const info = document.getElementById('infoDok_' + kategori);
    const prev = document.getElementById('previewDok_' + kategori);
    const btnWrap = document.getElementById('btnDok_' + kategori);

    if (prev) prev.innerHTML = '';

    if (files.length === 0) {
        if (info) info.textContent = '';
        if (btnWrap) btnWrap.classList.add('hidden');
        return;
    }

    if (files.length > maxFoto) {
        alert(`Maksimal upload ${maxFoto} foto dalam satu kali kirim.`);
        input.value = '';

        if (info) {
            info.textContent = `Pilihan melebihi batas maksimal ${maxFoto} foto.`;
            info.className = 'text-xs font-bold text-rose-600';
        }

        if (btnWrap) btnWrap.classList.add('hidden');
        return;
    }

    const maxBytes = 6 * 1024 * 1024;
    const allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];

    const fileInvalid = files.find(file =>
        !allowedTypes.includes(file.type) || file.size > maxBytes
    );

    if (fileInvalid) {
        alert('Pastikan seluruh file berformat JPG, PNG, atau WEBP dan berukuran maksimal 6MB per foto.');
        input.value = '';

        if (info) {
            info.textContent = 'Ada file yang tidak sesuai ketentuan.';
            info.className = 'text-xs font-bold text-rose-600';
        }

        if (btnWrap) btnWrap.classList.add('hidden');
        return;
    }

    if (info) {
        info.className = 'text-xs font-bold text-emerald-700';
        info.textContent = `${files.length} foto dipilih.`;
    }

    if (btnWrap) btnWrap.classList.remove('hidden');

    files.forEach(file => {
        const reader = new FileReader();

        reader.onload = ev => {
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

/* PENCARIAN DAFTAR HADIR */
(function initCariDaftarHadir() {
    const inp = document.getElementById('cariDaftarHadirTabel');
    const rows = document.querySelectorAll('#tabelDaftarHadirAcara tbody tr.dh-row');

    if (!inp || !rows.length) return;

    inp.addEventListener('input', function() {
        const q = inp.value.trim().toLowerCase();

        rows.forEach(row => {
            row.style.display = (!q || row.textContent.toLowerCase().includes(q)) ? '' : 'none';
        });
    });
})();

window.addEventListener('beforeunload', function() {
    if (qrTimerHandle) clearInterval(qrTimerHandle);
});

window.addEventListener('DOMContentLoaded', function() {
    mulaiRotasiQr5Detik();
    initTtdCanvas();
});
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>