<?php
declare(strict_types=1);

define('APP_NAME', 'BusinessOS');
define('BUSINESS_NAME', 'Buba Junction');

/*
 | For XAMPP: http://localhost/businessos
 | If deployed directly on a domain root, set this to an empty string.
 */
define('BASE_URL', '/businessos');

date_default_timezone_set('Asia/Kolkata');

session_name('businessos_session');

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}