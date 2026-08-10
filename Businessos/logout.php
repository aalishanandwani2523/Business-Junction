<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';

$_SESSION = [];
session_destroy();

header('Location: ' . rtrim(BASE_URL, '/') . '/login.php');
exit;