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
        'key'   => 'pendaftaran',
        'label' => 'Pendaftaran',
        'href'  => $role === 'admin' ? 'admin/pendaftaran.php' : 'peserta/pendaftaran.php',
        'roles' => ['admin', 'peserta'],
    ],
    [
        'key'   => 'scan',
        'label' => 'Scan & Manual',
        'href'  => $role === 'admin' ? 'admin/scan_absensi.php' : 'petugas/scan_absensi.php',
        'roles' => ['admin', 'petugas'],
    ],
    [
        'key'   => 'daftar_hadir',
        'label' => 'Daftar Hadir',
        'href'  => $role === 'admin' ? 'admin/daftar_hadir.php' : 'petugas/daftar_hadir.php',
        'roles' => ['admin', 'petugas'],
    ],
    [
        'key'   => 'dokumentasi',
        'label' => 'Dokumentasi',
        'href'  => 'admin/dokumentasi.php',
        'roles' => ['admin'],
    ],
    [
        'key'   => 'sertifikat',
        'label' => 'Sertifikat',
        'href'  => $role === 'admin' ? 'admin/sertifikat.php' : 'peserta/sertifikat.php',
        'roles' => ['admin', 'peserta'],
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
        @keyframes floatSoft {
            0%, 100% { transform: translateY(0px) rotate(0deg); }
            50% { transform: translateY(-7px) rotate(1.5deg); }
        }
        @keyframes driftSlow {
            0%, 100% { transform: translate(0px, 0px) scale(1); }
            50% { transform: translate(6px, -8px) scale(1.04); }
        }
        @keyframes fadeUpSmooth {
            from {
                opacity: 0;
                transform: translateY(12px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        .anim-float-soft {
            animation: floatSoft 5.2s ease-in-out infinite;
        }
        .anim-drift-slow {
            animation: driftSlow 7s ease-in-out infinite;
        }
        .anim-fade-up {
            animation: fadeUpSmooth 0.45s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .page-leaving {
            opacity: 0 !important;
            transform: translateY(8px) !important;
            transition: all 0.25s ease-out;
        }
        /* Foto sidebar.jpg lebih terlihat dengan gradasi gelap halus di bagian atas & bawah */
        .sidebar-photo-bg {
            background-image:
                linear-gradient(180deg, rgba(6, 78, 59, 0.72) 0%, rgba(4, 47, 46, 0.56) 52%, rgba(2, 44, 34, 0.84) 100%),
                url('<?= htmlspecialchars($sidebarBgPhoto, ENT_QUOTES, 'UTF-8') ?>');
            background-size: cover;
            background-position: center;
        }
    </style>
</head>
<body id="app-body" class="min-h-screen bg-gradient-to-br from-emerald-50/70 via-slate-100 to-teal-50/60 text-slate-800 antialiased selection:bg-emerald-200 selection:text-emerald-950 flex flex-col">

<!-- HEADER ATAS MODERN -->
<header class="sticky top-0 z-40 h-16 bg-gradient-to-r from-emerald-900 via-emerald-800 to-teal-900 text-white border-b border-emerald-700/60 shadow-md px-3 sm:px-6 flex items-center justify-between gap-2">
    <div class="flex items-center gap-2.5 sm:gap-3 min-w-0">
        <button type="button" onclick="toggleSidebar(true)"
                class="lg:hidden inline-flex items-center justify-center w-9 h-9 rounded-xl bg-white/15 hover:bg-white/25 text-white transition shrink-0 cursor-pointer"
                aria-label="Buka sidebar">
            ☰
        </button>

        <a href="<?= htmlspecialchars(baseUrl($allowedMenus[0]['href'] ?? 'index.php'), ENT_QUOTES, 'UTF-8') ?>"
           class="flex items-center gap-2.5 shrink-0 group">
            <span class="w-9 h-9 rounded-xl bg-white/15 border border-lime-300/35 flex items-center justify-center font-extrabold text-lime-300 shadow-xs group-hover:scale-105 transition">
                H
            </span>
            <div class="leading-tight">
                <div class="font-extrabold tracking-tight text-sm sm:text-base text-white">HADIRACARA</div>
                <div class="text-[10px] text-emerald-200 tracking-wider uppercase hidden sm:block">UNWAHAS</div>
            </div>
        </a>
    </div>

    <div class="flex items-center gap-2 sm:gap-3 shrink-0">
        <div class="hidden sm:flex items-center gap-2 px-3 py-1.5 rounded-full bg-white/10 border border-white/15 text-xs text-emerald-100 font-medium">
            <span class="w-2 h-2 rounded-full bg-lime-300 animate-pulse"></span>
            <span id="live-clock"><?= date('d M Y • H:i:s') ?> WIB</span>
        </div>

        <div class="relative">
            <button type="button" id="btn-notif-toggle" onclick="toggleNotifDropdown()"
                    class="relative inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-white/15 hover:bg-white/25 border border-white/20 text-white text-xs font-bold transition cursor-pointer"
                    aria-label="Notifikasi">
                <span>Notifikasi</span>
                <span id="notif-badge" class="hidden min-w-[18px] h-[18px] px-1 rounded-full bg-lime-300 text-emerald-950 text-[10px] font-extrabold items-center justify-center">
                    0
                </span>
            </button>

            <div id="notif-dropdown"
                 class="hidden fixed sm:absolute right-3 sm:right-0 mt-2.5 w-[calc(100vw-1.5rem)] sm:w-96 max-w-md bg-white text-slate-800 rounded-2xl border border-slate-200 shadow-2xl overflow-hidden z-50">
                <div class="px-4 py-3 bg-gradient-to-r from-emerald-900 to-teal-900 text-white flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <span class="text-sm font-extrabold">Notifikasi</span>
                        <span id="notif-unread-label" class="text-[11px] px-2 py-0.5 rounded-full bg-lime-300/20 text-lime-200 font-semibold">
                            0 belum dibaca
                        </span>
                    </div>
                    <button type="button" onclick="markAllNotifRead()"
                            class="text-[11px] font-bold text-lime-300 hover:text-lime-200 underline cursor-pointer">
                        Tandai semua dibaca
                    </button>
                </div>

                <div id="notif-list" class="max-h-72 overflow-y-auto divide-y divide-slate-100"></div>

                <div class="px-4 py-2.5 bg-slate-50 border-t border-slate-200 flex items-center justify-between gap-2 text-xs">
                    <button type="button" onclick="openAllNotifModal()"
                            class="font-bold text-emerald-700 hover:text-emerald-800 cursor-pointer">
                        Lihat semua notifikasi
                    </button>
                    <button type="button" onclick="closeNotifDropdown()"
                            class="font-semibold text-slate-500 hover:text-slate-700 cursor-pointer">
                        Tutup
                    </button>
                </div>
            </div>
        </div>

        <button type="button" onclick="openLogoutModal()"
                class="px-3.5 py-2 rounded-xl bg-rose-600 hover:bg-rose-500 active:scale-[0.98] text-white text-xs font-bold shadow-xs transition cursor-pointer">
            Logout
        </button>
    </div>
</header>

<!-- BACKDROP MOBILE SIDEBAR -->
<div id="mobile-backdrop" onclick="toggleSidebar(false)"
     class="fixed inset-0 z-40 bg-slate-950/50 backdrop-blur-[1px] hidden lg:hidden transition-opacity"></div>

<div class="flex-1 flex items-start min-h-0">
    <!-- SIDEBAR STICKY DENGAN FOTO asset/img/sidebar.jpg -->
    <aside id="sidebar"
           class="sidebar-photo-bg relative overflow-hidden fixed lg:sticky top-16 bottom-0 lg:bottom-auto lg:h-[calc(100vh-4rem)] left-0 z-50 lg:z-10 w-64 text-emerald-50 flex flex-col justify-between transform -translate-x-full lg:translate-x-0 transition-transform duration-300 ease-out shrink-0 shadow-2xl lg:shadow-none border-r border-emerald-500/35">

        <div class="relative z-10 min-h-0 flex-1 flex flex-col">
            <div class="px-5 py-4 border-b border-white/15 flex items-center justify-between lg:hidden bg-emerald-950/55 backdrop-blur-xs">
                <span class="font-extrabold tracking-wide text-white text-sm">MENU NAVIGASI</span>
                <button type="button" onclick="toggleSidebar(false)"
                        class="text-emerald-200 hover:text-white px-2 py-1 rounded-lg hover:bg-emerald-900 cursor-pointer">
                    ✕
                </button>
            </div>

            <!-- Kartu Profil Transparan Modern -->
            <div class="p-4 m-3 rounded-2xl bg-emerald-950/60 backdrop-blur-md border border-white/20 shadow-lg anim-float-soft shrink-0">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-xl bg-gradient-to-br from-emerald-500 to-teal-500 border border-lime-300/50 flex items-center justify-center font-extrabold text-white text-sm shrink-0 shadow-sm">
                        <?= strtoupper(substr($userName, 0, 1)) ?>
                    </div>
                    <div class="min-w-0">
                        <div class="text-sm font-bold text-white truncate drop-shadow-2xs"><?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="text-[11px] text-emerald-100/90 truncate">NIM/NIK: <?= htmlspecialchars($nimNik, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>
                <div class="mt-2.5 inline-flex items-center gap-1.5 text-[10px] font-bold uppercase tracking-wider px-2.5 py-0.5 rounded-full bg-emerald-950/75 text-lime-300 border border-lime-300/30">
                    <span class="w-1.5 h-1.5 rounded-full bg-lime-300"></span>
                    Role: <?= htmlspecialchars($role, ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>

            <!-- Daftar Menu -->
            <nav aria-label="Menu Sidebar" class="flex-1 px-3 pb-4 space-y-1.5 overflow-y-auto">
                <?php foreach ($allowedMenus as $item): ?>
                    <?php $isActive = ($activeNav === $item['key']); ?>
                    <a href="<?= htmlspecialchars(baseUrl($item['href']), ENT_QUOTES, 'UTF-8') ?>"
                       class="group flex items-center justify-between px-3.5 py-2.5 rounded-xl text-sm font-semibold backdrop-blur-xs transition-all duration-200 <?= $isActive ? 'bg-gradient-to-r from-emerald-600/90 to-teal-600/90 text-white shadow-md border border-lime-300/40 translate-x-0.5' : 'bg-emerald-950/45 text-white/95 border border-white/10 hover:bg-emerald-900/75 hover:border-white/25 hover:translate-x-0.5' ?>">
                        <span class="drop-shadow-2xs"><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="w-2 h-2 rounded-full transition <?= $isActive ? 'bg-lime-300 scale-100' : 'bg-lime-300/0 group-hover:bg-lime-300/80' ?>"></span>
                    </a>
                <?php endforeach; ?>
            </nav>
        </div>

        <div class="relative z-10 p-3.5 border-t border-white/15 bg-emerald-950/75 backdrop-blur-md shrink-0">
            <div class="flex items-center justify-between text-[11px] text-emerald-100">
                <span class="font-semibold">UNWAHAS Event Hub</span>
                <span class="px-2 py-0.5 rounded-md bg-emerald-800/90 text-lime-300 font-bold text-[10px] border border-lime-300/25">v1.0</span>
            </div>
        </div>
    </aside>

    <!-- AREA KONTEN: TOPBAR + MAIN -->
    <div class="flex-1 flex flex-col min-w-0">
        <div class="bg-white/90 backdrop-blur border-b border-slate-200/90 px-4 sm:px-6 py-3.5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 shadow-2xs">
            <div class="min-w-0">
                <div class="flex items-center gap-1.5 text-[11px] font-semibold text-emerald-700 uppercase tracking-wider">
                    <span>HadirAcara</span>
                    <span class="text-slate-400">/</span>
                    <span class="text-slate-500"><?= htmlspecialchars($role, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <h1 class="text-lg sm:text-xl font-extrabold text-slate-900 truncate mt-0.5">
                    <?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?>
                </h1>
            </div>

            <div class="flex items-center justify-between sm:justify-end gap-2 text-xs text-slate-500">
                <span class="truncate"><?= htmlspecialchars($subLabel, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        </div>

        <main class="anim-fade-up flex-1 p-4 sm:p-6 max-w-7xl w-full mx-auto">

<script>
const NOTIF_STORAGE_KEY = 'hadiracara_notif_read_u<?= $userId ?>';
let notifItems = <?= json_encode($initialNotifications, JSON_UNESCAPED_UNICODE) ?>;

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
            return '<div class="p-5 text-center text-xs text-slate-500">Belum ada notifikasi.</div>';
        }
        return items.map(item => {
            const unreadStyle = item.is_read
                ? 'bg-white text-slate-600'
                : 'bg-emerald-50/70 text-slate-800';
            const dotStyle = item.is_read
                ? 'bg-slate-300'
                : 'bg-emerald-600';
            const statusText = item.is_read ? 'Dibaca' : 'Tandai dibaca';

            return `
                <button type="button" onclick="markSingleNotifRead('${escapeHtml(item.id)}')"
                        class="w-full text-left px-4 py-3 hover:bg-emerald-50/90 transition flex items-start gap-3 cursor-pointer ${unreadStyle}">
                    <span class="mt-1.5 w-2 h-2 rounded-full shrink-0 ${dotStyle}"></span>
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-bold text-slate-900 truncate">${escapeHtml(item.judul)}</span>
                            <span class="text-[10px] text-slate-400 shrink-0">${escapeHtml(item.waktu)}</span>
                        </div>
                        <p class="text-xs text-slate-600 mt-0.5 line-clamp-2">${escapeHtml(item.pesan)}</p>
                        <div class="mt-1 text-[10px] font-bold ${item.is_read ? 'text-slate-400' : 'text-emerald-700'}">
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
