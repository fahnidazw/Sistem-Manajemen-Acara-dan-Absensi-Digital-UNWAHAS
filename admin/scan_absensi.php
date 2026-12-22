<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Daftar Hadir';
$activeNav = 'scan_absensi';
$subLabel  = 'Pilih card acara untuk masuk ke ruang scan, absensi manual, daftar hadir, dan dokumentasi';

function tableExistsScan(mysqli $koneksi, string $table): bool
{
    $esc = mysqli_real_escape_string($koneksi, $table);
    $res = mysqli_query($koneksi, "SHOW TABLES LIKE '{$esc}'");
    return $res && mysqli_num_rows($res) > 0;
}

function columnExistsScan(mysqli $koneksi, string $table, string $column): bool
{
    $tEsc = mysqli_real_escape_string($koneksi, $table);
    $cEsc = mysqli_real_escape_string($koneksi, $column);
    $res  = mysqli_query($koneksi, "SHOW COLUMNS FROM `{$tEsc}` LIKE '{$cEsc}'");
    return $res && mysqli_num_rows($res) > 0;
}

$hasKategori = columnExistsScan($koneksi, 'acara', 'kategori');
$hasFakultas = columnExistsScan($koneksi, 'acara', 'fakultas');
$hasKuota    = columnExistsScan($koneksi, 'acara', 'kuota');

$cariKata     = trim((string) ($_GET['q'] ?? ''));
$filterStatus = trim((string) ($_GET['status'] ?? ''));

$whereParts = [];
$typesSql   = '';
$paramsSql  = [];

if ($filterStatus !== '') {
    $whereParts[] = "a.status = ?";
    $typesSql    .= "s";
    $paramsSql[]  = $filterStatus;
}

if ($cariKata !== '') {
    $whereParts[] = "(a.judul LIKE ? OR COALESCE(a.lokasi, '') LIKE ? OR COALESCE(a.fakultas, '') LIKE ?)";
    $typesSql    .= "sss";
    $like         = '%' . $cariKata . '%';
    array_push($paramsSql, $like, $like, $like);
}

$whereSql = !empty($whereParts) ? ("WHERE " . implode(" AND ", $whereParts)) : "";

$pendaftarJoin = tableExistsScan($koneksi, 'pendaftaran')
    ? "LEFT JOIN (SELECT acara_id, COUNT(*) AS jml_pendaftar FROM pendaftaran GROUP BY acara_id) pd ON pd.acara_id = a.id"
    : "";
$pendaftarCol  = tableExistsScan($koneksi, 'pendaftaran') ? "COALESCE(pd.jml_pendaftar, 0)" : "0";

$hadirJoin = (tableExistsScan($koneksi, 'sesi_absensi') && tableExistsScan($koneksi, 'absensi'))
    ? "LEFT JOIN (
        SELECT sa.acara_id, COUNT(DISTINCT CASE WHEN ab.status_kehadiran IN ('hadir','koreksi') THEN ab.id END) AS jml_hadir
        FROM sesi_absensi sa
        LEFT JOIN absensi ab ON ab.sesi_absensi_id = sa.id
        GROUP BY sa.acara_id
       ) hd ON hd.acara_id = a.id"
    : "";
$hadirCol  = (tableExistsScan($koneksi, 'sesi_absensi') && tableExistsScan($koneksi, 'absensi'))
    ? "COALESCE(hd.jml_hadir, 0)"
    : "0";

$sqlCards = "
    SELECT
        a.*,
        {$pendaftarCol} AS jml_pendaftar,
        {$hadirCol} AS jml_hadir
    FROM acara a
    {$pendaftarJoin}
    {$hadirJoin}
    {$whereSql}
    ORDER BY a.tanggal_mulai DESC, a.id DESC
";

$acaraCards = [];
if (!empty($paramsSql)) {
    $stmtC = mysqli_prepare($koneksi, $sqlCards);
    if ($stmtC) {
        mysqli_stmt_bind_param($stmtC, $typesSql, ...$paramsSql);
        mysqli_stmt_execute($stmtC);
        $resC = mysqli_stmt_get_result($stmtC);
        while ($rowC = mysqli_fetch_assoc($resC)) {
            $acaraCards[] = $rowC;
        }
        mysqli_stmt_close($stmtC);
    }
} else {
    if ($resC = mysqli_query($koneksi, $sqlCards)) {
        while ($rowC = mysqli_fetch_assoc($resC)) {
            $acaraCards[] = $rowC;
        }
    }
}

require_once __DIR__ . '/../header.php';
?>

<style>
    .soft-top-strip {
        background: linear-gradient(110deg, #ecfdf5 0%, #f0fdfa 55%, #f7fee7 100%);
        position: relative;
        overflow: hidden;
    }

    @keyframes cardRise {
        from { opacity: 0; transform: translateY(10px); }
        to   { opacity: 1; transform: translateY(0); }
    }

    @keyframes orbDrift {
        0%, 100% { transform: translateY(0px) scale(1); }
        50%      { transform: translateY(-7px) scale(1.04); }
    }

    @keyframes barFill {
        from { transform: scaleX(0); }
        to   { transform: scaleX(1); }
    }

    .anim-enter { animation: cardRise 0.42s cubic-bezier(0.22, 1, 0.36, 1) both; }
    .anim-card  { animation: cardRise 0.35s cubic-bezier(0.22, 1, 0.36, 1) both; animation-delay: calc(var(--c-idx, 0) * 35ms); }
    .anim-orb   { animation: orbDrift 5.5s ease-in-out infinite; }
    .anim-bar   { transform-origin: left center; animation: barFill 0.75s cubic-bezier(0.22, 1, 0.36, 1) both; }

    .event-pick-card {
        transition: transform 0.22s ease, box-shadow 0.22s ease, border-color 0.22s ease, background-color 0.22s ease;
    }
    .event-pick-card:hover {
        transform: translateY(-3px);
        border-color: rgba(5, 150, 105, 0.65);
        background-color: #ffffff;
        box-shadow: 0 12px 24px -14px rgba(6, 95, 70, 0.26);
    }

    @media (prefers-reduced-motion: reduce) {
        .anim-enter, .anim-card, .anim-orb, .anim-bar, .event-pick-card {
            animation: none !important;
            transition: none !important;
            transform: none !important;
        }
    }
</style>

<!-- BANNER ATAS -->
<div class="soft-top-strip anim-enter rounded-2xl border border-emerald-200/70 p-4 sm:p-6 mb-5 shadow-2xs">
    <div class="anim-orb pointer-events-none hidden sm:block absolute -right-6 -top-8 w-36 h-36 rounded-full bg-emerald-300/20 blur-xl"></div>

    <div class="relative z-10 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div class="min-w-0">
            <div class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white border border-emerald-200 text-[11px] font-bold text-emerald-800 shadow-2xs">
                <span class="relative flex h-2 w-2">
                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-500 opacity-75"></span>
                    <span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-600"></span>
                </span>
                Daftar Hadir • HadirAcara UNWAHAS
            </div>
            <h2 class="text-xl sm:text-2xl font-extrabold text-slate-900 mt-2 break-words">
                Daftar Hadir
            </h2>
            <p class="text-xs sm:text-sm text-slate-600 mt-0.5">
                Klik card acara di bawah untuk membuka halaman Ruang Scan &amp; Absensi.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <span class="px-3 py-1.5 rounded-xl bg-white border border-slate-200 text-xs font-bold text-slate-700">
                <?= count($acaraCards) ?> Card Acara
            </span>
            <a href="acara.php"
               class="px-3.5 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition">
                + Kelola Acara
            </a>
        </div>
    </div>
</div>

<!-- FILTER & PENCARIAN -->
<div class="anim-enter bg-white rounded-2xl border border-slate-200/90 p-4 mb-5 shadow-2xs">
    <form method="GET" action="scan_absensi.php" class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
        <div class="md:col-span-4">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Status Acara</label>
            <select name="status" onchange="this.form.submit()"
                    class="w-full px-3.5 py-2 text-xs sm:text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
                <option value="">Semua Status</option>
                <option value="draft" <?= $filterStatus === 'draft' ? 'selected' : '' ?>>Draft</option>
                <option value="pendaftaran_dibuka" <?= $filterStatus === 'pendaftaran_dibuka' ? 'selected' : '' ?>>Pendaftaran Dibuka</option>
                <option value="sedang_berlangsung" <?= $filterStatus === 'sedang_berlangsung' ? 'selected' : '' ?>>Sedang Berlangsung</option>
                <option value="aktif" <?= $filterStatus === 'aktif' ? 'selected' : '' ?>>Aktif</option>
                <option value="selesai" <?= $filterStatus === 'selesai' ? 'selected' : '' ?>>Selesai</option>
                <option value="dibatalkan" <?= $filterStatus === 'dibatalkan' ? 'selected' : '' ?>>Dibatalkan</option>
            </select>
        </div>

        <div class="md:col-span-6">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Cari Acara</label>
            <input type="text" id="cariCardAcara" name="q"
                   value="<?= htmlspecialchars($cariKata, ENT_QUOTES, 'UTF-8') ?>"
                   placeholder="Cari nama acara, lokasi, atau fakultas..."
                   class="w-full px-3.5 py-2 text-xs sm:text-sm rounded-xl border border-slate-200 bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">
        </div>

        <div class="md:col-span-2 flex items-center gap-2">
            <button type="submit"
                    class="flex-1 px-3.5 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs sm:text-sm font-bold transition cursor-pointer">
                Cari
            </button>
            <?php if ($cariKata !== '' || $filterStatus !== ''): ?>
                <a href="scan_absensi.php"
                   class="px-3 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold transition">
                    Reset
                </a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- GRID CARD SAJA -->
<div class="anim-enter bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-2xs">
    <div class="flex items-center justify-between gap-2 mb-4 pb-3 border-b border-slate-100">
        <div>
            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">Pilih Card Acara</h3>
            <p id="infoCardAcara" class="text-xs text-slate-500">Menampilkan <?= count($acaraCards) ?> acara</p>
        </div>
    </div>

    <?php if (empty($acaraCards)): ?>
        <div class="py-9 px-4 text-center text-xs sm:text-sm text-slate-500 rounded-2xl border border-dashed border-slate-200">
            Belum ada card acara yang tampil.
        </div>
    <?php else: ?>
        <div id="gridCardDaftarAcara" class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
            <?php foreach ($acaraCards as $idx => $ac): ?>
                <?php
                $aid     = (int) $ac['id'];
                $st      = (string) ($ac['status'] ?? 'draft');
                $isLive  = in_array($st, ['aktif', 'pendaftaran_dibuka', 'sedang_berlangsung'], true);
                $badge   = match ($st) {
                    'aktif', 'pendaftaran_dibuka', 'sedang_berlangsung' => 'bg-emerald-50 text-emerald-800 border-emerald-200/80',
                    'selesai' => 'bg-sky-50 text-sky-800 border-sky-200/80',
                    'dibatalkan' => 'bg-rose-50 text-rose-800 border-rose-200/80',
                    default => 'bg-slate-100 text-slate-700 border-slate-200',
                };
                $jmlDf   = (int) ($ac['jml_pendaftar'] ?? 0);
                $jmlHd   = (int) ($ac['jml_hadir'] ?? 0);
                $pct     = $jmlDf > 0 ? min(100, (int) round(($jmlHd / $jmlDf) * 100)) : 0;
                $tglStr  = !empty($ac['tanggal_mulai']) ? date('Y-m-d', strtotime($ac['tanggal_mulai'])) : '-';
                $kodeAc  = 'EVT-' . str_pad((string) $aid, 3, '0', STR_PAD_LEFT);
                $fakultasBadge = $hasFakultas && !empty($ac['fakultas']) ? $ac['fakultas'] : 'UNWAHAS';
                ?>
                <a href="<?= htmlspecialchars('ruang_absensi.php?acara_id=' . $aid, ENT_QUOTES, 'UTF-8') ?>"
                   class="event-pick-card anim-card group flex flex-col justify-between gap-4 rounded-2xl border border-slate-200/90 bg-slate-50/40 p-4 sm:p-5"
                   style="--c-idx: <?= min($idx, 15) ?>;">
                    <div>
                        <div class="flex items-center justify-between gap-2 mb-2">
                            <div class="flex items-center gap-1.5 min-w-0">
                                <span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100/80 text-emerald-900 truncate">
                                    <?= htmlspecialchars($fakultasBadge, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <span class="font-mono text-[11px] text-slate-400 shrink-0"><?= htmlspecialchars($kodeAc, ENT_QUOTES, 'UTF-8') ?></span>
                            </div>

                            <span class="shrink-0 inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-bold border <?= $badge ?>">
                                <?php if ($isLive): ?>
                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-600 animate-ping"></span>
                                <?php endif; ?>
                                <?= htmlspecialchars(str_replace('_', ' ', ucfirst($st)), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>

                        <h4 class="text-base font-extrabold text-slate-900 group-hover:text-emerald-800 truncate transition">
                            <?= htmlspecialchars($ac['judul'] ?: '-', ENT_QUOTES, 'UTF-8') ?>
                        </h4>

                        <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-500">
                            <span>Tanggal: <strong class="font-semibold text-slate-700"><?= htmlspecialchars($tglStr, ENT_QUOTES, 'UTF-8') ?></strong></span>
                            <span>•</span>
                            <span class="truncate">Lokasi: <strong class="font-semibold text-slate-700"><?= htmlspecialchars($ac['lokasi'] ?: '-', ENT_QUOTES, 'UTF-8') ?></strong></span>
                        </div>
                    </div>

                    <div class="pt-3 border-t border-slate-200/75">
                        <div class="flex items-center justify-between text-xs mb-1.5">
                            <span class="inline-flex items-center gap-1.5 font-bold text-emerald-800">
                                <span class="px-2 py-0.5 rounded-full bg-emerald-50 border border-emerald-200/80"><?= $jmlHd ?> Hadir</span>
                                <span class="text-slate-400 font-normal">/ <?= $jmlDf ?> daftar</span>
                            </span>
                            <span class="font-extrabold text-slate-800 group-hover:text-emerald-700 transition">
                                Buka Ruang →
                            </span>
                        </div>
                        <div class="w-full h-1.5 rounded-full bg-slate-200/85 overflow-hidden">
                            <div class="anim-bar h-full rounded-full bg-emerald-600"
                                 style="width: <?= $pct ?>%; animation-delay: <?= min($idx, 15) * 35 + 100 ?>ms;"></div>
                        </div>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<script>
(function initLiveCardAcara() {
    const input = document.getElementById('cariCardAcara');
    const info  = document.getElementById('infoCardAcara');
    const cards = document.querySelectorAll('#gridCardDaftarAcara .event-pick-card');
    if (!input || !cards.length) return;

    input.addEventListener('input', function () {
        const q = input.value.trim().toLowerCase();
        let visible = 0;

        cards.forEach(card => {
            const ok = !q || card.textContent.toLowerCase().includes(q);
            card.style.display = ok ? '' : 'none';
            if (ok) visible++;
        });

        if (info) {
            info.textContent = q
                ? `Menampilkan ${visible} dari ${cards.length} acara`
                : `Menampilkan ${cards.length} acara`;
        }
    });
})();
</script>

<?php require_once __DIR__ . '/../footer.php'; ?>
