<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$operatorId = (int) ($_SESSION['user_id'] ?? 0);
$pageTitle  = 'Kelola Acara';
$activeNav  = 'acara';
$subLabel   = 'Buat, ubah, dan kelola acara UNWAHAS (pengisian sesi bersifat opsional)';

$flash    = null;
$editData = null;
$editSesi = [];

function catatLogAcara(mysqli $koneksi, int $userId, string $aksi, string $deskripsi): void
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

function normalisasiDatetime(?string $val, string $fallback): string
{
    $raw = trim((string) $val);
    if ($raw === '') {
        return $fallback;
    }
    $raw = str_replace('T', ' ', $raw);
    if (strlen($raw) === 16) {
        $raw .= ':00';
    }
    $ts = strtotime($raw);
    return $ts ? date('Y-m-d H:i:s', $ts) : $fallback;
}

function simpanSesiOpsional(mysqli $koneksi, int $acaraId, array $sesiNames, array $sesiBukanya, array $sesiTutupnya, string $tglMulai, string $tglSelesai): int
{
    $tersimpan = 0;
    $maxLen    = max(count($sesiNames), count($sesiBukanya), count($sesiTutupnya));

    for ($i = 0; $i < $maxLen; $i++) {
        $namaSesi = trim((string) ($sesiNames[$i] ?? ''));
        $rawBuka  = trim((string) ($sesiBukanya[$i] ?? ''));
        $rawTutup = trim((string) ($sesiTutupnya[$i] ?? ''));

        // Lewati baris sesi yang benar-benar kosong (karena sesi opsional)
        if ($namaSesi === '' && $rawBuka === '' && $rawTutup === '') {
            continue;
        }

        if ($namaSesi === '') {
            $namaSesi = 'Sesi ' . ($tersimpan + 1);
        }

        $wBuka  = normalisasiDatetime($rawBuka, $tglMulai);
        $wTutup = normalisasiDatetime($rawTutup, $tglSelesai);
        $isOpen = 1;

        $stmtS = mysqli_prepare(
            $koneksi,
            "INSERT INTO sesi_absensi (acara_id, nama_sesi, waktu_buka, waktu_tutup, is_open) VALUES (?, ?, ?, ?, ?)"
        );
        if ($stmtS) {
            mysqli_stmt_bind_param($stmtS, 'isssi', $acaraId, $namaSesi, $wBuka, $wTutup, $isOpen);
            if (mysqli_stmt_execute($stmtS)) {
                $tersimpan++;
            }
            mysqli_stmt_close($stmtS);
        }
    }

    return $tersimpan;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = $_POST['aksi'] ?? '';

    if ($aksi === 'simpan_acara') {
        $acaraEditId  = (int) ($_POST['acara_id'] ?? 0);
        $judul        = trim($_POST['judul'] ?? '');
        $deskripsi    = trim($_POST['deskripsi'] ?? '');
        $kategori     = trim($_POST['kategori'] ?? '');
        $penyelenggara = trim($_POST['penyelenggara'] ?? '');
        $fakultas     = trim($_POST['fakultas'] ?? '');
        $programStudi = trim($_POST['program_studi'] ?? '');
        $lokasi       = trim($_POST['lokasi'] ?? '');
        $tglMulaiRaw  = trim($_POST['tanggal_mulai'] ?? '');
        $tglSelesaiRaw = trim($_POST['tanggal_selesai'] ?? '');
        $kuota        = max(0, (int) ($_POST['kuota'] ?? 0));
        $status       = $_POST['status'] ?? 'pendaftaran_dibuka';

        $allowedStatus = [
            'draft',
            'pendaftaran_dibuka',
            'pendaftaran_ditutup',
            'sedang_berlangsung',
            'selesai',
            'dibatalkan',
        ];
        if (!in_array($status, $allowedStatus, true)) {
            $status = 'pendaftaran_dibuka';
        }

        $tglMulai   = normalisasiDatetime($tglMulaiRaw, date('Y-m-d H:i:s'));
        $tglSelesai = normalisasiDatetime($tglSelesaiRaw, date('Y-m-d H:i:s', strtotime($tglMulai) + 14400));

        $sesiNames   = $_POST['sesi_nama'] ?? [];
        $sesiBukanya = $_POST['sesi_buka'] ?? [];
        $sesiTutupnya = $_POST['sesi_tutup'] ?? [];

        if ($judul === '' || $lokasi === '') {
            $flash = ['type' => 'error', 'text' => 'Judul acara dan lokasi wajib diisi.'];
        } else {
            $deskVal   = $deskripsi !== '' ? $deskripsi : null;
            $katVal    = $kategori !== '' ? $kategori : null;
            $penyVal   = $penyelenggara !== '' ? $penyelenggara : null;
            $fakVal    = $fakultas !== '' ? $fakultas : null;
            $prodiVal  = $programStudi !== '' ? $programStudi : null;
            $adminRef  = $operatorId > 0 ? $operatorId : 1;

            if ($acaraEditId > 0) {
                $stmtUpd = mysqli_prepare(
                    $koneksi,
                    "UPDATE acara
                     SET judul = ?, deskripsi = ?, kategori = ?, penyelenggara = ?, fakultas = ?, program_studi = ?,
                         lokasi = ?, tanggal_mulai = ?, tanggal_selesai = ?, kuota = ?, status = ?
                     WHERE id = ?"
                );
                if ($stmtUpd) {
                    mysqli_stmt_bind_param(
                        $stmtUpd,
                        'sssssssssisi',
                        $judul,
                        $deskVal,
                        $katVal,
                        $penyVal,
                        $fakVal,
                        $prodiVal,
                        $lokasi,
                        $tglMulai,
                        $tglSelesai,
                        $kuota,
                        $status,
                        $acaraEditId
                    );
                    if (mysqli_stmt_execute($stmtUpd)) {
                        // Jika ada input sesi baru di form edit, tambahkan sesi opsional tersebut
                        $jmlSesiBaru = simpanSesiOpsional(
                            $koneksi,
                            $acaraEditId,
                            is_array($sesiNames) ? $sesiNames : [],
                            is_array($sesiBukanya) ? $sesiBukanya : [],
                            is_array($sesiTutupnya) ? $sesiTutupnya : [],
                            $tglMulai,
                            $tglSelesai
                        );
                        catatLogAcara($koneksi, $operatorId, 'UPDATE_ACARA', "Memperbarui acara #{$acaraEditId} ({$judul})");
                        $msg = "Acara \"{$judul}\" berhasil diperbarui.";
                        if ($jmlSesiBaru > 0) {
                            $msg .= " ({$jmlSesiBaru} sesi ditambahkan)";
                        }
                        $flash = ['type' => 'success', 'text' => $msg];
                    } else {
                        $flash = ['type' => 'error', 'text' => 'Gagal memperbarui acara.'];
                    }
                    mysqli_stmt_close($stmtUpd);
                }
            } else {
                $stmtIns = mysqli_prepare(
                    $koneksi,
                    "INSERT INTO acara
                        (admin_id, judul, deskripsi, kategori, penyelenggara, fakultas, program_studi, lokasi, tanggal_mulai, tanggal_selesai, kuota, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                if ($stmtIns) {
                    mysqli_stmt_bind_param(
                        $stmtIns,
                        'isssssssssis',
                        $adminRef,
                        $judul,
                        $deskVal,
                        $katVal,
                        $penyVal,
                        $fakVal,
                        $prodiVal,
                        $lokasi,
                        $tglMulai,
                        $tglSelesai,
                        $kuota,
                        $status
                    );
                    if (mysqli_stmt_execute($stmtIns)) {
                        $newAcaraId = (int) mysqli_insert_id($koneksi);
                        // Sesi bersifat opsional: hanya insert jika ada sesi yang diisi
                        $jmlSesi = simpanSesiOpsional(
                            $koneksi,
                            $newAcaraId,
                            is_array($sesiNames) ? $sesiNames : [],
                            is_array($sesiBukanya) ? $sesiBukanya : [],
                            is_array($sesiTutupnya) ? $sesiTutupnya : [],
                            $tglMulai,
                            $tglSelesai
                        );
                        catatLogAcara($koneksi, $operatorId, 'CREATE_ACARA', "Membuat acara #{$newAcaraId} ({$judul}) dengan {$jmlSesi} sesi");
                        $flash = [
                            'type' => 'success',
                            'text' => $jmlSesi > 0
                                ? "Acara \"{$judul}\" berhasil dibuat dengan {$jmlSesi} sesi."
                                : "Acara \"{$judul}\" berhasil dibuat (tanpa sesi / opsional)."
                        ];
                    } else {
                        $flash = ['type' => 'error', 'text' => 'Gagal menyimpan acara baru.'];
                    }
                    mysqli_stmt_close($stmtIns);
                }
            }
        }
    } elseif ($aksi === 'hapus_acara') {
        $delId = (int) ($_POST['acara_id'] ?? 0);
        if ($delId > 0) {
            $stmtDel = mysqli_prepare($koneksi, "DELETE FROM acara WHERE id = ?");
            if ($stmtDel) {
                mysqli_stmt_bind_param($stmtDel, 'i', $delId);
                if (mysqli_stmt_execute($stmtDel)) {
                    catatLogAcara($koneksi, $operatorId, 'DELETE_ACARA', "Menghapus acara #{$delId}");
                    $flash = ['type' => 'success', 'text' => 'Acara berhasil dihapus.'];
                } else {
                    $flash = ['type' => 'error', 'text' => 'Acara tidak dapat dihapus karena masih berelasi dengan data lain.'];
                }
                mysqli_stmt_close($stmtDel);
            }
        }
    } elseif ($aksi === 'hapus_sesi') {
        $sesiDelId = (int) ($_POST['sesi_id'] ?? 0);
        $acaraRef  = (int) ($_POST['acara_id'] ?? 0);
        if ($sesiDelId > 0) {
            $stmtSD = mysqli_prepare($koneksi, "DELETE FROM sesi_absensi WHERE id = ?");
            if ($stmtSD) {
                mysqli_stmt_bind_param($stmtSD, 'i', $sesiDelId);
                if (mysqli_stmt_execute($stmtSD)) {
                    $flash = ['type' => 'success', 'text' => 'Sesi absensi dihapus.'];
                }
                mysqli_stmt_close($stmtSD);
            }
        }
        if ($acaraRef > 0) {
            header("Location: acara.php?edit=" . $acaraRef);
            exit;
        }
    }
}

// Mode edit acara
$editId = (int) ($_GET['edit'] ?? 0);
if ($editId > 0) {
    $stmtE = mysqli_prepare($koneksi, "SELECT * FROM acara WHERE id = ? LIMIT 1");
    if ($stmtE) {
        mysqli_stmt_bind_param($stmtE, 'i', $editId);
        mysqli_stmt_execute($stmtE);
        $editData = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtE)) ?: null;
        mysqli_stmt_close($stmtE);
    }
    if ($editData) {
        $stmtES = mysqli_prepare($koneksi, "SELECT * FROM sesi_absensi WHERE acara_id = ? ORDER BY id ASC");
        if ($stmtES) {
            mysqli_stmt_bind_param($stmtES, 'i', $editId);
            mysqli_stmt_execute($stmtES);
            $resES = mysqli_stmt_get_result($stmtES);
            while ($sr = mysqli_fetch_assoc($resES)) {
                $editSesi[] = $sr;
            }
            mysqli_stmt_close($stmtES);
        }
    }
}

// Daftar acara beserta jumlah sesi yang sudah dibuat
$acaraList = [];
$sqlList = "
    SELECT
        a.*,
        COUNT(DISTINCT sa.id) AS jml_sesi
    FROM acara a
    LEFT JOIN sesi_absensi sa ON sa.acara_id = a.id
    GROUP BY a.id
    ORDER BY a.id DESC
";
if ($resL = mysqli_query($koneksi, $sqlList)) {
    while ($rowL = mysqli_fetch_assoc($resL)) {
        $acaraList[] = $rowL;
    }
}

require_once __DIR__ . '/../header.php';
?>

<?php if ($flash): ?>
    <?php
    $fType  = $flash['type'] ?? 'success';
    $fClass = $fType === 'success'
        ? 'bg-emerald-50 border-emerald-200 text-emerald-900'
        : 'bg-rose-50 border-rose-200 text-rose-800';
    ?>
    <div class="mb-4 px-4 py-3 rounded-xl border text-xs sm:text-sm font-semibold <?= $fClass ?>">
        <?= htmlspecialchars($flash['text'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<div class="grid grid-cols-1 xl:grid-cols-12 gap-5">
    <!-- FORM BUAT / EDIT ACARA (SESI BERSIFAT OPSIONAL) -->
    <div class="xl:col-span-5 bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-2xs h-fit">
        <div class="flex items-center justify-between gap-2 mb-4">
            <div>
                <h2 class="text-base sm:text-lg font-extrabold text-slate-900">
                    <?= $editData ? 'Edit Acara #' . (int) $editData['id'] : 'Buat Acara Baru' ?>
                </h2>
                <p class="text-xs text-slate-500">Sesi absensi boleh dikosongkan atau ditambah sesuai kebutuhan</p>
            </div>
            <?php if ($editData): ?>
                <a href="acara.php" class="text-xs font-bold text-slate-500 hover:text-slate-800">
                    Batal Edit
                </a>
            <?php endif; ?>
        </div>

        <form method="POST" action="acara.php<?= $editData ? '?edit=' . (int) $editData['id'] : '' ?>" class="space-y-3.5">
            <input type="hidden" name="aksi" value="simpan_acara">
            <input type="hidden" name="acara_id" value="<?= $editData ? (int) $editData['id'] : 0 ?>">

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Judul Acara *</label>
                <input type="text" name="judul" required
                       value="<?= htmlspecialchars($editData['judul'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="cth: Seminar Nasional UNWAHAS"
                       class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Kategori</label>
                    <input type="text" name="kategori"
                           value="<?= htmlspecialchars($editData['kategori'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="cth: Seminar, Workshop"
                           class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Fakultas</label>
                    <input type="text" name="fakultas"
                           value="<?= htmlspecialchars($editData['fakultas'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="cth: Fakultas Teknik"
                           class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Program Studi</label>
                    <input type="text" name="program_studi"
                           value="<?= htmlspecialchars($editData['program_studi'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="cth: Teknik Informatika"
                           class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Penyelenggara</label>
                    <input type="text" name="penyelenggara"
                           value="<?= htmlspecialchars($editData['penyelenggara'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="cth: BEM / Panitia"
                           class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Lokasi *</label>
                <input type="text" name="lokasi" required
                       value="<?= htmlspecialchars($editData['lokasi'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="cth: Auditorium UNWAHAS"
                       class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Tanggal & Jam Mulai</label>
                    <input type="datetime-local" name="tanggal_mulai"
                           value="<?= !empty($editData['tanggal_mulai']) ? date('Y-m-d\TH:i', strtotime($editData['tanggal_mulai'])) : date('Y-m-d\T08:00') ?>"
                           class="w-full px-3 py-2 text-xs sm:text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Tanggal & Jam Selesai</label>
                    <input type="datetime-local" name="tanggal_selesai"
                           value="<?= !empty($editData['tanggal_selesai']) ? date('Y-m-d\TH:i', strtotime($editData['tanggal_selesai'])) : date('Y-m-d\T12:00') ?>"
                           class="w-full px-3 py-2 text-xs sm:text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Kuota</label>
                    <input type="number" min="0" name="kuota"
                           value="<?= (int) ($editData['kuota'] ?? 0) ?>"
                           class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Status Acara</label>
                    <select name="status"
                            class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
                        <?php
                        $stOptions = [
                            'draft'               => 'Draft',
                            'pendaftaran_dibuka'  => 'Pendaftaran Dibuka',
                            'pendaftaran_ditutup' => 'Pendaftaran Ditutup',
                            'sedang_berlangsung'  => 'Sedang Berlangsung',
                            'selesai'             => 'Selesai',
                            'dibatalkan'          => 'Dibatalkan',
                        ];
                        $curSt = $editData['status'] ?? 'pendaftaran_dibuka';
                        foreach ($stOptions as $kSt => $lblSt):
                        ?>
                            <option value="<?= $kSt ?>" <?= $curSt === $kSt ? 'selected' : '' ?>><?= $lblSt ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Deskripsi</label>
                <textarea name="deskripsi" rows="2" placeholder="Deskripsi singkat acara (opsional)"
                          class="w-full px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600"><?= htmlspecialchars($editData['deskripsi'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
            </div>

            <!-- BAGIAN SESI ABSENSI: OPSIONAL & BISA DITAMBAH -->
            <div class="rounded-2xl border border-emerald-200/80 bg-emerald-50/40 p-3.5 sm:p-4">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                    <div>
                        <span class="text-xs font-extrabold text-emerald-950">Sesi Absensi (Opsional)</span>
                        <p class="text-[11px] text-slate-500">Boleh tidak diisi. Klik "+ Tambah Sesi" jika ingin membuat sesi.</p>
                    </div>
                    <button type="button" onclick="tambahBarisSesi()"
                            class="px-3 py-1.5 rounded-xl bg-white hover:bg-emerald-100 border border-emerald-300 text-emerald-900 text-xs font-bold transition cursor-pointer">
                        + Tambah Sesi
                    </button>
                </div>

                <?php if ($editData && !empty($editSesi)): ?>
                    <div class="mb-3 space-y-1.5">
                        <div class="text-[11px] font-bold text-slate-600">Sesi tersimpan saat ini:</div>
                        <?php foreach ($editSesi as $es): ?>
                            <div class="flex items-center justify-between gap-2 px-3 py-2 rounded-xl bg-white border border-slate-200 text-xs">
                                <div class="min-w-0">
                                    <span class="font-bold text-slate-800"><?= htmlspecialchars($es['nama_sesi'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="text-[11px] text-slate-500 block sm:inline">
                                        (<?= htmlspecialchars(date('d/m H:i', strtotime($es['waktu_buka'])), ENT_QUOTES, 'UTF-8') ?> - <?= htmlspecialchars(date('H:i', strtotime($es['waktu_tutup'])), ENT_QUOTES, 'UTF-8') ?>)
                                    </span>
                                </div>
                                <form method="POST" action="" class="inline" onsubmit="return confirm('Hapus sesi ini?');">
                                    <input type="hidden" name="aksi" value="hapus_sesi">
                                    <input type="hidden" name="sesi_id" value="<?= (int) $es['id'] ?>">
                                    <input type="hidden" name="acara_id" value="<?= (int) $editData['id'] ?>">
                                    <button type="submit" class="px-2 py-0.5 rounded bg-rose-50 hover:bg-rose-100 text-rose-700 text-[11px] font-bold cursor-pointer">
                                        Hapus
                                    </button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div id="daftar-sesi-dinamis" class="space-y-2.5"></div>
            </div>

            <button type="submit"
                    class="w-full py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition cursor-pointer">
                <?= $editData ? 'Simpan Perubahan Acara' : 'Simpan Acara' ?>
            </button>
        </form>
    </div>

    <!-- DAFTAR ACARA -->
    <div class="xl:col-span-7 bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-2xs h-fit">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
            <div>
                <h2 class="text-base sm:text-lg font-extrabold text-slate-900">Daftar Acara</h2>
                <p class="text-xs text-slate-500">Total <?= count($acaraList) ?> acara tercatat</p>
            </div>
            <input type="text" id="cariAcaraTabel" onkeyup="filterTabelAcara()"
                   placeholder="Cari judul, lokasi, status..."
                   class="w-full sm:w-60 px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
        </div>

        <div class="overflow-x-auto -mx-4 sm:mx-0">
            <div class="inline-block min-w-full align-middle px-4 sm:px-0">
                <table id="tabelAcaraAdmin" class="w-full text-left border-collapse text-xs sm:text-sm">
                    <thead>
                        <tr class="border-b border-slate-200 text-[11px] uppercase text-slate-500 bg-slate-50/80">
                            <th class="py-3 px-3">Acara</th>
                            <th class="py-3 px-3">Jadwal & Lokasi</th>
                            <th class="py-3 px-3">Sesi</th>
                            <th class="py-3 px-3">Status</th>
                            <th class="py-3 px-3 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php if (empty($acaraList)): ?>
                            <tr>
                                <td colspan="5" class="py-7 px-4 text-center text-slate-500">Belum ada acara.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($acaraList as $rowA): ?>
                                <?php
                                $aid     = (int) $rowA['id'];
                                $jmlSesi = (int) ($rowA['jml_sesi'] ?? 0);
                                ?>
                                <tr class="hover:bg-slate-50/70 transition">
                                    <td class="py-3 px-3">
                                        <div class="font-bold text-slate-900"><?= htmlspecialchars($rowA['judul'], ENT_QUOTES, 'UTF-8') ?></div>
                                        <div class="text-[11px] text-slate-500">
                                            <?= htmlspecialchars($rowA['kategori'] ?: ($rowA['fakultas'] ?: 'Umum'), ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                    </td>
                                    <td class="py-3 px-3 text-slate-600">
                                        <div class="text-xs font-medium text-slate-700">
                                            <?= !empty($rowA['tanggal_mulai']) ? date('d M Y H:i', strtotime($rowA['tanggal_mulai'])) : '-' ?>
                                        </div>
                                        <div class="text-[11px] text-slate-500 truncate max-w-[180px]">
                                            <?= htmlspecialchars($rowA['lokasi'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                    </td>
                                    <td class="py-3 px-3 whitespace-nowrap">
                                        <?php if ($jmlSesi > 0): ?>
                                            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200/80">
                                                <?= $jmlSesi ?> Sesi
                                            </span>
                                        <?php else: ?>
                                            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-slate-100 text-slate-500">
                                                Tanpa Sesi
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="py-3 px-3 whitespace-nowrap">
                                        <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-slate-100 text-slate-700">
                                            <?= htmlspecialchars($rowA['status'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    </td>
                                    <td class="py-3 px-3 text-right whitespace-nowrap">
                                        <div class="inline-flex items-center gap-1.5">
                                            <a href="scan_absensi.php?acara_id=<?= $aid ?>&tab=scan"
                                               class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 text-xs font-bold transition">
                                                Scan
                                            </a>
                                            <a href="?edit=<?= $aid ?>"
                                               class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold transition">
                                                Edit
                                            </a>
                                            <form method="POST" action="" class="inline" onsubmit="return confirm('Hapus acara ini?');">
                                                <input type="hidden" name="aksi" value="hapus_acara">
                                                <input type="hidden" name="acara_id" value="<?= $aid ?>">
                                                <button type="submit"
                                                        class="px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-semibold transition cursor-pointer">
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
</div>

<script>
let counterSesi = 0;

function tambahBarisSesi(namaDefault = '', bukaDefault = '', tutupDefault = '') {
    const container = document.getElementById('daftar-sesi-dinamis');
    if (!container) return;

    counterSesi++;
    const idx = counterSesi;
    const div = document.createElement('div');
    div.className = 'p-3 rounded-xl bg-white border border-slate-200 space-y-2';
    div.innerHTML = `
        <div class="flex items-center justify-between gap-2">
            <span class="text-[11px] font-extrabold text-emerald-800">Sesi Baru #${idx} (Opsional)</span>
            <button type="button" onclick="this.closest('div.p-3').remove()" class="text-[11px] font-bold text-rose-600 hover:underline cursor-pointer">
                Hapus Baris
            </button>
        </div>
        <input type="text" name="sesi_nama[]" value="${namaDefault.replace(/"/g, '&quot;')}"
               placeholder="Nama sesi (opsional, cth: Sesi Pagi)"
               class="w-full px-3 py-1.5 text-xs sm:text-sm rounded-lg border border-slate-200 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
            <div>
                <label class="block text-[10px] font-semibold text-slate-500 mb-0.5">Waktu Buka (Opsional)</label>
                <input type="datetime-local" name="sesi_buka[]" value="${bukaDefault}"
                       class="w-full px-2.5 py-1.5 text-xs rounded-lg border border-slate-200 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
            </div>
            <div>
                <label class="block text-[10px] font-semibold text-slate-500 mb-0.5">Waktu Tutup (Opsional)</label>
                <input type="datetime-local" name="sesi_tutup[]" value="${tutupDefault}"
                       class="w-full px-2.5 py-1.5 text-xs rounded-lg border border-slate-200 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
            </div>
        </div>
    `;
    container.appendChild(div);
}

function filterTabelAcara() {
    const q = (document.getElementById('cariAcaraTabel')?.value || '').toLowerCase();
    const rows = document.querySelectorAll('#tabelAcaraAdmin tbody tr');
    rows.forEach(row => {
        if (row.children.length === 1) return;
        row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
}
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
