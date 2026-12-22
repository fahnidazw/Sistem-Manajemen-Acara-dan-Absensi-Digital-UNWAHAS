<?php
require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth_helper.php';
requireRole(['admin']);

$pageTitle = 'Kelola Akun Pengguna';
$activeNav = 'pengguna';
$subLabel  = 'Manajemen akun admin, petugas scan, dan peserta HadirAcara UNWAHAS';

$adminId = (int) ($_SESSION['user_id'] ?? 0);
$flash   = null;

$allowedRoles = ['admin', 'petugas', 'peserta'];

function catatLogAkun(mysqli $koneksi, int $userId, string $aksi, string $deskripsi): void
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;

    $stmt = mysqli_prepare(
        $koneksi,
        "INSERT INTO log_aktivitas (user_id, aksi, deskripsi, ip_address) VALUES (?, ?, ?, ?)"
    );

    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'isss', $userId, $aksi, $deskripsi, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

function deteksiKolomUsers(mysqli $koneksi): array
{
    $cols = [];

    if ($res = mysqli_query($koneksi, "SHOW COLUMNS FROM users")) {
        while ($c = mysqli_fetch_assoc($res)) {
            $cols[$c['Field']] = true;
        }
    }

    return [
        'has_fakultas'   => isset($cols['fakultas']),
        'has_is_active'  => isset($cols['is_active']),
        'has_created_at' => isset($cols['created_at']),
    ];
}

$metaUsers = deteksiKolomUsers($koneksi);

/* =====================================
   PROSES FORM
===================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $aksi = $_POST['aksi'] ?? '';

    if ($aksi === 'simpan_akun') {

        $targetId = (int) ($_POST['user_id'] ?? 0);
        $name     = trim($_POST['name'] ?? '');
        $nimNik   = trim($_POST['nim_nik'] ?? '');
        $email    = trim($_POST['email'] ?? '');
        $fakultas = trim($_POST['fakultas'] ?? '');
        $roleBaru = $_POST['role'] ?? 'peserta';
        $password = (string) ($_POST['password'] ?? '');
        $isActive = isset($_POST['is_active']) ? 1 : 0;

        if (!in_array($roleBaru, $allowedRoles, true)) {
            $roleBaru = 'peserta';
        }

        if ($name === '' || $email === '') {
            $flash = [
                'type' => 'error',
                'text' => 'Nama lengkap dan email wajib diisi.'
            ];

        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $flash = [
                'type' => 'error',
                'text' => 'Format alamat email tidak valid.'
            ];

        } elseif ($targetId <= 0 && strlen($password) < 6) {
            $flash = [
                'type' => 'error',
                'text' => 'Password untuk akun baru minimal 6 karakter.'
            ];

        } elseif ($password !== '' && strlen($password) < 6) {
            $flash = [
                'type' => 'error',
                'text' => 'Password baru minimal 6 karakter.'
            ];

        } else {

            $stmtDup = mysqli_prepare(
                $koneksi,
                "SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1"
            );

            $dupRow = null;

            if ($stmtDup) {
                mysqli_stmt_bind_param($stmtDup, 'si', $email, $targetId);
                mysqli_stmt_execute($stmtDup);
                $dupRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDup)) ?: null;
                mysqli_stmt_close($stmtDup);
            }

            if ($dupRow) {

                $flash = [
                    'type' => 'error',
                    'text' => 'Email tersebut sudah digunakan oleh akun lain.'
                ];

            } else {

                $nimVal = $nimNik !== '' ? $nimNik : null;
                $fakVal = $fakultas !== '' ? $fakultas : null;

                if ($targetId > 0) {

                    $sets = [
                        "name = ?",
                        "nim_nik = ?",
                        "email = ?",
                        "role = ?"
                    ];

                    $params = [$name, $nimVal, $email, $roleBaru];
                    $types  = 'ssss';

                    if ($metaUsers['has_fakultas']) {
                        $sets[] = "fakultas = ?";
                        $params[] = $fakVal;
                        $types .= 's';
                    }

                    if ($metaUsers['has_is_active']) {
                        $sets[] = "is_active = ?";
                        $params[] = $isActive;
                        $types .= 'i';
                    }

                    if ($password !== '') {
                        $sets[] = "password = ?";
                        $params[] = password_hash($password, PASSWORD_DEFAULT);
                        $types .= 's';
                    }

                    $params[] = $targetId;
                    $types .= 'i';

                    $sqlUpd = "UPDATE users SET " . implode(', ', $sets) . " WHERE id = ?";

                    $stmtUpd = mysqli_prepare($koneksi, $sqlUpd);

                    if ($stmtUpd) {

                        mysqli_stmt_bind_param($stmtUpd, $types, ...$params);
                        $ok = mysqli_stmt_execute($stmtUpd);
                        mysqli_stmt_close($stmtUpd);

                        if ($ok) {

                            catatLogAkun(
                                $koneksi,
                                $adminId,
                                'UPDATE_AKUN',
                                "Memperbarui akun #{$targetId} ({$name} - {$roleBaru})"
                            );

                            $flash = [
                                'type' => 'success',
                                'text' => "Data akun {$name} berhasil diperbarui."
                            ];

                        } else {

                            $flash = [
                                'type' => 'error',
                                'text' => 'Gagal memperbarui data akun.'
                            ];
                        }
                    }

                } else {

                    $hashPass = password_hash($password, PASSWORD_DEFAULT);

                    $colsSql = ['name', 'nim_nik', 'email', 'password', 'role'];
                    $valsSql = ['?', '?', '?', '?', '?'];

                    $params = [$name, $nimVal, $email, $hashPass, $roleBaru];
                    $types  = 'sssss';

                    if ($metaUsers['has_fakultas']) {
                        $colsSql[] = 'fakultas';
                        $valsSql[] = '?';
                        $params[] = $fakVal;
                        $types .= 's';
                    }

                    if ($metaUsers['has_is_active']) {
                        $colsSql[] = 'is_active';
                        $valsSql[] = '?';
                        $params[] = $isActive;
                        $types .= 'i';
                    }

                    $sqlIns = "INSERT INTO users (" .
                        implode(', ', $colsSql) .
                        ") VALUES (" .
                        implode(', ', $valsSql) .
                        ")";

                    $stmtIns = mysqli_prepare($koneksi, $sqlIns);

                    if ($stmtIns) {

                        mysqli_stmt_bind_param($stmtIns, $types, ...$params);
                        $ok = mysqli_stmt_execute($stmtIns);
                        mysqli_stmt_close($stmtIns);

                        if ($ok) {

                            catatLogAkun(
                                $koneksi,
                                $adminId,
                                'CREATE_AKUN',
                                "Menambah akun baru: {$name} ({$email}) role {$roleBaru}"
                            );

                            $flash = [
                                'type' => 'success',
                                'text' => "Akun baru {$name} berhasil ditambahkan."
                            ];

                        } else {

                            $flash = [
                                'type' => 'error',
                                'text' => 'Gagal menambahkan akun baru.'
                            ];
                        }
                    }
                }
            }
        }

    } elseif ($aksi === 'quick_role') {

        $targetId = (int) ($_POST['user_id'] ?? 0);
        $roleBaru = $_POST['role'] ?? 'peserta';

        if ($targetId > 0 && in_array($roleBaru, $allowedRoles, true)) {

            if ($targetId === $adminId && $roleBaru !== 'admin') {

                $flash = [
                    'type' => 'warning',
                    'text' => 'Kamu tidak dapat menurunkan role akun sendiri yang sedang aktif.'
                ];

            } else {

                $stmt = mysqli_prepare(
                    $koneksi,
                    "UPDATE users SET role = ? WHERE id = ?"
                );

                if ($stmt) {

                    mysqli_stmt_bind_param($stmt, 'si', $roleBaru, $targetId);
                    $ok = mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);

                    if ($ok) {

                        catatLogAkun(
                            $koneksi,
                            $adminId,
                            'ROLE_AKUN',
                            "Mengubah role akun #{$targetId} menjadi {$roleBaru}"
                        );

                        $flash = [
                            'type' => 'success',
                            'text' => 'Role pengguna berhasil diperbarui.'
                        ];
                    }
                }
            }
        }

    } elseif ($aksi === 'toggle_aktif' && $metaUsers['has_is_active']) {

        $targetId = (int) ($_POST['user_id'] ?? 0);
        $newAktif = (int) ($_POST['new_aktif'] ?? 1) === 1 ? 1 : 0;

        if ($targetId > 0) {

            if ($targetId === $adminId && $newAktif === 0) {

                $flash = [
                    'type' => 'warning',
                    'text' => 'Akun sendiri yang sedang login tidak dapat dinonaktifkan.'
                ];

            } else {

                $stmt = mysqli_prepare(
                    $koneksi,
                    "UPDATE users SET is_active = ? WHERE id = ?"
                );

                if ($stmt) {

                    mysqli_stmt_bind_param($stmt, 'ii', $newAktif, $targetId);
                    $ok = mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);

                    if ($ok) {

                        $labelSt = $newAktif === 1 ? 'diaktifkan' : 'dinonaktifkan';

                        catatLogAkun(
                            $koneksi,
                            $adminId,
                            'STATUS_AKUN',
                            "Akun #{$targetId} {$labelSt}"
                        );

                        $flash = [
                            'type' => 'success',
                            'text' => "Status akun berhasil {$labelSt}."
                        ];
                    }
                }
            }
        }

    } elseif ($aksi === 'reset_password') {

        $targetId = (int) ($_POST['user_id'] ?? 0);
        $passBaru = trim($_POST['pass_baru'] ?? '');

        if ($targetId > 0 && strlen($passBaru) >= 6) {

            $hashBaru = password_hash($passBaru, PASSWORD_DEFAULT);

            $stmt = mysqli_prepare(
                $koneksi,
                "UPDATE users SET password = ? WHERE id = ?"
            );

            if ($stmt) {

                mysqli_stmt_bind_param($stmt, 'si', $hashBaru, $targetId);
                $ok = mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                if ($ok) {

                    catatLogAkun(
                        $koneksi,
                        $adminId,
                        'RESET_PASSWORD',
                        "Mereset password akun #{$targetId}"
                    );

                    $flash = [
                        'type' => 'success',
                        'text' => "Password untuk akun #{$targetId} berhasil direset."
                    ];
                }
            }

        } else {

            $flash = [
                'type' => 'error',
                'text' => 'Password reset minimal 6 karakter.'
            ];
        }

    } elseif ($aksi === 'hapus_akun') {

        $targetId = (int) ($_POST['user_id'] ?? 0);

        if ($targetId <= 0) {

            $flash = [
                'type' => 'error',
                'text' => 'ID akun tidak valid.'
            ];

        } elseif ($targetId === $adminId) {

            $flash = [
                'type' => 'warning',
                'text' => 'Kamu tidak dapat menghapus akun sendiri yang sedang digunakan.'
            ];

        } else {

            $stmt = mysqli_prepare(
                $koneksi,
                "DELETE FROM users WHERE id = ?"
            );

            if ($stmt) {

                mysqli_stmt_bind_param($stmt, 'i', $targetId);
                $ok = mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                if ($ok) {

                    catatLogAkun(
                        $koneksi,
                        $adminId,
                        'HAPUS_AKUN',
                        "Menghapus akun pengguna ID #{$targetId}"
                    );

                    $flash = [
                        'type' => 'success',
                        'text' => 'Akun pengguna berhasil dihapus.'
                    ];

                } else {

                    $flash = [
                        'type' => 'error',
                        'text' => 'Akun tidak dapat dihapus karena masih terhubung dengan data acara/pendaftaran/absensi.'
                    ];
                }
            }
        }
    }
}

/* =====================================
   DATA EDIT AKUN
===================================== */

$editUser = null;

if (isset($_GET['edit']) && (int) $_GET['edit'] > 0) {

    $editId = (int) $_GET['edit'];

    $stmtEdit = mysqli_prepare(
        $koneksi,
        "SELECT * FROM users WHERE id = ? LIMIT 1"
    );

    if ($stmtEdit) {

        mysqli_stmt_bind_param($stmtEdit, 'i', $editId);
        mysqli_stmt_execute($stmtEdit);

        $editUser = mysqli_fetch_assoc(
            mysqli_stmt_get_result($stmtEdit)
        ) ?: null;

        mysqli_stmt_close($stmtEdit);
    }
}

/* =====================================
   DATA PENGGUNA
===================================== */

$usersList = [];

$orderCol = $metaUsers['has_created_at']
    ? 'ORDER BY id DESC'
    : 'ORDER BY id DESC';

if ($resUsers = mysqli_query($koneksi, "SELECT * FROM users {$orderCol}")) {

    while ($uRow = mysqli_fetch_assoc($resUsers)) {
        $usersList[] = $uRow;
    }
}

$totalAkunKpi   = count($usersList);

$totalAdminKpi = count(array_filter(
    $usersList,
    fn($u) => ($u['role'] ?? '') === 'admin'
));

$totalPetugasKpi = count(array_filter(
    $usersList,
    fn($u) => ($u['role'] ?? '') === 'petugas'
));

$totalPesertaKpi = count(array_filter(
    $usersList,
    fn($u) => ($u['role'] ?? '') === 'peserta'
));

require_once __DIR__ . '/../header.php';
?>

<style>

/* =====================================
   HEADER KELOLA AKUN
===================================== */

.akun-banner-bg {
    background-image:
        radial-gradient(
            circle at 14% 20%,
            rgba(163, 230, 53, 0.16) 0%,
            transparent 42%
        ),
        radial-gradient(
            circle at 86% 78%,
            rgba(45, 212, 191, 0.24) 0%,
            transparent 45%
        ),
        linear-gradient(
            125deg,
            #065f46 0%,
            #064e3b 50%,
            #115e59 100%
        );
}

/* =====================================
   ANIMASI GELOMBANG KARTU AKUN
===================================== */

@keyframes waveMotion {
    0%, 100% {
        transform: translateY(0);
    }

    25% {
        transform: translateY(-12px);
    }

    50% {
        transform: translateY(0);
    }

    75% {
        transform: translateY(6px);
    }
}

.anim-wave-card {
    animation: waveMotion 3s ease-in-out infinite;
    transition:
        box-shadow 0.3s ease,
        border-color 0.3s ease;
    will-change: transform;
}

.anim-wave-card.wave-1 {
    animation-delay: 0s;
}

.anim-wave-card.wave-2 {
    animation-delay: 0.4s;
}

.anim-wave-card.wave-3 {
    animation-delay: 0.8s;
}

.anim-wave-card.wave-4 {
    animation-delay: 1.2s;
}

.anim-wave-card:hover {
    border-color: rgba(16, 185, 129, 0.5);
    box-shadow: 0 15px 30px rgba(5, 150, 105, 0.15);
}

/* =====================================
   RESPONSIVE
===================================== */

@media (max-width: 640px) {
    .anim-wave-card:hover {
        box-shadow: none;
    }
}

@media (prefers-reduced-motion: reduce) {
    .anim-wave-card {
        animation: none !important;
        transition: none !important;
        transform: none !important;
    }
}

</style>


<!-- =====================================
     HEADER KELOLA AKUN
===================================== -->

<div class="akun-banner-bg relative overflow-hidden rounded-2xl sm:rounded-3xl text-white p-5 sm:p-7 mb-5 sm:mb-6 shadow-xl border border-emerald-500/35">

    <svg class="pointer-events-none absolute inset-0 w-full h-full opacity-20"
         viewBox="0 0 900 220"
         preserveAspectRatio="xMidYMid slice"
         xmlns="http://www.w3.org/2000/svg">

        <circle cx="775" cy="44" r="78"
                fill="none"
                stroke="#a7f3d0"
                stroke-width="1.5"
                stroke-dasharray="6 6"
                class="anim-drift-slow"/>

        <rect x="645" y="124" width="64" height="64"
              rx="16"
              fill="#34d399"
              fill-opacity="0.18"
              transform="rotate(14 677 156)"
              class="anim-float-soft"/>

    </svg>

    <div class="relative z-10 flex flex-col md:flex-row md:items-center justify-between gap-4">

        <div class="min-w-0">

            <span class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-white/10 border border-white/20 text-[11px] sm:text-xs font-semibold text-lime-200">

                <span class="w-2 h-2 rounded-full bg-lime-300 animate-ping"></span>

                User & Access Directory

            </span>

            <h2 class="text-xl sm:text-3xl font-extrabold tracking-tight mt-2.5 break-words">
                Kelola Akun Pengguna
            </h2>

            <p class="text-xs sm:text-sm text-emerald-100/90 mt-1 max-w-2xl">
                Tambah akun baru, perbarui peran admin/petugas/peserta, atur status aktif, dan reset password pengguna UNWAHAS.
            </p>

        </div>

        <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5 shrink-0">

            <a href="#form-akun-box"
               class="inline-flex items-center justify-center px-5 py-2.5 rounded-xl bg-lime-400 hover:bg-lime-300 text-emerald-950 text-xs sm:text-sm font-extrabold shadow-md transition text-center">

                + <?= $editUser ? 'Edit Akun #' . (int) $editUser['id'] : 'Tambah Akun Baru' ?>

            </a>

        </div>

    </div>

</div>


<!-- =====================================
     4 KARTU RINGKASAN AKUN
     ANIMASI GELOMBANG
===================================== -->

<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4 mb-5 sm:mb-6">

    <!-- TOTAL AKUN -->

    <div class="anim-wave-card wave-1 bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">

        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">
            Total Akun
        </div>

        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-slate-900">
            <?= $totalAkunKpi ?>
        </div>

    </div>


    <!-- ADMIN -->

    <div class="anim-wave-card wave-2 bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">

        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">
            Admin
        </div>

        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-emerald-700">
            <?= $totalAdminKpi ?>
        </div>

    </div>


    <!-- PETUGAS -->

    <div class="anim-wave-card wave-3 bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">

        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">
            Petugas
        </div>

        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-teal-700">
            <?= $totalPetugasKpi ?>
        </div>

    </div>


    <!-- PESERTA -->

    <div class="anim-wave-card wave-4 bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-4 shadow-xs">

        <div class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-400">
            Peserta
        </div>

        <div class="mt-1 text-xl sm:text-3xl font-extrabold text-slate-900">
            <?= $totalPesertaKpi ?>
        </div>

    </div>

</div>


<!-- =====================================
     NOTIFIKASI
===================================== -->

<?php if ($flash): ?>

    <?php
    $fType = $flash['type'] ?? 'success';

    $fClass = match ($fType) {
        'success' => 'bg-emerald-50 border-emerald-200 text-emerald-800',
        'warning' => 'bg-amber-50 border-amber-200 text-amber-800',
        default   => 'bg-rose-50 border-rose-200 text-rose-700',
    };
    ?>

    <div class="mb-5 sm:mb-6 px-4 py-3.5 rounded-2xl border text-xs sm:text-sm font-bold shadow-2xs <?= $fClass ?>">

        <?= htmlspecialchars($flash['text'], ENT_QUOTES, 'UTF-8') ?>

    </div>

<?php endif; ?>


<!-- =====================================
     FORM TAMBAH / EDIT AKUN
===================================== -->

<div id="form-akun-box"
     class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 mb-5 sm:mb-6 shadow-xs">

    <div class="flex items-center justify-between gap-2 mb-4">

        <div>

            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">
                <?= $editUser ? 'Edit Akun Pengguna' : 'Tambah Akun Pengguna Baru' ?>
            </h3>

            <p class="text-xs text-slate-500">
                <?= $editUser ? 'Kosongkan kolom password jika tidak ingin mengganti password saat ini' : 'Isi identitas, role akses, dan password awal pengguna' ?>
            </p>

        </div>

        <?php if ($editUser): ?>

            <a href="<?= htmlspecialchars(baseUrl('admin/kelola_akun.php'), ENT_QUOTES, 'UTF-8') ?>"
               class="text-xs font-bold text-slate-500 hover:text-slate-800 underline shrink-0">

                Batal Edit

            </a>

        <?php endif; ?>

    </div>


    <form method="POST" action="" class="space-y-4">

        <input type="hidden" name="aksi" value="simpan_akun">

        <input type="hidden" name="user_id" value="<?= (int) ($editUser['id'] ?? 0) ?>">

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3.5">

            <div>

                <label class="block text-xs font-bold text-slate-700 mb-1">
                    Nama Lengkap *
                </label>

                <input type="text"
                       name="name"
                       required
                       value="<?= htmlspecialchars($editUser['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="Contoh: Ahmad Fauzi"
                       class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">

            </div>


            <div>

                <label class="block text-xs font-bold text-slate-700 mb-1">
                    NIM / NIK / NIP
                </label>

                <input type="text"
                       name="nim_nik"
                       value="<?= htmlspecialchars($editUser['nim_nik'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="Contoh: 230101001"
                       class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">

            </div>


            <div>

                <label class="block text-xs font-bold text-slate-700 mb-1">
                    Email *
                </label>

                <input type="email"
                       name="email"
                       required
                       value="<?= htmlspecialchars($editUser['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="nama@unwahas.ac.id"
                       class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">

            </div>

        </div>


        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5 items-end">

            <?php if ($metaUsers['has_fakultas']): ?>

                <div>

                    <label class="block text-xs font-bold text-slate-700 mb-1">
                        Fakultas / Unit
                    </label>

                    <input type="text"
                           name="fakultas"
                           value="<?= htmlspecialchars($editUser['fakultas'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="Contoh: Fakultas Teknik"
                           class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">

                </div>

            <?php endif; ?>


            <div>

                <label class="block text-xs font-bold text-slate-700 mb-1">
                    Role Akun
                </label>

                <?php $curRole = $editUser['role'] ?? 'peserta'; ?>

                <select name="role"
                        class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">

                    <?php foreach ($allowedRoles as $rlOpt): ?>

                        <option value="<?= $rlOpt ?>" <?= $curRole === $rlOpt ? 'selected' : '' ?>>
                            <?= ucfirst($rlOpt) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <div>

                <label class="block text-xs font-bold text-slate-700 mb-1">

                    <?= $editUser ? 'Password Baru (Opsional)' : 'Password Awal *' ?>

                </label>

                <input type="password"
                       name="password"
                       <?= $editUser ? '' : 'required' ?>
                       minlength="6"
                       placeholder="<?= $editUser ? 'Kosongkan jika tidak diubah' : 'Minimal 6 karakter' ?>"
                       class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">

            </div>


            <div class="flex flex-col sm:flex-row lg:flex-col justify-between gap-2.5">

                <?php if ($metaUsers['has_is_active']): ?>

                    <?php
                    $isAktifForm = !isset($editUser['is_active'])
                        || (int) $editUser['is_active'] === 1;
                    ?>

                    <label class="inline-flex items-center gap-2 text-xs font-bold text-slate-700 cursor-pointer py-1">

                        <input type="checkbox"
                               name="is_active"
                               value="1"
                               <?= $isAktifForm ? 'checked' : '' ?>
                               class="rounded text-emerald-700 focus:ring-emerald-600">

                        <span>Akun Aktif</span>

                    </label>

                <?php endif; ?>


                <button type="submit"
                        class="w-full px-5 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-600 active:scale-[0.99] text-white text-sm font-bold shadow-sm transition cursor-pointer">

                    <?= $editUser ? 'Simpan Perubahan' : 'Simpan Akun' ?>

                </button>

            </div>

        </div>

    </form>

</div>


<!-- =====================================
     DAFTAR AKUN PENGGUNA
===================================== -->

<div class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-6 shadow-xs">

    <div class="flex flex-col md:flex-row md:items-center justify-between gap-3 mb-4">

        <div>

            <h3 class="text-base sm:text-lg font-extrabold text-slate-900">
                Daftar Akun Terdaftar
            </h3>

            <p class="text-xs text-slate-500">
                Kelola peran, status akses, reset password, atau edit profil pengguna
            </p>

        </div>


        <div class="flex flex-col sm:flex-row gap-2.5 w-full md:w-auto">

            <input type="text"
                   id="cariAkun"
                   onkeyup="filterAkun()"
                   placeholder="Cari nama, NIM/NIK, email..."
                   class="w-full sm:w-64 px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">

            <select id="filterRoleAkun"
                    onchange="filterAkun()"
                    class="w-full sm:w-40 px-3.5 py-2 text-sm rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600 transition">

                <option value="">Semua Role</option>

                <?php foreach ($allowedRoles as $rlOpt): ?>

                    <option value="<?= $rlOpt ?>">
                        <?= ucfirst($rlOpt) ?>
                    </option>

                <?php endforeach; ?>

            </select>

        </div>

    </div>


    <div class="overflow-x-auto -mx-4 sm:mx-0">

        <div class="inline-block min-w-full align-middle px-4 sm:px-0">

            <table id="tabelAkun"
                   class="w-full text-left border-collapse text-xs sm:text-sm">

                <thead>

                    <tr class="border-b border-slate-200 text-[11px] uppercase text-slate-500 bg-slate-50/90">

                        <th class="py-3 px-3 sm:px-4">Pengguna</th>

                        <th class="py-3 px-3 sm:px-4">NIM / NIK</th>

                        <th class="py-3 px-3 sm:px-4">Role</th>

                        <?php if ($metaUsers['has_is_active']): ?>

                            <th class="py-3 px-3 sm:px-4">Status</th>

                        <?php endif; ?>

                        <th class="py-3 px-3 sm:px-4 text-right">Aksi</th>

                    </tr>

                </thead>


                <tbody class="divide-y divide-slate-100">

                    <?php if (empty($usersList)): ?>

                        <tr>

                            <td colspan="<?= $metaUsers['has_is_active'] ? 5 : 4 ?>"
                                class="py-7 px-4 text-center text-slate-500">

                                Belum ada akun pengguna terdaftar.

                            </td>

                        </tr>

                    <?php else: ?>

                        <?php foreach ($usersList as $usr): ?>

                            <?php
                            $uid = (int) ($usr['id'] ?? 0);
                            $uRole = $usr['role'] ?? 'peserta';

                            $uAktif = !$metaUsers['has_is_active']
                                || (int) ($usr['is_active'] ?? 1) === 1;
                            ?>

                            <tr class="hover:bg-emerald-50/40 transition"
                                data-role="<?= htmlspecialchars($uRole, ENT_QUOTES, 'UTF-8') ?>">

                                <td class="py-3 px-3 sm:px-4">

                                    <div class="font-bold text-slate-900">

                                        <?= htmlspecialchars($usr['name'] ?? '-', ENT_QUOTES, 'UTF-8') ?>

                                        <?php if ($uid === $adminId): ?>

                                            <span class="ml-1 px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-lime-200 text-emerald-950">
                                                Anda
                                            </span>

                                        <?php endif; ?>

                                    </div>

                                    <div class="text-xs text-slate-400 break-all">

                                        <?= htmlspecialchars($usr['email'] ?? '-', ENT_QUOTES, 'UTF-8') ?>

                                        <?php if ($metaUsers['has_fakultas'] && !empty($usr['fakultas'])): ?>

                                            • <?= htmlspecialchars($usr['fakultas'], ENT_QUOTES, 'UTF-8') ?>

                                        <?php endif; ?>

                                    </div>

                                </td>


                                <td class="py-3 px-3 sm:px-4 font-mono text-xs text-slate-600 whitespace-nowrap">

                                    <?= htmlspecialchars($usr['nim_nik'] ?: '-', ENT_QUOTES, 'UTF-8') ?>

                                </td>


                                <td class="py-3 px-3 sm:px-4 whitespace-nowrap">

                                    <form method="POST" action="" class="inline">

                                        <input type="hidden" name="aksi" value="quick_role">

                                        <input type="hidden" name="user_id" value="<?= $uid ?>">

                                        <select name="role"
                                                onchange="this.form.submit()"
                                                class="px-2.5 py-1 rounded-full text-xs font-bold bg-emerald-50 text-emerald-900 border border-emerald-200/80 focus:outline-none focus:ring-2 focus:ring-emerald-600 cursor-pointer">

                                            <?php foreach ($allowedRoles as $rlOpt): ?>

                                                <option value="<?= $rlOpt ?>" <?= $uRole === $rlOpt ? 'selected' : '' ?>>
                                                    <?= ucfirst($rlOpt) ?>
                                                </option>

                                            <?php endforeach; ?>

                                        </select>

                                    </form>

                                </td>


                                <?php if ($metaUsers['has_is_active']): ?>

                                    <td class="py-3 px-3 sm:px-4 whitespace-nowrap">

                                        <form method="POST" action="" class="inline">

                                            <input type="hidden" name="aksi" value="toggle_aktif">

                                            <input type="hidden" name="user_id" value="<?= $uid ?>">

                                            <input type="hidden" name="new_aktif" value="<?= $uAktif ? 0 : 1 ?>">

                                            <button type="submit"
                                                    class="px-2.5 py-1 rounded-full text-xs font-bold transition cursor-pointer <?= $uAktif ? 'bg-lime-200/80 text-emerald-950 hover:bg-lime-300' : 'bg-slate-200 text-slate-700 hover:bg-slate-300' ?>">

                                                <?= $uAktif ? 'Aktif' : 'Nonaktif' ?>

                                            </button>

                                        </form>

                                    </td>

                                <?php endif; ?>


                                <td class="py-3 px-3 sm:px-4 text-right whitespace-nowrap">

                                    <div class="inline-flex items-center gap-1 sm:gap-1.5">

                                        <a href="?edit=<?= $uid ?>#form-akun-box"
                                           class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 text-xs font-bold transition">

                                            Edit

                                        </a>


                                        <button type="button"
                                                data-uid="<?= $uid ?>"
                                                data-nama="<?= htmlspecialchars($usr['name'] ?? '-', ENT_QUOTES, 'UTF-8') ?>"
                                                onclick="openResetPassModal(this)"
                                                class="px-2.5 py-1 rounded-lg bg-teal-50 hover:bg-teal-100 text-teal-800 text-xs font-bold transition cursor-pointer">

                                            Reset Pass

                                        </button>


                                        <?php if ($uid !== $adminId): ?>

                                            <form method="POST"
                                                  action=""
                                                  class="inline"
                                                  onsubmit="return confirm('Hapus akun pengguna ini?');">

                                                <input type="hidden" name="aksi" value="hapus_akun">

                                                <input type="hidden" name="user_id" value="<?= $uid ?>">

                                                <button type="submit"
                                                        class="px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-bold transition cursor-pointer">

                                                    Hapus

                                                </button>

                                            </form>

                                        <?php endif; ?>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>


<!-- =====================================
     MODAL RESET PASSWORD
===================================== -->

<div id="modal-reset-pass"
     class="fixed inset-0 z-50 hidden bg-slate-950/60 backdrop-blur-xs flex items-center justify-center p-4">

    <div class="w-full max-w-md bg-white rounded-2xl border border-slate-200 shadow-2xl p-5 sm:p-6">

        <div class="flex items-center justify-between gap-2 mb-3">

            <h4 class="text-base font-extrabold text-slate-900">
                Reset Password Akun
            </h4>

            <button type="button"
                    onclick="closeResetPassModal()"
                    class="text-xs font-bold text-slate-400 hover:text-slate-700 cursor-pointer">

                ✕

            </button>

        </div>


        <p id="reset-pass-target" class="text-xs text-slate-500 mb-4">
            Pengguna: -
        </p>


        <form method="POST" action="" class="space-y-4">

            <input type="hidden" name="aksi" value="reset_password">

            <input type="hidden" id="reset-pass-uid" name="user_id" value="0">


            <div>

                <label class="block text-xs font-bold text-slate-700 mb-1">
                    Password Baru (Minimal 6 karakter) *
                </label>

                <input type="password"
                       name="pass_baru"
                       required
                       minlength="6"
                       placeholder="Masukkan password baru..."
                       class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-slate-300 bg-slate-50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">

            </div>


            <div class="flex items-center justify-end gap-2">

                <button type="button"
                        onclick="closeResetPassModal()"
                        class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold transition cursor-pointer">

                    Batal

                </button>

                <button type="submit"
                        class="px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-extrabold transition cursor-pointer">

                    Simpan Password

                </button>

            </div>

        </form>

    </div>

</div>


<!-- =====================================
     JAVASCRIPT
===================================== -->

<script>

function filterAkun() {

    const q = (
        document.getElementById('cariAkun')?.value || ''
    ).toLowerCase();

    const roleFilter = (
        document.getElementById('filterRoleAkun')?.value || ''
    ).toLowerCase();

    const rows = document.querySelectorAll(
        '#tabelAkun tbody tr[data-role]'
    );

    rows.forEach(row => {

        const text = row.textContent.toLowerCase();

        const rl = (
            row.getAttribute('data-role') || ''
        ).toLowerCase();

        row.style.display =
            text.includes(q) &&
            (roleFilter === '' || rl === roleFilter)
                ? ''
                : 'none';

    });

}


function openResetPassModal(btn) {

    const modal = document.getElementById('modal-reset-pass');

    if (!modal || !btn) return;

    document.getElementById('reset-pass-uid').value =
        btn.getAttribute('data-uid') || '0';

    document.getElementById('reset-pass-target').textContent =
        'Pengguna: ' + (btn.getAttribute('data-nama') || '-');

    modal.classList.remove('hidden');

}


function closeResetPassModal() {

    const modal = document.getElementById('modal-reset-pass');

    if (modal) {
        modal.classList.add('hidden');
    }

}

</script>

<?php require_once __DIR__ . '/../footer.php'; ?>