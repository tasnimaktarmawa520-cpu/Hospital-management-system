<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

mysqli_report(MYSQLI_REPORT_OFF);
$conn = @mysqli_connect("localhost", "root", "", "hira_db");
if ($conn) {
    mysqli_set_charset($conn, "utf8mb4");
}

function clean($val) {
    return htmlspecialchars((string)($val ?? ''), ENT_QUOTES, 'UTF-8');
}

if ($conn) {
    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS password_resets (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(100) NOT NULL,
        token VARCHAR(100) NOT NULL,
        expires_at DATETIME NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

$error = '';
$resetLink = '';
$email = '';
$token = trim($_GET['token'] ?? ($_POST['token'] ?? ''));
$validTokenRow = null;

// Check if user opened a valid reset token link
if ($conn && $token !== '') {
    $stmt = mysqli_prepare($conn, "SELECT * FROM password_resets WHERE token = ? AND expires_at > NOW() LIMIT 1");
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, "s", $token);
        mysqli_stmt_execute($stmt);
        $validTokenRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        if (!$validTokenRow) {
            $error = 'This reset link is invalid or has expired. Please request a new one.';
            $token = '';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $step = $_POST['step'] ?? '';

    if (!$conn) {
        $error = 'Database connection failed.';
    } elseif ($step === 'request_reset') {
        $email = trim($_POST['email'] ?? '');

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid registered email address.';
        } else {
            $uStmt = mysqli_prepare($conn, "SELECT id, email FROM users WHERE email = ? LIMIT 1");
            mysqli_stmt_bind_param($uStmt, "s", $email);
            mysqli_stmt_execute($uStmt);
            $user = mysqli_fetch_assoc(mysqli_stmt_get_result($uStmt));

            if (!$user) {
                $error = 'No account found with that email address.';
            } else {
                // Remove old tokens for this email and generate a fresh 30-minute token
                $del = mysqli_prepare($conn, "DELETE FROM password_resets WHERE email = ?");
                mysqli_stmt_bind_param($del, "s", $email);
                mysqli_stmt_execute($del);

                $newToken = bin2hex(random_bytes(16));
                $expiresAt = date('Y-m-d H:i:s', time() + 1800);

                $ins = mysqli_prepare($conn, "INSERT INTO password_resets (email, token, expires_at) VALUES (?, ?, ?)");
                mysqli_stmt_bind_param($ins, "sss", $email, $newToken, $expiresAt);

                if (mysqli_stmt_execute($ins)) {
                    $resetLink = 'forgot-password.php?token=' . urlencode($newToken);
                } else {
                    $error = 'Could not generate reset link. Please try again.';
                }
            }
        }
    } elseif ($step === 'save_password' && $validTokenRow) {
        $newPass = trim($_POST['new_password'] ?? '');
        $confirmPass = trim($_POST['confirm_password'] ?? '');

        if (strlen($newPass) < 4) {
            $error = 'New password must be at least 4 characters long.';
        } elseif ($newPass !== $confirmPass) {
            $error = 'Passwords do not match.';
        } else {
            $hashed = password_hash($newPass, PASSWORD_DEFAULT);
            $targetEmail = $validTokenRow['email'];

            $upd = mysqli_prepare($conn, "UPDATE users SET password = ? WHERE email = ?");
            mysqli_stmt_bind_param($upd, "ss", $hashed, $targetEmail);

            if (mysqli_stmt_execute($upd)) {
                $del = mysqli_prepare($conn, "DELETE FROM password_resets WHERE email = ?");
                mysqli_stmt_bind_param($del, "s", $targetEmail);
                mysqli_stmt_execute($del);

                header("Location: login.php?reset=1");
                exit;
            } else {
                $error = 'Failed to update password. Please try again.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password - HIRA General Hospital</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; }
        body { background: #f1f5f9; color: #1e293b; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
        .auth-card {
            background: #ffffff; width: 100%; max-width: 430px; border-radius: 14px; padding: 28px;
            border: 1px solid #e2e8f0; box-shadow: 0 12px 30px rgba(15, 23, 42, 0.08);
        }
        .brand { display: flex; align-items: center; justify-content: center; gap: 10px; margin-bottom: 8px; text-decoration: none; color: #0f172a; }
        .brand-icon {
            width: 36px; height: 36px; border-radius: 9px; background: #0d9488; color: #fff;
            display: inline-flex; align-items: center; justify-content: center; font-weight: 800; font-size: 20px;
        }
        .subtitle { text-align: center; color: #64748b; font-size: 14px; margin-bottom: 20px; }
        .alert { padding: 12px 14px; border-radius: 8px; font-size: 13.5px; margin-bottom: 14px; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; font-weight: 600; }
        .alert-info { background: #f0fdfa; color: #134e4a; border: 1px solid #99f6e4; }
        .form-group { margin-bottom: 14px; }
        .form-group label { display: block; font-size: 13px; font-weight: 600; color: #334155; margin-bottom: 5px; }
        .form-group input {
            width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px;
            font-size: 14.5px; outline: none;
        }
        .form-group input:focus { border-color: #0d9488; }
        .btn-submit {
            width: 100%; background: #0d9488; color: #ffffff; border: none; padding: 11px;
            border-radius: 8px; font-size: 15px; font-weight: 600; cursor: pointer; margin-top: 4px;
            display: block; text-align: center; text-decoration: none;
        }
        .btn-submit:hover { background: #0f766e; }
        .links { text-align: center; margin-top: 16px; font-size: 13.5px; color: #475569; }
        .links a { color: #0d9488; font-weight: 600; text-decoration: none; }
        .links a:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <div class="auth-card">
        <a href="index.php" class="brand">
            <span class="brand-icon">+</span>
            <h2>HIRA General Hospital</h2>
        </a>
        <p class="subtitle">
            <?php echo $validTokenRow ? 'Set a new password for your account' : 'Reset your account password'; ?>
        </p>

        <?php if ($error !== ''): ?>
            <div class="alert alert-error"><?php echo clean($error); ?></div>
        <?php endif; ?>

        <?php if ($resetLink !== ''): ?>
            <div class="alert alert-info">
                <p style="margin-bottom: 10px;">
                    Reset link generated for <strong><?php echo clean($email); ?></strong> (valid for 30 minutes).
                </p>
                <a href="<?php echo clean($resetLink); ?>" class="btn-submit">Set New Password Now &rarr;</a>
            </div>
        <?php elseif ($validTokenRow): ?>
            <form method="POST">
                <input type="hidden" name="step" value="save_password">
                <input type="hidden" name="token" value="<?php echo clean($token); ?>">

                <div class="form-group">
                    <label>Account Email</label>
                    <input type="email" value="<?php echo clean($validTokenRow['email']); ?>" disabled style="background:#f8fafc;">
                </div>

                <div class="form-group">
                    <label>New Password *</label>
                    <input type="password" name="new_password" required placeholder="At least 4 characters">
                </div>

                <div class="form-group">
                    <label>Confirm New Password *</label>
                    <input type="password" name="confirm_password" required placeholder="Re-enter new password">
                </div>

                <button type="submit" class="btn-submit">Update Password</button>
            </form>
        <?php else: ?>
            <form method="POST">
                <input type="hidden" name="step" value="request_reset">
                <div class="form-group">
                    <label>Registered Email Address</label>
                    <input type="email" name="email" required value="<?php echo clean($email); ?>" placeholder="Enter your registered email">
                </div>

                <button type="submit" class="btn-submit">Verify Email &amp; Reset Password</button>
            </form>
        <?php endif; ?>

        <div class="links">
            Remember your password? <a href="login.php">Back to Login</a><br><br>
            <a href="index.php">&larr; Back to Home</a>
        </div>
    </div>
</body>
</html>