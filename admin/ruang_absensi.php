<?php
require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Ruang Scan & Absensi';
$activeNav = 'scan_absensi';
$subLabel  = 'QR acara dinamis tiap 5 detik, absensi manual + TTD, daftar hadir, laporan acara, dan dokumentasi';

const QR_ROTATION_SECONDS = 5;
const TTD_MAX_BYTE        = 2097152; // 2 MB per berkas tanda tangan (PNG)
const TTD_MAX_BASE64_LEN  = 3000000; // batas panjang string base64 yang diterima
const FOTO_MAX_BYTE       = 6291456; // 6 MB per foto dokumentasi
const FOTO_MAX_FILES      = 5;
const CATATAN_MAX_LEN     = 250;     // kolom absensi.catatan = varchar(255)
const KETERANGAN_MAX_LEN  = 250;     // kolom dokumentasi.keterangan = varchar(255)

/* -------------------------------------------------------------------------
 * HELPER DASAR
 * ---------------------------------------------------------------------- */

function esc($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** json_encode aman untuk disisipkan ke dalam <script> (cegah breakout / XSS). */
function jsonAman($value): string
{
    $out = json_encode(
        $value,
        JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
    return $out === false ? 'null' : $out;
}

function potong(string $value, int $max): string
{
    $value = trim($value);
    if ($max <= 0 || $value === '') {
        return $value;
    }
    return function_exists('mb_substr') ? mb_substr($value, 0, $max, 'UTF-8') : substr($value, 0, $max);
}

function tableExistsRuang(mysqli $koneksi, string $table): bool
{
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }
    $esc = mysqli_real_escape_string($koneksi, $table);
    $res = mysqli_query($koneksi, "SHOW TABLES LIKE '{$esc}'");
    $cache[$table] = $res && mysqli_num_rows($res) > 0;
    return $cache[$table];
}

/** Daftar kolom tabel sebagai lookup, agar query menyesuaikan skema yang tersedia. */
function kolomTabel(mysqli $koneksi, string $table): array
{
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }
    $cols = [];
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
        $cache[$table] = $cols;
        return $cols;
    }
    if ($res = mysqli_query($koneksi, "SHOW COLUMNS FROM `{$table}`")) {
        while ($c = mysqli_fetch_assoc($res)) {
            $cols[(string) $c['Field']] = true;
        }
    }
    $cache[$table] = $cols;
    return $cols;
}

/** Eksekusi prepared statement tanpa fatal error bila query gagal. */
function stmtJalan(mysqli $koneksi, string $sql, string $types = '', array $params = [], ?int &$insertId = null): bool
{
    $stmt = mysqli_prepare($koneksi, $sql);
    if (!$stmt) {
        return false;
    }
    try {
        if ($types !== '') {
            mysqli_stmt_bind_param($stmt, $types, ...$params);
        }
        $ok = mysqli_stmt_execute($stmt);
        if ($ok && $insertId !== null) {
            $insertId = (int) mysqli_insert_id($koneksi);
        }
    } catch (mysqli_sql_exception $ex) {
        $ok = false;
    }
    mysqli_stmt_close($stmt);
    return (bool) $ok;
}

/** Ambil banyak baris sebagai array asosiatif. */
function ambilBaris(mysqli $koneksi, string $sql, string $types = '', array $params = []): array
{
    $rows = [];
    $stmt = mysqli_prepare($koneksi, $sql);
    if (!$stmt) {
        return $rows;
    }
    try {
        if ($types !== '') {
            mysqli_stmt_bind_param($stmt, $types, ...$params);
        }
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        while ($r = mysqli_fetch_assoc($res)) {
            $rows[] = $r;
        }
    } catch (mysqli_sql_exception $ex) {
        $rows = [];
    }
    mysqli_stmt_close($stmt);
    return $rows;
}

/* -------------------------------------------------------------------------
 * CSRF
 * ---------------------------------------------------------------------- */

function csrfTokenRuang(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return '';
    }
    if (empty($_SESSION['csrf_ruang_absensi']) || !is_string($_SESSION['csrf_ruang_absensi'])) {
        $_SESSION['csrf_ruang_absensi'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_ruang_absensi'];
}

function csrfValidRuang(string $token): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return true;
    }
    $sess = $_SESSION['csrf_ruang_absensi'] ?? '';
    return is_string($sess) && $sess !== '' && $token !== '' && hash_equals($sess, $token);
}

/* -------------------------------------------------------------------------
 * NOMOR HP / WHATSAPP
 * Wajib diawali 08 atau +62. Disimpan sebagai 08xxxxxxxxxx (format lokal),
 * ditautkan ke wa.me dengan awalan 62.
 * ---------------------------------------------------------------------- */

function normalisasiNoHp(string $raw): array
{
    $hasil = ['valid' => false, 'lokal' => '', 'wa' => '', 'alasan' => ''];

    $bersih = str_replace([' ', '-', '.', '(', ')'], '', trim($raw));
    if ($bersih === '') {
        $hasil['alasan'] = 'Nomor HP / WhatsApp wajib diisi.';
        return $hasil;
    }

    if (!preg_match('/^\+?[0-9]{8,17}$/', $bersih)) {
        $hasil['alasan'] = 'Nomor HP hanya boleh berisi angka dan wajib diawali 08 atau +62.';
        return $hasil;
    }

    $digit = ltrim($bersih, '+');

    if (str_starts_with($digit, '62')) {
        $nasional = substr($digit, 2);
    } elseif (str_starts_with($digit, '0')) {
        $nasional = substr($digit, 1);
    } elseif (str_starts_with($digit, '8')) {
        $nasional = $digit;
    } else {
        $hasil['alasan'] = 'Nomor HP wajib diawali 08 atau +62 (contoh: 081234567890).';
        return $hasil;
    }

    if (!preg_match('/^8[0-9]{7,12}$/', $nasional)) {
        $hasil['alasan'] = 'Format nomor HP tidak valid. Contoh: 081234567890 atau +6281234567890.';
        return $hasil;
    }

    $hasil['valid'] = true;
    $hasil['lokal'] = '0' . $nasional;
    $hasil['wa']    = '62' . $nasional;
    return $hasil;
}

function nomorWaTautan(string $tersimpan, string $pesan = ''): string
{
    $n = normalisasiNoHp($tersimpan);
    if (!$n['valid']) {
        return '';
    }
    $url = 'https://wa.me/' . $n['wa'];
    if ($pesan !== '') {
        $url .= '?text=' . rawurlencode($pesan);
    }
    return $url;
}

/* -------------------------------------------------------------------------
 * QR DINAMIS
 * ---------------------------------------------------------------------- */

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

/* -------------------------------------------------------------------------
 * REFERENSI DATA
 * ---------------------------------------------------------------------- */

function resolveUploaderUserId(mysqli $koneksi, int $sessionUserId): int
{
    if ($sessionUserId > 0) {
        $rows = ambilBaris($koneksi, "SELECT id FROM users WHERE id = ? LIMIT 1", 'i', [$sessionUserId]);
        if (!empty($rows[0]['id'])) {
            return (int) $rows[0]['id'];
        }
    }

    $rows = ambilBaris($koneksi, "SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");
    if (!empty($rows[0]['id'])) {
        return (int) $rows[0]['id'];
    }

    $rows = ambilBaris($koneksi, "SELECT id FROM users ORDER BY id ASC LIMIT 1");
    if (!empty($rows[0]['id'])) {
        return (int) $rows[0]['id'];
    }

    return 0;
}

function getOrCreateDefaultSesi(mysqli $koneksi, int $acaraId): int
{
    if ($acaraId <= 0 || !tableExistsRuang($koneksi, 'sesi_absensi')) {
        return 0;
    }

    $kolom = kolomTabel($koneksi, 'sesi_absensi');
    $order = isset($kolom['is_open']) ? 'is_open DESC, id ASC' : 'id ASC';

    $rows = ambilBaris(
        $koneksi,
        "SELECT id FROM sesi_absensi WHERE acara_id = ? ORDER BY {$order} LIMIT 1",
        'i',
        [$acaraId]
    );
    if (!empty($rows[0]['id'])) {
        return (int) $rows[0]['id'];
    }

    $adaIsOpen = isset($kolom['is_open']);
    $sql = "INSERT INTO sesi_absensi (acara_id, nama_sesi, waktu_buka, waktu_tutup" . ($adaIsOpen ? ", is_open" : "") . ")
            VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 6 HOUR)" . ($adaIsOpen ? ", 1" : "") . ")";

    $insertId = null;
    if (stmtJalan($koneksi, $sql, 'is', [$acaraId, 'Sesi Utama'], $insertId)) {
        return (int) $insertId;
    }
    return 0;
}

/* -------------------------------------------------------------------------
 * META ABSENSI (fallback untuk skema lama yang tidak punya kolom detail)
 * ---------------------------------------------------------------------- */

function packCatatanAbsensi(array $meta, int $maxLen = CATATAN_MAX_LEN, string $existingRaw = ''): string
{
    $bersih = [];

    // Pertahankan isi ABS_META lama (mis. catatan bebas) agar tidak terhapus saat baris diperbarui.
    if ($existingRaw !== '' && str_starts_with($existingRaw, 'ABS_META:')) {
        $lama = json_decode(substr($existingRaw, strlen('ABS_META:')), true);
        if (is_array($lama)) {
            foreach ($lama as $k => $v) {
                if (is_string($k) && is_string($v) && $v !== '') {
                    $bersih[$k] = $v;
                }
            }
        }
    } elseif ($existingRaw !== '' && !str_starts_with($existingRaw, 'TTD:')) {
        $bersih['catatan'] = $existingRaw;
    }

    foreach ($meta as $k => $v) {
        if ($v === null || $v === '') {
            continue;
        }
        $bersih[$k] = (string) $v;
    }

    $json = json_encode($bersih, JSON_UNESCAPED_UNICODE);
    $kunciPendek = ['nama_peserta', 'instansi_prodi', 'nim_id'];
    $putaran = 0;

    while ($json !== false && (strlen('ABS_META:' . $json) > $maxLen) && $putaran < 40) {
        foreach ($kunciPendek as $key) {
            if (isset($bersih[$key]) && strlen($bersih[$key]) > 6) {
                $bersih[$key] = substr($bersih[$key], 0, max(4, (int) (strlen($bersih[$key]) * 0.7)));
            }
        }
        $json = json_encode($bersih, JSON_UNESCAPED_UNICODE);
        $putaran++;
    }

    return 'ABS_META:' . ($json === false ? '{}' : $json);
}

function unpackCatatanAbsensi(?string $raw): array
{
    $out = [
        'nim_id'         => '',
        'nama_peserta'   => '',
        'instansi_prodi' => '',
        'no_hp'          => '',
        'ttd'            => '',
        'catatan'        => '',
    ];

    $raw = (string) $raw;
    if ($raw === '') {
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

/* -------------------------------------------------------------------------
 * META DOKUMENTASI (disimpan di kolom keterangan)
 * ---------------------------------------------------------------------- */

function encodeDokumentasiMeta(string $key, string $title, string $notes = ''): string
{
    $bersih = static function (string $v): string {
        return str_replace('|', '/', trim($v));
    };

    $key   = substr(preg_replace('/[^a-z_]/', '', strtolower($key)) ?? 'tambahan', 0, 20);
    $title = potong($bersih($title), 80);
    $notes = potong($bersih($notes), 100);

    return potong('DOC|' . $key . '|' . $title . '|' . $notes, KETERANGAN_MAX_LEN);
}

function parseDokumentasiMeta(?string $raw): array
{
    $raw = trim((string) $raw);

    if (str_starts_with($raw, 'DOC|')) {
        $parts = explode('|', $raw, 4);
        return [
            'key'    => $parts[1] ?? 'tambahan',
            'title'  => $parts[2] ?? 'Dokumentasi Tambahan',
            'notes'  => $parts[3] ?? '',
            'legacy' => false,
        ];
    }

    return [
        'key'    => 'tambahan',
        'title'  => $raw !== '' ? $raw : 'Dokumentasi Acara (Dokumentasi Lama)',
        'notes'  => '',
        'legacy' => true,
    ];
}

/* -------------------------------------------------------------------------
 * SIMPAN BERKAS
 * ---------------------------------------------------------------------- */

function direktoriUpload(string $sub): ?string
{
    $parent = realpath(__DIR__ . '/..');
    if ($parent === false) {
        return null;
    }

    $base = $parent . '/uploads';
    if (!is_dir($base) && !@mkdir($base, 0775, true)) {
        return null;
    }
    $baseReal = realpath($base);
    if ($baseReal === false) {
        return null;
    }

    $dir = $baseReal . '/' . $sub;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        return null;
    }
    $dirReal = realpath($dir);
    if ($dirReal === false || !str_starts_with($dirReal, $baseReal)) {
        return null;
    }
    return $dirReal;
}

/** Validasi & simpan tanda tangan PNG dari data URL. */
function simpanTandaTanganPng(string $dataUrl, int $acaraId, string $nim): ?string
{
    if ($dataUrl === '' || !str_starts_with($dataUrl, 'data:image/png;base64,')) {
        return null;
    }
    if (strlen($dataUrl) > TTD_MAX_BASE64_LEN) {
        return null;
    }

    $raw = substr($dataUrl, strlen('data:image/png;base64,'));
    $bin = base64_decode($raw, true);
    if ($bin === false || $bin === '' || strlen($bin) > TTD_MAX_BYTE) {
        return null;
    }
    if (substr($bin, 0, 8) !== "\x89PNG\r\n\x1a\n") {
        return null;
    }

    $dir = direktoriUpload('ttd');
    if ($dir === null) {
        return null;
    }

    $slug = preg_replace('/[^a-zA-Z0-9_-]/', '', $nim) ?? '';
    $slug = substr($slug, 0, 30);
    if ($slug === '') {
        $slug = 'peserta';
    }

    $fileName = 'ttd_acara_' . $acaraId . '_' . $slug . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.png';

    if (@file_put_contents($dir . '/' . $fileName, $bin) === false) {
        return null;
    }
    return 'uploads/ttd/' . $fileName;
}

/* -------------------------------------------------------------------------
 * SIMPAN ABSENSI MANUAL (menggunakan kolom detail tabel absensi bila ada)
 * ---------------------------------------------------------------------- */

function sisipkanAbsensi(mysqli $koneksi, array $data, array $kolomAbs): bool
{
    $cols = array_keys($data);
    $ph   = implode(', ', array_fill(0, count($cols), '?'));
    $sql  = "INSERT INTO absensi (`" . implode('`, `', $cols) . "`, `waktu_checkin`) VALUES ({$ph}, NOW())";

    $pakaiUpsert = !empty($data['pendaftaran_id']);
    if ($pakaiUpsert) {
        $upd = [];
        foreach ($cols as $c) {
            if (in_array($c, ['sesi_absensi_id', 'pendaftaran_id'], true)) {
                continue;
            }
            $upd[] = "`{$c}` = VALUES(`{$c}`)";
        }
        $upd[] = "`waktu_checkin` = NOW()";
        if (isset($kolomAbs['updated_at'])) {
            $upd[] = "`updated_at` = NOW()";
        }
        $sql .= " ON DUPLICATE KEY UPDATE " . implode(', ', $upd);
    }

    $params = [];
    $types  = '';
    foreach ($data as $v) {
        $params[] = $v;
        $types .= is_int($v) ? 'i' : 's';
    }

    return stmtJalan($koneksi, $sql, $types, $params);
}

function perbaruiAbsensi(mysqli $koneksi, int $absensiId, array $data, array $kolomAbs): bool
{
    unset($data['sesi_absensi_id']);
    if (!isset($kolomAbs['catatan'])) {
        unset($data['catatan']);
    }
    if (empty($data)) {
        return false;
    }

    $set    = [];
    $params = [];
    $types  = '';
    foreach ($data as $col => $val) {
        $set[]    = "`{$col}` = ?";
        $params[] = $val;
        $types   .= is_int($val) ? 'i' : 's';
    }
    $set[] = "`waktu_checkin` = NOW()";
    if (isset($kolomAbs['updated_at'])) {
        $set[] = "`updated_at` = NOW()";
    }

    $params[] = $absensiId;
    $types   .= 'i';

    $sql = "UPDATE absensi SET " . implode(', ', $set) . " WHERE id = ?";
    return stmtJalan($koneksi, $sql, $types, $params);
}

function simpanAbsensiManual(
    mysqli $koneksi,
    int $acaraId,
    int $sesiId,
    int $petugasId,
    array $kolomAbs,
    string $nim,
    string $nama,
    string $prodi,
    string $hpLokal,
    ?string $ttdRel
): bool {
    $punyaDetail = isset($kolomAbs['nim_nik_input'], $kolomAbs['nama_input'], $kolomAbs['instansi_input']);

    // 1. Cari pendaftaran yang benar-benar cocok dengan NIM pada acara ini
    $pendaftaranId = 0;
    if (tableExistsRuang($koneksi, 'pendaftaran') && $nim !== '') {
        $rows = ambilBaris(
            $koneksi,
            "SELECT id FROM pendaftaran WHERE acara_id = ? AND nim_nik = ? ORDER BY id ASC LIMIT 1",
            'is',
            [$acaraId, $nim]
        );
        if (!empty($rows[0]['id'])) {
            $pendaftaranId = (int) $rows[0]['id'];
        }
    }

    // 2. Susun data yang ditulis
    $data = [
        'sesi_absensi_id'  => $sesiId,
        'pendaftaran_id'   => $pendaftaranId > 0 ? $pendaftaranId : null,
        'metode'           => 'manual',
        'status_kehadiran' => 'hadir',
        'petugas_id'       => $petugasId > 0 ? $petugasId : null,
    ];

    if (isset($kolomAbs['catatan']) && !$punyaDetail) {
        $data['catatan'] = packCatatanAbsensi([
            'nim_id'         => $nim,
            'nama_peserta'   => $nama,
            'instansi_prodi' => $prodi,
            'no_hp'          => $hpLokal,
            'ttd'            => $ttdRel,
        ]);
    }

    if ($punyaDetail) {
        $data['nim_nik_input']  = $nim;
        $data['nama_input']     = $nama;
        $data['instansi_input'] = $prodi;
        if (isset($kolomAbs['no_hp_input'])) {
            $data['no_hp_input'] = $hpLokal;
        }
        if (isset($kolomAbs['ttd_path'])) {
            $data['ttd_path'] = $ttdRel;
        }
    }

    // 3. Tanpa pendaftaran_id: perbarui baris manual yang sama bila sudah ada
    if ($pendaftaranId <= 0) {
        if (isset($kolomAbs['nim_nik_input'])) {
            $ada = ambilBaris(
                $koneksi,
                "SELECT id FROM absensi
                 WHERE sesi_absensi_id = ? AND pendaftaran_id IS NULL AND nim_nik_input = ?
                 ORDER BY id ASC LIMIT 1",
                'is',
                [$sesiId, $nim]
            );
            if (!empty($ada[0]['id'])) {
                return perbaruiAbsensi($koneksi, (int) $ada[0]['id'], $data, $kolomAbs);
            }
        } elseif (isset($kolomAbs['catatan'])) {
            // Skema lama: identitas peserta tersimpan di dalam kolom catatan (ABS_META).
            $kandidat = ambilBaris(
                $koneksi,
                "SELECT id, catatan FROM absensi
                 WHERE sesi_absensi_id = ? AND pendaftaran_id IS NULL
                 ORDER BY id ASC",
                'i',
                [$sesiId]
            );
            foreach ($kandidat as $rowCek) {
                $metaCek = unpackCatatanAbsensi($rowCek['catatan'] ?? '');
                if ($metaCek['nim_id'] !== $nim) {
                    continue;
                }
                $dataLama = $data;
                $dataLama['catatan'] = packCatatanAbsensi(
                    [
                        'nim_id'         => $nim,
                        'nama_peserta'   => $nama,
                        'instansi_prodi' => $prodi,
                        'no_hp'          => $hpLokal,
                        'ttd'            => $ttdRel,
                    ],
                    CATATAN_MAX_LEN,
                    (string) ($rowCek['catatan'] ?? '')
                );
                return perbaruiAbsensi($koneksi, (int) $rowCek['id'], $dataLama, $kolomAbs);
            }
        }
    }

    return sisipkanAbsensi($koneksi, $data, $kolomAbs);
}

/* -------------------------------------------------------------------------
 * LABEL & FORMAT
 * ---------------------------------------------------------------------- */

function labelMetode(string $metode): string
{
    return match ($metode) {
        'qr_code'     => 'QR Code',
        'barcode_ktm' => 'Barcode KTM',
        'manual'      => 'Manual',
        default       => $metode !== '' ? ucfirst($metode) : '-',
    };
}

function labelStatusKehadiran(string $status): string
{
    return match ($status) {
        'hadir'   => 'Hadir',
        'izin'    => 'Izin',
        'koreksi' => 'Koreksi',
        default   => $status !== '' ? ucfirst($status) : '-',
    };
}

function labelStatusAcara(string $status): string
{
    return match ($status) {
        'draft'                => 'Draft',
        'pendaftaran_dibuka'   => 'Pendaftaran Dibuka',
        'pendaftaran_ditutup'  => 'Pendaftaran Ditutup',
        'sedang_berlangsung'   => 'Sedang Berlangsung',
        'selesai'              => 'Selesai',
        'dibatalkan'           => 'Dibatalkan',
        default                => $status !== '' ? ucfirst($status) : '-',
    };
}

function durasiAcara(string $mulai, string $selesai): string
{
    $a = strtotime($mulai);
    $b = strtotime($selesai);
    if (!$a || !$b || $b <= $a) {
        return '-';
    }
    $diff  = $b - $a;
    $hari  = intdiv($diff, 86400);
    $jam   = intdiv($diff % 86400, 3600);
    $menit = intdiv($diff % 3600, 60);

    $parts = [];
    if ($hari > 0) {
        $parts[] = $hari . ' hari';
    }
    if ($jam > 0) {
        $parts[] = $jam . ' jam';
    }
    if ($menit > 0) {
        $parts[] = $menit . ' menit';
    }
    return $parts ? implode(' ', $parts) : '-';
}

function formatTanggal(?string $nilai): string
{
    if (empty($nilai)) {
        return '-';
    }
    $ts = strtotime((string) $nilai);
    return $ts ? date('d M Y H:i', $ts) : '-';
}

/* -------------------------------------------------------------------------
 * STATUS ABSENSI ACARA (OTOMATIS BERBASIS JADWAL)
 *
 * Sumber kebenaran absensi adalah tanggal_mulai / tanggal_selesai, bukan
 * hanya kolom status. Dengan begitu acara yang jadwalnya sudah lewat tetap
 * tertutup walau status di database belum sempat diubah menjadi "selesai".
 * ---------------------------------------------------------------------- */

const ABSENSI_BUKA_SEBELUM_MENIT  = 60; // check-in boleh dibuka sebelum acara mulai
const ABSENSI_GRASI_SETELAH_MENIT = 0;  // toleransi setelah waktu selesai (0 = tepat tutup)

/**
 * Selaraskan kolom `status` acara dengan jadwalnya (otomatis "selesai").
 * Dipanggil malas saat halaman dibuka, sehingga status di database tidak
 * tertinggal ketika admin lupa mengubahnya setelah acara berakhir.
 * Hanya menyentuh status yang masih berjalan; draft/dibatalkan/selesai
 * yang sudah ada tidak ditimpa.
 */
function sinkronStatusAcaraOtomatis(mysqli $koneksi, ?array $acara): ?array
{
    if (!$acara || empty($acara['id'])) {
        return $acara;
    }

    $status = (string) ($acara['status'] ?? '');
    $mulai  = !empty($acara['tanggal_mulai']) ? strtotime((string) $acara['tanggal_mulai']) : false;
    $akhir  = !empty($acara['tanggal_selesai']) ? strtotime((string) $acara['tanggal_selesai']) : false;

    if (!$mulai || !$akhir || $akhir <= $mulai) {
        return $acara;
    }

    $statusBerjalan = ['pendaftaran_dibuka', 'pendaftaran_ditutup', 'sedang_berlangsung'];
    if (!in_array($status, $statusBerjalan, true)) {
        return $acara;
    }

    $sekarang   = time();
    $statusBaru = null;

    if ($sekarang > $akhir) {
        $statusBaru = 'selesai';
    } elseif ($sekarang >= $mulai && $status !== 'sedang_berlangsung') {
        $statusBaru = 'sedang_berlangsung';
    }

    if ($statusBaru === null) {
        return $acara;
    }

    $ok = stmtJalan(
        $koneksi,
        "UPDATE acara SET status = ? WHERE id = ? AND status = ?",
        'sis',
        [$statusBaru, (int) $acara['id'], $status]
    );

    if ($ok) {
        $acara['status'] = $statusBaru;
    }

    return $acara;
}

function statusAbsensiAcara(?array $acara): array
{
    $hasil = [
        'terbuka' => false,
        'kode'    => 'tanpa_data',
        'label'   => 'Tidak Tersedia',
        'judul'   => 'Data Acara Tidak Ditemukan',
        'pesan'   => 'Absensi tidak dapat dibuka karena data acara tidak ditemukan.',
    ];

    if (!$acara) {
        return $hasil;
    }

    $status = (string) ($acara['status'] ?? '');
    $mulai  = !empty($acara['tanggal_mulai']) ? strtotime((string) $acara['tanggal_mulai']) : false;
    $akhir  = !empty($acara['tanggal_selesai']) ? strtotime((string) $acara['tanggal_selesai']) : false;

    // 1) Penutupan karena status acara (tidak menunggu jadwal)
    if ($status === 'dibatalkan') {
        return array_merge($hasil, [
            'kode'  => 'dibatalkan',
            'label' => 'Dibatalkan',
            'judul' => 'Acara Dibatalkan',
            'pesan' => 'Acara ini dibatalkan, sehingga absensi ditutup dan tidak menerima scan QR maupun input manual.',
        ]);
    }

    if ($status === 'draft') {
        return array_merge($hasil, [
            'kode'  => 'draft',
            'label' => 'Draft',
            'judul' => 'Acara Masih Draft',
            'pesan' => 'Acara belum diaktifkan. Absensi hanya dapat dibuka setelah acara dipublikasikan.',
        ]);
    }

    // 2) Jadwal wajib valid agar batas waktu dapat dihitung
    if (!$mulai || !$akhir || $akhir <= $mulai) {
        return array_merge($hasil, [
            'kode'  => 'jadwal_tidak_valid',
            'label' => 'Jadwal Belum Valid',
            'judul' => 'Jadwal Acara Belum Lengkap',
            'pesan' => 'Tanggal mulai dan tanggal selesai acara belum valid, sehingga absensi belum dapat dibuka.',
        ]);
    }

    $sekarang  = time();
    $bukaPada  = $mulai - (ABSENSI_BUKA_SEBELUM_MENIT * 60);
    $tutupPada = $akhir + (ABSENSI_GRASI_SETELAH_MENIT * 60);

    // 3) Sudah melewati waktu selesai: tutup otomatis
    if ($sekarang > $tutupPada) {
        return array_merge($hasil, [
            'kode'  => 'otomatis_selesai',
            'label' => 'Selesai (otomatis)',
            'judul' => 'Acara Telah Selesai',
            'pesan' => 'Acara ini berakhir pada ' . formatTanggal((string) $acara['tanggal_selesai'])
                     . '. Absensi ditutup otomatis dan tidak menerima scan QR maupun input manual lagi.',
        ]);
    }

    // 4) Panitia menutup acara lebih awal dari jadwal
    if ($status === 'selesai') {
        return array_merge($hasil, [
            'kode'  => 'ditutup_admin',
            'label' => 'Selesai',
            'judul' => 'Acara Telah Selesai',
            'pesan' => 'Acara ini sudah ditandai selesai oleh panitia. Absensi ditutup dan tidak menerima scan QR maupun input manual lagi.',
        ]);
    }

    // 5) Belum masuk waktu buka check-in
    if ($sekarang < $bukaPada) {
        return array_merge($hasil, [
            'kode'  => 'belum_mulai',
            'label' => 'Belum Dimulai',
            'judul' => 'Absensi Belum Dibuka',
            'pesan' => 'Acara dijadwalkan mulai ' . formatTanggal((string) $acara['tanggal_mulai'])
                     . '. Absensi dibuka ' . ABSENSI_BUKA_SEBELUM_MENIT . ' menit sebelum acara dimulai.',
        ]);
    }

    return array_merge($hasil, [
        'terbuka' => true,
        'kode'    => 'berlangsung',
        'label'   => 'Absensi Dibuka',
        'judul'   => 'Absensi Dibuka',
        'pesan'   => '',
    ]);
}

/* -------------------------------------------------------------------------
 * KONTEKS DATABASE
 * ---------------------------------------------------------------------- */

$adaAbsensi     = tableExistsRuang($koneksi, 'absensi');
$adaPendaftaran = tableExistsRuang($koneksi, 'pendaftaran');
$adaDokumentasi = tableExistsRuang($koneksi, 'dokumentasi');
$adaSesi        = tableExistsRuang($koneksi, 'sesi_absensi');
$adaAcara       = tableExistsRuang($koneksi, 'acara');

$kolomAbsensi     = $adaAbsensi ? kolomTabel($koneksi, 'absensi') : [];
$kolomPendaftaran = $adaPendaftaran ? kolomTabel($koneksi, 'pendaftaran') : [];
$kolomUsers       = tableExistsRuang($koneksi, 'users') ? kolomTabel($koneksi, 'users') : [];
$kolomSesi        = $adaSesi ? kolomTabel($koneksi, 'sesi_absensi') : [];

$kategoriDokumentasi = [
    'publikasi'   => 'Flyer dan Poster Acara',
    'pembukaan'   => 'Dokumentasi Pembukaan',
    'pelaksanaan' => 'Dokumentasi Pelaksanaan Kegiatan',
    'penutupan'   => 'Dokumentasi Penutupan',
    'pendukung'   => 'Bukti Pendukung dan Kehadiran',
];

$csrfToken = csrfTokenRuang();

/* -------------------------------------------------------------------------
 * PARAMETER REQUEST
 * ---------------------------------------------------------------------- */

$acaraId   = (int) ($_GET['acara_id'] ?? $_POST['acara_id'] ?? 0);
$activeTab = trim((string) ($_GET['tab'] ?? $_POST['tab'] ?? 'scan'));
if (!in_array($activeTab, ['scan', 'manual', 'daftar', 'dokumentasi'], true)) {
    $activeTab = 'scan';
}

$acara = null;
if ($acaraId > 0 && $adaAcara) {
    $rows = ambilBaris($koneksi, "SELECT * FROM acara WHERE id = ? LIMIT 1", 'i', [$acaraId]);
    $acara = $rows[0] ?? null;
}

// Status acara mengikuti jadwal: lewat tanggal_selesai -> otomatis "selesai".
$acara = sinkronStatusAcaraOtomatis($koneksi, $acara);

// Endpoint AJAX untuk sinkronisasi QR tiap 5 detik
if (isset($_GET['ajax_qr']) && $_GET['ajax_qr'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');

    $statusAjax = statusAbsensiAcara($acara);

    // Absensi tertutup: jangan kirim payload QR yang bisa dipakai memindai.
    if ($acaraId <= 0 || !$statusAjax['terbuka']) {
        echo jsonAman([
            'terbuka' => false,
            'payload' => '',
            'kode'    => $statusAjax['kode'],
            'judul'   => $statusAjax['judul'],
            'pesan'   => $statusAjax['pesan'],
        ]);
        exit;
    }

    echo jsonAman(buildRotatingQrPayload($koneksi, $acaraId) + [
        'terbuka' => true,
        'kode'    => $statusAjax['kode'],
    ]);
    exit;
}

$flash         = null;
$sessionUserId = (int) ($_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);
$petugasId     = resolveUploaderUserId($koneksi, $sessionUserId);

/* Label & identitas acara (dipakai di halaman, pesan WA, laporan) */
$kodeAcaraBadge  = 'EVT-' . str_pad((string) $acaraId, 3, '0', STR_PAD_LEFT);
$fakultasSingkat = !empty($acara['fakultas']) ? strtolower((string) $acara['fakultas']) : 'unwahas';

$judulAcaraStr         = !empty($acara['judul']) ? (string) $acara['judul'] : 'Acara Tidak Ditemukan';
$deskripsiAcaraStr     = potong((string) ($acara['deskripsi'] ?? ''), 900);
$kategoriAcaraStr      = trim((string) ($acara['kategori'] ?? '')) !== '' ? (string) $acara['kategori'] : '-';
$penyelenggaraAcaraStr = trim((string) ($acara['penyelenggara'] ?? '')) !== '' ? (string) $acara['penyelenggara'] : '-';
$fakultasAcaraStr      = trim((string) ($acara['fakultas'] ?? '')) !== '' ? (string) $acara['fakultas'] : '-';
$prodiAcaraStr         = trim((string) ($acara['program_studi'] ?? '')) !== '' ? (string) $acara['program_studi'] : '-';
$lokasiAcaraStr        = !empty($acara['lokasi']) ? (string) $acara['lokasi'] : '-';
$tanggalAcaraStr       = !empty($acara['tanggal_mulai']) ? date('d M Y', strtotime((string) $acara['tanggal_mulai'])) : date('d M Y');
$mulaiTampil           = formatTanggal($acara['tanggal_mulai'] ?? null);
$selesaiTampil         = formatTanggal($acara['tanggal_selesai'] ?? null);
$durasiStr             = durasiAcara((string) ($acara['tanggal_mulai'] ?? ''), (string) ($acara['tanggal_selesai'] ?? ''));
$statusAcaraLabel      = labelStatusAcara((string) ($acara['status'] ?? ''));

/* Status absensi dihitung dari jadwal acara (otomatis), bukan hanya dari status manual. */
$absensiStatus  = statusAbsensiAcara($acara);
$absensiTerbuka = (bool) $absensiStatus['terbuka'];

/* -------------------------------------------------------------------------
 * PROSES POST
 * ---------------------------------------------------------------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $acaraId > 0 && $acara !== null) {
    $act = (string) ($_POST['act'] ?? '');

    if (!csrfValidRuang((string) ($_POST['csrf'] ?? ''))) {
        $flash = [
            'type'  => 'error',
            'title' => 'Sesi Kedaluwarsa',
            'msg'   => 'Token keamanan form tidak valid. Muat ulang halaman lalu coba lagi.',
        ];
        $act = '';
    }

    // Absensi tertutup (jadwal berakhir, dibatalkan, atau ditandai selesai):
    // tolak penyimpanan kehadiran walau request dikirim langsung ke server.
    if ($act === 'absen_manual' && !$absensiTerbuka) {
        $flash = [
            'type'  => 'error',
            'title' => $absensiStatus['judul'],
            'msg'   => $absensiStatus['pesan'],
        ];
        $act = '';
    }

    if ($act === 'absen_manual') {
        $activeTab = 'manual';

        $nim     = potong((string) ($_POST['nim_id'] ?? ''), 40);
        $nama    = potong((string) ($_POST['nama_lengkap'] ?? ''), 120);
        $prodi   = potong((string) ($_POST['instansi_prodi'] ?? ''), 120);
        $hpRaw   = potong((string) ($_POST['no_hp'] ?? ''), 25);
        $ttdData = trim((string) ($_POST['tanda_tangan'] ?? ''));

        $hp = normalisasiNoHp($hpRaw);

        if ($nim === '' || $nama === '' || $prodi === '') {
            $flash = [
                'type'  => 'error',
                'title' => 'Kolom Wajib Belum Lengkap',
                'msg'   => 'NIM / ID Peserta, Nama Lengkap, dan Instansi / Prodi wajib diisi.',
            ];
        } elseif (!$hp['valid']) {
            $flash = [
                'type'  => 'error',
                'title' => 'Nomor HP Tidak Valid',
                'msg'   => $hp['alasan'],
            ];
        } else {
            $sesiId = getOrCreateDefaultSesi($koneksi, $acaraId);

            if ($sesiId <= 0 || !$adaAbsensi) {
                $flash = [
                    'type'  => 'error',
                    'title' => 'Gagal Menyimpan',
                    'msg'   => 'Sesi absensi belum tersedia di database.',
                ];
            } else {
                $ttdRel = simpanTandaTanganPng($ttdData, $acaraId, $nim);

                $okAbs = simpanAbsensiManual(
                    $koneksi,
                    $acaraId,
                    $sesiId,
                    $petugasId,
                    $kolomAbsensi,
                    $nim,
                    $nama,
                    $prodi,
                    $hp['lokal'],
                    $ttdRel
                );

                if ($okAbs) {
                    $flash = [
                        'type'  => 'success',
                        'title' => 'Kehadiran Manual Tersimpan',
                        'msg'   => $nama . ' (' . $nim . ') berhasil dicatat hadir.',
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

    if ($act === 'hapus_dokumentasi') {
        $activeTab = 'dokumentasi';
        $dokIdDel  = (int) ($_POST['dokumentasi_id'] ?? 0);

        if ($dokIdDel > 0 && $adaDokumentasi) {
            $rows = ambilBaris(
                $koneksi,
                "SELECT file_path FROM dokumentasi WHERE id = ? AND acara_id = ? LIMIT 1",
                'ii',
                [$dokIdDel, $acaraId]
            );
            $oldPath = (string) ($rows[0]['file_path'] ?? '');

            if (stmtJalan($koneksi, "DELETE FROM dokumentasi WHERE id = ? AND acara_id = ?", 'ii', [$dokIdDel, $acaraId])) {
                if ($oldPath !== '' && str_starts_with($oldPath, 'uploads/dokumentasi/')) {
                    $absFile = realpath(__DIR__ . '/../' . $oldPath);
                    $baseDok = realpath(__DIR__ . '/../uploads/dokumentasi');
                    if ($absFile && $baseDok && str_starts_with($absFile, $baseDok) && is_file($absFile)) {
                        @unlink($absFile);
                    }
                }
                $flash = [
                    'type'  => 'success',
                    'title' => 'Foto Dihapus',
                    'msg'   => 'Foto dokumentasi acara berhasil dihapus.',
                ];
            } else {
                $flash = [
                    'type'  => 'error',
                    'title' => 'Gagal Menghapus',
                    'msg'   => 'Foto dokumentasi tidak dapat dihapus.',
                ];
            }
        }
    }

    if ($act === 'upload_dokumentasi') {
        $activeTab = 'dokumentasi';

        $kategori        = trim((string) ($_POST['kategori_dokumentasi'] ?? ''));
        $judulTambahan   = potong((string) ($_POST['judul_dokumentasi'] ?? ''), 80);
        $catatanTambahan = potong((string) ($_POST['catatan_dokumentasi'] ?? ''), 100);

        if (isset($kategoriDokumentasi[$kategori])) {
            $judulDok      = $kategoriDokumentasi[$kategori];
            $catatanDok    = '';
            $kategoriValid = true;
        } elseif ($kategori === 'tambahan' && $judulTambahan !== '') {
            $judulDok      = $judulTambahan;
            $catatanDok    = $catatanTambahan;
            $kategoriValid = true;
        } else {
            $judulDok      = '';
            $catatanDok    = '';
            $kategoriValid = false;
        }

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

        $jmlDipilih = count($validIndices);

        if (!$kategoriValid) {
            $flash = [
                'type'  => 'error',
                'title' => 'Kategori Belum Valid',
                'msg'   => 'Pilih kategori dokumentasi yang tersedia dan isi judul untuk dokumentasi tambahan.',
            ];
        } elseif ($jmlDipilih < 1) {
            $flash = [
                'type'  => 'error',
                'title' => 'Minimal 1 Foto',
                'msg'   => 'Pilih minimal satu foto untuk diunggah.',
            ];
        } elseif ($jmlDipilih > FOTO_MAX_FILES) {
            $flash = [
                'type'  => 'error',
                'title' => 'Maksimal ' . FOTO_MAX_FILES . ' Foto',
                'msg'   => 'Maksimal upload dokumentasi per kali kirim adalah ' . FOTO_MAX_FILES . ' foto.',
            ];
        } elseif ($petugasId <= 0) {
            $flash = [
                'type'  => 'error',
                'title' => 'Akun Pengunggah Tidak Ditemukan',
                'msg'   => 'Tidak dapat menemukan data pengguna aktif untuk kolom uploaded_by.',
            ];
        } elseif (!$adaDokumentasi) {
            $flash = [
                'type'  => 'error',
                'title' => 'Gagal Mengunggah',
                'msg'   => 'Tabel dokumentasi belum tersedia di database.',
            ];
        } else {
            $uploadDir = direktoriUpload('dokumentasi');
            if ($uploadDir === null) {
                $flash = [
                    'type'  => 'error',
                    'title' => 'Gagal Mengunggah',
                    'msg'   => 'Folder penyimpanan dokumentasi tidak dapat dibuat.',
                ];
            } else {
                $allowedMime     = ['image/jpeg', 'image/png', 'image/webp'];
                $berhasilUpload  = 0;
                $gagalPesan      = [];
                $keteranganMeta  = encodeDokumentasiMeta($kategori, $judulDok, $catatanDok);

                foreach ($validIndices as $idxF) {
                    $errCode = (int) ($errs[$idxF] ?? UPLOAD_ERR_NO_FILE);
                    $tmpPath = (string) ($tmps[$idxF] ?? '');
                    $fSize   = (int) ($sizes[$idxF] ?? 0);
                    $orig    = (string) ($names[$idxF] ?? 'foto');

                    if ($errCode !== UPLOAD_ERR_OK || !is_uploaded_file($tmpPath)) {
                        $gagalPesan[] = $orig . ' gagal diunggah.';
                        continue;
                    }
                    if ($fSize <= 0 || $fSize > FOTO_MAX_BYTE) {
                        $gagalPesan[] = $orig . ' melebihi batas 6MB.';
                        continue;
                    }

                    $finfo = finfo_open(FILEINFO_MIME_TYPE);
                    $mime  = $finfo ? (string) finfo_file($finfo, $tmpPath) : '';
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

                    $newFile = 'dok_' . $acaraId . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                    $dest    = $uploadDir . '/' . $newFile;

                    if (!move_uploaded_file($tmpPath, $dest)) {
                        $gagalPesan[] = $orig . ' gagal dipindahkan ke folder penyimpanan.';
                        continue;
                    }
                    @chmod($dest, 0644);

                    $relPath = 'uploads/dokumentasi/' . $newFile;
                    $okDok   = stmtJalan(
                        $koneksi,
                        "INSERT INTO dokumentasi (acara_id, uploaded_by, file_path, keterangan) VALUES (?, ?, ?, ?)",
                        'iiss',
                        [$acaraId, $petugasId, $relPath, $keteranganMeta]
                    );

                    if ($okDok) {
                        $berhasilUpload++;
                    } else {
                        $gagalPesan[] = $orig . ' gagal dicatat ke database.';
                        @unlink($dest);
                    }
                }

                if ($berhasilUpload > 0 && empty($gagalPesan)) {
                    $flash = [
                        'type'  => 'success',
                        'title' => 'Dokumentasi Terunggah',
                        'msg'   => $berhasilUpload . ' foto berhasil ditambahkan ke ' . $judulDok . '.',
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
                        'msg'   => !empty($gagalPesan) ? implode(' ', $gagalPesan) : 'Tidak ada foto yang valid.',
                    ];
                }
            }
        }
    }
}

/* -------------------------------------------------------------------------
 * DAFTAR HADIR (kolom detail absensi + fallback ABS_META + data pendaftaran)
 * ---------------------------------------------------------------------- */

$daftarHadir = [];

if ($acaraId > 0 && $adaAbsensi && $adaSesi) {
    $sel = [
        'ab.id AS absensi_id',
        'ab.sesi_absensi_id',
        'ab.waktu_checkin',
        'ab.metode',
        'ab.status_kehadiran',
    ];

    if (isset($kolomAbsensi['catatan'])) {
        $sel[] = 'ab.catatan';
    }

    if (isset($kolomSesi['nama_sesi'])) {
        $sel[] = 'sa.nama_sesi AS nama_sesi';
    }
    foreach (['nim_nik_input', 'nama_input', 'instansi_input', 'no_hp_input', 'ttd_path'] as $c) {
        if (isset($kolomAbsensi[$c])) {
            $sel[] = 'ab.`' . $c . '`';
        }
    }

    $sel[] = 'p.nim_nik AS p_nim';
    $sel[] = 'p.nama_lengkap AS p_nama';
    $sel[] = 'p.fakultas AS p_fakultas';
    if (isset($kolomPendaftaran['program_studi'])) {
        $sel[] = 'p.program_studi AS p_prodi';
    }
    if (isset($kolomPendaftaran['no_wa'])) {
        $sel[] = 'p.no_wa AS p_wa';
    }

    $sel[] = 'u.nim_nik AS u_nim';
    $sel[] = 'u.name AS u_nama';
    $sel[] = 'u.fakultas AS u_fakultas';
    if (isset($kolomUsers['program_studi'])) {
        $sel[] = 'u.program_studi AS u_prodi';
    }
    if (isset($kolomUsers['no_wa'])) {
        $sel[] = 'u.no_wa AS u_wa';
    }

    $sqlDh = "SELECT " . implode(",\n           ", $sel) . "
             FROM absensi ab
             INNER JOIN sesi_absensi sa ON sa.id = ab.sesi_absensi_id
             LEFT JOIN pendaftaran p ON p.id = ab.pendaftaran_id AND p.acara_id = sa.acara_id
             LEFT JOIN users u ON u.id = p.user_id
             WHERE sa.acara_id = ?
             ORDER BY ab.waktu_checkin DESC, ab.id DESC";

    $rowsDh = ambilBaris($koneksi, $sqlDh, 'i', [$acaraId]);

    foreach ($rowsDh as $rowDh) {
        $meta = unpackCatatanAbsensi($rowDh['catatan'] ?? '');

        // Instansi fallback dari data pendaftaran/pengguna
        $prodiDb = trim((string) ($rowDh['p_prodi'] ?? $rowDh['u_prodi'] ?? ''));
        $fakDb   = trim((string) ($rowDh['p_fakultas'] ?? $rowDh['u_fakultas'] ?? ''));
        $instansiFallback = '';
        if ($prodiDb !== '' && $fakDb !== '') {
            $instansiFallback = $prodiDb . ' (' . $fakDb . ')';
        } elseif ($prodiDb !== '') {
            $instansiFallback = $prodiDb;
        } elseif ($fakDb !== '') {
            $instansiFallback = $fakDb;
        }

        $nimTampil = '';
        foreach ([$rowDh['nim_nik_input'] ?? '', $meta['nim_id'], $rowDh['p_nim'] ?? '', $rowDh['u_nim'] ?? ''] as $kandidat) {
            if (trim((string) $kandidat) !== '') {
                $nimTampil = trim((string) $kandidat);
                break;
            }
        }
        if ($nimTampil === '') {
            $nimTampil = '-';
        }

        $namaTampil = '';
        foreach ([$rowDh['nama_input'] ?? '', $meta['nama_peserta'], $rowDh['p_nama'] ?? '', $rowDh['u_nama'] ?? ''] as $kandidat) {
            if (trim((string) $kandidat) !== '') {
                $namaTampil = trim((string) $kandidat);
                break;
            }
        }
        if ($namaTampil === '') {
            $namaTampil = 'Peserta Hadir';
        }

        $instansiTampil = '';
        foreach ([$rowDh['instansi_input'] ?? '', $meta['instansi_prodi'], $instansiFallback] as $kandidat) {
            if (trim((string) $kandidat) !== '') {
                $instansiTampil = trim((string) $kandidat);
                break;
            }
        }
        if ($instansiTampil === '') {
            $instansiTampil = '-';
        }

        $hpTersimpan = '';
        foreach ([$rowDh['no_hp_input'] ?? '', $meta['no_hp'], $rowDh['p_wa'] ?? '', $rowDh['u_wa'] ?? ''] as $kandidat) {
            if (trim((string) $kandidat) !== '') {
                $hpTersimpan = trim((string) $kandidat);
                break;
            }
        }
        $hpNormal   = normalisasiNoHp($hpTersimpan);
        $hpTampil   = $hpNormal['valid'] ? $hpNormal['lokal'] : ($hpTersimpan !== '' ? $hpTersimpan : '-');
        $hpWaUrl    = $hpNormal['valid']
            ? nomorWaTautan($hpNormal['lokal'], 'Halo ' . $namaTampil . ', kami panitia ' . $judulAcaraStr . '. Mohon konfirmasi kehadiran Anda. Terima kasih.')
            : '';

        $ttdRel = '';
        foreach ([$rowDh['ttd_path'] ?? '', $meta['ttd']] as $kandidat) {
            if (trim((string) $kandidat) !== '') {
                $ttdRel = trim((string) $kandidat);
                break;
            }
        }
        $ttdUrl = '';
        if ($ttdRel !== '' && str_starts_with($ttdRel, 'uploads/ttd/')) {
            $ttdUrl = baseUrl($ttdRel);
        }

        $daftarHadir[] = [
            'absensi_id'       => (int) $rowDh['absensi_id'],
            'sesi_id'          => (int) ($rowDh['sesi_absensi_id'] ?? 0),
            'waktu_checkin'    => $rowDh['waktu_checkin'],
            'waktu_tampil'     => formatTanggal($rowDh['waktu_checkin'] ?? null),
            'metode'           => (string) ($rowDh['metode'] ?? ''),
            'metode_label'     => labelMetode((string) ($rowDh['metode'] ?? '')),
            'status_kehadiran' => (string) ($rowDh['status_kehadiran'] ?? ''),
            'status_label'     => labelStatusKehadiran((string) ($rowDh['status_kehadiran'] ?? '')),
            'sesi'             => (string) ($rowDh['nama_sesi'] ?? ''),
            'nim_id'           => $nimTampil,
            'nama_peserta'     => $namaTampil,
            'instansi_prodi'   => $instansiTampil,
            'no_hp_tampil'     => $hpTampil,
            'no_hp_wa'         => $hpWaUrl,
            'ttd_path'         => $ttdRel,
            'ttd_url'          => $ttdUrl,
        ];
    }
}

/* -------------------------------------------------------------------------
 * DOKUMENTASI
 * ---------------------------------------------------------------------- */

$dokumentasiList       = [];
$dokumentasiByKategori = array_fill_keys(array_keys($kategoriDokumentasi), []);
$dokumentasiTambahan   = [];

if ($acaraId > 0 && $adaDokumentasi) {
    $rowsDok = ambilBaris(
        $koneksi,
        "SELECT d.id, d.file_path, d.keterangan, d.uploaded_at, u.name AS nama_pengunggah
         FROM dokumentasi d
         LEFT JOIN users u ON u.id = d.uploaded_by
         WHERE d.acara_id = ?
         ORDER BY d.id DESC",
        'i',
        [$acaraId]
    );

    foreach ($rowsDok as $rowDk) {
        $metaDok = parseDokumentasiMeta($rowDk['keterangan'] ?? '');
        $rowDk['meta']    = $metaDok;
        $rowDk['url']     = baseUrl((string) $rowDk['file_path']);
        $dokumentasiList[] = $rowDk;

        if (isset($dokumentasiByKategori[$metaDok['key']])) {
            $dokumentasiByKategori[$metaDok['key']][] = $rowDk;
        } else {
            $dokumentasiTambahan[] = $rowDk;
        }
    }
}

/* -------------------------------------------------------------------------
 * RINGKASAN UNTUK LAPORAN ACARA
 * ---------------------------------------------------------------------- */

$totalHadirAcara = count($daftarHadir);
$totalDokAcara   = count($dokumentasiList);

$rekapStatus = ['hadir' => 0, 'izin' => 0, 'koreksi' => 0];
$rekapMetode = ['qr_code' => 0, 'barcode_ktm' => 0, 'manual' => 0];

foreach ($daftarHadir as $dh) {
    $st = $dh['status_kehadiran'];
    if (isset($rekapStatus[$st])) {
        $rekapStatus[$st]++;
    }
    $mt = $dh['metode'];
    if (isset($rekapMetode[$mt])) {
        $rekapMetode[$mt]++;
    }
}

$totalPendaftar = 0;
if ($acaraId > 0 && $adaPendaftaran) {
    $sqlPendaftar = isset($kolomPendaftaran['status_pendaftaran'])
        ? "SELECT COUNT(*) AS total FROM pendaftaran WHERE acara_id = ? AND status_pendaftaran <> 'dibatalkan'"
        : "SELECT COUNT(*) AS total FROM pendaftaran WHERE acara_id = ?";
    $rowsP = ambilBaris($koneksi, $sqlPendaftar, 'i', [$acaraId]);
    $totalPendaftar = (int) ($rowsP[0]['total'] ?? 0);
}

$totalSesi = 0;
if ($acaraId > 0 && $adaSesi) {
    $rowsS = ambilBaris($koneksi, "SELECT COUNT(*) AS total FROM sesi_absensi WHERE acara_id = ?", 'i', [$acaraId]);
    $totalSesi = (int) ($rowsS[0]['total'] ?? 0);
}

/* Rekap kehadiran per sesi absensi (dipakai pada laporan cetak & Excel) */
$rekapSesi = [];
if ($acaraId > 0 && $adaSesi) {
    $selSesi = ['sa.id', 'sa.nama_sesi'];
    if (isset($kolomSesi['waktu_buka'])) {
        $selSesi[] = 'sa.waktu_buka';
    }
    if (isset($kolomSesi['waktu_tutup'])) {
        $selSesi[] = 'sa.waktu_tutup';
    }
    if (isset($kolomSesi['is_open'])) {
        $selSesi[] = 'sa.is_open';
    }

    $rowsSesi = ambilBaris(
        $koneksi,
        "SELECT " . implode(', ', $selSesi) . " FROM sesi_absensi sa WHERE sa.acara_id = ? ORDER BY sa.id ASC",
        'i',
        [$acaraId]
    );

    $hitungSesi = [];
    foreach ($daftarHadir as $dhSesi) {
        $sid = (int) ($dhSesi['sesi_id'] ?? 0);
        if ($sid > 0) {
            $hitungSesi[$sid] = ($hitungSesi[$sid] ?? 0) + 1;
        }
    }

    foreach ($rowsSesi as $rowSesi) {
        $sid   = (int) ($rowSesi['id'] ?? 0);
        $buka  = !empty($rowSesi['waktu_buka']) ? formatTanggal($rowSesi['waktu_buka']) : '-';
        $tutup = !empty($rowSesi['waktu_tutup']) ? formatTanggal($rowSesi['waktu_tutup']) : '-';

        $rekapSesi[] = [
            'nama'   => (string) ($rowSesi['nama_sesi'] ?? ('Sesi #' . $sid)),
            'waktu'  => $buka . ' s.d. ' . $tutup,
            'status' => !empty($rowSesi['is_open']) ? 'Dibuka' : 'Ditutup',
            'jumlah' => (int) ($hitungSesi[$sid] ?? 0),
        ];
    }
}

$kuotaAcara = (int) ($acara['kuota'] ?? 0);
$persentase = '-';
if ($kuotaAcara > 0) {
    $persentase = number_format(($totalHadirAcara / $kuotaAcara) * 100, 1, ',', '.') . '% dari kuota';
} elseif ($totalPendaftar > 0) {
    $persentase = number_format(($totalHadirAcara / $totalPendaftar) * 100, 1, ',', '.') . '% dari pendaftar';
}

$namaPetugas = 'Admin';
if ($petugasId > 0 && tableExistsRuang($koneksi, 'users')) {
    $rowsU = ambilBaris($koneksi, "SELECT name FROM users WHERE id = ? LIMIT 1", 'i', [$petugasId]);
    if (!empty($rowsU[0]['name'])) {
        $namaPetugas = (string) $rowsU[0]['name'];
    }
}

$qrInit = buildRotatingQrPayload($koneksi, $acaraId);

/* Susun data laporan untuk cetak PDF & Excel */
$laporanHadir = [];
foreach ($daftarHadir as $i => $dh) {
    $laporanHadir[] = [
        'no'       => $i + 1,
        'nim'      => $dh['nim_id'],
        'nama'     => $dh['nama_peserta'],
        'instansi' => $dh['instansi_prodi'],
        'hp'       => $dh['no_hp_tampil'],
        'metode'   => $dh['metode_label'],
        'status'   => $dh['status_label'],
        'sesi'     => $dh['sesi'] !== '' ? $dh['sesi'] : '-',
        'waktu'    => $dh['waktu_tampil'],
        'ttd'      => $dh['ttd_url'],
    ];
}

$dokRingkasan = [];
foreach ($kategoriDokumentasi as $keyDok => $judulDok) {
    $dokRingkasan[] = [
        'kategori' => $judulDok,
        'jumlah'   => count($dokumentasiByKategori[$keyDok] ?? []),
    ];
}

$grupTambahanCetak = [];
foreach ($dokumentasiTambahan as $dokTambahan) {
    $t = $dokTambahan['meta']['title'] ?? 'Dokumentasi Tambahan';
    $grupTambahanCetak[$t] = ($grupTambahanCetak[$t] ?? 0) + 1;
}
foreach ($grupTambahanCetak as $t => $jml) {
    $dokRingkasan[] = ['kategori' => $t, 'jumlah' => $jml];
}

$dokFotoCetak = [];
foreach ($dokumentasiList as $dok) {
    $dokFotoCetak[] = [
        'url'        => (string) $dok['url'],
        'judul'      => (string) ($dok['meta']['title'] ?? 'Dokumentasi Acara'),
        'kategori'   => (string) ($dok['meta']['title'] ?? 'Dokumentasi Acara'),
        'keterangan' => (string) ($dok['meta']['notes'] ?? ''),
        'waktu'      => !empty($dok['uploaded_at']) ? formatTanggal($dok['uploaded_at']) : '-',
        'pengunggah' => (string) ($dok['nama_pengunggah'] ?? '-'),
    ];
}

$laporan = [
    'acara' => [
        'ada'            => $acara !== null,
        'kode'           => $kodeAcaraBadge,
        'judul'          => $judulAcaraStr,
        'deskripsi'      => $deskripsiAcaraStr,
        'kategori'       => $kategoriAcaraStr,
        'penyelenggara'  => $penyelenggaraAcaraStr,
        'fakultas'       => $fakultasAcaraStr,
        'program_studi'  => $prodiAcaraStr,
        'lokasi'         => $lokasiAcaraStr,
        'mulai'          => $mulaiTampil,
        'selesai'        => $selesaiTampil,
        'durasi'         => $durasiStr,
        'status'         => $statusAcaraLabel . ' • ' . ($absensiTerbuka ? 'Absensi Dibuka' : 'Absensi Ditutup'),
        'kuota'          => $kuotaAcara,
    ],
    'ringkasan' => [
        'total_hadir'       => $totalHadirAcara,
        'status'            => [
            ['label' => 'Hadir', 'jumlah' => $rekapStatus['hadir']],
            ['label' => 'Izin', 'jumlah' => $rekapStatus['izin']],
            ['label' => 'Koreksi', 'jumlah' => $rekapStatus['koreksi']],
        ],
        'metode'            => [
            ['label' => 'QR Code', 'jumlah' => $rekapMetode['qr_code']],
            ['label' => 'Barcode KTM', 'jumlah' => $rekapMetode['barcode_ktm']],
            ['label' => 'Manual', 'jumlah' => $rekapMetode['manual']],
        ],
        'total_pendaftar'   => $totalPendaftar,
        'total_sesi'        => $totalSesi,
        'total_dokumentasi' => $totalDokAcara,
        'persentase'        => $persentase,
    ],
    'rekap_sesi'  => $rekapSesi,
    'hadir'       => $laporanHadir,
    'dokumentasi' => [
        'ringkasan' => $dokRingkasan,
        'foto'      => $dokFotoCetak,
    ],
    'meta' => [
        'kode'      => $kodeAcaraBadge,
        'judul'     => $judulAcaraStr,
        'tanggal'   => $tanggalAcaraStr,
        'lokasi'    => $lokasiAcaraStr,
        'fakultas'  => $fakultasSingkat,
        'petugas'   => $namaPetugas,
    ],
];

require_once __DIR__ . '/../header.php';
?>
<style>
@keyframes ruangFade {
    from { opacity: 0; transform: translateY(8px); }
    to { opacity: 1; transform: translateY(0); }
}
@keyframes pulseDot {
    0%, 100% { transform: scale(1); opacity: .9; }
    50% { transform: scale(1.25); opacity: .5; }
}
.anim-ruang-panel { animation: ruangFade .32s ease both; }
.anim-dot-live { animation: pulseDot 1.8s ease-in-out infinite; }
.soft-top-strip { background: linear-gradient(110deg, #ecfdf5 0%, #f0fdfa 55%, #f7fee7 100%); }
.ruang-tab-btn { position: relative; transition: all .2s ease; }
#qrCodeAsliBox img, #qrCodeAsliBox canvas { display: block; width: 164px; height: 164px; margin: auto; }
#wadahCetakKhusus { display: none; }
</style>

<style id="gayaLaporanCetak" media="print">
@page { size: A4 landscape; margin: 12mm 11mm 16mm 11mm; }

/* Hanya wadah cetak yang ikut dicetak */
body.sedang-mencetak-daftar > *:not(#wadahCetakKhusus) { display: none !important; }
body.sedang-mencetak-daftar {
    margin: 0 !important;
    padding: 0 !important;
    background: #ffffff !important;
    -webkit-print-color-adjust: exact !important;
    print-color-adjust: exact !important;
}

#wadahCetakKhusus {
    display: block !important;
    width: 100% !important;
    background: #ffffff !important;
    color: #0f172a !important;
    font-family: "Segoe UI", "Helvetica Neue", Arial, sans-serif !important;
    font-size: 9pt !important;
    line-height: 1.5 !important;
    text-align: left !important;
    letter-spacing: 0 !important;
}
#wadahCetakKhusus * { box-sizing: border-box !important; }

/* ================= KOP LAPORAN ================= */
.cetak-kop { break-inside: avoid; page-break-inside: avoid; margin-bottom: 15px; }

.cetak-kop-pita {
    height: 3.4mm;
    border-radius: 2mm 2mm 0 0;
    background: linear-gradient(96deg, #065f46 0%, #047857 38%, #0f766e 68%, #4d7c0f 100%) !important;
}

.cetak-kop-kisi { width: 100%; border-collapse: collapse; table-layout: fixed; }
.cetak-kop-kisi td { border: 0; vertical-align: middle; padding: 10px 0 0 0; }

.cetak-kop-teks { width: 68%; padding-right: 14px !important; }
.cetak-brand {
    font-size: 7pt;
    font-weight: 700;
    letter-spacing: .2em;
    text-transform: uppercase;
    color: #047857;
}
.cetak-judul {
    font-size: 15.5pt;
    font-weight: 800;
    color: #0f172a;
    line-height: 1.2;
    margin: 3px 0 0 0;
}
.cetak-chip-baris { margin-top: 7px; }
.cetak-chip {
    display: inline-block;
    margin: 0 4px 3px 0;
    padding: 2.6px 8px;
    border: 1px solid #cde5d9;
    border-radius: 999px;
    background: #f2faf6 !important;
    color: #065f46 !important;
    font-size: 7pt;
    font-weight: 700;
    white-space: nowrap;
}

.cetak-kop-kanan { width: 32%; text-align: right; line-height: 1.4; }
.cetak-kop-kanan .blok { margin-bottom: 6px; }
.cetak-kop-kanan .blok:last-child { margin-bottom: 0; }
.cetak-kop-kanan .k {
    display: block;
    font-size: 6.2pt;
    font-weight: 700;
    letter-spacing: .1em;
    text-transform: uppercase;
    color: #9aa8a4;
}
.cetak-kop-kanan .v { display: block; font-size: 8.2pt; font-weight: 700; color: #0f172a; }

.cetak-kop-garis { height: 1px; background: #dbe7e1 !important; margin-top: 11px; }

/* ================= JUDUL SEKSI ================= */
.cetak-seksi { margin-top: 14px; }
.cetak-seksi-pertama { margin-top: 0; }
.cetak-seksi-judul {
    margin: 0 0 8px 0;
    padding-bottom: 5px;
    border-bottom: 1px solid #dbe7e1;
    break-after: avoid;
    page-break-after: avoid;
}
.cetak-nomor {
    display: inline-block;
    width: 15px;
    height: 15px;
    line-height: 15px;
    text-align: center;
    border-radius: 4px;
    background: #e8f5ee !important;
    color: #065f46 !important;
    font-size: 7.4pt;
    font-weight: 800;
    margin-right: 7px;
}
.cetak-seksi-teks {
    font-size: 8.8pt;
    font-weight: 800;
    color: #0f172a;
    letter-spacing: .07em;
    text-transform: uppercase;
}

/* ================= KOTAK SOROTAN ================= */
.cetak-sorot {
    border-left: 3px solid #047857;
    border-radius: 0 8px 8px 0;
    background: #f5fbf8 !important;
    padding: 9px 12px;
    font-size: 8.6pt;
    line-height: 1.62;
    color: #1f2937;
    text-align: justify;
    break-inside: avoid;
    page-break-inside: avoid;
}

/* ================= GRID INFORMASI (KARTU KUNCI-NILAI) ================= */
.cetak-kv {
    width: 100%;
    border-collapse: separate;
    border-spacing: 5px;
    table-layout: fixed;
}
.cetak-kv tr { break-inside: avoid; page-break-inside: avoid; }
.cetak-kv td {
    border: 1px solid #e3ece7;
    border-radius: 7px;
    background: #fbfdfc !important;
    padding: 6px 8px;
    vertical-align: top;
    width: 25%;
}
.cetak-kv td.kosong { border: 0 !important; background: transparent !important; }
.cetak-kv .k {
    display: block;
    font-size: 6.2pt;
    font-weight: 700;
    letter-spacing: .1em;
    text-transform: uppercase;
    color: #93a29e;
}
.cetak-kv .v {
    display: block;
    margin-top: 2px;
    font-size: 8.2pt;
    font-weight: 700;
    color: #0f172a;
    line-height: 1.34;
}

/* ================= STRIP ANGKA (KPI) ================= */
.cetak-kpi {
    width: 100%;
    border-collapse: separate;
    border-spacing: 5px 0;
    table-layout: fixed;
    margin-bottom: 6px;
    break-inside: avoid;
    page-break-inside: avoid;
}
.cetak-kpi td {
    border: 1px solid #e3ece7;
    border-top: 2px solid #047857;
    border-radius: 7px;
    background: #ffffff !important;
    padding: 8px 4px 7px 4px;
    text-align: center;
    vertical-align: middle;
}
.cetak-kpi .angka {
    display: block;
    font-size: 13.5pt;
    font-weight: 800;
    color: #065f46;
    line-height: 1.1;
}
.cetak-kpi .ket {
    display: block;
    margin-top: 3px;
    font-size: 6.3pt;
    font-weight: 700;
    letter-spacing: .07em;
    text-transform: uppercase;
    color: #82918d;
    line-height: 1.28;
}
.cetak-kpi-sekunder td { border-top-color: #c3d6cd; }
.cetak-kpi-sekunder .angka { color: #334155; }

/* ================= TABEL ================= */
.cetak-tabel { width: 100%; border-collapse: collapse; font-size: 8pt; line-height: 1.42; table-layout: fixed; }
.cetak-tabel thead { display: table-header-group; }
.cetak-tabel tr { break-inside: avoid; page-break-inside: avoid; }
.cetak-tabel th {
    background: #eef8f2 !important;
    color: #065f46 !important;
    font-size: 6.8pt;
    font-weight: 800;
    letter-spacing: .08em;
    text-transform: uppercase;
    padding: 6px 7px;
    border: 1px solid #d5e6dd;
    text-align: left;
}
.cetak-tabel td {
    padding: 5px 7px;
    border: 1px solid #e6eef0;
    color: #1f2937;
    vertical-align: middle;
    word-break: break-word;
    overflow-wrap: anywhere;
}
.cetak-tabel tbody tr:nth-child(even) td { background: #fafcfb !important; }
.cetak-center { text-align: center !important; }
.cetak-nowrap { white-space: nowrap; }

/* Daftar hadir: 10 kolom pada A4 landscape */
.cetak-tabel-hadir { font-size: 7.3pt !important; line-height: 1.36 !important; table-layout: fixed; }
.cetak-tabel-hadir th { font-size: 6.3pt !important; padding: 5px 5px !important; }
.cetak-tabel-hadir td { padding: 4px 5px !important; }
.cetak-tabel-hadir tbody td:nth-child(2),
.cetak-tabel-hadir tbody td:nth-child(5),
.cetak-tabel-hadir tbody td:nth-child(9) { font-variant-numeric: tabular-nums; }

.cetak-ttd-img {
    display: block !important;
    height: 22px !important;
    width: auto !important;
    max-width: 74px !important;
    margin: 0 auto !important;
    object-fit: contain !important;
    visibility: visible !important;
    opacity: 1 !important;
}
.cetak-kosong { color: #a6b3af; }

/* ================= GALERI FOTO ================= */
.cetak-dok-grup { margin-top: 11px; }
.cetak-dok-grup-judul {
    margin: 0 0 7px 0;
    padding-bottom: 4px;
    border-bottom: 1px dotted #c7d8d0;
    font-size: 8pt;
    font-weight: 800;
    color: #334155;
    break-after: avoid;
    page-break-after: avoid;
}
.cetak-jumlah {
    display: inline-block;
    margin-left: 7px;
    padding: 1.6px 7px;
    border-radius: 999px;
    background: #e8f5ee !important;
    color: #065f46 !important;
    font-size: 6.5pt;
    font-weight: 800;
    letter-spacing: .04em;
}
.cetak-foto-tabel {
    width: 100%;
    border-collapse: separate;
    border-spacing: 7px 8px;
    table-layout: fixed;
}
.cetak-foto-tabel tr { break-inside: avoid; page-break-inside: avoid; }
.cetak-foto-tabel td {
    border: 1px solid #e3ece7;
    border-radius: 8px;
    background: #ffffff !important;
    padding: 6px;
    vertical-align: top;
}
.cetak-foto-tabel td.kosong { border: 0 !important; background: transparent !important; }
.cetak-foto-kotak {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 40mm;
    background: #f7faf9 !important;
    border: 1px solid #eef3f1;
    border-radius: 5px;
    overflow: hidden;
}
.cetak-foto-kotak img {
    display: block !important;
    max-width: 100% !important;
    max-height: 38mm !important;
    width: auto !important;
    height: auto !important;
    object-fit: contain !important;
    visibility: visible !important;
    opacity: 1 !important;
}
.cetak-foto-cap {
    margin-top: 5px;
    font-size: 6.6pt;
    color: #82918d;
    line-height: 1.35;
}
.cetak-foto-cap strong { color: #334155; font-weight: 700; }
.cetak-foto-ket {
    display: block;
    margin-top: 3px;
    font-size: 7pt;
    font-style: italic;
    color: #475569;
    line-height: 1.38;
}

/* ================= CATATAN ================= */
.cetak-catatan { font-size: 8.4pt; color: #334155; line-height: 1.58; margin: 6px 0 0 0; }
.cetak-catatan-blok {
    margin-top: 8px;
    padding: 8px 11px;
    border: 1px solid #e6eef0;
    border-radius: 8px;
    background: #ffffff !important;
    break-inside: avoid;
    page-break-inside: avoid;
}
.cetak-catatan-blok .judul {
    display: block;
    font-size: 6.3pt;
    font-weight: 800;
    letter-spacing: .1em;
    text-transform: uppercase;
    color: #93a29e;
    margin-bottom: 3px;
}
.cetak-catatan-blok p { margin: 0; font-size: 8.3pt; color: #334155; line-height: 1.58; }
.cetak-kosong-teks { font-size: 8.4pt; color: #a6b3af; font-style: italic; margin: 8px 0; }

/* ================= PENUTUP & TANDA TANGAN ================= */
.cetak-tutup {
    margin-top: 18px;
    break-inside: avoid;
    page-break-inside: avoid;
}
.cetak-tutup-kisi { width: 100%; border-collapse: collapse; table-layout: fixed; }
.cetak-tutup-kisi td { width: 50%; vertical-align: top; border: 0; padding: 0 10px; text-align: center; }
.cetak-tutup-judul {
    font-size: 6.6pt;
    font-weight: 800;
    letter-spacing: .1em;
    text-transform: uppercase;
    color: #93a29e;
}
.cetak-ttd-ruang { height: 16mm; }
.cetak-tutup-nama {
    border-top: 1px solid #9aa8a4;
    padding-top: 4px;
    font-size: 8.2pt;
    font-weight: 700;
    color: #0f172a;
}
.cetak-tutup-nilai { font-size: 8pt; color: #475569; line-height: 1.7; }
.cetak-tutup-nilai strong { color: #0f172a; }

/* ================= KAKI HLM TETAP (BERULANG) ================= */
/* ================= KAKI LAPORAN (DI AKHIR DOKUMEN) ================= */
.cetak-kaki {
    margin-top: 14px;
    padding-top: 5px;
    border-top: 1px solid #dbe7e1;
    font-size: 6.6pt;
    letter-spacing: .05em;
    color: #9aa8a4;
    break-inside: avoid;
    page-break-inside: avoid;
}
.cetak-kaki .kanan { float: right; color: #065f46; font-weight: 700; }

.cetak-footer {
    margin-top: 16px;
    padding-top: 6px;
    border-top: 1px solid #cbd5e1;
    font-size: 7.6pt;
    color: #64748b;
    display: flex;
    justify-content: space-between;
    gap: 12px;
    break-inside: avoid;
    page-break-inside: avoid;
}
</style>

<style>
@media (prefers-reduced-motion: reduce) {
    .anim-ruang-panel, .anim-dot-live, .ruang-tab-btn { animation: none !important; transition: none !important; }
}

/* ===== DOKUMENTASI: CARD PUTIH, AKSEN MINT, COMPACT ===== */
#panel-dokumentasi { background: transparent !important; }
#panel-dokumentasi > div > .bg-white {
    background: #ffffff !important;
    border: 1px solid #e2e8f0 !important;
    border-radius: 16px !important;
    box-shadow: 0 3px 12px rgba(15, 23, 42, .035);
}
#panel-dokumentasi > div > .bg-white:first-child > .grid { gap: 14px !important; align-items: start !important; }
#panel-dokumentasi section {
    background: #ffffff !important;
    border: 1px solid #e2e8f0 !important;
    border-radius: 14px !important;
    overflow: hidden;
    height: fit-content !important;
    min-height: 0 !important;
    box-shadow: 0 2px 8px rgba(15, 23, 42, .035);
    transition: border-color .2s ease, box-shadow .2s ease;
}
#panel-dokumentasi section:hover { border-color: #a7d9bd !important; box-shadow: 0 5px 14px rgba(0, 80, 50, .07); }
#panel-dokumentasi section > div:first-child {
    background: #f8fcf9 !important;
    border-bottom: 1px solid #edf2ee !important;
    padding: 12px 14px !important;
}
#panel-dokumentasi section span.w-9 {
    width: 34px !important; height: 34px !important; min-width: 34px !important;
    border-radius: 10px !important; background: #e3f3e9 !important; color: #26734d !important;
}
#panel-dokumentasi section h4 { font-size: 13px !important; line-height: 1.4 !important; color: #263b30 !important; }
#panel-dokumentasi section p { line-height: 1.45 !important; }
#panel-dokumentasi section > div:first-child > div:last-child { margin-top: 7px !important; }
#panel-dokumentasi section > div:nth-child(2) {
    background: #ffffff !important; padding: 13px 14px !important; flex: initial !important;
}
#panel-dokumentasi section form { gap: 9px !important; }
#panel-dokumentasi section input:not([type="file"]), #panel-dokumentasi section textarea {
    border: 1px solid #dce5df !important; border-radius: 9px !important;
    background: #ffffff !important; font-size: 12px !important;
}
#panel-dokumentasi section input:focus, #panel-dokumentasi section textarea:focus {
    border-color: #72b991 !important; outline: none !important;
    box-shadow: 0 0 0 3px rgba(72, 155, 105, .10) !important;
}
#panel-dokumentasi section button[type="button"] {
    padding: 8px 12px !important; border: 1px solid #c8e5d2 !important; border-radius: 9px !important;
    background: #f2faf5 !important; color: #26734d !important; font-size: 11px !important; font-weight: 600 !important;
}
#panel-dokumentasi section button[type="button"]:hover { background: #e5f4ea !important; }
#panel-dokumentasi section button[type="submit"] {
    padding: 9px 13px !important; border-radius: 9px !important; background: #287b50 !important;
    color: #ffffff !important; font-size: 11px !important; font-weight: 600 !important; transition: background .2s ease;
}
#panel-dokumentasi section button[type="submit"]:hover { background: #206640 !important; }
#panel-dokumentasi section .bg-emerald-100 { background: #e5f4ea !important; color: #26734d !important; }
#panel-dokumentasi section .bg-slate-50 {
    padding: 12px 8px !important; margin-top: 10px !important; border: 1px dashed #dce5df !important;
    border-radius: 10px !important; background: #fafcfb !important; font-size: 10px !important;
}
#panel-dokumentasi section .mt-4 { margin-top: 12px !important; }
#panel-dokumentasi > div > .bg-white:last-child {
    padding: 16px !important; background: #ffffff !important;
    border: 1px solid #e2e8f0 !important; border-radius: 14px !important;
}
@media (max-width: 640px) {
    #panel-dokumentasi > div > .bg-white:first-child { padding: 12px !important; }
    #panel-dokumentasi > div > .bg-white:first-child > .grid { gap: 11px !important; }
    #panel-dokumentasi section > div:first-child,
    #panel-dokumentasi section > div:nth-child(2) { padding: 11px 12px !important; }
}
</style>
<div class="flex items-center justify-between gap-2 mb-3">
    <a href="scan_absensi.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-white hover:bg-emerald-50 text-slate-700 border border-slate-200 text-xs font-bold">
        ← Daftar Acara
    </a>
    <span class="px-2.5 py-1 rounded-lg bg-emerald-50 text-emerald-800 border border-emerald-200 text-xs font-mono font-bold">
        <?= esc($kodeAcaraBadge) ?>
    </span>
</div>

<?php if ($flash): ?>
    <?php
    $isOk   = ($flash['type'] === 'success');
    $boxCls = $isOk ? 'bg-emerald-50 border-emerald-200 text-emerald-950' : 'bg-rose-50 border-rose-200 text-rose-900';
    $tagCls = $isOk ? 'bg-emerald-700' : 'bg-rose-700';
    ?>
    <div class="rounded-xl border px-4 py-3 mb-4 flex flex-wrap items-center gap-2 <?= $boxCls ?>">
        <span class="px-2 py-1 rounded-full text-[10px] font-bold text-white <?= $tagCls ?>">
            <?= esc($flash['title']) ?>
        </span>
        <p class="text-xs font-medium"><?= esc($flash['msg']) ?></p>
    </div>
<?php endif; ?>

<div class="soft-top-strip rounded-2xl border border-emerald-200 p-5 sm:p-6 mb-4 shadow-2xs">
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
            <?php if ($absensiTerbuka): ?>
                <div class="inline-flex items-center gap-2 px-2.5 py-1 rounded-full bg-white border border-emerald-200 text-[11px] font-bold text-emerald-800">
                    <span class="anim-dot-live w-2 h-2 rounded-full bg-emerald-600"></span>
                    Ruang Absensi • Absensi Dibuka
                </div>
            <?php else: ?>
                <div class="inline-flex items-center gap-2 px-2.5 py-1 rounded-full bg-amber-50 border border-amber-300 text-[11px] font-bold text-amber-900">
                    <span class="w-2 h-2 rounded-full bg-amber-500"></span>
                    Absensi Ditutup • <?= esc($absensiStatus['label']) ?>
                </div>
            <?php endif; ?>
            <h2 class="text-xl sm:text-2xl font-extrabold text-slate-900 mt-2">
                <?= esc($judulAcaraStr) ?>
            </h2>
            <p class="text-xs sm:text-sm text-slate-600 mt-1">
                Tanggal: <strong><?= esc($tanggalAcaraStr) ?></strong>
                <span class="mx-1">•</span>
                Lokasi: <strong><?= esc($lokasiAcaraStr) ?></strong>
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
                <div id="menuPrintDownload" class="hidden absolute right-0 mt-2 w-64 rounded-xl bg-white border border-slate-200 shadow-lg py-1 z-30">
                    <button type="button" onclick="pilihAksiExport('pdf')" class="w-full text-left px-4 py-2.5 text-xs font-semibold hover:bg-emerald-50">
                        Cetak Laporan Acara (PDF)
                    </button>
                    <button type="button" onclick="pilihAksiExport('excel')" class="w-full text-left px-4 py-2.5 text-xs font-semibold hover:bg-emerald-50">
                        Simpan Laporan Acara (Excel .XLS)
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if (!$absensiTerbuka): ?>
    <div class="rounded-2xl border border-amber-300 bg-amber-50 px-4 py-3.5 mb-4 flex items-start gap-3">
        <span class="shrink-0 w-7 h-7 rounded-full bg-amber-500 text-white font-extrabold text-sm flex items-center justify-center">!</span>
        <div class="min-w-0">
            <div class="text-sm font-extrabold text-amber-900"><?= esc($absensiStatus['judul']) ?></div>
            <p class="text-xs text-amber-800 mt-1 leading-relaxed"><?= esc($absensiStatus['pesan']) ?></p>
            <p class="text-[11px] text-amber-700 mt-1.5">
                Tab QR Acara dan Absensi Manual dinonaktifkan. Data kehadiran yang sudah tercatat tetap dapat dilihat, dicetak, dan diunduh dari tab Daftar Hadir.
            </p>
        </div>
    </div>
<?php endif; ?>

<div class="bg-white rounded-2xl border border-slate-200 px-4 shadow-2xs mb-4">
    <div class="flex items-center gap-6 overflow-x-auto text-xs">
        <?php
        $tabs = [
            'scan'        => 'QR Acara (5 Detik)',
            'manual'      => 'Absensi Manual',
            'daftar'      => 'Daftar Hadir (' . $totalHadirAcara . ')',
            'dokumentasi' => 'Dokumentasi (' . $totalDokAcara . ')',
        ];
        foreach ($tabs as $keyTab => $labelTab):
        ?>
            <button type="button" data-tab="<?= $keyTab ?>" onclick="gantiTabRuang('<?= $keyTab ?>')"
                class="ruang-tab-btn py-3 font-bold whitespace-nowrap border-b-2 <?= $activeTab === $keyTab ? 'border-emerald-700 text-emerald-800' : 'border-transparent text-slate-600' ?>">
                <?= esc($labelTab) ?>
            </button>
        <?php endforeach; ?>
    </div>
</div>

<!-- TAB QR -->
<div id="panel-scan" class="ruang-panel anim-ruang-panel <?= $activeTab === 'scan' ? '' : 'hidden' ?>">
<?php if (!$absensiTerbuka): ?>
    <div class="rounded-2xl border border-amber-300 bg-white p-8 text-center">
        <div class="w-12 h-12 rounded-2xl bg-amber-100 text-amber-700 font-extrabold text-xl flex items-center justify-center mx-auto mb-3">!</div>
        <h3 class="text-base sm:text-lg font-extrabold text-slate-900"><?= esc($absensiStatus['judul']) ?></h3>
        <p class="text-xs sm:text-sm text-slate-600 mt-2 max-w-lg mx-auto leading-relaxed"><?= esc($absensiStatus['pesan']) ?></p>
        <p class="text-[11px] text-slate-400 mt-3">
            QR check-in dinonaktifkan. Peserta yang memindai QR lama akan mendapat keterangan bahwa acara sudah selesai.
        </p>
        <div class="mt-4 inline-flex items-center gap-2 px-3 py-1.5 rounded-full bg-amber-50 border border-amber-200 text-[11px] font-bold text-amber-800">
            Kode acara: <?= esc($kodeAcaraBadge) ?>
        </div>
    </div>
<?php else: ?>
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
                    <a id="linkBukaFormQr" href="<?= esc($qrInit['payload']) ?>" target="_blank" rel="noopener"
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
                    <?= esc($qrInit['code_label']) ?>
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
<?php endif; ?>
</div>

<!-- TAB ABSENSI MANUAL -->
<div id="panel-manual" class="ruang-panel anim-ruang-panel <?= $activeTab === 'manual' ? '' : 'hidden' ?>">
    <div class="bg-white rounded-2xl border border-slate-200 p-5 sm:p-6">
        <div class="mb-5">
            <h3 class="text-base font-extrabold text-slate-900">Input Kehadiran Manual</h3>
            <p class="text-xs text-slate-500 mt-1">Catat kehadiran peserta beserta tanda tangan digital.</p>
        </div>

<?php if (!$absensiTerbuka): ?>
        <div class="rounded-2xl border border-amber-300 bg-amber-50 p-5 text-center">
            <div class="text-sm font-extrabold text-amber-900"><?= esc($absensiStatus['judul']) ?></div>
            <p class="text-xs text-amber-800 mt-1.5 leading-relaxed"><?= esc($absensiStatus['pesan']) ?></p>
            <p class="text-[11px] text-amber-700 mt-2">
                Input kehadiran manual dinonaktifkan. Data yang sudah tercatat tetap tersedia di tab Daftar Hadir.
            </p>
        </div>
<?php else: ?>
        <form id="formAbsensiManual" method="POST" action="ruang_absensi.php?acara_id=<?= $acaraId ?>&tab=manual"
            onsubmit="return kirimAbsensiManual()" class="space-y-4 text-xs sm:text-sm">
            <input type="hidden" name="act" value="absen_manual">
            <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
            <input type="hidden" name="tab" value="manual">
            <input type="hidden" name="csrf" value="<?= esc($csrfToken) ?>">
            <input type="hidden" id="inputTandaTangan" name="tanda_tangan" value="">

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block font-bold mb-1.5" for="inputNimManual">NIM / ID <span class="text-rose-600">*</span></label>
                    <input type="text" id="inputNimManual" name="nim_id" required maxlength="40" placeholder="Contoh: 230411005"
                        class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
                <div>
                    <label class="block font-bold mb-1.5" for="inputNamaManual">Nama Lengkap <span class="text-rose-600">*</span></label>
                    <input type="text" id="inputNamaManual" name="nama_lengkap" required maxlength="120" placeholder="Nama lengkap"
                        class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
                <div>
                    <label class="block font-bold mb-1.5" for="inputProdiManual">Instansi / Prodi <span class="text-rose-600">*</span></label>
                    <input type="text" id="inputProdiManual" name="instansi_prodi" required maxlength="120" placeholder="Instansi atau program studi"
                        class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
                <div>
                    <label class="block font-bold mb-1.5" for="inputNoHpManual">No. HP / WhatsApp <span class="text-rose-600">*</span></label>
                    <input type="text" id="inputNoHpManual" name="no_hp" required maxlength="25" inputmode="tel"
                        placeholder="08xxxxxxxxxx atau +628xxxxxxxxxx" onblur="rapikanNoHp(this)"
                        class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                    <p class="text-[11px] text-slate-400 mt-1">Wajib diawali 08 atau +62. Nomor dipakai untuk tombol chat WhatsApp di Daftar Hadir.</p>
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
<?php endif; ?>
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
            <input type="text" id="cariDaftarHadirTabel" placeholder="Cari nama, NIM/ID, prodi, no HP..."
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
                        <th class="py-3 px-3">NO. HP / WA</th>
                        <th class="py-3 px-3">METODE</th>
                        <th class="py-3 px-3">STATUS</th>
                        <th class="py-3 px-3">WAKTU</th>
                        <th class="py-3 px-3">TANDA TANGAN</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                <?php if (empty($daftarHadir)): ?>
                    <tr><td colspan="9" class="py-10 text-center text-slate-400">Belum ada catatan kehadiran pada acara ini.</td></tr>
                <?php else: ?>
                    <?php foreach ($daftarHadir as $idxH => $dh): ?>
                        <tr class="dh-row hover:bg-emerald-50/40">
                            <td class="py-3 px-3"><?= $idxH + 1 ?></td>
                            <td class="py-3 px-3 font-mono whitespace-nowrap"><?= esc($dh['nim_id']) ?></td>
                            <td class="py-3 px-3 font-bold"><?= esc($dh['nama_peserta']) ?></td>
                            <td class="py-3 px-3"><?= esc($dh['instansi_prodi']) ?></td>
                            <td class="py-3 px-3 whitespace-nowrap">
                                <span class="font-mono text-slate-700"><?= esc($dh['no_hp_tampil']) ?></span>
                                <?php if ($dh['no_hp_wa'] !== ''): ?>
                                    <a href="<?= esc($dh['no_hp_wa']) ?>" target="_blank" rel="noopener noreferrer"
                                        class="ml-1 inline-flex items-center px-2 py-0.5 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 text-[11px] font-bold">
                                        Chat WA
                                    </a>
                                <?php endif; ?>
                            </td>
                            <td class="py-3 px-3 whitespace-nowrap">
                                <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-slate-100 text-slate-700">
                                    <?= esc($dh['metode_label']) ?>
                                </span>
                            </td>
                            <td class="py-3 px-3 whitespace-nowrap">
                                <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold <?= $dh['status_kehadiran'] === 'hadir' ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-700' ?>">
                                    <?= esc($dh['status_label']) ?>
                                </span>
                            </td>
                            <td class="py-3 px-3 whitespace-nowrap"><?= esc($dh['waktu_tampil']) ?></td>
                            <td class="py-3 px-3 whitespace-nowrap">
                                <?php if ($dh['ttd_url'] !== ''): ?>
                                    <button type="button"
                                        onclick="lihatTandaTanganModal(<?= esc(jsonAman($dh['ttd_url'])) ?>, <?= esc(jsonAman($dh['nama_peserta'])) ?>)"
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
                    'publikasi'   => 'Unggah flyer, poster, atau materi publikasi acara.',
                    'pembukaan'   => 'Foto registrasi, sambutan, pembukaan, dan kegiatan awal.',
                    'pelaksanaan' => 'Foto proses kegiatan, pemateri, peserta, dan aktivitas inti.',
                    'penutupan'   => 'Foto penutupan, penyerahan sertifikat, dan sesi akhir.',
                    'pendukung'   => 'Foto daftar hadir, bukti pendukung, dan kelengkapan kegiatan.',
                ];
                $ikonKategori = [
                    'publikasi'   => '▧',
                    'pembukaan'   => '✦',
                    'pelaksanaan' => '◉',
                    'penutupan'   => '✓',
                    'pendukung'   => '▤',
                ];
                ?>

                <?php foreach ($kategoriDokumentasi as $keyDok => $judulDok): ?>
                    <?php
                    $fotoKategori   = $dokumentasiByKategori[$keyDok] ?? [];
                    $jumlahKategori = count($fotoKategori);
                    $sudahLengkap   = $jumlahKategori > 0;
                    $inputId        = 'inputDok_' . $keyDok;
                    ?>
                    <section class="rounded-2xl border border-slate-200 bg-white overflow-hidden flex flex-col">
                        <div class="p-4 border-b border-slate-100">
                            <div class="flex items-start justify-between gap-2">
                                <div class="flex items-center gap-2 min-w-0">
                                    <span class="w-9 h-9 shrink-0 rounded-xl bg-emerald-50 text-emerald-800 flex items-center justify-center font-extrabold">
                                        <?= esc($ikonKategori[$keyDok]) ?>
                                    </span>
                                    <div class="min-w-0">
                                        <h4 class="text-sm font-extrabold text-slate-900"><?= esc($judulDok) ?></h4>
                                        <p class="text-[11px] text-slate-500 mt-0.5"><?= esc($deskripsiKategori[$keyDok]) ?></p>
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
                                <input type="hidden" name="csrf" value="<?= esc($csrfToken) ?>">
                                <input type="hidden" name="kategori_dokumentasi" value="<?= esc($keyDok) ?>">

                                <input type="file" id="<?= $inputId ?>" name="foto_dokumentasi[]"
                                    accept="image/jpeg,image/png,image/webp" multiple class="hidden"
                                    onchange="validasiPreviewDokumentasi(this,'<?= esc($keyDok) ?>')">

                                <button type="button" onclick="document.getElementById('<?= $inputId ?>').click()"
                                    class="w-full py-2.5 rounded-xl border border-dashed border-emerald-300 bg-emerald-50/50 hover:bg-emerald-50 text-emerald-800 text-xs font-bold">
                                    ↑ Pilih Foto
                                </button>

                                <p class="text-[10px] text-slate-400">JPG, PNG, WEBP • Maks. <?= FOTO_MAX_FILES ?> foto sekali unggah • 6MB per foto</p>

                                <div id="infoDok_<?= esc($keyDok) ?>" class="text-[11px] font-semibold text-slate-600"></div>
                                <div id="previewDok_<?= esc($keyDok) ?>" class="grid grid-cols-3 gap-2"></div>

                                <div id="btnDok_<?= esc($keyDok) ?>" class="hidden">
                                    <button type="submit" class="w-full py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-extrabold">
                                        Simpan <?= esc($judulDok) ?>
                                    </button>
                                </div>
                            </form>

                            <?php if (!empty($fotoKategori)): ?>
                                <div class="mt-4 pt-3 border-t border-slate-100">
                                    <p class="text-[11px] font-bold text-slate-700 mb-2">Foto tersimpan</p>
                                    <div class="grid grid-cols-2 gap-2">
                                        <?php foreach ($fotoKategori as $dok): ?>
                                            <div class="rounded-xl border border-slate-200 overflow-hidden">
                                                <img src="<?= esc($dok['url']) ?>" alt="<?= esc($judulDok) ?>" class="w-full h-24 object-cover">
                                                <div class="p-2">
                                                    <p class="text-[10px] text-slate-400 mb-2">
                                                        <?= esc(formatTanggal($dok['uploaded_at'] ?? null)) ?>
                                                    </p>
                                                    <form method="POST"
                                                        action="ruang_absensi.php?acara_id=<?= $acaraId ?>&tab=dokumentasi"
                                                        onsubmit="return confirm('Hapus foto ini?')">
                                                        <input type="hidden" name="act" value="hapus_dokumentasi">
                                                        <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                                                        <input type="hidden" name="tab" value="dokumentasi">
                                                        <input type="hidden" name="csrf" value="<?= esc($csrfToken) ?>">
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
                <input type="hidden" name="csrf" value="<?= esc($csrfToken) ?>">
                <input type="hidden" name="kategori_dokumentasi" value="tambahan">

                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1.5" for="inputJudulDokTambahan">
                            Judul Dokumentasi <span class="text-rose-600">*</span>
                        </label>
                        <input type="text" id="inputJudulDokTambahan" name="judul_dokumentasi" required maxlength="80"
                            placeholder="Contoh: Rapat Koordinasi Panitia"
                            class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-white text-xs focus:outline-none focus:ring-2 focus:ring-emerald-600">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1.5" for="inputCatatanDokTambahan">Catatan / Keterangan</label>
                        <input type="text" id="inputCatatanDokTambahan" name="catatan_dokumentasi" maxlength="100"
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

                <p class="text-[10px] text-slate-400 mt-2">JPG, PNG, WEBP • Maks. <?= FOTO_MAX_FILES ?> foto sekali unggah • 6MB per foto</p>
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
                                    <?= esc($grup['title']) ?>
                                </h4>
                                <?php if ($grup['notes'] !== ''): ?>
                                    <p class="text-xs text-slate-500 mt-1"><?= esc($grup['notes']) ?></p>
                                <?php endif; ?>

                                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3 mt-3">
                                    <?php foreach ($grup['items'] as $dok): ?>
                                        <div class="rounded-xl border border-slate-200 overflow-hidden">
                                            <img src="<?= esc($dok['url']) ?>" alt="Dokumentasi tambahan" class="w-full h-32 object-cover">
                                            <div class="p-2">
                                                <p class="text-[10px] text-slate-400 mb-2">
                                                    <?= esc(formatTanggal($dok['uploaded_at'] ?? null)) ?>
                                                </p>
                                                <form method="POST"
                                                    action="ruang_absensi.php?acara_id=<?= $acaraId ?>&tab=dokumentasi"
                                                    onsubmit="return confirm('Hapus foto dokumentasi ini?')">
                                                    <input type="hidden" name="act" value="hapus_dokumentasi">
                                                    <input type="hidden" name="acara_id" value="<?= $acaraId ?>">
                                                    <input type="hidden" name="tab" value="dokumentasi">
                                                    <input type="hidden" name="csrf" value="<?= esc($csrfToken) ?>">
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
</div>
<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
<script>
const QR_INTERVAL_SEC = <?= (int) QR_ROTATION_SECONDS ?>;
const ACARA_ID_AKTIF  = <?= (int) $acaraId ?>;
const ABSENSI_TERBUKA = <?= $absensiTerbuka ? 'true' : 'false' ?>;
const KODE_ACARA_JS   = <?= jsonAman(strtolower($kodeAcaraBadge)) ?>;
const LAPORAN         = <?= jsonAman($laporan) ?>;

let qrDataAktif = <?= jsonAman($qrInit) ?>;
let qrTimerHandle = null;

/* ------------------------------------------------------------------ MENU */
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

document.addEventListener('click', function (ev) {
    const wrap = document.getElementById('wrapPrintDownloadMenu');
    if (wrap && !wrap.contains(ev.target)) tutupPrintDownloadMenu();
});

/* ------------------------------------------------------------------- TAB */
function gantiTabRuang(tab) {
    const valid = ['scan', 'manual', 'daftar', 'dokumentasi'];
    const target = valid.includes(tab) ? tab : 'scan';

    document.querySelectorAll('.ruang-panel').forEach(panel => panel.classList.add('hidden'));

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

    if (target === 'manual') setTimeout(resizeCanvasTtd, 40);
}

/* -------------------------------------------------------------- QR CODE */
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

    if (lblCode && data.code_label) lblCode.textContent = String(data.code_label);
    if (linkForm && data.payload) linkForm.href = String(data.payload);
}

function updateTampilanCountdown(sisaDetik) {
    const sec = Math.max(1, Number(sisaDetik) || QR_INTERVAL_SEC);
    const badge = document.getElementById('badgeCountdownQr');
    const timer = document.getElementById('labelTimerQr');
    if (badge) badge.textContent = `Berganti dalam ${sec}d`;
    if (timer) timer.textContent = `Perubahan berikutnya: ${sec} detik`;
}

async function sinkronkanQrKeServer() {
    if (!ACARA_ID_AKTIF || !ABSENSI_TERBUKA) return;
    try {
        const res = await fetch(`ruang_absensi.php?acara_id=${ACARA_ID_AKTIF}&ajax_qr=1&_=${Date.now()}`, { cache: 'no-store' });
        if (!res.ok) return;

        const json = await res.json();

        // Server menyatakan absensi sudah ditutup (acara selesai / dibatalkan).
        if (json && json.terbuka === false) {
            tampilkanQrTerkunci(json.judul || 'Acara Telah Selesai', json.pesan || '');
            return;
        }

        if (json && json.payload) {
            const slotBerubah = Number(json.slot) !== Number(qrDataAktif.slot);
            qrDataAktif = json;
            if (slotBerubah) renderQrDariData(qrDataAktif);
            updateTampilanCountdown(json.remaining_sec);
        }
    } catch (e) {
        // Tampilan QR dipertahankan jika koneksi terputus sementara.
    }
}

function hentikanRotasiQr() {
    if (qrTimerHandle) {
        clearInterval(qrTimerHandle);
        qrTimerHandle = null;
    }
}

function tampilkanQrTerkunci(judul, pesan) {
    hentikanRotasiQr();

    const box = document.getElementById('qrCodeAsliBox');
    if (box) {
        box.innerHTML = '';
        const info = document.createElement('div');
        info.className = 'px-3 py-6 text-center text-xs font-bold text-amber-800 max-w-[164px]';
        info.textContent = 'QR nonaktif — acara telah selesai.';
        box.appendChild(info);
    }

    const lblCode = document.getElementById('labelKodeQrAktif');
    if (lblCode) lblCode.textContent = 'QR DINONAKTIFKAN';

    const timer = document.getElementById('labelTimerQr');
    if (timer) timer.textContent = judul || 'Acara telah selesai';

    const badge = document.getElementById('badgeCountdownQr');
    if (badge) badge.textContent = 'Rotasi berhenti';

    const linkForm = document.getElementById('linkBukaFormQr');
    if (linkForm) {
        linkForm.removeAttribute('href');
        linkForm.classList.add('pointer-events-none', 'opacity-50');
    }

    const st = document.getElementById('statusSalinLink');
    if (st) st.textContent = pesan || '';
}

function mulaiRotasiQr5Detik() {
    if (!ACARA_ID_AKTIF || !ABSENSI_TERBUKA) return;

    renderQrDariData(qrDataAktif);
    updateTampilanCountdown(qrDataAktif.remaining_sec);

    if (qrTimerHandle) clearInterval(qrTimerHandle);

    qrTimerHandle = setInterval(() => {
        const nowSec = Math.floor(Date.now() / 1000);
        const rem = QR_INTERVAL_SEC - (nowSec % QR_INTERVAL_SEC);
        updateTampilanCountdown(rem);
        if (rem === QR_INTERVAL_SEC) sinkronkanQrKeServer();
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
    link.download = 'qr-' + KODE_ACARA_JS + slotTag + '.png';
    link.href = dataUrl;
    link.click();
}

/* ------------------------------------------------------------ ESCAPE HTML */
function escHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function tungguGambarSiap(root, timeoutMs) {
    const imgs = Array.from(root.querySelectorAll('img'));
    const janji = imgs.map(img => new Promise(resolve => {
        if (img.complete && img.naturalWidth > 0) {
            resolve();
            return;
        }
        let selesai = false;
        const beres = () => {
            if (selesai) return;
            selesai = true;
            resolve();
        };
        img.addEventListener('load', beres, { once: true });
        img.addEventListener('error', beres, { once: true });
        setTimeout(beres, timeoutMs);
    }));
    return Promise.all(janji);
}

function waktuCetakTeks() {
    return new Date().toLocaleString('id-ID', {
        day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit'
    });
}

/* ------------------------------------------------- LAPORAN: CETAK (PDF) */
function buatGridInfo(pairs) {
    let rows = '';
    for (let i = 0; i < pairs.length; i += 4) {
        const potong = pairs.slice(i, i + 4);
        const sel = potong.map(p =>
            `<td><span class="k">${escHtml(p[0])}</span><span class="v">${escHtml(p[1])}</span></td>`
        ).join('');
        rows += `<tr>${sel}${'<td class="kosong"></td>'.repeat(4 - potong.length)}</tr>`;
    }
    return `<table class="cetak-kv">${rows}</table>`;
}

function buatStripAngka(items, sekunder) {
    const kelas = sekunder ? ' cetak-kpi-sekunder' : '';
    return `<table class="cetak-kpi${kelas}"><tr>${
        items.map(it => `<td><span class="angka">${escHtml(it.angka)}</span><span class="ket">${escHtml(it.ket)}</span></td>`).join('')
    }</tr></table>`;
}

function bersihkanWadahCetak() {
    document.body.classList.remove('sedang-mencetak-daftar');
    const wadah = document.getElementById('wadahCetakKhusus');
    if (wadah) {
        wadah.innerHTML = '';
        if (wadah.parentElement !== document.body) document.body.appendChild(wadah);
    }
}

/* Ringkasan naratif satu paragraf untuk bagian atas laporan */
function ringkasanNaratif(A, R) {
    const kalimat = [];

    if ((A.judul || '').trim() !== '') {
        kalimat.push(`Kegiatan ${A.judul} (${A.kode}) dilaksanakan pada ${A.mulai} sampai dengan ${A.selesai} di ${A.lokasi}.`);
    }

    const kuotaTeks = Number(A.kuota) > 0 ? `${A.kuota} orang` : 'tidak dibatasi';
    kalimat.push(`Kuota peserta ${kuotaTeks} dengan ${R.total_pendaftar} pendaftar yang tercatat.`);

    const rincianStatus = (R.status || [])
        .filter(s => Number(s.jumlah) > 0)
        .map(s => `${s.jumlah} ${String(s.label).toLowerCase()}`)
        .join(', ');

    kalimat.push(
        `Daftar hadir memuat ${R.total_hadir} peserta` +
        (rincianStatus !== '' ? ` (${rincianStatus})` : '') +
        `, dengan rasio kehadiran ${R.persentase}.`
    );

    const metodeUrut = [...(R.metode || [])].sort((a, b) => Number(b.jumlah) - Number(a.jumlah));
    const metodeUtama = metodeUrut.find(m => Number(m.jumlah) > 0);
    if (metodeUtama) {
        kalimat.push(
            `Metode check-in terbanyak adalah ${metodeUtama.label} sebanyak ${metodeUtama.jumlah} peserta ` +
            `dari total ${R.total_sesi} sesi absensi.`
        );
    } else {
        kalimat.push(`Belum ada aktivitas check-in yang tercatat pada ${R.total_sesi} sesi absensi.`);
    }

    if (Number(R.total_dokumentasi) > 0) {
        kalimat.push(`Dokumentasi kegiatan tersimpan sebanyak ${R.total_dokumentasi} foto.`);
    } else {
        kalimat.push('Belum ada foto dokumentasi yang diunggah.');
    }

    return kalimat.join(' ');
}

/* Galeri foto: 3 foto per baris, gambar ditampilkan utuh (tidak dipotong) */
function buatGaleriFoto(fotoDok) {
    if (!fotoDok || !fotoDok.length) {
        return `<p class="cetak-kosong-teks">Belum ada foto dokumentasi yang diunggah.</p>`;
    }

    const grupJudul = [];
    const grupIsi = new Map();

    fotoDok.forEach(f => {
        const kunci = (f.kategori || '').trim() !== '' ? f.kategori : 'Dokumentasi Acara';
        if (!grupIsi.has(kunci)) {
            grupIsi.set(kunci, []);
            grupJudul.push(kunci);
        }
        grupIsi.get(kunci).push(f);
    });

    return grupJudul.map(judul => {
        const item = grupIsi.get(judul);
        let baris = '';

        for (let i = 0; i < item.length; i += 3) {
            const potong = item.slice(i, i + 3);
            const selIsi = potong.map(f => `
                <td>
                    <div class="cetak-foto-kotak">
                        <img src="${escHtml(f.url)}" alt="${escHtml(judul)}">
                    </div>
                    <div class="cetak-foto-cap">
                        <strong>${escHtml(f.waktu || '-')}</strong>${f.pengunggah && f.pengunggah !== '-' ? ' &bull; ' + escHtml(f.pengunggah) : ''}
                        ${f.keterangan ? `<span class="cetak-foto-ket">${escHtml(f.keterangan)}</span>` : ''}
                    </div>
                </td>`).join('');

            baris += `<tr>${selIsi}${'<td class="kosong"></td>'.repeat(3 - potong.length)}</tr>`;
        }

        return `
            <div class="cetak-dok-grup">
                <div class="cetak-dok-grup-judul">${escHtml(judul)}<span class="cetak-jumlah">${item.length} FOTO</span></div>
                <table class="cetak-foto-tabel">${baris}</table>
            </div>`;
    }).join('');
}

/* Nama berkas otomatis untuk laporan (PDF & Excel) */
function slugLaporan(teks, maxLen) {
    let s = String(teks ?? '');
    if (typeof s.normalize === 'function') {
        s = s.normalize('NFKD').replace(/[\u0300-\u036f]/g, '');
    }
    s = s.replace(/[^A-Za-z0-9]+/g, '-').replace(/-{2,}/g, '-').replace(/^-+|-+$/g, '');
    if (maxLen && s.length > maxLen) {
        s = s.slice(0, maxLen).replace(/-+$/, '');
    }
    return s;
}

function namaFileLaporan(ext) {
    const A = (LAPORAN && LAPORAN.acara) ? LAPORAN.acara : {};
    const bagian = [
        'Laporan-Acara',
        slugLaporan(A.kode || 'Acara', 24),
        slugLaporan(A.judul || '', 60)
    ].filter(Boolean);

    return bagian.join('-') + (ext ? '.' + ext : '');
}

/* Ambil CSS laporan (blok <style id="gayaLaporanCetak">) untuk dipakai ulang */
function cssLaporanCetak() {
    const el = document.getElementById('gayaLaporanCetak');
    return el ? el.textContent : '';
}

async function bukaHalamanPrintPdf() {
    gantiTabRuang('daftar');

    if (!LAPORAN || !LAPORAN.acara || !LAPORAN.acara.ada) {
        alert('Data acara tidak ditemukan, laporan tidak dapat dicetak.');
        return;
    }

    const wadah = document.getElementById('wadahCetakKhusus');

    const A = LAPORAN.acara;
    const R = LAPORAN.ringkasan;
    const S = LAPORAN.rekap_sesi || [];
    const H = LAPORAN.hadir || [];
    const D = LAPORAN.dokumentasi || { ringkasan: [], foto: [] };

    const infoAcara = buatGridInfo([
        ['Kode Acara', A.kode], ['Status Acara', A.status],
        ['Judul Acara', A.judul], ['Kategori', A.kategori],
        ['Penyelenggara', A.penyelenggara], ['Fakultas', A.fakultas],
        ['Program Studi', A.program_studi], ['Lokasi', A.lokasi],
        ['Waktu Mulai', A.mulai], ['Waktu Selesai', A.selesai],
        ['Durasi Kegiatan', A.durasi], ['Kuota Peserta', A.kuota > 0 ? A.kuota + ' orang' : 'Tidak dibatasi']
    ]);

    const kartuStatus = buatStripAngka([
        { angka: R.total_hadir, ket: 'Total Tercatat' },
        ...R.status.map(s => ({ angka: s.jumlah, ket: 'Status ' + s.label })),
        { angka: R.total_pendaftar, ket: 'Pendaftar' }
    ]);

    const kartuMetode = buatStripAngka([
        ...R.metode.map(m => ({ angka: m.jumlah, ket: 'Metode ' + m.label })),
        { angka: R.total_sesi, ket: 'Sesi Absensi' },
        { angka: R.total_dokumentasi, ket: 'Foto Dokumentasi' }
    ], true);

    const barisHadir = H.length
        ? H.map(r => `
            <tr>
                <td class="cetak-center">${escHtml(r.no)}</td>
                <td>${escHtml(r.nim)}</td>
                <td><strong>${escHtml(r.nama)}</strong></td>
                <td>${escHtml(r.instansi)}</td>
                <td>${escHtml(r.hp)}</td>
                <td class="cetak-center">${escHtml(r.metode)}</td>
                <td class="cetak-center">${escHtml(r.status)}</td>
                <td>${escHtml(r.sesi)}</td>
                <td>${escHtml(r.waktu)}</td>
                <td class="cetak-center">${
                    r.ttd
                        ? `<img src="${escHtml(r.ttd)}" alt="Tanda tangan ${escHtml(r.nama)}" class="cetak-ttd-img">`
                        : `<span class="cetak-kosong">-</span>`
                }</td>
            </tr>`).join('')
        : `<tr><td colspan="10" class="cetak-center cetak-kosong">Belum ada catatan kehadiran pada acara ini.</td></tr>`;

    const barisSesi = S.length
        ? S.map(s => `
            <tr>
                <td><strong>${escHtml(s.nama)}</strong></td>
                <td>${escHtml(s.waktu)}</td>
                <td class="cetak-center">${escHtml(s.status)}</td>
                <td class="cetak-center">${escHtml(s.jumlah)} peserta</td>
            </tr>`).join('')
        : `<tr><td colspan="4" class="cetak-center cetak-kosong">Belum ada sesi absensi pada acara ini.</td></tr>`;

    const dokRingkasan = D.ringkasan || [];
    const barisDok = dokRingkasan.length
        ? dokRingkasan.map(d => `
            <tr>
                <td>${escHtml(d.kategori)}</td>
                <td class="cetak-center"><strong>${escHtml(d.jumlah)}</strong> foto</td>
                <td class="cetak-center">${Number(d.jumlah) > 0 ? 'Tersedia' : 'Belum ada'}</td>
            </tr>`).join('')
        : `<tr><td colspan="3" class="cetak-center cetak-kosong">Belum ada data dokumentasi.</td></tr>`;

    const galeriFoto = buatGaleriFoto(D.foto || []);
    const catatanAcara = (A.deskripsi || '').trim();
    const waktuCetak = waktuCetakTeks();
    const namaPetugas = LAPORAN.meta.petugas || '-';

    const isiLaporan = `
        <div class="cetak-kop">
            <div class="cetak-kop-pita"></div>
            <table class="cetak-kop-kisi">
                <tr>
                    <td class="cetak-kop-teks">
                        <div class="cetak-brand">Laporan Kegiatan &amp; Daftar Hadir</div>
                        <div class="cetak-judul">${escHtml(A.judul)}</div>
                        <div class="cetak-chip-baris">
                            <span class="cetak-chip">${escHtml(A.kode)}</span>
                            <span class="cetak-chip">${escHtml(A.mulai)}</span>
                            <span class="cetak-chip">${escHtml(A.lokasi)}</span>
                            <span class="cetak-chip">HadirAcara UNWAHAS</span>
                        </div>
                    </td>
                    <td class="cetak-kop-kanan">
                        <div class="blok">
                            <span class="k">Total Tercatat</span>
                            <span class="v">${escHtml(H.length)} peserta</span>
                        </div>
                        <div class="blok">
                            <span class="k">Dicetak</span>
                            <span class="v">${escHtml(waktuCetak)}</span>
                        </div>
                        <div class="blok">
                            <span class="k">Petugas</span>
                            <span class="v">${escHtml(namaPetugas)}</span>
                        </div>
                    </td>
                </tr>
            </table>
            <div class="cetak-kop-garis"></div>
        </div>

        <div class="cetak-seksi cetak-seksi-pertama">
            <div class="cetak-seksi-judul">
                <span class="cetak-nomor">i</span><span class="cetak-seksi-teks">Ringkasan Laporan</span>
            </div>
            <div class="cetak-sorot">${escHtml(ringkasanNaratif(A, R))}</div>
        </div>

        <div class="cetak-seksi">
            <div class="cetak-seksi-judul">
                <span class="cetak-nomor">A</span><span class="cetak-seksi-teks">Informasi Acara</span>
            </div>
            ${infoAcara}
            ${catatanAcara
                ? `<div class="cetak-catatan-blok">
                        <span class="judul">Deskripsi Kegiatan</span>
                        <p>${escHtml(catatanAcara)}</p>
                   </div>`
                : ''}
        </div>

        <div class="cetak-seksi">
            <div class="cetak-seksi-judul">
                <span class="cetak-nomor">B</span><span class="cetak-seksi-teks">Ringkasan Kehadiran</span>
            </div>
            ${kartuStatus}
            ${kartuMetode}
            <p class="cetak-catatan">
                <strong>Rasio kehadiran:</strong> ${escHtml(R.persentase)}
                &nbsp;&bull;&nbsp; <strong>Jumlah sesi:</strong> ${escHtml(R.total_sesi)}
                &nbsp;&bull;&nbsp; <strong>Pendaftar:</strong> ${escHtml(R.total_pendaftar)} orang
                &nbsp;&bull;&nbsp; <strong>Dokumentasi:</strong> ${escHtml(R.total_dokumentasi)} foto
            </p>
        </div>

        <div class="cetak-seksi">
            <div class="cetak-seksi-judul">
                <span class="cetak-nomor">C</span><span class="cetak-seksi-teks">Rekap Sesi Absensi</span>
            </div>
            <table class="cetak-tabel">
                <colgroup>
                    <col style="width:34%;">
                    <col style="width:40%;">
                    <col style="width:12%;">
                    <col style="width:14%;">
                </colgroup>
                <thead>
                    <tr>
                        <th>Nama Sesi</th>
                        <th>Periode Sesi</th>
                        <th class="cetak-center">Status</th>
                        <th class="cetak-center">Jumlah Hadir</th>
                    </tr>
                </thead>
                <tbody>${barisSesi}</tbody>
            </table>
        </div>

        <div class="cetak-seksi">
            <div class="cetak-seksi-judul">
                <span class="cetak-nomor">D</span><span class="cetak-seksi-teks">Daftar Hadir Peserta</span>
            </div>
            <table class="cetak-tabel cetak-tabel-hadir">
                <colgroup>
                    <col style="width:3.5%;">
                    <col style="width:9.5%;">
                    <col style="width:18%;">
                    <col style="width:17%;">
                    <col style="width:10.5%;">
                    <col style="width:7.5%;">
                    <col style="width:6.5%;">
                    <col style="width:8%;">
                    <col style="width:8.5%;">
                    <col style="width:11%;">
                </colgroup>
                <thead>
                    <tr>
                        <th class="cetak-center">No</th>
                        <th>NIM / ID</th>
                        <th>Nama Lengkap</th>
                        <th>Instansi / Prodi</th>
                        <th>No. HP / WA</th>
                        <th class="cetak-center">Metode</th>
                        <th class="cetak-center">Status</th>
                        <th>Sesi</th>
                        <th>Waktu Check-in</th>
                        <th class="cetak-center">Tanda Tangan</th>
                    </tr>
                </thead>
                <tbody>${barisHadir}</tbody>
            </table>
        </div>

        <div class="cetak-seksi">
            <div class="cetak-seksi-judul">
                <span class="cetak-nomor">E</span><span class="cetak-seksi-teks">Rekap Dokumentasi</span>
            </div>
            <table class="cetak-tabel">
                <colgroup>
                    <col style="width:56%;">
                    <col style="width:22%;">
                    <col style="width:22%;">
                </colgroup>
                <thead>
                    <tr>
                        <th>Kategori Dokumentasi</th>
                        <th class="cetak-center">Jumlah</th>
                        <th class="cetak-center">Status</th>
                    </tr>
                </thead>
                <tbody>${barisDok}</tbody>
            </table>
            ${galeriFoto}
        </div>

        <div class="cetak-tutup">
            <table class="cetak-tutup-kisi">
                <tr>
                    <td>
                        <div class="cetak-tutup-judul">Petugas Absensi</div>
                        <div class="cetak-ttd-ruang"></div>
                        <div class="cetak-tutup-nama">${escHtml(namaPetugas)}</div>
                    </td>
                    <td>
                        <div class="cetak-tutup-judul">Keterangan Laporan</div>
                        <div class="cetak-tutup-nilai">Kode laporan: <strong>${escHtml(A.kode)}</strong></div>
                        <div class="cetak-tutup-nilai">Total hadir: <strong>${escHtml(H.length)} peserta</strong></div>
                        <div class="cetak-tutup-nilai">Dicetak: ${escHtml(waktuCetak)}</div>
                    </td>
                </tr>
            </table>
        </div>

        <div class="cetak-kaki">
            <span class="kanan">${escHtml(A.kode)}</span>
            HadirAcara UNWAHAS &bull; Sistem Manajemen Acara &amp; Absensi Digital
        </div>
    `;

    const namaBerkas = namaFileLaporan('pdf');

    /* Utamakan jendela cetak terpisah: CSS laporan berdiri sendiri, jadi
       ukuran kertas A4 landscape dan tata letak tidak diganggu halaman aplikasi. */
    let jendela = null;
    try {
        jendela = window.open('', '_blank', 'width=1180,height=840');
    } catch (e) {
        jendela = null;
    }

    if (jendela && jendela.document) {
        const dok = jendela.document;

        dok.open();
        dok.write(
            '<!doctype html><html lang="id"><head><meta charset="utf-8">' +
            '<meta name="viewport" content="width=device-width, initial-scale=1">' +
            '<title>' + escHtml(namaBerkas) + '</title>' +
            '<style>' + cssLaporanCetak() + '</style>' +
            '<style>' +
                '@page { size: A4 landscape; margin: 12mm 11mm 16mm 11mm; }' +
                'html, body { margin: 0 !important; padding: 0 !important; background: #ffffff !important; }' +
                'body { -webkit-print-color-adjust: exact; print-color-adjust: exact; }' +
                '#wadahCetakKhusus { display: block !important; padding: 0; }' +
            '</style>' +
            '</head><body><div id="wadahCetakKhusus">' + isiLaporan + '</div></body></html>'
        );
        dok.close();
        jendela.document.title = namaBerkas;

        await tungguGambarSiap(dok, 6000);

        const tutupJendela = () => {
            try { jendela.close(); } catch (e) { /* abaikan */ }
        };
        try {
            jendela.addEventListener('afterprint', tutupJendela);
        } catch (e) { /* abaikan */ }

        setTimeout(() => {
            try {
                jendela.focus();
                jendela.print();
            } catch (e) {
                tutupJendela();
            }
            setTimeout(tutupJendela, 60000);
        }, 200);

        return;
    }

    /* Cadangan bila pop-up diblokir: cetak dari halaman ini */
    if (!wadah) {
        window.print();
        return;
    }
    if (wadah.parentElement !== document.body) document.body.appendChild(wadah);
    wadah.innerHTML = isiLaporan;
    document.body.classList.add('sedang-mencetak-daftar');

    const judulAsli = document.title;
    document.title = namaBerkas;

    const selesaiCetak = () => {
        document.title = judulAsli;
        bersihkanWadahCetak();
        window.removeEventListener('afterprint', selesaiCetak);
    };
    window.addEventListener('afterprint', selesaiCetak);

    await tungguGambarSiap(wadah, 6000);

    setTimeout(() => {
        window.print();
        setTimeout(() => {
            document.title = judulAsli;
            bersihkanWadahCetak();
        }, 1800);
    }, 180);
}

/* --------------------------------------------------- LAPORAN: EXCEL .XLS */
function downloadExcelBerstyle() {
    if (!LAPORAN || !LAPORAN.acara || !LAPORAN.acara.ada) {
        alert('Data acara tidak ditemukan, laporan tidak dapat disimpan.');
        return;
    }

    const A = LAPORAN.acara;
    const R = LAPORAN.ringkasan;
    const S = LAPORAN.rekap_sesi || [];
    const H = LAPORAN.hadir || [];
    const D = LAPORAN.dokumentasi || { ringkasan: [], foto: [] };

    const stB     = 'border:1px solid #cbd5e1;padding:5px 8px;';
    const stLabel = stB + 'font-weight:bold;color:#334155;background:#f8fafc;width:170px;';
    const stVal   = stB + 'color:#0f172a;';
    const stHead  = 'border:1px solid #0f766e;padding:6px 8px;background:#065f46;color:#ffffff;font-weight:bold;font-size:10pt;';
    const stJudul = 'font-size:13pt;font-weight:bold;color:#0f172a;padding:2px 0;';
    const stSub   = 'font-size:11pt;font-weight:bold;color:#0f172a;padding:12px 0 4px;border-bottom:1px solid #cbd5e1;';

    const infoRows = [
        ['Kode Acara', A.kode], ['Status Acara', A.status],
        ['Judul Acara', A.judul], ['Kategori', A.kategori],
        ['Penyelenggara', A.penyelenggara], ['Fakultas', A.fakultas],
        ['Program Studi', A.program_studi], ['Lokasi', A.lokasi],
        ['Waktu Mulai', A.mulai], ['Waktu Selesai', A.selesai],
        ['Durasi Kegiatan', A.durasi], ['Kuota Peserta', A.kuota > 0 ? A.kuota + ' orang' : 'Tidak dibatasi'],
        ['Deskripsi', (A.deskripsi || '').trim() !== '' ? A.deskripsi : '-']
    ].map(([l, v]) => `<tr><td style="${stLabel}">${escHtml(l)}</td><td style="${stVal}" colspan="9">${escHtml(v)}</td></tr>`).join('');

    const ringkasanRows = [
        ['Total Peserta Tercatat', R.total_hadir],
        ...R.status.map(s => [`Status ${s.label}`, s.jumlah]),
        ...R.metode.map(m => [`Metode ${m.label}`, m.jumlah]),
        ['Jumlah Pendaftar', R.total_pendaftar],
        ['Jumlah Sesi Absensi', R.total_sesi],
        ['Jumlah Foto Dokumentasi', R.total_dokumentasi],
        ['Rasio Kehadiran', R.persentase]
    ].map(([l, v]) => `<tr><td style="${stLabel}">${escHtml(l)}</td><td style="${stVal}" colspan="9">${escHtml(v)}</td></tr>`).join('');

    const headHadir = `
        <tr>
            <th style="${stHead}text-align:center;">NO</th>
            <th style="${stHead}">NIM / ID</th>
            <th style="${stHead}">NAMA LENGKAP</th>
            <th style="${stHead}">INSTANSI / PRODI</th>
            <th style="${stHead}">NO. HP / WA</th>
            <th style="${stHead}">METODE</th>
            <th style="${stHead}">STATUS</th>
            <th style="${stHead}">SESI</th>
            <th style="${stHead}">WAKTU CHECK-IN</th>
            <th style="${stHead}text-align:center;">TTD</th>
        </tr>`;

    const bodyHadir = H.length
        ? H.map((r, idx) => {
            const bg = idx % 2 === 1 ? '#f8fafc' : '#ffffff';
            return `<tr style="background:${bg};">
                <td style="${stB}text-align:center;">${escHtml(r.no)}</td>
                <td style="${stB}mso-number-format:'\\@';">${escHtml(r.nim)}</td>
                <td style="${stB}font-weight:bold;">${escHtml(r.nama)}</td>
                <td style="${stB}">${escHtml(r.instansi)}</td>
                <td style="${stB}mso-number-format:'\\@';">${escHtml(r.hp)}</td>
                <td style="${stB}">${escHtml(r.metode)}</td>
                <td style="${stB}">${escHtml(r.status)}</td>
                <td style="${stB}">${escHtml(r.sesi)}</td>
                <td style="${stB}">${escHtml(r.waktu)}</td>
                <td style="${stB}text-align:center;">${r.ttd ? 'Ada' : '-'}</td>
            </tr>`;
        }).join('')
        : `<tr><td colspan="10" style="${stB}text-align:center;color:#64748b;font-style:italic;">Belum ada peserta yang tercatat hadir pada acara ini.</td></tr>`;

    const headSesi = `
        <tr>
            <th style="${stHead}">NAMA SESI</th>
            <th style="${stHead}">PERIODE SESI</th>
            <th style="${stHead}text-align:center;">STATUS</th>
            <th style="${stHead}text-align:center;">JUMLAH HADIR</th>
        </tr>`;

    const bodySesi = S.length
        ? S.map(s => `<tr>
            <td style="${stB}font-weight:bold;">${escHtml(s.nama)}</td>
            <td style="${stB}">${escHtml(s.waktu)}</td>
            <td style="${stB}text-align:center;">${escHtml(s.status)}</td>
            <td style="${stB}text-align:center;">${escHtml(s.jumlah)}</td>
        </tr>`).join('')
        : `<tr><td colspan="4" style="${stB}text-align:center;color:#64748b;">Belum ada sesi absensi pada acara ini.</td></tr>`;

    const fotoDok = D.foto || [];

    const headFoto = `
        <tr>
            <th style="${stHead}text-align:center;width:40px;">NO</th>
            <th style="${stHead}">KATEGORI</th>
            <th style="${stHead}">KETERANGAN</th>
            <th style="${stHead}">WAKTU UNGGAH</th>
            <th style="${stHead}">PENGUNGGAH</th>
        </tr>`;

    const bodyFoto = fotoDok.length
        ? fotoDok.map((f, i) => `<tr>
            <td style="${stB}text-align:center;">${i + 1}</td>
            <td style="${stB}">${escHtml(f.kategori)}</td>
            <td style="${stB}">${escHtml(f.keterangan || '-')}</td>
            <td style="${stB}mso-number-format:'\\@';">${escHtml(f.waktu || '-')}</td>
            <td style="${stB}">${escHtml(f.pengunggah || '-')}</td>
        </tr>`).join('')
        : `<tr><td colspan="5" style="${stB}text-align:center;color:#64748b;font-style:italic;">Belum ada foto dokumentasi.</td></tr>`;

    const headDok = `
        <tr>
            <th style="${stHead}">KATEGORI DOKUMENTASI</th>
            <th style="${stHead}text-align:center;">JUMLAH FOTO</th>
            <th style="${stHead}text-align:center;">STATUS</th>
        </tr>`;

    const bodyDok = (D.ringkasan || []).length
        ? D.ringkasan.map(d => `<tr>
            <td style="${stB}">${escHtml(d.kategori)}</td>
            <td style="${stB}text-align:center;">${escHtml(d.jumlah)}</td>
            <td style="${stB}text-align:center;">${d.jumlah > 0 ? 'Tersedia' : 'Belum ada'}</td>
        </tr>`).join('')
        : `<tr><td colspan="3" style="${stB}text-align:center;color:#64748b;">Belum ada data dokumentasi.</td></tr>`;

    const htmlExcel = `<html xmlns:o="urn:schemas-microsoft-com:office:office"
        xmlns:x="urn:schemas-microsoft-com:office:excel"
        xmlns="http://www.w3.org/TR/REC-html40">
    <head>
        <meta charset="UTF-8">
        <!--[if gte mso 9]><xml><x:ExcelWorkbook><x:ExcelWorksheets><x:ExcelWorksheet>
        <x:Name>Laporan Acara</x:Name>
        <x:WorksheetOptions><x:DisplayGridlines/></x:WorksheetOptions>
        </x:ExcelWorksheet></x:ExcelWorksheets></x:ExcelWorkbook></xml><![endif]-->
    </head>
    <body style="font-family:Calibri,Arial,sans-serif;">
        <table style="border-collapse:collapse;width:100%;">
            <tr><td colspan="10" style="${stJudul}">LAPORAN KEGIATAN &amp; DAFTAR HADIR — HADIRACARA UNWAHAS</td></tr>
            <tr><td colspan="10" style="font-size:10.5pt;font-weight:bold;color:#1e293b;padding:2px 0 8px;">
                ${escHtml(A.judul)} (${escHtml(A.kode)})
            </td></tr>

            <tr><td colspan="10" style="${stSub}">A. INFORMASI ACARA</td></tr>
            ${infoRows}

            <tr><td colspan="10" style="${stSub}">B. RINGKASAN KEHADIRAN</td></tr>
            ${ringkasanRows}

            <tr><td colspan="10" style="${stSub}">C. REKAP SESI ABSENSI</td></tr>
            <thead>${headSesi}</thead>
            <tbody>${bodySesi}</tbody>

            <tr><td colspan="10" style="${stSub}">D. DAFTAR HADIR PESERTA</td></tr>
            <thead>${headHadir}</thead>
            <tbody>${bodyHadir}</tbody>

            <tr><td colspan="10" style="${stSub}">E. DOKUMENTASI KEGIATAN</td></tr>
            <thead>${headDok}</thead>
            <tbody>${bodyDok}</tbody>

            <tr><td colspan="10" style="${stSub}">F. DAFTAR FOTO DOKUMENTASI</td></tr>
            <thead>${headFoto}</thead>
            <tbody>${bodyFoto}</tbody>

            <tr><td colspan="10" style="font-size:9pt;color:#475569;padding-top:10px;">
                Dicetak oleh: ${escHtml(LAPORAN.meta.petugas)} &nbsp;|&nbsp; ${escHtml(waktuCetakTeks())}
            </td></tr>
        </table>
    </body>
    </html>`;

    const link = document.createElement('a');
    link.href = 'data:application/vnd.ms-excel;charset=utf-8,' + encodeURIComponent(htmlExcel);
    link.download = namaFileLaporan('xls');
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

/* ------------------------------------------------ TANDA TANGAN DIGITAL */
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
    return { x: clientX - rect.left, y: clientY - rect.top };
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

    canvas.addEventListener('touchstart', e => { e.preventDefault(); mulai(e); }, { passive: false });
    canvas.addEventListener('touchmove', e => { e.preventDefault(); gerak(e); }, { passive: false });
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

/* ------------------------------------------------------- NOMOR WHATSAPP */
function rapikanNoHp(input) {
    if (!input) return;
    let v = String(input.value || '').replace(/[\s\-\.\(\)]/g, '');
    if (v === '') {
        input.value = '';
        return;
    }
    if (v.startsWith('+62')) {
        input.value = '+62' + v.slice(3);
    } else if (v.startsWith('62')) {
        input.value = '+62' + v.slice(2);
    } else if (v.startsWith('8')) {
        input.value = '0' + v;
    } else {
        input.value = v;
    }
}

function noHpValidClient(nilai) {
    const bersih = String(nilai || '').replace(/[\s\-\.\(\)]/g, '');
    if (!/^\+?[0-9]{8,17}$/.test(bersih)) return false;

    const digit = bersih.replace(/^\+/, '');
    let nasional = '';
    if (digit.startsWith('62')) {
        nasional = digit.slice(2);
    } else if (digit.startsWith('0')) {
        nasional = digit.slice(1);
    } else if (digit.startsWith('8')) {
        nasional = digit;
    } else {
        return false;
    }
    return /^8[0-9]{7,12}$/.test(nasional);
}

function kirimAbsensiManual() {
    const hp = document.getElementById('inputNoHpManual');
    rapikanNoHp(hp);

    if (hp && !noHpValidClient(hp.value)) {
        alert('Nomor HP / WhatsApp wajib diawali 08 atau +62 dan hanya berisi angka. Contoh: 081234567890.');
        hp.focus();
        return false;
    }

    lampirkanTandaTangan();
    return true;
}

/* --------------------------------------------- PREVIEW DOKUMENTASI */
function validasiPreviewDokumentasi(input, kategori) {
    const maxFoto = <?= (int) FOTO_MAX_FILES ?>;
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

    const maxBytes = <?= (int) FOTO_MAX_BYTE ?>;
    const allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
    const fileInvalid = files.find(file => !allowedTypes.includes(file.type) || file.size > maxBytes);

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

/* -------------------------------------------------------- MODAL TTD */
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
    document.getElementById('modalLihatTtd')?.classList.add('hidden');
}

/* ------------------------------------------------ PENCARIAN DAFTAR HADIR */
(function initCariDaftarHadir() {
    const inp = document.getElementById('cariDaftarHadirTabel');
    const rows = document.querySelectorAll('#tabelDaftarHadirAcara tbody tr.dh-row');
    if (!inp || !rows.length) return;

    inp.addEventListener('input', function () {
        const q = inp.value.trim().toLowerCase();
        rows.forEach(row => {
            row.style.display = (!q || row.textContent.toLowerCase().includes(q)) ? '' : 'none';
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
