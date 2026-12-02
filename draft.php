<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

/**
 * Ambil header & ringkasan keuangan seluruh reservasi milik klien.
 */
function fetchClientReservationHeaders(PDO $pdo, int $klienId): array
{
    $stmtList = $pdo->prepare("
        SELECT
            r.id_reservasi,
            r.tanggal_reservasi,
            r.status_saat_ini,
            COALESCE(dr.jumlah_layanan, 0)         AS jumlah_layanan,
            COALESCE(dr.total_tagihan, 0)          AS total_tagihan,
            COALESCE(np.jumlah_dibayar_per_res, 0) AS total_dibayar
        FROM RESERVASI r
        LEFT JOIN (
            SELECT
                id_reservasi,
                COUNT(no_item)                   AS jumlah_layanan,
                COALESCE(SUM(harga_sepakat), 0)  AS total_tagihan
            FROM DETAIL_RESERVASI
            GROUP BY id_reservasi
        ) dr ON r.id_reservasi = dr.id_reservasi
        LEFT JOIN (
            SELECT
                id_reservasi,
                COALESCE(SUM(jumlah_dibayar), 0) AS jumlah_dibayar_per_res
            FROM NOTA_PEMBAYARAN
            GROUP BY id_reservasi
        ) np ON r.id_reservasi = np.id_reservasi
        WHERE r.id_klien = :id_klien
        ORDER BY r.tanggal_reservasi DESC
    ");
    $stmtList->execute([':id_klien' => $klienId]);
    return $stmtList->fetchAll();
}

/**
 * Buat signature ringkas untuk mendeteksi perubahan (hapus/update) pada daftar reservasi klien.
 */
function computeDraftSyncSignature(array $headers): string
{
    $normalized = array_map(static function (array $row): array {
        return [
            'id'     => (int) $row['id_reservasi'],
            'status' => (string) $row['status_saat_ini'],
            'items'  => (int) $row['jumlah_layanan'],
            'bill'   => number_format((float) $row['total_tagihan'], 2, '.', ''),
            'paid'   => number_format((float) $row['total_dibayar'], 2, '.', ''),
        ];
    }, $headers);

    return hash('sha256', (string) json_encode($normalized));
}

// Endpoint ringan untuk sinkronisasi otomatis tampilan Draft klien dengan perubahan di Admin
if (isset($_GET['sync']) && $_GET['sync'] === '1') {
    header('Content-Type: application/json; charset=UTF-8');

    if (!isClientLoggedIn()) {
        http_response_code(401);
        echo json_encode(['authenticated' => false]);
        exit;
    }

    $syncClient = getLoggedInClient();
    try {
        $headers = fetchClientReservationHeaders($pdo, (int) $syncClient['id_klien']);
        echo json_encode([
            'authenticated' => true,
            'signature'     => computeDraftSyncSignature($headers),
        ]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['authenticated' => true, 'error' => 'sync_failed']);
    }
    exit;
}

// Wajib login sebagai klien
$loggedSessionClient = requireClientAuth('draft.php');
$loggedKlienId       = (int) $loggedSessionClient['id_klien'];

// ─── Helper functions ────────────────────────────────────────────────────────

function formatRupiah(float|string $nominal): string
{
    return 'Rp ' . number_format((float) $nominal, 0, ',', '.');
}

function formatTanggal(string $datetime): string
{
    $ts = strtotime($datetime);
    return $ts ? date('d M Y, H:i', $ts) : $datetime;
}

function getStatusBadgeMeta(string $status): array
{
    return match ($status) {
        'Draft'       => ['class' => 'bg-stone-100 text-stone-700 border-stone-200',      'dot' => 'bg-stone-400'],
        'Pending'     => ['class' => 'bg-amber-50 text-amber-800 border-amber-200/90',    'dot' => 'bg-amber-500'],
        'Approved'    => ['class' => 'bg-sky-50 text-sky-800 border-sky-200/90',          'dot' => 'bg-sky-500'],
        'In Progress' => ['class' => 'bg-indigo-50 text-indigo-800 border-indigo-200/90', 'dot' => 'bg-indigo-500'],
        'Completed'   => ['class' => 'bg-emerald-50 text-emerald-800 border-emerald-200/90', 'dot' => 'bg-emerald-500'],
        'Cancelled'   => ['class' => 'bg-rose-50 text-rose-800 border-rose-200/90',       'dot' => 'bg-rose-500'],
        default       => ['class' => 'bg-stone-100 text-stone-700 border-stone-200',      'dot' => 'bg-stone-500'],
    };
}

// ─── Ambil semua reservasi milik klien yang login ────────────────────────────

$reservasiList = [];
$syncSignature = '';
$dbError       = null;

try {
    // Header tiap reservasi + agregat keuangan (agregasi terpisah agar total_dibayar tidak terkalikan jumlah item)
    $rawList = fetchClientReservationHeaders($pdo, $loggedKlienId);
    $syncSignature = computeDraftSyncSignature($rawList);

    // Ambil layanan per reservasi (untuk pratinjau chip)
    if (!empty($rawList)) {
        $ids          = array_column($rawList, 'id_reservasi');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $stmtItems = $pdo->prepare("
            SELECT
                dr.id_reservasi,
                l.nama_layanan,
                kl.nama_kategori,
                kl.id_kategori
            FROM DETAIL_RESERVASI dr
            INNER JOIN LAYANAN l ON dr.id_layanan = l.id_layanan
            INNER JOIN KATEGORI_LAYANAN kl ON l.id_kategori = kl.id_kategori
            WHERE dr.id_reservasi IN ($placeholders)
            ORDER BY dr.id_reservasi, dr.no_item
        ");
        $stmtItems->execute($ids);
        $rawItems = $stmtItems->fetchAll();

        // Kelompokkan item berdasarkan id_reservasi
        $itemsByRes = [];
        foreach ($rawItems as $item) {
            $itemsByRes[(int) $item['id_reservasi']][] = $item;
        }

        // Susun struktur final
        foreach ($rawList as $row) {
            $rid  = (int) $row['id_reservasi'];
            $sisa = max(0.0, round((float) $row['total_tagihan'] - (float) $row['total_dibayar'], 2));
            $reservasiList[] = [
                'id_reservasi'    => $rid,
                'tanggal'         => $row['tanggal_reservasi'],
                'status'          => $row['status_saat_ini'],
                'jumlah_layanan'  => (int) $row['jumlah_layanan'],
                'total_tagihan'   => (float) $row['total_tagihan'],
                'total_dibayar'   => (float) $row['total_dibayar'],
                'sisa_tagihan'    => $sisa,
                'items'           => $itemsByRes[$rid] ?? [],
            ];
        }
    }
} catch (PDOException $e) {
    $dbError = 'Gagal memuat riwayat reservasi dari PostgreSQL: ' . $e->getMessage();
}

// ─── Hitung ringkasan statistik ───────────────────────────────────────────────

$totalReservasi  = count($reservasiList);
$totalAktif      = 0;
$totalSelesai    = 0;
$totalDibatalkan = 0;

foreach ($reservasiList as $r) {
    if (in_array($r['status'], ['Pending', 'Approved', 'In Progress'], true)) {
        $totalAktif++;
    } elseif ($r['status'] === 'Completed') {
        $totalSelesai++;
    } elseif ($r['status'] === 'Cancelled') {
        $totalDibatalkan++;
    }
}

// ─── Kategori-warna helper ────────────────────────────────────────────────────

function getCategoryChipClass(int $idKategori): string
{
    return match ($idKategori) {
        1 => 'bg-amber-50 text-amber-800 border-amber-200/80',
        2 => 'bg-indigo-50 text-indigo-800 border-indigo-200/80',
        3 => 'bg-emerald-50 text-emerald-800 border-emerald-200/80',
        default => 'bg-stone-100 text-stone-600 border-stone-200',
    };
}
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Riwayat Reservasi — Mixed by Salma</title>

    <!-- Google Fonts: Plus Jakarta Sans -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:ital,wght@0,400;0,500;0,600;0,700;0,800;1,400&display=swap" rel="stylesheet">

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
                            cream:      '#FAF8F5',
                            sand:       '#F2EDE4',
                            ink:        '#141413',
                            muted:      '#57534E',
                            accent:     '#D95D39',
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
        /* Animasi muncul kartu */
        @keyframes fadeInUp {
            from { opacity: 0; transform: translateY(16px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        .animate-fade-in-up {
            animation: fadeInUp 0.4s ease both;
        }
        .card-delay-1 { animation-delay: 0.05s; }
        .card-delay-2 { animation-delay: 0.10s; }
        .card-delay-3 { animation-delay: 0.15s; }
        .card-delay-4 { animation-delay: 0.20s; }
        .card-delay-5 { animation-delay: 0.25s; }

        /* Progress bar pembayaran */
        .payment-bar-fill {
            transition: width 0.8s cubic-bezier(0.4, 0, 0.2, 1);
        }
    </style>
</head>
<body class="antialiased selection:bg-studio-accent selection:text-white">

    <!-- ==================== NAVBAR ==================== -->
    <header class="sticky top-0 z-50 border-b border-stone-200/80 bg-[#FAF8F5]/85 backdrop-blur-md">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="flex h-20 items-center justify-between gap-4">

                <!-- Logo -->
                <a href="index.php" class="group flex items-center gap-3">
                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-studio-ink text-white shadow-sm transition-transform duration-300 group-hover:rotate-6">
                        <span class="text-sm font-extrabold tracking-tighter">MS</span>
                    </div>
                    <div>
                        <span class="block text-base font-extrabold tracking-tight text-studio-ink">Mixed by Salma</span>
                        <span class="block text-[11px] font-medium uppercase tracking-widest text-stone-500">Creative Studio</span>
                    </div>
                </a>

                <!-- Nav desktop -->
                <nav class="hidden md:flex items-center gap-1 rounded-full border border-stone-200/90 bg-white/80 p-1.5 shadow-sm">
                    <a href="index.php#katalog"
                       class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-stone-600 transition hover:bg-stone-100 hover:text-studio-ink">
                        <i data-lucide="layout-grid" class="h-4 w-4 text-stone-400"></i>
                        Katalog
                    </a>
                    <a href="reservasi.php"
                       class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-stone-600 transition hover:bg-stone-100 hover:text-studio-ink">
                        <i data-lucide="calendar-plus" class="h-4 w-4 text-stone-400"></i>
                        Buat Reservasi
                    </a>
                    <a href="draft.php"
                       class="inline-flex items-center gap-2 rounded-full bg-stone-100 px-4 py-2 text-sm font-semibold text-studio-ink transition">
                        <i data-lucide="scroll-text" class="h-4 w-4 text-studio-accent"></i>
                        Draft
                    </a>
                </nav>

                <!-- Right: Klien info + logout + mobile toggle -->
                <div class="flex items-center gap-2.5">
                    <span class="hidden lg:inline-flex items-center gap-2 rounded-full border border-stone-200 bg-white px-3.5 py-2 text-xs font-bold text-studio-ink shadow-sm">
                        <span class="h-2 w-2 rounded-full bg-emerald-500"></span>
                        <?= htmlspecialchars($loggedSessionClient['nama_klien'], ENT_QUOTES, 'UTF-8') ?>
                    </span>

                    <a href="logout.php"
                       class="hidden sm:inline-flex items-center gap-1.5 rounded-full border border-stone-300 bg-white px-4 py-2 text-xs font-bold text-stone-600 shadow-sm transition hover:border-red-300 hover:text-red-600">
                        <i data-lucide="log-out" class="h-3.5 w-3.5"></i>
                        Keluar
                    </a>

                    <button id="mobileMenuBtn"
                            type="button"
                            aria-label="Buka menu navigasi"
                            aria-expanded="false"
                            class="inline-flex items-center justify-center rounded-xl border border-stone-200 bg-white p-2.5 text-studio-ink transition hover:bg-stone-100 md:hidden">
                        <i data-lucide="menu" id="iconMenuOpen" class="h-5 w-5"></i>
                        <i data-lucide="x"    id="iconMenuClose" class="hidden h-5 w-5"></i>
                    </button>
                </div>
            </div>

            <!-- Mobile menu -->
            <div id="mobileMenu" class="hidden border-t border-stone-200/80 py-4 md:hidden">
                <div class="mb-3 rounded-2xl bg-stone-50 px-4 py-3 text-xs">
                    <span class="font-bold text-studio-ink"><?= htmlspecialchars($loggedSessionClient['nama_klien'], ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="ml-2 text-stone-500"><?= htmlspecialchars($loggedSessionClient['skala_bisnis'] ?? '', ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div class="flex flex-col space-y-1">
                    <a href="index.php#katalog" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-stone-700 hover:bg-white">
                        <i data-lucide="layout-grid" class="h-4 w-4 text-stone-500"></i>
                        Katalog Layanan
                    </a>
                    <a href="reservasi.php" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-stone-700 hover:bg-white">
                        <i data-lucide="calendar-plus" class="h-4 w-4 text-stone-500"></i>
                        Buat Reservasi
                    </a>
                    <a href="draft.php" class="flex items-center gap-3 rounded-xl bg-white px-4 py-3 text-sm font-semibold text-studio-ink">
                        <i data-lucide="scroll-text" class="h-4 w-4 text-studio-accent"></i>
                        Draft
                    </a>
                    <a href="logout.php" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-red-600 hover:bg-white">
                        <i data-lucide="log-out" class="h-4 w-4"></i>
                        Keluar (<?= htmlspecialchars($loggedSessionClient['nama_klien'], ENT_QUOTES, 'UTF-8') ?>)
                    </a>
                </div>
            </div>
        </div>
    </header>

    <!-- ==================== HERO / PAGE HEADER ==================== -->
    <section class="border-b border-stone-200/80 bg-grid-pattern">
        <div class="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
            <div class="flex flex-col gap-6 md:flex-row md:items-end md:justify-between">
                <div>
                    <h1 class="text-3xl font-extrabold tracking-tight text-studio-ink sm:text-4xl">
                        Riwayat Reservasi
                    </h1>
                    <p class="mt-2 text-sm text-stone-500">
                        Semua reservasi yang pernah Anda ajukan dan/atau sedang berjalan tercatat di sini.
                    </p>
                </div>

                <!-- Stat chips -->
                <div class="flex flex-wrap gap-3">
                    <div class="flex items-center gap-2 rounded-2xl border border-stone-200 bg-white px-4 py-2.5 shadow-sm text-xs">
                        <span class="h-2.5 w-2.5 rounded-full bg-stone-400"></span>
                        <span class="font-semibold text-stone-600">Total</span>
                        <span class="font-extrabold text-studio-ink"><?= $totalReservasi ?></span>
                    </div>
                    <?php if ($totalAktif > 0): ?>
                    <div class="flex items-center gap-2 rounded-2xl border border-indigo-200/90 bg-indigo-50 px-4 py-2.5 shadow-sm text-xs">
                        <span class="h-2.5 w-2.5 rounded-full bg-indigo-500"></span>
                        <span class="font-semibold text-indigo-700">Aktif</span>
                        <span class="font-extrabold text-indigo-900"><?= $totalAktif ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if ($totalSelesai > 0): ?>
                    <div class="flex items-center gap-2 rounded-2xl border border-emerald-200/90 bg-emerald-50 px-4 py-2.5 shadow-sm text-xs">
                        <span class="h-2.5 w-2.5 rounded-full bg-emerald-500"></span>
                        <span class="font-semibold text-emerald-700">Selesai</span>
                        <span class="font-extrabold text-emerald-900"><?= $totalSelesai ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if ($totalDibatalkan > 0): ?>
                    <div class="flex items-center gap-2 rounded-2xl border border-rose-200/90 bg-rose-50 px-4 py-2.5 shadow-sm text-xs">
                        <span class="h-2.5 w-2.5 rounded-full bg-rose-500"></span>
                        <span class="font-semibold text-rose-700">Dibatalkan</span>
                        <span class="font-extrabold text-rose-900"><?= $totalDibatalkan ?></span>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <!-- ==================== MAIN CONTENT ==================== -->
    <main class="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8 lg:py-14">

        <?php if ($dbError !== null): ?>
            <!-- DB Error -->
            <div class="mb-8 flex items-start gap-3 rounded-3xl border border-red-200 bg-red-50 p-5 text-sm text-red-900 shadow-sm">
                <i data-lucide="alert-circle" class="mt-0.5 h-5 w-5 shrink-0 text-red-600"></i>
                <div>
                    <p class="font-extrabold">Gagal Memuat Data</p>
                    <p class="mt-0.5 text-xs"><?= htmlspecialchars($dbError, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
        <?php endif; ?>

        <?php if (empty($reservasiList)): ?>
            <!-- ───── EMPTY STATE ───── -->
            <div class="flex flex-col items-center justify-center py-24 text-center">
                <div class="flex h-20 w-20 items-center justify-center rounded-[2rem] bg-stone-100 text-stone-400">
                    <i data-lucide="scroll-text" class="h-10 w-10"></i>
                </div>
                <h2 class="mt-6 text-xl font-extrabold text-studio-ink">Belum Ada Reservasi</h2>
                <p class="mt-2 max-w-xs text-sm text-stone-500">
                    Anda belum pernah mengajukan reservasi. Mulai dari katalog layanan kami.
                </p>
                <a href="reservasi.php"
                   class="mt-7 inline-flex items-center gap-2 rounded-full bg-studio-ink px-7 py-3.5 text-sm font-extrabold text-white shadow-soft transition hover:bg-studio-accent">
                    <i data-lucide="calendar-plus" class="h-4 w-4"></i>
                    Buat Reservasi Pertama
                </a>
            </div>

        <?php else: ?>
            <!-- ───── DAFTAR RESERVASI ───── -->
            <div class="space-y-5">
                <?php foreach ($reservasiList as $idx => $rsv):
                    $badge       = getStatusBadgeMeta($rsv['status']);
                    $rsvCode     = '#RSV-' . str_pad((string) $rsv['id_reservasi'], 2, '0', STR_PAD_LEFT);
                    $pct         = $rsv['total_tagihan'] > 0
                                    ? min(100, round(($rsv['total_dibayar'] / $rsv['total_tagihan']) * 100))
                                    : 0;
                    $isActive    = in_array($rsv['status'], ['Pending', 'Approved', 'In Progress'], true);
                    $delayClass  = 'card-delay-' . min($idx + 1, 5);
                ?>
                <article class="animate-fade-in-up <?= $delayClass ?> group overflow-hidden rounded-[2rem] border <?= $isActive ? 'border-indigo-200/70 bg-white shadow-soft' : 'border-stone-200/80 bg-white shadow-card' ?> transition hover:shadow-soft">

                    <!-- ── Top bar: kode & status ── -->
                    <div class="flex items-center justify-between gap-4 border-b border-stone-100 px-6 py-4 sm:px-8">
                        <div class="flex flex-wrap items-center gap-3">
                            <span class="font-mono text-sm font-extrabold text-studio-accent"><?= $rsvCode ?></span>

                            <!-- Status badge -->
                            <span class="inline-flex items-center gap-1.5 rounded-full border px-3 py-0.5 text-[11px] font-bold <?= $badge['class'] ?>">
                                <?php if ($isActive): ?>
                                    <span class="relative flex h-2 w-2">
                                        <span class="absolute inline-flex h-full w-full animate-ping rounded-full <?= $badge['dot'] ?> opacity-60"></span>
                                        <span class="relative inline-flex h-2 w-2 rounded-full <?= $badge['dot'] ?>"></span>
                                    </span>
                                <?php else: ?>
                                    <span class="h-2 w-2 rounded-full <?= $badge['dot'] ?>"></span>
                                <?php endif; ?>
                                <?= htmlspecialchars($rsv['status'], ENT_QUOTES, 'UTF-8') ?>
                            </span>

                            <?php if ($isActive): ?>
                                <span class="hidden sm:inline-block rounded-full bg-indigo-50 px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wide text-indigo-600">Sedang Berjalan</span>
                            <?php endif; ?>
                        </div>

                        <time class="shrink-0 text-xs font-medium text-stone-400">
                            <?= formatTanggal($rsv['tanggal']) ?>
                        </time>
                    </div>

                    <!-- ── Body ── -->
                    <div class="px-6 py-5 sm:px-8">
                        <div class="flex flex-col gap-6 lg:flex-row lg:items-start lg:justify-between">

                            <!-- Layanan chips -->
                            <div class="flex-1">
                                <span class="mb-2.5 block text-[10px] font-bold uppercase tracking-widest text-stone-400">
                                    Layanan Dipesan (<?= $rsv['jumlah_layanan'] ?> item)
                                </span>
                                <?php if (!empty($rsv['items'])): ?>
                                    <div class="flex flex-wrap gap-2">
                                        <?php foreach ($rsv['items'] as $item):
                                            $chipClass = getCategoryChipClass((int) $item['id_kategori']);
                                        ?>
                                            <span class="inline-flex items-center rounded-full border px-3 py-1 text-[11px] font-semibold <?= $chipClass ?>">
                                                <?= htmlspecialchars($item['nama_layanan'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <span class="text-xs italic text-stone-400">Tidak ada detail layanan tercatat.</span>
                                <?php endif; ?>
                            </div>

                            <!-- Keuangan & progress -->
                            <div class="lg:min-w-[220px] lg:max-w-[260px] w-full">
                                <div class="rounded-2xl border border-stone-100 bg-studio-cream/60 p-4 space-y-3 text-xs">

                                    <div class="flex items-center justify-between">
                                        <span class="font-semibold text-stone-500">Total Tagihan</span>
                                        <span class="font-extrabold text-studio-ink"><?= formatRupiah($rsv['total_tagihan']) ?></span>
                                    </div>

                                    <div class="flex items-center justify-between">
                                        <span class="font-semibold text-stone-500">Dibayar</span>
                                        <span class="font-extrabold text-emerald-700"><?= formatRupiah($rsv['total_dibayar']) ?></span>
                                    </div>

                                    <!-- Progress bar -->
                                    <?php if ($rsv['total_tagihan'] > 0): ?>
                                    <div>
                                        <div class="flex items-center justify-between mb-1">
                                            <span class="text-[10px] text-stone-400 font-semibold">Progress Bayar</span>
                                            <span class="text-[10px] font-extrabold <?= $pct >= 100 ? 'text-emerald-700' : 'text-amber-700' ?>"><?= $pct ?>%</span>
                                        </div>
                                        <div class="h-1.5 w-full rounded-full bg-stone-200 overflow-hidden">
                                            <div class="payment-bar-fill h-full rounded-full <?= $pct >= 100 ? 'bg-emerald-500' : 'bg-amber-400' ?>"
                                                 style="width: <?= $pct ?>%"></div>
                                        </div>
                                    </div>
                                    <?php endif; ?>

                                    <div class="flex items-center justify-between border-t border-stone-200/70 pt-2">
                                        <span class="font-bold <?= $rsv['sisa_tagihan'] <= 0 ? 'text-emerald-700' : 'text-stone-600' ?>">
                                            <?= $rsv['sisa_tagihan'] <= 0 ? 'Lunas ✓' : 'Sisa Tagihan' ?>
                                        </span>
                                        <?php if ($rsv['sisa_tagihan'] > 0): ?>
                                            <span class="font-extrabold text-studio-accent"><?= formatRupiah($rsv['sisa_tagihan']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- ── Action buttons ── -->
                        <div class="mt-5 flex flex-wrap items-center gap-2.5">

                            <!-- Bayar: hanya untuk status yang memerlukan pembayaran dan belum lunas -->
                            <?php if (in_array($rsv['status'], ['Approved', 'In Progress'], true) && $rsv['sisa_tagihan'] > 0): ?>
                                <a href="pembayaran.php?id=<?= $rsv['id_reservasi'] ?>"
                                   class="inline-flex items-center gap-2 rounded-full bg-studio-accent px-5 py-2.5 text-xs font-extrabold text-white shadow-sm transition hover:bg-studio-accentDark">
                                    <i data-lucide="credit-card" class="h-3.5 w-3.5"></i>
                                    Upload Bukti Bayar
                                </a>
                            <?php endif; ?>

                            <!-- Label status bayar jika sudah lunas -->
                            <?php if ($rsv['sisa_tagihan'] <= 0 && $rsv['total_tagihan'] > 0): ?>
                                <span class="inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-4 py-2 text-xs font-bold text-emerald-700">
                                    <i data-lucide="check-circle-2" class="h-3.5 w-3.5"></i>
                                    Pembayaran Lunas
                                </span>
                            <?php endif; ?>

                            <!-- Lihat detail pembayaran (selalu tampil jika ada tagihan) -->
                            <?php if ($rsv['total_tagihan'] > 0): ?>
                                <a href="pembayaran.php?id=<?= $rsv['id_reservasi'] ?>"
                                   class="inline-flex items-center gap-2 rounded-full border border-stone-200 bg-white px-5 py-2.5 text-xs font-bold text-studio-ink shadow-sm transition hover:border-studio-ink">
                                    <i data-lucide="receipt" class="h-3.5 w-3.5 text-stone-400"></i>
                                    Riwayat Pembayaran
                                </a>
                            <?php endif; ?>

                            <!-- Spacer -->
                            <span class="flex-1"></span>

                            <!-- Buat reservasi baru -->
                            <a href="reservasi.php"
                               class="inline-flex items-center gap-1.5 text-xs font-semibold text-stone-500 transition hover:text-studio-accent">
                                <i data-lucide="plus-circle" class="h-3.5 w-3.5"></i>
                                Reservasi Baru
                            </a>
                        </div>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>

            <!-- CTA bawah -->
            <div class="mt-10 flex flex-col items-center gap-4 rounded-[2rem] border border-dashed border-stone-300 bg-white/60 px-6 py-10 text-center">
                <div class="flex h-12 w-12 items-center justify-center rounded-2xl bg-studio-sand text-studio-accentDark">
                    <i data-lucide="calendar-plus" class="h-6 w-6"></i>
                </div>
                <div>
                    <h3 class="text-base font-extrabold text-studio-ink">Butuh layanan lain?</h3>
                    <p class="mt-1 text-sm text-stone-500">Jelajahi katalog dan ajukan reservasi baru kapan saja.</p>
                </div>
                <a href="reservasi.php"
                   class="inline-flex items-center gap-2 rounded-full bg-studio-ink px-7 py-3 text-sm font-extrabold text-white shadow-soft transition hover:bg-studio-accent">
                    <i data-lucide="plus" class="h-4 w-4"></i>
                    Buat Reservasi Baru
                </a>
            </div>

        <?php endif; ?>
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
                    <a href="reservasi.php"     class="hover:text-white transition">Buat Reservasi</a>
                    <a href="draft.php"         class="text-white font-semibold">Draft</a>
                    <a href="logout.php"        class="hover:text-white transition">Keluar</a>
                </div>
            </div>
        </div>
    </footer>

    <script>
        lucide.createIcons();

        // Mobile menu toggle
        const mobileMenuBtn  = document.getElementById('mobileMenuBtn');
        const mobileMenu     = document.getElementById('mobileMenu');
        const iconMenuOpen   = document.getElementById('iconMenuOpen');
        const iconMenuClose  = document.getElementById('iconMenuClose');

        if (mobileMenuBtn && mobileMenu) {
            mobileMenuBtn.addEventListener('click', () => {
                const isHidden = mobileMenu.classList.toggle('hidden');
                mobileMenuBtn.setAttribute('aria-expanded', String(!isHidden));
                iconMenuOpen.classList.toggle('hidden', !isHidden);
                iconMenuClose.classList.toggle('hidden', isHidden);
            });
        }

        // Sinkronisasi otomatis daftar Draft klien saat Admin menghapus atau mengubah reservasi
        const initialDraftSignature = <?= json_encode($syncSignature, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        let isSyncChecking = false;

        async function checkDraftSync() {
            if (isSyncChecking || initialDraftSignature === '') {
                return;
            }
            isSyncChecking = true;
            try {
                const res = await fetch('draft.php?sync=1', {
                    method: 'GET',
                    cache: 'no-store',
                    headers: { 'Accept': 'application/json' }
                });
                if (res.status === 401) {
                    window.location.href = 'login.php?redirect=draft.php';
                    return;
                }
                if (!res.ok) {
                    return;
                }
                const data = await res.json();
                if (data.signature && data.signature !== initialDraftSignature) {
                    window.location.reload();
                }
            } catch (err) {
                // Abaikan error jaringan sementara; akan dicoba ulang pada interval berikutnya
            } finally {
                isSyncChecking = false;
            }
        }

        window.addEventListener('pageshow', (event) => {
            if (event.persisted) {
                window.location.reload();
                return;
            }
            checkDraftSync();
        });

        window.addEventListener('focus', checkDraftSync);
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                checkDraftSync();
            }
        });
        setInterval(() => {
            if (document.visibilityState === 'visible') {
                checkDraftSync();
            }
        }, 5000);
    </script>
</body>
</html>
