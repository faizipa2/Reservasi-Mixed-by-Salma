<?php
require_once __DIR__ . '/config/auth.php';

if (isAdminLoggedIn()) {
    header('Location: admin.php');
    exit;
}

$error = null;
$oldUsername = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $oldUsername = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if (attemptAdminLogin($oldUsername, $password)) {
        header('Location: admin.php');
        exit;
    }

    $error = 'Username atau kata sandi Admin tidak sesuai.';
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Login — Mixed by Salma Studio</title>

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
                            ink: '#141413',
                            accent: '#D95D39',
                        }
                    }
                }
            }
        }
    </script>
    <script src="https://unpkg.com/lucide@latest"></script>
</head>
<body class="min-h-screen flex items-center justify-center bg-[#141413] px-4 py-12 font-sans antialiased text-white selection:bg-studio-accent">

    <div class="w-full max-w-md">
        <div class="mb-8 text-center">
            <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-white text-studio-ink font-extrabold text-base shadow-lg">
                MS
            </div>
            <h1 class="mt-4 text-2xl font-extrabold tracking-tight">Mixed by Salma — Admin</h1>
            <p class="mt-1 text-xs text-stone-400">Akses terbatas khusus tim internal &amp; Creative Director.</p>
        </div>

        <div class="rounded-[2rem] border border-stone-800 bg-stone-900/90 p-7 shadow-2xl sm:p-8">
            <?php if ($error !== null): ?>
                <div class="mb-5 flex items-center gap-2.5 rounded-2xl border border-red-500/30 bg-red-500/10 p-3.5 text-xs text-red-300">
                    <i data-lucide="shield-alert" class="h-4 w-4 shrink-0 text-red-400"></i>
                    <span><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="admin_login.php" class="space-y-4">
                <div>
                    <label for="username" class="block text-xs font-bold uppercase tracking-wider text-stone-400">Username Admin</label>
                    <input type="text"
                           id="username"
                           name="username"
                           required
                           value="<?= htmlspecialchars($oldUsername, ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="admin"
                           class="mt-2 w-full rounded-2xl border border-stone-700 bg-stone-950/70 px-4 py-3 text-sm text-white placeholder-stone-500 outline-none transition focus:border-studio-accent">
                </div>

                <div>
                    <label for="password" class="block text-xs font-bold uppercase tracking-wider text-stone-400">Kata Sandi</label>
                    <input type="password"
                           id="password"
                           name="password"
                           required
                           placeholder="••••••••"
                           class="mt-2 w-full rounded-2xl border border-stone-700 bg-stone-950/70 px-4 py-3 text-sm text-white placeholder-stone-500 outline-none transition focus:border-studio-accent">
                </div>

                <button type="submit"
                        class="mt-2 inline-flex w-full items-center justify-center gap-2 rounded-full bg-studio-accent px-6 py-3.5 text-sm font-extrabold text-white transition hover:bg-orange-600">
                    <i data-lucide="lock" class="h-4 w-4"></i>
                    Masuk ke Dashboard Admin
                </button>
            </form>
        </div>
    </div>

    <script>
        lucide.createIcons();
    </script>
</body>
</html>
