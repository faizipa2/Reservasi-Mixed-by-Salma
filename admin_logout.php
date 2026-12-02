<?php
require_once __DIR__ . '/config/auth.php';

logoutAdminSession();
header('Location: admin_login.php');
exit;
