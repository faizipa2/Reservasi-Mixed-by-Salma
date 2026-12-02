<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Kredensial Admin Studio Mixed by Salma (ubah sesuai kebutuhan produksi)
// Default username: admin | Default password: salma2026
define('ADMIN_USERNAME', 'admin');
define('ADMIN_PASSWORD_HASH', '$2y$10$dnoUQKDwaErkv56XjBGRgesma9uTv7cVt4iWHXlJ4RlZrLFRTBY6u');

/**
 * Cek apakah sesi klien sedang login.
 */
function isClientLoggedIn(): bool
{
    return isset($_SESSION['klien'])
        && is_array($_SESSION['klien'])
        && !empty($_SESSION['klien']['id_klien']);
}

/**
 * Ambil data sesi klien yang sedang login.
 */
function getLoggedInClient(): ?array
{
    return isClientLoggedIn() ? $_SESSION['klien'] : null;
}

/**
 * Simpan identitas klien ke dalam sesi.
 */
function loginClientSession(array $klien): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $_SESSION['klien'] = [
        'id_klien'     => (int) $klien['id_klien'],
        'nama_klien'   => (string) $klien['nama_klien'],
        'email'        => (string) $klien['email'],
        'skala_bisnis' => (string) ($klien['skala_bisnis'] ?? 'Umum'),
    ];
}

/**
 * Hapus sesi klien.
 */
function logoutClientSession(): void
{
    unset($_SESSION['klien']);
}

/**
 * Wajib login sebagai klien sebelum mengakses halaman reservasi.
 */
function requireClientAuth(string $redirectTarget = 'reservasi.php'): array
{
    if (!isClientLoggedIn()) {
        header('Location: login.php?redirect=' . urlencode($redirectTarget));
        exit;
    }
    return $_SESSION['klien'];
}

/**
 * Cek apakah sesi admin sedang login.
 */
function isAdminLoggedIn(): bool
{
    return isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
}

/**
 * Wajib login sebagai Admin sebelum mengakses admin.php / detail_reservasi.php.
 */
function requireAdminAuth(): void
{
    if (!isAdminLoggedIn()) {
        header('Location: admin_login.php');
        exit;
    }
}

/**
 * Login admin dengan verifikasi username & hash password.
 */
function attemptAdminLogin(string $username, string $password): bool
{
    if (hash_equals(ADMIN_USERNAME, $username) && password_verify($password, ADMIN_PASSWORD_HASH)) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_username'] = ADMIN_USERNAME;
        return true;
    }
    return false;
}

/**
 * Hapus sesi admin.
 */
function logoutAdminSession(): void
{
    unset($_SESSION['admin_logged_in'], $_SESSION['admin_username'], $_SESSION['admin_csrf_token']);
}

/**
 * Ambil atau buat token CSRF sesi Admin.
 */
function getAdminCsrfToken(): string
{
    if (empty($_SESSION['admin_csrf_token']) || !is_string($_SESSION['admin_csrf_token'])) {
        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['admin_csrf_token'];
}

/**
 * Verifikasi token CSRF sesi Admin.
 */
function verifyAdminCsrfToken(string $token): bool
{
    $sessionToken = $_SESSION['admin_csrf_token'] ?? '';
    return is_string($sessionToken) && $sessionToken !== '' && hash_equals($sessionToken, $token);
}
