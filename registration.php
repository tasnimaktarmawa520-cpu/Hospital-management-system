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
$full_name = '';
$email = '';
$phone = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name = trim($_POST['full_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $password = trim($_POST['password'] ?? '');
    $confirm_password = trim($_POST['confirm_password'] ?? '');

    if (!$conn) {
        $error = 'Database connection failed. Please check hira_db.';
    } elseif ($full_name === '' || $email === '' || $phone === '' || $password === '') {
        $error = 'Please fill in all required fields.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($password) < 4) {
        $error = 'Password must be at least 4 characters long.';
    } elseif ($password !== $confirm_password) {
        $error = 'Passwords do not match.';
    } else {
        // Ensure users table exists in hira_db
        @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            full_name VARCHAR(100) NOT NULL,
            email VARCHAR(100) NOT NULL UNIQUE,
            password VARCHAR(255) NOT NULL,
            role ENUM('admin', 'receptionist', 'doctor', 'lab_staff', 'billing_staff', 'patient') NOT NULL DEFAULT 'patient',
            phone VARCHAR(25) DEFAULT '',
            status ENUM('Active', 'Inactive') DEFAULT 'Active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Detect whether name column is full_name or name
        $cols = [];
        $col_res = @mysqli_query($conn, "SHOW COLUMNS FROM users");
        while ($col_res && ($c = mysqli_fetch_assoc($col_res))) {
            $cols[] = $c['Field'];
        }
        $name_col = in_array('full_name', $cols, true) ? 'full_name' : (in_array('name', $cols, true) ? 'name' : 'full_name');
        $has_phone = in_array('phone', $cols, true);
        $has_role = in_array('role', $cols, true);

        $chk = mysqli_prepare($conn, "SELECT id FROM users WHERE email = ? LIMIT 1");
        mysqli_stmt_bind_param($chk, "s", $email);
        mysqli_stmt_execute($chk);

        if (mysqli_fetch_assoc(mysqli_stmt_get_result($chk))) {
            $error = 'This email is already registered. Please login.';
        } else {
            $hashed = password_hash($password, PASSWORD_DEFAULT);

            if ($has_phone && $has_role) {
                $ins = mysqli_prepare($conn, "INSERT INTO users (`$name_col`, email, password, role, phone) VALUES (?, ?, ?, 'patient', ?)");
                mysqli_stmt_bind_param($ins, "ssss", $full_name, $email, $hashed, $phone);
            } elseif ($has_role) {
                $ins = mysqli_prepare($conn, "INSERT INTO users (`$name_col`, email, password, role) VALUES (?, ?, ?, 'patient')");
                mysqli_stmt_bind_param($ins, "sss", $full_name, $email, $hashed);
            } else {
                $ins = mysqli_prepare($conn, "INSERT INTO users (`$name_col`, email, password) VALUES (?, ?, ?)");
                mysqli_stmt_bind_param($ins, "sss", $full_name, $email, $hashed);
            }

            if ($ins && mysqli_stmt_execute($ins)) {
                header("Location: login.php?registered=1");
                exit;
            } else {
                $error = 'Registration failed. Please try again.';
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
    <title>User Registration - HIRA General Hospital</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; }
        body { background: #f1f5f9; color: #1e293b; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
        .auth-card {
            background: #ffffff; width: 100%; max-width: 440px; border-radius: 14px; padding: 28px;
            border: 1px solid #e2e8f0; box-shadow: 0 12px 30px rgba(15, 23, 42, 0.08);
        }
        .brand { display: flex; align-items: center; justify-content: center; gap: 10px; margin-bottom: 8px; text-decoration: none; color: #0f172a; }
        .brand-icon {
            width: 36px; height: 36px; border-radius: 9px; background: #0d9488; color: #fff;
            display: inline-flex; align-items: center; justify-content: center; font-weight: 800; font-size: 20px;
        }
        .subtitle { text-align: center; color: #64748b; font-size: 14px; margin-bottom: 20px; }
        .alert-error {
            padding: 10px 12px; border-radius: 8px; font-size: 13.5px; margin-bottom: 14px; font-weight: 600;
            background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5;
        }
        .form-group { margin-bottom: 13px; }
        .form-group label { display: block; font-size: 13px; font-weight: 600; color: #334155; margin-bottom: 5px; }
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
        <p class="subtitle">User / Patient Registration</p>

        <?php if ($error !== ''): ?>
            <div class="alert-error"><?php echo clean($error); ?></div>
        <?php endif; ?>

        <form method="POST">
            <div class="form-group">
                <label>Full Name *</label>
                <input type="text" name="full_name" required value="<?php echo clean($full_name); ?>" placeholder="Enter your full name">
            </div>

            <div class="form-group">
                <label>Email Address *</label>
                <input type="email" name="email" required value="<?php echo clean($email); ?>" placeholder="you@example.com">
            </div>

            <div class="form-group">
                <label>Phone Number *</label>
                <input type="text" name="phone" required value="<?php echo clean($phone); ?>" placeholder="017XXXXXXXX">
            </div>

            <div class="form-group">
                <label>Password *</label>
                <div class="input-wrap">
                    <input type="password" id="regPassword" name="password" required placeholder="At least 4 characters" style="padding-right: 54px;">
                    <button type="button" class="toggle-pass" onclick="toggleRegPass('regPassword', this)">Show</button>
                </div>
            </div>

            <div class="form-group">
                <label>Confirm Password *</label>
                <div class="input-wrap">
                    <input type="password" id="regConfirmPassword" name="confirm_password" required placeholder="Re-enter password" style="padding-right: 54px;">
                    <button type="button" class="toggle-pass" onclick="toggleRegPass('regConfirmPassword', this)">Show</button>
                </div>
            </div>

            <button type="submit" class="btn-submit">Create Account</button>
        </form>

        <div class="links">
            Already have an account? <a href="login.php">Login here</a><br><br>
            <a href="index.php">&larr; Back to Home</a>
        </div>
    </div>

    <script>
        function toggleRegPass(id, btn) {
            const input = document.getElementById(id);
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