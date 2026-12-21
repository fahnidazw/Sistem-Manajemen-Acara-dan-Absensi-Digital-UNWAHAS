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
    <title>Selamat Datang — HadirAcara UNWAHAS</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        @keyframes floatSlow {
            0%, 100% { transform: translateY(0px) rotate(0deg); }
            50% { transform: translateY(-10px) rotate(1.5deg); }
        }
        @keyframes floatReverse {
            0%, 100% { transform: translateY(0px) scale(1); }
            50% { transform: translateY(8px) scale(1.03); }
        }
        @keyframes pulseRing {
            0%, 100% { transform: scale(1); opacity: 0.45; }
            50% { transform: scale(1.08); opacity: 0.2; }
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
            animation: fadeSlideIn 0.55s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .page-exit {
            opacity: 0 !important;
            transform: translateX(-24px) scale(0.985) !important;
            filter: blur(4px);
        }
        @keyframes fadeSlideIn {
            from {
                opacity: 0;
                transform: translateY(14px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
    </style>
</head>
<body id="welcome-body" class="min-h-screen bg-gradient-to-br from-emerald-50 via-teal-50/60 to-slate-100 text-slate-800 flex items-center justify-center p-3 sm:p-6 transition-all duration-500 ease-out">

<div class="page-enter relative w-full max-w-6xl min-h-[560px] lg:min-h-[620px] bg-white rounded-3xl shadow-2xl border border-emerald-100/80 overflow-hidden grid grid-cols-1 lg:grid-cols-12">

    <!-- Bagian Kiri: Panel Berlekuk Emerald UNWAHAS -->
    <div class="relative lg:col-span-5 bg-gradient-to-br from-emerald-700 via-emerald-800 to-teal-900 text-white p-7 sm:p-10 flex flex-col justify-between overflow-hidden">
        <div class="pointer-events-none absolute -top-12 -left-12 w-44 h-44 rounded-3xl border-[14px] border-emerald-500/20 rotate-12 anim-float-alt"></div>
        <div class="pointer-events-none absolute bottom-14 -left-10 w-36 h-36 rounded-full border-[12px] border-teal-300/15 anim-float"></div>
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
            <div class="mt-5 text-xs uppercase tracking-[0.2em] text-emerald-200 font-semibold">HADIRACARA</div>
        </div>

        <div class="relative z-20 my-8 lg:my-0 lg:pr-4">
            <h1 class="text-3xl sm:text-4xl font-extrabold tracking-tight leading-tight">
                Selamat Datang!
            </h1>
            <p class="mt-3 text-sm sm:text-base text-emerald-100/95 leading-relaxed max-w-sm">
                Kelola acara kampus, pendaftaran peserta, check-in QR/KTM, serta rekap kehadiran UNWAHAS dalam satu platform terpadu.
            </p>

            <div class="mt-7 flex flex-wrap items-center gap-3">
                <a id="btn-go-login" href="<?= htmlspecialchars(baseUrl('login.php'), ENT_QUOTES, 'UTF-8') ?>"
                   class="group inline-flex items-center justify-center gap-2 px-7 py-3 rounded-full border-2 border-white bg-white/10 hover:bg-white text-white hover:text-emerald-900 font-bold text-sm tracking-wide shadow-lg transition-all duration-300">
                    <span>MASUK KE AKUN</span>
                    <span class="transition-transform duration-300 group-hover:translate-x-1">→</span>
                </a>
            </div>
        </div>

        <div class="relative z-20 text-xs text-emerald-200/85 pt-4 border-t border-white/15">
            Event & Attendance Management System • UNWAHAS
        </div>
    </div>

    <!-- Bagian Kanan: Visual Ilustrasi & Showcase Interaktif -->
    <div class="relative lg:col-span-7 bg-gradient-to-br from-slate-50 via-emerald-50/40 to-teal-50/70 p-6 sm:p-10 flex flex-col justify-between overflow-hidden">
        <div class="pointer-events-none absolute -top-20 -right-20 w-72 h-72 rounded-full bg-emerald-200/35 blur-2xl anim-float-alt"></div>
        <div class="pointer-events-none absolute -bottom-24 left-10 w-80 h-80 rounded-full bg-teal-200/35 blur-2xl anim-float"></div>

        <div class="relative z-10 flex flex-wrap items-center justify-between gap-2">
            <span class="text-xs font-semibold text-emerald-800 bg-emerald-100/90 px-3 py-1 rounded-full">
                Platform Manajemen Acara Kampus
            </span>
            <span class="text-xs font-medium text-slate-500">
                Real-Time Check-In & Rekap
            </span>
        </div>

        <div class="relative z-10 my-6 flex items-center justify-center">
            <div class="w-full max-w-lg anim-float">
                <svg viewBox="0 0 540 340" class="w-full h-auto drop-shadow-md" xmlns="http://www.w3.org/2000/svg">
                    <circle cx="285" cy="175" r="128" fill="#d1fae5" opacity="0.75"/>
                    <circle cx="425" cy="82" r="24" fill="#99f6e4" opacity="0.8"/>
                    <rect x="78" y="64" width="28" height="28" rx="7" fill="#a7f3d0" transform="rotate(-14 78 64)"/>

                    <rect x="115" y="58" width="290" height="196" rx="20" fill="#ffffff" stroke="#a7f3d0" stroke-width="2"/>
                    <rect x="115" y="58" width="290" height="42" rx="20" fill="#065f46"/>
                    <rect x="115" y="80" width="290" height="20" fill="#065f46"/>
                    <circle cx="138" cy="79" r="5" fill="#6ee7b7"/>
                    <circle cx="154" cy="79" r="5" fill="#fde047"/>
                    <circle cx="170" cy="79" r="5" fill="#fda4af"/>
                    <text x="190" y="83" fill="#ecfdf5" font-size="11" font-family="sans-serif" font-weight="bold">UNWAHAS EVENT MONITOR</text>

                    <rect x="138" y="168" width="26" height="58" rx="6" fill="#a7f3d0"/>
                    <rect x="174" y="142" width="26" height="84" rx="6" fill="#34d399"/>
                    <rect x="210" y="122" width="26" height="104" rx="6" fill="#059669"/>
                    <rect x="246" y="152" width="26" height="74" rx="6" fill="#10b981"/>

                    <rect x="292" y="118" width="94" height="110" rx="14" fill="#f0fdf4" stroke="#6ee7b7" stroke-width="1.5"/>
                    <rect x="306" y="130" width="24" height="24" rx="4" fill="#064e3b"/>
                    <rect x="348" y="130" width="24" height="24" rx="4" fill="#064e3b"/>
                    <rect x="306" y="172" width="24" height="24" rx="4" fill="#064e3b"/>
                    <rect x="340" y="164" width="10" height="10" rx="2" fill="#059669"/>
                    <rect x="356" y="176" width="16" height="16" rx="3" fill="#065f46"/>
                    <text x="339" y="216" text-anchor="middle" fill="#047857" font-size="9.5" font-family="sans-serif" font-weight="bold">QR CHECK-IN</text>

                    <g class="anim-float-alt">
                        <rect x="52" y="218" width="154" height="58" rx="15" fill="#ffffff" stroke="#cbd5e1" stroke-width="1.5"/>
                        <circle cx="80" cy="247" r="14" fill="#d1fae5"/>
                        <path d="M74 247 L78 251 L87 242" stroke="#047857" stroke-width="2.5" fill="none" stroke-linecap="round" stroke-linejoin="round"/>
                        <text x="103" y="243" fill="#0f172a" font-size="11" font-family="sans-serif" font-weight="bold">Validasi Instan</text>
                        <text x="103" y="258" fill="#64748b" font-size="9.5" font-family="sans-serif">QR • KTM • Manual</text>
                    </g>

                    <g class="anim-float-alt">
                        <rect x="366" y="34" width="142" height="52" rx="14" fill="#065f46"/>
                        <text x="437" y="56" text-anchor="middle" fill="#a7f3d0" font-size="9.5" font-family="sans-serif" font-weight="bold">KEHADIRAN REAL-TIME</text>
                        <text x="437" y="74" text-anchor="middle" fill="#ffffff" font-size="13" font-family="sans-serif" font-weight="bold">Otomatis & Akurat</text>
                    </g>
                </svg>
            </div>
        </div>

        <div class="relative z-10 grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div class="bg-white/85 backdrop-blur-xs border border-emerald-100 rounded-2xl p-3.5 shadow-2xs">
                <div class="text-xs font-bold text-emerald-800">01 • Manajemen Acara</div>
                <div class="text-xs text-slate-600 mt-0.5">Jadwal, kuota, sesi, & dokumentasi.</div>
            </div>
            <div class="bg-white/85 backdrop-blur-xs border border-emerald-100 rounded-2xl p-3.5 shadow-2xs">
                <div class="text-xs font-bold text-emerald-800">02 • Multi-Metode Absen</div>
                <div class="text-xs text-slate-600 mt-0.5">QR unik peserta, barcode KTM, & manual.</div>
            </div>
            <div class="bg-white/85 backdrop-blur-xs border border-emerald-100 rounded-2xl p-3.5 shadow-2xs">
                <div class="text-xs font-bold text-emerald-800">03 • Laporan & Sertifikat</div>
                <div class="text-xs text-slate-600 mt-0.5">Rekap kehadiran & terbit sertifikat.</div>
            </div>
        </div>
    </div>
</div>

<script>
const loginBtn = document.getElementById('btn-go-login');
const bodyEl   = document.getElementById('welcome-body');

if (loginBtn && bodyEl) {
    loginBtn.addEventListener('click', function (e) {
        const href = this.getAttribute('href');
        if (!href) return;
        e.preventDefault();
        bodyEl.classList.add('page-exit');
        setTimeout(() => {
            window.location.href = href;
        }, 320);
    });
}
</script>
</body>
</html>
