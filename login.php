<?php
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/auth_helper.php';

if (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
    redirectByRole($_SESSION['role']);
}

$messages = [
    'kosong'      => 'Silakan isi email atau NIM/NIK serta password.',
    'kredensial'  => 'Email/NIM/NIK atau password tidak sesuai.',
    'nonaktif'    => 'Akun Anda sedang nonaktif. Hubungi Admin.',
    'belum_login' => 'Silakan login terlebih dahulu untuk mengakses halaman.',
];

$errorKey  = $_GET['error'] ?? '';
$errorMsg  = $messages[$errorKey] ?? '';
$loggedOut = isset($_GET['logout']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login — HadirAcara UNWAHAS</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        @keyframes floatSlow {
            0%, 100% { transform: translateY(0px); }
            50% { transform: translateY(-9px); }
        }
        @keyframes fadeSlideUp {
            from {
                opacity: 0;
                transform: translateY(16px) scale(0.99);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }
        .anim-float {
            animation: floatSlow 5.5s ease-in-out infinite;
        }
        .login-enter {
            animation: fadeSlideUp 0.5s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
    </style>
</head>
<body class="min-h-screen bg-gradient-to-br from-emerald-50 via-teal-50/50 to-slate-100 text-slate-800 flex items-center justify-center p-3 sm:p-6">

<div class="login-enter w-full max-w-5xl bg-white rounded-3xl shadow-2xl border border-emerald-100/90 overflow-hidden grid grid-cols-1 lg:grid-cols-12">

    <!-- Bagian Kiri: Visual & Identitas Kampus -->
    <div class="relative lg:col-span-6 bg-gradient-to-br from-emerald-800 via-emerald-900 to-teal-950 text-white p-7 sm:p-10 flex flex-col justify-between overflow-hidden">
        <div class="pointer-events-none absolute -top-14 -right-14 w-48 h-48 rounded-full bg-emerald-400/15 blur-xl"></div>
        <div class="pointer-events-none absolute -bottom-16 -left-12 w-56 h-56 rounded-full bg-teal-300/10 blur-xl"></div>

        <div class="relative z-10 flex items-center justify-between gap-2">
            <span class="inline-flex items-center gap-2 text-xs font-semibold bg-white/10 border border-white/15 px-3 py-1 rounded-full text-emerald-100">
                <span class="w-2 h-2 rounded-full bg-lime-300"></span>
                UNWAHAS
            </span>
            <a href="<?= htmlspecialchars(baseUrl('index.php'), ENT_QUOTES, 'UTF-8') ?>"
               class="text-xs font-semibold text-emerald-200 hover:text-white transition">
                ← Kembali ke Beranda
            </a>
        </div>

        <div class="relative z-10 my-6 flex flex-col items-center text-center">
            <div class="w-full max-w-xs anim-float">
                <svg viewBox="0 0 360 220" class="w-full h-auto drop-shadow-md" xmlns="http://www.w3.org/2000/svg">
                    <circle cx="180" cy="112" r="82" fill="#10b981" opacity="0.18"/>
                    <rect x="85" y="42" width="190" height="136" rx="18" fill="#ffffff" fill-opacity="0.1" stroke="#6ee7b7" stroke-opacity="0.45" stroke-width="1.5"/>
                    <circle cx="180" cy="88" r="22" fill="#34d399" fill-opacity="0.28" stroke="#a7f3d0" stroke-width="2"/>
                    <circle cx="180" cy="83" r="7" fill="#ecfdf5"/>
                    <path d="M167 100 C169 92, 191 92, 193 100" stroke="#ecfdf5" stroke-width="2.5" fill="none" stroke-linecap="round"/>
                    <rect x="115" y="124" width="130" height="10" rx="5" fill="#a7f3d0" opacity="0.65"/>
                    <rect x="135" y="142" width="90" height="8" rx="4" fill="#6ee7b7" opacity="0.4"/>
                </svg>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-white mt-2">
                HADIRACARA
            </h1>
            <p class="text-xs sm:text-sm text-emerald-200 mt-1.5 max-w-sm leading-relaxed">
                Masuk sesuai peran Anda (Admin, Petugas, atau Peserta) untuk mengakses layanan kegiatan Universitas Wahid Hasyim.
            </p>
        </div>

        <div class="relative z-10 text-xs text-emerald-200/80 border-t border-white/10 pt-3.5 flex items-center justify-between">
            <span>Keamanan sesi terenkripsi</span>
            <span>WIB (Asia/Jakarta)</span>
        </div>
    </div>

    <!-- Bagian Kanan: Form Login -->
    <div class="lg:col-span-6 p-7 sm:p-11 flex flex-col justify-center bg-white">
        <div class="mb-6">
            <span class="text-xs font-bold uppercase tracking-wider text-emerald-700">Autentikasi Sistem</span>
            <h2 class="text-2xl sm:text-3xl font-extrabold text-slate-900 mt-1">Masuk ke Akun</h2>
            <p class="text-xs sm:text-sm text-slate-500 mt-1">
                Gunakan email atau NIM/NIK yang sudah terdaftar.
            </p>
        </div>

        <?php if ($errorMsg !== ''): ?>
            <div class="mb-4 px-4 py-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs sm:text-sm font-medium">
                <?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <?php if ($loggedOut): ?>
            <div class="mb-4 px-4 py-3 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs sm:text-sm font-medium">
                Anda telah keluar dari sistem.
            </div>
        <?php endif; ?>

        <form action="<?= htmlspecialchars(baseUrl('proses_login.php'), ENT_QUOTES, 'UTF-8') ?>" method="POST" class="space-y-4">
            <div>
                <label for="login_id" class="block text-xs sm:text-sm font-semibold text-slate-700 mb-1.5">
                    Email atau NIM / NIK
                </label>
                <input type="text" id="login_id" name="login_id" required autofocus
                       placeholder="contoh: 210101001 atau nama@unwahas.ac.id"
                       class="w-full px-4 py-3 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 focus:border-emerald-600 transition">
            </div>

            <div>
                <div class="flex items-center justify-between mb-1.5">
                    <label for="password" class="block text-xs sm:text-sm font-semibold text-slate-700">
                        Password
                    </label>
                    <button type="button" onclick="togglePassword()" class="text-xs font-semibold text-emerald-700 hover:text-emerald-800 transition cursor-pointer">
                        Lihat / Sembunyikan
                    </button>
                </div>
                <input type="password" id="password" name="password" required
                       placeholder="Masukkan password"
                       class="w-full px-4 py-3 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 focus:border-emerald-600 transition">
            </div>

            <button type="submit"
                    class="w-full py-3 px-5 rounded-xl bg-emerald-700 hover:bg-emerald-600 active:scale-[0.99] text-white text-sm font-bold shadow-md shadow-emerald-700/20 transition-all duration-200 cursor-pointer">
                Masuk Sekarang
            </button>
        </form>
    </div>
</div>

<script>
function togglePassword() {
    const input = document.getElementById('password');
    if (!input) return;
    input.type = input.type === 'password' ? 'text' : 'password';
}
</script>
</body>
</html>
