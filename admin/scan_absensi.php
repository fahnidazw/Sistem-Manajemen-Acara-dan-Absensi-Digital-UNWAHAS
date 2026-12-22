<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin', 'petugas']);

$role       = $_SESSION['role'] ?? 'petugas';
$operatorId = (int) ($_SESSION['user_id'] ?? 0);
$acaraId    = (int) ($_GET['acara_id'] ?? ($_POST['acara_id'] ?? 0));

$pageTitle = $acaraId > 0 ? 'Ruang Scan & Absensi' : 'Scan & Absensi Acara Aktif';
$activeNav = 'scan';
$subLabel  = $acaraId > 0
    ? 'Check-in QR / Barcode KTM, input cepat, absensi manual + TTD, daftar hadir, dan dokumentasi'
    : 'Pilih card acara yang masih aktif atau berjalan untuk masuk ke ruang absensi';

$flash     = null;
$activeTab = $_GET['tab'] ?? ($_POST['tab'] ?? 'scan');
if (!in_array($activeTab, ['scan', 'manual', 'hadir', 'dokumentasi'], true)) {
    $activeTab = 'scan';
}

function catatLogAbs(mysqli $koneksi, int $userId, string $aksi, string $deskripsi): void
{
    $ip   = $_SERVER['REMOTE_ADDR'] ?? null;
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

function adaKolomTtdAbs(mysqli $koneksi): bool
{
    $res = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE 'tanda_tangan'");
    return $res && mysqli_num_rows($res) > 0;
}

function adaTabelDokAbs(mysqli $koneksi): bool
{
    $res = mysqli_query($koneksi, "SHOW TABLES LIKE 'dokumentasi'");
    return $res && mysqli_num_rows($res) > 0;
}

function ambilAtauBuatSesiAbs(mysqli $koneksi, int $acaraId, string $judul, string $tglMulai): int
{
    $stmt = mysqli_prepare(
        $koneksi,
        "SELECT id FROM sesi_absensi WHERE acara_id = ? ORDER BY is_open DESC, id ASC LIMIT 1"
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $acaraId);
        mysqli_stmt_execute($stmt);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ($row) {
            return (int) $row['id'];
        }
    }

    $namaSesi = 'Sesi Utama - ' . mb_strimwidth($judul, 0, 40, '');
    $ts       = strtotime($tglMulai) ?: time();
    $wBuka    = date('Y-m-d H:i:s', $ts - 3600);
    $wTutup   = date('Y-m-d H:i:s', $ts + 43200);
    $isOpen   = 1;

    $stmtIns = mysqli_prepare(
        $koneksi,
        "INSERT INTO sesi_absensi (acara_id, nama_sesi, waktu_buka, waktu_tutup, is_open) VALUES (?, ?, ?, ?, ?)"
    );
    if ($stmtIns) {
        mysqli_stmt_bind_param($stmtIns, 'isssi', $acaraId, $namaSesi, $wBuka, $wTutup, $isOpen);
        mysqli_stmt_execute($stmtIns);
        $newId = (int) mysqli_insert_id($koneksi);
        mysqli_stmt_close($stmtIns);
        return $newId;
    }

    return 0;
}

function ekstrakKodeAbs(string $raw): string
{
    $val = trim($raw);
    if ($val === '') {
        return '';
    }
    if (str_starts_with($val, '{') && str_ends_with($val, '}')) {
        $json = json_decode($val, true);
        if (is_array($json)) {
            $val = trim((string) ($json['nim_nik'] ?? $json['nim'] ?? $json['kode'] ?? $json['pendaftaran_id'] ?? $val));
        }
    } elseif (filter_var($val, FILTER_VALIDATE_URL)) {
        $q = [];
        parse_str((string) parse_url($val, PHP_URL_QUERY), $q);
        if (!empty($q['kode']) || !empty($q['nim']) || !empty($q['nim_nik'])) {
            $val = trim((string) ($q['kode'] ?? $q['nim'] ?? $q['nim_nik']));
        }
    }
    return $val;
}

function cariPendaftaranAbs(mysqli $koneksi, int $acaraId, string $rawKode): ?array
{
    $kode = ekstrakKodeAbs($rawKode);
    if ($kode === '' || $acaraId <= 0) {
        return null;
    }
    $numId = ctype_digit($kode) ? (int) $kode : 0;

    $sql = "
        SELECT
            p.id AS pendaftaran_id,
            p.user_id,
            COALESCE(NULLIF(p.nama_lengkap, ''), u.name) AS nama_peserta,
            COALESCE(NULLIF(p.nim_nik, ''), u.nim_nik) AS nim_nik
        FROM pendaftaran p
        LEFT JOIN users u ON u.id = p.user_id
        WHERE p.acara_id = ?
          AND (
              COALESCE(NULLIF(p.nim_nik, ''), u.nim_nik) = ?
              OR (? > 0 AND (p.id = ? OR u.id = ?))
          )
        LIMIT 1
    ";
    $stmt = mysqli_prepare($koneksi, $sql);
    if (!$stmt) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'isiii', $acaraId, $kode, $numId, $numId, $numId);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
    mysqli_stmt_close($stmt);
    return $row;
}

$hasTtd      = adaKolomTtdAbs($koneksi);
$hasDokTable = adaTabelDokAbs($koneksi);

$detailAcara = null;
if ($acaraId > 0) {
    $stmtAc = mysqli_prepare($koneksi, "SELECT * FROM acara WHERE id = ? LIMIT 1");
    if ($stmtAc) {
        mysqli_stmt_bind_param($stmtAc, 'i', $acaraId);
        mysqli_stmt_execute($stmtAc);
        $detailAcara = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAc)) ?: null;
        mysqli_stmt_close($stmtAc);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $detailAcara) {
    $aksi = $_POST['aksi'] ?? '';

    if ($aksi === 'scan_cepat') {
        $activeTab = 'scan';
        $metode    = $_POST['metode'] ?? 'barcode_ktm';
        $kodeRaw   = trim($_POST['kode_peserta'] ?? '');

        if (!in_array($metode, ['qr_code', 'barcode_ktm', 'manual'], true)) {
            $metode = 'barcode_ktm';
        }

        if ($kodeRaw === '') {
            $flash = ['type' => 'error', 'text' => 'Masukkan atau pindai NIM / ID peserta terlebih dahulu.'];
        } else {
            $sesiId  = ambilAtauBuatSesiAbs($koneksi, $acaraId, $detailAcara['judul'], $detailAcara['tanggal_mulai']);
            $peserta = cariPendaftaranAbs($koneksi, $acaraId, $kodeRaw);

            if (!$peserta) {
                $kodeBersih = ekstrakKodeAbs($kodeRaw);
                $namaAuto   = 'Peserta (' . $kodeBersih . ')';
                $emailAuto  = 'scan.' . preg_replace('/[^a-zA-Z0-9]/', '', $kodeBersih) . '@unwahas.ac.id';
                $uidAuto    = null;

                $stmtU = mysqli_prepare($koneksi, "SELECT id, name, email FROM users WHERE nim_nik = ? LIMIT 1");
                if ($stmtU) {
                    mysqli_stmt_bind_param($stmtU, 's', $kodeBersih);
                    mysqli_stmt_execute($stmtU);
                    if ($uRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtU))) {
                        $uidAuto   = (int) $uRow['id'];
                        $namaAuto  = $uRow['name'] ?: $namaAuto;
                        $emailAuto = $uRow['email'] ?: $emailAuto;
                    }
                    mysqli_stmt_close($stmtU);
                }

                $stTerdaftar = 'terdaftar';
                $stmtInsP = mysqli_prepare(
                    $koneksi,
                    "INSERT INTO pendaftaran (acara_id, user_id, nama_lengkap, nim_nik, email, status_pendaftaran)
                     VALUES (?, ?, ?, ?, ?, ?)"
                );
                if ($stmtInsP) {
                    mysqli_stmt_bind_param($stmtInsP, 'iissss', $acaraId, $uidAuto, $namaAuto, $kodeBersih, $emailAuto, $stTerdaftar);
                    mysqli_stmt_execute($stmtInsP);
                    $pidAuto = (int) mysqli_insert_id($koneksi);
                    mysqli_stmt_close($stmtInsP);
                    $peserta = [
                        'pendaftaran_id' => $pidAuto,
                        'nama_peserta'   => $namaAuto,
                        'nim_nik'        => $kodeBersih,
                    ];
                }
            }

            if ($peserta && $sesiId > 0) {
                $pid     = (int) $peserta['pendaftaran_id'];
                $stmtCek = mysqli_prepare(
                    $koneksi,
                    "SELECT id, waktu_checkin FROM absensi WHERE pendaftaran_id = ? AND sesi_absensi_id = ? LIMIT 1"
                );
                $sudah = null;
                if ($stmtCek) {
                    mysqli_stmt_bind_param($stmtCek, 'ii', $pid, $sesiId);
                    mysqli_stmt_execute($stmtCek);
                    $sudah = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCek)) ?: null;
                    mysqli_stmt_close($stmtCek);
                }

                if ($sudah) {
                    $jamSdh = !empty($sudah['waktu_checkin']) ? date('H:i', strtotime($sudah['waktu_checkin'])) : '-';
                    $flash  = [
                        'type' => 'warning',
                        'text' => "{$peserta['nama_peserta']} ({$peserta['nim_nik']}) sudah tercatat hadir pukul {$jamSdh}."
                    ];
                } else {
                    $stHadir  = 'hadir';
                    $stmtInsA = mysqli_prepare(
                        $koneksi,
                        "INSERT INTO absensi (sesi_absensi_id, pendaftaran_id, petugas_id, metode, status_kehadiran)
                         VALUES (?, ?, ?, ?, ?)"
                    );
                    if ($stmtInsA) {
                        mysqli_stmt_bind_param($stmtInsA, 'iiiss', $sesiId, $pid, $operatorId, $metode, $stHadir);
                        $ok = mysqli_stmt_execute($stmtInsA);
                        mysqli_stmt_close($stmtInsA);
                        if ($ok) {
                            catatLogAbs($koneksi, $operatorId, 'CHECKIN_SCAN', "Check-in {$peserta['nama_peserta']} ({$peserta['nim_nik']}) via {$metode} pada acara #{$acaraId}");
                            $flash = [
                                'type' => 'success',
                                'text' => "Hadir tercatat: {$peserta['nama_peserta']} ({$peserta['nim_nik']})"
                            ];
                        }
                    }
                }
            }
        }
    } elseif ($aksi === 'absensi_manual') {
        $activeTab = 'manual';
        $nimId     = trim($_POST['nim_id'] ?? '');
        $namaLkp   = trim($_POST['nama_lengkap'] ?? '');
        $instansi  = trim($_POST['instansi_prodi'] ?? '');
        $noHp      = trim($_POST['no_hp'] ?? '');
        $ttdData   = trim($_POST['tanda_tangan'] ?? '');

        if ($nimId === '' || $namaLkp === '' || $instansi === '') {
            $flash = ['type' => 'error', 'text' => 'NIM / ID Peserta, Nama Lengkap, dan Instansi / Prodi wajib diisi.'];
        } else {
            $sesiId      = ambilAtauBuatSesiAbs($koneksi, $acaraId, $detailAcara['judul'], $detailAcara['tanggal_mulai']);
            $emailAuto   = 'manual.' . preg_replace('/[^a-zA-Z0-9]/', '', $nimId) . '@unwahas.ac.id';
            $stTerdaftar = 'terdaftar';
            $waVal       = $noHp !== '' ? $noHp : null;

            $stmtP = mysqli_prepare(
                $koneksi,
                "INSERT INTO pendaftaran (acara_id, nama_lengkap, nim_nik, email, no_wa, program_studi, status_pendaftaran)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            $pid = 0;
            if ($stmtP) {
                mysqli_stmt_bind_param($stmtP, 'issssss', $acaraId, $namaLkp, $nimId, $emailAuto, $waVal, $instansi, $stTerdaftar);
                if (mysqli_stmt_execute($stmtP)) {
                    $pid = (int) mysqli_insert_id($koneksi);
                }
                mysqli_stmt_close($stmtP);
            }

            if ($pid > 0 && $sesiId > 0) {
                $metMan  = 'manual';
                $stHadir = 'hadir';
                $catMan  = 'Prodi/Instansi: ' . $instansi . ($noHp !== '' ? ' | WA: ' . $noHp : '');

                if ($hasTtd) {
                    $ttdVal = str_starts_with($ttdData, 'data:image/') ? $ttdData : null;
                    $stmtA  = mysqli_prepare(
                        $koneksi,
                        "INSERT INTO absensi (sesi_absensi_id, pendaftaran_id, petugas_id, metode, status_kehadiran, catatan, tanda_tangan)
                         VALUES (?, ?, ?, ?, ?, ?, ?)"
                    );
                    if ($stmtA) {
                        mysqli_stmt_bind_param($stmtA, 'iiissss', $sesiId, $pid, $operatorId, $metMan, $stHadir, $catMan, $ttdVal);
                        $ok = mysqli_stmt_execute($stmtA);
                        mysqli_stmt_close($stmtA);
                    }
                } else {
                    $stmtA = mysqli_prepare(
                        $koneksi,
                        "INSERT INTO absensi (sesi_absensi_id, pendaftaran_id, petugas_id, metode, status_kehadiran, catatan)
                         VALUES (?, ?, ?, ?, ?, ?)"
                    );
                    if ($stmtA) {
                        mysqli_stmt_bind_param($stmtA, 'iiisss', $sesiId, $pid, $operatorId, $metMan, $stHadir, $catMan);
                        $ok = mysqli_stmt_execute($stmtA);
                        mysqli_stmt_close($stmtA);
                    }
                }

                if (!empty($ok)) {
                    catatLogAbs($koneksi, $operatorId, 'ABSENSI_MANUAL', "Input manual {$namaLkp} ({$nimId} - {$instansi}) pada acara #{$acaraId}");
                    $flash     = ['type' => 'success', 'text' => "Kehadiran manual {$namaLkp} ({$nimId}) berhasil disimpan."];
                    $activeTab = 'hadir';
                }
            }
        }
    } elseif ($aksi === 'hapus_hadir') {
        $activeTab = 'hadir';
        $absId     = (int) ($_POST['absensi_id'] ?? 0);
        if ($absId > 0) {
            $stmtDel = mysqli_prepare($koneksi, "DELETE FROM absensi WHERE id = ?");
            if ($stmtDel) {
                mysqli_stmt_bind_param($stmtDel, 'i', $absId);
                if (mysqli_stmt_execute($stmtDel)) {
                    catatLogAbs($koneksi, $operatorId, 'HAPUS_ABSENSI', "Menghapus data absensi #{$absId} pada acara #{$acaraId}");
                    $flash = ['type' => 'success', 'text' => 'Data kehadiran berhasil dihapus.'];
                }
                mysqli_stmt_close($stmtDel);
            }
        }
    } elseif ($aksi === 'unggah_dokumentasi' && $hasDokTable) {
        $activeTab  = 'dokumentasi';
        $keterangan = trim($_POST['keterangan'] ?? '');
        $uploadDir  = __DIR__ . '/../uploads/dokumentasi';
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0775, true);
        }

        $berhasil = 0;
        if (!empty($_FILES['foto_dok']['name']) && is_array($_FILES['foto_dok']['name'])) {
            $cnt   = count($_FILES['foto_dok']['name']);
            $extOk = ['jpg', 'jpeg', 'png', 'webp'];
            for ($i = 0; $i < $cnt; $i++) {
                if (($_FILES['foto_dok']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    continue;
                }
                $orig = (string) $_FILES['foto_dok']['name'][$i];
                $tmp  = (string) $_FILES['foto_dok']['tmp_name'][$i];
                $sz   = (int) ($_FILES['foto_dok']['size'][$i] ?? 0);
                $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
                if (!in_array($ext, $extOk, true) || $sz <= 0 || $sz > 6 * 1024 * 1024) {
                    continue;
                }

                $fname = 'dok_' . $acaraId . '_' . time() . '_' . $i . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
                $dest  = $uploadDir . '/' . $fname;
                $rel   = 'uploads/dokumentasi/' . $fname;

                if (move_uploaded_file($tmp, $dest)) {
                    $stmtD = mysqli_prepare(
                        $koneksi,
                        "INSERT INTO dokumentasi (acara_id, uploaded_by, file_path, keterangan) VALUES (?, ?, ?, ?)"
                    );
                    if ($stmtD) {
                        $ketVal = $keterangan !== '' ? $keterangan : null;
                        mysqli_stmt_bind_param($stmtD, 'iiss', $acaraId, $operatorId, $rel, $ketVal);
                        if (mysqli_stmt_execute($stmtD)) {
                            $berhasil++;
                        }
                        mysqli_stmt_close($stmtD);
                    }
                }
            }
        }

        if ($berhasil > 0) {
            catatLogAbs($koneksi, $operatorId, 'UPLOAD_DOKUMENTASI', "Mengunggah {$berhasil} foto dokumentasi acara #{$acaraId}");
            $flash = ['type' => 'success', 'text' => "{$berhasil} foto dokumentasi berhasil diunggah."];
        } else {
            $flash = ['type' => 'error', 'text' => 'Pilih minimal satu file gambar valid (JPG, PNG, WEBP maks. 6MB).'];
        }
    } elseif ($aksi === 'hapus_dokumentasi' && $hasDokTable) {
        $activeTab = 'dokumentasi';
        $dokId     = (int) ($_POST['dok_id'] ?? 0);
        if ($dokId > 0) {
            $stmtF = mysqli_prepare($koneksi, "SELECT file_path FROM dokumentasi WHERE id = ? AND acara_id = ? LIMIT 1");
            $fRow  = null;
            if ($stmtF) {
                mysqli_stmt_bind_param($stmtF, 'ii', $dokId, $acaraId);
                mysqli_stmt_execute($stmtF);
                $fRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtF)) ?: null;
                mysqli_stmt_close($stmtF);
            }
            $stmtDelD = mysqli_prepare($koneksi, "DELETE FROM dokumentasi WHERE id = ? AND acara_id = ?");
            if ($stmtDelD) {
                mysqli_stmt_bind_param($stmtDelD, 'ii', $dokId, $acaraId);
                if (mysqli_stmt_execute($stmtDelD) && $fRow && !empty($fRow['file_path'])) {
                    $full = __DIR__ . '/../' . ltrim($fRow['file_path'], '/');
                    if (is_file($full)) {
                        @unlink($full);
                    }
                }
                mysqli_stmt_close($stmtDelD);
                $flash = ['type' => 'success', 'text' => 'Foto dokumentasi dihapus.'];
            }
        }
    } elseif ($aksi === 'hapus_acara' && $role === 'admin') {
        $stmtDelAc = mysqli_prepare($koneksi, "DELETE FROM acara WHERE id = ?");
        if ($stmtDelAc) {
            mysqli_stmt_bind_param($stmtDelAc, 'i', $acaraId);
            if (mysqli_stmt_execute($stmtDelAc)) {
                catatLogAbs($koneksi, $operatorId, 'HAPUS_ACARA', "Menghapus acara ID #{$acaraId}");
                mysqli_stmt_close($stmtDelAc);
                header('Location: scan_absensi.php');
                exit;
            }
            mysqli_stmt_close($stmtDelAc);
            $flash = ['type' => 'error', 'text' => 'Acara tidak dapat dihapus karena masih memiliki data terkait.'];
        }
    }
}

$acaraAktifList = [];
$kategoriList   = [];
$daftarHadir    = [];
$daftarDok      = [];

if (!$detailAcara) {
    $dokJoin   = $hasDokTable
        ? "LEFT JOIN (SELECT acara_id, COUNT(*) AS jml_foto FROM dokumentasi GROUP BY acara_id) dk ON dk.acara_id = a.id"
        : "";
    $dokSelect = $hasDokTable ? "COALESCE(dk.jml_foto, 0)" : "0";

    $sqlAktif = "
        SELECT
            a.id,
            a.judul,
            a.kategori,
            a.fakultas,
            a.program_studi,
            a.lokasi,
            a.tanggal_mulai,
            a.tanggal_selesai,
            a.status,
            COUNT(DISTINCT CASE WHEN ab.status_kehadiran IN ('hadir', 'koreksi') THEN ab.id END) AS jml_hadir,
            {$dokSelect} AS jml_foto
        FROM acara a
        LEFT JOIN pendaftaran p ON p.acara_id = a.id
        LEFT JOIN sesi_absensi sa ON sa.acara_id = a.id
        LEFT JOIN absensi ab ON ab.sesi_absensi_id = sa.id AND ab.pendaftaran_id = p.id
        {$dokJoin}
        WHERE a.status NOT IN ('selesai', 'dibatalkan')
        GROUP BY a.id
        ORDER BY a.tanggal_mulai ASC, a.id DESC
    ";
    if ($resA = mysqli_query($koneksi, $sqlAktif)) {
        while ($rowA = mysqli_fetch_assoc($resA)) {
            $acaraAktifList[] = $rowA;
        }
    }

    $katSet = [];
    foreach ($acaraAktifList as $itemA) {
        $kat = trim((string) ($itemA['kategori'] ?? '')) ?: (trim((string) ($itemA['fakultas'] ?? '')) ?: 'Umum');
        $katSet[$kat] = true;
    }
    $kategoriList = array_keys($katSet);
} else {
    $selTtd = $hasTtd ? "ab.tanda_tangan" : "NULL AS tanda_tangan";
    $stmtH  = mysqli_prepare(
        $koneksi,
        "SELECT
            ab.id AS absensi_id,
            ab.waktu_checkin,
            ab.metode,
            {$selTtd},
            COALESCE(NULLIF(p.nama_lengkap, ''), u.name) AS nama_peserta,
            COALESCE(NULLIF(p.nim_nik, ''), u.nim_nik) AS nim_nik,
            COALESCE(NULLIF(p.program_studi, ''), NULLIF(p.fakultas, ''), u.program_studi, u.fakultas, '-') AS instansi_prodi
         FROM absensi ab
         INNER JOIN sesi_absensi sa ON sa.id = ab.sesi_absensi_id
         INNER JOIN pendaftaran p ON p.id = ab.pendaftaran_id
         LEFT JOIN users u ON u.id = p.user_id
         WHERE sa.acara_id = ?
         ORDER BY ab.waktu_checkin DESC, ab.id DESC"
    );
    if ($stmtH) {
        mysqli_stmt_bind_param($stmtH, 'i', $acaraId);
        mysqli_stmt_execute($stmtH);
        $resH = mysqli_stmt_get_result($stmtH);
        while ($h = mysqli_fetch_assoc($resH)) {
            $daftarHadir[] = $h;
        }
        mysqli_stmt_close($stmtH);
    }

    if (isset($_GET['export']) && $_GET['export'] === 'csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="absensi_acara_' . $acaraId . '_' . date('Ymd_His') . '.csv"');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, ['No', 'NIM / ID', 'Nama Peserta', 'Instansi / Prodi', 'Metode', 'Waktu']);
        $noC = 1;
        foreach (array_reverse($daftarHadir) as $hc) {
            fputcsv($out, [
                $noC++,
                $hc['nim_nik'] ?: '-',
                $hc['nama_peserta'] ?: '-',
                $hc['instansi_prodi'] ?: '-',
                $hc['metode'] ?: 'manual',
                !empty($hc['waktu_checkin']) ? date('H:i', strtotime($hc['waktu_checkin'])) : '-',
            ]);
        }
        fclose($out);
        exit;
    }

    if ($hasDokTable) {
        $stmtDok = mysqli_prepare(
            $koneksi,
            "SELECT id, file_path, keterangan, uploaded_at FROM dokumentasi WHERE acara_id = ? ORDER BY id DESC"
        );
        if ($stmtDok) {
            mysqli_stmt_bind_param($stmtDok, 'i', $acaraId);
            mysqli_stmt_execute($stmtDok);
            $resDok = mysqli_stmt_get_result($stmtDok);
            while ($dk = mysqli_fetch_assoc($resDok)) {
                $daftarDok[] = $dk;
            }
            mysqli_stmt_close($stmtDok);
        }
    }
}

require_once __DIR__ . '/../header.php';
?>

<script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>

<style>
    @keyframes scanLaserBeam {
        0%, 100% { top: 10%; opacity: 0.7; }
        50% { top: 88%; opacity: 1; }
    }
    .soft-top-strip {
        background: linear-gradient(110deg, #ecfdf5 0%, #f0fdfa 55%, #f7fee7 100%);
    }
    .active-event-card {
        background: #ffffff;
        box-shadow: 0 6px 20px -10px rgba(15, 23, 42, 0.12);
    }
    .active-event-card:hover {
        box-shadow: 0 14px 28px -12px rgba(5, 150, 105, 0.22);
    }
    .scanner-stage {
        background: linear-gradient(155deg, #0f172a 0%, #064e3b 100%);
    }
    .laser-beam {
        animation: scanLaserBeam 2.1s ease-in-out infinite;
    }
</style>

<?php if ($flash): ?>
    <?php
    $fType  = $flash['type'] ?? 'success';
    $fClass = match ($fType) {
        'success' => 'bg-emerald-50 border-emerald-200 text-emerald-900',
        'warning' => 'bg-amber-50 border-amber-200 text-amber-900',
        default   => 'bg-rose-50 border-rose-200 text-rose-800',
    };
    ?>
    <div id="flash-alert" data-flash-type="<?= htmlspecialchars($fType, ENT_QUOTES, 'UTF-8') ?>"
         class="mb-4 px-4 py-3 rounded-xl border text-xs sm:text-sm font-semibold <?= $fClass ?>">
        <?= htmlspecialchars($flash['text'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<?php if ($acaraId > 0 && !$detailAcara): ?>
    <div class="bg-white rounded-2xl border border-slate-200 p-6 sm:p-8 text-center shadow-2xs">
        <div class="inline-flex px-3 py-1 rounded-full bg-rose-50 text-rose-700 border border-rose-200 text-xs font-bold mb-2">
            ID #<?= $acaraId ?> Tidak Ditemukan
        </div>
        <h2 class="text-lg font-extrabold text-slate-900">Data Acara Tidak Ditemukan di Database</h2>
        <p class="text-xs sm:text-sm text-slate-500 mt-1">
            Silakan kembali ke daftar acara aktif dan pilih acara yang tersedia.
        </p>
        <a href="scan_absensi.php"
           class="inline-flex items-center justify-center mt-4 px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition">
            ← Kembali ke Daftar Acara Aktif
        </a>
    </div>

<?php elseif (!$detailAcara): ?>
    <!-- TAMPILAN 1: DAFTAR CARD ACARA AKTIF (BERSIH & RINGAN) -->
    <div class="soft-top-strip rounded-2xl border border-emerald-200/70 p-4 sm:p-6 mb-5 shadow-2xs">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
            <div class="min-w-0">
                <div class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white border border-emerald-200 text-[11px] font-bold text-emerald-800">
                    <span class="w-2 h-2 rounded-full bg-emerald-500"></span>
                    Acara Aktif • HadirAcara UNWAHAS
                </div>
                <h2 class="text-xl sm:text-2xl font-extrabold text-slate-900 mt-2 break-words">
                    Daftar Acara Aktif & Berjalan
                </h2>
                <p class="text-xs sm:text-sm text-slate-600 mt-0.5">
                    Klik card acara untuk membuka ruang scan QR/barcode, input cepat, absensi manual, dan dokumentasi.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2 shrink-0">
                <span class="px-3.5 py-2 rounded-xl bg-white border border-slate-200 text-xs font-bold text-slate-700">
                    <?= count($acaraAktifList) ?> Acara Aktif
                </span>
                <?php if ($role === 'admin'): ?>
                    <a href="acara.php"
                       class="px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-bold transition">
                        + Buat Acara
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 mb-5 shadow-2xs">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-1.5" id="kategoriChips">
                <button type="button" data-kat="" onclick="setKategoriCard(this)"
                        class="kat-chip px-3.5 py-1.5 rounded-xl text-xs font-bold bg-emerald-700 text-white transition cursor-pointer">
                    Semua
                </button>
                <?php foreach ($kategoriList as $katName): ?>
                    <button type="button" data-kat="<?= htmlspecialchars(strtolower($katName), ENT_QUOTES, 'UTF-8') ?>" onclick="setKategoriCard(this)"
                            class="kat-chip px-3.5 py-1.5 rounded-xl text-xs font-semibold bg-slate-100 hover:bg-emerald-50 text-slate-700 hover:text-emerald-800 transition cursor-pointer">
                        <?= htmlspecialchars($katName, ENT_QUOTES, 'UTF-8') ?>
                    </button>
                <?php endforeach; ?>
            </div>

            <input type="text" id="cariCardAcara" onkeyup="filterCardAcara()"
                   placeholder="Cari nama acara, lokasi, kode..."
                   class="w-full lg:w-72 px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
        </div>
    </div>

    <div id="gridAcaraAktif" class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4">
        <?php if (empty($acaraAktifList)): ?>
            <div class="col-span-full bg-white rounded-2xl border border-dashed border-slate-300 p-8 text-center">
                <div class="text-base font-bold text-slate-800">Belum Ada Acara Aktif</div>
                <p class="text-xs sm:text-sm text-slate-500 mt-1">
                    Belum ada acara yang sedang berjalan atau dibuka pendaftarannya saat ini.
                </p>
                <?php if ($role === 'admin'): ?>
                    <a href="acara.php"
                       class="inline-flex items-center justify-center mt-4 px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-bold transition">
                        Kelola Acara
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <?php foreach ($acaraAktifList as $ac): ?>
                <?php
                $aid       = (int) $ac['id'];
                $katLabel  = trim((string) ($ac['kategori'] ?? '')) ?: (trim((string) ($ac['fakultas'] ?? '')) ?: 'Umum');
                $kodeLabel = 'EVT-' . str_pad((string) $aid, 3, '0', STR_PAD_LEFT);
                $tglFmt    = !empty($ac['tanggal_mulai']) ? date('Y-m-d', strtotime($ac['tanggal_mulai'])) : '-';
                $hadirCnt  = (int) ($ac['jml_hadir'] ?? 0);
                $fotoCnt   = (int) ($ac['jml_foto'] ?? 0);
                ?>
                <a href="?acara_id=<?= $aid ?>&tab=scan"
                   data-kategori="<?= htmlspecialchars(strtolower($katLabel), ENT_QUOTES, 'UTF-8') ?>"
                   class="acara-aktif-card active-event-card group rounded-2xl border border-slate-200/90 hover:border-emerald-500/70 p-4 sm:p-5 transition-all flex flex-col justify-between">
                    <div>
                        <div class="flex items-center justify-between gap-2 mb-2.5">
                            <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200/80 group-hover:bg-emerald-700 group-hover:text-white transition">
                                <?= htmlspecialchars($katLabel, ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <span class="font-mono text-xs font-semibold text-slate-400">
                                <?= htmlspecialchars($kodeLabel, ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>

                        <h3 class="text-base sm:text-lg font-extrabold text-slate-900 group-hover:text-emerald-800 transition leading-snug break-words">
                            <?= htmlspecialchars($ac['judul'], ENT_QUOTES, 'UTF-8') ?>
                        </h3>

                        <div class="mt-3 space-y-1 text-xs sm:text-sm text-slate-600">
                            <div><span class="text-slate-400">Tanggal:</span> <span class="font-medium text-slate-700"><?= htmlspecialchars($tglFmt, ENT_QUOTES, 'UTF-8') ?></span></div>
                            <div class="truncate"><span class="text-slate-400">Lokasi:</span> <span class="font-medium text-slate-700"><?= htmlspecialchars($ac['lokasi'] ?: '-', ENT_QUOTES, 'UTF-8') ?></span></div>
                        </div>
                    </div>

                    <div class="mt-4 pt-3 border-t border-slate-100 flex items-center justify-between text-xs font-bold">
                        <span class="text-emerald-700"><?= $hadirCnt ?> Hadir</span>
                        <span class="text-slate-500 group-hover:text-emerald-700 transition"><?= $fotoCnt ?> Foto →</span>
                    </div>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

<?php else: ?>
    <!-- TAMPILAN 2: HEADER ACARA & TAB NAVIGASI (BERSIH, TERANG, TIDAK BERAT) -->
    <?php
    $jmlHadir  = count($daftarHadir);
    $jmlFoto   = count($daftarDok);
    $katLabel  = trim((string) ($detailAcara['kategori'] ?? '')) ?: (trim((string) ($detailAcara['fakultas'] ?? '')) ?: 'Umum');
    $kodeLabel = 'EVT-' . str_pad((string) $acaraId, 3, '0', STR_PAD_LEFT);
    $tglLabel  = !empty($detailAcara['tanggal_mulai']) ? date('Y-m-d', strtotime($detailAcara['tanggal_mulai'])) : '-';
    ?>

    <div class="flex flex-wrap items-center justify-between gap-2 mb-3.5">
        <a href="scan_absensi.php"
           class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 text-xs sm:text-sm font-semibold transition">
            ← Daftar Acara
        </a>

        <?php if ($role === 'admin'): ?>
            <a href="acara.php"
               class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition">
                + Buat Acara
            </a>
        <?php endif; ?>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-2xs mb-5 overflow-hidden">
        <div class="h-1 w-full bg-gradient-to-r from-emerald-600 via-teal-500 to-lime-400"></div>

        <div class="p-4 sm:p-6 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2 mb-1.5">
                    <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200/80">
                        <?= htmlspecialchars($katLabel, ENT_QUOTES, 'UTF-8') ?>
                    </span>
                    <span class="font-mono text-xs font-semibold text-slate-400">
                        <?= htmlspecialchars($kodeLabel, ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </div>

                <h2 class="text-xl sm:text-2xl font-extrabold text-slate-900 break-words">
                    <?= htmlspecialchars($detailAcara['judul'], ENT_QUOTES, 'UTF-8') ?>
                </h2>

                <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs sm:text-sm text-slate-600">
                    <span><strong class="text-slate-800 font-semibold">Tanggal:</strong> <?= htmlspecialchars($tglLabel, ENT_QUOTES, 'UTF-8') ?></span>
                    <span><strong class="text-slate-800 font-semibold">Lokasi:</strong> <?= htmlspecialchars($detailAcara['lokasi'] ?: '-', ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="px-2.5 py-0.5 rounded-full text-xs font-bold bg-emerald-50 text-emerald-800 border border-emerald-200/70">
                        <?= $jmlHadir ?> Hadir
                    </span>
                </div>
            </div>

            <div class="flex items-center gap-2 shrink-0">
                <a href="?acara_id=<?= $acaraId ?>&export=csv"
                   class="inline-flex items-center justify-center px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition">
                    Export CSV
                </a>

                <?php if ($role === 'admin'): ?>
                    <form method="POST" action="" class="inline" onsubmit="return confirm('Hapus acara ini secara permanen?');">
                        <input type="hidden" name="aksi" value="hapus_acara">
                        <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                        <button type="submit"
                                class="px-3.5 py-2 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 text-xs sm:text-sm font-semibold transition cursor-pointer">
                            Hapus
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="px-4 sm:px-6 border-t border-slate-100 bg-slate-50/50 flex items-center gap-4 sm:gap-6 overflow-x-auto">
            <?php
            $tabs = [
                'scan'        => 'Scan Barcode / QR',
                'manual'      => 'Absensi Manual',
                'hadir'       => 'Daftar Hadir (' . $jmlHadir . ')',
                'dokumentasi' => 'Dokumentasi (' . $jmlFoto . ')',
            ];
            foreach ($tabs as $key => $label):
                $isAct = ($activeTab === $key);
            ?>
                <a href="?acara_id=<?= $acaraId ?>&tab=<?= $key ?>"
                   class="py-3 text-xs sm:text-sm font-bold whitespace-nowrap border-b-2 transition <?= $isAct ? 'border-emerald-700 text-emerald-800' : 'border-transparent text-slate-500 hover:text-slate-800' ?>">
                    <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if ($activeTab === 'scan'): ?>
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
            <div class="lg:col-span-7 space-y-5">
                <div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-2xs">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-3.5">
                        <div class="flex items-center gap-2 text-xs sm:text-sm font-bold text-slate-800">
                            <span class="w-2 h-2 rounded-full bg-emerald-500"></span>
                            <span>Kamera siap digunakan</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <button type="button" id="btn-start-cam" onclick="startQrCamera()"
                                    class="px-3.5 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-bold transition cursor-pointer">
                                Mulai Kamera
                            </button>
                            <button type="button" id="btn-stop-cam" onclick="stopQrCamera()" disabled
                                    class="px-3 py-2 rounded-xl bg-slate-200 hover:bg-slate-300 disabled:opacity-45 text-slate-700 text-xs font-semibold transition cursor-pointer">
                                Stop
                            </button>
                        </div>
                    </div>

                    <div class="scanner-stage relative rounded-2xl overflow-hidden border border-slate-800 min-h-[210px] sm:min-h-[245px] flex items-center justify-center">
                        <div id="qr-reader" class="w-full"></div>
                        <div id="qr-placeholder" class="text-center p-5 text-slate-200">
                            <p class="text-xs sm:text-sm font-medium">
                                Klik "Mulai Kamera" untuk memindai barcode KTM atau QR Code
                            </p>
                        </div>
                        <div id="scanner-laser" class="hidden pointer-events-none absolute inset-x-8 h-0.5 bg-lime-300 shadow-[0_0_12px_#bef264] laser-beam"></div>
                    </div>

                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-500">
                        <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer">
                            <input type="checkbox" id="auto-submit-scan" checked class="rounded text-emerald-700 focus:ring-emerald-600">
                            <span>Auto-submit saat terdeteksi</span>
                        </label>
                        <span id="last-scan-info" class="truncate">Hasil scan terakhir: <strong>-</strong></span>
                    </div>
                </div>

                <div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-2xs">
                    <h3 class="text-sm font-extrabold text-slate-900 mb-2.5">
                        Input Cepat / Scanner Barcode USB
                    </h3>

                    <form id="form-scan-cepat" method="POST" action="" class="flex flex-col sm:flex-row gap-2.5">
                        <input type="hidden" name="aksi" value="scan_cepat">
                        <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                        <input type="hidden" name="tab" value="scan">
                        <input type="hidden" id="metode-scan-input" name="metode" value="barcode_ktm">

                        <input type="text" id="kode_peserta" name="kode_peserta" required autofocus autocomplete="off"
                               placeholder="Scan atau ketik NIM (cth: 230411001)..."
                               class="flex-1 px-3.5 py-2.5 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">

                        <button type="submit"
                                class="px-5 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition cursor-pointer">
                            Absen
                        </button>
                    </form>

                    <div class="mt-3">
                        <div class="text-[11px] text-slate-500 mb-1.5">Klik cepat NIM peserta:</div>
                        <div class="flex flex-wrap gap-1.5">
                            <?php
                            $contoh = [
                                ['230411001', 'Rina Puspita'],
                                ['230411002', 'Ahmad Fauzi'],
                                ['230411003', 'Siti Aisyah'],
                            ];
                            foreach ($contoh as [$cNim, $cNama]):
                            ?>
                                <button type="button" onclick="isiCepatNim('<?= $cNim ?>')"
                                        class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-emerald-50 border border-slate-200/80 text-[11px] font-semibold text-slate-700 hover:text-emerald-800 transition cursor-pointer">
                                    <?= $cNim ?> • <?= $cNama ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="lg:col-span-5 bg-white rounded-2xl border border-slate-200/90 p-5 sm:p-6 shadow-2xs flex flex-col items-center justify-center text-center">
                <h3 class="text-base sm:text-lg font-extrabold text-slate-900">QR Code Check-In Acara</h3>
                <p class="text-xs text-slate-500 mt-1 max-w-xs">
                    Tampilkan QR ini di meja registrasi agar peserta dapat memindai kode acara.
                </p>

                <div class="my-5 p-4 rounded-2xl bg-slate-50/70 border border-slate-200/80 flex items-center justify-center">
                    <div id="qr-acara-box"></div>
                </div>

                <div class="px-3 py-1 rounded-lg bg-slate-100 font-mono text-xs font-bold text-slate-700 mb-4">
                    <?= htmlspecialchars($kodeLabel, ENT_QUOTES, 'UTF-8') ?>
                </div>

                <button type="button" onclick="unduhQrAcara()"
                        class="w-full sm:w-auto px-5 py-2.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs sm:text-sm font-bold transition cursor-pointer">
                    ↓ Unduh QR Code
                </button>
            </div>
        </div>

    <?php elseif ($activeTab === 'manual'): ?>
        <div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-2xs">
            <h3 class="text-base sm:text-lg font-extrabold text-slate-900 mb-1">Input Kehadiran Manual</h3>
            <p class="text-xs text-slate-500 mb-5">Catat kehadiran peserta secara manual beserta tanda tangan digital</p>

            <form id="form-absensi-manual" method="POST" action="" onsubmit="return siapkanTandaTangan()" class="space-y-4">
                <input type="hidden" name="aksi" value="absensi_manual">
                <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                <input type="hidden" name="tab" value="manual">
                <input type="hidden" id="ttd-base64" name="tanda_tangan" value="">

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">NIM / ID Peserta *</label>
                        <input type="text" name="nim_id" required placeholder="cth: 230411005"
                               class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">Nama Lengkap *</label>
                        <input type="text" name="nama_lengkap" required placeholder="Nama lengkap peserta"
                               class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">Instansi / Prodi *</label>
                        <input type="text" name="instansi_prodi" required placeholder="cth: Teknik Informatika"
                               class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">No. HP / WhatsApp</label>
                        <input type="text" name="no_hp" placeholder="08xxxxxxxxxx"
                               class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                    </div>
                </div>

                <div>
                    <div class="flex items-center justify-between mb-1.5">
                        <label class="text-xs font-bold text-slate-700">Tanda Tangan Digital</label>
                        <button type="button" onclick="hapusTandaTangan()" class="text-xs font-semibold text-rose-600 hover:underline cursor-pointer">
                            Hapus Tanda Tangan
                        </button>
                    </div>
                    <div class="rounded-2xl border-2 border-dashed border-slate-300 bg-slate-50/50 overflow-hidden">
                        <canvas id="canvas-ttd" class="w-full h-44 sm:h-48 block touch-none bg-white"></canvas>
                    </div>
                    <div class="text-[11px] text-slate-400 mt-1">
                        Goreskan tanda tangan menggunakan mouse atau jari pada layar sentuh.
                    </div>
                </div>

                <button type="submit"
                        class="w-full py-3 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-sm font-bold transition cursor-pointer">
                    ✓ Simpan Kehadiran
                </button>
            </form>
        </div>

    <?php elseif ($activeTab === 'hadir'): ?>
        <div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-2xs">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
                <div>
                    <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Daftar Peserta Hadir</h3>
                    <p class="text-xs text-slate-500">Total tercatat hadir: <?= $jmlHadir ?> peserta</p>
                </div>
                <input type="text" id="cariDaftarHadir" onkeyup="filterDaftarHadir()"
                       placeholder="Cari nama, NIM/ID, prodi..."
                       class="w-full sm:w-64 px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
            </div>

            <div class="overflow-x-auto -mx-4 sm:mx-0">
                <div class="inline-block min-w-full align-middle px-4 sm:px-0">
                    <table id="tabelDaftarHadir" class="w-full text-left border-collapse text-xs sm:text-sm">
                        <thead>
                            <tr class="border-b border-slate-200 text-[11px] uppercase text-slate-500 bg-slate-50/80">
                                <th class="py-3 px-3">No</th>
                                <th class="py-3 px-3">NIM / ID</th>
                                <th class="py-3 px-3">Nama Peserta</th>
                                <th class="py-3 px-3">Instansi / Prodi</th>
                                <th class="py-3 px-3">Metode</th>
                                <th class="py-3 px-3">Waktu</th>
                                <th class="py-3 px-3">Tanda Tangan</th>
                                <th class="py-3 px-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (empty($daftarHadir)): ?>
                                <tr>
                                    <td colspan="8" class="py-7 px-4 text-center text-slate-500">Belum ada peserta hadir pada acara ini.</td>
                                </tr>
                            <?php else: ?>
                                <?php $noH = 1; foreach ($daftarHadir as $hd): ?>
                                    <?php
                                    $metVal   = $hd['metode'] ?? 'manual';
                                    $metLabel = match ($metVal) {
                                        'barcode_ktm' => 'Barcode KTM',
                                        'qr_code'     => 'QR Code',
                                        default       => 'Manual',
                                    };
                                    $metBadge = $metVal === 'manual'
                                        ? 'bg-emerald-50 text-emerald-800 border-emerald-200/80'
                                        : 'bg-sky-50 text-sky-800 border-sky-200/80';
                                    ?>
                                    <tr class="hover:bg-slate-50/70 transition">
                                        <td class="py-3 px-3 text-slate-500"><?= $noH++ ?></td>
                                        <td class="py-3 px-3 font-mono text-xs text-slate-700 whitespace-nowrap">
                                            <?= htmlspecialchars($hd['nim_nik'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                        </td>
                                        <td class="py-3 px-3 font-semibold text-slate-900">
                                            <?= htmlspecialchars($hd['nama_peserta'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                        </td>
                                        <td class="py-3 px-3 text-slate-600">
                                            <?= htmlspecialchars($hd['instansi_prodi'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                        </td>
                                        <td class="py-3 px-3 whitespace-nowrap">
                                            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold border <?= $metBadge ?>">
                                                <?= htmlspecialchars($metLabel, ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        </td>
                                        <td class="py-3 px-3 text-slate-600 whitespace-nowrap">
                                            <?= !empty($hd['waktu_checkin']) ? date('H:i', strtotime($hd['waktu_checkin'])) : '-' ?>
                                        </td>
                                        <td class="py-3 px-3 whitespace-nowrap">
                                            <?php if (!empty($hd['tanda_tangan']) && str_starts_with($hd['tanda_tangan'], 'data:image/')): ?>
                                                <img src="<?= htmlspecialchars($hd['tanda_tangan'], ENT_QUOTES, 'UTF-8') ?>"
                                                     alt="TTD" class="h-8 w-20 object-contain rounded border border-slate-200 bg-white p-0.5">
                                            <?php else: ?>
                                                <span class="text-slate-400">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="py-3 px-3 text-right whitespace-nowrap">
                                            <form method="POST" action="" class="inline" onsubmit="return confirm('Hapus catatan kehadiran ini?');">
                                                <input type="hidden" name="aksi" value="hapus_hadir">
                                                <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                                                <input type="hidden" name="tab" value="hadir">
                                                <input type="hidden" name="absensi_id" value="<?= (int) $hd['absensi_id'] ?>">
                                                <button type="submit"
                                                        class="px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-semibold transition cursor-pointer">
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

    <?php elseif ($activeTab === 'dokumentasi'): ?>
        <div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-2xs">
            <form method="POST" action="" enctype="multipart/form-data"
                  class="rounded-2xl border-2 border-dashed border-slate-200 bg-slate-50/60 p-5 sm:p-7 text-center mb-6">
                <input type="hidden" name="aksi" value="unggah_dokumentasi">
                <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                <input type="hidden" name="tab" value="dokumentasi">

                <div class="w-10 h-10 mx-auto mb-2.5 rounded-xl bg-emerald-700 text-white flex items-center justify-center font-bold text-sm">
                    ↑
                </div>
                <h3 class="text-sm sm:text-base font-extrabold text-slate-900">Unggah Foto Dokumentasi Acara</h3>
                <p class="text-xs text-slate-500 mt-0.5 mb-4">
                    Mendukung banyak foto sekaligus (JPG, PNG, WEBP • maks. 6MB per file)
                </p>

                <div class="max-w-xl mx-auto flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5">
                    <input type="text" name="keterangan" placeholder="Keterangan foto (opsional)"
                           class="flex-1 px-3.5 py-2.5 text-sm rounded-xl border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                    <label class="px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold cursor-pointer transition text-center">
                        <span>↑ Pilih Foto</span>
                        <input type="file" name="foto_dok[]" accept="image/jpeg,image/png,image/webp" multiple onchange="this.form.submit()" class="sr-only">
                    </label>
                </div>
            </form>

            <?php if (empty($daftarDok)): ?>
                <div class="py-8 text-center text-xs sm:text-sm text-slate-400">
                    Belum ada foto dokumentasi untuk acara ini.
                </div>
            <?php else: ?>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                    <?php foreach ($daftarDok as $dok): ?>
                        <div class="rounded-2xl border border-slate-200 overflow-hidden bg-slate-50/40 flex flex-col justify-between">
                            <img src="../<?= htmlspecialchars(ltrim($dok['file_path'], '/'), ENT_QUOTES, 'UTF-8') ?>"
                                 alt="Dokumentasi Acara" class="w-full h-48 object-cover bg-slate-200">
                            <div class="p-3.5 flex items-center justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="text-xs font-bold text-slate-800 truncate">
                                        <?= htmlspecialchars($dok['keterangan'] ?: 'Dokumentasi Kegiatan', ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                    <div class="text-[11px] text-slate-400">
                                        <?= !empty($dok['uploaded_at']) ? date('d M Y H:i', strtotime($dok['uploaded_at'])) : '' ?>
                                    </div>
                                </div>
                                <form method="POST" action="" onsubmit="return confirm('Hapus foto dokumentasi ini?');">
                                    <input type="hidden" name="aksi" value="hapus_dokumentasi">
                                    <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                                    <input type="hidden" name="tab" value="dokumentasi">
                                    <input type="hidden" name="dok_id" value="<?= (int) $dok['id'] ?>">
                                    <button type="submit" class="px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-semibold cursor-pointer">
                                        Hapus
                                    </button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>

<script>
let currentKatFilter = '';

function setKategoriCard(btn) {
    if (!btn) return;
    currentKatFilter = (btn.getAttribute('data-kat') || '').toLowerCase();
    document.querySelectorAll('#kategoriChips .kat-chip').forEach(el => {
        el.className = 'kat-chip px-3.5 py-1.5 rounded-xl text-xs font-semibold bg-slate-100 hover:bg-emerald-50 text-slate-700 hover:text-emerald-800 transition cursor-pointer';
    });
    btn.className = 'kat-chip px-3.5 py-1.5 rounded-xl text-xs font-bold bg-emerald-700 text-white transition cursor-pointer';
    filterCardAcara();
}

function filterCardAcara() {
    const q = (document.getElementById('cariCardAcara')?.value || '').toLowerCase();
    const cards = document.querySelectorAll('#gridAcaraAktif .acara-aktif-card');
    cards.forEach(card => {
        const text = card.textContent.toLowerCase();
        const kat = (card.getAttribute('data-kategori') || '').toLowerCase();
        const matchKat = currentKatFilter === '' || kat === currentKatFilter;
        const matchText = q === '' || text.includes(q);
        card.style.display = (matchKat && matchText) ? '' : 'none';
    });
}

let html5QrInstance = null;
let isScanningActive = false;
let lastDecodedText = '';
let lastDecodedTime = 0;

function playScanTone(ok) {
    try {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return;
        const ctx = new AudioCtx();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.value = ok ? 880 : 320;
        gain.gain.value = 0.08;
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.start();
        setTimeout(() => { osc.stop(); ctx.close(); }, 130);
    } catch (e) {}
}

(function initAlertTone() {
    const el = document.getElementById('flash-alert');
    if (!el) return;
    const tp = el.getAttribute('data-flash-type');
    if (tp === 'success') {
        playScanTone(true);
        if (navigator.vibrate) navigator.vibrate(110);
    } else if (tp === 'error' || tp === 'warning') {
        playScanTone(false);
    }
})();

function isiCepatNim(nim) {
    const inp = document.getElementById('kode_peserta');
    if (inp) {
        inp.value = nim;
        inp.focus();
    }
}

async function startQrCamera() {
    if (isScanningActive || typeof Html5Qrcode === 'undefined') return;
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
            { fps: 10, qrbox: { width: 190, height: 190 } },
            (decodedText) => {
                const now = Date.now();
                const clean = String(decodedText || '').trim();
                if (!clean || (clean === lastDecodedText && now - lastDecodedTime < 2500)) return;
                lastDecodedText = clean;
                lastDecodedTime = now;

                const info = document.getElementById('last-scan-info');
                if (info) info.innerHTML = `Hasil scan terakhir: <strong class="text-emerald-700">${clean}</strong>`;

                const metInp = document.getElementById('metode-scan-input');
                if (metInp) metInp.value = 'qr_code';

                const kodInp = document.getElementById('kode_peserta');
                if (kodInp) kodInp.value = clean;

                playScanTone(true);
                const autoSub = document.getElementById('auto-submit-scan')?.checked ?? true;
                if (autoSub) {
                    stopQrCamera().finally(() => {
                        document.getElementById('form-scan-cepat')?.submit();
                    });
                }
            },
            () => {}
        );

        isScanningActive = true;
        if (btnStart) btnStart.disabled = true;
        if (btnStop) btnStop.disabled = false;
    } catch (e) {
        if (laser) laser.classList.add('hidden');
        if (placeholder) placeholder.classList.remove('hidden');
        alert('Kamera tidak dapat diakses. Periksa izin kamera di browser.');
    }
}

async function stopQrCamera() {
    const laser = document.getElementById('scanner-laser');
    const placeholder = document.getElementById('qr-placeholder');
    const btnStart = document.getElementById('btn-start-cam');
    const btnStop = document.getElementById('btn-stop-cam');

    if (html5QrInstance && isScanningActive) {
        try { await html5QrInstance.stop(); await html5QrInstance.clear(); } catch (e) {}
    }
    isScanningActive = false;
    if (laser) laser.classList.add('hidden');
    if (placeholder) placeholder.classList.remove('hidden');
    if (btnStart) btnStart.disabled = false;
    if (btnStop) btnStop.disabled = true;
}

(function initQrAcara() {
    const box = document.getElementById('qr-acara-box');
    if (!box || typeof QRCode === 'undefined') return;
    const payload = JSON.stringify({
        acara_id: <?= $acaraId ?>,
        kode: <?= json_encode($kodeLabel ?? ('EVT-' . $acaraId)) ?>
    });
    new QRCode(box, {
        text: payload,
        width: 156,
        height: 156,
        colorDark: '#064e3b',
        colorLight: '#ffffff',
        correctLevel: QRCode.CorrectLevel.M
    });
})();

function unduhQrAcara() {
    const box = document.getElementById('qr-acara-box');
    if (!box) return;
    const img = box.querySelector('img');
    const cvs = box.querySelector('canvas');
    const dataUrl = img && img.src ? img.src : (cvs ? cvs.toDataURL('image/png') : '');
    if (!dataUrl) return;
    const link = document.createElement('a');
    link.href = dataUrl;
    link.download = 'qr_acara_<?= $acaraId ?>.png';
    link.click();
}

let ttdCanvas = null;
let ttdCtx = null;
let ttdDrawing = false;
let ttdHasStroke = false;

(function initTtdCanvas() {
    ttdCanvas = document.getElementById('canvas-ttd');
    if (!ttdCanvas) return;
    ttdCtx = ttdCanvas.getContext('2d');

    function resizeCanvas() {
        const rect = ttdCanvas.getBoundingClientRect();
        const snapshot = ttdHasStroke ? ttdCanvas.toDataURL() : null;
        ttdCanvas.width = Math.max(300, rect.width);
        ttdCanvas.height = Math.max(150, rect.height);
        ttdCtx.lineWidth = 2.5;
        ttdCtx.lineCap = 'round';
        ttdCtx.strokeStyle = '#064e3b';
        if (snapshot) {
            const img = new Image();
            img.onload = () => ttdCtx.drawImage(img, 0, 0, ttdCanvas.width, ttdCanvas.height);
            img.src = snapshot;
        }
    }
    resizeCanvas();
    window.addEventListener('resize', resizeCanvas);

    function getPos(e) {
        const rect = ttdCanvas.getBoundingClientRect();
        const clientX = e.touches ? e.touches[0].clientX : e.clientX;
        const clientY = e.touches ? e.touches[0].clientY : e.clientY;
        return { x: clientX - rect.left, y: clientY - rect.top };
    }

    function startDraw(e) {
        e.preventDefault();
        ttdDrawing = true;
        ttdHasStroke = true;
        const p = getPos(e);
        ttdCtx.beginPath();
        ttdCtx.moveTo(p.x, p.y);
    }

    function moveDraw(e) {
        if (!ttdDrawing) return;
        e.preventDefault();
        const p = getPos(e);
        ttdCtx.lineTo(p.x, p.y);
        ttdCtx.stroke();
    }

    function endDraw() {
        ttdDrawing = false;
    }

    ttdCanvas.addEventListener('mousedown', startDraw);
    ttdCanvas.addEventListener('mousemove', moveDraw);
    window.addEventListener('mouseup', endDraw);

    ttdCanvas.addEventListener('touchstart', startDraw, { passive: false });
    ttdCanvas.addEventListener('touchmove', moveDraw, { passive: false });
    window.addEventListener('touchend', endDraw);
})();

function hapusTandaTangan() {
    if (!ttdCanvas || !ttdCtx) return;
    ttdCtx.clearRect(0, 0, ttdCanvas.width, ttdCanvas.height);
    ttdHasStroke = false;
    const hid = document.getElementById('ttd-base64');
    if (hid) hid.value = '';
}

function siapkanTandaTangan() {
    const hid = document.getElementById('ttd-base64');
    if (hid && ttdCanvas && ttdHasStroke) {
        hid.value = ttdCanvas.toDataURL('image/png');
    }
    return true;
}

function filterDaftarHadir() {
    const q = (document.getElementById('cariDaftarHadir')?.value || '').toLowerCase();
    const rows = document.querySelectorAll('#tabelDaftarHadir tbody tr');
    rows.forEach(row => {
        if (row.children.length === 1) return;
        row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
}
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
