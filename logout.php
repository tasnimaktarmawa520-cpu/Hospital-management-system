<?php
date_default_timezone_set('Asia/Dhaka');

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'] ?: '/',
        $params['domain'] ?: '',
        (bool) $params['secure'],
        (bool) $params['httponly']
    );
}

@session_destroy();

if (!headers_sent()) {
    header('Location: login.php?logged_out=1');
    exit;
}

echo '<script>window.location.replace("login.php?logged_out=1");</script>';
exit;
