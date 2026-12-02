<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';

$loggedClient = getLoggedInClient();

$kategoriList = [];
$layananList = [];
$dbError = null;

try {
    // Ambil daftar kategori langsung dari tabel KATEGORI_LAYANAN
    $stmtKategori = $pdo->query("
        SELECT id_kategori, nama_kategori
        FROM KATEGORI_LAYANAN
        ORDER BY id_kategori ASC
    ");
    $kategoriList = $stmtKategori->fetchAll();

    // Ambil daftar layanan beserta nama kategorinya dari tabel LAYANAN & KATEGORI_LAYANAN
    $stmtLayanan = $pdo->query("
        SELECT
            l.id_layanan,
            l.id_kategori,
            l.nama_layanan,
            l.deskripsi,
            l.harga_acuan,
            k.nama_kategori
        FROM LAYANAN l
        INNER JOIN KATEGORI_LAYANAN k ON l.id_kategori = k.id_kategori
        ORDER BY l.id_kategori ASC, l.id_layanan ASC
    ");
    $layananList = $stmtLayanan->fetchAll();
} catch (PDOException $e) {
    $dbError = 'Terjadi kesalahan saat mengambil data katalog layanan dari PostgreSQL.';
}

/**
 * Format angka ke format mata uang Rupiah.
 */
function formatRupiah(float|string $nominal): string
{
    return 'Rp ' . number_format((float) $nominal, 0, ',', '.');
}

/**
 * Ringkas label tab kategori agar ringkas namun tetap sinkron dengan nama di DB.
 */
function getTabLabel(string $namaKategori): string
{
    if (stripos($namaKategori, 'Brand Strategy') !== false) {
        return 'Brand Strategy / GSM';
    }
    return $namaKategori;
}

/**
 * Styling badge kategori dan ikon Lucide berdasarkan id_kategori.
 */
function getCategoryMeta(int $idKategori): array
{
    return match ($idKategori) {
        1 => [
            'badge' => 'bg-amber-50 text-amber-800 border-amber-200/80',
            'dot'   => 'bg-amber-500',
            'icon'  => 'compass',
            'short' => 'Brand Strategy / GSM',
        ],
        2 => [
            'badge' => 'bg-indigo-50 text-indigo-800 border-indigo-200/80',
            'dot'   => 'bg-indigo-500',
            'icon'  => 'sparkles',
            'short' => 'Campaign Big Idea',
        ],
        3 => [
            'badge' => 'bg-emerald-50 text-emerald-800 border-emerald-200/80',
            'dot'   => 'bg-emerald-500',
            'icon'  => 'clapperboard',
            'short' => 'Production',
        ],
        default => [
            'badge' => 'bg-stone-100 text-stone-700 border-stone-200',
            'dot'   => 'bg-stone-500',
            'icon'  => 'layers',
            'short' => 'Layanan Kreatif',
        ],
    };
}

// Hitung jumlah layanan per kategori untuk ditampilkan pada tab filter
$countByKategori = [];
foreach ($layananList as $item) {
    $kid = (int) $item['id_kategori'];
    $countByKategori[$kid] = ($countByKategori[$kid] ?? 0) + 1;
}
$totalLayanan = count($layananList);
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mixed by Salma — Creative & Brand Strategy Studio</title>
    <meta name="description" content="Sistem reservasi layanan kreatif Mixed by Salma oleh Salma Nur Faizah: Brand Strategy / GSM, Campaign Big Idea, dan Production.">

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

    <!-- Lucide Icons CDN -->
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
        .service-card {
            transition: transform 0.28s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.28s ease, border-color 0.28s ease, opacity 0.2s ease;
        }
        .service-card:hover {
            transform: translateY(-4px);
        }
    </style>
</head>
<body class="antialiased selection:bg-studio-accent selection:text-white">

    <!-- ==================== 1. NAVBAR NAVIGASI ==================== -->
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
                    <a href="#katalog"
                       class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-semibold text-studio-ink transition hover:bg-stone-100">
                        <i data-lucide="layout-grid" class="h-4 w-4 text-studio-accent"></i>
                        Katalog
                    </a>
                    <?php if ($loggedClient === null): ?>
                    <a href="register.php"
                       class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-stone-600 transition hover:bg-stone-100 hover:text-studio-ink">
                        <i data-lucide="user-plus" class="h-4 w-4 text-stone-400"></i>
                        Registrasi Klien
                    </a>
                    <?php endif; ?>
                    <?php if ($loggedClient !== null): ?>
                        <a href="reservasi.php"
                           class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-stone-600 transition hover:bg-stone-100 hover:text-studio-ink">
                            <i data-lucide="calendar-plus" class="h-4 w-4 text-stone-400"></i>
                            Buat Reservasi
                        </a>
                        <a href="draft.php"
                           class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-stone-600 transition hover:bg-stone-100 hover:text-studio-ink">
                            <i data-lucide="scroll-text" class="h-4 w-4 text-stone-400"></i>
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
                           class="hidden sm:inline-flex items-center gap-1.5 rounded-full border border-stone-300 bg-white px-4 py-2 text-xs font-bold text-stone-600 shadow-sm transition hover:border-red-300 hover:text-red-600">
                            <i data-lucide="log-out" class="h-3.5 w-3.5"></i>
                            Keluar
                        </a>
                    <?php else: ?>
                        <a href="login.php"
                           class="hidden sm:inline-flex items-center gap-2 rounded-full border border-stone-300 bg-white px-4 py-2.5 text-xs font-bold text-studio-ink shadow-sm transition hover:border-studio-ink">
                            <i data-lucide="log-in" class="h-3.5 w-3.5 text-studio-accent"></i>
                            Masuk Klien
                        </a>
                        <a href="register.php"
                           class="hidden sm:inline-flex items-center gap-2 rounded-full bg-studio-ink px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-studio-accent">
                            <i data-lucide="user-plus" class="h-4 w-4"></i>
                            <span>Registrasi Klien</span>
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
                    <a href="#katalog" class="mobile-nav-link flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-semibold text-studio-ink hover:bg-white">
                        <i data-lucide="layout-grid" class="h-4 w-4 text-studio-accent"></i>
                        Katalog Layanan
                    </a>
                    <?php if ($loggedClient === null): ?>
                    <a href="register.php" class="mobile-nav-link flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-stone-700 hover:bg-white">
                        <i data-lucide="user-plus" class="h-4 w-4 text-stone-500"></i>
                        Registrasi Klien
                    </a>
                    <?php endif; ?>
                    <?php if ($loggedClient !== null): ?>
                        <a href="reservasi.php" class="mobile-nav-link flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-stone-700 hover:bg-white">
                            <i data-lucide="calendar-plus" class="h-4 w-4 text-stone-500"></i>
                            Buat Reservasi
                        </a>
                        <a href="draft.php" class="mobile-nav-link flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-stone-700 hover:bg-white">
                            <i data-lucide="scroll-text" class="h-4 w-4 text-stone-500"></i>
                            Draft
                        </a>
                        <a href="logout.php" class="mobile-nav-link flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-red-600 hover:bg-white">
                            <i data-lucide="log-out" class="h-4 w-4"></i>
                            Keluar (<?= htmlspecialchars($loggedClient['nama_klien'], ENT_QUOTES, 'UTF-8') ?>)
                        </a>
                    <?php else: ?>
                        <a href="login.php" class="mobile-nav-link flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-stone-700 hover:bg-white">
                            <i data-lucide="log-in" class="h-4 w-4 text-stone-500"></i>
                            Masuk Klien
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </header>

    <main>
        <!-- ==================== 2. HERO SECTION (SALMA NUR FAIZAH) ==================== -->
        <section class="relative overflow-hidden border-b border-stone-200/80 bg-grid-pattern">
            <!-- Decorative ambient lighting effects -->
            <div class="pointer-events-none absolute inset-0 bg-[radial-gradient(ellipse_at_top_right,rgba(217,93,57,0.12),transparent_60%)]"></div>
            <div class="pointer-events-none absolute -top-24 right-0 h-[28rem] w-[28rem] rounded-full bg-amber-200/45 blur-3xl"></div>
            <div class="pointer-events-none absolute top-1/2 right-1/4 h-72 w-72 -translate-y-1/2 rounded-full bg-orange-200/35 blur-3xl"></div>
            <div class="pointer-events-none absolute top-10 left-1/4 h-56 w-56 rounded-full bg-amber-100/50 blur-3xl"></div>
            <div class="pointer-events-none absolute -bottom-24 -left-10 h-80 w-80 rounded-full bg-orange-200/35 blur-3xl"></div>

            <div class="relative mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8 lg:py-24">
                <!-- Hero Copy -->
                <div class="max-w-3xl">
                    <h1 class="text-4xl font-extrabold tracking-tight text-studio-ink sm:text-5xl lg:text-[3.4rem] lg:leading-[1.1]">
                        Semua kebutuhan visual brandingmu dalam satu tempat.
                    </h1>

                    <p class="mt-6 max-w-2xl text-base leading-relaxed text-stone-600 sm:text-lg">
                        Kami memadukan riset strategi merek, konsep kampanye visual, hingga eksekusi produksi berstandar agensi untuk Small, Medium, hingga Large Enterprise.
                    </p>

                    <!-- Hero CTA Buttons -->
                    <div class="mt-8 flex flex-wrap items-center gap-4">
                        <a href="#katalog"
                           class="inline-flex items-center gap-2.5 rounded-full bg-studio-ink px-7 py-3.5 text-sm font-semibold text-white shadow-soft transition hover:bg-studio-accent">
                            <i data-lucide="sparkles" class="h-4 w-4"></i>
                            Jelajahi Katalog Layanan
                        </a>
                        <?php if ($loggedClient !== null): ?>
                            <a href="reservasi.php"
                               class="inline-flex items-center gap-2.5 rounded-full border border-stone-300 bg-white px-7 py-3.5 text-sm font-semibold text-studio-ink shadow-sm transition hover:border-studio-ink hover:bg-stone-50">
                                <i data-lucide="calendar-check" class="h-4 w-4 text-studio-accent"></i>
                                Buat Reservasi Brief
                            </a>
                        <?php else: ?>
                            <a href="register.php"
                               class="inline-flex items-center gap-2.5 rounded-full border border-stone-300 bg-white px-6 py-3.5 text-sm font-semibold text-studio-ink shadow-sm transition hover:border-studio-ink hover:bg-stone-50">
                                <i data-lucide="user-plus" class="h-4 w-4 text-studio-accent"></i>
                                Registrasi Klien
                            </a>
                            <a href="login.php"
                               class="inline-flex items-center gap-2.5 rounded-full border border-stone-300 bg-white px-6 py-3.5 text-sm font-semibold text-studio-ink shadow-sm transition hover:border-studio-ink hover:bg-stone-50">
                                <i data-lucide="log-in" class="h-4 w-4 text-studio-accent"></i>
                                Masuk Klien
                            </a>
                        <?php endif; ?>
                    </div>

                    <!-- Studio Highlights / Metrics -->
                    <div class="mt-12 grid grid-cols-3 gap-4 border-t border-stone-200/90 pt-8 sm:max-w-lg">
                        <div>
                            <div class="text-2xl font-extrabold tracking-tight text-studio-ink sm:text-3xl"><?= count($kategoriList) ?: 3 ?></div>
                            <div class="mt-1 text-xs font-medium text-stone-500 sm:text-sm">Pilar Disiplin Kreatif</div>
                        </div>
                        <div>
                            <div class="text-2xl font-extrabold tracking-tight text-studio-ink sm:text-3xl"><?= $totalLayanan ?: 11 ?>+</div>
                            <div class="mt-1 text-xs font-medium text-stone-500 sm:text-sm">Layanan Terkurasi</div>
                        </div>
                        <div>
                            <div class="text-2xl font-extrabold tracking-tight text-studio-ink sm:text-3xl">3 Skala</div>
                            <div class="mt-1 text-xs font-medium text-stone-500 sm:text-sm">Small, Medium &amp; Large</div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ==================== 3. KATALOG LAYANAN INTERAKTIF ==================== -->
        <section id="katalog" class="mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8 lg:py-24">
            <!-- Section Header -->
            <div class="flex flex-col justify-between gap-6 lg:flex-row lg:items-end">
                <div>
                    <h2 class="text-3xl font-extrabold tracking-tight text-studio-ink sm:text-4xl">
                        Katalog Layanan Studio
                    </h2>
                    <p class="mt-2 max-w-2xl text-sm leading-relaxed text-stone-600 sm:text-base">
                        Pilih layanan sesuai kebutuhan merek Anda. Harga acuan bersifat transparan dan dapat disesuaikan dengan skala proyek saat pengisian brief reservasi.
                    </p>
                </div>

                <!-- Search Filter Input -->
                <div class="relative w-full lg:w-72">
                    <i data-lucide="search" class="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-stone-400"></i>
                    <input id="serviceSearchInput"
                           type="text"
                           placeholder="Cari layanan (mis. Logo, Foto...)"
                           class="w-full rounded-full border border-stone-200 bg-white py-2.5 pl-10 pr-4 text-sm text-studio-ink placeholder-stone-400 shadow-sm outline-none transition focus:border-studio-accent focus:ring-2 focus:ring-orange-100">
                </div>
            </div>

            <!-- Interactive Category Filter Tabs -->
            <div class="mt-8 flex flex-wrap items-center gap-2.5" role="tablist" aria-label="Filter kategori layanan">
                <button type="button"
                        role="tab"
                        aria-selected="true"
                        data-filter="all"
                        class="filter-tab active inline-flex items-center gap-2 rounded-full border border-studio-ink bg-studio-ink px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition">
                    <span>All</span>
                    <span class="tab-count rounded-full bg-white/20 px-2 py-0.5 text-xs font-bold text-white"><?= $totalLayanan ?></span>
                </button>

                <?php foreach ($kategoriList as $kat): ?>
                    <?php
                        $idKat = (int) $kat['id_kategori'];
                        $tabLabel = getTabLabel($kat['nama_kategori']);
                        $countKat = $countByKategori[$idKat] ?? 0;
                    ?>
                    <button type="button"
                            role="tab"
                            aria-selected="false"
                            data-filter="<?= $idKat ?>"
                            title="<?= htmlspecialchars($kat['nama_kategori'], ENT_QUOTES, 'UTF-8') ?>"
                            class="filter-tab inline-flex items-center gap-2 rounded-full border border-stone-200 bg-white px-5 py-2.5 text-sm font-semibold text-stone-700 shadow-sm transition hover:border-stone-300 hover:bg-stone-50">
                        <span><?= htmlspecialchars($tabLabel, ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="tab-count rounded-full bg-stone-100 px-2 py-0.5 text-xs font-bold text-stone-600"><?= $countKat ?></span>
                    </button>
                <?php endforeach; ?>
            </div>

            <!-- Database Error State (jika ada) -->
            <?php if ($dbError !== null): ?>
                <div class="mt-8 flex items-start gap-3 rounded-2xl border border-red-200 bg-red-50 p-5 text-sm text-red-800">
                    <i data-lucide="alert-circle" class="mt-0.5 h-5 w-5 shrink-0 text-red-600"></i>
                    <div>
                        <p class="font-bold">Gagal Memuat Katalog</p>
                        <p class="mt-1"><?= htmlspecialchars($dbError, ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                </div>
            <?php elseif (empty($layananList)): ?>
                <div class="mt-10 rounded-3xl border border-dashed border-stone-300 bg-white p-12 text-center">
                    <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-stone-100 text-stone-500">
                        <i data-lucide="inbox" class="h-6 w-6"></i>
                    </div>
                    <h3 class="mt-4 text-base font-bold text-studio-ink">Belum Ada Layanan Tersedia</h3>
                    <p class="mt-1 text-sm text-stone-500">Data pada tabel LAYANAN masih kosong.</p>
                </div>
            <?php else: ?>

                <!-- Service Cards Grid -->
                <div id="catalogGrid" class="mt-8 grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
                    <?php foreach ($layananList as $layanan): ?>
                        <?php
                            $idLayanan   = (int) $layanan['id_layanan'];
                            $idKategori  = (int) $layanan['id_kategori'];
                            $namaLayanan = $layanan['nama_layanan'];
                            $deskripsi   = $layanan['deskripsi'];
                            $hargaAcuan  = formatRupiah($layanan['harga_acuan']);
                            $namaKatFull = $layanan['nama_kategori'];
                            $meta        = getCategoryMeta($idKategori);
                        ?>
                        <article class="service-card group flex flex-col justify-between rounded-3xl border border-stone-200/90 bg-white p-6 shadow-card hover:border-stone-300 hover:shadow-soft"
                                 data-category="<?= $idKategori ?>"
                                 data-search="<?= htmlspecialchars(strtolower($namaLayanan . ' ' . $deskripsi . ' ' . $namaKatFull), ENT_QUOTES, 'UTF-8') ?>">

                            <div>
                                <!-- Top Bar: Category Badge & Service Code -->
                                <div class="flex items-center justify-between gap-2">
                                    <span class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-semibold <?= $meta['badge'] ?>">
                                        <span class="h-1.5 w-1.5 rounded-full <?= $meta['dot'] ?>"></span>
                                        <?= htmlspecialchars($meta['short'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                    <span class="font-mono text-xs font-semibold text-stone-400">#<?= $idLayanan ?></span>
                                </div>

                                <!-- Icon + Title -->
                                <div class="mt-5 flex items-start gap-3.5">
                                    <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-studio-cream text-studio-ink transition-colors group-hover:bg-studio-ink group-hover:text-white">
                                        <i data-lucide="<?= $meta['icon'] ?>" class="h-5 w-5"></i>
                                    </div>
                                    <h3 class="text-lg font-bold leading-snug text-studio-ink">
                                        <?= htmlspecialchars($namaLayanan, ENT_QUOTES, 'UTF-8') ?>
                                    </h3>
                                </div>

                                <!-- Description -->
                                <p class="mt-3.5 text-sm leading-relaxed text-stone-600">
                                    <?= htmlspecialchars($deskripsi, ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            </div>

                            <!-- Card Footer: Pricing & Action -->
                            <div class="mt-6 border-t border-stone-100 pt-5">
                                <div class="flex items-end justify-between gap-3">
                                    <div>
                                        <span class="block text-[11px] font-semibold uppercase tracking-wider text-stone-400">Harga Acuan Mulai</span>
                                        <span class="mt-0.5 block text-xl font-extrabold tracking-tight text-studio-ink">
                                            <?= $hargaAcuan ?>
                                        </span>
                                    </div>

                                    <div class="flex items-center gap-2">
                                        <button type="button"
                                                onclick="openDetailModal(<?= htmlspecialchars(json_encode([
                                                    'id'       => $idLayanan,
                                                    'nama'     => $namaLayanan,
                                                    'kategori' => $namaKatFull,
                                                    'deskripsi'=> $deskripsi,
                                                    'harga'    => $hargaAcuan,
                                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>)"
                                                class="inline-flex h-10 w-10 items-center justify-center rounded-full border border-stone-200 text-stone-600 transition hover:border-studio-ink hover:text-studio-ink"
                                                title="Lihat detail layanan">
                                            <i data-lucide="eye" class="h-4 w-4"></i>
                                        </button>

                                        <?php if ($loggedClient !== null): ?>
                                            <a href="reservasi.php?id_layanan=<?= $idLayanan ?>"
                                               class="inline-flex items-center gap-1.5 rounded-full bg-studio-ink px-4 py-2.5 text-xs font-bold text-white transition hover:bg-studio-accent">
                                                <span>Reservasi</span>
                                                <i data-lucide="arrow-right" class="h-3.5 w-3.5"></i>
                                            </a>
                                        <?php else: ?>
                                            <a href="login.php"
                                               class="inline-flex items-center gap-1.5 rounded-full bg-studio-ink px-4 py-2.5 text-xs font-bold text-white transition hover:bg-studio-accent">
                                                <span>Masuk Klien</span>
                                                <i data-lucide="log-in" class="h-3.5 w-3.5"></i>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>

                <!-- Empty Filter State -->
                <div id="emptyFilterState" class="mt-10 hidden rounded-3xl border border-dashed border-stone-300 bg-white p-12 text-center">
                    <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-stone-100 text-stone-500">
                        <i data-lucide="search-x" class="h-6 w-6"></i>
                    </div>
                    <h3 class="mt-4 text-base font-bold text-studio-ink">Layanan Tidak Ditemukan</h3>
                    <p class="mt-1 text-sm text-stone-500">Tidak ada layanan yang cocok dengan filter kategori atau kata kunci pencarian Anda.</p>
                    <button type="button" id="resetFilterBtn"
                            class="mt-5 inline-flex items-center gap-2 rounded-full bg-studio-ink px-5 py-2.5 text-xs font-semibold text-white transition hover:bg-studio-accent">
                        <i data-lucide="rotate-ccw" class="h-3.5 w-3.5"></i>
                        Tampilkan Semua Layanan
                    </button>
                </div>

            <?php endif; ?>
        </section>

        <!-- ==================== STUDIO CLIENT SCALE & WORKFLOW ==================== -->
        <section class="border-t border-stone-200/80 bg-white/70">
            <div class="mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8">
                <div class="grid gap-8 lg:grid-cols-12 lg:items-center">
                    <div class="lg:col-span-5">
                        <span class="inline-flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-studio-accent">
                            <i data-lucide="workflow" class="h-4 w-4"></i>
                            Alur Kerja &amp; Skala Klien
                        </span>
                        <h2 class="mt-2 text-2xl font-extrabold tracking-tight text-studio-ink sm:text-3xl">
                            Dirancang untuk Setiap Skala Bisnis
                        </h2>
                        <p class="mt-3 text-sm leading-relaxed text-stone-600">
                            Daftarkan profil perusahaan Anda terlebih dahulu agar tim Mixed by Salma dapat menyesuaikan kebutuhan administrasi, legalitas, dan brief produksi.
                        </p>
                        <div class="mt-6 flex flex-wrap gap-3">
                            <a href="register.php"
                               class="inline-flex items-center gap-2 rounded-full bg-studio-ink px-5 py-2.5 text-xs font-bold text-white transition hover:bg-studio-accent">
                                <i data-lucide="user-plus" class="h-4 w-4"></i>
                                Registrasi Klien Baru
                            </a>
                            <?php if ($loggedClient !== null): ?>
                                <a href="reservasi.php"
                                   class="inline-flex items-center gap-2 rounded-full border border-stone-300 bg-white px-5 py-2.5 text-xs font-bold text-studio-ink transition hover:border-studio-ink">
                                    <i data-lucide="calendar-plus" class="h-4 w-4 text-stone-500"></i>
                                    Buat Reservasi Proyek
                                </a>
                            <?php else: ?>
                                <a href="login.php"
                                   class="inline-flex items-center gap-2 rounded-full border border-stone-300 bg-white px-5 py-2.5 text-xs font-bold text-studio-ink transition hover:border-studio-ink">
                                    <i data-lucide="log-in" class="h-4 w-4 text-stone-500"></i>
                                    Masuk Klien
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-3 lg:col-span-7">
                        <div class="rounded-2xl border border-stone-200/80 bg-white p-5 shadow-sm">
                            <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-amber-50 text-amber-700">
                                <i data-lucide="store" class="h-5 w-5"></i>
                            </div>
                            <h3 class="mt-4 text-sm font-bold text-studio-ink">Small Enterprise</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-stone-500">
                                UMKM &amp; brand bertumbuh dengan pendataan jumlah karyawan serta paket identitas esensial.
                            </p>
                        </div>

                        <div class="rounded-2xl border border-stone-200/80 bg-white p-5 shadow-sm">
                            <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-indigo-50 text-indigo-700">
                                <i data-lucide="building-2" class="h-5 w-5"></i>
                            </div>
                            <h3 class="mt-4 text-sm font-bold text-studio-ink">Medium Enterprise</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-stone-500">
                                Perusahaan menengah dengan kelengkapan NPWP resmi untuk kebutuhan rebranding &amp; kampanye.
                            </p>
                        </div>

                        <div class="rounded-2xl border border-stone-200/80 bg-white p-5 shadow-sm">
                            <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-50 text-emerald-700">
                                <i data-lucide="landmark" class="h-5 w-5"></i>
                            </div>
                            <h3 class="mt-4 text-sm font-bold text-studio-ink">Large Enterprise</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-stone-500">
                                Korporasi &amp; holding company lengkap dengan koordinasi kontak legal serta kontrak produksi.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </section>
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
                    <a href="#katalog" class="text-white font-semibold">Katalog</a>
                    <?php if ($loggedClient !== null): ?>
                        <a href="reservasi.php" class="hover:text-white transition">Buat Reservasi</a>
                        <a href="draft.php" class="hover:text-white transition">Draft</a>
                        <a href="logout.php" class="hover:text-white transition">Keluar</a>
                    <?php else: ?>
                        <a href="register.php" class="hover:text-white transition">Registrasi Klien</a>
                        <a href="login.php" class="hover:text-white transition">Masuk Klien</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </footer>

    <!-- ==================== SERVICE DETAIL MODAL ==================== -->
    <div id="detailModal" class="fixed inset-0 z-50 hidden items-center justify-center bg-stone-950/50 p-4 backdrop-blur-sm">
        <div class="relative w-full max-w-lg rounded-3xl border border-stone-200 bg-white p-6 shadow-2xl sm:p-8">
            <button type="button" onclick="closeDetailModal()" aria-label="Tutup modal"
                    class="absolute right-5 top-5 flex h-9 w-9 items-center justify-center rounded-full bg-stone-100 text-stone-600 transition hover:bg-stone-200 hover:text-studio-ink">
                <i data-lucide="x" class="h-4 w-4"></i>
            </button>

            <span id="modalKategori" class="inline-flex items-center rounded-full bg-stone-100 px-3 py-1 text-xs font-semibold text-stone-700"></span>
            <h3 id="modalNama" class="mt-4 text-2xl font-extrabold tracking-tight text-studio-ink"></h3>
            <p id="modalDeskripsi" class="mt-3 text-sm leading-relaxed text-stone-600"></p>

            <div class="mt-6 rounded-2xl border border-stone-100 bg-studio-cream p-4 flex items-center justify-between">
                <div>
                    <span class="block text-xs font-semibold text-stone-500">Harga Acuan Studio</span>
                    <span id="modalHarga" class="text-xl font-extrabold text-studio-ink"></span>
                </div>
                <span id="modalIdBadge" class="font-mono text-xs font-semibold text-stone-400"></span>
            </div>

            <div class="mt-6 flex flex-wrap items-center justify-end gap-3">
                <button type="button" onclick="closeDetailModal()"
                        class="rounded-full border border-stone-200 px-5 py-2.5 text-xs font-semibold text-stone-600 transition hover:bg-stone-50">
                    Tutup
                </button>
                <?php if ($loggedClient !== null): ?>
                    <a id="modalReservasiLink" href="reservasi.php"
                       class="inline-flex items-center gap-2 rounded-full bg-studio-ink px-6 py-2.5 text-xs font-bold text-white transition hover:bg-studio-accent">
                        <span>Reservasi Layanan Ini</span>
                        <i data-lucide="arrow-right" class="h-4 w-4"></i>
                    </a>
                <?php else: ?>
                    <a href="register.php"
                       class="inline-flex items-center gap-2 rounded-full border border-stone-300 bg-white px-5 py-2.5 text-xs font-bold text-studio-ink transition hover:border-studio-ink">
                        <i data-lucide="user-plus" class="h-3.5 w-3.5 text-studio-accent"></i>
                        <span>Registrasi Klien</span>
                    </a>
                    <a href="login.php"
                       class="inline-flex items-center gap-2 rounded-full bg-studio-ink px-6 py-2.5 text-xs font-bold text-white transition hover:bg-studio-accent">
                        <i data-lucide="log-in" class="h-3.5 w-3.5"></i>
                        <span>Masuk Klien</span>
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ==================== INTERACTIVE SCRIPTS ==================== -->
    <script>
        // Inisialisasi Lucide Icons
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

            document.querySelectorAll('.mobile-nav-link').forEach((link) => {
                link.addEventListener('click', () => {
                    mobileMenu.classList.add('hidden');
                    mobileMenuBtn.setAttribute('aria-expanded', 'false');
                    iconMenuOpen.classList.remove('hidden');
                    iconMenuClose.classList.add('hidden');
                });
            });
        }

        // Katalog Interactive Filter (Kategori + Pencarian)
        const filterTabs = document.querySelectorAll('.filter-tab');
        const serviceCards = document.querySelectorAll('.service-card');
        const searchInput = document.getElementById('serviceSearchInput');
        const emptyFilterState = document.getElementById('emptyFilterState');
        const resetFilterBtn = document.getElementById('resetFilterBtn');

        let activeCategory = 'all';
        let searchQuery = '';

        function updateActiveTabStyles(selectedTab) {
            filterTabs.forEach((tab) => {
                const isActive = tab === selectedTab;
                const badge = tab.querySelector('.tab-count');

                tab.setAttribute('aria-selected', String(isActive));

                if (isActive) {
                    tab.classList.remove('border-stone-200', 'bg-white', 'text-stone-700', 'hover:border-stone-300', 'hover:bg-stone-50');
                    tab.classList.add('active', 'border-studio-ink', 'bg-studio-ink', 'text-white');
                    if (badge) {
                        badge.classList.remove('bg-stone-100', 'text-stone-600');
                        badge.classList.add('bg-white/20', 'text-white');
                    }
                } else {
                    tab.classList.remove('active', 'border-studio-ink', 'bg-studio-ink', 'text-white');
                    tab.classList.add('border-stone-200', 'bg-white', 'text-stone-700', 'hover:border-stone-300', 'hover:bg-stone-50');
                    if (badge) {
                        badge.classList.remove('bg-white/20', 'text-white');
                        badge.classList.add('bg-stone-100', 'text-stone-600');
                    }
                }
            });
        }

        function applyCatalogFilter() {
            let visibleCount = 0;

            serviceCards.forEach((card) => {
                const cardCategory = card.getAttribute('data-category');
                const cardSearch = card.getAttribute('data-search') || '';

                const matchesCategory = activeCategory === 'all' || cardCategory === activeCategory;
                const matchesSearch = searchQuery === '' || cardSearch.includes(searchQuery);

                if (matchesCategory && matchesSearch) {
                    card.classList.remove('hidden');
                    visibleCount++;
                } else {
                    card.classList.add('hidden');
                }
            });

            if (emptyFilterState) {
                emptyFilterState.classList.toggle('hidden', visibleCount > 0);
            }
        }

        filterTabs.forEach((tab) => {
            tab.addEventListener('click', () => {
                activeCategory = tab.getAttribute('data-filter') || 'all';
                updateActiveTabStyles(tab);
                applyCatalogFilter();
            });
        });

        if (searchInput) {
            searchInput.addEventListener('input', (e) => {
                searchQuery = e.target.value.trim().toLowerCase();
                applyCatalogFilter();
            });
        }

        if (resetFilterBtn) {
            resetFilterBtn.addEventListener('click', () => {
                activeCategory = 'all';
                searchQuery = '';
                if (searchInput) searchInput.value = '';
                const allTab = document.querySelector('.filter-tab[data-filter="all"]');
                if (allTab) updateActiveTabStyles(allTab);
                applyCatalogFilter();
            });
        }

        // Modal Detail Layanan
        const detailModal = document.getElementById('detailModal');
        const modalKategori = document.getElementById('modalKategori');
        const modalNama = document.getElementById('modalNama');
        const modalDeskripsi = document.getElementById('modalDeskripsi');
        const modalHarga = document.getElementById('modalHarga');
        const modalIdBadge = document.getElementById('modalIdBadge');
        const modalReservasiLink = document.getElementById('modalReservasiLink');

        function openDetailModal(data) {
            modalKategori.textContent = data.kategori;
            modalNama.textContent = data.nama;
            modalDeskripsi.textContent = data.deskripsi;
            modalHarga.textContent = data.harga;
            modalIdBadge.textContent = '#' + data.id;
            if (modalReservasiLink) {
                modalReservasiLink.href = 'reservasi.php?id_layanan=' + encodeURIComponent(data.id);
            }

            detailModal.classList.remove('hidden');
            detailModal.classList.add('flex');
            document.body.classList.add('overflow-hidden');
        }

        function closeDetailModal() {
            detailModal.classList.add('hidden');
            detailModal.classList.remove('flex');
            document.body.classList.remove('overflow-hidden');
        }

        if (detailModal) {
            detailModal.addEventListener('click', (e) => {
                if (e.target === detailModal) {
                    closeDetailModal();
                }
            });
        }

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && detailModal && !detailModal.classList.contains('hidden')) {
                closeDetailModal();
            }
        });
    </script>
</body>
</html>
