<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';

// Wajib login klien: klien hanya dapat membuat reservasi untuk bisnisnya sendiri
$loggedSessionClient = requireClientAuth('reservasi.php');
$loggedKlienId = (int) $loggedSessionClient['id_klien'];

$errors = [];
$successData = null;

// Ambil data bisnis milik klien yang sedang login saja (tidak menampilkan klien lain)
$currentClient = null;
try {
    $stmtClient = $pdo->prepare("
        SELECT
            k.id_klien,
            k.nama_klien,
            k.email,
            k.nomor_telepon,
            COALESCE(s.skala_bisnis, m.skala_bisnis, l.skala_bisnis, 'Umum') AS skala_bisnis,
            COUNT(r.id_reservasi) FILTER (WHERE r.status_saat_ini IN ('Pending', 'In Progress')) AS active_count
        FROM KLIEN k
        LEFT JOIN SMALL_ENTERPRISE s ON k.id_klien = s.id_klien
        LEFT JOIN MEDIUM_ENTERPRISE m ON k.id_klien = m.id_klien
        LEFT JOIN LARGE_ENTERPRISE l ON k.id_klien = l.id_klien
        LEFT JOIN RESERVASI r ON k.id_klien = r.id_klien
        WHERE k.id_klien = :id_klien
        GROUP BY k.id_klien, k.nama_klien, k.email, k.nomor_telepon, s.skala_bisnis, m.skala_bisnis, l.skala_bisnis
        LIMIT 1
    ");
    $stmtClient->execute([':id_klien' => $loggedKlienId]);
    $currentClient = $stmtClient->fetch() ?: null;

    if ($currentClient === null) {
        logoutClientSession();
        header('Location: login.php?redirect=reservasi.php');
        exit;
    }
} catch (PDOException $e) {
    $errors[] = 'Gagal memuat profil bisnis Anda dari PostgreSQL: ' . $e->getMessage();
}

// Ambil daftar kategori & layanan dari PostgreSQL
$kategoriList = [];
$layananList = [];
$layananMap = [];
try {
    $kategoriList = $pdo->query("
        SELECT id_kategori, nama_kategori
        FROM KATEGORI_LAYANAN
        ORDER BY id_kategori ASC
    ")->fetchAll();

    $layananList = $pdo->query("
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
    ")->fetchAll();

    foreach ($layananList as $l) {
        $layananMap[(int) $l['id_layanan']] = $l;
    }
} catch (PDOException $e) {
    $errors[] = 'Gagal memuat daftar layanan dari PostgreSQL: ' . $e->getMessage();
}

// Pre-seleksi layanan jika datang dari tombol Reservasi di katalog (?id_layanan=)
$initialItems = [];
if (isset($_GET['id_layanan']) && ctype_digit((string) $_GET['id_layanan'])) {
    $preLayananId = (int) $_GET['id_layanan'];
    if (isset($layananMap[$preLayananId])) {
        $srv = $layananMap[$preLayananId];
        $initialItems[] = [
            'uid'             => 1,
            'id_layanan'      => $preLayananId,
            'nama_layanan'    => $srv['nama_layanan'],
            'nama_kategori'   => getShortKategori($srv['nama_kategori']),
            'harga_acuan'     => (float) $srv['harga_acuan'],
            'brief_kebutuhan' => '',
        ];
    }
}

// Proses Form Submit (selalu menggunakan $loggedKlienId dari session server)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $currentClient !== null) {
    $postedItems = $_POST['items'] ?? [];
    $validatedItems = [];
    $rebuiltItems = [];
    $uidCounter = 1;

    if (!is_array($postedItems) || count($postedItems) === 0) {
        $errors[] = 'Pilih minimal 1 layanan sebelum mengajukan reservasi.';
    } else {
        foreach ($postedItems as $index => $rawItem) {
            $idLayanan = isset($rawItem['id_layanan']) && ctype_digit((string) $rawItem['id_layanan'])
                ? (int) $rawItem['id_layanan']
                : 0;
            $brief = trim((string) ($rawItem['brief_kebutuhan'] ?? ''));

            if ($idLayanan <= 0 || !isset($layananMap[$idLayanan])) {
                $errors[] = 'Item #' . ($index + 1) . ' memiliki layanan yang tidak valid.';
                continue;
            }

            $srv = $layananMap[$idLayanan];
            $rebuiltItems[] = [
                'uid'             => $uidCounter++,
                'id_layanan'      => $idLayanan,
                'nama_layanan'    => $srv['nama_layanan'],
                'nama_kategori'   => getShortKategori($srv['nama_kategori']),
                'harga_acuan'     => (float) $srv['harga_acuan'],
                'brief_kebutuhan' => $brief,
            ];

            if ($brief === '') {
                $errors[] = 'Brief kebutuhan untuk "' . $srv['nama_layanan'] . '" wajib diisi.';
                continue;
            }

            $validatedItems[] = [
                'id_layanan'      => $idLayanan,
                'nama_layanan'    => $srv['nama_layanan'],
                'harga_sepakat'   => (float) $srv['harga_acuan'],
                'brief_kebutuhan' => $brief,
            ];
        }
    }

    $initialItems = $rebuiltItems;

    // Jalankan validasi kuota & transaksi PDO jika tidak ada error input
    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            // Kunci tabel RESERVASI agar pengecekan kuota aktif & penentuan id_reservasi bebas race condition
            $pdo->exec('LOCK TABLE RESERVASI IN SHARE ROW EXCLUSIVE MODE');

            // Validasi PHP: Klien yang login harus memiliki kurang dari 3 reservasi aktif ('Pending' atau 'In Progress')
            $stmtActive = $pdo->prepare("
                SELECT COUNT(*)
                FROM RESERVASI
                WHERE id_klien = :id_klien
                  AND status_saat_ini IN ('Pending', 'In Progress')
            ");
            $stmtActive->execute([':id_klien' => $loggedKlienId]);
            $activeCount = (int) $stmtActive->fetchColumn();

            if ($activeCount >= 3) {
                throw new RuntimeException(
                    'Pengajuan ditolak: Bisnis "' . $currentClient['nama_klien'] .
                    '" saat ini sudah memiliki ' . $activeCount .
                    ' reservasi aktif (Pending atau In Progress). Batas maksimal adalah kurang dari 3 reservasi aktif.'
                );
            }

            // Generate id_reservasi baru
            $newReservasiId = (int) $pdo->query('SELECT COALESCE(MAX(id_reservasi), 0) + 1 FROM RESERVASI')->fetchColumn();

            // 1. Simpan ke tabel RESERVASI
            $stmtReservasi = $pdo->prepare("
                INSERT INTO RESERVASI (id_reservasi, id_klien, tanggal_reservasi, status_saat_ini)
                VALUES (:id_reservasi, :id_klien, CURRENT_TIMESTAMP, 'Pending')
            ");
            $stmtReservasi->execute([
                ':id_reservasi' => $newReservasiId,
                ':id_klien'     => $loggedKlienId,
            ]);

            // 2. Simpan ke tabel DETAIL_RESERVASI dengan no_item urut 1, 2, dst.
            $stmtDetail = $pdo->prepare("
                INSERT INTO DETAIL_RESERVASI (id_reservasi, no_item, id_layanan, harga_sepakat, brief_kebutuhan)
                VALUES (:id_reservasi, :no_item, :id_layanan, :harga_sepakat, :brief_kebutuhan)
            ");

            $totalSepakat = 0.0;
            foreach ($validatedItems as $idx => $item) {
                $noItem = $idx + 1;
                $stmtDetail->execute([
                    ':id_reservasi'    => $newReservasiId,
                    ':no_item'         => $noItem,
                    ':id_layanan'      => $item['id_layanan'],
                    ':harga_sepakat'   => $item['harga_sepakat'],
                    ':brief_kebutuhan' => $item['brief_kebutuhan'],
                ]);
                $totalSepakat += $item['harga_sepakat'];
            }

            // 3. Simpan ke tabel LOG_STATUS_RESERVASI (id_log = 1, 'Pending')
            $stmtLog = $pdo->prepare("
                INSERT INTO LOG_STATUS_RESERVASI (id_reservasi, id_log, status_perubahan, diubah_pada, diubah_oleh, catatan_perubahan)
                VALUES (:id_reservasi, 1, 'Pending', CURRENT_TIMESTAMP, :diubah_oleh, :catatan_perubahan)
            ");
            $stmtLog->execute([
                ':id_reservasi'      => $newReservasiId,
                ':diubah_oleh'       => 'Client (Klien #' . $loggedKlienId . ')',
                ':catatan_perubahan' => 'Pengajuan reservasi baru beserta ' . count($validatedItems) . ' item brief dikirimkan.',
            ]);

            $pdo->commit();

            $currentClient['active_count'] = $activeCount + 1;

            $successData = [
                'id_reservasi' => $newReservasiId,
                'nama_klien'   => $currentClient['nama_klien'],
                'skala_bisnis' => $currentClient['skala_bisnis'],
                'items'        => $validatedItems,
                'total'        => $totalSepakat,
            ];

            $initialItems = [];
        } catch (RuntimeException $re) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = $re->getMessage();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = 'Gagal menyimpan reservasi ke PostgreSQL: ' . $e->getMessage();
        }
    }
}

// Fungsi helper
function formatRupiah(float|string $nominal): string
{
    return 'Rp ' . number_format((float) $nominal, 0, ',', '.');
}

function getShortKategori(string $namaKategori): string
{
    if (stripos($namaKategori, 'Brand Strategy') !== false) {
        return 'Brand Strategy / GSM';
    }
    return $namaKategori;
}

function getStatusBadgeClass(string $status): string
{
    return match ($status) {
        'Pending'     => 'bg-amber-50 text-amber-800 border-amber-200',
        'Approved'    => 'bg-sky-50 text-sky-800 border-sky-200',
        'In Progress' => 'bg-indigo-50 text-indigo-800 border-indigo-200',
        'Completed'   => 'bg-emerald-50 text-emerald-800 border-emerald-200',
        'Cancelled'   => 'bg-rose-50 text-rose-800 border-rose-200',
        default       => 'bg-stone-100 text-stone-700 border-stone-200',
    };
}

$alpineClientData = [
    'id_klien'     => (int) ($currentClient['id_klien'] ?? 0),
    'nama_klien'   => (string) ($currentClient['nama_klien'] ?? ''),
    'email'        => (string) ($currentClient['email'] ?? ''),
    'skala_bisnis' => (string) ($currentClient['skala_bisnis'] ?? ''),
    'active_count' => (int) ($currentClient['active_count'] ?? 0),
];

$alpineServices = array_map(static function (array $l): array {
    return [
        'id_layanan'    => (int) $l['id_layanan'],
        'id_kategori'   => (int) $l['id_kategori'],
        'nama_layanan'  => $l['nama_layanan'],
        'nama_kategori' => getShortKategori($l['nama_kategori']),
        'deskripsi'     => $l['deskripsi'],
        'harga_acuan'   => (float) $l['harga_acuan'],
    ];
}, $layananList);
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Buat Reservasi — Mixed by Salma Studio</title>
    <meta name="description" content="Ajukan reservasi proyek desain dan pengisian brief kebutuhan untuk bisnis Anda di studio Mixed by Salma.">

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

    <!-- ==================== NAVBAR NAVIGASI KLIEN ==================== -->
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
                    <a href="index.php#katalog"
                       class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-stone-600 transition hover:bg-stone-100 hover:text-studio-ink">
                        <i data-lucide="layout-grid" class="h-4 w-4 text-stone-400"></i>
                        Katalog
                    </a>
                    <a href="reservasi.php"
                       class="inline-flex items-center gap-2 rounded-full bg-stone-100 px-4 py-2 text-sm font-semibold text-studio-ink transition">
                        <i data-lucide="calendar-plus" class="h-4 w-4 text-studio-accent"></i>
                        Buat Reservasi
                    </a>
                    <a href="draft.php"
                       class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-stone-600 transition hover:bg-stone-100 hover:text-studio-ink">
                        <i data-lucide="scroll-text" class="h-4 w-4 text-stone-400"></i>
                        Draft
                    </a>
                </nav>

                <div class="flex items-center gap-2.5">
                    <span class="hidden lg:inline-flex items-center gap-2 rounded-full border border-stone-200 bg-white px-3.5 py-2 text-xs font-bold text-studio-ink shadow-sm">
                        <span class="h-2 w-2 rounded-full bg-emerald-500"></span>
                        <?= htmlspecialchars($currentClient['nama_klien'], ENT_QUOTES, 'UTF-8') ?>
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
                    <a href="reservasi.php" class="flex items-center gap-3 rounded-xl bg-white px-4 py-3 text-sm font-semibold text-studio-ink">
                        <i data-lucide="calendar-plus" class="h-4 w-4 text-studio-accent"></i>
                        Buat Reservasi
                    </a>
                    <a href="draft.php" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-stone-700 hover:bg-white">
                        <i data-lucide="scroll-text" class="h-4 w-4 text-stone-500"></i>
                        Draft
                    </a>
                    <a href="logout.php" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-red-600 hover:bg-white">
                        <i data-lucide="log-out" class="h-4 w-4"></i>
                        Keluar (<?= htmlspecialchars($currentClient['nama_klien'], ENT_QUOTES, 'UTF-8') ?>)
                    </a>
                </div>
            </div>
        </div>
    </header>

    <!-- ==================== PAGE HEADER ==================== -->
    <section class="border-b border-stone-200/80 bg-grid-pattern">
        <div class="mx-auto max-w-7xl px-4 py-12 sm:px-6 lg:px-8">
            <a href="index.php" class="inline-flex items-center gap-1.5 text-xs font-semibold text-stone-500 transition hover:text-studio-ink">
                <i data-lucide="arrow-left" class="h-3.5 w-3.5"></i>
                Kembali ke Beranda
            </a>
            <div class="mt-4 flex flex-col gap-4 md:flex-row md:items-end md:justify-between">
                <div>
                    <h1 class="text-3xl font-extrabold tracking-tight text-studio-ink sm:text-4xl">
                        Buat Reservasi Proyek
                    </h1>
                    <p class="mt-2 max-w-2xl text-sm leading-relaxed text-stone-600 sm:text-base">
                        Pilih layanan studio untuk bisnis Anda dan tuliskan brief kebutuhan per item. Estimasi total biaya dihitung otomatis.
                    </p>
                </div>

                <div class="inline-flex items-center gap-2.5 self-start rounded-2xl border border-stone-200 bg-white px-4 py-3 text-xs font-semibold text-stone-700 shadow-sm md:self-auto">
                    <i data-lucide="shield-alert" class="h-4 w-4 text-studio-accent"></i>
                    <span>Batas kuota: maks. <strong class="text-studio-ink">2 reservasi aktif</strong> (&lt; 3) per bisnis</span>
                </div>
            </div>
        </div>
    </section>

    <!-- ==================== MAIN 2-COLUMN RESERVATION WORKSPACE ==================== -->
    <main class="mx-auto max-w-7xl px-4 py-12 sm:px-6 lg:px-8 lg:py-16">

        <!-- Success Confirmation Card -->
        <?php if ($successData !== null): ?>
            <div class="mb-10 overflow-hidden rounded-[2rem] border border-emerald-200 bg-emerald-50/95 p-6 shadow-soft sm:p-8">
                <div class="flex flex-col gap-5 sm:flex-row sm:items-start">
                    <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-emerald-600 text-white shadow-sm">
                        <i data-lucide="check-circle-2" class="h-6 w-6"></i>
                    </div>
                    <div class="flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="inline-flex items-center rounded-full bg-emerald-100 px-3 py-0.5 text-xs font-bold text-emerald-800">
                                Reservasi #<?= (int) $successData['id_reservasi'] ?> Tercatat
                            </span>
                            <span class="inline-flex items-center rounded-full bg-amber-100 px-3 py-0.5 text-xs font-bold text-amber-800">
                                Status Awal: Pending
                            </span>
                        </div>
                        <h2 class="mt-2.5 text-xl font-extrabold text-emerald-950">
                            Pengajuan Reservasi Berhasil Dikirim!
                        </h2>
                        <p class="mt-1 text-sm text-emerald-900">
                            Pesanan untuk bisnis <strong class="font-bold"><?= htmlspecialchars($successData['nama_klien'], ENT_QUOTES, 'UTF-8') ?></strong>
                            (<?= htmlspecialchars($successData['skala_bisnis'], ENT_QUOTES, 'UTF-8') ?>) telah diterima oleh tim studio Mixed by Salma dan berstatus <strong>Pending</strong>.
                        </p>

                        <div class="mt-4 overflow-hidden rounded-2xl border border-emerald-200/80 bg-white">
                            <div class="divide-y divide-stone-100">
                                <?php foreach ($successData['items'] as $idx => $sItem): ?>
                                    <div class="flex flex-col justify-between gap-2 px-4 py-3 text-xs sm:flex-row sm:items-center">
                                        <div>
                                            <span class="font-mono font-bold text-stone-400">Item #<?= $idx + 1 ?></span>
                                            <span class="ml-2 font-bold text-studio-ink"><?= htmlspecialchars($sItem['nama_layanan'], ENT_QUOTES, 'UTF-8') ?></span>
                                            <p class="mt-0.5 text-stone-500"><?= htmlspecialchars($sItem['brief_kebutuhan'], ENT_QUOTES, 'UTF-8') ?></p>
                                        </div>
                                        <span class="shrink-0 font-extrabold text-studio-ink"><?= formatRupiah($sItem['harga_sepakat']) ?></span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="flex items-center justify-between border-t border-stone-200 bg-studio-cream px-4 py-3 text-sm font-extrabold text-studio-ink">
                                <span>Total Estimasi Biaya</span>
                                <span><?= formatRupiah($successData['total']) ?></span>
                            </div>
                        </div>

                        <div class="mt-5 flex flex-wrap gap-3">
                            <a href="pembayaran.php?id=<?= (int) $successData['id_reservasi'] ?>"
                               class="inline-flex items-center gap-2 rounded-full bg-studio-ink px-5 py-2.5 text-xs font-bold text-white transition hover:bg-studio-accent">
                                <i data-lucide="upload" class="h-4 w-4"></i>
                                Upload Bukti Pembayaran
                            </a>
                            <a href="draft.php"
                               class="inline-flex items-center gap-2 rounded-full border border-emerald-300 bg-white px-5 py-2.5 text-xs font-bold text-emerald-900 transition hover:bg-emerald-100">
                                <i data-lucide="history" class="h-4 w-4"></i>
                                Lihat Riwayat di Draft
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <!-- Validation / Quota Error Banner -->
        <?php if (!empty($errors)): ?>
            <div class="mb-8 rounded-3xl border border-red-200 bg-red-50 p-6 text-red-900 shadow-sm">
                <div class="flex items-start gap-3">
                    <i data-lucide="alert-circle" class="mt-0.5 h-5 w-5 shrink-0 text-red-600"></i>
                    <div>
                        <h3 class="text-sm font-extrabold">Reservasi Belum Dapat Diproses</h3>
                        <ul class="mt-2 list-disc space-y-1 pl-4 text-xs sm:text-sm">
                            <?php foreach ($errors as $err): ?>
                                <li><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <!-- Form Alpine.js 2-Kolom -->
        <form method="POST"
              action="reservasi.php"
              x-data="reservationApp()"
              @submit="handleBeforeSubmit($event)"
              class="grid items-start gap-8 lg:grid-cols-12">

            <!-- ==================== KOLOM KIRI: PROFIL BISNIS SENDIRI + PILIHAN LAYANAN + BRIEF ==================== -->
            <div class="space-y-8 lg:col-span-7 xl:col-span-8">

                <!-- Card 1: Identitas Bisnis Pemesan (Terkunci ke Akun Sendiri) -->
                <div class="rounded-[2rem] border border-stone-200/90 bg-white p-6 shadow-card sm:p-8">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-stone-100 pb-4">
                        <div>
                            <span class="text-[11px] font-bold uppercase tracking-widest text-studio-accent">Langkah 01</span>
                            <h2 class="text-lg font-extrabold text-studio-ink sm:text-xl">Bisnis Pemesan (Terverifikasi)</h2>
                        </div>
                        <a href="logout.php" class="inline-flex items-center gap-1.5 text-xs font-bold text-stone-500 transition hover:text-red-600">
                            <i data-lucide="repeat" class="h-3.5 w-3.5"></i>
                            Ganti Akun Bisnis
                        </a>
                    </div>

                    <div class="mt-5 rounded-2xl border border-stone-200/80 bg-studio-cream/80 p-5">
                        <div class="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                            <div class="flex items-center gap-3.5">
                                <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-studio-ink text-white">
                                    <i data-lucide="building-2" class="h-5 w-5"></i>
                                </div>
                                <div>
                                    <div class="flex flex-wrap items-center gap-2">
                                        <h3 class="text-base font-extrabold text-studio-ink">
                                            <?= htmlspecialchars($currentClient['nama_klien'], ENT_QUOTES, 'UTF-8') ?>
                                        </h3>
                                        <span class="rounded-full border border-stone-200 bg-white px-2.5 py-0.5 text-[11px] font-bold text-stone-600">
                                            <?= htmlspecialchars($currentClient['skala_bisnis'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    </div>
                                    <p class="mt-0.5 text-xs text-stone-500">
                                        <?= htmlspecialchars($currentClient['email'], ENT_QUOTES, 'UTF-8') ?>
                                        &bull; <?= htmlspecialchars($currentClient['nomor_telepon'], ENT_QUOTES, 'UTF-8') ?>
                                    </p>
                                </div>
                            </div>

                            <div class="rounded-xl border px-3.5 py-2 text-xs font-bold <?= ((int) $currentClient['active_count']) >= 3 ? 'border-red-200 bg-red-50 text-red-700' : 'border-emerald-200 bg-emerald-50 text-emerald-800' ?>">
                                Kuota Aktif Anda: <?= (int) $currentClient['active_count'] ?> / 2
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Card 2: Pilihan Layanan Studio -->
                <div class="rounded-[2rem] border border-stone-200/90 bg-white p-6 shadow-card sm:p-8">
                    <div class="flex flex-col justify-between gap-4 border-b border-stone-100 pb-4 sm:flex-row sm:items-center">
                        <div>
                            <span class="text-[11px] font-bold uppercase tracking-widest text-studio-accent">Langkah 02</span>
                            <h2 class="text-lg font-extrabold text-studio-ink sm:text-xl">Pilih Layanan Studio</h2>
                        </div>

                        <div class="flex flex-wrap gap-1.5">
                            <button type="button"
                                    @click="activeCategory = 'all'"
                                    :class="activeCategory === 'all' ? 'bg-studio-ink text-white' : 'bg-stone-100 text-stone-600 hover:bg-stone-200'"
                                    class="rounded-full px-3 py-1.5 text-xs font-bold transition">
                                All
                            </button>
                            <?php foreach ($kategoriList as $kat): ?>
                                <button type="button"
                                        @click="activeCategory = <?= (int) $kat['id_kategori'] ?>"
                                        :class="activeCategory === <?= (int) $kat['id_kategori'] ?> ? 'bg-studio-ink text-white' : 'bg-stone-100 text-stone-600 hover:bg-stone-200'"
                                        class="rounded-full px-3 py-1.5 text-xs font-bold transition">
                                    <?= htmlspecialchars(getShortKategori($kat['nama_kategori']), ENT_QUOTES, 'UTF-8') ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <p class="mt-4 text-xs text-stone-500">
                        Klik tombol <strong class="text-studio-ink">+ Tambah</strong> pada layanan di bawah untuk memasukkannya ke daftar brief pesanan Anda.
                    </p>

                    <div class="mt-4 grid gap-3.5 sm:grid-cols-2">
                        <template x-for="srv in filteredServices" :key="srv.id_layanan">
                            <div :class="isServiceSelected(srv.id_layanan) ? 'border-studio-accent bg-orange-50/40' : 'border-stone-200/90 bg-studio-cream/40 hover:border-stone-300 hover:bg-white'"
                                 class="flex flex-col justify-between rounded-2xl border p-4 transition">
                                <div>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="rounded-full bg-white px-2.5 py-0.5 text-[11px] font-bold text-stone-600 border border-stone-200/70"
                                              x-text="srv.nama_kategori"></span>
                                        <span class="font-mono text-[11px] font-semibold text-stone-400" x-text="`#${srv.id_layanan}`"></span>
                                    </div>
                                    <h3 class="mt-2.5 text-sm font-extrabold text-studio-ink" x-text="srv.nama_layanan"></h3>
                                    <p class="mt-1 line-clamp-2 text-xs leading-relaxed text-stone-500" x-text="srv.deskripsi"></p>
                                </div>

                                <div class="mt-4 flex items-center justify-between border-t border-stone-200/60 pt-3">
                                    <span class="text-sm font-extrabold text-studio-ink" x-text="formatRupiah(srv.harga_acuan)"></span>
                                    <button type="button"
                                            @click="addItem(srv)"
                                            class="inline-flex items-center gap-1 rounded-full bg-studio-ink px-3.5 py-1.5 text-xs font-bold text-white transition hover:bg-studio-accent">
                                        <span>+ Tambah</span>
                                    </button>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>

                <!-- Card 3: Form Brief per Item -->
                <div class="rounded-[2rem] border border-stone-200/90 bg-white p-6 shadow-card sm:p-8">
                    <div class="flex items-center justify-between border-b border-stone-100 pb-4">
                        <div>
                            <span class="text-[11px] font-bold uppercase tracking-widest text-studio-accent">Langkah 03</span>
                            <h2 class="text-lg font-extrabold text-studio-ink sm:text-xl">Form Brief Kebutuhan per Item</h2>
                        </div>
                        <span class="rounded-full bg-studio-sand px-3 py-1 text-xs font-extrabold text-studio-accentDark"
                              x-text="`${items.length} Item`"></span>
                    </div>

                    <div x-show="items.length === 0" class="mt-6 rounded-2xl border border-dashed border-stone-300 bg-studio-cream/50 p-8 text-center">
                        <div class="mx-auto flex h-11 w-11 items-center justify-center rounded-2xl bg-white text-stone-400 shadow-sm">
                            <i data-lucide="file-plus-2" class="h-5 w-5"></i>
                        </div>
                        <h3 class="mt-3 text-sm font-bold text-studio-ink">Belum Ada Layanan Dipilih</h3>
                        <p class="mt-1 text-xs text-stone-500">Pilih minimal satu layanan pada daftar di atas untuk mulai mengisi brief kebutuhan.</p>
                    </div>

                    <div x-show="items.length > 0" x-cloak class="mt-6 space-y-5">
                        <template x-for="(item, index) in items" :key="item.uid">
                            <div class="rounded-2xl border border-stone-200 bg-studio-cream/60 p-5 transition">
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div class="flex items-center gap-3">
                                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-studio-ink text-xs font-extrabold text-white"
                                              x-text="index + 1"></span>
                                        <div>
                                            <div class="flex flex-wrap items-center gap-2">
                                                <h3 class="text-sm font-extrabold text-studio-ink" x-text="item.nama_layanan"></h3>
                                                <span class="rounded-full bg-white px-2 py-0.5 text-[10px] font-bold text-stone-500 border border-stone-200"
                                                      x-text="item.nama_kategori"></span>
                                            </div>
                                            <span class="mt-0.5 block text-xs font-bold text-studio-accent" x-text="formatRupiah(item.harga_acuan)"></span>
                                        </div>
                                    </div>

                                    <button type="button"
                                            @click="removeItem(index)"
                                            class="inline-flex items-center gap-1 rounded-full border border-red-200 bg-white px-3 py-1.5 text-xs font-bold text-red-600 transition hover:bg-red-50">
                                        <span>Hapus</span>
                                    </button>
                                </div>

                                <input type="hidden" :name="`items[${index}][id_layanan]`" :value="item.id_layanan">

                                <div class="mt-4">
                                    <label :for="`brief_${item.uid}`" class="block text-xs font-bold uppercase tracking-wider text-stone-600">
                                        Brief Kebutuhan (Item #<span x-text="index + 1"></span>) <span class="text-studio-accent">*</span>
                                    </label>
                                    <textarea :id="`brief_${item.uid}`"
                                              :name="`items[${index}][brief_kebutuhan]`"
                                              x-model="item.brief_kebutuhan"
                                              rows="3"
                                              required
                                              placeholder="Jelaskan target audiens, konsep visual, referensi warna, jumlah SKU/aset, atau tenggat waktu yang diinginkan..."
                                              class="mt-2 w-full rounded-2xl border border-stone-200 bg-white p-3.5 text-sm text-studio-ink placeholder-stone-400 outline-none transition focus:border-studio-accent focus:ring-2 focus:ring-orange-100"></textarea>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>
            </div>

            <!-- ==================== KOLOM KANAN: RINGKASAN PESANAN & ESTIMASI TOTAL BIAYA ==================== -->
            <aside class="lg:sticky lg:top-28 lg:col-span-5 xl:col-span-4">
                <div class="overflow-hidden rounded-[2rem] border border-stone-200/90 bg-white shadow-soft">
                    <div class="bg-studio-ink p-6 text-white">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-bold uppercase tracking-widest text-amber-300">Order Summary</span>
                            <span class="rounded-full bg-white/10 px-2.5 py-0.5 text-[11px] font-semibold text-stone-200"
                                  x-text="`${items.length} Layanan`"></span>
                        </div>
                        <h2 class="mt-2 text-xl font-extrabold tracking-tight">Ringkasan Pesanan</h2>
                        <p class="mt-1 text-xs text-stone-300">Estimasi biaya terhitung otomatis dari layanan yang dipilih.</p>
                    </div>

                    <div class="p-6">
                        <!-- Info Bisnis Anda -->
                        <div class="rounded-2xl border border-stone-100 bg-studio-cream/80 p-4">
                            <span class="block text-[11px] font-bold uppercase tracking-wider text-stone-400">Bisnis Pemesan</span>
                            <div class="mt-1">
                                <div class="text-sm font-extrabold text-studio-ink" x-text="client.nama_klien"></div>
                                <div class="mt-0.5 flex items-center justify-between text-xs text-stone-500">
                                    <span x-text="client.skala_bisnis"></span>
                                    <span :class="isClientOverQuota ? 'text-red-600 font-bold' : 'text-emerald-700 font-semibold'"
                                          x-text="`Kuota: ${client.active_count}/2 aktif`"></span>
                                </div>
                            </div>
                        </div>

                        <!-- Daftar Item Terpilih -->
                        <div class="mt-5">
                            <span class="block text-[11px] font-bold uppercase tracking-wider text-stone-400">Rincian Item (no_item)</span>

                            <div x-show="items.length === 0" class="mt-3 rounded-2xl border border-dashed border-stone-200 py-6 text-center text-xs text-stone-400">
                                Daftar item masih kosong.
                            </div>

                            <ul x-show="items.length > 0" x-cloak class="mt-3 divide-y divide-stone-100">
                                <template x-for="(item, idx) in items" :key="item.uid">
                                    <li class="flex items-start justify-between gap-3 py-3 text-xs">
                                        <div class="flex items-start gap-2.5">
                                            <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-md bg-stone-100 font-mono text-[10px] font-bold text-stone-600"
                                                  x-text="idx + 1"></span>
                                            <div>
                                                <div class="font-bold text-studio-ink" x-text="item.nama_layanan"></div>
                                                <div class="mt-0.5 flex items-center gap-1.5 text-[11px]"
                                                     :class="item.brief_kebutuhan.trim().length > 0 ? 'text-emerald-600' : 'text-amber-600'">
                                                    <span x-text="item.brief_kebutuhan.trim().length > 0 ? 'Brief terisi' : 'Brief belum diisi'"></span>
                                                </div>
                                            </div>
                                        </div>
                                        <span class="shrink-0 font-bold text-studio-ink" x-text="formatRupiah(item.harga_acuan)"></span>
                                    </li>
                                </template>
                            </ul>
                        </div>

                        <!-- Estimasi Total Biaya -->
                        <div class="mt-6 space-y-2.5 border-t border-stone-200 pt-5">
                            <div class="flex items-center justify-between text-xs text-stone-500">
                                <span>Estimasi DP Awal (50%)</span>
                                <span class="font-bold text-stone-700" x-text="formatRupiah(totalBiaya * 0.5)"></span>
                            </div>
                            <div class="flex items-center justify-between">
                                <span class="text-sm font-extrabold text-studio-ink">Estimasi Total Biaya</span>
                                <span class="text-2xl font-extrabold tracking-tight text-studio-accent" x-text="formatRupiah(totalBiaya)"></span>
                            </div>
                        </div>

                        <!-- Warning jika kuota klien penuh -->
                        <div x-show="isClientOverQuota" x-cloak class="mt-4 rounded-2xl border border-red-200 bg-red-50 p-3.5 text-xs text-red-800">
                            Bisnis Anda sudah memiliki <strong x-text="client.active_count"></strong> reservasi aktif (Pending / In Progress). Selesaikan proyek aktif terlebih dahulu sebelum mengajukan reservasi baru.
                        </div>

                        <!-- Submit Button -->
                        <button type="submit"
                                :disabled="!canSubmit"
                                :class="canSubmit ? 'bg-studio-ink hover:bg-studio-accent text-white shadow-soft cursor-pointer' : 'bg-stone-200 text-stone-400 cursor-not-allowed'"
                                class="mt-6 inline-flex w-full items-center justify-center gap-2 rounded-full px-6 py-4 text-sm font-extrabold transition">
                            <i data-lucide="send" class="h-4 w-4"></i>
                            <span>Ajukan Reservasi</span>
                        </button>

                        <p class="mt-3 text-center text-[11px] leading-relaxed text-stone-400">
                            Reservasi akan berstatus awal <strong class="text-stone-600">Pending</strong> dan ditinjau oleh tim studio.
                        </p>
                    </div>
                </div>
            </aside>
        </form>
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
                    <a href="reservasi.php" class="text-white font-semibold">Buat Reservasi</a>
                    <a href="draft.php" class="hover:text-white transition">Draft</a>
                    <a href="logout.php" class="hover:text-white transition">Keluar</a>
                </div>
            </div>
        </div>
    </footer>

    <script>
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

        function reservationApp() {
            return {
                client: <?= json_encode($alpineClientData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
                services: <?= json_encode($alpineServices, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
                activeCategory: 'all',
                items: <?= json_encode($initialItems, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
                nextUid: <?= count($initialItems) + 1 ?>,

                get isClientOverQuota() {
                    return this.client.active_count >= 3;
                },

                get filteredServices() {
                    if (this.activeCategory === 'all') {
                        return this.services;
                    }
                    return this.services.filter(s => s.id_kategori === Number(this.activeCategory));
                },

                get totalBiaya() {
                    return this.items.reduce((sum, item) => sum + Number(item.harga_acuan || 0), 0);
                },

                get canSubmit() {
                    return !this.isClientOverQuota && this.items.length > 0;
                },

                isServiceSelected(idLayanan) {
                    return this.items.some(item => item.id_layanan === idLayanan);
                },

                addItem(service) {
                    this.items.push({
                        uid: this.nextUid++,
                        id_layanan: service.id_layanan,
                        nama_layanan: service.nama_layanan,
                        nama_kategori: service.nama_kategori,
                        harga_acuan: Number(service.harga_acuan),
                        brief_kebutuhan: ''
                    });
                },

                removeItem(index) {
                    this.items.splice(index, 1);
                },

                formatRupiah(nominal) {
                    return 'Rp ' + Math.round(Number(nominal || 0)).toLocaleString('id-ID');
                },

                handleBeforeSubmit(event) {
                    if (!this.canSubmit) {
                        event.preventDefault();
                    }
                }
            };
        }
    </script>
</body>
</html>
