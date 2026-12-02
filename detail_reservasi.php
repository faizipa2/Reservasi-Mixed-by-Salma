<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';

requireAdminAuth();

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$adminCsrfToken = getAdminCsrfToken();

$idReservasi = 0;
if (isset($_GET['id']) && ctype_digit((string) $_GET['id'])) {
    $idReservasi = (int) $_GET['id'];
} elseif (isset($_POST['id_reservasi']) && ctype_digit((string) $_POST['id_reservasi'])) {
    $idReservasi = (int) $_POST['id_reservasi'];
}

$errors = [];
$successMessage = isset($_GET['msg']) ? htmlspecialchars($_GET['msg'], ENT_QUOTES, 'UTF-8') : null;
$allowedStatuses = ['Draft', 'Pending', 'Approved', 'In Progress', 'Completed', 'Cancelled'];

// Tangani POST request (Update Status Proyek oleh Admin)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $idReservasi > 0) {
    $action = $_POST['action'] ?? '';

    if ($action === 'update_status') {
        $newStatus = trim((string) ($_POST['status_baru'] ?? ''));
        $diubahOleh = trim((string) ($_POST['diubah_oleh'] ?? 'Project Manager'));
        $catatan = trim((string) ($_POST['catatan_perubahan'] ?? ''));

        if (!in_array($newStatus, $allowedStatuses, true)) {
            $errors[] = 'Status perubahan tidak valid.';
        }
        if ($diubahOleh === '') {
            $diubahOleh = 'Admin Studio';
        } elseif (mb_strlen($diubahOleh) > 100) {
            $errors[] = 'Nama petugas maksimal 100 karakter.';
        }
        if ($catatan === '') {
            $errors[] = 'Catatan perubahan status wajib diisi untuk log audit.';
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();

                $pdo->exec('LOCK TABLE LOG_STATUS_RESERVASI IN SHARE ROW EXCLUSIVE MODE');

                $stmtUpdate = $pdo->prepare('UPDATE RESERVASI SET status_saat_ini = :status WHERE id_reservasi = :id');
                $stmtUpdate->execute([
                    ':status' => $newStatus,
                    ':id'     => $idReservasi,
                ]);

                $stmtNextLog = $pdo->prepare('SELECT COALESCE(MAX(id_log), 0) + 1 FROM LOG_STATUS_RESERVASI WHERE id_reservasi = :id');
                $stmtNextLog->execute([':id' => $idReservasi]);
                $nextLogId = (int) $stmtNextLog->fetchColumn();

                $stmtInsertLog = $pdo->prepare('
                    INSERT INTO LOG_STATUS_RESERVASI (id_reservasi, id_log, status_perubahan, diubah_pada, diubah_oleh, catatan_perubahan)
                    VALUES (:id_reservasi, :id_log, :status_perubahan, CURRENT_TIMESTAMP, :diubah_oleh, :catatan_perubahan)
                ');
                $stmtInsertLog->execute([
                    ':id_reservasi'      => $idReservasi,
                    ':id_log'            => $nextLogId,
                    ':status_perubahan'  => $newStatus,
                    ':diubah_oleh'       => $diubahOleh,
                    ':catatan_perubahan' => $catatan,
                ]);

                $pdo->commit();
                header('Location: detail_reservasi.php?id=' . $idReservasi . '&msg=' . urlencode('Status proyek berhasil diperbarui menjadi "' . $newStatus . '" dan dicatat pada log #' . $nextLogId . '.'));
                exit;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = 'Gagal memperbarui status proyek: ' . $e->getMessage();
            }
        }
    }
}

// Ambil data lengkap reservasi
$reservasi = null;
$detailItems = [];
$notaList = [];
$logList = [];
$totalTagihan = 0.0;
$totalDibayar = 0.0;
$sisaTagihan = 0.0;

if ($idReservasi > 0) {
    try {
        $stmtRes = $pdo->prepare("
            SELECT
                r.id_reservasi,
                r.id_klien,
                r.tanggal_reservasi,
                r.status_saat_ini,
                k.nama_klien,
                k.email,
                k.nomor_telepon,
                k.alamat,
                COALESCE(se.skala_bisnis, me.skala_bisnis, le.skala_bisnis, 'Umum') AS skala_klien,
                se.jumlah_karyawan,
                me.nomor_npwp,
                le.nama_holding,
                le.kontak_legal
            FROM RESERVASI r
            INNER JOIN KLIEN k ON r.id_klien = k.id_klien
            LEFT JOIN SMALL_ENTERPRISE se ON k.id_klien = se.id_klien
            LEFT JOIN MEDIUM_ENTERPRISE me ON k.id_klien = me.id_klien
            LEFT JOIN LARGE_ENTERPRISE le ON k.id_klien = le.id_klien
            WHERE r.id_reservasi = :id
        ");
        $stmtRes->execute([':id' => $idReservasi]);
        $reservasi = $stmtRes->fetch() ?: null;

        if ($reservasi !== null) {
            // Rincian item layanan
            $stmtDetail = $pdo->prepare("
                SELECT
                    dr.no_item,
                    dr.id_layanan,
                    dr.harga_sepakat,
                    dr.brief_kebutuhan,
                    l.nama_layanan,
                    kl.nama_kategori
                FROM DETAIL_RESERVASI dr
                INNER JOIN LAYANAN l ON dr.id_layanan = l.id_layanan
                INNER JOIN KATEGORI_LAYANAN kl ON l.id_kategori = kl.id_kategori
                WHERE dr.id_reservasi = :id
                ORDER BY dr.no_item ASC
            ");
            $stmtDetail->execute([':id' => $idReservasi]);
            $detailItems = $stmtDetail->fetchAll();

            foreach ($detailItems as $item) {
                $totalTagihan += (float) $item['harga_sepakat'];
            }

            // Riwayat pembayaran
            $stmtNota = $pdo->prepare("
                SELECT no_nota, tanggal_bayar, jumlah_dibayar, bukti_transfer
                FROM NOTA_PEMBAYARAN
                WHERE id_reservasi = :id
                ORDER BY no_nota ASC
            ");
            $stmtNota->execute([':id' => $idReservasi]);
            $notaList = $stmtNota->fetchAll();

            foreach ($notaList as $nota) {
                $totalDibayar += (float) $nota['jumlah_dibayar'];
            }

            $sisaTagihan = max(0.0, round($totalTagihan - $totalDibayar, 2));

            // Timeline riwayat perubahan status
            $stmtLog = $pdo->prepare("
                SELECT id_log, status_perubahan, diubah_pada, diubah_oleh, catatan_perubahan
                FROM LOG_STATUS_RESERVASI
                WHERE id_reservasi = :id
                ORDER BY id_log ASC
            ");
            $stmtLog->execute([':id' => $idReservasi]);
            $logList = $stmtLog->fetchAll();
        }
    } catch (PDOException $e) {
        $errors[] = 'Gagal memuat detail reservasi: ' . $e->getMessage();
    }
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
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Detail Reservasi <?= $reservasi ? '#RSV-' . str_pad((string) $idReservasi, 2, '0', STR_PAD_LEFT) : '' ?> — Mixed by Salma</title>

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
    </style>
</head>
<body class="antialiased selection:bg-studio-accent selection:text-white">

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
                    <a href="admin.php"
                       class="hidden sm:inline-flex items-center gap-2 rounded-full border border-stone-300 bg-white px-4 py-2 text-xs font-bold text-studio-ink shadow-sm transition hover:border-studio-ink">
                        <i data-lucide="arrow-left" class="h-3.5 w-3.5"></i>
                        Kembali ke Admin
                    </a>
                    <a href="admin_logout.php"
                       class="hidden sm:inline-flex items-center gap-1.5 rounded-full border border-stone-300 bg-white px-4 py-2 text-xs font-bold text-stone-700 shadow-sm transition hover:border-red-300 hover:text-red-600">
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

            <div id="mobileMenu" class="hidden border-t border-stone-200/80 py-4 md:hidden">
                <div class="flex flex-col space-y-1">
                    <a href="admin.php" class="flex items-center gap-3 rounded-xl bg-white px-4 py-3 text-sm font-semibold text-studio-ink">Dashboard Admin</a>
                    <a href="admin_logout.php" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-red-600 hover:bg-white">Keluar Admin</a>
                </div>
            </div>
        </div>
    </header>

    <?php if ($reservasi === null): ?>
        <!-- Not Found State -->
        <main class="mx-auto max-w-3xl px-4 py-20 text-center sm:px-6">
            <div class="rounded-[2rem] border border-stone-200 bg-white p-10 shadow-soft">
                <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-stone-100 text-stone-500">
                    <i data-lucide="file-question" class="h-7 w-7"></i>
                </div>
                <h1 class="mt-5 text-2xl font-extrabold text-studio-ink">Reservasi Tidak Ditemukan</h1>
                <p class="mt-2 text-sm text-stone-500">
                    Data reservasi dengan ID tersebut tidak tersedia atau parameter <code class="rounded bg-stone-100 px-1.5 py-0.5 text-xs">?id=</code> belum dipilih.
                </p>
                <a href="admin.php"
                   class="mt-6 inline-flex items-center gap-2 rounded-full bg-studio-ink px-6 py-3 text-xs font-bold text-white transition hover:bg-studio-accent">
                    <i data-lucide="arrow-left" class="h-4 w-4"></i>
                    Kembali ke Dashboard Admin
                </a>
            </div>
        </main>
    <?php else: ?>
        <?php $statusBadge = getStatusBadgeMeta($reservasi['status_saat_ini']); ?>

        <!-- ==================== DETAIL HEADER ==================== -->
        <section class="border-b border-stone-200/80 bg-grid-pattern">
            <div class="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
                <a href="admin.php" class="inline-flex items-center gap-1.5 text-xs font-semibold text-stone-500 transition hover:text-studio-ink">
                    <i data-lucide="arrow-left" class="h-3.5 w-3.5"></i>
                    Kembali ke Dashboard Admin
                </a>

                <div class="mt-4 flex flex-col justify-between gap-6 lg:flex-row lg:items-end">
                    <div>
                        <div class="flex flex-wrap items-center gap-3">
                            <span class="font-mono text-sm font-extrabold text-studio-accent">
                                #RSV-<?= str_pad((string) $idReservasi, 2, '0', STR_PAD_LEFT) ?>
                            </span>
                            <span class="inline-flex items-center gap-1.5 rounded-full border px-3.5 py-1 text-xs font-bold <?= $statusBadge['class'] ?>">
                                <span class="h-2 w-2 rounded-full <?= $statusBadge['dot'] ?>"></span>
                                <?= htmlspecialchars($reservasi['status_saat_ini'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <span class="text-xs text-stone-500">
                                Dibuat: <?= formatTanggal($reservasi['tanggal_reservasi']) ?>
                            </span>
                        </div>

                        <h1 class="mt-2 text-3xl font-extrabold tracking-tight text-studio-ink sm:text-4xl">
                            <?= htmlspecialchars($reservasi['nama_klien'], ENT_QUOTES, 'UTF-8') ?>
                        </h1>
                        <p class="mt-1.5 text-sm text-stone-600">
                            <?= htmlspecialchars($reservasi['skala_klien'], ENT_QUOTES, 'UTF-8') ?>
                            &bull; <?= htmlspecialchars($reservasi['email'], ENT_QUOTES, 'UTF-8') ?>
                            &bull; <?= htmlspecialchars($reservasi['nomor_telepon'], ENT_QUOTES, 'UTF-8') ?>
                        </p>
                    </div>

                    <!-- Financial Summary Mini Cards -->
                    <div class="grid grid-cols-3 gap-3">
                        <div class="rounded-2xl border border-stone-200/90 bg-white px-4 py-3 shadow-sm">
                            <span class="block text-[10px] font-bold uppercase tracking-wider text-stone-400">Total Tagihan</span>
                            <span class="mt-1 block text-sm font-extrabold text-studio-ink sm:text-base"><?= formatRupiah($totalTagihan) ?></span>
                        </div>
                        <div class="rounded-2xl border border-stone-200/90 bg-white px-4 py-3 shadow-sm">
                            <span class="block text-[10px] font-bold uppercase tracking-wider text-stone-400">Sudah Dibayar</span>
                            <span class="mt-1 block text-sm font-extrabold text-emerald-700 sm:text-base"><?= formatRupiah($totalDibayar) ?></span>
                        </div>
                        <div class="rounded-2xl border border-stone-200/90 bg-white px-4 py-3 shadow-sm">
                            <span class="block text-[10px] font-bold uppercase tracking-wider text-stone-400">Sisa Tagihan</span>
                            <span class="mt-1 block text-sm font-extrabold <?= $sisaTagihan <= 0 ? 'text-emerald-700' : 'text-studio-accent' ?> sm:text-base">
                                <?= $sisaTagihan <= 0 ? 'Lunas' : formatRupiah($sisaTagihan) ?>
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ==================== MAIN CONTENT ==================== -->
        <main class="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8 lg:py-14">

            <?php if ($successMessage !== null): ?>
                <div class="mb-8 flex items-start gap-3 rounded-3xl border border-emerald-200 bg-emerald-50 p-5 text-sm text-emerald-900 shadow-sm">
                    <i data-lucide="check-circle-2" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600"></i>
                    <div>
                        <p class="font-extrabold">Berhasil Disimpan</p>
                        <p class="mt-0.5"><?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (!empty($errors)): ?>
                <div class="mb-8 rounded-3xl border border-red-200 bg-red-50 p-5 text-red-900 shadow-sm">
                    <div class="flex items-start gap-3">
                        <i data-lucide="alert-circle" class="mt-0.5 h-5 w-5 shrink-0 text-red-600"></i>
                        <div>
                            <p class="text-sm font-extrabold">Terjadi Kesalahan</p>
                            <ul class="mt-1.5 list-disc space-y-1 pl-4 text-xs sm:text-sm">
                                <?php foreach ($errors as $err): ?>
                                    <li><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="grid items-start gap-8 lg:grid-cols-12">

                <!-- LEFT COLUMN (7 cols): Rincian Layanan + Riwayat Nota + Timeline Log -->
                <div class="space-y-8 lg:col-span-7">

                    <!-- 1. Rincian Layanan (DETAIL_RESERVASI) -->
                    <section class="rounded-[2rem] border border-stone-200/90 bg-white p-6 shadow-card sm:p-8">
                        <div class="flex items-center justify-between border-b border-stone-100 pb-4">
                            <div>
                                <span class="text-[11px] font-bold uppercase tracking-widest text-studio-accent">Detail Proyek</span>
                                <h2 class="text-lg font-extrabold text-studio-ink sm:text-xl">Rincian Layanan &amp; Brief</h2>
                            </div>
                            <span class="rounded-full bg-studio-sand px-3 py-1 text-xs font-extrabold text-studio-accentDark">
                                <?= count($detailItems) ?> Item
                            </span>
                        </div>

                        <div class="mt-5 space-y-4">
                            <?php foreach ($detailItems as $item): ?>
                                <div class="rounded-2xl border border-stone-200/80 bg-studio-cream/60 p-5">
                                    <div class="flex flex-wrap items-start justify-between gap-3">
                                        <div class="flex items-start gap-3">
                                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-studio-ink font-mono text-xs font-extrabold text-white">
                                                <?= (int) $item['no_item'] ?>
                                            </span>
                                            <div>
                                                <span class="text-[11px] font-bold uppercase tracking-wider text-stone-400">
                                                    <?= htmlspecialchars($item['nama_kategori'], ENT_QUOTES, 'UTF-8') ?>
                                                </span>
                                                <h3 class="text-base font-extrabold text-studio-ink">
                                                    <?= htmlspecialchars($item['nama_layanan'], ENT_QUOTES, 'UTF-8') ?>
                                                </h3>
                                            </div>
                                        </div>
                                        <span class="text-base font-extrabold text-studio-ink">
                                            <?= formatRupiah($item['harga_sepakat']) ?>
                                        </span>
                                    </div>

                                    <div class="mt-4 rounded-xl border border-stone-200/70 bg-white p-3.5 text-xs leading-relaxed text-stone-700">
                                        <span class="mb-1 block text-[10px] font-bold uppercase tracking-wider text-stone-400">Brief Kebutuhan Klien</span>
                                        <?= nl2br(htmlspecialchars($item['brief_kebutuhan'], ENT_QUOTES, 'UTF-8')) ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <!-- Profil Alamat & Subclass Klien -->
                        <div class="mt-6 rounded-2xl border border-stone-100 bg-stone-50/70 p-4 text-xs text-stone-600">
                            <div class="font-bold text-studio-ink">Informasi Administrasi Klien</div>
                            <div class="mt-1.5 grid gap-1.5 sm:grid-cols-2">
                                <div><span class="text-stone-400">Alamat:</span> <?= htmlspecialchars($reservasi['alamat'], ENT_QUOTES, 'UTF-8') ?></div>
                                <?php if (!empty($reservasi['jumlah_karyawan'])): ?>
                                    <div><span class="text-stone-400">Jumlah Karyawan:</span> <?= (int) $reservasi['jumlah_karyawan'] ?> orang</div>
                                <?php elseif (!empty($reservasi['nomor_npwp'])): ?>
                                    <div><span class="text-stone-400">NPWP:</span> <?= htmlspecialchars($reservasi['nomor_npwp'], ENT_QUOTES, 'UTF-8') ?></div>
                                <?php elseif (!empty($reservasi['nama_holding'])): ?>
                                    <div><span class="text-stone-400">Holding:</span> <?= htmlspecialchars($reservasi['nama_holding'], ENT_QUOTES, 'UTF-8') ?> (Legal: <?= htmlspecialchars((string) $reservasi['kontak_legal'], ENT_QUOTES, 'UTF-8') ?>)</div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </section>

                    <!-- 2. Daftar Nota Pembayaran (NOTA_PEMBAYARAN) -->
                    <section class="rounded-[2rem] border border-stone-200/90 bg-white p-6 shadow-card sm:p-8">
                        <div class="flex items-center justify-between border-b border-stone-100 pb-4">
                            <div>
                                <span class="text-[11px] font-bold uppercase tracking-widest text-studio-accent">Riwayat Transaksi</span>
                                <h2 class="text-lg font-extrabold text-studio-ink sm:text-xl">Nota Pembayaran</h2>
                            </div>
                            <span class="rounded-full bg-stone-100 px-3 py-1 text-xs font-bold text-stone-600">
                                <?= count($notaList) ?> Nota
                            </span>
                        </div>

                        <?php if (empty($notaList)): ?>
                            <div class="mt-5 rounded-2xl border border-dashed border-stone-300 bg-studio-cream/50 p-6 text-center text-xs text-stone-500">
                                Belum ada bukti transfer yang tercatat untuk reservasi ini.
                            </div>
                        <?php else: ?>
                            <div class="mt-5 divide-y divide-stone-100">
                                <?php foreach ($notaList as $nota): ?>
                                    <div class="flex flex-col justify-between gap-3 py-4 first:pt-0 last:pb-0 sm:flex-row sm:items-center">
                                        <div class="flex items-start gap-3">
                                            <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-emerald-50 text-emerald-700">
                                                <i data-lucide="receipt" class="h-4 w-4"></i>
                                            </div>
                                            <div>
                                                <div class="text-sm font-extrabold text-studio-ink">
                                                    Nota #<?= (int) $nota['no_nota'] ?>
                                                    <span class="ml-2 font-bold text-emerald-700"><?= formatRupiah($nota['jumlah_dibayar']) ?></span>
                                                </div>
                                                <div class="mt-0.5 text-xs text-stone-500">
                                                    Tanggal bayar: <?= formatTanggal($nota['tanggal_bayar']) ?>
                                                </div>
                                            </div>
                                        </div>

                                        <a href="<?= htmlspecialchars($nota['bukti_transfer'], ENT_QUOTES, 'UTF-8') ?>"
                                           target="_blank"
                                           rel="noopener noreferrer"
                                           class="inline-flex items-center gap-1.5 self-start rounded-full border border-stone-200 bg-studio-cream px-3.5 py-1.5 text-xs font-bold text-studio-ink transition hover:border-studio-ink sm:self-auto">
                                            <i data-lucide="external-link" class="h-3.5 w-3.5 text-studio-accent"></i>
                                            Lihat Bukti
                                        </a>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </section>

                    <!-- 3. Timeline Riwayat Perubahan (LOG_STATUS_RESERVASI) -->
                    <section class="rounded-[2rem] border border-stone-200/90 bg-white p-6 shadow-card sm:p-8">
                        <div class="flex items-center justify-between border-b border-stone-100 pb-4">
                            <div>
                                <span class="text-[11px] font-bold uppercase tracking-widest text-studio-accent">Audit Trail</span>
                                <h2 class="text-lg font-extrabold text-studio-ink sm:text-xl">Timeline Riwayat Perubahan</h2>
                            </div>
                            <span class="font-mono text-xs font-semibold text-stone-400">LOG_STATUS_RESERVASI</span>
                        </div>

                        <?php if (empty($logList)): ?>
                            <p class="mt-5 text-xs text-stone-500">Belum ada catatan riwayat perubahan status.</p>
                        <?php else: ?>
                            <ol class="relative mt-6 ml-3 border-l-2 border-stone-200 space-y-6">
                                <?php foreach ($logList as $idx => $log): ?>
                                    <?php
                                        $logMeta = getStatusBadgeMeta($log['status_perubahan']);
                                        $isLast = ($idx === count($logList) - 1);
                                    ?>
                                    <li class="ml-6">
                                        <span class="absolute -left-[9px] flex h-4 w-4 items-center justify-center rounded-full ring-4 ring-white <?= $logMeta['dot'] ?>"></span>
                                        <div class="rounded-2xl border <?= $isLast ? 'border-stone-300 bg-studio-cream/70' : 'border-stone-100 bg-white' ?> p-4">
                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                <div class="flex items-center gap-2">
                                                    <span class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-bold <?= $logMeta['class'] ?>">
                                                        <?= htmlspecialchars($log['status_perubahan'], ENT_QUOTES, 'UTF-8') ?>
                                                    </span>
                                                    <span class="font-mono text-[11px] font-semibold text-stone-400">Log #<?= (int) $log['id_log'] ?></span>
                                                </div>
                                                <time class="text-[11px] font-medium text-stone-500">
                                                    <?= formatTanggal($log['diubah_pada']) ?>
                                                </time>
                                            </div>

                                            <?php if (!empty($log['catatan_perubahan'])): ?>
                                                <p class="mt-2 text-xs leading-relaxed text-stone-700">
                                                    <?= htmlspecialchars($log['catatan_perubahan'], ENT_QUOTES, 'UTF-8') ?>
                                                </p>
                                            <?php endif; ?>

                                            <div class="mt-2 flex items-center gap-1.5 text-[11px] font-semibold text-stone-500">
                                                <i data-lucide="user-check" class="h-3.5 w-3.5 text-stone-400"></i>
                                                Oleh: <?= htmlspecialchars($log['diubah_oleh'], ENT_QUOTES, 'UTF-8') ?>
                                            </div>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        <?php endif; ?>
                    </section>
                </div>

                <!-- RIGHT COLUMN (5 cols): Status Pembayaran Klien & Update Status -->
                <aside class="space-y-8 lg:sticky lg:top-28 lg:col-span-5">

                    <!-- Ringkasan Status Pembayaran dari Klien -->
                    <section class="overflow-hidden rounded-[2rem] border border-stone-200/90 bg-white shadow-soft">
                        <div class="bg-studio-ink p-6 text-white">
                            <span class="text-[11px] font-bold uppercase tracking-widest text-amber-300">Status Tagihan</span>
                            <h2 class="mt-1 text-xl font-extrabold tracking-tight">Verifikasi Pembayaran Klien</h2>
                            <p class="mt-1 text-xs text-stone-300">
                                Bukti transfer diunggah langsung oleh klien melalui portal pembayaran mereka dan tampil pada bagian Nota Pembayaran.
                            </p>
                        </div>

                        <div class="p-6 space-y-3 text-xs">
                            <div class="flex items-center justify-between rounded-2xl bg-studio-cream px-4 py-3">
                                <span class="font-semibold text-stone-500">Total Tagihan</span>
                                <span class="font-extrabold text-studio-ink"><?= formatRupiah($totalTagihan) ?></span>
                            </div>
                            <div class="flex items-center justify-between rounded-2xl bg-emerald-50/70 px-4 py-3">
                                <span class="font-semibold text-emerald-800">Sudah Dibayar Klien</span>
                                <span class="font-extrabold text-emerald-700"><?= formatRupiah($totalDibayar) ?></span>
                            </div>
                            <div class="flex items-center justify-between rounded-2xl border <?= $sisaTagihan <= 0 ? 'border-emerald-200 bg-emerald-50' : 'border-amber-200/80 bg-amber-50/70' ?> px-4 py-3">
                                <span class="font-bold <?= $sisaTagihan <= 0 ? 'text-emerald-900' : 'text-amber-900' ?>">Sisa Tagihan</span>
                                <span class="text-sm font-extrabold <?= $sisaTagihan <= 0 ? 'text-emerald-700' : 'text-studio-accent' ?>">
                                    <?= $sisaTagihan <= 0 ? 'Lunas' : formatRupiah($sisaTagihan) ?>
                                </span>
                            </div>
                        </div>
                    </section>

                    <!-- Form Update Status Proyek (Admin Action) -->
                    <section class="rounded-[2rem] border border-stone-200/90 bg-white p-6 shadow-card">
                        <div class="border-b border-stone-100 pb-3">
                            <span class="text-[11px] font-bold uppercase tracking-widest text-studio-accent">Kontrol Admin</span>
                            <h3 class="text-base font-extrabold text-studio-ink">Perbarui Status Proyek</h3>
                        </div>

                        <form method="POST" action="detail_reservasi.php?id=<?= $idReservasi ?>" class="mt-4 space-y-4">
                            <input type="hidden" name="action" value="update_status">
                            <input type="hidden" name="id_reservasi" value="<?= $idReservasi ?>">

                            <div>
                                <label for="status_baru" class="block text-xs font-bold uppercase tracking-wider text-stone-600">Status Baru</label>
                                <select id="status_baru" name="status_baru"
                                        class="mt-1.5 w-full rounded-2xl border border-stone-200 bg-studio-cream/50 px-4 py-2.5 text-sm font-semibold text-studio-ink outline-none focus:border-studio-accent focus:bg-white">
                                    <?php foreach ($allowedStatuses as $st): ?>
                                        <option value="<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>"
                                            <?= $reservasi['status_saat_ini'] === $st ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div>
                                <label for="diubah_oleh" class="block text-xs font-bold uppercase tracking-wider text-stone-600">Diubah Oleh</label>
                                <input type="text" id="diubah_oleh" name="diubah_oleh" value="Project Manager" maxlength="100" required
                                       class="mt-1.5 w-full rounded-2xl border border-stone-200 bg-studio-cream/50 px-4 py-2.5 text-sm text-studio-ink outline-none focus:border-studio-accent focus:bg-white">
                            </div>

                            <div>
                                <label for="catatan_perubahan" class="block text-xs font-bold uppercase tracking-wider text-stone-600">Catatan Perubahan</label>
                                <textarea id="catatan_perubahan" name="catatan_perubahan" rows="2" required
                                          placeholder="Contoh: Pembayaran terverifikasi, masuk tahap produksi..."
                                          class="mt-1.5 w-full rounded-2xl border border-stone-200 bg-studio-cream/50 p-3 text-sm text-studio-ink outline-none focus:border-studio-accent focus:bg-white"></textarea>
                            </div>

                            <button type="submit"
                                    class="inline-flex w-full items-center justify-center gap-2 rounded-full border border-stone-300 bg-white px-5 py-2.5 text-xs font-extrabold text-studio-ink transition hover:border-studio-ink hover:bg-stone-50">
                                <i data-lucide="refresh-cw" class="h-3.5 w-3.5 text-studio-accent"></i>
                                Update Status &amp; Catat Log
                            </button>
                        </form>
                    </section>

                    <!-- Hapus Reservasi (Admin Action -> submits to admin.php) -->
                    <section class="rounded-[2rem] border border-rose-200/80 bg-rose-50/40 p-6 shadow-card">
                        <div class="border-b border-rose-200/60 pb-3">
                            <span class="text-[11px] font-bold uppercase tracking-widest text-rose-600">Zona Berbahaya</span>
                            <h3 class="text-base font-extrabold text-studio-ink">Hapus Reservasi</h3>
                        </div>
                        <p class="mt-3 text-xs leading-relaxed text-stone-600">
                            Menghapus reservasi ini akan menghapus seluruh item layanan, nota &amp; file bukti pembayaran, serta log status secara permanen dan langsung menyinkronkan tampilan <strong>Draft</strong> klien.
                        </p>
                        <form method="POST"
                              action="admin.php"
                              class="mt-4"
                              onsubmit="return confirm('Hapus permanen reservasi #RSV-<?= str_pad((string) $idReservasi, 2, '0', STR_PAD_LEFT) ?> milik <?= htmlspecialchars(addslashes($reservasi['nama_klien']), ENT_QUOTES, 'UTF-8') ?>? Tindakan ini tidak dapat dibatalkan.');">
                            <input type="hidden" name="action" value="delete_reservasi">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($adminCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="id_reservasi" value="<?= $idReservasi ?>">
                            <button type="submit"
                                    class="inline-flex w-full items-center justify-center gap-2 rounded-full border border-rose-300 bg-white px-5 py-2.5 text-xs font-extrabold text-rose-700 transition hover:bg-rose-600 hover:text-white hover:border-rose-600">
                                <i data-lucide="trash-2" class="h-3.5 w-3.5"></i>
                                Hapus Reservasi Ini
                            </button>
                        </form>
                    </section>

                </aside>
            </div>
        </main>
    <?php endif; ?>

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
