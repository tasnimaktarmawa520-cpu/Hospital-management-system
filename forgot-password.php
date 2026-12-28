<?php
date_default_timezone_set('Asia/Dhaka');

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
if (file_exists(__DIR__ . '/db.php')) {
    require_once __DIR__ . '/db.php';
} elseif (file_exists(__DIR__ . '/auth.php')) {
    require_once __DIR__ . '/auth.php';
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    die('Database connection failed.');
}

if (!function_exists('h')) {
    function h($v): string {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}

function hira_fp_columns(mysqli $conn, string $table): array {
    $cols = [];
    $safe = mysqli_real_escape_string($conn, $table);
    $res = @mysqli_query($conn, "SHOW COLUMNS FROM `{$safe}`");
    if ($res) {
        while ($r = mysqli_fetch_assoc($res)) {
            $cols[] = strtolower((string) ($r['Field'] ?? ''));
        }
        mysqli_free_result($res);
    }
    return $cols;
}

function hira_fp_mask_target(string $value): string {
    $value = trim($value);
    if ($value === '') return 'your account';
    if (str_contains($value, '@')) {
        [$local, $domain] = explode('@', $value, 2);
        $prefix = substr($local, 0, min(2, strlen($local)));
        return $prefix . '***@' . $domain;
    }
    $len = strlen($value);
    if ($len <= 4) return str_repeat('*', $len);
    return substr($value, 0, 3) . str_repeat('*', $len - 5) . substr($value, -2);
}

function hira_fp_issue_demo_otp(int $userId, string $maskedTarget): array {
    $otp = (string) random_int(100000, 999999);
    $_SESSION['fp_otp'] = [
        'user_id'    => $userId,
        'target'     => $maskedTarget,
        'code'       => $otp,
        'expires_at' => time() + 120,
    ];
    return $_SESSION['fp_otp'];
}

$error   = '';
$success = '';
$staffRoles = ['admin', 'super_admin', 'administrator', 'receptionist', 'doctor', 'billing_staff', 'lab_staff', 'staff', 'nurse', 'accountant'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? 'verify');

    if ($action === 'verify') {
        $identifier = trim((string) ($_POST['identifier'] ?? ''));

        if ($identifier === '') {
            $error = 'Please enter your registered email or phone number.';
        } elseif (str_ends_with(strtolower($identifier), '@hira.com')) {
            $error = 'Self-service password reset is disabled for @hira.com staff accounts. Only Admin can reset your password.';
        } else {
            $cols = hira_fp_columns($conn, 'users');
            $whereParts = [];
            $types = '';
            $vals  = [];
            foreach (['email', 'phone', 'mobile', 'contact'] as $col) {
                if (in_array($col, $cols, true)) {
                    $whereParts[] = "LOWER(TRIM(`{$col}`)) = LOWER(TRIM(?))";
                    $types .= 's';
                    $vals[] = $identifier;
                }
            }

            $user = null;
            if (!empty($whereParts)) {
                $sql = "SELECT * FROM users WHERE " . implode(' OR ', $whereParts) . " LIMIT 1";
                $st = @mysqli_prepare($conn, $sql);
                if ($st) {
                    mysqli_stmt_bind_param($st, $types, ...$vals);
                    mysqli_stmt_execute($st);
                    $res = mysqli_stmt_get_result($st);
                    $user = $res ? mysqli_fetch_assoc($res) : null;
                    mysqli_stmt_close($st);
                }
            }

            $dbRole = strtolower(trim((string) ($user['role'] ?? '')));
            $dbEmail = strtolower(trim((string) ($user['email'] ?? '')));

            if ($user && (in_array($dbRole, $staffRoles, true) || str_ends_with($dbEmail, '@hira.com'))) {
                $error = 'Self-service password reset is disabled for staff/doctor accounts. Only Admin can reset your password.';
            } elseif ($user) {
                $uid = (int) $user['id'];
                $matchedTarget = !empty($user['email']) ? (string) $user['email'] : (!empty($user['phone']) ? (string) $user['phone'] : $identifier);
                unset($_SESSION['reset_verified_user_id']);
                hira_fp_issue_demo_otp($uid, hira_fp_mask_target($matchedTarget));
            } else {
                $error = 'No account found for "' . $identifier . '". Check your registered email/phone in users table.';
            }
        }
    } elseif ($action === 'resend_otp' && !empty($_SESSION['fp_otp']['user_id'])) {
        $uid    = (int) $_SESSION['fp_otp']['user_id'];
        $target = (string) ($_SESSION['fp_otp']['target'] ?? 'your account');
        unset($_SESSION['reset_verified_user_id']);
        hira_fp_issue_demo_otp($uid, $target);
        $success = 'New Demo OTP generated (valid for 2 minutes).';
    } elseif ($action === 'verify_otp') {
        $entered = trim((string) ($_POST['otp_code'] ?? ''));
        $otpData = $_SESSION['fp_otp'] ?? null;

        if (!is_array($otpData) || empty($otpData['user_id'])) {
            $error = 'OTP session expired. Please verify your email or phone again.';
        } elseif (time() > (int) ($otpData['expires_at'] ?? 0)) {
            $error = 'Demo OTP expired after 2 minutes. Click "Resend Demo OTP".';
        } elseif (!hash_equals((string) $otpData['code'], $entered)) {
            $error = 'Invalid Demo OTP. Please try again.';
        } else {
            $_SESSION['reset_verified_user_id'] = (int) $otpData['user_id'];
            unset($_SESSION['fp_otp']);
            $success = 'OTP verified! Set your new password below.';
        }
    } elseif ($action === 'reset' && !empty($_SESSION['reset_verified_user_id'])) {
        $newPass     = (string) ($_POST['new_password'] ?? '');
        $confirmPass = (string) ($_POST['confirm_password'] ?? '');

        if (strlen($newPass) < 6) {
            $error = 'Password must be at least 6 characters.';
        } elseif ($newPass !== $confirmPass) {
            $error = 'Passwords do not match.';
        } else {
            $cols    = hira_fp_columns($conn, 'users');
            $passCol = in_array('password_hash', $cols, true) ? 'password_hash' : 'password';
            $hash    = password_hash($newPass, PASSWORD_DEFAULT);
            $uid     = (int) $_SESSION['reset_verified_user_id'];

            $st = @mysqli_prepare($conn, "UPDATE users SET `{$passCol}` = ? WHERE id = ?");
            if ($st) {
                mysqli_stmt_bind_param($st, "si", $hash, $uid);
                mysqli_stmt_execute($st);
                mysqli_stmt_close($st);
                unset($_SESSION['reset_verified_user_id'], $_SESSION['fp_otp']);
                $_SESSION['fp_done'] = 'Password reset successful! You can now log in.';
            } else {
                $error = 'Could not update password.';
            }
        }
    } elseif ($action === 'cancel_reset') {
        unset($_SESSION['reset_verified_user_id'], $_SESSION['fp_otp'], $_SESSION['fp_done']);
    }
}

$otpData      = $_SESSION['fp_otp'] ?? null;
$otpActive    = is_array($otpData) && !empty($otpData['user_id']);
$remainingSec = $otpActive ? max(0, (int) $otpData['expires_at'] - time()) : 0;

if (!empty($_SESSION['fp_done'])) {
    $step    = 'done';
    $success = (string) $_SESSION['fp_done'];
    unset($_SESSION['fp_done']);
} elseif (!empty($_SESSION['reset_verified_user_id'])) {
    $step = 'reset';
} elseif ($otpActive) {
    $step = 'otp';
} else {
    $step = 'verify';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password - HIRA General Hospital</title>
    <style>
        * { box-sizing: border-box; font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f1f5f9; padding: 20px; }
        .card { width: 100%; max-width: 430px; background: #fff; border-radius: 16px; padding: 28px; box-shadow: 0 12px 30px rgba(15,23,42,.08); }
        .brand { display: flex; align-items: center; justify-content: center; gap: 10px; margin-bottom: 8px; }
        .plus { width: 34px; height: 34px; border-radius: 9px; background: #0d9488; color: #fff; display: inline-flex; align-items: center; justify-content: center; font-weight: 800; font-size: 20px; }
        .brand h1 { margin: 0; font-size: 22px; color: #0f172a; }
        .sub { text-align: center; color: #64748b; font-size: 13.5px; margin-bottom: 20px; }
        label { display: block; font-size: 13px; font-weight: 700; color: #334155; margin-bottom: 6px; }
        input { width: 100%; padding: 11px 13px; border: 1.5px solid #cbd5e1; border-radius: 10px; font-size: 14px; margin-bottom: 14px; outline: none; }
        input:focus { border-color: #0d9488; }
        .btn { width: 100%; background: #0d9488; color: #fff; border: none; padding: 12px; border-radius: 10px; font-weight: 700; font-size: 15px; cursor: pointer; }
        .btn:hover { background: #0f766e; }
        .btn-sec { width: 100%; background: #e2e8f0; color: #0f172a; border: none; padding: 10px; border-radius: 10px; font-weight: 600; cursor: pointer; margin-top: 8px; }
        .otp-box { background: #f0fdfa; border: 1.5px dashed #0d9488; border-radius: 12px; padding: 14px; text-align: center; margin-bottom: 14px; }
        .otp-code { font-size: 28px; font-weight: 800; letter-spacing: 6px; color: #0f766e; margin: 4px 0; }
        .otp-timer { font-size: 13px; font-weight: 700; color: #0f172a; }
        .otp-timer.expired { color: #b91c1c; }
        .msg { padding: 10px 12px; border-radius: 10px; font-size: 13.5px; font-weight: 600; margin-bottom: 14px; }
        .err { background: #fef2f2; color: #991b1b; border: 1px solid #fca5a5; }
        .ok  { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .links { text-align: center; margin-top: 16px; font-size: 13.5px; color: #475569; }
        .links a { color: #0d9488; font-weight: 700; text-decoration: none; }
    </style>
</head>
<body>
<div class="card">
    <div class="brand">
        <span class="plus">+</span>
        <h1>HIRA General Hospital</h1>
    </div>

    <?php if ($step === 'verify'): ?>
        <p class="sub">Enter your registered email <strong>or</strong> phone number to get a 2-minute Demo OTP</p>
        <?php if ($error !== ''): ?><div class="msg err"><?= h($error) ?></div><?php endif; ?>
        <form method="POST">
            <input type="hidden" name="action" value="verify">
            <label for="identifier">Registered Email or Phone Number *</label>
            <input type="text" id="identifier" name="identifier" placeholder="Email or phone (e.g. abc@gmail.com or 015...)" required>
            <button type="submit" class="btn">Send Demo OTP</button>
        </form>

    <?php elseif ($step === 'otp'): ?>
        <p class="sub">Demo OTP generated for <strong><?= h($otpData['target'] ?? 'your account') ?></strong></p>
        <?php if ($error !== ''): ?><div class="msg err"><?= h($error) ?></div><?php endif; ?>
        <?php if ($success !== ''): ?><div class="msg ok"><?= h($success) ?></div><?php endif; ?>

        <div class="otp-box" id="otpBox">
            <div style="font-size:12px;color:#475569;font-weight:700;">DEMO OTP (2 MINUTES)</div>
            <div class="otp-code" id="otpCode"><?= $remainingSec > 0 ? h($otpData['code'] ?? '') : 'EXPIRED' ?></div>
            <div class="otp-timer <?= $remainingSec <= 0 ? 'expired' : '' ?>" id="otpTimer">
                <?= $remainingSec > 0 ? 'Expires in 02:00' : 'Expired — please resend' ?>
            </div>
        </div>

        <form method="POST" id="otpVerifyForm">
            <input type="hidden" name="action" value="verify_otp">
            <label for="otp_code">Enter 6-Digit Demo OTP *</label>
            <input type="text" id="otp_code" name="otp_code" maxlength="6" pattern="[0-9]{6}" placeholder="e.g. 123456" <?= $remainingSec <= 0 ? 'disabled' : 'required' ?>>
            <button type="submit" class="btn" id="otpSubmitBtn" <?= $remainingSec <= 0 ? 'disabled' : '' ?>>Verify OTP</button>
        </form>

        <form method="POST">
            <input type="hidden" name="action" value="resend_otp">
            <button type="submit" class="btn-sec">Resend Demo OTP (2 min)</button>
        </form>
        <form method="POST">
            <input type="hidden" name="action" value="cancel_reset">
            <button type="submit" class="btn-sec">Change Email / Phone</button>
        </form>

        <script>
        (function() {
            let sec = <?= (int) $remainingSec ?>;
            const codeEl = document.getElementById('otpCode');
            const timerEl = document.getElementById('otpTimer');
            const inputEl = document.getElementById('otp_code');
            const btnEl = document.getElementById('otpSubmitBtn');

            function fmt(s) {
                const m = String(Math.floor(s / 60)).padStart(2, '0');
                const r = String(s % 60).padStart(2, '0');
                return m + ':' + r;
            }

            function tick() {
                if (sec <= 0) {
                    if (codeEl) codeEl.textContent = 'EXPIRED';
                    if (timerEl) {
                        timerEl.textContent = 'Expired after 2 minutes';
                        timerEl.classList.add('expired');
                    }
                    if (inputEl) inputEl.disabled = true;
                    if (btnEl) btnEl.disabled = true;
                    return;
                }
                if (timerEl) timerEl.textContent = 'Expires in ' + fmt(sec);
                sec--;
                setTimeout(tick, 1000);
            }
            tick();
        })();
        </script>

    <?php elseif ($step === 'reset'): ?>
        <p class="sub">Demo OTP verified! Set your new password below</p>
        <?php if ($error !== ''): ?><div class="msg err"><?= h($error) ?></div><?php endif; ?>
        <?php if ($success !== ''): ?><div class="msg ok"><?= h($success) ?></div><?php endif; ?>
        <form method="POST">
            <input type="hidden" name="action" value="reset">
            <label for="new_password">New Password *</label>
            <input type="password" id="new_password" name="new_password" minlength="6" required>
            <label for="confirm_password">Confirm New Password *</label>
            <input type="password" id="confirm_password" name="confirm_password" minlength="6" required>
            <button type="submit" class="btn">Reset Password</button>
        </form>
        <form method="POST">
            <input type="hidden" name="action" value="cancel_reset">
            <button type="submit" class="btn-sec">Cancel</button>
        </form>

    <?php else: ?>
        <?php if ($success !== ''): ?><div class="msg ok"><?= h($success) ?></div><?php endif; ?>
        <a href="login.php" class="btn" style="display:block;text-align:center;text-decoration:none;">Go to Login</a>
    <?php endif; ?>

    <div class="links">
        Remember your password? <a href="login.php">Back to Login</a><br><br>
        <a href="index.php">&larr; Back to Home</a>
    </div>
</div>
</body>
</html>
```[cite: 7]
