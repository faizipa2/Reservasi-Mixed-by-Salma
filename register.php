<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';

$loggedClient = getLoggedInClient();
$alreadyLoggedIn = ($loggedClient !== null);
$errors = [];
$successData = null;

// Nilai default / sticky input untuk form
$old = [
    'nama_klien'      => '',
    'email'           => '',
    'nomor_telepon'   => '',
    'alamat'          => '',
    'skala_bisnis'    => 'Small Enterprise',
    'jumlah_karyawan' => '',
    'nomor_npwp'      => '',
    'nama_holding'    => '',
    'kontak_legal'    => '',
];

$allowedScales = ['Small Enterprise', 'Medium Enterprise', 'Large Enterprise'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if ($alreadyLoggedIn) {
        $errors[] = 'Anda sedang masuk sebagai klien. Silakan keluar (logout) terlebih dahulu sebelum mendaftarkan bisnis baru.';
    } else {
        $old['nama_klien']      = trim($_POST['nama_klien'] ?? '');
    $old['email']           = trim($_POST['email'] ?? '');
    $old['nomor_telepon']   = trim($_POST['nomor_telepon'] ?? '');
    $old['alamat']          = trim($_POST['alamat'] ?? '');
    $old['skala_bisnis']    = trim($_POST['skala_bisnis'] ?? '');
    $old['jumlah_karyawan'] = trim($_POST['jumlah_karyawan'] ?? '');
    $old['nomor_npwp']      = trim($_POST['nomor_npwp'] ?? '');
    $old['nama_holding']    = trim($_POST['nama_holding'] ?? '');
    $old['kontak_legal']    = trim($_POST['kontak_legal'] ?? '');

    // Validasi atribut superclass KLIEN
    if ($old['nama_klien'] === '') {
        $errors[] = 'Nama klien / perusahaan wajib diisi.';
    } elseif (mb_strlen($old['nama_klien']) > 100) {
        $errors[] = 'Nama klien maksimal 100 karakter.';
    }

    if ($old['email'] === '' || !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Format alamat email tidak valid.';
    } elseif (mb_strlen($old['email']) > 100) {
        $errors[] = 'Email maksimal 100 karakter.';
    }

    if ($old['nomor_telepon'] === '') {
        $errors[] = 'Nomor telepon wajib diisi.';
    } elseif (mb_strlen($old['nomor_telepon']) > 20) {
        $errors[] = 'Nomor telepon maksimal 20 karakter.';
    }

    if ($old['alamat'] === '') {
        $errors[] = 'Alamat perusahaan/klien wajib diisi.';
    }

    if (!in_array($old['skala_bisnis'], $allowedScales, true)) {
        $errors[] = 'Skala bisnis tidak valid. Pilih Small, Medium, atau Large Enterprise.';
        $old['skala_bisnis'] = 'Small Enterprise';
    }

    // Validasi atribut spesifik subclass sesuai pilihan skala_bisnis
    if ($old['skala_bisnis'] === 'Small Enterprise') {
        if ($old['jumlah_karyawan'] === '' || !ctype_digit($old['jumlah_karyawan']) || (int) $old['jumlah_karyawan'] <= 0) {
            $errors[] = 'Jumlah karyawan harus berupa bilangan bulat lebih dari 0.';
        }
    } elseif ($old['skala_bisnis'] === 'Medium Enterprise') {
        if ($old['nomor_npwp'] === '') {
            $errors[] = 'Nomor NPWP wajib diisi untuk Medium Enterprise.';
        } elseif (mb_strlen($old['nomor_npwp']) > 25) {
            $errors[] = 'Nomor NPWP maksimal 25 karakter.';
        }
    } elseif ($old['skala_bisnis'] === 'Large Enterprise') {
        if ($old['nama_holding'] === '') {
            $errors[] = 'Nama holding company wajib diisi untuk Large Enterprise.';
        } elseif (mb_strlen($old['nama_holding']) > 100) {
            $errors[] = 'Nama holding maksimal 100 karakter.';
        }

        if ($old['kontak_legal'] === '') {
            $errors[] = 'Kontak legal PIC wajib diisi untuk Large Enterprise.';
        } elseif (mb_strlen($old['kontak_legal']) > 100) {
            $errors[] = 'Kontak legal maksimal 100 karakter.';
        }
    }

    // Jalankan Transaksi PDO jika validasi lolos
    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            // Kunci tabel KLIEN sebentar agar generasi id_klien manual aman dari race condition
            $pdo->exec('LOCK TABLE KLIEN IN SHARE ROW EXCLUSIVE MODE');
            $nextId = (int) $pdo->query('SELECT COALESCE(MAX(id_klien), 0) + 1 FROM KLIEN')->fetchColumn();

            // 1. Insert ke tabel superclass KLIEN
            $stmtKlien = $pdo->prepare('
                INSERT INTO KLIEN (id_klien, nama_klien, email, nomor_telepon, alamat)
                VALUES (:id_klien, :nama_klien, :email, :nomor_telepon, :alamat)
            ');
            $stmtKlien->execute([
                ':id_klien'      => $nextId,
                ':nama_klien'    => $old['nama_klien'],
                ':email'         => $old['email'],
                ':nomor_telepon' => $old['nomor_telepon'],
                ':alamat'        => $old['alamat'],
            ]);

            // 2. Insert ke tabel subclass sesuai skala bisnis
            if ($old['skala_bisnis'] === 'Small Enterprise') {
                $stmtSub = $pdo->prepare('
                    INSERT INTO SMALL_ENTERPRISE (id_klien, skala_bisnis, jumlah_karyawan)
                    VALUES (:id_klien, :skala_bisnis, :jumlah_karyawan)
                ');
                $stmtSub->execute([
                    ':id_klien'        => $nextId,
                    ':skala_bisnis'    => 'Small Enterprise',
                    ':jumlah_karyawan' => (int) $old['jumlah_karyawan'],
                ]);
                $detailInfo = 'Jumlah Karyawan: ' . (int) $old['jumlah_karyawan'] . ' orang';
            } elseif ($old['skala_bisnis'] === 'Medium Enterprise') {
                $stmtSub = $pdo->prepare('
                    INSERT INTO MEDIUM_ENTERPRISE (id_klien, skala_bisnis, nomor_npwp)
                    VALUES (:id_klien, :skala_bisnis, :nomor_npwp)
                ');
                $stmtSub->execute([
                    ':id_klien'     => $nextId,
                    ':skala_bisnis' => 'Medium Enterprise',
                    ':nomor_npwp'   => $old['nomor_npwp'],
                ]);
                $detailInfo = 'NPWP: ' . $old['nomor_npwp'];
            } else {
                $stmtSub = $pdo->prepare('
                    INSERT INTO LARGE_ENTERPRISE (id_klien, skala_bisnis, nama_holding, kontak_legal)
                    VALUES (:id_klien, :skala_bisnis, :nama_holding, :kontak_legal)
                ');
                $stmtSub->execute([
                    ':id_klien'     => $nextId,
                    ':skala_bisnis' => 'Large Enterprise',
                    ':nama_holding' => $old['nama_holding'],
                    ':kontak_legal' => $old['kontak_legal'],
                ]);
                $detailInfo = 'Holding: ' . $old['nama_holding'] . ' | Legal: ' . $old['kontak_legal'];
            }

            $pdo->commit();

            // Login otomatis ke sesi bisnis klien yang baru didaftarkan
            loginClientSession([
                'id_klien'     => $nextId,
                'nama_klien'   => $old['nama_klien'],
                'email'        => $old['email'],
                'skala_bisnis' => $old['skala_bisnis'],
            ]);
            $loggedClient = getLoggedInClient();

            $successData = [
                'id_klien'     => $nextId,
                'nama_klien'   => $old['nama_klien'],
                'email'        => $old['email'],
                'skala_bisnis' => $old['skala_bisnis'],
                'detail_info'  => $detailInfo,
            ];

            // Reset form setelah berhasil simpan
            $old = [
                'nama_klien'      => '',
                'email'           => '',
                'nomor_telepon'   => '',
                'alamat'          => '',
                'skala_bisnis'    => 'Small Enterprise',
                'jumlah_karyawan' => '',
                'nomor_npwp'      => '',
                'nama_holding'    => '',
                'kontak_legal'    => '',
            ];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($e->getCode() === '23505') {
                $msg = $e->getMessage();
                if (stripos($msg, 'nomor_npwp') !== false) {
                    $errors[] = 'Nomor NPWP tersebut sudah terdaftar pada klien lain.';
                } elseif (stripos($msg, 'email') !== false) {
                    $errors[] = 'Alamat email tersebut sudah terdaftar. Gunakan email lain.';
                } else {
                    $errors[] = 'Data duplikat terdeteksi pada sistem (email atau NPWP sudah digunakan).';
                }
            } else {
                $errors[] = 'Gagal menyimpan data klien ke PostgreSQL: ' . $e->getMessage();
            }
        }
    }
    }
}
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Registrasi Klien — Mixed by Salma Studio</title>
    <meta name="description" content="Pendaftaran akun klien baru Mixed by Salma berdasarkan skala bisnis Small, Medium, dan Large Enterprise.">

    <!-- Google Fonts: Plus Jakarta Sans -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- Tailwind CSS CDN -->
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'ui-sans-serif', 'system-ui', 'sans-serif'],
                    },
                    colors: {
                        studio: {
                            cream: '#FAF8F5',
                            sand: '#F2EDE4',
                            ink: '#141413',
                            muted: '#57534E',
                            accent: '#D95D39',
                            accentDark: '#B84726',
                        }
                    },
                    boxShadow: {
                        'soft': '0 10px 40px -15px rgba(20, 20, 19, 0.08)',
                        'card': '0 4px 24px -6px rgba(20, 20, 19, 0.06)',
                    }
                }
            }
        }
    </script>

    <!-- Alpine.js CDN -->
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>

    <!-- Lucide Icons CDN -->
    <script src="https://unpkg.com/lucide@latest"></script>

    <style>
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background-color: #FAF8F5;
            color: #141413;
        }
        [x-cloak] {
            display: none !important;
        }
        .bg-grid-pattern {
            background-image: radial-gradient(rgba(20, 20, 19, 0.07) 1px, transparent 1px);
            background-size: 24px 24px;
        }
    </style>
</head>
<body class="antialiased selection:bg-studio-accent selection:text-white">

    <!-- ==================== NAVBAR NAVIGASI ==================== -->
    <header class="sticky top-0 z-50 border-b border-stone-200/80 bg-[#FAF8F5]/85 backdrop-blur-md">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="flex h-20 items-center justify-between gap-4">
                <!-- Brand Identity -->
                <a href="index.php" class="group flex items-center gap-3">
                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-studio-ink text-white shadow-sm transition-transform duration-300 group-hover:rotate-6">
                        <span class="text-sm font-extrabold tracking-tighter">MS</span>
                    </div>
                    <div>
                        <span class="block text-base font-extrabold tracking-tight text-studio-ink">Mixed by Salma</span>
                        <span class="block text-[11px] font-medium uppercase tracking-widest text-stone-500">Creative Studio</span>
                    </div>
                </a>

                <!-- Desktop Navigation -->
                <nav class="hidden md:flex items-center gap-1 rounded-full border border-stone-200/90 bg-white/80 p-1.5 shadow-sm">
                    <a href="index.php#katalog"
                       class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-stone-600 transition hover:bg-stone-100 hover:text-studio-ink">
                        <i data-lucide="layout-grid" class="h-4 w-4 text-stone-400"></i>
                        Katalog
                    </a>
                    <?php if ($loggedClient === null): ?>
                        <a href="register.php"
                           class="inline-flex items-center gap-2 rounded-full bg-stone-100 px-4 py-2 text-sm font-semibold text-studio-ink transition">
                            <i data-lucide="user-plus" class="h-4 w-4 text-studio-accent"></i>
                            Registrasi Klien
                        </a>
                    <?php else: ?>
                        <a href="reservasi.php"
                           class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-stone-600 transition hover:bg-stone-100 hover:text-studio-ink">
                            <i data-lucide="calendar-plus" class="h-4 w-4 text-stone-400"></i>
                            Buat Reservasi
                        </a>
                        <a href="draft.php"
                           class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-stone-600 transition hover:bg-stone-100 hover:text-studio-ink">
                            <i data-lucide="history" class="h-4 w-4 text-stone-400"></i>
                            Draft
                        </a>
                    <?php endif; ?>
                </nav>

                <!-- Desktop Right CTA & Mobile Toggle -->
                <div class="flex items-center gap-2.5">
                    <?php if ($loggedClient !== null): ?>
                        <span class="hidden lg:inline-flex items-center gap-2 rounded-full border border-stone-200 bg-white px-3.5 py-2 text-xs font-bold text-studio-ink shadow-sm">
                            <span class="h-2 w-2 rounded-full bg-emerald-500"></span>
                            <?= htmlspecialchars($loggedClient['nama_klien'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                        <a href="logout.php"
                           class="hidden sm:inline-flex items-center gap-1.5 rounded-full border border-stone-300 bg-white px-4 py-2 text-xs font-bold text-stone-600 transition hover:border-red-300 hover:text-red-600">
                            <i data-lucide="log-out" class="h-3.5 w-3.5"></i>
                            Keluar
                        </a>
                        <a href="reservasi.php"
                           class="hidden sm:inline-flex items-center gap-2 rounded-full bg-studio-ink px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-studio-accent">
                            <span>Mulai Proyek</span>
                            <i data-lucide="arrow-up-right" class="h-4 w-4"></i>
                        </a>
                    <?php else: ?>
                        <a href="login.php"
                           class="hidden sm:inline-flex items-center gap-2 rounded-full border border-stone-300 bg-white px-4 py-2.5 text-xs font-bold text-studio-ink shadow-sm transition hover:border-studio-ink">
                            <i data-lucide="log-in" class="h-3.5 w-3.5 text-studio-accent"></i>
                            Masuk Klien
                        </a>
                    <?php endif; ?>

                    <button id="mobileMenuBtn"
                            type="button"
                            aria-label="Buka menu navigasi"
                            aria-expanded="false"
                            class="inline-flex items-center justify-center rounded-xl border border-stone-200 bg-white p-2.5 text-studio-ink transition hover:bg-stone-100 md:hidden">
                        <i data-lucide="menu" id="iconMenuOpen" class="h-5 w-5"></i>
                        <i data-lucide="x" id="iconMenuClose" class="hidden h-5 w-5"></i>
                    </button>
                </div>
            </div>

            <!-- Mobile Navigation Drawer -->
            <div id="mobileMenu" class="hidden border-t border-stone-200/80 py-4 md:hidden">
                <div class="flex flex-col space-y-1">
                    <a href="index.php#katalog" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-stone-700 hover:bg-white">
                        <i data-lucide="layout-grid" class="h-4 w-4 text-stone-500"></i>
                        Katalog Layanan
                    </a>
                    <?php if ($loggedClient === null): ?>
                        <a href="register.php" class="flex items-center gap-3 rounded-xl bg-white px-4 py-3 text-sm font-semibold text-studio-ink">
                            <i data-lucide="user-plus" class="h-4 w-4 text-studio-accent"></i>
                            Registrasi Klien
                        </a>
                        <a href="login.php" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-stone-700 hover:bg-white">
                            <i data-lucide="log-in" class="h-4 w-4 text-stone-500"></i>
                            Masuk Klien
                        </a>
                    <?php else: ?>
                        <a href="reservasi.php" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-stone-700 hover:bg-white">
                            <i data-lucide="calendar-plus" class="h-4 w-4 text-stone-500"></i>
                            Buat Reservasi
                        </a>
                        <a href="draft.php" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-stone-700 hover:bg-white">
                            <i data-lucide="history" class="h-4 w-4 text-stone-500"></i>
                            Draft
                        </a>
                        <a href="logout.php" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-red-600 hover:bg-white">
                            <i data-lucide="log-out" class="h-4 w-4"></i>
                            Keluar (<?= htmlspecialchars($loggedClient['nama_klien'], ENT_QUOTES, 'UTF-8') ?>)
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </header>

    <!-- ==================== PAGE HEADER ==================== -->
    <section class="border-b border-stone-200/80 bg-grid-pattern">
        <div class="mx-auto max-w-7xl px-4 py-12 sm:px-6 lg:px-8">
            <div class="flex flex-col gap-4 md:flex-row md:items-end md:justify-between">
                <div>
                    <a href="index.php" class="inline-flex items-center gap-1.5 text-xs font-semibold text-stone-500 transition hover:text-studio-ink">
                        <i data-lucide="arrow-left" class="h-3.5 w-3.5"></i>
                        Kembali ke Beranda
                    </a>
                    <div class="mt-4 inline-flex items-center gap-2 rounded-full bg-studio-sand px-3.5 py-1 text-xs font-bold uppercase tracking-wider text-studio-accentDark">
                        <i data-lucide="user-check" class="h-3.5 w-3.5"></i>
                        Client Onboarding
                    </div>
                    <h1 class="mt-3 text-3xl font-extrabold tracking-tight text-studio-ink sm:text-4xl">
                        Registrasi Klien Baru
                    </h1>
                    <p class="mt-2 max-w-2xl text-sm leading-relaxed text-stone-600 sm:text-base">
                        Lengkapi profil bisnis Anda sebelum mengajukan brief reservasi. Pilih skala bisnis agar sistem menyesuaikan kebutuhan administrasi dan legalitas proyek.
                    </p>
                </div>

                <a href="login.php" class="inline-flex items-center gap-3 self-start rounded-2xl border border-stone-200 bg-white px-4 py-3 shadow-sm transition hover:border-studio-ink md:self-auto">
                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-studio-cream text-studio-accent">
                        <i data-lucide="key-round" class="h-5 w-5"></i>
                    </div>
                    <div>
                        <span class="block text-[11px] font-semibold uppercase tracking-wider text-stone-400">Sudah Terdaftar?</span>
                        <span class="text-sm font-extrabold text-studio-ink">Masuk Akun Klien</span>
                    </div>
                </a>
            </div>
        </div>
    </section>

    <!-- ==================== MAIN REGISTRATION SECTION ==================== -->
    <main class="mx-auto max-w-7xl px-4 py-12 sm:px-6 lg:px-8 lg:py-16">
        <div class="grid gap-10 lg:grid-cols-12">

            <!-- Form Container (Left 8 cols) -->
            <div class="lg:col-span-8">

                <!-- Success Alert -->
                <?php if ($successData !== null): ?>
                    <div class="mb-8 overflow-hidden rounded-3xl border border-emerald-200 bg-emerald-50/90 p-6 shadow-sm sm:p-8">
                        <div class="flex flex-col gap-4 sm:flex-row sm:items-start">
                            <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-emerald-600 text-white shadow-sm">
                                <i data-lucide="check-circle-2" class="h-6 w-6"></i>
                            </div>
                            <div class="flex-1">
                                <span class="inline-flex items-center rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-bold text-emerald-800">
                                    Transaksi Berhasil Disimpan
                                </span>
                                <h2 class="mt-2 text-xl font-extrabold text-emerald-950">
                                    Selamat bergabung, <?= htmlspecialchars($successData['nama_klien'], ENT_QUOTES, 'UTF-8') ?>!
                                </h2>
                                <p class="mt-1 text-sm text-emerald-900">
                                    Data akun klien berhasil disimpan ke tabel <code class="rounded bg-emerald-100 px-1.5 py-0.5 text-xs font-semibold">KLIEN</code> dan tabel subclass <strong class="font-bold"><?= htmlspecialchars($successData['skala_bisnis'], ENT_QUOTES, 'UTF-8') ?></strong>.
                                </p>

                                <div class="mt-4 grid gap-2 rounded-2xl border border-emerald-200/80 bg-white/80 p-4 text-xs text-stone-700 sm:grid-cols-2">
                                    <div><span class="font-semibold text-stone-400">ID Klien:</span> <strong class="font-mono text-studio-ink">#<?= (int) $successData['id_klien'] ?></strong></div>
                                    <div><span class="font-semibold text-stone-400">Email:</span> <?= htmlspecialchars($successData['email'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <div class="sm:col-span-2"><span class="font-semibold text-stone-400">Detail Skala:</span> <?= htmlspecialchars($successData['detail_info'], ENT_QUOTES, 'UTF-8') ?></div>
                                </div>

                                <div class="mt-5 flex flex-wrap gap-3">
                                    <a href="reservasi.php"
                                       class="inline-flex items-center gap-2 rounded-full bg-studio-ink px-5 py-2.5 text-xs font-bold text-white transition hover:bg-studio-accent">
                                        <span>Lanjut Buat Reservasi</span>
                                        <i data-lucide="arrow-right" class="h-4 w-4"></i>
                                    </a>
                                    <a href="index.php#katalog"
                                       class="inline-flex items-center gap-2 rounded-full border border-emerald-300 bg-white px-5 py-2.5 text-xs font-bold text-emerald-900 transition hover:bg-emerald-100">
                                        Lihat Katalog Layanan
                                    </a>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Error Alert -->
                <?php if (!empty($errors)): ?>
                    <div class="mb-8 rounded-3xl border border-red-200 bg-red-50 p-6 text-red-900 shadow-sm">
                        <div class="flex items-start gap-3">
                            <i data-lucide="alert-triangle" class="mt-0.5 h-5 w-5 shrink-0 text-red-600"></i>
                            <div>
                                <h3 class="text-sm font-extrabold">Periksa Kembali Data Formulir</h3>
                                <ul class="mt-2 list-disc space-y-1 pl-4 text-xs sm:text-sm">
                                    <?php foreach ($errors as $err): ?>
                                        <li><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($alreadyLoggedIn): ?>
                <!-- Already Logged In Notice -->
                <div class="rounded-3xl border border-amber-200 bg-amber-50 p-8 text-center shadow-sm">
                    <i data-lucide="shield-alert" class="mx-auto h-10 w-10 text-amber-600"></i>
                    <h2 class="mt-4 text-xl font-extrabold text-studio-ink">Anda Sudah Masuk</h2>
                    <p class="mt-2 text-sm text-stone-600">Anda sedang login sebagai <strong><?= htmlspecialchars($loggedClient['nama_klien'], ENT_QUOTES, 'UTF-8') ?></strong>. Keluar terlebih dahulu untuk mendaftarkan bisnis baru.</p>
                    <a href="logout.php?redirect=register.php" class="mt-5 inline-flex items-center gap-2 rounded-full bg-studio-ink px-6 py-3 text-sm font-bold text-white transition hover:bg-studio-accent">
                        <i data-lucide="log-out" class="h-4 w-4"></i> Keluar &amp; Daftar Bisnis Baru
                    </a>
                </div>
                <?php else: ?>
                <!-- Alpine.js Form Card -->
                <form method="POST"
                      action="register.php"
                      x-data="{ skala: '<?= htmlspecialchars($old['skala_bisnis'], ENT_QUOTES, 'UTF-8') ?>' }"
                      class="rounded-[2rem] border border-stone-200/90 bg-white p-6 shadow-soft sm:p-10">

                    <!-- Step 1: Identitas Umum Klien (Superclass KLIEN) -->
                    <div>
                        <div class="border-b border-stone-100 pb-4">
                            <div>
                                <span class="text-[11px] font-bold uppercase tracking-widest text-studio-accent">Bagian 01</span>
                                <h2 class="text-lg font-extrabold text-studio-ink sm:text-xl">Informasi Umum Klien</h2>
                            </div>
                        </div>

                        <div class="mt-6 grid gap-5 sm:grid-cols-2">
                            <div class="sm:col-span-2">
                                <label for="nama_klien" class="block text-xs font-bold uppercase tracking-wider text-stone-600">
                                    Nama Klien / Perusahaan <span class="text-studio-accent">*</span>
                                </label>
                                <div class="relative mt-2">
                                    <i data-lucide="briefcase" class="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-stone-400"></i>
                                    <input type="text"
                                           id="nama_klien"
                                           name="nama_klien"
                                           maxlength="100"
                                           required
                                           value="<?= htmlspecialchars($old['nama_klien'], ENT_QUOTES, 'UTF-8') ?>"
                                           placeholder="Contoh: PT Kreasi Nusantara Mandiri"
                                           class="w-full rounded-2xl border border-stone-200 bg-studio-cream/50 py-3 pl-11 pr-4 text-sm font-medium text-studio-ink placeholder-stone-400 outline-none transition focus:border-studio-accent focus:bg-white focus:ring-2 focus:ring-orange-100">
                                </div>
                            </div>

                            <div>
                                <label for="email" class="block text-xs font-bold uppercase tracking-wider text-stone-600">
                                    Email Resmi <span class="text-studio-accent">*</span>
                                </label>
                                <div class="relative mt-2">
                                    <i data-lucide="mail" class="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-stone-400"></i>
                                    <input type="email"
                                           id="email"
                                           name="email"
                                           maxlength="100"
                                           required
                                           value="<?= htmlspecialchars($old['email'], ENT_QUOTES, 'UTF-8') ?>"
                                           placeholder="brand@perusahaan.id"
                                           class="w-full rounded-2xl border border-stone-200 bg-studio-cream/50 py-3 pl-11 pr-4 text-sm font-medium text-studio-ink placeholder-stone-400 outline-none transition focus:border-studio-accent focus:bg-white focus:ring-2 focus:ring-orange-100">
                                </div>
                            </div>

                            <div>
                                <label for="nomor_telepon" class="block text-xs font-bold uppercase tracking-wider text-stone-600">
                                    Nomor Telepon / WhatsApp <span class="text-studio-accent">*</span>
                                </label>
                                <div class="relative mt-2">
                                    <i data-lucide="phone" class="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-stone-400"></i>
                                    <input type="text"
                                           id="nomor_telepon"
                                           name="nomor_telepon"
                                           maxlength="20"
                                           required
                                           value="<?= htmlspecialchars($old['nomor_telepon'], ENT_QUOTES, 'UTF-8') ?>"
                                           placeholder="081234567890"
                                           class="w-full rounded-2xl border border-stone-200 bg-studio-cream/50 py-3 pl-11 pr-4 text-sm font-medium text-studio-ink placeholder-stone-400 outline-none transition focus:border-studio-accent focus:bg-white focus:ring-2 focus:ring-orange-100">
                                </div>
                            </div>

                            <div class="sm:col-span-2">
                                <label for="alamat" class="block text-xs font-bold uppercase tracking-wider text-stone-600">
                                    Alamat Lengkap <span class="text-studio-accent">*</span>
                                </label>
                                <div class="relative mt-2">
                                    <i data-lucide="map-pin" class="pointer-events-none absolute left-4 top-3.5 h-4 w-4 text-stone-400"></i>
                                    <textarea id="alamat"
                                              name="alamat"
                                              rows="3"
                                              required
                                              placeholder="Jl. Kemang Raya No. 10, Jakarta Selatan"
                                              class="w-full rounded-2xl border border-stone-200 bg-studio-cream/50 py-3 pl-11 pr-4 text-sm font-medium text-studio-ink placeholder-stone-400 outline-none transition focus:border-studio-accent focus:bg-white focus:ring-2 focus:ring-orange-100"><?= htmlspecialchars($old['alamat'], ENT_QUOTES, 'UTF-8') ?></textarea>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Step 2: Pilihan Skala Bisnis + Input Spesifik Alpine.js -->
                    <div class="mt-10">
                        <div class="border-b border-stone-100 pb-4">
                            <div>
                                <span class="text-[11px] font-bold uppercase tracking-widest text-studio-accent">Bagian 02</span>
                                <h2 class="text-lg font-extrabold text-studio-ink sm:text-xl">Pilih Skala Bisnis</h2>
                            </div>
                        </div>

                        <!-- Hidden / Radio Cards for Skala Bisnis -->
                        <input type="hidden" name="skala_bisnis" :value="skala">

                        <div class="mt-6 grid gap-3.5 sm:grid-cols-3">
                            <!-- Small Enterprise Option -->
                            <button type="button"
                                    @click="skala = 'Small Enterprise'"
                                    :class="skala === 'Small Enterprise'
                                        ? 'border-studio-ink bg-studio-ink text-white shadow-soft ring-2 ring-studio-ink/15'
                                        : 'border-stone-200 bg-white text-studio-ink hover:border-stone-300 hover:bg-stone-50'"
                                    class="group relative flex flex-col items-start rounded-2xl border p-4 text-left transition duration-200">
                                <div class="flex w-full items-center justify-between">
                                    <span :class="skala === 'Small Enterprise' ? 'bg-amber-400/20 text-amber-300' : 'bg-amber-50 text-amber-700'"
                                          class="flex h-9 w-9 items-center justify-center rounded-xl transition">
                                        <i data-lucide="store" class="h-4 w-4"></i>
                                    </span>
                                    <span :class="skala === 'Small Enterprise' ? 'border-white bg-studio-accent' : 'border-stone-300 bg-white'"
                                          class="flex h-5 w-5 items-center justify-center rounded-full border transition">
                                        <span x-show="skala === 'Small Enterprise'" class="h-2 w-2 rounded-full bg-white"></span>
                                    </span>
                                </div>
                                <span class="mt-3.5 text-sm font-extrabold">Small Enterprise</span>
                                <span :class="skala === 'Small Enterprise' ? 'text-stone-300' : 'text-stone-500'"
                                      class="mt-1 text-xs leading-relaxed">
                                    UMKM &amp; brand independen.
                                </span>
                            </button>

                            <!-- Medium Enterprise Option -->
                            <button type="button"
                                    @click="skala = 'Medium Enterprise'"
                                    :class="skala === 'Medium Enterprise'
                                        ? 'border-studio-ink bg-studio-ink text-white shadow-soft ring-2 ring-studio-ink/15'
                                        : 'border-stone-200 bg-white text-studio-ink hover:border-stone-300 hover:bg-stone-50'"
                                    class="group relative flex flex-col items-start rounded-2xl border p-4 text-left transition duration-200">
                                <div class="flex w-full items-center justify-between">
                                    <span :class="skala === 'Medium Enterprise' ? 'bg-indigo-400/20 text-indigo-300' : 'bg-indigo-50 text-indigo-700'"
                                          class="flex h-9 w-9 items-center justify-center rounded-xl transition">
                                        <i data-lucide="building-2" class="h-4 w-4"></i>
                                    </span>
                                    <span :class="skala === 'Medium Enterprise' ? 'border-white bg-studio-accent' : 'border-stone-300 bg-white'"
                                          class="flex h-5 w-5 items-center justify-center rounded-full border transition">
                                        <span x-show="skala === 'Medium Enterprise'" class="h-2 w-2 rounded-full bg-white"></span>
                                    </span>
                                </div>
                                <span class="mt-3.5 text-sm font-extrabold">Medium Enterprise</span>
                                <span :class="skala === 'Medium Enterprise' ? 'text-stone-300' : 'text-stone-500'"
                                      class="mt-1 text-xs leading-relaxed">
                                    Perusahaan berbadan NPWP.
                                </span>
                            </button>

                            <!-- Large Enterprise Option -->
                            <button type="button"
                                    @click="skala = 'Large Enterprise'"
                                    :class="skala === 'Large Enterprise'
                                        ? 'border-studio-ink bg-studio-ink text-white shadow-soft ring-2 ring-studio-ink/15'
                                        : 'border-stone-200 bg-white text-studio-ink hover:border-stone-300 hover:bg-stone-50'"
                                    class="group relative flex flex-col items-start rounded-2xl border p-4 text-left transition duration-200">
                                <div class="flex w-full items-center justify-between">
                                    <span :class="skala === 'Large Enterprise' ? 'bg-emerald-400/20 text-emerald-300' : 'bg-emerald-50 text-emerald-700'"
                                          class="flex h-9 w-9 items-center justify-center rounded-xl transition">
                                        <i data-lucide="landmark" class="h-4 w-4"></i>
                                    </span>
                                    <span :class="skala === 'Large Enterprise' ? 'border-white bg-studio-accent' : 'border-stone-300 bg-white'"
                                          class="flex h-5 w-5 items-center justify-center rounded-full border transition">
                                        <span x-show="skala === 'Large Enterprise'" class="h-2 w-2 rounded-full bg-white"></span>
                                    </span>
                                </div>
                                <span class="mt-3.5 text-sm font-extrabold">Large Enterprise</span>
                                <span :class="skala === 'Large Enterprise' ? 'text-stone-300' : 'text-stone-500'"
                                      class="mt-1 text-xs leading-relaxed">
                                    Korporasi &amp; grup holding.
                                </span>
                            </button>
                        </div>

                        <!-- Dynamic Subclass Fields Container -->
                        <div class="mt-6 rounded-3xl border border-stone-200/80 bg-studio-cream/70 p-5 sm:p-6">

                            <!-- Small Enterprise Fields -->
                            <div x-show="skala === 'Small Enterprise'"
                                 x-transition:enter="transition ease-out duration-250"
                                 x-transition:enter-start="opacity-0 translate-y-2"
                                 x-transition:enter-end="opacity-100 translate-y-0"
                                 x-cloak>
                                <div class="flex items-center gap-2 text-xs font-extrabold uppercase tracking-wider text-amber-800">
                                    <span class="h-2 w-2 rounded-full bg-amber-500"></span>
                                    Informasi Bisnis
                                </div>

                                <div class="mt-4">
                                    <label for="jumlah_karyawan" class="block text-xs font-bold uppercase tracking-wider text-stone-600">
                                        Jumlah Karyawan <span class="text-studio-accent">*</span>
                                    </label>
                                    <div class="relative mt-2">
                                        <i data-lucide="users" class="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-stone-400"></i>
                                        <input type="number"
                                               id="jumlah_karyawan"
                                               name="jumlah_karyawan"
                                               min="1"
                                               step="1"
                                               :required="skala === 'Small Enterprise'"
                                               :disabled="skala !== 'Small Enterprise'"
                                               value="<?= htmlspecialchars($old['jumlah_karyawan'], ENT_QUOTES, 'UTF-8') ?>"
                                               placeholder="Contoh: 12"
                                               class="w-full rounded-2xl border border-stone-200 bg-white py-3 pl-11 pr-4 text-sm font-medium text-studio-ink placeholder-stone-400 outline-none transition focus:border-studio-accent focus:ring-2 focus:ring-orange-100">
                                    </div>
                                </div>
                            </div>

                            <!-- Medium Enterprise Fields -->
                            <div x-show="skala === 'Medium Enterprise'"
                                 x-transition:enter="transition ease-out duration-250"
                                 x-transition:enter-start="opacity-0 translate-y-2"
                                 x-transition:enter-end="opacity-100 translate-y-0"
                                 x-cloak>
                                <div class="flex items-center gap-2 text-xs font-extrabold uppercase tracking-wider text-indigo-800">
                                    <span class="h-2 w-2 rounded-full bg-indigo-500"></span>
                                    Informasi Bisnis
                                </div>

                                <div class="mt-4">
                                    <label for="nomor_npwp" class="block text-xs font-bold uppercase tracking-wider text-stone-600">
                                        Nomor NPWP Perusahaan <span class="text-studio-accent">*</span>
                                    </label>
                                    <div class="relative mt-2">
                                        <i data-lucide="file-badge" class="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-stone-400"></i>
                                        <input type="text"
                                               id="nomor_npwp"
                                               name="nomor_npwp"
                                               maxlength="25"
                                               :required="skala === 'Medium Enterprise'"
                                               :disabled="skala !== 'Medium Enterprise'"
                                               value="<?= htmlspecialchars($old['nomor_npwp'], ENT_QUOTES, 'UTF-8') ?>"
                                               placeholder="Contoh: 01.234.567.8-401.000"
                                               class="w-full rounded-2xl border border-stone-200 bg-white py-3 pl-11 pr-4 text-sm font-medium text-studio-ink placeholder-stone-400 outline-none transition focus:border-studio-accent focus:ring-2 focus:ring-orange-100">
                                    </div>
                                </div>
                            </div>

                            <!-- Large Enterprise Fields -->
                            <div x-show="skala === 'Large Enterprise'"
                                 x-transition:enter="transition ease-out duration-250"
                                 x-transition:enter-start="opacity-0 translate-y-2"
                                 x-transition:enter-end="opacity-100 translate-y-0"
                                 x-cloak>
                                <div class="flex items-center gap-2 text-xs font-extrabold uppercase tracking-wider text-emerald-800">
                                    <span class="h-2 w-2 rounded-full bg-emerald-500"></span>
                                    Informasi Bisnis
                                </div>

                                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                                    <div>
                                        <label for="nama_holding" class="block text-xs font-bold uppercase tracking-wider text-stone-600">
                                            Nama Holding Company <span class="text-studio-accent">*</span>
                                        </label>
                                        <div class="relative mt-2">
                                            <i data-lucide="network" class="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-stone-400"></i>
                                            <input type="text"
                                                   id="nama_holding"
                                                   name="nama_holding"
                                                   maxlength="100"
                                                   :required="skala === 'Large Enterprise'"
                                                   :disabled="skala !== 'Large Enterprise'"
                                                   value="<?= htmlspecialchars($old['nama_holding'], ENT_QUOTES, 'UTF-8') ?>"
                                                   placeholder="Contoh: Nusantara Holding Corp"
                                                   class="w-full rounded-2xl border border-stone-200 bg-white py-3 pl-11 pr-4 text-sm font-medium text-studio-ink placeholder-stone-400 outline-none transition focus:border-studio-accent focus:ring-2 focus:ring-orange-100">
                                        </div>
                                    </div>

                                    <div>
                                        <label for="kontak_legal" class="block text-xs font-bold uppercase tracking-wider text-stone-600">
                                            Kontak Legal PIC <span class="text-studio-accent">*</span>
                                        </label>
                                        <div class="relative mt-2">
                                            <i data-lucide="scale" class="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-stone-400"></i>
                                            <input type="text"
                                                   id="kontak_legal"
                                                   name="kontak_legal"
                                                   maxlength="100"
                                                   :required="skala === 'Large Enterprise'"
                                                   :disabled="skala !== 'Large Enterprise'"
                                                   value="<?= htmlspecialchars($old['kontak_legal'], ENT_QUOTES, 'UTF-8') ?>"
                                                   placeholder="Contoh: Rina Wijaya, S.H."
                                                   class="w-full rounded-2xl border border-stone-200 bg-white py-3 pl-11 pr-4 text-sm font-medium text-studio-ink placeholder-stone-400 outline-none transition focus:border-studio-accent focus:ring-2 focus:ring-orange-100">
                                        </div>
                                    </div>
                                </div>
                            </div>

                        </div>
                    </div>

                    <!-- Submit Area -->
                    <div class="mt-8 flex flex-col items-stretch justify-end gap-4 border-t border-stone-100 pt-6 sm:flex-row sm:items-center">
                        <button type="submit"
                                class="inline-flex items-center justify-center gap-2 rounded-full bg-studio-ink px-8 py-3.5 text-sm font-bold text-white shadow-soft transition hover:bg-studio-accent">
                            <i data-lucide="user-plus" class="h-4 w-4"></i>
                            Daftarkan Klien
                        </button>
                    </div>
                </form>
                <?php endif; ?>
            </div>

            <!-- Info Sidebar (Right 4 cols) -->
            <aside class="space-y-6 lg:col-span-4">
                <div class="rounded-3xl border border-stone-200/90 bg-white p-6 shadow-card">
                    <div class="flex items-center gap-3">
                        <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-studio-sand text-studio-accentDark">
                            <i data-lucide="shield-check" class="h-5 w-5"></i>
                        </div>
                        <div>
                            <h3 class="text-sm font-extrabold text-studio-ink">Panduan Skala Bisnis</h3>
                            <p class="text-xs text-stone-500">Pilih kategori sesuai entitas Anda</p>
                        </div>
                    </div>

                    <div class="mt-5 space-y-3">
                        <div class="rounded-2xl bg-amber-50/70 px-4 py-3 text-xs">
                            <span class="block font-bold text-amber-900">Small Enterprise</span>
                            <span class="mt-0.5 block text-amber-800/80">Untuk UMKM &amp; brand independen dengan pendataan jumlah karyawan.</span>
                        </div>
                        <div class="rounded-2xl bg-indigo-50/70 px-4 py-3 text-xs">
                            <span class="block font-bold text-indigo-900">Medium Enterprise</span>
                            <span class="mt-0.5 block text-indigo-800/80">Untuk perusahaan berkembang dengan pencatatan nomor NPWP resmi.</span>
                        </div>
                        <div class="rounded-2xl bg-emerald-50/70 px-4 py-3 text-xs">
                            <span class="block font-bold text-emerald-900">Large Enterprise</span>
                            <span class="mt-0.5 block text-emerald-800/80">Untuk korporasi &amp; grup holding beserta kontak legal PIC.</span>
                        </div>
                    </div>
                </div>

                <div class="rounded-3xl border border-stone-200/90 bg-studio-ink p-6 text-white shadow-soft">
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-white/10 px-3 py-1 text-[11px] font-bold uppercase tracking-wider text-amber-300">
                        <i data-lucide="sparkles" class="h-3.5 w-3.5"></i>
                        Langkah Selanjutnya
                    </span>
                    <h3 class="mt-4 text-lg font-extrabold tracking-tight">Siap Memulai Brief Proyek?</h3>
                    <p class="mt-2 text-xs leading-relaxed text-stone-300">
                        Setelah registrasi klien selesai, Anda dapat langsung memilih layanan dari katalog dan mengirimkan brief kebutuhan proyek ke tim Salma Nur Faizah.
                    </p>
                    <?php if ($loggedClient !== null): ?>
                        <a href="reservasi.php"
                           class="mt-5 inline-flex w-full items-center justify-center gap-2 rounded-full bg-white px-5 py-3 text-xs font-extrabold text-studio-ink transition hover:bg-studio-accent hover:text-white">
                            <span>Menuju Form Reservasi</span>
                            <i data-lucide="arrow-right" class="h-4 w-4"></i>
                        </a>
                    <?php else: ?>
                        <a href="index.php#katalog"
                           class="mt-5 inline-flex w-full items-center justify-center gap-2 rounded-full bg-white px-5 py-3 text-xs font-extrabold text-studio-ink transition hover:bg-studio-accent hover:text-white">
                            <span>Lihat Katalog Layanan</span>
                            <i data-lucide="arrow-right" class="h-4 w-4"></i>
                        </a>
                    <?php endif; ?>
                </div>
            </aside>

        </div>
    </main>

    <!-- ==================== FOOTER ==================== -->
    <footer class="border-t border-stone-200 bg-studio-ink text-stone-300">
        <div class="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
            <div class="flex flex-col justify-between gap-6 md:flex-row md:items-center">
                <div class="flex items-center gap-3">
                    <div class="flex h-9 w-9 items-center justify-center rounded-xl bg-white text-studio-ink font-extrabold text-sm">MS</div>
                    <div>
                        <span class="block text-sm font-extrabold text-white">Mixed by Salma</span>
                        <span class="block text-xs text-stone-400">Creative &amp; Brand Strategy Studio</span>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-6 text-xs font-medium">
                    <a href="index.php#katalog" class="hover:text-white transition">Katalog</a>
                    <a href="register.php" class="text-white font-semibold">Registrasi Klien</a>
                    <?php if ($loggedClient !== null): ?>
                        <a href="reservasi.php" class="hover:text-white transition">Buat Reservasi</a>
                        <a href="logout.php" class="hover:text-white transition">Keluar</a>
                    <?php else: ?>
                        <a href="login.php" class="hover:text-white transition">Masuk Klien</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </footer>

    <script>
        lucide.createIcons();

        // Mobile Navbar Toggle
        const mobileMenuBtn = document.getElementById('mobileMenuBtn');
        const mobileMenu = document.getElementById('mobileMenu');
        const iconMenuOpen = document.getElementById('iconMenuOpen');
        const iconMenuClose = document.getElementById('iconMenuClose');

        if (mobileMenuBtn && mobileMenu) {
            mobileMenuBtn.addEventListener('click', () => {
                const isHidden = mobileMenu.classList.toggle('hidden');
                mobileMenuBtn.setAttribute('aria-expanded', String(!isHidden));
                iconMenuOpen.classList.toggle('hidden', !isHidden);
                iconMenuClose.classList.toggle('hidden', isHidden);
            });
        }
    </script>
</body>
</html>
