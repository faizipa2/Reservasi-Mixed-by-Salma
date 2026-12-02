<?php
require_once __DIR__ . '/config/auth.php';

$redirect = 'index.php';
if (!empty($_GET['redirect'])) {
    $candidate = basename((string) $_GET['redirect']);
    if (in_array($candidate, ['index.php', 'register.php', 'login.php'], true)) {
        $redirect = $candidate;
    }
}

logoutClientSession();
header('Location: ' . $redirect);
exit;
