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

// Ambil ID login terakhir jika sebelumnya memilih "Ingat saya"
$rememberedLoginId = '';
$isRememberChecked = false;
if (!empty($_COOKIE['hadira_remember_id'])) {
    $rememberedLoginId = trim((string) $_COOKIE['hadira_remember_id']);
    $isRememberChecked = ($rememberedLoginId !== '');
}

$logoUnwahasUrl = htmlspecialchars(baseUrl('asset/img/Unwahas.png'), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login — Hadira UNWAHAS</title>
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

        @keyframes levitateLogo {
            0%, 100% {
                transform: translate3d(0px, 0px, 0px) rotate(-0.8deg);
            }
            50% {
                transform: translate3d(0px, -11px, 0px) rotate(1deg);
            }
        }
        @keyframes rayGlowPulse {
            0%, 100% {
                transform: scale(0.92);
                opacity: 0.72;
            }
            50% {
                transform: scale(1.1);
                opacity: 1;
            }
        }
        @keyframes groundShadow {
            0%, 100% {
                transform: scale(1);
                opacity: 0.26;
            }
            50% {
                transform: scale(0.84);
                opacity: 0.14;
            }
        }
        @keyframes fadeSlideUp {
            from {
                opacity: 0;
                transform: translateX(18px) translateY(6px);
            }
            to {
                opacity: 1;
                transform: translateX(0) translateY(0);
            }
        }
        @keyframes popIn {
            from {
                opacity: 0;
                transform: scale(0.92) translateY(8px);
            }
            to {
                opacity: 1;
                transform: scale(1) translateY(0);
            }
        }

        .anim-levitate {
            animation: levitateLogo 4.8s ease-in-out infinite;
            will-change: transform;
        }
        .anim-ray-glow {
            animation: rayGlowPulse 4.4s ease-in-out infinite;
            will-change: transform, opacity;
        }
        .anim-shadow {
            animation: groundShadow 4.8s ease-in-out infinite;
            will-change: transform, opacity;
        }
        .sinar-logo-bg {
            background:
                radial-gradient(circle at 50% 48%, rgba(16, 185, 129, 0.42) 0%, rgba(250, 204, 21, 0.24) 38%, rgba(52, 211, 153, 0.12) 58%, transparent 74%);
            filter: blur(18px);
        }
        .logo-hd {
            image-rendering: -webkit-optimize-contrast;
            image-rendering: crisp-edges;
            filter:
                drop-shadow(0 0 18px rgba(16, 185, 129, 0.45))
                drop-shadow(0 0 34px rgba(234, 179, 8, 0.25))
                drop-shadow(0 14px 22px rgba(15, 23, 42, 0.16));
            transition: transform 0.25s cubic-bezier(0.22, 1, 0.36, 1);
        }
        .login-enter {
            animation: fadeSlideUp 0.45s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .modal-pop {
            animation: popIn 0.28s cubic-bezier(0.16, 1, 0.3, 1) both;
        }

        .incoming-glide {
            position: fixed;
            inset: 0;
            z-index: 60;
            pointer-events: none;
            background: linear-gradient(135deg, #047857 0%, #065f46 60%, #115e59 100%);
            transform: translateX(0%);
            transition: transform 0.5s cubic-bezier(0.22, 1, 0.36, 1);
        }
        .incoming-glide.done {
            transform: translateX(-100%);
        }

        @media (prefers-reduced-motion: reduce) {
            .anim-levitate, .anim-ray-glow, .anim-shadow, .login-enter, .modal-pop, .incoming-glide {
                animation: none !important;
                transition: none !important;
            }
        }
    </style>
</head>
<body class="min-h-screen bg-gradient-to-br from-emerald-50/90 via-white to-teal-50/80 text-slate-800 flex items-center justify-center p-3 sm:p-6">

<?php if (isset($_GET['glide'])): ?>
    <div id="incomingGlide" class="incoming-glide" aria-hidden="true"></div>
<?php endif; ?>

<!-- Pop-up / Modal Notifikasi -->
<?php if ($errorMsg !== '' || $loggedOut): ?>
    <?php
        $isError    = $errorMsg !== '';
        $popupTitle = $isError ? 'Login Gagal' : 'Berhasil Keluar';
        $popupText  = $isError ? $errorMsg : 'Anda telah keluar dari sistem dengan aman.';
    ?>
    <div id="statusModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/45 backdrop-blur-xs transition-opacity duration-200">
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

<div class="login-enter w-full max-w-5xl bg-white rounded-3xl shadow-[0_22px_60px_-15px_rgba(15,23,42,0.12)] border border-emerald-100 overflow-hidden grid grid-cols-1 lg:grid-cols-12">

    <!-- Bagian Kiri: Identitas Kampus & Logo UNWAHAS -->
    <div id="logoStage" class="relative lg:col-span-6 bg-gradient-to-b from-emerald-50/90 via-white to-emerald-50/70 border-b lg:border-b-0 lg:border-r border-emerald-100 p-7 sm:p-10 flex flex-col justify-between overflow-hidden">
        <div class="relative z-10 flex items-center justify-between gap-2">
            <span class="inline-flex items-center gap-2 text-xs font-bold bg-white border border-emerald-200/80 px-3.5 py-1.5 rounded-full text-emerald-800 shadow-2xs">
                <span class="w-2 h-2 rounded-full bg-emerald-600"></span>
                Universitas Wahid Hasyim
            </span>
            <a href="<?= htmlspecialchars(baseUrl('index.php'), ENT_QUOTES, 'UTF-8') ?>"
               class="text-xs font-semibold text-emerald-800 hover:text-emerald-950 bg-white/80 hover:bg-white border border-emerald-200/60 px-3 py-1.5 rounded-full transition">
                ← Beranda
            </a>
        </div>

        <div class="relative z-10 my-7 flex flex-col items-center text-center">
            <div class="relative flex flex-col items-center justify-center">
                <div class="pointer-events-none absolute -inset-8 sinar-logo-bg anim-ray-glow"></div>

                <div class="anim-levitate relative z-10">
                    <img id="unwahasLogoImg"
                         src="<?= $logoUnwahasUrl ?>"
                         alt="Logo Universitas Wahid Hasyim"
                         class="logo-hd w-40 h-40 sm:w-48 sm:h-48 object-contain select-none">
                </div>

                <div class="anim-shadow mt-3 w-28 sm:w-32 h-3.5 rounded-full bg-emerald-950 blur-xs"></div>
            </div>

            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-slate-900 mt-4">
                HADIRA
            </h1>
            <p class="text-xs sm:text-sm text-slate-600 mt-1.5 max-w-sm leading-relaxed">
                Aplikasi daftar hadir acara untuk kegiatan civitas akademika Universitas Wahid Hasyim.
            </p>
        </div>

        <div class="relative z-10 text-xs text-slate-500 border-t border-emerald-200/70 pt-3.5 flex items-center justify-between">
            <span>Hadira (Hadir Acara) • UNWAHAS</span>
            <span>WIB (Asia/Jakarta)</span>
        </div>
    </div>

    <!-- Bagian Kanan: Form Login -->
    <div class="lg:col-span-6 p-7 sm:p-11 flex flex-col justify-center bg-white">
        <div class="mb-6">
            <span class="text-xs font-bold uppercase tracking-wider text-emerald-700">Masuk Sistem</span>
            <h2 class="text-2xl sm:text-3xl font-extrabold text-slate-900 mt-1">Selamat Datang Kembali</h2>
            <p class="text-xs sm:text-sm text-slate-500 mt-1">
                Masukkan email atau NIM/NIK serta password akun Anda.
            </p>
        </div>

        <form id="loginForm" action="<?= htmlspecialchars(baseUrl('proses_login.php'), ENT_QUOTES, 'UTF-8') ?>" method="POST" class="space-y-4">
            <div>
                <label for="login_id" class="block text-xs sm:text-sm font-semibold text-slate-700 mb-1.5">
                    Email atau NIM / NIK
                </label>
                <input type="text" id="login_id" name="login_id" required autofocus
                       value="<?= htmlspecialchars($rememberedLoginId, ENT_QUOTES, 'UTF-8') ?>"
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
                        <svg id="eyeOpen" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z"/>
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                        </svg>
                        <svg id="eyeClosed" class="w-5 h-5 hidden" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.45 10.45 0 0112 4.5c4.756 0 8.773 3.162 10.065 7.498a10.523 10.523 0 01-4.293 5.774M6.228 6.228L3 3m3.228 3.228l3.65 3.65m7.894 7.894L21 21m-3.228-3.228l-3.65-3.65m0 0a3 3 0 10-4.243-4.243m4.242 4.242L9.88 9.88"/>
                        </svg>
                    </button>
                </div>
            </div>

            <div class="flex items-center justify-between pt-0.5">
                <label class="inline-flex items-center gap-2 cursor-pointer select-none">
                    <input type="checkbox" name="remember" id="remember" value="1"
                           <?= $isRememberChecked ? 'checked' : '' ?>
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
(function initIncomingGlide() {
    const glide = document.getElementById('incomingGlide');
    if (!glide) return;
    requestAnimationFrame(() => {
        requestAnimationFrame(() => {
            glide.classList.add('done');
            setTimeout(() => glide.remove(), 550);
        });
    });
})();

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

const modalEl = document.getElementById('statusModal');
if (modalEl) {
    modalEl.addEventListener('click', (e) => {
        if (e.target === modalEl) closeModal();
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') closeModal();
    });
}

(function initLogoTilt() {
    const stage = document.getElementById('logoStage');
    const logoImg = document.getElementById('unwahasLogoImg');
    if (!stage || !logoImg) return;
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

    stage.addEventListener('mousemove', (e) => {
        const rect = stage.getBoundingClientRect();
        const nx = ((e.clientX - rect.left) / rect.width - 0.5) * 2;
        const ny = ((e.clientY - rect.top) / rect.height - 0.5) * 2;
        logoImg.style.transform = `perspective(700px) rotateX(${(-ny * 7).toFixed(2)}deg) rotateY(${(nx * 7).toFixed(2)}deg) scale(1.025)`;
    });

    stage.addEventListener('mouseleave', () => {
        logoImg.style.transform = '';
    });
})();

// Simpan/hapus cookie ID login saat form disubmit sesuai status "Ingat saya"
(function initRememberMeCookie() {
    const form = document.getElementById('loginForm');
    const loginInput = document.getElementById('login_id');
    const rememberCheckbox = document.getElementById('remember');
    if (!form || !loginInput || !rememberCheckbox) return;

    form.addEventListener('submit', function () {
        const isHttps = window.location.protocol === 'https:';
        const secureAttr = isHttps ? '; Secure' : '';
        if (rememberCheckbox.checked && loginInput.value.trim() !== '') {
            const val = encodeURIComponent(loginInput.value.trim());
            const maxAge = 60 * 60 * 24 * 30; // 30 hari
            document.cookie = `hadira_remember_id=${val}; max-age=${maxAge}; path=/; SameSite=Lax${secureAttr}`;
        } else {
            document.cookie = `hadira_remember_id=; max-age=0; path=/; SameSite=Lax${secureAttr}`;
        }
    });
})();
</script>
</body>
</html>
