<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';

// Wajib login klien: hanya klien pemilik reservasi yang bisa melihat detail & upload bukti bayar
$loggedSessionClient = requireClientAuth('reservasi.php');
$loggedKlienId = (int) $loggedSessionClient['id_klien'];

$idReservasi = 0;
if (isset($_GET['id']) && ctype_digit((string) $_GET['id'])) {
    $idReservasi = (int) $_GET['id'];
} elseif (isset($_POST['id_reservasi']) && ctype_digit((string) $_POST['id_reservasi'])) {
    $idReservasi = (int) $_POST['id_reservasi'];
}

$errors = [];
$successMessage = null;

// Ambil flash message hasil redirect (Post/Redirect/Get) agar refresh tidak memicu upload ulang
if ($idReservasi > 0 && isset($_SESSION['pembayaran_flash'][$idReservasi]) && is_array($_SESSION['pembayaran_flash'][$idReservasi])) {
    $flash = $_SESSION['pembayaran_flash'][$idReservasi];
    unset($_SESSION['pembayaran_flash'][$idReservasi]);
    $successMessage = $flash['success'] ?? null;
    $errors = is_array($flash['errors'] ?? null) ? $flash['errors'] : [];
}

// Proses Upload Bukti Transfer oleh Klien
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $idReservasi > 0) {
    $postedToken = (string) ($_POST['upload_token'] ?? '');
    if (
        $postedToken === ''
        || !isset($_SESSION['pembayaran_upload_tokens'][$postedToken])
        || $_SESSION['pembayaran_upload_tokens'][$postedToken] !== $idReservasi
    ) {
        $_SESSION['pembayaran_flash'][$idReservasi] = [
            'success' => null,
            'errors'  => ['Permintaan upload tidak valid atau bukti transfer sudah diproses sebelumnya.'],
        ];
        header('Location: pembayaran.php?id=' . $idReservasi, true, 303);
        exit;
    }
    // Token sekali pakai: langsung hanguskan sebelum memproses upload
    unset($_SESSION['pembayaran_upload_tokens'][$postedToken]);

    $rawJumlah = trim((string) ($_POST['jumlah_dibayar'] ?? ''));
    $jumlahDibayar = is_numeric($rawJumlah) ? round((float) $rawJumlah, 2) : 0.0;

    if ($jumlahDibayar <= 0) {
        $errors[] = 'Jumlah pembayaran harus lebih besar dari Rp 0.';
    }

    if (!isset($_FILES['bukti_transfer']) || $_FILES['bukti_transfer']['error'] === UPLOAD_ERR_NO_FILE) {
        $errors[] = 'Silakan pilih file bukti transfer untuk diunggah.';
    } elseif ($_FILES['bukti_transfer']['error'] !== UPLOAD_ERR_OK) {
        $errors[] = 'Terjadi kesalahan saat mengunggah file (kode error: ' . (int) $_FILES['bukti_transfer']['error'] . ').';
    }

    $safeExt = '';
    $tmpFile = '';
    if (empty($errors)) {
        $file = $_FILES['bukti_transfer'];
        $tmpFile = $file['tmp_name'];
        $maxBytes = 5 * 1024 * 1024; // 5 MB

        if ($file['size'] <= 0 || $file['size'] > $maxBytes) {
            $errors[] = 'Ukuran file bukti transfer maksimal 5 MB.';
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
        if (!in_array($ext, $allowedExt, true)) {
            $errors[] = 'Format file harus JPG, JPEG, PNG, WEBP, atau PDF.';
        } else {
            $safeExt = $ext;
        }

        if (empty($errors) && function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = $finfo ? finfo_file($finfo, $tmpFile) : '';
            if ($finfo) {
                finfo_close($finfo);
            }
            $allowedMimes = [
                'image/jpeg',
                'image/png',
                'image/webp',
                'application/pdf',
            ];
            if ($mime !== '' && !in_array($mime, $allowedMimes, true)) {
                $errors[] = 'Tipe MIME file tidak valid (' . $mime . '). Hanya gambar (JPG/PNG/WEBP) atau PDF yang diizinkan.';
            }
        }
    }

    if (empty($errors)) {
        $movedFilePath = null;
        try {
            $pdo->beginTransaction();

            // Kunci tabel NOTA_PEMBAYARAN agar sisa tagihan dan no_nota aman dari race condition
            $pdo->exec('LOCK TABLE NOTA_PEMBAYARAN IN SHARE ROW EXCLUSIVE MODE');

            // Validasi kepemilikan: pastikan reservasi ini benar-benar milik klien yang sedang login
            $stmtCheckOwner = $pdo->prepare('
                SELECT id_reservasi, status_saat_ini
                FROM RESERVASI
                WHERE id_reservasi = :id
                  AND id_klien = :id_klien
                LIMIT 1
            ');
            $stmtCheckOwner->execute([
                ':id'       => $idReservasi,
                ':id_klien' => $loggedKlienId,
            ]);
            $ownedRes = $stmtCheckOwner->fetch();

            if (!$ownedRes) {
                throw new RuntimeException('Reservasi tidak ditemukan atau bukan milik bisnis Anda.');
            }
            if ($ownedRes['status_saat_ini'] === 'Cancelled') {
                throw new RuntimeException('Reservasi yang telah dibatalkan tidak dapat menerima pembayaran.');
            }

            // Hitung total tagihan dan total yang sudah dibayar
            $stmtTotalTagihan = $pdo->prepare('SELECT COALESCE(SUM(harga_sepakat), 0) FROM DETAIL_RESERVASI WHERE id_reservasi = :id');
            $stmtTotalTagihan->execute([':id' => $idReservasi]);
            $totalTagihanTx = round((float) $stmtTotalTagihan->fetchColumn(), 2);

            $stmtTotalBayar = $pdo->prepare('SELECT COALESCE(SUM(jumlah_dibayar), 0) FROM NOTA_PEMBAYARAN WHERE id_reservasi = :id');
            $stmtTotalBayar->execute([':id' => $idReservasi]);
            $totalDibayarTx = round((float) $stmtTotalBayar->fetchColumn(), 2);

            $sisaTagihanTx = round($totalTagihanTx - $totalDibayarTx, 2);

            if ($sisaTagihanTx <= 0) {
                throw new RuntimeException('Tagihan untuk reservasi ini sudah lunas.');
            }

            if ($jumlahDibayar > $sisaTagihanTx) {
                throw new RuntimeException(
                    'Nominal pembayaran (Rp ' . number_format($jumlahDibayar, 0, ',', '.') .
                    ') melebihi sisa tagihan saat ini (Rp ' . number_format($sisaTagihanTx, 0, ',', '.') . ').'
                );
            }

            // Generate no_nota berikutnya untuk id_reservasi ini
            $stmtNextNota = $pdo->prepare('SELECT COALESCE(MAX(no_nota), 0) + 1 FROM NOTA_PEMBAYARAN WHERE id_reservasi = :id');
            $stmtNextNota->execute([':id' => $idReservasi]);
            $noNota = (int) $stmtNextNota->fetchColumn();

            // Pastikan folder uploads/receipts tersedia
            $uploadDir = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'receipts';
            if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true)) {
                throw new RuntimeException('Gagal membuat direktori uploads/receipts/.');
            }

            $randomSuffix = bin2hex(random_bytes(4));
            $fileName = sprintf('RSV%02d_NOTA%02d_%s_%s.%s', $idReservasi, $noNota, date('YmdHis'), $randomSuffix, $safeExt);
            $destPath = $uploadDir . DIRECTORY_SEPARATOR . $fileName;
            $relativePath = 'uploads/receipts/' . $fileName;

            if (!move_uploaded_file($tmpFile, $destPath)) {
                throw new RuntimeException('Gagal memindahkan file bukti transfer ke folder uploads/receipts/.');
            }
            $movedFilePath = $destPath;

            // Insert ke NOTA_PEMBAYARAN
            $stmtInsertNota = $pdo->prepare('
                INSERT INTO NOTA_PEMBAYARAN (id_reservasi, no_nota, tanggal_bayar, jumlah_dibayar, bukti_transfer)
                VALUES (:id_reservasi, :no_nota, CURRENT_TIMESTAMP, :jumlah_dibayar, :bukti_transfer)
            ');
            $stmtInsertNota->execute([
                ':id_reservasi'   => $idReservasi,
                ':no_nota'        => $noNota,
                ':jumlah_dibayar' => $jumlahDibayar,
                ':bukti_transfer' => $relativePath,
            ]);

            $pdo->commit();
            $successMessage = 'Bukti transfer Nota #' . $noNota . ' sebesar Rp ' . number_format($jumlahDibayar, 0, ',', '.') . ' berhasil diunggah dan tercatat.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($movedFilePath !== null && is_file($movedFilePath)) {
                @unlink($movedFilePath);
            }
            $errors[] = $e->getMessage();
        }
    }

    // Terapkan pola Post/Redirect/Get agar refresh browser tidak mengulang upload POST
    $_SESSION['pembayaran_flash'][$idReservasi] = [
        'success' => $successMessage,
        'errors'  => $errors,
    ];
    header('Location: pembayaran.php?id=' . $idReservasi, true, 303);
    exit;
}

// Ambil data reservasi HANYA jika milik klien yang sedang login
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
                COALESCE(se.skala_bisnis, me.skala_bisnis, le.skala_bisnis, 'Umum') AS skala_klien
            FROM RESERVASI r
            INNER JOIN KLIEN k ON r.id_klien = k.id_klien
            LEFT JOIN SMALL_ENTERPRISE se ON k.id_klien = se.id_klien
            LEFT JOIN MEDIUM_ENTERPRISE me ON k.id_klien = me.id_klien
            LEFT JOIN LARGE_ENTERPRISE le ON k.id_klien = le.id_klien
            WHERE r.id_reservasi = :id
              AND r.id_klien = :id_klien
            LIMIT 1
        ");
        $stmtRes->execute([
            ':id'       => $idReservasi,
            ':id_klien' => $loggedKlienId,
        ]);
        $reservasi = $stmtRes->fetch() ?: null;

        if ($reservasi !== null) {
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
        $errors[] = 'Gagal memuat detail reservasi Anda: ' . $e->getMessage();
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
        'Draft' => ['class' => 'bg-stone-100 text-stone-700 border-stone-200', 'dot' => 'bg-stone-400'],
        'Pending' => ['class' => 'bg-amber-50 text-amber-800 border-amber-200/90', 'dot' => 'bg-amber-500'],
        'Approved' => ['class' => 'bg-sky-50 text-sky-800 border-sky-200/90', 'dot' => 'bg-sky-500'],
        'In Progress' => ['class' => 'bg-indigo-50 text-indigo-800 border-indigo-200/90', 'dot' => 'bg-indigo-500'],
        'Completed' => ['class' => 'bg-emerald-50 text-emerald-800 border-emerald-200/90', 'dot' => 'bg-emerald-500'],
        'Cancelled' => ['class' => 'bg-rose-50 text-rose-800 border-rose-200/90', 'dot' => 'bg-rose-500'],
        default => ['class' => 'bg-stone-100 text-stone-700 border-stone-200', 'dot' => 'bg-stone-500'],
    };
}
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pembayaran &amp; Detail Proyek <?= $reservasi ? '#RSV-' . str_pad((string) $idReservasi, 2, '0', STR_PAD_LEFT) : '' ?> — Mixed by Salma</title>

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
                        'card': '0 4px 24px -6px rgba(20, 20, 19, 0.06)',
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
<body class="antialiased selection:bg-studio-accent selection:text-white">

    <!-- ==================== NAVBAR KLIEN ==================== -->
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
                       class="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-stone-600 transition hover:bg-stone-100 hover:text-studio-ink">
                        <i data-lucide="calendar-plus" class="h-4 w-4 text-stone-400"></i>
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
                        <i data-lucide="x" id="iconMenuClose" class="hidden h-5 w-5"></i>
                    </button>
                </div>
            </div>

            <div id="mobileMenu" class="hidden border-t border-stone-200/80 py-4 md:hidden">
                <div class="flex flex-col space-y-1">
                    <a href="index.php#katalog" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-stone-700 hover:bg-white">
                        <i data-lucide="layout-grid" class="h-4 w-4 text-stone-500"></i>
                        Katalog Layanan
                    </a>
                    <a href="reservasi.php" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-stone-700 hover:bg-white">
                        <i data-lucide="calendar-plus" class="h-4 w-4 text-stone-500"></i>
                        Buat Reservasi
                    </a>
                    <a href="draft.php" class="flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium text-stone-700 hover:bg-white">
                        <i data-lucide="scroll-text" class="h-4 w-4 text-stone-500"></i>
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

    <?php if ($reservasi === null): ?>
        <main class="mx-auto max-w-3xl px-4 py-20 text-center sm:px-6">
            <div class="rounded-[2rem] border border-stone-200 bg-white p-10 shadow-soft">
                <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-stone-100 text-stone-500">
                    <i data-lucide="shield-alert" class="h-7 w-7 text-studio-accent"></i>
                </div>
                <h1 class="mt-5 text-2xl font-extrabold text-studio-ink">Reservasi Tidak Ditemukan</h1>
                <p class="mt-2 text-sm text-stone-500">
                    Reservasi tersebut tidak tersedia atau tidak terdaftar di bawah akun bisnis Anda.
                </p>
                <a href="reservasi.php#riwayat-saya"
                   class="mt-6 inline-flex items-center gap-2 rounded-full bg-studio-ink px-6 py-3 text-xs font-bold text-white transition hover:bg-studio-accent">
                    <i data-lucide="arrow-left" class="h-4 w-4"></i>
                    Kembali ke Reservasi Anda
                </a>
            </div>
        </main>
    <?php else: ?>
        <?php $statusBadge = getStatusBadgeMeta($reservasi['status_saat_ini']); ?>

        <!-- ==================== HEADER DETAIL ==================== -->
        <section class="border-b border-stone-200/80 bg-grid-pattern">
            <div class="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
                <a href="reservasi.php#riwayat-saya" class="inline-flex items-center gap-1.5 text-xs font-semibold text-stone-500 transition hover:text-studio-ink">
                    <i data-lucide="arrow-left" class="h-3.5 w-3.5"></i>
                    Kembali ke Riwayat Reservasi Anda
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
                                Diajukan: <?= formatTanggal($reservasi['tanggal_reservasi']) ?>
                            </span>
                        </div>

                        <h1 class="mt-2 text-3xl font-extrabold tracking-tight text-studio-ink sm:text-4xl">
                            Detail &amp; Pembayaran Proyek
                        </h1>
                        <p class="mt-1.5 text-sm text-stone-600">
                            Bisnis: <strong class="text-studio-ink"><?= htmlspecialchars($reservasi['nama_klien'], ENT_QUOTES, 'UTF-8') ?></strong>
                            (<?= htmlspecialchars($reservasi['skala_klien'], ENT_QUOTES, 'UTF-8') ?>)
                        </p>
                    </div>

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

        <main class="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8 lg:py-14">

            <?php if ($successMessage !== null): ?>
                <div class="mb-8 flex items-start gap-3 rounded-3xl border border-emerald-200 bg-emerald-50 p-5 text-sm text-emerald-900 shadow-sm">
                    <i data-lucide="check-circle-2" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600"></i>
                    <div>
                        <p class="font-extrabold">Bukti Pembayaran Berhasil Diunggah</p>
                        <p class="mt-0.5"><?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (!empty($errors)): ?>
                <div class="mb-8 rounded-3xl border border-red-200 bg-red-50 p-5 text-red-900 shadow-sm">
                    <div class="flex items-start gap-3">
                        <i data-lucide="alert-circle" class="mt-0.5 h-5 w-5 shrink-0 text-red-600"></i>
                        <div>
                            <p class="text-sm font-extrabold">Gagal Mengunggah Pembayaran</p>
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

                <!-- LEFT (7 cols): Rincian Layanan, Nota Pembayaran, Timeline Progres -->
                <div class="space-y-8 lg:col-span-7">

                    <!-- Rincian Layanan -->
                    <section class="rounded-[2rem] border border-stone-200/90 bg-white p-6 shadow-card sm:p-8">
                        <div class="flex items-center justify-between border-b border-stone-100 pb-4">
                            <div>
                                <span class="text-[11px] font-bold uppercase tracking-widest text-studio-accent">Item Pesanan</span>
                                <h2 class="text-lg font-extrabold text-studio-ink sm:text-xl">Rincian Layanan &amp; Brief Anda</h2>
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
                                        <span class="mb-1 block text-[10px] font-bold uppercase tracking-wider text-stone-400">Brief Kebutuhan</span>
                                        <?= nl2br(htmlspecialchars($item['brief_kebutuhan'], ENT_QUOTES, 'UTF-8')) ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <!-- Daftar Nota Pembayaran -->
                    <section class="rounded-[2rem] border border-stone-200/90 bg-white p-6 shadow-card sm:p-8">
                        <div class="flex items-center justify-between border-b border-stone-100 pb-4">
                            <div>
                                <span class="text-[11px] font-bold uppercase tracking-widest text-studio-accent">Riwayat Pembayaran</span>
                                <h2 class="text-lg font-extrabold text-studio-ink sm:text-xl">Nota Pembayaran Anda</h2>
                            </div>
                            <span class="rounded-full bg-stone-100 px-3 py-1 text-xs font-bold text-stone-600">
                                <?= count($notaList) ?> Nota
                            </span>
                        </div>

                        <?php if (empty($notaList)): ?>
                            <div class="mt-5 rounded-2xl border border-dashed border-stone-300 bg-studio-cream/50 p-6 text-center text-xs text-stone-500">
                                Anda belum mengunggah bukti pembayaran untuk reservasi ini.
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

                    <!-- Timeline Progres -->
                    <section class="rounded-[2rem] border border-stone-200/90 bg-white p-6 shadow-card sm:p-8">
                        <div class="flex items-center justify-between border-b border-stone-100 pb-4">
                            <div>
                                <span class="text-[11px] font-bold uppercase tracking-widest text-studio-accent">Progres Studio</span>
                                <h2 class="text-lg font-extrabold text-studio-ink sm:text-xl">Timeline Status Proyek</h2>
                            </div>
                        </div>

                        <?php if (empty($logList)): ?>
                            <p class="mt-5 text-xs text-stone-500">Belum ada pembaruan status.</p>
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
                                                <span class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-bold <?= $logMeta['class'] ?>">
                                                    <?= htmlspecialchars($log['status_perubahan'], ENT_QUOTES, 'UTF-8') ?>
                                                </span>
                                                <time class="text-[11px] font-medium text-stone-500">
                                                    <?= formatTanggal($log['diubah_pada']) ?>
                                                </time>
                                            </div>
                                            <?php if (!empty($log['catatan_perubahan'])): ?>
                                                <p class="mt-2 text-xs leading-relaxed text-stone-700">
                                                    <?= htmlspecialchars($log['catatan_perubahan'], ENT_QUOTES, 'UTF-8') ?>
                                                </p>
                                            <?php endif; ?>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        <?php endif; ?>
                    </section>
                </div>

                <!-- RIGHT (5 cols): Form Upload Bukti Transfer oleh Klien -->
                <aside class="lg:sticky lg:top-28 lg:col-span-5">
                    <section class="overflow-hidden rounded-[2rem] border border-stone-200/90 bg-white shadow-soft">
                        <div class="bg-studio-ink p-6 text-white">
                            <span class="text-[11px] font-bold uppercase tracking-widest text-amber-300">Konfirmasi Pembayaran</span>
                            <h2 class="mt-1 text-xl font-extrabold tracking-tight">Upload Bukti Transfer</h2>
                            <p class="mt-1 text-xs text-stone-300">
                                Unggah bukti transfer DP atau pelunasan Anda agar tim Mixed by Salma dapat memverifikasi dan memulai pengerjaan.
                            </p>
                        </div>

                        <div class="p-6">
                            <?php if ($reservasi['status_saat_ini'] === 'Cancelled'): ?>
                                <div class="rounded-2xl border border-rose-200 bg-rose-50 p-5 text-center text-xs text-rose-800">
                                    Reservasi ini berstatus <strong>Cancelled</strong> dan tidak menerima pembayaran.
                                </div>
                            <?php elseif ($sisaTagihan <= 0): ?>
                                <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-5 text-center">
                                    <div class="mx-auto flex h-11 w-11 items-center justify-center rounded-2xl bg-emerald-600 text-white">
                                        <i data-lucide="badge-check" class="h-6 w-6"></i>
                                    </div>
                                    <h3 class="mt-3 text-base font-extrabold text-emerald-950">Tagihan Anda Sudah Lunas</h3>
                                    <p class="mt-1 text-xs text-emerald-800">
                                        Total tagihan <?= formatRupiah($totalTagihan) ?> telah terbayar penuh.
                                    </p>
                                </div>
                            <?php else: ?>
                                <div class="mb-5 flex items-center justify-between rounded-2xl border border-amber-200/80 bg-amber-50/70 px-4 py-3 text-xs">
                                    <span class="font-bold text-amber-900">Sisa Tagihan Anda</span>
                                    <span class="text-sm font-extrabold text-studio-accent"><?= formatRupiah($sisaTagihan) ?></span>
                                </div>

                                <?php
                                    $uploadToken = bin2hex(random_bytes(16));
                                    if (!isset($_SESSION['pembayaran_upload_tokens']) || !is_array($_SESSION['pembayaran_upload_tokens'])) {
                                        $_SESSION['pembayaran_upload_tokens'] = [];
                                    }
                                    if (count($_SESSION['pembayaran_upload_tokens']) >= 20) {
                                        $_SESSION['pembayaran_upload_tokens'] = array_slice($_SESSION['pembayaran_upload_tokens'], -19, null, true);
                                    }
                                    $_SESSION['pembayaran_upload_tokens'][$uploadToken] = $idReservasi;
                                ?>
                                <form method="POST" action="pembayaran.php?id=<?= $idReservasi ?>" enctype="multipart/form-data" class="space-y-4">
                                    <input type="hidden" name="id_reservasi" value="<?= $idReservasi ?>">
                                    <input type="hidden" name="upload_token" value="<?= htmlspecialchars($uploadToken, ENT_QUOTES, 'UTF-8') ?>">

                                    <div>
                                        <div class="flex items-center justify-between">
                                            <label for="jumlah_dibayar" class="block text-xs font-bold uppercase tracking-wider text-stone-600">
                                                Jumlah Ditransfer (Rp) <span class="text-studio-accent">*</span>
                                            </label>
                                            <div class="flex gap-1.5">
                                                <button type="button"
                                                        onclick="document.getElementById('jumlah_dibayar').value = '<?= (int) round($sisaTagihan * 0.5) ?>'"
                                                        class="rounded-full bg-stone-100 px-2.5 py-0.5 text-[10px] font-bold text-stone-600 hover:bg-stone-200">
                                                    50%
                                                </button>
                                                <button type="button"
                                                        onclick="document.getElementById('jumlah_dibayar').value = '<?= (int) round($sisaTagihan) ?>'"
                                                        class="rounded-full bg-stone-100 px-2.5 py-0.5 text-[10px] font-bold text-stone-600 hover:bg-stone-200">
                                                    Lunasi
                                                </button>
                                            </div>
                                        </div>
                                        <input type="number"
                                               id="jumlah_dibayar"
                                               name="jumlah_dibayar"
                                               min="1"
                                               max="<?= htmlspecialchars((string) $sisaTagihan, ENT_QUOTES, 'UTF-8') ?>"
                                               step="any"
                                               required
                                               placeholder="Maksimal <?= (int) $sisaTagihan ?>"
                                               class="mt-2 w-full rounded-2xl border border-stone-200 bg-studio-cream/50 px-4 py-3 text-sm font-bold text-studio-ink outline-none transition focus:border-studio-accent focus:bg-white focus:ring-2 focus:ring-orange-100">
                                        <p class="mt-1 text-[11px] text-stone-400">Tidak boleh melebihi sisa tagihan (<?= formatRupiah($sisaTagihan) ?>).</p>
                                    </div>

                                    <div>
                                        <label for="bukti_transfer" class="block text-xs font-bold uppercase tracking-wider text-stone-600">
                                            File Bukti Transfer <span class="text-studio-accent">*</span>
                                        </label>
                                        <input type="file"
                                               id="bukti_transfer"
                                               name="bukti_transfer"
                                               accept=".jpg,.jpeg,.png,.webp,.pdf"
                                               required
                                               class="mt-2 block w-full cursor-pointer rounded-2xl border border-dashed border-stone-300 bg-studio-cream/50 p-3 text-xs text-stone-600 file:mr-3 file:rounded-full file:border-0 file:bg-studio-ink file:px-4 file:py-2 file:text-xs file:font-bold file:text-white hover:file:bg-studio-accent">
                                        <p class="mt-1 text-[11px] text-stone-400">Format: JPG, PNG, WEBP, atau PDF (Maks. 5 MB).</p>
                                    </div>

                                    <button type="submit"
                                            class="inline-flex w-full items-center justify-center gap-2 rounded-full bg-studio-ink px-6 py-3.5 text-sm font-extrabold text-white shadow-soft transition hover:bg-studio-accent">
                                        <i data-lucide="upload" class="h-4 w-4"></i>
                                        Kirim Bukti Pembayaran
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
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
                    <a href="index.php#katalog" class="hover:text-white transition">Katalog</a>
                    <a href="reservasi.php" class="hover:text-white transition">Buat Reservasi</a>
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
    </script>
</body>
</html>
