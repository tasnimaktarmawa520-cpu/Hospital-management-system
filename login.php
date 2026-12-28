<?php
require_once 'db.php';

$roleHome = [
    'admin'         => 'dashboard.php',
    'doctor'        => 'dashboard.php',
    'receptionist'  => 'appointments.php',
    'billing_staff' => 'billing.php',
    'lab_staff'     => 'lab_tests.php',
    'patient'       => 'dashboard.php',
];

function hira_normalize_role(string $role): string {
    $r = strtolower(trim($role));
    if (in_array($r, ['super_admin', 'administrator', 'admin'], true)) {
        return 'admin';
    }
    return $r !== '' ? $r : 'patient';
}

function hira_safe_redirect_for_role(string $redirect, string $role, array $roleHome): string {
    $home = $roleHome[$role] ?? 'dashboard.php';
    if ($redirect === '') {
        return $home;
    }
    $path = parse_url($redirect, PHP_URL_PATH) ?? '';
    $base = basename($path);
    if ($base === '' || $base === 'login.php') {
        return $home;
    }
    if ($role !== 'admin' && $base === 'dashboard.php') {
        return $home;
    }
    return $redirect;
}

if (is_logged_in()) {
    if (!empty($_SESSION['must_change_password'])) {
        header('Location: change_password.php');
        exit;
    }
    $sessRole = hira_normalize_role((string) ($_SESSION['role'] ?? 'patient'));
    header('Location: ' . ($roleHome[$sessRole] ?? 'dashboard.php'));
    exit;
}

$error = '';
$success = '';

if (isset($_GET['registered'])) {
    $success = 'Account created successfully! Please login.';
} elseif (isset($_GET['reset'])) {
    $success = 'Password updated successfully! Please login with your new password.';
}

if (!empty($_SESSION['flash_msg'])) {
    if (($_SESSION['flash_type'] ?? '') === 'success') {
        $success = $_SESSION['flash_msg'];
    } else {
        $error = $_SESSION['flash_msg'];
    }
    unset($_SESSION['flash_type'], $_SESSION['flash_msg']);
}

$email = '';
$selected_role = '';

$allowed_roles = [
    'admin'         => 'Administrator',
    'receptionist'  => 'Receptionist',
    'doctor'        => 'Doctor',
    'billing_staff' => 'Billing Staff',
    'lab_staff'     => 'Laboratory Staff',
    'patient'       => 'Patient',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email         = trim($_POST['email'] ?? '');
    $password      = trim($_POST['password'] ?? '');
    $selected_role = trim($_POST['role'] ?? '');

    if (!$conn) {
        $error = 'Database connection failed. Please check db.php settings.';
    } elseif ($email === '' || $password === '') {
        $error = 'Please enter both email and password.';
    } else {
        $stmt = mysqli_prepare($conn, "SELECT * FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1");
        $user = null;
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, "s", $email);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            $user = $res ? mysqli_fetch_assoc($res) : null;
            mysqli_stmt_close($stmt);
        }

        $storedHash = (string) ($user['password'] ?? '');
        $pass_ok = false;
        if ($user && $storedHash !== '') {
            if (password_verify($password, $storedHash)) {
                $pass_ok = true;
            } elseif (hash_equals($storedHash, $password)) {
                $pass_ok = true;
                $upgraded = password_hash($password, PASSWORD_DEFAULT);
                $uidTmp = (int) ($user['id'] ?? 0);
                if ($uidTmp > 0) {
                    $up = @mysqli_prepare($conn, "UPDATE users SET password = ? WHERE id = ?");
                    if ($up) {
                        mysqli_stmt_bind_param($up, "si", $upgraded, $uidTmp);
                        mysqli_stmt_execute($up);
                        mysqli_stmt_close($up);
                    }
                }
            }
        }

        $db_role = hira_normalize_role((string) ($user['role'] ?? ''));
        $req_role = strtolower(trim($selected_role));

        if (!$pass_ok) {
            $error = 'Invalid email or password.';
        } elseif (isset($user['status']) && strcasecmp((string) $user['status'], 'Active') !== 0) {
            $error = 'Your account is inactive. Please contact hospital support.';
        } elseif ($req_role !== '' && $db_role !== '' && $db_role !== $req_role) {
            $error = 'Role mismatch: this account belongs to ' . role_label($db_role) . ', not ' . role_label($req_role) . '.';
        } else {
            session_regenerate_id(true);
            $u_name = $user['name'] ?? ($user['full_name'] ?? 'User');
            $u_role = $db_role !== '' ? $db_role : ($req_role !== '' ? $req_role : 'patient');
            $mustChange = !empty($user['must_change_password']) ? 1 : 0;

            $_SESSION['user_id']              = (int) $user['id'];
            $_SESSION['user_name']            = $u_name;
            $_SESSION['full_name']            = $u_name;
            $_SESSION['user_email']           = $user['email'];
            $_SESSION['email']                = $user['email'];
            $_SESSION['phone']                = $user['phone'] ?? '';
            $_SESSION['role']                 = $u_role;
            $_SESSION['must_change_password'] = $mustChange;

            if ($mustChange === 1 && $u_role !== 'patient') {
                header('Location: change_password.php');
                exit;
            }

            $redirect = (string) ($_SESSION['redirect_after_login'] ?? '');
            unset($_SESSION['redirect_after_login']);

            header('Location: ' . hira_safe_redirect_for_role($redirect, $u_role, $roleHome));
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Role-Based Login - HIRA General Hospital</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; }
        body { background: #f1f5f9; color: #1e293b; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
        .auth-card {
            background: #ffffff; width: 100%; max-width: 470px; border-radius: 14px; padding: 28px;
            border: 1px solid #e2e8f0; box-shadow: 0 12px 30px rgba(15, 23, 42, 0.08);
        }
        .brand { display: flex; align-items: center; justify-content: center; gap: 10px; margin-bottom: 8px; text-decoration: none; color: #0f172a; }
        .brand-icon {
            width: 36px; height: 36px; border-radius: 9px; background: #0d9488; color: #fff;
            display: inline-flex; align-items: center; justify-content: center; font-weight: 800; font-size: 20px;
        }
        .subtitle { text-align: center; color: #64748b; font-size: 14px; margin-bottom: 18px; }
        .alert { padding: 10px 12px; border-radius: 8px; font-size: 13.5px; margin-bottom: 14px; font-weight: 600; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
        .alert-success { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .form-group { margin-bottom: 14px; }
        .label-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 5px; }
        .form-group label { font-size: 13px; font-weight: 600; color: #334155; display: block; margin-bottom: 5px; }
        .label-row label { margin-bottom: 0; }
        .forgot-link { font-size: 12.5px; color: #0d9488; font-weight: 600; text-decoration: none; }
        .forgot-link:hover { text-decoration: underline; }
        .input-wrap { position: relative; }
        .form-group input, .form-group select {
            width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px;
            font-size: 14.5px; outline: none; background: #fff;
        }
        .form-group input:focus, .form-group select:focus { border-color: #0d9488; }
        .toggle-pass {
            position: absolute; right: 10px; top: 50%; transform: translateY(-50%);
            background: none; border: none; color: #64748b; font-size: 12px; font-weight: 600; cursor: pointer;
        }
        .btn-submit {
            width: 100%; background: #0d9488; color: #ffffff; border: none; padding: 11px;
            border-radius: 8px; font-size: 15px; font-weight: 600; cursor: pointer; margin-top: 4px;
        }
        .btn-submit:hover { background: #0f766e; }
        .demo-box { margin-top: 18px; padding-top: 14px; border-top: 1px solid #e2e8f0; }
        .demo-title { font-size: 12.5px; font-weight: 700; color: #475569; margin-bottom: 8px; text-align: center; }
        .demo-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 7px; }
        .demo-btn {
            background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 7px;
            padding: 7px 6px; font-size: 12px; font-weight: 600; color: #0f172a;
            cursor: pointer; text-align: center;
        }
        .demo-btn:hover { background: #f0fdfa; border-color: #0d9488; color: #0f766e; }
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
        <p class="subtitle">Role-Based System Login</p>

        <?php if ($success !== ''): ?>
            <div class="alert alert-success"><?php echo h($success); ?></div>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
            <div class="alert alert-error"><?php echo h($error); ?></div>
        <?php endif; ?>

        <form method="POST" id="loginForm">
            <div class="form-group">
                <label>Login As (Role)</label>
                <select name="role" id="loginRole">
                    <option value="">Auto-detect Role from Account</option>
                    <?php foreach ($allowed_roles as $r_key => $r_name): ?>
                        <option value="<?php echo h($r_key); ?>" <?php echo ($selected_role === $r_key) ? 'selected' : ''; ?>>
                            <?php echo h($r_name); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <div class="label-row">
                    <label>Email Address</label>
                </div>
                <input type="email" id="loginEmail" name="email" required value="<?php echo h($email); ?>" placeholder="name@hira.com">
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

        <div class="demo-box">
            <div class="demo-title">Quick Fill — All 6 System Actors (Password: 123456)</div>
            <div class="demo-grid">
                <button type="button" class="demo-btn" onclick="fillActor('admin', 'admin@hira.com')">Admin</button>
                <button type="button" class="demo-btn" onclick="fillActor('receptionist', 'reception@hira.com')">Receptionist</button>
                <button type="button" class="demo-btn" onclick="fillActor('doctor', 'doctor1@hira.com')">Doctor</button>
                <button type="button" class="demo-btn" onclick="fillActor('billing_staff', 'billing@hira.com')">Billing Staff</button>
                <button type="button" class="demo-btn" onclick="fillActor('lab_staff', 'lab@hira.com')">Lab Staff</button>
                <button type="button" class="demo-btn" onclick="fillActor('patient', 'patient@hira.com')">Patient</button>
            </div>
        </div>

        <div class="links">
            New patient? <a href="registration.php">Create a patient account</a><br><br>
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

        function fillActor(role, email) {
            document.getElementById('loginRole').value = role;
            document.getElementById('loginEmail').value = email;
            document.getElementById('loginPassword').value = '123456';
        }
    </script>
</body>
</html>
