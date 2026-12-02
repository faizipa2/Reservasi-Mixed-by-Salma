<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';

requireAdminAuth();

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$adminCsrfToken = getAdminCsrfToken();
$flashSuccess = null;
$flashError = null;

if (isset($_SESSION['admin_flash']) && is_array($_SESSION['admin_flash'])) {
    $flashSuccess = $_SESSION['admin_flash']['success'] ?? null;
    $flashError   = $_SESSION['admin_flash']['error'] ?? null;
    unset($_SESSION['admin_flash']);
}

// Tangani penghapusan reservasi oleh Admin (Post/Redirect/Get)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'delete_reservasi') {
    $postedCsrf = (string) ($_POST['csrf_token'] ?? '');
    $rawId      = (string) ($_POST['id_reservasi'] ?? '');
    $idToDelete = ctype_digit($rawId) ? (int) $rawId : 0;

    if (!verifyAdminCsrfToken($postedCsrf)) {
        $_SESSION['admin_flash'] = [
            'success' => null,
            'error'   => 'Token keamanan tidak valid. Silakan muat ulang halaman dan coba lagi.',
        ];
        header('Location: admin.php', true, 303);
        exit;
    }

    if ($idToDelete <= 0) {
        $_SESSION['admin_flash'] = [
            'success' => null,
            'error'   => 'ID reservasi yang dipilih untuk dihapus tidak valid.',
        ];
        header('Location: admin.php', true, 303);
        exit;
    }

    try {
        $pdo->beginTransaction();
        $pdo->exec('LOCK TABLE RESERVASI IN SHARE ROW EXCLUSIVE MODE');

        $stmtTarget = $pdo->prepare('
            SELECT r.id_reservasi, k.nama_klien
            FROM RESERVASI r
            INNER JOIN KLIEN k ON r.id_klien = k.id_klien
            WHERE r.id_reservasi = :id
            LIMIT 1
        ');
        $stmtTarget->execute([':id' => $idToDelete]);
        $targetReservasi = $stmtTarget->fetch();

        if (!$targetReservasi) {
            throw new RuntimeException('Reservasi #RSV-' . str_pad((string) $idToDelete, 2, '0', STR_PAD_LEFT) . ' tidak ditemukan atau sudah dihapus sebelumnya.');
        }

        // Ambil daftar file bukti transfer lokal sebelum baris cascade terhapus
        $stmtReceipts = $pdo->prepare('SELECT bukti_transfer FROM NOTA_PEMBAYARAN WHERE id_reservasi = :id');
        $stmtReceipts->execute([':id' => $idToDelete]);
        $receiptPaths = $stmtReceipts->fetchAll(PDO::FETCH_COLUMN);

        // Hapus reservasi (DETAIL_RESERVASI, NOTA_PEMBAYARAN, LOG_STATUS_RESERVASI ikut terhapus via ON DELETE CASCADE)
        $stmtDelete = $pdo->prepare('DELETE FROM RESERVASI WHERE id_reservasi = :id');
        $stmtDelete->execute([':id' => $idToDelete]);

        $pdo->commit();

        // Bersihkan file bukti transfer lokal di uploads/receipts/ setelah transaksi berhasil
        $receiptsBaseDir = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'receipts');
        if ($receiptsBaseDir !== false) {
            foreach ($receiptPaths as $relPath) {
                $normalized = str_replace('\\', '/', trim((string) $relPath));
                if (str_starts_with($normalized, 'uploads/receipts/')) {
                    $fullPath = realpath(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normalized));
                    if ($fullPath !== false && str_starts_with($fullPath, $receiptsBaseDir . DIRECTORY_SEPARATOR) && is_file($fullPath)) {
                        @unlink($fullPath);
                    }
                }
            }
        }

        $rsvCode = '#RSV-' . str_pad((string) $idToDelete, 2, '0', STR_PAD_LEFT);
        $_SESSION['admin_flash'] = [
            'success' => 'Reservasi ' . $rsvCode . ' milik "' . $targetReservasi['nama_klien'] . '" berhasil dihapus permanen dan tersinkron dengan daftar draft klien.',
            'error'   => null,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['admin_flash'] = [
            'success' => null,
            'error'   => 'Gagal menghapus reservasi: ' . $e->getMessage(),
        ];
    }

    header('Location: admin.php', true, 303);
    exit;
}

$proyekList = [];
$dbError = null;

try {
    // Ambil ringkasan proyek langsung dari PostgreSQL view vw_ringkasan_proyek
    $stmt = $pdo->query("
        SELECT
            id_reservasi,
            nama_klien,
            skala_klien,
            tanggal_reservasi,
            status_saat_ini,
            daftar_layanan_dipesan,
            total_tagihan,
            total_dibayar,
            sisa_tagihan
        FROM vw_ringkasan_proyek
        ORDER BY id_reservasi DESC
    ");
    $proyekList = $stmt->fetchAll();
} catch (PDOException $e) {
    $dbError = 'Gagal memuat data dari view vw_ringkasan_proyek: ' . $e->getMessage();
}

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
        'Draft' => [
            'class' => 'bg-stone-100 text-stone-700 border-stone-200',
            'dot'   => 'bg-stone-400',
        ],
        'Pending' => [
            'class' => 'bg-amber-50 text-amber-800 border-amber-200/90',
            'dot'   => 'bg-amber-500',
        ],
        'Approved' => [
            'class' => 'bg-sky-50 text-sky-800 border-sky-200/90',
            'dot'   => 'bg-sky-500',
        ],
        'In Progress' => [
            'class' => 'bg-indigo-50 text-indigo-800 border-indigo-200/90',
            'dot'   => 'bg-indigo-500',
        ],
        'Completed' => [
            'class' => 'bg-emerald-50 text-emerald-800 border-emerald-200/90',
            'dot'   => 'bg-emerald-500',
        ],
        'Cancelled' => [
            'class' => 'bg-rose-50 text-rose-800 border-rose-200/90',
            'dot'   => 'bg-rose-500',
        ],
        default => [
            'class' => 'bg-stone-100 text-stone-700 border-stone-200',
            'dot'   => 'bg-stone-500',
        ],
    };
}

function getScaleBadgeClass(string $skala): string
{
    return match ($skala) {
        'Small Enterprise'  => 'bg-amber-50/80 text-amber-800 border-amber-200/70',
        'Medium Enterprise' => 'bg-indigo-50/80 text-indigo-800 border-indigo-200/70',
        'Large Enterprise'  => 'bg-emerald-50/80 text-emerald-800 border-emerald-200/70',
        default             => 'bg-stone-100 text-stone-700 border-stone-200',
    };
}

// Hitung KPI dashboard dari hasil query vw_ringkasan_proyek
$totalProyek = count($proyekList);
$proyekAktif = 0;
$sumTagihan = 0.0;
$sumDibayar = 0.0;
$sumSisa = 0.0;
$statusCounts = [
    'All'         => $totalProyek,
    'Pending'     => 0,
    'Approved'    => 0,
    'In Progress' => 0,
    'Completed'   => 0,
    'Draft'       => 0,
    'Cancelled'   => 0,
];

foreach ($proyekList as $row) {
    $st = $row['status_saat_ini'];
    if (isset($statusCounts[$st])) {
        $statusCounts[$st]++;
    }
    if (in_array($st, ['Pending', 'Approved', 'In Progress'], true)) {
        $proyekAktif++;
    }
    $sumTagihan += (float) $row['total_tagihan'];
    $sumDibayar += (float) $row['total_dibayar'];
    $sumSisa    += (float) $row['sisa_tagihan'];
}
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Admin — Mixed by Salma Studio</title>
    <meta name="description" content="Dashboard Admin Mixed by Salma untuk memantau ringkasan proyek, status reservasi, dan tagihan klien.">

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
<body class="min-h-screen flex flex-col antialiased selection:bg-studio-accent selection:text-white">

    <!-- ==================== NAVBAR NAVIGASI ==================== -->
    <header class="sticky top-0 z-50 border-b border-stone-200/80 bg-[#FAF8F5]/85 backdrop-blur-md">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="flex h-20 items-center justify-between gap-4">
                <a href="admin.php" class="group flex items-center gap-3">
                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-studio-ink text-white shadow-sm transition-transform duration-300 group-hover:rotate-6">
                        <span class="text-sm font-extrabold tracking-tighter">MS</span>
                    </div>
                    <div>
                        <span class="block text-base font-extrabold tracking-tight text-studio-ink">Mixed by Salma</span>
                        <span class="block text-[11px] font-medium uppercase tracking-widest text-stone-500">Creative Studio</span>
                    </div>
                </a>

                <nav class="hidden md:flex items-center gap-1 rounded-full border border-stone-200/90 bg-white/80 p-1.5 shadow-sm">
                    <a href="admin.php"
                       class="inline-flex items-center gap-2 rounded-full bg-stone-100 px-4 py-2 text-sm font-semibold text-studio-ink transition">
                        <i data-lucide="shield-check" class="h-4 w-4 text-studio-accent"></i>
                        Dashboard Admin
                    </a>
                </nav>

                <div class="flex items-center gap-2.5">
                    <span class="hidden lg:inline-flex items-center gap-1.5 rounded-full border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs font-bold text-amber-800">
                        <i data-lucide="shield" class="h-3.5 w-3.5"></i>
                        Admin Mode
                    </span>
                    <a href="admin_logout.php"
                       class="hidden sm:inline-flex items-center gap-1.5 rounded-full border border-stone-300 bg-white px-4 py-2 text-xs font-bold text-stone-700 shadow-sm transition hover:border-red-300 hover:text-red-600">
                        <i data-lucide="log-out" class="h-3.5 w-3.5"></i>
                        <span>Keluar Admin</span>
                    </a>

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
                    <a href="admin.php" class="flex items-center gap-3 rounded-xl bg-white px-4 py-3 text-sm font-semibold text-studio-ink">
                        <i data-lucide="shield-check" class="h-4 w-4 text-studio-accent"></i>
                        Dashboard Admin
                    </a>
                    <a href="admin_logout.php" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-red-600 hover:bg-white">
                        <i data-lucide="log-out" class="h-4 w-4"></i>
                        Keluar Admin
                    </a>
                </div>
            </div>
        </div>
    </header>

    <!-- ==================== PAGE HEADER ==================== -->
    <section class="border-b border-stone-200/80 bg-grid-pattern">
        <div class="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
            <div class="flex flex-col justify-between gap-4 md:flex-row md:items-end">
                <div>
                    <h1 class="text-3xl font-extrabold tracking-tight text-studio-ink sm:text-4xl">
                        Dashboard Proyek
                    </h1>
                </div>
            </div>

            <!-- KPI Cards -->
            <div class="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div class="rounded-3xl border border-stone-200/90 bg-white p-5 shadow-card">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-bold uppercase tracking-wider text-stone-400">Total Proyek</span>
                        <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-stone-100 text-studio-ink">
                            <i data-lucide="folder-kanban" class="h-4 w-4"></i>
                        </span>
                    </div>
                    <div class="mt-3 text-2xl font-extrabold text-studio-ink"><?= $totalProyek ?></div>
                    <div class="mt-1 text-xs text-stone-500"><?= $proyekAktif ?> proyek sedang berjalan/pending</div>
                </div>

                <div class="rounded-3xl border border-stone-200/90 bg-white p-5 shadow-card">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-bold uppercase tracking-wider text-stone-400">Total Nilai Tagihan</span>
                        <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-indigo-50 text-indigo-700">
                            <i data-lucide="receipt" class="h-4 w-4"></i>
                        </span>
                    </div>
                    <div class="mt-3 text-2xl font-extrabold text-studio-ink"><?= formatRupiah($sumTagihan) ?></div>
                    <div class="mt-1 text-xs text-stone-500">Akumulasi harga sepakat</div>
                </div>

                <div class="rounded-3xl border border-stone-200/90 bg-white p-5 shadow-card">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-bold uppercase tracking-wider text-stone-400">Total Terbayar</span>
                        <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-50 text-emerald-700">
                            <i data-lucide="wallet" class="h-4 w-4"></i>
                        </span>
                    </div>
                    <div class="mt-3 text-2xl font-extrabold text-emerald-700"><?= formatRupiah($sumDibayar) ?></div>
                    <div class="mt-1 text-xs text-stone-500">Pembayaran terverifikasi</div>
                </div>

                <div class="rounded-3xl border border-stone-200/90 bg-white p-5 shadow-card">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-bold uppercase tracking-wider text-stone-400">Sisa Tagihan</span>
                        <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-amber-50 text-amber-700">
                            <i data-lucide="clock" class="h-4 w-4"></i>
                        </span>
                    </div>
                    <div class="mt-3 text-2xl font-extrabold text-studio-accent"><?= formatRupiah($sumSisa) ?></div>
                    <div class="mt-1 text-xs text-stone-500">Menunggu pelunasan klien</div>
                </div>
            </div>
        </div>
    </section>

    <!-- ==================== TABLE & FILTER SECTION ==================== -->
    <main class="mx-auto w-full max-w-7xl flex-1 px-4 py-10 sm:px-6 lg:px-8 lg:py-14"
          x-data="adminDashboard()"
          @keydown.escape.window="closeDeleteModal()">

        <?php if ($flashSuccess !== null): ?>
            <div class="mb-6 flex items-start gap-3 rounded-3xl border border-emerald-200 bg-emerald-50 p-5 text-sm text-emerald-900 shadow-sm">
                <i data-lucide="check-circle-2" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600"></i>
                <div>
                    <p class="font-extrabold">Berhasil</p>
                    <p class="mt-0.5"><?= htmlspecialchars($flashSuccess, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($flashError !== null): ?>
            <div class="mb-6 flex items-start gap-3 rounded-3xl border border-red-200 bg-red-50 p-5 text-sm text-red-900 shadow-sm">
                <i data-lucide="alert-circle" class="mt-0.5 h-5 w-5 shrink-0 text-red-600"></i>
                <div>
                    <p class="font-extrabold">Gagal Menghapus Reservasi</p>
                    <p class="mt-0.5"><?= htmlspecialchars($flashError, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($dbError !== null): ?>
            <div class="mb-8 flex items-start gap-3 rounded-3xl border border-red-200 bg-red-50 p-6 text-sm text-red-900">
                <i data-lucide="alert-circle" class="mt-0.5 h-5 w-5 shrink-0 text-red-600"></i>
                <div>
                    <p class="font-bold">Kesalahan Database</p>
                    <p class="mt-1"><?= htmlspecialchars($dbError, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
        <?php endif; ?>

        <!-- Filter Controls -->
        <div class="flex flex-col justify-between gap-4 lg:flex-row lg:items-center">
            <div class="flex flex-wrap items-center gap-2">
                <?php
                $filterButtons = ['All', 'Pending', 'Approved', 'In Progress', 'Completed', 'Draft', 'Cancelled'];
                foreach ($filterButtons as $btnStatus):
                    $cnt = $statusCounts[$btnStatus] ?? 0;
                    if ($btnStatus !== 'All' && $cnt === 0 && in_array($btnStatus, ['Draft', 'Cancelled'], true)) {
                        continue;
                    }
                ?>
                    <button type="button"
                            @click="statusFilter = '<?= $btnStatus ?>'"
                            :class="statusFilter === '<?= $btnStatus ?>'
                                ? 'border-studio-ink bg-studio-ink text-white'
                                : 'border-stone-200 bg-white text-stone-700 hover:border-stone-300 hover:bg-stone-50'"
                            class="inline-flex items-center gap-2 rounded-full border px-4 py-2 text-xs font-bold shadow-sm transition">
                        <span><?= $btnStatus ?></span>
                        <span :class="statusFilter === '<?= $btnStatus ?>' ? 'bg-white/20 text-white' : 'bg-stone-100 text-stone-600'"
                              class="rounded-full px-2 py-0.5 text-[11px] font-extrabold"><?= $cnt ?></span>
                    </button>
                <?php endforeach; ?>
            </div>

            <div class="relative w-full lg:w-72">
                <i data-lucide="search" class="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-stone-400"></i>
                <input type="text"
                       x-model="search"
                       placeholder="Cari klien, layanan, #ID..."
                       class="w-full rounded-full border border-stone-200 bg-white py-2.5 pl-10 pr-4 text-sm text-studio-ink placeholder-stone-400 shadow-sm outline-none transition focus:border-studio-accent focus:ring-2 focus:ring-orange-100">
            </div>
        </div>

        <!-- Table Container -->
        <div class="mt-6 overflow-hidden rounded-[2rem] border border-stone-200/90 bg-white shadow-soft">
            <?php if (empty($proyekList)): ?>
                <div class="p-14 text-center">
                    <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-stone-100 text-stone-400">
                        <i data-lucide="inbox" class="h-6 w-6"></i>
                    </div>
                    <h2 class="mt-4 text-base font-extrabold text-studio-ink">Belum Ada Data Reservasi</h2>
                    <p class="mt-1 text-sm text-stone-500">Reservasi baru yang diajukan klien akan tampil di sini.</p>
                </div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-stone-200/80 text-left">
                        <thead class="bg-studio-cream/90">
                            <tr class="text-[11px] font-bold uppercase tracking-wider text-stone-500">
                                <th class="px-6 py-4">ID &amp; Tanggal</th>
                                <th class="px-6 py-4">Klien &amp; Skala</th>
                                <th class="px-6 py-4">Layanan Dipesan</th>
                                <th class="px-6 py-4">Status</th>
                                <th class="px-6 py-4 text-right">Tagihan</th>
                                <th class="px-6 py-4 text-right">Sisa Tagihan</th>
                                <th class="px-6 py-4 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-stone-100 text-sm">
                            <?php foreach ($proyekList as $row): ?>
                                <?php
                                    $idRes     = (int) $row['id_reservasi'];
                                    $status    = (string) $row['status_saat_ini'];
                                    $skala     = (string) ($row['skala_klien'] ?? 'Umum');
                                    $sisa      = (float) $row['sisa_tagihan'];
                                    $badge     = getStatusBadgeMeta($status);
                                    $searchHaystack = strtolower(
                                        '#' . $idRes . ' ' .
                                        $row['nama_klien'] . ' ' .
                                        $skala . ' ' .
                                        $row['daftar_layanan_dipesan'] . ' ' .
                                        $status
                                    );
                                ?>
                                <tr class="transition hover:bg-studio-cream/40"
                                    data-status="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>"
                                    data-search="<?= htmlspecialchars($searchHaystack, ENT_QUOTES, 'UTF-8') ?>"
                                    x-show="(statusFilter === 'All' || $el.dataset.status === statusFilter) && (search.trim() === '' || $el.dataset.search.includes(search.trim().toLowerCase()))">
                                    <td class="whitespace-nowrap px-6 py-4 align-top">
                                        <span class="font-mono text-sm font-extrabold text-studio-ink">#RSV-<?= str_pad((string) $idRes, 2, '0', STR_PAD_LEFT) ?></span>
                                        <div class="mt-1 text-xs text-stone-500"><?= formatTanggal($row['tanggal_reservasi']) ?></div>
                                    </td>

                                    <td class="px-6 py-4 align-top">
                                        <div class="font-bold text-studio-ink"><?= htmlspecialchars($row['nama_klien'], ENT_QUOTES, 'UTF-8') ?></div>
                                        <span class="mt-1.5 inline-flex items-center rounded-full border px-2.5 py-0.5 text-[11px] font-semibold <?= getScaleBadgeClass($skala) ?>">
                                            <?= htmlspecialchars($skala, ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    </td>

                                    <td class="max-w-xs px-6 py-4 align-top">
                                        <p class="text-xs leading-relaxed text-stone-600">
                                            <?= htmlspecialchars($row['daftar_layanan_dipesan'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                    </td>

                                    <td class="whitespace-nowrap px-6 py-4 align-top">
                                        <span class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold <?= $badge['class'] ?>">
                                            <span class="h-1.5 w-1.5 rounded-full <?= $badge['dot'] ?>"></span>
                                            <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    </td>

                                    <td class="whitespace-nowrap px-6 py-4 text-right align-top">
                                        <div class="font-bold text-studio-ink"><?= formatRupiah($row['total_tagihan']) ?></div>
                                        <div class="mt-0.5 text-[11px] text-emerald-700">Dibayar: <?= formatRupiah($row['total_dibayar']) ?></div>
                                    </td>

                                    <td class="whitespace-nowrap px-6 py-4 text-right align-top">
                                        <?php if ($sisa <= 0): ?>
                                            <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-bold text-emerald-700 border border-emerald-200/80">
                                                <i data-lucide="check" class="h-3 w-3"></i>
                                                Lunas
                                            </span>
                                        <?php else: ?>
                                            <span class="font-extrabold text-studio-accent"><?= formatRupiah($sisa) ?></span>
                                        <?php endif; ?>
                                    </td>

                                    <td class="whitespace-nowrap px-6 py-4 text-right align-top">
                                        <div class="inline-flex items-center justify-end gap-2">
                                            <a href="detail_reservasi.php?id=<?= $idRes ?>"
                                               class="inline-flex items-center gap-1.5 rounded-full bg-studio-ink px-4 py-2 text-xs font-bold text-white transition hover:bg-studio-accent">
                                                <span>Detail</span>
                                                <i data-lucide="arrow-right" class="h-3.5 w-3.5"></i>
                                            </a>
                                            <button type="button"
                                                    @click="openDeleteModal(
                                                        <?= $idRes ?>,
                                                        '<?= htmlspecialchars('#RSV-' . str_pad((string) $idRes, 2, '0', STR_PAD_LEFT), ENT_QUOTES, 'UTF-8') ?>',
                                                        '<?= htmlspecialchars($row['nama_klien'], ENT_QUOTES, 'UTF-8') ?>',
                                                        '<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>'
                                                    )"
                                                    title="Hapus reservasi"
                                                    class="inline-flex items-center gap-1.5 rounded-full border border-rose-200 bg-rose-50/80 px-3.5 py-2 text-xs font-bold text-rose-700 transition hover:border-rose-300 hover:bg-rose-600 hover:text-white">
                                                <i data-lucide="trash-2" class="h-3.5 w-3.5"></i>
                                                <span>Hapus</span>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- Modal Konfirmasi Hapus Reservasi -->
        <div x-show="deleteModal.open"
             x-cloak
             x-transition.opacity
             class="fixed inset-0 z-50 flex items-center justify-center bg-studio-ink/60 p-4 backdrop-blur-sm"
             @click.self="closeDeleteModal()">
            <div x-show="deleteModal.open"
                 x-transition
                 role="dialog"
                 aria-modal="true"
                 aria-labelledby="deleteModalTitle"
                 class="w-full max-w-md overflow-hidden rounded-[2rem] border border-stone-200 bg-white p-6 shadow-2xl sm:p-7">
                <div class="flex items-start gap-4">
                    <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-rose-50 text-rose-600 border border-rose-200">
                        <i data-lucide="trash-2" class="h-5 w-5"></i>
                    </div>
                    <div class="flex-1">
                        <span class="text-[11px] font-bold uppercase tracking-widest text-rose-600">Konfirmasi Penghapusan</span>
                        <h2 id="deleteModalTitle" class="mt-0.5 text-lg font-extrabold text-studio-ink">
                            Hapus Reservasi <span class="font-mono" x-text="deleteModal.code"></span>?
                        </h2>
                        <p class="mt-2 text-xs leading-relaxed text-stone-600">
                            Anda akan menghapus permanen reservasi milik <strong class="text-studio-ink" x-text="deleteModal.klien"></strong>
                            (status: <strong class="text-studio-ink" x-text="deleteModal.status"></strong>).
                        </p>
                    </div>
                </div>

                <div class="mt-4 rounded-2xl border border-rose-200/80 bg-rose-50/60 p-3.5 text-xs leading-relaxed text-rose-900">
                    Tindakan ini menghapus data reservasi, rincian layanan, nota &amp; file bukti pembayaran, serta log status. Reservasi juga akan langsung hilang dari halaman <strong>Draft</strong> klien.
                </div>

                <form method="POST" action="admin.php" class="mt-6 flex flex-col-reverse gap-2.5 sm:flex-row sm:justify-end">
                    <input type="hidden" name="action" value="delete_reservasi">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($adminCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="id_reservasi" :value="deleteModal.id">

                    <button type="button"
                            @click="closeDeleteModal()"
                            class="inline-flex items-center justify-center rounded-full border border-stone-300 bg-white px-5 py-2.5 text-xs font-bold text-stone-700 transition hover:bg-stone-50">
                        Batal
                    </button>
                    <button type="submit"
                            class="inline-flex items-center justify-center gap-1.5 rounded-full bg-rose-600 px-5 py-2.5 text-xs font-extrabold text-white shadow-sm transition hover:bg-rose-700">
                        <i data-lucide="trash-2" class="h-3.5 w-3.5"></i>
                        <span>Ya, Hapus Permanen</span>
                    </button>
                </form>
            </div>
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
                    <a href="admin.php" class="text-white font-semibold">Dashboard Admin</a>
                    <a href="admin_logout.php" class="hover:text-white transition">Keluar Admin</a>
                </div>
            </div>
        </div>
    </footer>

    <script>
        function adminDashboard() {
            return {
                statusFilter: 'All',
                search: '',
                deleteModal: {
                    open: false,
                    id: null,
                    code: '',
                    klien: '',
                    status: ''
                },
                openDeleteModal(id, code, klien, status) {
                    this.deleteModal = {
                        open: true,
                        id: id,
                        code: code,
                        klien: klien,
                        status: status
                    };
                },
                closeDeleteModal() {
                    this.deleteModal.open = false;
                }
            };
        }

        lucide.createIcons();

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
