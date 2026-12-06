<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!empty($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

mysqli_report(MYSQLI_REPORT_OFF);
$conn = @mysqli_connect("localhost", "root", "", "hira_db");
if ($conn) {
    mysqli_set_charset($conn, "utf8mb4");
}

function clean($val) {
    return htmlspecialchars((string)($val ?? ''), ENT_QUOTES, 'UTF-8');
}

$error = '';
$success = '';
if (isset($_GET['registered'])) {
    $success = 'Account created successfully! Please login.';
} elseif (isset($_GET['reset'])) {
    $success = 'Password updated successfully! Please login with your new password.';
}

$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if (!$conn) {
        $error = 'Database connection failed. Please check hira_db.';
    } elseif ($email === '' || $password === '') {
        $error = 'Please enter both email and password.';
    } else {
        $stmt = mysqli_prepare($conn, "SELECT * FROM users WHERE email = ? LIMIT 1");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, "s", $email);
            mysqli_stmt_execute($stmt);
            $user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

            $pass_ok = $user && (password_verify($password, $user['password']) || $password === $user['password']);

            if (!$pass_ok) {
                $error = 'Invalid email or password.';
            } elseif (isset($user['status']) && $user['status'] !== 'Active') {
                $error = 'Your account is inactive. Please contact hospital support.';
            } else {
                session_regenerate_id(true);
                $u_name = $user['full_name'] ?? ($user['name'] ?? 'User');
                $u_role = $user['role'] ?? 'patient';

                $_SESSION['user_id'] = (int) $user['id'];
                $_SESSION['user_name'] = $u_name;
                $_SESSION['full_name'] = $u_name;
                $_SESSION['user_email'] = $user['email'];
                $_SESSION['email'] = $user['email'];
                $_SESSION['phone'] = $user['phone'] ?? '';
                $_SESSION['role'] = $u_role;

                if ($u_role === 'admin') {
                    header("Location: dashboard.php");
                } else {
                    header("Location: index.php");
                }
                exit;
            }
        } else {
            $error = 'No users found yet. Please register an account first.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Login - HIRA General Hospital</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; }
        body { background: #f1f5f9; color: #1e293b; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
        .auth-card {
            background: #ffffff; width: 100%; max-width: 420px; border-radius: 14px; padding: 28px;
            border: 1px solid #e2e8f0; box-shadow: 0 12px 30px rgba(15, 23, 42, 0.08);
        }
        .brand { display: flex; align-items: center; justify-content: center; gap: 10px; margin-bottom: 8px; text-decoration: none; color: #0f172a; }
        .brand-icon {
            width: 36px; height: 36px; border-radius: 9px; background: #0d9488; color: #fff;
            display: inline-flex; align-items: center; justify-content: center; font-weight: 800; font-size: 20px;
        }
        .subtitle { text-align: center; color: #64748b; font-size: 14px; margin-bottom: 20px; }
        .alert { padding: 10px 12px; border-radius: 8px; font-size: 13.5px; margin-bottom: 14px; font-weight: 600; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
        .alert-success { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .form-group { margin-bottom: 14px; }
        .label-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 5px; }
        .form-group label { font-size: 13px; font-weight: 600; color: #334155; }
        .forgot-link { font-size: 12.5px; color: #0d9488; font-weight: 600; text-decoration: none; }
        .forgot-link:hover { text-decoration: underline; }
        .input-wrap { position: relative; }
        .form-group input {
            width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px;
            font-size: 14.5px; outline: none;
        }
        .form-group input:focus { border-color: #0d9488; }
        .toggle-pass {
            position: absolute; right: 10px; top: 50%; transform: translateY(-50%);
            background: none; border: none; color: #64748b; font-size: 12px; font-weight: 600; cursor: pointer;
        }
        .btn-submit {
            width: 100%; background: #0d9488; color: #ffffff; border: none; padding: 11px;
            border-radius: 8px; font-size: 15px; font-weight: 600; cursor: pointer; margin-top: 4px;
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
        <p class="subtitle">User / Patient Login</p>

        <?php if ($success !== ''): ?>
            <div class="alert alert-success"><?php echo clean($success); ?></div>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
            <div class="alert alert-error"><?php echo clean($error); ?></div>
        <?php endif; ?>

        <form method="POST">
            <div class="form-group">
                <div class="label-row">
                    <label>Email Address</label>
                </div>
                <input type="email" name="email" required value="<?php echo clean($email); ?>" placeholder="Enter your email">
            </div>

            <div class="form-group">
                <div class="label-row">
                    <label>Password</label>
                    <a href="forgot-password.php" class="forgot-link">Forgot Password?</a>
                </div>
                <div class="input-wrap">
                    <input type="password" id="loginPassword" name="password" required placeholder="Enter your password" style="padding-right: 54px;">
                    <button type="button" class="toggle-pass" onclick="togglePass()">Show</button>
                </div>
            </div>

            <button type="submit" class="btn-submit">Login</button>
        </form>

        <div class="links">
            New user? <a href="register.php">Create an account</a><br><br>
            <a href="index.php">&larr; Back to Home</a>
        </div>
    </div>

    <script>
        function togglePass() {
            const input = document.getElementById('loginPassword');
            const btn = document.querySelector('.toggle-pass');
            if (input.type === 'password') {
                input.type = 'text';
                btn.textContent = 'Hide';
            } else {
                input.type = 'password';
                btn.textContent = 'Show';
            }
        }
    </script>
</body>
</html>