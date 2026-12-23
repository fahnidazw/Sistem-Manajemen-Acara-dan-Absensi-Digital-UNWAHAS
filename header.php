<?php
require_once __DIR__ . '/auth_helper.php';
requireLogin();

$role      = $_SESSION['role'] ?? 'peserta';
$userId    = (int) ($_SESSION['user_id'] ?? 0);
$userName  = $_SESSION['name'] ?? 'Pengguna';
$nimNik    = $_SESSION['nim_nik'] ?? '-';
$pageTitle = $pageTitle ?? 'HadirAcara UNWAHAS';
$activeNav = $activeNav ?? 'dashboard';
$subLabel  = $subLabel ?? 'Sistem Manajemen Acara & Kehadiran UNWAHAS';

$menus = [
    [
        'key'   => 'dashboard',
        'label' => 'Dashboard',
        'href'  => $role === 'admin' ? 'admin/dashboard.php' : 'petugas/dashboard.php',
        'roles' => ['admin', 'petugas'],
    ],
    [
        'key'   => 'acara',
        'label' => 'Manajemen Acara',
        'href'  => 'admin/acara.php',
        'roles' => ['admin'],
    ],
    [
        'key'   => 'acara_saya',
        'label' => 'Acara Saya',
        'href'  => 'peserta/acara_saya.php',
        'roles' => ['peserta'],
    ],
    [
        'key'   => 'scan',
        'label' => 'Daftar Hadir',
        'href'  => $role === 'admin' ? 'admin/scan_absensi.php' : 'petugas/scan_absensi.php',
        'roles' => ['admin', 'petugas'],
    ],
    [
        'key'   => 'laporan',
        'label' => 'Laporan',
        'href'  => 'admin/laporan.php',
        'roles' => ['admin'],
    ],
    [
        'key'   => 'log_aktivitas',
        'label' => 'Log Aktivitas',
        'href'  => 'admin/log_aktivitas.php',
        'roles' => ['admin'],
    ],
    [
        'key'   => 'pengguna',
        'label' => 'Kelola Akun',
        'href'  => 'admin/pengguna.php',
        'roles' => ['admin'],
    ],
];

$allowedMenus = array_values(array_filter(
    $menus,
    fn($m) => in_array($role, $m['roles'], true)
));

$initialNotifications = [];
if (isset($koneksi) && $koneksi instanceof mysqli) {
    $cekTbl = mysqli_query($koneksi, "SHOW TABLES LIKE 'notifikasi'");
    if ($cekTbl && mysqli_num_rows($cekTbl) > 0) {
        $stmtNotif = mysqli_prepare(
            $koneksi,
            "SELECT id, judul, pesan, is_read, created_at
             FROM notifikasi
             WHERE user_id IS NULL OR user_id = ?
             ORDER BY id DESC
             LIMIT 12"
        );
        if ($stmtNotif) {
            mysqli_stmt_bind_param($stmtNotif, 'i', $userId);
            mysqli_stmt_execute($stmtNotif);
            $resNotif = mysqli_stmt_get_result($stmtNotif);
            while ($r = mysqli_fetch_assoc($resNotif)) {
                $initialNotifications[] = [
                    'id'      => 'db-' . (int) $r['id'],
                    'judul'   => $r['judul'] ?: 'Notifikasi Sistem',
                    'pesan'   => $r['pesan'] ?: '',
                    'waktu'   => $r['created_at'] ? date('d M H:i', strtotime($r['created_at'])) : 'Baru saja',
                    'is_read' => (int) ($r['is_read'] ?? 0) === 1,
                ];
            }
            mysqli_stmt_close($stmtNotif);
        }
    }

    if (empty($initialNotifications)) {
        $resLog = mysqli_query(
            $koneksi,
            "SELECT id, aksi, deskripsi, created_at FROM log_aktivitas ORDER BY id DESC LIMIT 6"
        );
        if ($resLog) {
            while ($lg = mysqli_fetch_assoc($resLog)) {
                $initialNotifications[] = [
                    'id'      => 'log-' . (int) $lg['id'],
                    'judul'   => 'Aktivitas: ' . ($lg['aksi'] ?: 'Sistem'),
                    'pesan'   => $lg['deskripsi'] ?: 'Pembaruan aktivitas di HadirAcara UNWAHAS.',
                    'waktu'   => $lg['created_at'] ? date('d M H:i', strtotime($lg['created_at'])) : 'Hari ini',
                    'is_read' => false,
                ];
            }
        }
    }
}

if (empty($initialNotifications)) {
    $initialNotifications = [
        [
            'id'      => 'sys-1',
            'judul'   => 'Selamat Datang di HadirAcara',
            'pesan'   => 'Kelola acara, pendaftaran peserta, sesi absensi, dan laporan UNWAHAS.',
            'waktu'   => 'Hari ini',
            'is_read' => false,
        ],
        [
            'id'      => 'sys-2',
            'judul'   => 'Panduan Check-In Peserta',
            'pesan'   => 'Buka sesi absensi terlebih dahulu sebelum melakukan scan QR atau barcode KTM.',
            'waktu'   => 'Hari ini',
            'is_read' => false,
        ],
    ];
}

$sidebarBgPhoto = baseUrl('asset/img/sidebar.jpg');
$logoutUrl      = baseUrl('logout.php');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?> — HadirAcara UNWAHAS</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        @keyframes contentArrive {
            from {
                opacity: 0;
                transform: translateY(8px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        @keyframes modalEleganceIn {
            from {
                opacity: 0;
                transform: scale(0.96) translateY(8px);
            }
            to {
                opacity: 1;
                transform: scale(1) translateY(0);
            }
        }
        @keyframes subtleAccentSlide {
            0% { background-position: 0% 50%; }
            50% { background-position: 100% 50%; }
            100% { background-position: 0% 50%; }
        }
        @keyframes gentleAmbient {
            0%, 100% { opacity: 0.4; transform: translateY(0px); }
            50% { opacity: 0.75; transform: translateY(-5px); }
        }

        .anim-fade-up {
            animation: contentArrive 0.36s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .anim-ambient {
            animation: gentleAmbient 7s ease-in-out infinite;
        }
        .topbar-live-edge {
            background: linear-gradient(90deg, #065f46, #d4af37, #0f766e, #065f46);
            background-size: 240% 100%;
            animation: subtleAccentSlide 7s ease infinite;
        }
        .page-leaving {
            opacity: 0 !important;
            transform: translateY(6px) !important;
            transition: all 0.2s ease-out;
        }

        /* Sidebar elegan dengan kedalaman gelap-zamrud dan foto latar */
        .sidebar-refined {
            background-image:
                linear-gradient(180deg, rgba(10, 25, 22, 0.94) 0%, rgba(13, 35, 30, 0.89) 55%, rgba(8, 18, 16, 0.96) 100%),
                url('<?= htmlspecialchars($sidebarBgPhoto, ENT_QUOTES, 'UTF-8') ?>');
            background-size: cover;
            background-position: center;
        }

        /* Pop-up logout elegan & modern */
        .logout-refined-backdrop {
            background-color: rgba(10, 20, 18, 0.56) !important;
            backdrop-filter: blur(7px) !important;
        }
        .logout-refined-card {
            position: relative !important;
            max-width: 25.5rem !important;
            width: 100% !important;
            border-radius: 1.65rem !important;
            background: linear-gradient(180deg, #ffffff 0%, #fafaf7 100%) !important;
            border: 1px solid rgba(214, 211, 209, 0.85) !important;
            box-shadow:
                0 28px 65px -16px rgba(10, 20, 18, 0.34),
                0 0 0 1px rgba(255, 255, 255, 0.9) inset !important;
            padding: 1.6rem !important;
            overflow: hidden !important;
            animation: modalEleganceIn 0.22s cubic-bezier(0.16, 1, 0.3, 1) both !important;
        }
        .logout-refined-card::before {
            content: "" !important;
            position: absolute !important;
            inset: 0 0 auto 0 !important;
            height: 3px !important;
            background: linear-gradient(90deg, #065f46, #d4af37, #e11d48) !important;
        }

        @media (prefers-reduced-motion: reduce) {
            .anim-fade-up, .anim-ambient, .topbar-live-edge, .logout-refined-card {
                animation: none !important;
            }
        }
    </style>
</head>
<body id="app-body" class="min-h-screen bg-[#f5f4f0] text-stone-800 antialiased selection:bg-emerald-900/15 selection:text-emerald-950 flex flex-col">

<!-- TOPBAR UTAMA: HIDUP HALUS, ELEGAN & TIDAK MENABRAK -->
<header id="top-header" class="sticky top-0 z-40 h-16 bg-[#fcfcfb]/95 backdrop-blur-md text-stone-800 border-b border-stone-200/90 px-3 sm:px-6 flex items-center justify-between gap-2 shadow-[0_2px_14px_-6px_rgba(28,25,23,0.09)]">
    <div class="topbar-live-edge pointer-events-none absolute inset-x-0 bottom-0 h-[1.5px] opacity-80" aria-hidden="true"></div>

    <div class="flex items-center gap-2.5 sm:gap-3 min-w-0">
        <button type="button" onclick="toggleSidebar(true)"
                class="lg:hidden inline-flex items-center justify-center w-9 h-9 rounded-xl bg-stone-100 hover:bg-stone-200/80 text-stone-700 transition shrink-0 cursor-pointer"
                aria-label="Buka sidebar">
            ☰
        </button>

        <a href="<?= htmlspecialchars(baseUrl($allowedMenus[0]['href'] ?? 'index.php'), ENT_QUOTES, 'UTF-8') ?>"
           class="flex items-center gap-3 shrink-0 group">
            <span class="w-9 h-9 rounded-xl bg-gradient-to-br from-emerald-900 via-emerald-800 to-teal-900 text-amber-200/95 font-black text-sm flex items-center justify-center ring-1 ring-amber-400/35 shadow-xs group-hover:ring-amber-400/65 group-hover:scale-[1.03] transition-all">
                H
            </span>
            <div class="leading-tight">
                <div class="font-extrabold tracking-tight text-sm sm:text-base text-stone-900 flex items-center gap-2">
                    <span>HADIRACARA</span>
                    <span class="hidden sm:inline-flex items-center gap-1.5 text-[10px] font-bold px-2 py-0.5 rounded-full bg-emerald-950/[0.05] text-emerald-900 border border-emerald-900/15">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-600 animate-pulse"></span>
                        <span>UNWAHAS</span>
                    </span>
                </div>
                <div class="text-[11px] text-stone-500 hidden sm:block">
                    <?= htmlspecialchars(ucfirst($role), ENT_QUOTES, 'UTF-8') ?> Workspace
                </div>
            </div>
        </a>
    </div>

    <div class="flex items-center gap-2 sm:gap-2.5 shrink-0">
        <div class="hidden md:flex items-center gap-2 px-3 py-1.5 rounded-full bg-stone-100/90 border border-stone-200/80 text-xs text-stone-600 font-medium">
            <span class="w-1.5 h-1.5 rounded-full bg-emerald-600 animate-pulse"></span>
            <span id="live-clock"><?= date('d M Y • H:i:s') ?> WIB</span>
        </div>

        <div class="relative">
            <button type="button" id="btn-notif-toggle" onclick="toggleNotifDropdown()"
                    class="relative inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full bg-stone-100 hover:bg-stone-200/75 border border-stone-200/90 text-stone-700 text-xs font-bold transition cursor-pointer"
                    aria-label="Notifikasi">
                <span>Notifikasi</span>
                <span id="notif-badge" class="hidden min-w-[18px] h-[18px] px-1 rounded-full bg-emerald-800 text-amber-100 text-[10px] font-extrabold items-center justify-center">
                    0
                </span>
            </button>

            <div id="notif-dropdown"
                 class="hidden fixed sm:absolute right-3 sm:right-0 mt-2.5 w-[calc(100vw-1.5rem)] sm:w-96 max-w-md bg-white text-stone-800 rounded-2xl border border-stone-200/90 shadow-xl overflow-hidden z-50">
                <div class="px-4 py-3 bg-[#0d231e] text-stone-100 flex items-center justify-between gap-2 border-b border-amber-400/20">
                    <div class="flex items-center gap-2">
                        <span class="text-sm font-bold">Notifikasi</span>
                        <span id="notif-unread-label" class="text-[11px] px-2 py-0.5 rounded-full bg-amber-400/15 text-amber-200 font-medium">
                            0 belum dibaca
                        </span>
                    </div>
                    <button type="button" onclick="markAllNotifRead()"
                            class="text-[11px] font-semibold text-amber-200 hover:text-amber-100 cursor-pointer">
                        Tandai dibaca
                    </button>
                </div>

                <div id="notif-list" class="max-h-72 overflow-y-auto divide-y divide-stone-100"></div>

                <div class="px-4 py-2.5 bg-stone-50 border-t border-stone-200/80 flex items-center justify-between gap-2 text-xs">
                    <button type="button" onclick="openAllNotifModal()"
                            class="font-bold text-emerald-900 hover:text-emerald-950 cursor-pointer">
                        Lihat semua notifikasi
                    </button>
                    <button type="button" onclick="closeNotifDropdown()"
                            class="font-semibold text-stone-500 hover:text-stone-700 cursor-pointer">
                        Tutup
                    </button>
                </div>
            </div>
        </div>

        <button type="button" id="btn-header-logout" onclick="openLogoutModal()"
                class="group inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full bg-[#0d231e] hover:bg-rose-700 text-stone-100 hover:text-white border border-stone-800/40 text-xs font-bold transition-colors cursor-pointer">
            <span>Logout</span>
            <span class="text-amber-300/90 group-hover:text-white transition-transform duration-200 group-hover:translate-x-0.5">→</span>
        </button>
    </div>
</header>

<!-- POP-UP LOGOUT MEWAH & ELEGAN -->
<div id="header-logout-popup"
     class="logout-refined-backdrop hidden fixed inset-0 z-[999] flex items-center justify-center p-4"
     role="dialog" aria-modal="true" aria-labelledby="header-logout-title">
    <div class="logout-refined-card">
        <div class="flex items-center justify-between gap-3">
            <div class="w-11 h-11 rounded-2xl bg-rose-500/10 text-rose-700 border border-rose-500/20 flex items-center justify-center font-black text-base shrink-0">
                !
            </div>
            <button type="button" onclick="closeLogoutModal()" aria-label="Tutup pop-up logout"
                    class="w-8 h-8 rounded-full bg-stone-100 hover:bg-stone-200/80 text-stone-500 hover:text-stone-800 flex items-center justify-center text-xs transition cursor-pointer">
                ✕
            </button>
        </div>

        <div class="mt-4">
            <span class="inline-block text-[10px] font-bold uppercase tracking-[0.14em] text-amber-800/80 bg-amber-400/15 border border-amber-500/20 px-2.5 py-0.5 rounded-full">
                Manajemen Sesi
            </span>
            <h3 id="header-logout-title" class="text-lg sm:text-xl font-extrabold text-stone-900 tracking-tight mt-2">
                Keluar dari Sistem?
            </h3>
            <p class="text-xs sm:text-sm text-stone-500 mt-1.5 leading-relaxed">
                Sesi akun <strong class="font-bold text-stone-800"><?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?></strong> akan diakhiri dan diarahkan ke halaman login.
            </p>
        </div>

        <div class="mt-4 px-3.5 py-2.5 rounded-2xl bg-stone-100/80 border border-stone-200/80 flex items-center justify-between gap-2 text-xs">
            <span class="text-stone-500 truncate">ID: <strong class="text-stone-800 font-semibold"><?= htmlspecialchars($nimNik, ENT_QUOTES, 'UTF-8') ?></strong></span>
            <span class="px-2.5 py-0.5 rounded-full bg-[#0d231e] text-amber-200 text-[10px] font-bold uppercase tracking-wider shrink-0">
                <?= htmlspecialchars($role, ENT_QUOTES, 'UTF-8') ?>
            </span>
        </div>

        <div class="mt-6 flex items-center justify-end gap-2.5">
            <button type="button" onclick="closeLogoutModal()"
                    class="px-4 py-2.5 rounded-full bg-stone-100 hover:bg-stone-200/90 text-stone-700 text-xs sm:text-sm font-bold transition cursor-pointer">
                Batal
            </button>
            <a href="<?= htmlspecialchars($logoutUrl, ENT_QUOTES, 'UTF-8') ?>"
               class="px-4 py-2.5 rounded-full bg-gradient-to-r from-rose-700 to-rose-600 hover:from-rose-600 hover:to-rose-500 text-white text-xs sm:text-sm font-bold shadow-sm inline-flex items-center gap-1.5 transition">
                <span>Ya, Logout</span>
                <span>→</span>
            </a>
        </div>
    </div>
</div>

<!-- BACKDROP MOBILE SIDEBAR -->
<div id="mobile-backdrop" onclick="toggleSidebar(false)"
     class="fixed inset-0 z-40 bg-stone-950/50 backdrop-blur-[1px] hidden lg:hidden transition-opacity"></div>

<div class="flex-1 flex items-start min-h-0">
    <!-- SIDEBAR ELEGAN -->
    <aside id="sidebar"
           class="sidebar-refined relative overflow-hidden fixed lg:sticky top-16 bottom-0 lg:bottom-auto lg:h-[calc(100vh-4rem)] left-0 z-50 lg:z-10 w-64 text-stone-200 flex flex-col justify-between transform -translate-x-full lg:translate-x-0 transition-transform duration-300 ease-out shrink-0 border-r border-stone-800/90">

        <div class="pointer-events-none absolute -top-14 -right-14 w-40 h-40 rounded-full bg-amber-400/10 blur-3xl anim-ambient" aria-hidden="true"></div>

        <div class="relative z-10 min-h-0 flex-1 flex flex-col">
            <div class="px-5 py-3.5 border-b border-white/10 flex items-center justify-between lg:hidden bg-stone-950/50">
                <span class="font-bold tracking-wider text-white text-xs uppercase">Menu Navigasi</span>
                <button type="button" onclick="toggleSidebar(false)"
                        class="text-stone-300 hover:text-white px-2 py-1 rounded-lg hover:bg-white/10 text-xs cursor-pointer">
                    ✕
                </button>
            </div>

            <div class="p-3.5 m-3 rounded-2xl bg-white/[0.04] border border-amber-200/15 shrink-0">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-emerald-900/90 text-amber-200 border border-amber-300/25 font-extrabold text-sm flex items-center justify-center shrink-0">
                        <?= strtoupper(substr($userName, 0, 1)) ?>
                    </div>
                    <div class="min-w-0 flex-1">
                        <div class="text-sm font-bold text-white truncate"><?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="text-[11px] text-stone-400 truncate">ID: <?= htmlspecialchars($nimNik, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>
                <div class="mt-2.5 pt-2.5 border-t border-white/10 flex items-center justify-between text-[10px]">
                    <span class="text-stone-400 uppercase tracking-wider font-semibold">Peran</span>
                    <span class="font-bold uppercase tracking-wider px-2.5 py-0.5 rounded-full bg-amber-400/10 text-amber-200 border border-amber-300/25">
                        <?= htmlspecialchars($role, ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </div>
            </div>

            <div class="px-5 pt-1 pb-1.5 text-[10px] font-bold uppercase tracking-[0.16em] text-stone-400 shrink-0">
                Navigasi Utama
            </div>

            <nav aria-label="Menu Sidebar" class="flex-1 px-3 pb-4 space-y-1 overflow-y-auto">
                <?php foreach ($allowedMenus as $item): ?>
                    <?php $isActive = ($activeNav === $item['key']); ?>
                    <a href="<?= htmlspecialchars(baseUrl($item['href']), ENT_QUOTES, 'UTF-8') ?>"
                       class="group flex items-center justify-between px-3.5 py-2.5 rounded-xl text-xs sm:text-sm font-semibold transition-all duration-150 <?= $isActive ? 'bg-gradient-to-r from-emerald-800/95 to-teal-900/95 text-amber-100 border border-amber-300/30 shadow-2xs' : 'text-stone-300 hover:bg-white/[0.06] hover:text-white hover:translate-x-0.5' ?>">
                        <span class="truncate"><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></span>
                        <?php if ($isActive): ?>
                            <span class="w-1.5 h-1.5 rounded-full bg-amber-300"></span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </nav>
        </div>

        <div class="relative z-10 p-3.5 border-t border-white/10 bg-stone-950/60 shrink-0">
            <div class="flex items-center justify-between text-[11px] text-stone-400">
                <span>UNWAHAS Event Hub</span>
                <span class="px-2 py-0.5 rounded-full bg-amber-400/10 text-amber-200/90 border border-amber-300/20 font-semibold text-[10px]">v1.0</span>
            </div>
        </div>
    </aside>

    <!-- AREA KONTEN: HEADER HALAMAN RINGAN + MAIN -->
    <div class="flex-1 flex flex-col min-w-0">
        <div class="bg-[#f5f4f0]/90 px-4 sm:px-6 pt-4 pb-1 flex flex-col sm:flex-row sm:items-end sm:justify-between gap-1.5">
            <div class="min-w-0">
                <div class="flex items-center gap-1.5 text-[11px] font-semibold text-emerald-900/80 uppercase tracking-wider">
                    <span>HadirAcara</span>
                    <span class="text-stone-400">/</span>
                    <span class="text-stone-500"><?= htmlspecialchars($role, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <h1 class="text-lg sm:text-xl font-extrabold text-stone-900 tracking-tight truncate mt-0.5">
                    <?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?>
                </h1>
            </div>

            <div class="flex items-center justify-between sm:justify-end gap-2 text-xs text-stone-500 pb-0.5">
                <span class="truncate"><?= htmlspecialchars($subLabel, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        </div>

        <main class="anim-fade-up flex-1 px-4 sm:px-6 pt-3 pb-6 max-w-7xl w-full mx-auto">

<script>
const NOTIF_STORAGE_KEY = 'hadiracara_notif_read_u<?= $userId ?>';
let notifItems = <?= json_encode($initialNotifications, JSON_UNESCAPED_UNICODE) ?>;

function styleLogoutModal() {
    document.querySelectorAll('div, section').forEach(el => {
        if (el.id === 'header-logout-popup' || el.id === 'notif-dropdown' || el.id === 'mobile-backdrop') return;
        const txt = (el.textContent || '').trim();
        if (!txt.includes('Keluar dari Sistem?') || !txt.includes('Ya, Logout')) return;
        const cls = el.className || '';
        const st = el.getAttribute('style') || '';
        if ((cls.includes('fixed') && cls.includes('inset-0')) || st.includes('position: fixed') || st.includes('position:fixed')) {
            el.classList.add('logout-refined-backdrop');
            const card = el.firstElementChild;
            if (card && card !== el) {
                card.classList.add('logout-refined-card');
            }
        }
    });
}

function openLogoutModal() {
    if (typeof closeNotifDropdown === 'function') closeNotifDropdown();
    const popup = document.getElementById('header-logout-popup');
    if (!popup) return;
    if (popup.parentElement !== document.body) {
        document.body.appendChild(popup);
    }
    popup.classList.remove('hidden');
}

function closeLogoutModal() {
    const popup = document.getElementById('header-logout-popup');
    if (!popup) return;
    popup.classList.add('hidden');
}

document.addEventListener('DOMContentLoaded', function () {
    styleLogoutModal();
    const obs = new MutationObserver(styleLogoutModal);
    obs.observe(document.body, { childList: true, subtree: true });
});

document.addEventListener('click', function (e) {
    const popup = document.getElementById('header-logout-popup');
    if (popup && !popup.classList.contains('hidden') && e.target === popup) {
        closeLogoutModal();
    }
});

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
        closeLogoutModal();
        if (typeof closeNotifDropdown === 'function') closeNotifDropdown();
    }
});

(function initNotifState() {
    try {
        const saved = JSON.parse(localStorage.getItem(NOTIF_STORAGE_KEY) || '[]');
        if (Array.isArray(saved) && saved.length > 0) {
            notifItems = notifItems.map(item => ({
                ...item,
                is_read: item.is_read || saved.includes(item.id)
            }));
        }
    } catch (e) {}
    renderNotifUI();
})();

function saveReadIds() {
    try {
        const readIds = notifItems.filter(i => i.is_read).map(i => i.id);
        localStorage.setItem(NOTIF_STORAGE_KEY, JSON.stringify(readIds));
    } catch (e) {}
}

function escapeHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function renderNotifUI() {
    const badge = document.getElementById('notif-badge');
    const unreadLabel = document.getElementById('notif-unread-label');
    const listEl = document.getElementById('notif-list');
    const modalListEl = document.getElementById('all-notif-list');

    const unreadCount = notifItems.filter(i => !i.is_read).length;

    if (badge) {
        if (unreadCount > 0) {
            badge.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
            badge.classList.remove('hidden');
            badge.classList.add('inline-flex');
        } else {
            badge.classList.add('hidden');
            badge.classList.remove('inline-flex');
        }
    }

    if (unreadLabel) {
        unreadLabel.textContent = `${unreadCount} belum dibaca`;
    }

    const buildRows = (items) => {
        if (!items.length) {
            return '<div class="p-5 text-center text-xs text-stone-500">Belum ada notifikasi.</div>';
        }
        return items.map(item => {
            const unreadStyle = item.is_read
                ? 'bg-white text-stone-600'
                : 'bg-emerald-950/[0.03] text-stone-800';
            const dotStyle = item.is_read
                ? 'bg-stone-300'
                : 'bg-emerald-700';
            const statusText = item.is_read ? 'Dibaca' : 'Tandai dibaca';

            return `
                <button type="button" onclick="markSingleNotifRead('${escapeHtml(item.id)}')"
                        class="w-full text-left px-4 py-3 hover:bg-stone-100/80 transition flex items-start gap-3 cursor-pointer ${unreadStyle}">
                    <span class="mt-1.5 w-2 h-2 rounded-full shrink-0 ${dotStyle}"></span>
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-bold text-stone-900 truncate">${escapeHtml(item.judul)}</span>
                            <span class="text-[10px] text-stone-400 shrink-0">${escapeHtml(item.waktu)}</span>
                        </div>
                        <p class="text-xs text-stone-600 mt-0.5 line-clamp-2">${escapeHtml(item.pesan)}</p>
                        <div class="mt-1 text-[10px] font-bold ${item.is_read ? 'text-stone-400' : 'text-emerald-800'}">
                            ${statusText}
                        </div>
                    </div>
                </button>
            `;
        }).join('');
    };

    if (listEl) listEl.innerHTML = buildRows(notifItems.slice(0, 6));
    if (modalListEl) modalListEl.innerHTML = buildRows(notifItems);
}

function toggleNotifDropdown() {
    const dd = document.getElementById('notif-dropdown');
    if (!dd) return;
    dd.classList.toggle('hidden');
}

function closeNotifDropdown() {
    const dd = document.getElementById('notif-dropdown');
    if (!dd) return;
    dd.classList.add('hidden');
}

function markSingleNotifRead(id) {
    notifItems = notifItems.map(item => item.id === id ? { ...item, is_read: true } : item);
    saveReadIds();
    renderNotifUI();
}

function markAllNotifRead() {
    notifItems = notifItems.map(item => ({ ...item, is_read: true }));
    saveReadIds();
    renderNotifUI();
}

document.addEventListener('click', function (e) {
    const dd = document.getElementById('notif-dropdown');
    const btn = document.getElementById('btn-notif-toggle');
    if (!dd || !btn || dd.classList.contains('hidden')) return;
    if (!dd.contains(e.target) && !btn.contains(e.target)) {
        closeNotifDropdown();
    }
});
</script>
