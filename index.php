<?php
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/auth_helper.php';

if (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
    redirectByRole($_SESSION['role']);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Selamat Datang — Hadira UNWAHAS</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        @view-transition {
            navigation: auto;
        }
        ::view-transition-old(root),
        ::view-transition-new(root) {
            animation-duration: 0.45s;
            animation-timing-function: cubic-bezier(0.22, 1, 0.36, 1);
        }

        @keyframes floatSlow {
            0%, 100% { transform: translateY(0px) rotate(0deg); }
            50% { transform: translateY(-8px) rotate(1.2deg); }
        }
        @keyframes floatReverse {
            0%, 100% { transform: translateY(0px) scale(1); }
            50% { transform: translateY(7px) scale(1.025); }
        }
        @keyframes pulseRing {
            0%, 100% { transform: scale(1); opacity: 0.45; }
            50% { transform: scale(1.07); opacity: 0.2; }
        }
        @keyframes fadeSlideIn {
            from {
                opacity: 0;
                transform: translateY(10px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .anim-float {
            animation: floatSlow 5.5s ease-in-out infinite;
        }
        .anim-float-alt {
            animation: floatReverse 6.5s ease-in-out infinite;
        }
        .anim-ring {
            animation: pulseRing 4.5s ease-in-out infinite;
        }
        .page-enter {
            animation: fadeSlideIn 0.42s cubic-bezier(0.22, 1, 0.36, 1) both;
        }

        /* Transisi geser menyamping smooth antar halaman */
        .smooth-wipe-layer {
            position: fixed;
            inset: 0;
            z-index: 60;
            pointer-events: none;
            transform: translateX(100%);
            transition: transform 0.48s cubic-bezier(0.22, 1, 0.36, 1);
            background: linear-gradient(135deg, #047857 0%, #065f46 60%, #115e59 100%);
            box-shadow: -18px 0 40px rgba(6, 95, 70, 0.22);
        }
        .smooth-wipe-layer.is-active {
            transform: translateX(0%);
        }
        .card-smooth-shift {
            opacity: 0.35;
            transform: translateX(-22px);
            transition: opacity 0.38s cubic-bezier(0.22, 1, 0.36, 1),
                        transform 0.48s cubic-bezier(0.22, 1, 0.36, 1);
        }

        @media (prefers-reduced-motion: reduce) {
            .anim-float, .anim-float-alt, .anim-ring, .page-enter, .smooth-wipe-layer, .card-smooth-shift {
                animation: none !important;
                transition: none !important;
            }
        }
    </style>
</head>
<body id="welcome-body" class="min-h-screen lg:h-screen lg:overflow-hidden bg-gradient-to-br from-emerald-50 via-teal-50/60 to-slate-100 text-slate-800 flex items-center justify-center p-3 sm:p-5">

<div id="smoothWipe" class="smooth-wipe-layer" aria-hidden="true"></div>

<div id="indexCard" class="page-enter relative w-full max-w-5xl min-h-[480px] lg:min-h-[520px] bg-white rounded-3xl shadow-2xl border border-emerald-100/80 overflow-hidden grid grid-cols-1 lg:grid-cols-12">

    <!-- Bagian Kiri: Panel Berlekuk Emerald UNWAHAS -->
    <div class="relative lg:col-span-5 bg-gradient-to-br from-emerald-700 via-emerald-800 to-teal-900 text-white p-6 sm:p-8 flex flex-col justify-between overflow-hidden">
        <div class="pointer-events-none absolute -top-12 -left-12 w-40 h-40 rounded-3xl border-[14px] border-emerald-500/20 rotate-12 anim-float-alt"></div>
        <div class="pointer-events-none absolute bottom-12 -left-10 w-32 h-32 rounded-full border-[12px] border-teal-300/15 anim-float"></div>
        <div class="pointer-events-none absolute top-1/3 -right-8 w-24 h-24 rounded-full bg-lime-300/10 anim-ring"></div>

        <svg class="hidden lg:block pointer-events-none absolute top-0 -right-12 h-full w-24 text-white z-10" viewBox="0 0 100 600" preserveAspectRatio="none" fill="currentColor">
            <path d="M0,0 L100,0 C55,95 85,180 48,275 C15,360 72,455 32,600 L0,600 Z"></path>
            <path d="M0,0 L100,0 C68,100 96,185 60,275 C28,358 84,452 46,600 L0,600 Z" opacity="0.22"></path>
        </svg>

        <div class="relative z-20">
            <div class="inline-flex items-center gap-2.5 bg-white/10 backdrop-blur-xs border border-white/15 px-3.5 py-1.5 rounded-full">
                <span class="w-2.5 h-2.5 rounded-full bg-lime-300 animate-pulse"></span>
                <span class="text-xs font-semibold tracking-wide text-emerald-100">Universitas Wahid Hasyim</span>
            </div>
            <div class="mt-4 text-xs uppercase tracking-[0.2em] text-emerald-200 font-semibold">HADIRA • HADIR ACARA</div>
        </div>

        <div class="relative z-20 my-5 lg:my-0 lg:pr-4">
            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight leading-tight">
                Selamat Datang!
            </h1>
            <p class="mt-3 text-xs sm:text-sm text-emerald-100/95 leading-relaxed max-w-sm">
                <strong class="font-bold text-white">Hadira (Hadir Acara)</strong> adalah aplikasi daftar hadir acara yang digunakan untuk mencatat kehadiran peserta pada berbagai kegiatan kampus UNWAHAS.
            </p>

            <div class="mt-6 flex flex-wrap items-center gap-3">
                <a id="btn-go-login" href="<?= htmlspecialchars(baseUrl('login.php?glide=1'), ENT_QUOTES, 'UTF-8') ?>"
                   class="group inline-flex items-center justify-center gap-2 px-6 py-2.5 rounded-full border-2 border-white bg-white/10 hover:bg-white text-white hover:text-emerald-900 font-bold text-xs sm:text-sm tracking-wide shadow-lg transition-all duration-300">
                    <span>MASUK KE AKUN</span>
                    <span class="transition-transform duration-300 group-hover:translate-x-1">→</span>
                </a>
            </div>
        </div>

        <div class="relative z-20 text-xs text-emerald-200/85 pt-3.5 border-t border-white/15">
            Aplikasi Daftar Hadir Acara • UNWAHAS
        </div>
    </div>

    <!-- Bagian Kanan: Visual Ilustrasi & Penjelasan Singkat Hadira -->
    <div class="relative lg:col-span-7 bg-gradient-to-br from-slate-50 via-emerald-50/40 to-teal-50/70 p-5 sm:p-7 flex flex-col justify-between overflow-hidden">
        <div class="pointer-events-none absolute -top-20 -right-20 w-72 h-72 rounded-full bg-emerald-200/35 blur-2xl anim-float-alt"></div>
        <div class="pointer-events-none absolute -bottom-24 left-10 w-80 h-80 rounded-full bg-teal-200/35 blur-2xl anim-float"></div>
        <div class="pointer-events-none absolute top-16 right-14 w-24 h-24 rounded-2xl border-4 border-emerald-300/25 rotate-12 anim-float-alt"></div>
        <div class="pointer-events-none absolute bottom-16 right-8 w-16 h-16 rounded-full bg-teal-300/20 anim-ring"></div>

        <div class="relative z-10 flex flex-wrap items-center justify-between gap-2">
            <span class="text-xs font-semibold text-emerald-800 bg-emerald-100/90 px-3 py-1 rounded-full">
                Tentang Aplikasi Hadira
            </span>
            <span class="text-xs font-medium text-slate-500">
                Daftar Hadir Acara Kampus
            </span>
        </div>

        <div class="relative z-10 my-3 flex flex-col items-center justify-center">
            <div class="w-full max-w-sm anim-float">
                <svg viewBox="0 0 540 310" class="w-full h-auto drop-shadow-md" xmlns="http://www.w3.org/2000/svg">
                    <circle cx="275" cy="155" r="118" fill="#d1fae5" opacity="0.75"/>
                    <circle cx="425" cy="72" r="22" fill="#99f6e4" opacity="0.8"/>
                    <rect x="78" y="54" width="26" height="26" rx="7" fill="#a7f3d0" transform="rotate(-14 78 54)"/>

                    <rect x="115" y="46" width="290" height="186" rx="20" fill="#ffffff" stroke="#a7f3d0" stroke-width="2"/>
                    <rect x="115" y="46" width="290" height="40" rx="20" fill="#065f46"/>
                    <rect x="115" y="66" width="290" height="20" fill="#065f46"/>
                    <circle cx="138" cy="66" r="5" fill="#6ee7b7"/>
                    <circle cx="154" cy="66" r="5" fill="#fde047"/>
                    <circle cx="170" cy="66" r="5" fill="#fda4af"/>
                    <text x="190" y="70" fill="#ecfdf5" font-size="11" font-family="sans-serif" font-weight="bold">HADIRA • UNWAHAS</text>

                    <rect x="138" y="106" width="136" height="12" rx="6" fill="#d1fae5"/>
                    <rect x="138" y="128" width="110" height="10" rx="5" fill="#e2e8f0"/>
                    <rect x="138" y="148" width="124" height="10" rx="5" fill="#e2e8f0"/>
                    <rect x="138" y="174" width="84" height="26" rx="10" fill="#059669"/>
                    <text x="180" y="191" text-anchor="middle" fill="#ffffff" font-size="10" font-family="sans-serif" font-weight="bold">DAFTAR HADIR</text>

                    <rect x="296" y="106" width="88" height="102" rx="14" fill="#f0fdf4" stroke="#6ee7b7" stroke-width="1.5"/>
                    <circle cx="340" cy="142" r="18" fill="#d1fae5"/>
                    <path d="M332 142 L338 148 L349 136" stroke="#047857" stroke-width="3" fill="none" stroke-linecap="round" stroke-linejoin="round"/>
                    <text x="340" y="182" text-anchor="middle" fill="#047857" font-size="9.5" font-family="sans-serif" font-weight="bold">HADIR ACARA</text>

                    <g class="anim-float-alt">
                        <rect x="52" y="206" width="164" height="52" rx="14" fill="#ffffff" stroke="#cbd5e1" stroke-width="1.5"/>
                        <circle cx="78" cy="232" r="12" fill="#d1fae5"/>
                        <path d="M73 232 L77 236 L84 228" stroke="#047857" stroke-width="2.3" fill="none" stroke-linecap="round" stroke-linejoin="round"/>
                        <text x="98" y="229" fill="#0f172a" font-size="10.5" font-family="sans-serif" font-weight="bold">Hadira (Hadir Acara)</text>
                        <text x="98" y="244" fill="#64748b" font-size="9" font-family="sans-serif">Presensi kegiatan kampus</text>
                    </g>
                </svg>
            </div>
        </div>

        <div class="relative z-10 bg-white/85 backdrop-blur-xs border border-emerald-100 rounded-2xl px-4 py-3 shadow-2xs text-xs text-slate-600 leading-relaxed">
            <span class="font-bold text-emerald-800">Hadira</span> membantu pendataan kehadiran peserta acara secara terpusat dan teratur untuk kegiatan di Universitas Wahid Hasyim.
        </div>
    </div>
</div>

<script>
const loginBtn   = document.getElementById('btn-go-login');
const smoothWipe = document.getElementById('smoothWipe');
const indexCard  = document.getElementById('indexCard');

if (loginBtn) {
    loginBtn.addEventListener('click', function (e) {
        const href = this.getAttribute('href');
        if (!href) return;
        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }
        e.preventDefault();
        if (indexCard) indexCard.classList.add('card-smooth-shift');
        if (smoothWipe) smoothWipe.classList.add('is-active');
        setTimeout(() => {
            window.location.href = href;
        }, 420);
    });
}
</script>
</body>
</html>
