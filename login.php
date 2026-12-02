<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';

// Sanitasi redirect target lokal agar aman dari open redirect
$redirectTarget = 'reservasi.php';
if (!empty($_GET['redirect'])) {
    $candidate = basename((string) $_GET['redirect']);
    if (in_array($candidate, ['reservasi.php', 'draft.php', 'index.php'], true)) {
        $redirectTarget = $candidate;
    }
}

// Jika sudah login sebagai klien, langsung arahkan
if (isClientLoggedIn()) {
    header('Location: ' . $redirectTarget);
    exit;
}

$errors = [];
$oldEmail = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $oldEmail = trim((string) ($_POST['email'] ?? ''));
    $nomorTelepon = trim((string) ($_POST['nomor_telepon'] ?? ''));

    if (!empty($_POST['redirect'])) {
        $candidate = basename((string) $_POST['redirect']);
        if (in_array($candidate, ['reservasi.php', 'draft.php', 'index.php'], true)) {
            $redirectTarget = $candidate;
        }
    }

    if ($oldEmail === '' || !filter_var($oldEmail, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Masukkan alamat email bisnis yang valid.';
    }
    if ($nomorTelepon === '') {
        $errors[] = 'Masukkan nomor telepon yang terdaftar.';
    }

    if (empty($errors)) {
        try {
            $stmt = $pdo->prepare("
                SELECT
                    k.id_klien,
                    k.nama_klien,
                    k.email,
                    k.nomor_telepon,
                    COALESCE(s.skala_bisnis, m.skala_bisnis, l.skala_bisnis, 'Umum') AS skala_bisnis
                FROM KLIEN k
                LEFT JOIN SMALL_ENTERPRISE s ON k.id_klien = s.id_klien
                LEFT JOIN MEDIUM_ENTERPRISE m ON k.id_klien = m.id_klien
                LEFT JOIN LARGE_ENTERPRISE l ON k.id_klien = l.id_klien
                WHERE LOWER(k.email) = LOWER(:email)
                  AND k.nomor_telepon = :nomor_telepon
                LIMIT 1
            ");
            $stmt->execute([
                ':email'         => $oldEmail,
                ':nomor_telepon' => $nomorTelepon,
            ]);
            $client = $stmt->fetch();

            if ($client) {
                loginClientSession($client);
                header('Location: ' . $redirectTarget);
                exit;
            } else {
                $errors[] = 'Kombinasi email dan nomor telepon tidak ditemukan. Pastikan bisnis Anda sudah terdaftar.';
            }
        } catch (PDOException $e) {
            $errors[] = 'Gagal memverifikasi akun klien: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Masuk Akun Klien — Mixed by Salma Studio</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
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
                    }
                }
            }
        }
    </script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background-color: #FAF8F5;
            color: #141413;
        }
        .bg-grid-pattern {
            background-image: radial-gradient(rgba(20, 20, 19, 0.07) 1px, transparent 1px);
            background-size: 24px 24px;
        }
    </style>
</head>
<body class="min-h-screen flex flex-col antialiased selection:bg-studio-accent selection:text-white">

    <!-- Navbar Klien -->
    <header class="sticky top-0 z-50 border-b border-stone-200/80 bg-[#FAF8F5]/85 backdrop-blur-md">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="flex h-20 items-center justify-between gap-4">
                <a href="index.php" class="group flex items-center gap-3">
                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-studio-ink text-white shadow-sm transition-transform duration-300 group-hover:rotate-6">
                        <span class="text-sm font-extrabold tracking-tighter">MS</span>
                    </div>
                    <div>
                        <span class="block text-base font-extrabold tracking-tight text-studio-ink">Mixed by Salma</span>
                        <span class="block text-[11px] font-medium uppercase tracking-widest text-stone-500">Creative Studio</span>
                    </div>
                </a>

                <nav class="hidden md:flex items-center gap-1 rounded-full border border-stone-200/90 bg-white/80 p-1.5 shadow-sm">
                    <a href="index.php#katalog" class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-stone-600 transition hover:bg-stone-100 hover:text-studio-ink">
                        <i data-lucide="layout-grid" class="h-4 w-4 text-stone-400"></i>
                        Katalog
                    </a>
                    <a href="register.php" class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-stone-600 transition hover:bg-stone-100 hover:text-studio-ink">
                        <i data-lucide="user-plus" class="h-4 w-4 text-stone-400"></i>
                        Registrasi Klien
                    </a>
                    <a href="reservasi.php" class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-stone-600 transition hover:bg-stone-100 hover:text-studio-ink">
                        <i data-lucide="calendar-plus" class="h-4 w-4 text-stone-400"></i>
                        Buat Reservasi
                    </a>
                </nav>

                <a href="register.php" class="inline-flex items-center gap-2 rounded-full bg-studio-ink px-5 py-2.5 text-xs font-bold text-white transition hover:bg-studio-accent">
                    <i data-lucide="user-plus" class="h-3.5 w-3.5"></i>
                    Daftar Bisnis Baru
                </a>
            </div>
        </div>
    </header>

    <main class="flex-1 bg-grid-pattern flex items-center justify-center px-4 py-14 sm:px-6">
        <div class="w-full max-w-md">
            <div class="rounded-[2rem] border border-stone-200/90 bg-white p-7 shadow-soft sm:p-9">
                <div class="inline-flex items-center gap-2 rounded-full bg-studio-sand px-3 py-1 text-[11px] font-bold uppercase tracking-wider text-studio-accentDark">
                    <i data-lucide="key-round" class="h-3.5 w-3.5"></i>
                    Portal Klien
                </div>
                <h1 class="mt-4 text-2xl font-extrabold tracking-tight text-studio-ink">
                    Masuk ke Akun Bisnis Anda
                </h1>
                <p class="mt-1.5 text-xs leading-relaxed text-stone-500">
                    Untuk menjaga privasi, reservasi hanya dapat dibuat atas nama bisnis Anda sendiri setelah verifikasi email dan nomor telepon terdaftar.
                </p>

                <?php if (!empty($errors)): ?>
                    <div class="mt-5 rounded-2xl border border-red-200 bg-red-50 p-4 text-xs text-red-900">
                        <ul class="list-disc space-y-1 pl-4">
                            <?php foreach ($errors as $err): ?>
                                <li><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <form method="POST" action="login.php" class="mt-6 space-y-4">
                    <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirectTarget, ENT_QUOTES, 'UTF-8') ?>">

                    <div>
                        <label for="email" class="block text-xs font-bold uppercase tracking-wider text-stone-600">
                            Email Terdaftar <span class="text-studio-accent">*</span>
                        </label>
                        <div class="relative mt-2">
                            <i data-lucide="mail" class="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-stone-400"></i>
                            <input type="email"
                                   id="email"
                                   name="email"
                                   required
                                   value="<?= htmlspecialchars($oldEmail, ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="halo@bisnisanda.id"
                                   class="w-full rounded-2xl border border-stone-200 bg-studio-cream/50 py-3 pl-11 pr-4 text-sm font-medium text-studio-ink outline-none transition focus:border-studio-accent focus:bg-white focus:ring-2 focus:ring-orange-100">
                        </div>
                    </div>

                    <div>
                        <label for="nomor_telepon" class="block text-xs font-bold uppercase tracking-wider text-stone-600">
                            Nomor Telepon Terdaftar <span class="text-studio-accent">*</span>
                        </label>
                        <div class="relative mt-2">
                            <i data-lucide="phone" class="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-stone-400"></i>
                            <input type="text"
                                   id="nomor_telepon"
                                   name="nomor_telepon"
                                   required
                                   placeholder="0812345678xx"
                                   class="w-full rounded-2xl border border-stone-200 bg-studio-cream/50 py-3 pl-11 pr-4 text-sm font-medium text-studio-ink outline-none transition focus:border-studio-accent focus:bg-white focus:ring-2 focus:ring-orange-100">
                        </div>
                    </div>

                    <button type="submit"
                            class="mt-2 inline-flex w-full items-center justify-center gap-2 rounded-full bg-studio-ink px-6 py-3.5 text-sm font-extrabold text-white shadow-soft transition hover:bg-studio-accent">
                        <i data-lucide="log-in" class="h-4 w-4"></i>
                        Masuk &amp; Lanjutkan
                    </button>
                </form>

                <div class="mt-6 border-t border-stone-100 pt-5 text-center text-xs text-stone-500">
                    Bisnis Anda belum terdaftar?
                    <a href="register.php" class="font-bold text-studio-accent hover:underline">Registrasi Klien Baru</a>
                </div>
            </div>
        </div>
    </main>

    <script>
        lucide.createIcons();
    </script>
</body>
</html>
