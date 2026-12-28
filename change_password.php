<?php
date_default_timezone_set('Asia/Dhaka');

if (file_exists(__DIR__ . '/auth.php')) {
    require_once __DIR__ . '/auth.php';
} elseif (file_exists(__DIR__ . '/db.php')) {
    require_once __DIR__ . '/db.php';
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

$isLoggedIn = function_exists('is_logged_in') ? is_logged_in() : (!empty($_SESSION['user_id']) || !empty($_SESSION['id']));
if (!$isLoggedIn) {
    header('Location: login.php?msg=login_required');
    exit;
}

$userId   = (int) ($_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);
$userName = (string) ($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['email'] ?? 'User');
$notice   = (string) ($_SESSION['cp_notice'] ?? '');
$error    = (string) ($_SESSION['cp_error'] ?? '');
unset($_SESSION['cp_notice'], $_SESSION['cp_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_password'])) {
    $current = (string) ($_POST['current_password'] ?? '');
    $newPass = (string) ($_POST['new_password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');

    if ($current === '' || strlen($newPass) < 6) {
        $_SESSION['cp_error'] = 'Current password is required and new password must be at least 6 characters.';
    } elseif ($newPass !== $confirm) {
        $_SESSION['cp_error'] = 'New password and confirm password do not match.';
    } elseif (!isset($conn) || !($conn instanceof mysqli)) {
        $_SESSION['cp_error'] = 'Database connection is unavailable.';
    } else {
        $st = mysqli_prepare($conn, "SELECT password FROM users WHERE id = ? LIMIT 1");
        mysqli_stmt_bind_param($st, "i", $userId);
        mysqli_stmt_execute($st);
        $res = mysqli_stmt_get_result($st);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($st);

        $stored = (string) ($row['password'] ?? '');
        $valid  = ($stored !== '') && (password_verify($current, $stored) || hash_equals($stored, $current));

        if (!$valid) {
            $_SESSION['cp_error'] = 'Current password is incorrect.';
        } else {
            $newHash = password_hash($newPass, PASSWORD_DEFAULT);
            $now     = date('Y-m-d H:i:s');
            $upd = mysqli_prepare($conn, "UPDATE users SET password = ?, must_change_password = 0, password_updated_at = ? WHERE id = ?");
            mysqli_stmt_bind_param($upd, "ssi", $newHash, $now, $userId);
            if (mysqli_stmt_execute($upd)) {
                $_SESSION['cp_notice'] = 'Your password has been updated successfully.';
            } else {
                $_SESSION['cp_error'] = 'Update failed: ' . mysqli_stmt_error($upd);
            }
            mysqli_stmt_close($upd);
        }
    }
    header('Location: change_password.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Change Password - HIRA Hospital</title>
    <style>
        * { box-sizing:border-box; font-family:"Segoe UI",Tahoma,Geneva,Verdana,sans-serif; }
        body { margin:0; background:#f1f5f9; color:#0f172a; }
        .wrap { max-width:460px; margin:60px auto; padding:0 18px; }
        .card { background:#fff; border:1px solid #e2e8f0; border-radius:16px; padding:28px; box-shadow:0 8px 24px rgba(15,23,42,.06); }
        label { display:block; font-size:13px; font-weight:700; color:#334155; margin:12px 0 6px; }
        input { width:100%; padding:11px 12px; border:1px solid #cbd5e1; border-radius:9px; font-size:14.5px; }
        .btn { width:100%; margin-top:18px; background:#0f766e; color:#fff; border:none; padding:12px; border-radius:10px; font-weight:700; font-size:15px; cursor:pointer; }
        .alert-ok { background:#dcfce7; color:#166534; padding:11px 14px; border-radius:9px; margin-bottom:12px; font-weight:700; }
        .alert-err { background:#fef2f2; color:#991b1b; padding:11px 14px; border-radius:9px; margin-bottom:12px; font-weight:700; }
    </style>
</head>
<body>
<div class="wrap">
    <div class="card">
        <h2 style="margin:0 0 6px;">Change Password</h2>
        <div style="font-size:13px;color:#64748b;margin-bottom:16px;">Account: <?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?></div>

        <?php if ($notice !== ''): ?><div class="alert-ok"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
        <?php if ($error !== ''): ?><div class="alert-err"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

        <form method="POST">
            <label>Current Password *</label>
            <input type="password" name="current_password" required>
            <label>New Password (min 6 chars) *</label>
            <input type="password" name="new_password" minlength="6" required>
            <label>Confirm New Password *</label>
            <input type="password" name="confirm_password" minlength="6" required>
            <button type="submit" name="update_password" class="btn">Update Password</button>
        </form>
        <div style="text-align:center;margin-top:14px;">
            <a href="dashboard.php" style="color:#0f766e;text-decoration:none;font-weight:700;font-size:13.5px;">&larr; Back to Dashboard</a>
        </div>
    </div>
</div>
</body>
</html>
