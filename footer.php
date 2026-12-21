        </main>

        <footer class="bg-white/90 backdrop-blur border-t border-slate-200 px-4 sm:px-6 py-3.5 text-xs text-slate-500 flex flex-col sm:flex-row items-center justify-between gap-2">
            <div>
                <span class="font-bold text-emerald-800">HadirAcara UNWAHAS</span> — Sistem Informasi Manajemen Acara & Kehadiran
            </div>
            <div class="text-slate-400">
                Universitas Wahid Hasyim • <?= date('Y') ?>
            </div>
        </footer>
    </div>
</div>

<!-- MODAL LIHAT SEMUA NOTIFIKASI -->
<div id="all-notif-modal" class="fixed inset-0 z-50 hidden items-center justify-center p-4 bg-slate-950/55 backdrop-blur-xs">
    <div id="all-notif-card" class="w-full max-w-lg bg-white rounded-2xl border border-slate-200 shadow-2xl overflow-hidden transform scale-95 opacity-0 transition-all duration-200">
        <div class="px-5 py-4 bg-gradient-to-r from-emerald-900 to-teal-900 text-white flex items-center justify-between gap-2">
            <div>
                <h2 class="text-base font-extrabold">Semua Notifikasi</h2>
                <p class="text-[11px] text-emerald-200">Klik item untuk menandai sudah dibaca</p>
            </div>
            <button type="button" onclick="closeAllNotifModal()"
                    class="text-emerald-200 hover:text-white px-2 py-1 rounded-lg hover:bg-white/10 cursor-pointer">
                ✕
            </button>
        </div>

        <div id="all-notif-list" class="max-h-96 overflow-y-auto divide-y divide-slate-100">
            <!-- Diisi otomatis via JS -->
        </div>

        <div class="px-5 py-3 bg-slate-50 border-t border-slate-200 flex items-center justify-between gap-2">
            <button type="button" onclick="markAllNotifRead()"
                    class="text-xs font-bold text-emerald-700 hover:text-emerald-800 cursor-pointer">
                Tandai semua dibaca
            </button>
            <button type="button" onclick="closeAllNotifModal()"
                    class="px-4 py-1.5 rounded-xl text-xs font-bold bg-slate-800 hover:bg-slate-700 text-white cursor-pointer">
                Selesai
            </button>
        </div>
    </div>
</div>

<!-- MODAL KONFIRMASI LOGOUT -->
<div id="logout-modal" class="fixed inset-0 z-50 hidden items-center justify-center p-4 bg-slate-950/55 backdrop-blur-xs transition-opacity">
    <div id="logout-card" class="w-full max-w-sm bg-white rounded-2xl border border-slate-200 shadow-2xl p-6 transform scale-95 opacity-0 transition-all duration-200">
        <div class="w-11 h-11 rounded-2xl bg-rose-50 text-rose-600 flex items-center justify-center font-extrabold text-lg mb-3">
            !
        </div>
        <h2 class="text-lg font-extrabold text-slate-900">Keluar dari Sistem?</h2>
        <p class="text-sm text-slate-600 mt-1.5 leading-relaxed">
            Sesi akun <span class="font-bold text-slate-800"><?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?></span> akan diakhiri dan diarahkan ke halaman login.
        </p>
        <div class="mt-5 flex items-center justify-end gap-2.5">
            <button type="button" onclick="closeLogoutModal()"
                    class="px-4 py-2 rounded-xl text-sm font-semibold text-slate-700 bg-slate-100 hover:bg-slate-200 transition cursor-pointer">
                Batal
            </button>
            <a href="<?= htmlspecialchars(baseUrl('logout.php'), ENT_QUOTES, 'UTF-8') ?>"
               class="px-4 py-2 rounded-xl text-sm font-bold text-white bg-rose-600 hover:bg-rose-500 shadow-xs transition">
                Ya, Logout
            </a>
        </div>
    </div>
</div>

<script>
function toggleSidebar(open) {
    const sidebar = document.getElementById('sidebar');
    const backdrop = document.getElementById('mobile-backdrop');
    if (!sidebar || !backdrop) return;
    if (open) {
        sidebar.classList.remove('-translate-x-full');
        backdrop.classList.remove('hidden');
    } else {
        sidebar.classList.add('-translate-x-full');
        backdrop.classList.add('hidden');
    }
}

function openAllNotifModal() {
    closeNotifDropdown();
    const modal = document.getElementById('all-notif-modal');
    const card = document.getElementById('all-notif-card');
    if (!modal || !card) return;
    renderNotifUI();
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    requestAnimationFrame(() => {
        card.classList.remove('scale-95', 'opacity-0');
        card.classList.add('scale-100', 'opacity-100');
    });
}

function closeAllNotifModal() {
    const modal = document.getElementById('all-notif-modal');
    const card = document.getElementById('all-notif-card');
    if (!modal || !card) return;
    card.classList.remove('scale-100', 'opacity-100');
    card.classList.add('scale-95', 'opacity-0');
    setTimeout(() => {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
    }, 180);
}

document.getElementById('all-notif-modal')?.addEventListener('click', function (e) {
    if (e.target === this) {
        closeAllNotifModal();
    }
});

function openLogoutModal() {
    const modal = document.getElementById('logout-modal');
    const card = document.getElementById('logout-card');
    if (!modal || !card) return;
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    requestAnimationFrame(() => {
        card.classList.remove('scale-95', 'opacity-0');
        card.classList.add('scale-100', 'opacity-100');
    });
}

function closeLogoutModal() {
    const modal = document.getElementById('logout-modal');
    const card = document.getElementById('logout-card');
    if (!modal || !card) return;
    card.classList.remove('scale-100', 'opacity-100');
    card.classList.add('scale-95', 'opacity-0');
    setTimeout(() => {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
    }, 180);
}

document.getElementById('logout-modal')?.addEventListener('click', function (e) {
    if (e.target === this) {
        closeLogoutModal();
    }
});

(function updateClock() {
    const el = document.getElementById('live-clock');
    if (!el) return;
    const now = new Date();
    const tgl = now.toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        timeZone: 'Asia/Jakarta'
    });
    const jam = now.toLocaleTimeString('id-ID', {
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: false,
        timeZone: 'Asia/Jakarta'
    });
    el.textContent = `${tgl} • ${jam} WIB`;
    setTimeout(updateClock, 1000);
})();

document.querySelectorAll('a[href]').forEach(link => {
    link.addEventListener('click', function (e) {
        const href = this.getAttribute('href') || '';
        const target = this.getAttribute('target');
        if (
            e.defaultPrevented ||
            e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ||
            target === '_blank' ||
            href.startsWith('#') ||
            href.startsWith('javascript:') ||
            href.includes('logout.php')
        ) {
            return;
        }
        const body = document.getElementById('app-body');
        if (body) {
            body.classList.add('page-leaving');
        }
    });
});
</script>
</body>
</html>
