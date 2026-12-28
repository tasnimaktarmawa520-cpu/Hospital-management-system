<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

if (file_exists(__DIR__ . '/db.php')) {
    require_once __DIR__ . '/db.php';
}

if (!function_exists('h')) {
    function h($v): string {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('set_flash')) {
    function set_flash(string $type, string $msg): void {
        $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
    }
}

if (!function_exists('show_flash')) {
    function show_flash(): void {
        if (empty($_SESSION['flash']) || !is_array($_SESSION['flash'])) return;
        $f = $_SESSION['flash'];
        unset($_SESSION['flash']);
        $cls = ($f['type'] === 'error') ? 'alert-error' : (($f['type'] === 'warning') ? 'alert-warning' : 'alert-success');
        echo '<div class="alert ' . h($cls) . '">' . h($f['msg'] ?? '') . '</div>';
    }
}

if (!function_exists('require_db')) {
    function require_db(): void {
        global $conn;
        if (!isset($conn) || !($conn instanceof mysqli)) {
            http_response_code(500);
            die('Database connection unavailable.');
        }
    }
}

if (!function_exists('is_logged_in')) {
    function is_logged_in(): bool {
        return !empty($_SESSION['user_id']);
    }
}

if (!function_exists('current_role')) {
    function current_role(): string {
        if (!is_logged_in()) return 'guest';
        $r = strtolower(trim((string) ($_SESSION['role'] ?? 'patient')));
        if (in_array($r, ['super_admin', 'administrator', 'admin'], true)) {
            return 'admin';
        }
        if ($r === '') return 'patient';
        return $r;
    }
}

if (!function_exists('is_admin')) {
    function is_admin(): bool {
        return current_role() === 'admin';
    }
}

if (!function_exists('require_admin')) {
    function require_admin(string $redirect = 'dashboard.php'): void {
        if (!is_logged_in()) {
            header('Location: login.php?msg=login_required');
            exit;
        }
        if (!is_admin()) {
            set_flash('error', 'Admin access only.');
            header('Location: ' . $redirect);
            exit;
        }
    }
}
