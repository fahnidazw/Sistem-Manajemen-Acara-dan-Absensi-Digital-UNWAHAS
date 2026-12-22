<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin', 'petugas']);

$role       = $_SESSION['role'] ?? 'petugas';
$acaraId    = (int) ($_GET['acara_id'] ?? 0);
$activeTab  = $_GET['tab'] ?? 'ringkasan';
if (!in_array($activeTab, ['ringkasan', 'hadir', 'dokumentasi'], true)) {
    $activeTab = 'ringkasan';
}

$pageTitle = $acaraId > 0 ? 'Detail Acara Selesai' : 'Riwayat Acara Selesai';
$activeNav = 'riwayat';
$subLabel  = $acaraId > 0
    ? 'Ringkasan acara yang telah selesai, daftar peserta hadir, dan dokumentasi kegiatan'
    : 'Lihat acara-acara sebelumnya yang sudah selesai beserta rekap kehadiran dan dokumentasinya';

function adaKolomTtdRiwayat(mysqli $koneksi): bool
{
    $res = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE 'tanda_tangan'");
    return $res && mysqli_num_rows($res) > 0;
}

function adaTabelDokRiwayat(mysqli $koneksi): bool
{
    $res = mysqli_query($koneksi, "SHOW TABLES LIKE 'dokumentasi'");
    return $res && mysqli_num_rows($res) > 0;
}

function renderLaporanSpreadsheetHtml(array $detailAcara, array $daftarHadir, bool $autoPrint = false): string
{
    $judulAcara    = htmlspecialchars($detailAcara['judul'] ?? '-', ENT_QUOTES, 'UTF-8');
    $lokasiAcara   = htmlspecialchars($detailAcara['lokasi'] ?? '-', ENT_QUOTES, 'UTF-8');
    $penyelenggara = htmlspecialchars($detailAcara['penyelenggara'] ?? '-', ENT_QUOTES, 'UTF-8');
    $tglMulai      = !empty($detailAcara['tanggal_mulai']) ? date('d M Y H:i', strtotime($detailAcara['tanggal_mulai'])) : '-';
    $tglSelesai    = !empty($detailAcara['tanggal_selesai']) ? date('d M Y H:i', strtotime($detailAcara['tanggal_selesai'])) : '-';
    $totalHadir    = count($daftarHadir);

    $html = "<!DOCTYPE html><html><head><meta charset=\"UTF-8\">";
    $html .= "<title>Laporan Daftar Hadir - {$judulAcara}</title>";
    $html .= "<style>
        body { font-family: Calibri, Arial, sans-serif; color: #0f172a; margin: 24px; background: #ffffff; }
        .sheet-wrap { max-width: 960px; margin: 0 auto; }
        .data-table { border-collapse: collapse; width: 100%; font-size: 10.5pt; }
        .title-cell { font-size: 15pt; font-weight: bold; color: #065f46; text-align: center; padding: 8px 6px 2px 6px; }
        .subtitle-cell { font-size: 10pt; color: #475569; text-align: center; padding: 2px 6px 12px 6px; }
        .meta-cell-lbl { font-weight: bold; color: #0f172a; padding: 3px 6px 3px 0; width: 130px; }
        .meta-cell-val { color: #1e293b; padding: 3px 6px; }
        .spacer-row td { height: 10px; border: none; }
        .data-table th.col-hdr {
            background-color: #047857;
            color: #ffffff;
            font-weight: bold;
            border: 1px solid #065f46;
            padding: 8px 10px;
            text-align: left;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .data-table th.col-hdr.center { text-align: center; }
        .data-table td.cell-item {
            border: 1px solid #cbd5e1;
            padding: 7px 10px;
            vertical-align: middle;
        }
        .data-table td.center { text-align: center; }
        .data-table td.nim-col { mso-number-format: '\\@'; text-align: left; font-family: Consolas, monospace; }
        .data-table tr.zebra td.cell-item { background-color: #f8fafc; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .badge-qr { background-color: #ecfdf5; color: #065f46; font-weight: bold; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .badge-man { background-color: #f1f5f9; color: #334155; font-weight: bold; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .footer-note { margin-top: 12px; font-size: 9pt; color: #64748b; text-align: left; }
        .print-toolbar { margin-bottom: 16px; display: flex; gap: 8px; justify-content: flex-end; }
        .btn-p { background: #047857; color: #fff; border: 0; padding: 8px 14px; border-radius: 8px; font-weight: bold; cursor: pointer; font-size: 12px; }
        .btn-c { background: #e2e8f0; color: #1e293b; border: 0; padding: 8px 14px; border-radius: 8px; font-weight: bold; cursor: pointer; font-size: 12px; }
        @media print {
            body { margin: 12px; }
            .no-print-bar { display: none !important; }
            @page { size: A4 portrait; margin: 12mm; }
        }
    </style></head><body><div class=\"sheet-wrap\">";

    if ($autoPrint) {
        $html .= "<div class=\"print-toolbar no-print-bar\">
            <button type=\"button\" class=\"btn-p\" onclick=\"window.print()\">Cetak / Simpan PDF</button>
            <button type=\"button\" class=\"btn-c\" onclick=\"window.close()\">Tutup</button>
        </div>";
    }

    $html .= "<table class=\"data-table\">";
    $html .= "<tr><td colspan=\"6\" class=\"title-cell\">LAPORAN DAFTAR HADIR ACARA — UNWAHAS</td></tr>";
    $html .= "<tr><td colspan=\"6\" class=\"subtitle-cell\">Rekapitulasi Kehadiran Peserta Acara yang Telah Selesai</td></tr>";
    $html .= "<tr><td class=\"meta-cell-lbl\">Nama Acara</td><td colspan=\"5\" class=\"meta-cell-val\">: {$judulAcara}</td></tr>";
    $html .= "<tr><td class=\"meta-cell-lbl\">Pelaksanaan</td><td colspan=\"5\" class=\"meta-cell-val\">: " . htmlspecialchars($tglMulai, ENT_QUOTES, 'UTF-8') . " s/d " . htmlspecialchars($tglSelesai, ENT_QUOTES, 'UTF-8') . "</td></tr>";
    $html .= "<tr><td class=\"meta-cell-lbl\">Lokasi</td><td colspan=\"5\" class=\"meta-cell-val\">: {$lokasiAcara}</td></tr>";
    $html .= "<tr><td class=\"meta-cell-lbl\">Penyelenggara</td><td colspan=\"5\" class=\"meta-cell-val\">: {$penyelenggara}</td></tr>";
    $html .= "<tr><td class=\"meta-cell-lbl\">Total Hadir</td><td colspan=\"5\" class=\"meta-cell-val\">: <strong>{$totalHadir} Peserta</strong></td></tr>";
    $html .= "<tr class=\"spacer-row\"><td colspan=\"6\"></td></tr>";

    $html .= "<thead><tr>
                <th class=\"col-hdr center\" style=\"width:50px;\">No</th>
                <th class=\"col-hdr\" style=\"width:140px;\">NIM / ID</th>
                <th class=\"col-hdr\" style=\"width:220px;\">Nama Peserta</th>
                <th class=\"col-hdr\" style=\"width:210px;\">Instansi / Prodi</th>
                <th class=\"col-hdr center\" style=\"width:130px;\">Metode</th>
                <th class=\"col-hdr center\" style=\"width:90px;\">Waktu</th>
              </tr></thead><tbody>";

    if (empty($daftarHadir)) {
        $html .= "<tr><td colspan=\"6\" class=\"cell-item center\">Belum ada peserta hadir pada acara ini.</td></tr>";
    } else {
        $noE = 1;
        foreach ($daftarHadir as $idx => $hd) {
            $metVal   = $hd['metode'] ?? 'manual';
            $metLabel = match ($metVal) {
                'barcode_ktm' => 'Barcode KTM',
                'qr_code'     => 'QR Code',
                default       => 'Manual',
            };
            $metCls   = $metVal === 'manual' ? 'badge-man' : 'badge-qr';
            $jamTxt   = !empty($hd['waktu_checkin']) ? date('H:i', strtotime($hd['waktu_checkin'])) : '-';
            $rowCls   = ($idx % 2 === 1) ? ' class="zebra"' : '';

            $html .= "<tr{$rowCls}>";
            $html .= "<td class=\"cell-item center\">" . ($noE++) . "</td>";
            $html .= "<td class=\"cell-item nim-col\">" . htmlspecialchars($hd['nim_nik'] ?: '-', ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "<td class=\"cell-item\">" . htmlspecialchars($hd['nama_peserta'] ?: '-', ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "<td class=\"cell-item\">" . htmlspecialchars($hd['instansi_prodi'] ?: '-', ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "<td class=\"cell-item center {$metCls}\">" . htmlspecialchars($metLabel, ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "<td class=\"cell-item center\">" . htmlspecialchars($jamTxt, ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "</tr>";
        }
    }

    $html .= "</tbody></table>";
    $html .= "<div class=\"footer-note\">Dicetak pada: " . htmlspecialchars(date('d M Y H:i:s'), ENT_QUOTES, 'UTF-8') . "</div>";
    $html .= "</div>";

    if ($autoPrint) {
        $html .= "<script>window.addEventListener('load', function(){ setTimeout(function(){ window.print(); }, 200); });</script>";
    }

    $html .= "</body></html>";
    return $html;
}

$hasTtd      = adaKolomTtdRiwayat($koneksi);
$hasDokTable = adaTabelDokRiwayat($koneksi);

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

$riwayatList  = [];
$kategoriList = [];
$daftarHadir  = [];
$daftarDok    = [];
$jmlPendaftar = 0;

if (!$detailAcara) {
    $dokJoin   = $hasDokTable
        ? "LEFT JOIN (SELECT acara_id, COUNT(*) AS jml_foto FROM dokumentasi GROUP BY acara_id) dk ON dk.acara_id = a.id"
        : "";
    $dokSelect = $hasDokTable ? "COALESCE(dk.jml_foto, 0)" : "0";

    $sqlRiwayat = "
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
            COUNT(DISTINCT p.id) AS jml_pendaftar,
            COUNT(DISTINCT CASE WHEN ab.status_kehadiran IN ('hadir', 'koreksi') THEN ab.id END) AS jml_hadir,
            {$dokSelect} AS jml_foto
        FROM acara a
        LEFT JOIN pendaftaran p ON p.acara_id = a.id
        LEFT JOIN sesi_absensi sa ON sa.acara_id = a.id
        LEFT JOIN absensi ab ON ab.sesi_absensi_id = sa.id AND ab.pendaftaran_id = p.id
        {$dokJoin}
        WHERE a.status = 'selesai'
        GROUP BY a.id
        ORDER BY a.tanggal_selesai DESC, a.tanggal_mulai DESC, a.id DESC
    ";
    if ($resR = mysqli_query($koneksi, $sqlRiwayat)) {
        while ($rowR = mysqli_fetch_assoc($resR)) {
            $riwayatList[] = $rowR;
        }
    }

    $katSet = [];
    foreach ($riwayatList as $itemR) {
        $kat = trim((string) ($itemR['kategori'] ?? '')) ?: (trim((string) ($itemR['fakultas'] ?? '')) ?: 'Umum');
        $katSet[$kat] = true;
    }
    $kategoriList = array_keys($katSet);
} else {
    $stmtP = mysqli_prepare($koneksi, "SELECT COUNT(*) AS total_p FROM pendaftaran WHERE acara_id = ?");
    if ($stmtP) {
        mysqli_stmt_bind_param($stmtP, 'i', $acaraId);
        mysqli_stmt_execute($stmtP);
        $pRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtP));
        $jmlPendaftar = (int) ($pRow['total_p'] ?? 0);
        mysqli_stmt_close($stmtP);
    }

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
         ORDER BY ab.waktu_checkin ASC, ab.id ASC"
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

    // Export Excel (.xls) dengan judul rata tengah & format rapi
    if (isset($_GET['export']) && $_GET['export'] === 'excel') {
        $filename = 'laporan_hadir_acara_' . $acaraId . '_' . date('Ymd_His') . '.xls';
        header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');
        echo renderLaporanSpreadsheetHtml($detailAcara, $daftarHadir, false);
        exit;
    }

    // Tampilan lembar cetak laporan (bukan nge-print halaman web)
    if (isset($_GET['print_view']) && $_GET['print_view'] === '1') {
        header('Content-Type: text/html; charset=UTF-8');
        echo renderLaporanSpreadsheetHtml($detailAcara, $daftarHadir, true);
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

<style>
    .soft-top-strip {
        background: linear-gradient(110deg, #ecfdf5 0%, #f0fdfa 55%, #f7fee7 100%);
    }
    .history-event-card {
        background: #ffffff;
        box-shadow: 0 6px 20px -10px rgba(15, 23, 42, 0.12);
    }
    .history-event-card:hover {
        box-shadow: 0 14px 28px -12px rgba(5, 150, 105, 0.22);
    }
</style>

<?php if ($acaraId > 0 && !$detailAcara): ?>
    <div class="bg-white rounded-2xl border border-slate-200 p-6 sm:p-8 text-center shadow-2xs">
        <div class="inline-flex px-3 py-1 rounded-full bg-rose-50 text-rose-700 border border-rose-200 text-xs font-bold mb-2">
            ID #<?= $acaraId ?> Tidak Ditemukan
        </div>
        <h2 class="text-lg font-extrabold text-slate-900">Data Acara Tidak Ditemukan di Database</h2>
        <p class="text-xs sm:text-sm text-slate-500 mt-1">
            Silakan kembali ke daftar riwayat acara selesai.
        </p>
        <a href="riwayat_acara.php"
           class="inline-flex items-center justify-center mt-4 px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition">
            ← Kembali ke Riwayat Acara
        </a>
    </div>

<?php elseif (!$detailAcara): ?>
    <div class="soft-top-strip rounded-2xl border border-emerald-200/70 p-4 sm:p-6 mb-5 shadow-2xs">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
            <div class="min-w-0">
                <div class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white border border-emerald-200 text-[11px] font-bold text-emerald-800">
                    <span class="w-2 h-2 rounded-full bg-emerald-600"></span>
                    Arsip Acara Selesai • HadirAcara UNWAHAS
                </div>
                <h2 class="text-xl sm:text-2xl font-extrabold text-slate-900 mt-2 break-words">
                    Riwayat Acara Selesai
                </h2>
                <p class="text-xs sm:text-sm text-slate-600 mt-0.5">
                    Klik card acara yang sudah selesai untuk melihat detail kegiatan, daftar hadir, dan foto dokumentasinya.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2 shrink-0">
                <span class="px-3.5 py-2 rounded-xl bg-white border border-slate-200 text-xs font-bold text-slate-700">
                    <?= count($riwayatList) ?> Acara Selesai
                </span>
                <a href="scan_absensi.php"
                   class="px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-bold transition">
                    Acara Aktif
                </a>
            </div>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 mb-5 shadow-2xs">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-1.5" id="kategoriChipsRiwayat">
                <button type="button" data-kat="" onclick="setKategoriRiwayat(this)"
                        class="kat-chip px-3.5 py-1.5 rounded-xl text-xs font-bold bg-emerald-700 text-white transition cursor-pointer">
                    Semua
                </button>
                <?php foreach ($kategoriList as $katName): ?>
                    <button type="button" data-kat="<?= htmlspecialchars(strtolower($katName), ENT_QUOTES, 'UTF-8') ?>" onclick="setKategoriRiwayat(this)"
                            class="kat-chip px-3.5 py-1.5 rounded-xl text-xs font-semibold bg-slate-100 hover:bg-emerald-50 text-slate-700 hover:text-emerald-800 transition cursor-pointer">
                        <?= htmlspecialchars($katName, ENT_QUOTES, 'UTF-8') ?>
                    </button>
                <?php endforeach; ?>
            </div>

            <input type="text" id="cariCardRiwayat" onkeyup="filterCardRiwayat()"
                   placeholder="Cari acara selesai, lokasi, kode..."
                   class="w-full lg:w-72 px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
        </div>
    </div>

    <div id="gridRiwayatAcara" class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4">
        <?php if (empty($riwayatList)): ?>
            <div class="col-span-full bg-white rounded-2xl border border-dashed border-slate-300 p-8 text-center">
                <div class="text-base font-bold text-slate-800">Belum Ada Acara yang Selesai</div>
                <p class="text-xs sm:text-sm text-slate-500 mt-1">
                    Acara dengan status <code class="font-mono">selesai</code> akan muncul di sini setelah kegiatan berakhir.
                </p>
                <?php if ($role === 'admin'): ?>
                    <a href="acara.php"
                       class="inline-flex items-center justify-center mt-4 px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-bold transition">
                        Kelola Acara
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <?php foreach ($riwayatList as $rw): ?>
                <?php
                $aid       = (int) $rw['id'];
                $katLabel  = trim((string) ($rw['kategori'] ?? '')) ?: (trim((string) ($rw['fakultas'] ?? '')) ?: 'Umum');
                $kodeLabel = 'EVT-' . str_pad((string) $aid, 3, '0', STR_PAD_LEFT);
                $tglFmt    = !empty($rw['tanggal_mulai']) ? date('Y-m-d', strtotime($rw['tanggal_mulai'])) : '-';
                $hadirCnt  = (int) ($rw['jml_hadir'] ?? 0);
                $fotoCnt   = (int) ($rw['jml_foto'] ?? 0);
                ?>
                <a href="?acara_id=<?= $aid ?>&tab=ringkasan"
                   data-kategori="<?= htmlspecialchars(strtolower($katLabel), ENT_QUOTES, 'UTF-8') ?>"
                   class="history-event-card group rounded-2xl border border-slate-200/90 hover:border-emerald-500/70 p-4 sm:p-5 transition-all flex flex-col justify-between">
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
                            <?= htmlspecialchars($rw['judul'], ENT_QUOTES, 'UTF-8') ?>
                        </h3>

                        <div class="mt-3 space-y-1 text-xs sm:text-sm text-slate-600">
                            <div><span class="text-slate-400">Tanggal:</span> <span class="font-medium text-slate-700"><?= htmlspecialchars($tglFmt, ENT_QUOTES, 'UTF-8') ?></span></div>
                            <div class="truncate"><span class="text-slate-400">Lokasi:</span> <span class="font-medium text-slate-700"><?= htmlspecialchars($rw['lokasi'] ?: '-', ENT_QUOTES, 'UTF-8') ?></span></div>
                        </div>
                    </div>

                    <div class="mt-4 pt-3 border-t border-slate-100 flex items-center justify-between text-xs font-bold">
                        <span class="text-emerald-700"><?= $hadirCnt ?> Hadir</span>
                        <span class="text-slate-500 group-hover:text-emerald-700 transition"><?= $fotoCnt ?> Foto • Lihat →</span>
                    </div>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

<?php else: ?>
    <?php
    $jmlHadir  = count($daftarHadir);
    $jmlFoto   = count($daftarDok);
    $katLabel  = trim((string) ($detailAcara['kategori'] ?? '')) ?: (trim((string) ($detailAcara['fakultas'] ?? '')) ?: 'Umum');
    $kodeLabel = 'EVT-' . str_pad((string) $acaraId, 3, '0', STR_PAD_LEFT);
    $tglLabel  = !empty($detailAcara['tanggal_mulai']) ? date('Y-m-d', strtotime($detailAcara['tanggal_mulai'])) : '-';
    ?>

    <div class="flex flex-wrap items-center justify-between gap-2 mb-3.5">
        <a href="riwayat_acara.php"
           class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 text-xs sm:text-sm font-semibold transition">
            ← Riwayat Acara
        </a>

        <?php if ($role === 'admin'): ?>
            <a href="acara.php?edit=<?= $acaraId ?>"
               class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition">
                Edit Acara
            </a>
        <?php endif; ?>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-2xs mb-5">
        <div class="h-1 w-full bg-gradient-to-r from-emerald-600 via-teal-500 to-lime-400 rounded-t-2xl"></div>

        <div class="p-4 sm:p-6 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2 mb-1.5">
                    <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200/80">
                        <?= htmlspecialchars($katLabel, ENT_QUOTES, 'UTF-8') ?>
                    </span>
                    <span class="font-mono text-xs font-semibold text-slate-400">
                        <?= htmlspecialchars($kodeLabel, ENT_QUOTES, 'UTF-8') ?>
                    </span>
                    <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-slate-100 text-slate-700">
                        <?= htmlspecialchars($detailAcara['status'] ?: 'selesai', ENT_QUOTES, 'UTF-8') ?>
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

            <!-- TOMBOL PRINT & DOWNLOAD (OPSI PDF ATAU EXCEL) -->
            <div class="relative flex items-center gap-2 shrink-0">
                <div class="relative">
                    <button type="button" onclick="togglePrintDownloadMenu()"
                            class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition cursor-pointer">
                        <span>Print / Download</span>
                        <span>▾</span>
                    </button>

                    <div id="menu-print-download"
                         class="hidden absolute right-0 mt-2 w-56 rounded-2xl bg-white border border-slate-200 shadow-lg py-1.5 z-30">
                        <a href="?acara_id=<?= $acaraId ?>&print_view=1"
                           target="_blank"
                           rel="noopener"
                           onclick="tutupPrintDownloadMenu()"
                           class="w-full text-left px-4 py-2.5 text-xs sm:text-sm font-semibold text-slate-700 hover:bg-emerald-50 hover:text-emerald-800 flex items-center justify-between">
                            <span>Print / Simpan PDF</span>
                            <span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-slate-100 text-slate-600">PDF</span>
                        </a>
                        <a href="?acara_id=<?= $acaraId ?>&export=excel"
                           onclick="tutupPrintDownloadMenu()"
                           class="w-full text-left px-4 py-2.5 text-xs sm:text-sm font-semibold text-slate-700 hover:bg-emerald-50 hover:text-emerald-800 flex items-center justify-between">
                            <span>Download Excel</span>
                            <span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800">.XLS</span>
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <div class="px-4 sm:px-6 border-t border-slate-100 bg-slate-50/50 rounded-b-2xl flex items-center gap-4 sm:gap-6 overflow-x-auto">
            <?php
            $tabs = [
                'ringkasan'   => 'Ringkasan Acara',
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

    <?php if ($activeTab === 'ringkasan'): ?>
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
            <div class="lg:col-span-8 bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-2xs space-y-4">
                <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Informasi Kegiatan</h3>
                <p class="text-xs sm:text-sm text-slate-600 leading-relaxed whitespace-pre-line">
                    <?= htmlspecialchars($detailAcara['deskripsi'] ?: 'Tidak ada catatan deskripsi tambahan untuk acara ini.', ENT_QUOTES, 'UTF-8') ?>
                </p>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2 text-xs sm:text-sm">
                    <div class="p-3 rounded-xl bg-slate-50 border border-slate-100">
                        <div class="text-[11px] text-slate-400 font-semibold">Penyelenggara</div>
                        <div class="font-bold text-slate-800 mt-0.5"><?= htmlspecialchars($detailAcara['penyelenggara'] ?: '-', ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div class="p-3 rounded-xl bg-slate-50 border border-slate-100">
                        <div class="text-[11px] text-slate-400 font-semibold">Fakultas / Prodi</div>
                        <div class="font-bold text-slate-800 mt-0.5">
                            <?= htmlspecialchars(trim(($detailAcara['fakultas'] ?? '') . ' ' . ($detailAcara['program_studi'] ?? '')) ?: '-', ENT_QUOTES, 'UTF-8') ?>
                        </div>
                    </div>
                    <div class="p-3 rounded-xl bg-slate-50 border border-slate-100">
                        <div class="text-[11px] text-slate-400 font-semibold">Waktu Mulai</div>
                        <div class="font-bold text-slate-800 mt-0.5">
                            <?= !empty($detailAcara['tanggal_mulai']) ? date('d M Y H:i', strtotime($detailAcara['tanggal_mulai'])) : '-' ?>
                        </div>
                    </div>
                    <div class="p-3 rounded-xl bg-slate-50 border border-slate-100">
                        <div class="text-[11px] text-slate-400 font-semibold">Waktu Selesai</div>
                        <div class="font-bold text-slate-800 mt-0.5">
                            <?= !empty($detailAcara['tanggal_selesai']) ? date('d M Y H:i', strtotime($detailAcara['tanggal_selesai'])) : '-' ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="lg:col-span-4 bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-2xs space-y-3 h-fit">
                <h3 class="text-base font-extrabold text-slate-900">Rekap Singkat</h3>
                <div class="p-3.5 rounded-xl bg-emerald-50/70 border border-emerald-200/70 flex items-center justify-between">
                    <span class="text-xs font-bold text-emerald-900">Peserta Hadir</span>
                    <span class="text-lg font-extrabold text-emerald-800"><?= $jmlHadir ?></span>
                </div>
                <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200/70 flex items-center justify-between">
                    <span class="text-xs font-bold text-slate-700">Total Terdaftar</span>
                    <span class="text-lg font-extrabold text-slate-900"><?= $jmlPendaftar ?></span>
                </div>
                <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200/70 flex items-center justify-between">
                    <span class="text-xs font-bold text-slate-700">Foto Dokumentasi</span>
                    <span class="text-lg font-extrabold text-slate-900"><?= $jmlFoto ?></span>
                </div>
            </div>
        </div>

    <?php elseif ($activeTab === 'hadir'): ?>
        <div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-2xs">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
                <div>
                    <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Laporan Daftar Peserta Hadir</h3>
                    <p class="text-xs text-slate-500">
                        <?= htmlspecialchars($detailAcara['judul'], ENT_QUOTES, 'UTF-8') ?> • Total hadir: <?= $jmlHadir ?> peserta
                    </p>
                </div>
                <input type="text" id="cariDaftarHadirRiwayat" onkeyup="filterDaftarHadirRiwayat()"
                       placeholder="Cari nama, NIM/ID, prodi..."
                       class="w-full sm:w-64 px-3.5 py-2 text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
            </div>

            <div class="overflow-x-auto -mx-4 sm:mx-0">
                <div class="inline-block min-w-full align-middle px-4 sm:px-0">
                    <table id="tabelDaftarHadirRiwayat" class="w-full text-left border-collapse text-xs sm:text-sm">
                        <thead>
                            <tr class="border-b border-slate-200 text-[11px] uppercase text-slate-500 bg-slate-50/80">
                                <th class="py-3 px-3">No</th>
                                <th class="py-3 px-3">NIM / ID</th>
                                <th class="py-3 px-3">Nama Peserta</th>
                                <th class="py-3 px-3">Instansi / Prodi</th>
                                <th class="py-3 px-3">Metode</th>
                                <th class="py-3 px-3">Waktu</th>
                                <th class="py-3 px-3">Tanda Tangan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (empty($daftarHadir)): ?>
                                <tr>
                                    <td colspan="7" class="py-7 px-4 text-center text-slate-500">Belum ada data kehadiran tercatat pada acara ini.</td>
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
            <?php if (empty($daftarDok)): ?>
                <div class="py-8 text-center text-xs sm:text-sm text-slate-400">
                    Belum ada foto dokumentasi tersimpan untuk acara ini.
                </div>
            <?php else: ?>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                    <?php foreach ($daftarDok as $dok): ?>
                        <div class="rounded-2xl border border-slate-200 overflow-hidden bg-slate-50/40 flex flex-col justify-between">
                            <img src="../<?= htmlspecialchars(ltrim($dok['file_path'], '/'), ENT_QUOTES, 'UTF-8') ?>"
                                 alt="Dokumentasi Acara" class="w-full h-48 object-cover bg-slate-200">
                            <div class="p-3.5">
                                <div class="text-xs font-bold text-slate-800 truncate">
                                    <?= htmlspecialchars($dok['keterangan'] ?: 'Dokumentasi Kegiatan', ENT_QUOTES, 'UTF-8') ?>
                                </div>
                                <div class="text-[11px] text-slate-400 mt-0.5">
                                    <?= !empty($dok['uploaded_at']) ? date('d M Y H:i', strtotime($dok['uploaded_at'])) : '' ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>

<script>
let currentKatRiwayat = '';

function togglePrintDownloadMenu() {
    const menu = document.getElementById('menu-print-download');
    if (menu) menu.classList.toggle('hidden');
}

function tutupPrintDownloadMenu() {
    const menu = document.getElementById('menu-print-download');
    if (menu) menu.classList.add('hidden');
}

document.addEventListener('click', function (e) {
    const menu = document.getElementById('menu-print-download');
    if (!menu) return;
    if (!e.target.closest('#menu-print-download') && !e.target.closest('button[onclick="togglePrintDownloadMenu()"]')) {
        menu.classList.add('hidden');
    }
});

function setKategoriRiwayat(btn) {
    if (!btn) return;
    currentKatRiwayat = (btn.getAttribute('data-kat') || '').toLowerCase();
    document.querySelectorAll('#kategoriChipsRiwayat .kat-chip').forEach(el => {
        el.className = 'kat-chip px-3.5 py-1.5 rounded-xl text-xs font-semibold bg-slate-100 hover:bg-emerald-50 text-slate-700 hover:text-emerald-800 transition cursor-pointer';
    });
    btn.className = 'kat-chip px-3.5 py-1.5 rounded-xl text-xs font-bold bg-emerald-700 text-white transition cursor-pointer';
    filterCardRiwayat();
}

function filterCardRiwayat() {
    const q = (document.getElementById('cariCardRiwayat')?.value || '').toLowerCase();
    const cards = document.querySelectorAll('#gridRiwayatAcara .history-event-card');
    cards.forEach(card => {
        const text = card.textContent.toLowerCase();
        const kat = (card.getAttribute('data-kategori') || '').toLowerCase();
        const matchKat = currentKatRiwayat === '' || kat === currentKatRiwayat;
        const matchText = q === '' || text.includes(q);
        card.style.display = (matchKat && matchText) ? '' : 'none';
    });
}

function filterDaftarHadirRiwayat() {
    const q = (document.getElementById('cariDaftarHadirRiwayat')?.value || '').toLowerCase();
    const rows = document.querySelectorAll('#tabelDaftarHadirRiwayat tbody tr');
    rows.forEach(row => {
        if (row.children.length === 1) return;
        row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
}
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
