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
        @keyframes popIn {
            from {
                opacity: 0;
                transform: scale(0.9) translateY(10px);
            }
            to {
                opacity: 1;
                transform: scale(1) translateY(0);
            }
        }
        .anim-float {
            animation: floatSlow 5.5s ease-in-out infinite;
        }
        .login-enter {
            animation: fadeSlideUp 0.5s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .modal-pop {
            animation: popIn 0.3s cubic-bezier(0.16, 1, 0.3, 1) both;
        }
    </style>
</head>
<body class="min-h-screen bg-gradient-to-br from-emerald-50 via-teal-50/50 to-slate-100 text-slate-800 flex items-center justify-center p-3 sm:p-6">

<!-- Pop-up / Modal Notifikasi -->
<?php if ($errorMsg !== '' || $loggedOut): ?>
    <?php
        $isError = $errorMsg !== '';
        $popupTitle = $isError ? 'Login Gagal' : 'Berhasil Keluar';
        $popupText  = $isError ? $errorMsg : 'Anda telah keluar dari sistem dengan aman.';
    ?>
    <div id="statusModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/45 backdrop-blur-sm transition-opacity duration-200">
        <div class="modal-pop w-full max-w-sm bg-white rounded-3xl shadow-2xl border border-slate-100 p-6 sm:p-7 text-center relative">
            <button type="button" onclick="closeModal()" aria-label="Tutup"
                    class="absolute top-4 right-4 w-8 h-8 rounded-full flex items-center justify-center text-slate-400 hover:bg-slate-100 hover:text-slate-600 transition cursor-pointer">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                </svg>
            </button>

            <div class="mx-auto w-14 h-14 rounded-2xl flex items-center justify-center mb-4 <?= $isError ? 'bg-rose-50 text-rose-600 ring-8 ring-rose-50/50' : 'bg-emerald-50 text-emerald-600 ring-8 ring-emerald-50/50' ?>">
                <?php if ($isError): ?>
                    <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/>
                    </svg>
                <?php else: ?>
                    <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                <?php endif; ?>
            </div>

            <h3 class="text-lg font-extrabold text-slate-900">
                <?= htmlspecialchars($popupTitle, ENT_QUOTES, 'UTF-8') ?>
            </h3>
            <p class="text-sm text-slate-500 mt-1.5 leading-relaxed">
                <?= htmlspecialchars($popupText, ENT_QUOTES, 'UTF-8') ?>
            </p>

            <button type="button" onclick="closeModal()"
                    class="mt-6 w-full py-2.5 px-4 rounded-xl text-sm font-bold text-white shadow-md transition active:scale-[0.98] cursor-pointer <?= $isError ? 'bg-rose-600 hover:bg-rose-500 shadow-rose-600/20' : 'bg-emerald-700 hover:bg-emerald-600 shadow-emerald-700/20' ?>">
                Mengerti
            </button>
        </div>
    </div>
<?php endif; ?>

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
                <label for="password" class="block text-xs sm:text-sm font-semibold text-slate-700 mb-1.5">
                    Password
                </label>
                <div class="relative">
                    <input type="password" id="password" name="password" required
                           placeholder="Masukkan password"
                           class="w-full pl-4 pr-11 py-3 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 focus:border-emerald-600 transition">
                    <button type="button" onclick="togglePassword()" id="togglePassBtn"
                            aria-label="Tampilkan password"
                            class="absolute inset-y-0 right-0 pr-3.5 flex items-center text-slate-400 hover:text-emerald-700 transition cursor-pointer">
                        <!-- Ikon Mata Terbuka (default) -->
                        <svg id="eyeOpen" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z"/>
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                        </svg>
                        <!-- Ikon Mata Dicoret (tersembunyi) -->
                        <svg id="eyeClosed" class="w-5 h-5 hidden" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.45 10.45 0 0112 4.5c4.756 0 8.773 3.162 10.065 7.498a10.523 10.523 0 01-4.293 5.774M6.228 6.228L3 3m3.228 3.228l3.65 3.65m7.894 7.894L21 21m-3.228-3.228l-3.65-3.65m0 0a3 3 0 10-4.243-4.243m4.242 4.242L9.88 9.88"/>
                        </svg>
                    </button>
                </div>
            </div>

            <!-- Ingat Saya -->
            <div class="flex items-center justify-between pt-0.5">
                <label class="inline-flex items-center gap-2 cursor-pointer select-none">
                    <input type="checkbox" name="remember" id="remember" value="1"
                           class="w-4 h-4 rounded border-slate-300 text-emerald-700 focus:ring-emerald-600 cursor-pointer">
                    <span class="text-xs sm:text-sm text-slate-600 font-medium">Ingat saya</span>
                </label>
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
    const eyeOpen = document.getElementById('eyeOpen');
    const eyeClosed = document.getElementById('eyeClosed');
    const btn = document.getElementById('togglePassBtn');
    if (!input) return;

    const isHidden = input.type === 'password';
    input.type = isHidden ? 'text' : 'password';
    eyeOpen.classList.toggle('hidden', isHidden);
    eyeClosed.classList.toggle('hidden', !isHidden);
    btn.setAttribute('aria-label', isHidden ? 'Sembunyikan password' : 'Tampilkan password');
}

function closeModal() {
    const modal = document.getElementById('statusModal');
    if (!modal) return;
    modal.classList.add('opacity-0');
    setTimeout(() => modal.remove(), 200);
}

// Tutup modal saat klik area luar atau tekan Escape
const modalEl = document.getElementById('statusModal');
if (modalEl) {
    modalEl.addEventListener('click', (e) => {
        if (e.target === modalEl) closeModal();
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') closeModal();
    });
}
</script>
</body>
</html>