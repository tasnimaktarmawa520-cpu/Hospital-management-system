<?php
date_default_timezone_set('Asia/Dhaka');

require_once __DIR__ . '/db.php';
if (file_exists(__DIR__ . '/auth.php')) {
    require_once __DIR__ . '/auth.php';
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

if (!function_exists('h')) {
    function h($v): string {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}

$isLoggedIn = function_exists('is_logged_in') ? is_logged_in() : (!empty($_SESSION['user_id']) || !empty($_SESSION['id']));
$role       = $isLoggedIn ? strtolower(trim((string) ($_SESSION['role'] ?? 'patient'))) : 'guest';
if (in_array($role, ['super_admin', 'administrator'], true)) {
    $role = 'admin';
}
if (!$isLoggedIn || $role !== 'admin') {
    header('Location: login.php?msg=admin_required');
    exit;
}

$currentUserId     = (int) ($_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);
$userName          = (string) ($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['email'] ?? 'Admin');
$allowedStaffRoles = ['doctor', 'receptionist', 'billing_staff', 'lab_staff'];

$notice      = (string) ($_SESSION['usr_flash_notice'] ?? '');
$error       = (string) ($_SESSION['usr_flash_error'] ?? '');
$tempPassBox = (string) ($_SESSION['usr_temp_pass'] ?? '');
unset($_SESSION['usr_flash_notice'], $_SESSION['usr_flash_error'], $_SESSION['usr_temp_pass']);

$existingCols = [];
if (isset($conn) && ($conn instanceof mysqli)) {
    $colRes = @mysqli_query($conn, "SHOW COLUMNS FROM users");
    if ($colRes) {
        while ($cr = mysqli_fetch_assoc($colRes)) {
            $existingCols[strtolower((string) ($cr['Field'] ?? ''))] = true;
        }
        mysqli_free_result($colRes);
    }

    if (!isset($existingCols['must_change_password'])) {
        @mysqli_query($conn, "ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0");
        $existingCols['must_change_password'] = true;
    }
    if (!isset($existingCols['password_updated_at'])) {
        @mysqli_query($conn, "ALTER TABLE users ADD COLUMN password_updated_at DATETIME NULL");
        $existingCols['password_updated_at'] = true;
    }
    if (!isset($existingCols['status'])) {
        @mysqli_query($conn, "ALTER TABLE users ADD COLUMN status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active'");
        $existingCols['status'] = true;
    }
}

function generateTempPassword(int $len = 8): string {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $out = '';
    for ($i = 0; $i < $len; $i++) {
        $out .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $out;
}

// 1) Admin creates Staff / Doctor account (@hira.com only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_staff_user'])) {
    $fullName  = trim((string) ($_POST['full_name'] ?? ''));
    $email     = strtolower(trim((string) ($_POST['email'] ?? '')));
    $phone     = trim((string) ($_POST['phone'] ?? ''));
    $newRole   = strtolower(trim((string) ($_POST['role'] ?? 'doctor')));
    $plainPass = trim((string) ($_POST['initial_password'] ?? ''));

    if (!in_array($newRole, $allowedStaffRoles, true)) {
        $_SESSION['usr_flash_error'] = 'Invalid role.';
    } elseif ($fullName === '' || $email === '') {
        $_SESSION['usr_flash_error'] = 'Full Name and @hira.com Email are required.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || !str_ends_with($email, '@hira.com')) {
        $_SESSION['usr_flash_error'] = 'Staff/Doctor email must end with @hira.com.';
    } elseif (!isset($conn) || !($conn instanceof mysqli)) {
        $_SESSION['usr_flash_error'] = 'Database connection missing.';
    } else {
        if ($plainPass === '') {
            $plainPass = generateTempPassword(8);
        }
        $hash = password_hash($plainPass, PASSWORD_DEFAULT);

        $chk = @mysqli_prepare($conn, "SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1");
        $exists = false;
        if ($chk) {
            mysqli_stmt_bind_param($chk, "s", $email);
            mysqli_stmt_execute($chk);
            $rChk = mysqli_stmt_get_result($chk);
            $exists = ($rChk && mysqli_fetch_assoc($rChk));
            mysqli_stmt_close($chk);
        }

        if ($exists) {
            $_SESSION['usr_flash_error'] = 'An account with this email already exists.';
        } else {
            $cols = [];
            $vals = [];
            $data = [
                'full_name'            => $fullName,
                'name'                 => $fullName,
                'email'                => $email,
                'phone'                => $phone,
                'role'                 => $newRole,
                'status'               => 'Active',
                'password'             => $hash,
                'must_change_password' => 1,
                'password_updated_at'  => date('Y-m-d H:i:s'),
            ];
            foreach ($data as $k => $v) {
                if (isset($existingCols[$k])) {
                    $cols[] = "`{$k}`";
                    $vals[] = is_int($v) ? (string) $v : "'" . mysqli_real_escape_string($conn, (string) $v) . "'";
                }
            }

            $sqlIns = "INSERT INTO users (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ")";
            if (mysqli_query($conn, $sqlIns)) {
                $_SESSION['usr_flash_notice'] = "Created {$newRole} account for {$fullName} ({$email}).";
                $_SESSION['usr_temp_pass']  = $plainPass;
            } else {
                $_SESSION['usr_flash_error'] = 'Failed: ' . mysqli_error($conn);
            }
        }
    }
    header('Location: admin_users.php');
    exit;
}

// 2) Admin resets Staff / Doctor password
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_user_password'])) {
    $targetId = (int) ($_POST['target_user_id'] ?? 0);
    $newPlain = trim((string) ($_POST['new_password'] ?? ''));

    if ($targetId > 0 && isset($conn) && ($conn instanceof mysqli)) {
        $st = mysqli_prepare($conn, "SELECT id, email, role FROM users WHERE id = ? LIMIT 1");
        mysqli_stmt_bind_param($st, "i", $targetId);
        mysqli_stmt_execute($st);
        $res = mysqli_stmt_get_result($st);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($st);

        $targetRole = strtolower(trim((string) ($row['role'] ?? '')));
        if (!$row || !in_array($targetRole, $allowedStaffRoles, true)) {
            $_SESSION['usr_flash_error'] = 'Only staff/doctor accounts can be reset here.';
        } else {
            if ($newPlain === '') {
                $newPlain = generateTempPassword(8);
            }
            $hash = password_hash($newPlain, PASSWORD_DEFAULT);
            $now  = date('Y-m-d H:i:s');

            $upd = mysqli_prepare($conn, "UPDATE users SET password = ?, must_change_password = 1, password_updated_at = ? WHERE id = ? AND LOWER(role) IN ('doctor','receptionist','billing_staff','lab_staff')");
            mysqli_stmt_bind_param($upd, "ssi", $hash, $now, $targetId);
            if (mysqli_stmt_execute($upd)) {
                $_SESSION['usr_flash_notice'] = "Password reset for {$row['email']}.";
                $_SESSION['usr_temp_pass']  = $newPlain;
            }
            mysqli_stmt_close($upd);
        }
    }
    header('Location: admin_users.php');
    exit;
}

// 3) Admin toggles Active / Inactive status
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_user_status'])) {
    $targetId = (int) ($_POST['target_user_id'] ?? 0);
    if ($targetId === $currentUserId) {
        $_SESSION['usr_flash_error'] = 'You cannot deactivate your own admin account.';
    } elseif ($targetId > 0 && isset($conn) && ($conn instanceof mysqli)) {
        $st = mysqli_prepare($conn, "SELECT id, email, role, status FROM users WHERE id = ? LIMIT 1");
        mysqli_stmt_bind_param($st, "i", $targetId);
        mysqli_stmt_execute($st);
        $res = mysqli_stmt_get_result($st);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($st);

        $targetRole = strtolower(trim((string) ($row['role'] ?? '')));
        if ($row && in_array($targetRole, $allowedStaffRoles, true)) {
            $next = strcasecmp((string) ($row['status'] ?? 'Active'), 'Active') === 0 ? 'Inactive' : 'Active';
            $upd = mysqli_prepare($conn, "UPDATE users SET status = ? WHERE id = ? AND LOWER(role) IN ('doctor','receptionist','billing_staff','lab_staff')");
            mysqli_stmt_bind_param($upd, "si", $next, $targetId);
            mysqli_stmt_execute($upd);
            mysqli_stmt_close($upd);
            $_SESSION['usr_flash_notice'] = "{$row['email']} set to {$next}.";
        }
    }
    header('Location: admin_users.php');
    exit;
}

// Practicum staff & doctors only
$staffUsers = [];
if (isset($conn) && ($conn instanceof mysqli)) {
    $resU = @mysqli_query($conn, "SELECT * FROM users WHERE LOWER(role) IN ('doctor','receptionist','billing_staff','lab_staff') ORDER BY id DESC LIMIT 200");
    if ($resU) {
        while ($r = mysqli_fetch_assoc($resU)) {
            $staffUsers[] = $r;
        }
        mysqli_free_result($resU);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff &amp; Doctor Accounts - HIRA General Hospital</title>
    <style>
        * { box-sizing:border-box; font-family:"Segoe UI",Tahoma,Geneva,Verdana,sans-serif; }
        body { margin:0; background:#eef4f6; color:#0f172a; }
        .topbar { background:#081726; color:#fff; padding:14px 24px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; }
        .brand { color:#fff; text-decoration:none; font-weight:800; font-size:18px; }
        .nav { display:flex; gap:10px; align-items:center; font-size:14px; flex-wrap:wrap; }
        .nav a { color:#e2e8f0; text-decoration:none; padding:7px 12px; border-radius:8px; font-weight:600; }
        .nav a.active { background:#0d9488; color:#fff; }
        .wrap { max-width:1200px; margin:26px auto; padding:0 18px; }
        .card { background:#fff; border:1px solid #e2e8f0; border-radius:20px; padding:24px; margin-bottom:20px; box-shadow:0 10px 26px rgba(15,23,42,.05); }
        .grid { display:grid; grid-template-columns:repeat(3, 1fr); gap:14px; }
        label { display:block; font-size:13px; font-weight:700; color:#334155; margin-bottom:6px; }
        input, select { width:100%; padding:10px 12px; border:1px solid #cbd5e1; border-radius:9px; font-size:14px; background:#fff; }
        .btn-teal { background:#0f766e; color:#fff; border:none; padding:11px 16px; border-radius:9px; font-weight:700; cursor:pointer; }
        .btn-dark { background:#081726; color:#fff; border:none; padding:8px 12px; border-radius:8px; font-weight:700; cursor:pointer; font-size:12.5px; }
        .btn-soft { background:#e2e8f0; color:#0f172a; border:none; padding:6px 10px; border-radius:7px; font-weight:700; cursor:pointer; font-size:12px; }
        .btn-copy { background:#0284c7; color:#fff; border:none; padding:6px 12px; border-radius:7px; font-weight:700; cursor:pointer; font-size:12.5px; }
        table { width:100%; border-collapse:collapse; font-size:14px; }
        th, td { text-align:left; padding:12px; border-bottom:1px solid #eef2f6; vertical-align:middle; }
        th { background:#f8fafc; color:#334155; font-size:13px; }
        .pill { background:#dbeafe; color:#1d4ed8; padding:3px 9px; border-radius:7px; font-size:12px; font-weight:700; text-transform:uppercase; }
        .pill-warn { background:#fef3c7; color:#b45309; padding:3px 8px; border-radius:7px; font-size:11.5px; font-weight:700; display:inline-block; }
        .pill-ok { background:#dcfce7; color:#15803d; padding:3px 8px; border-radius:7px; font-size:11.5px; font-weight:700; display:inline-block; }
        .pill-off { background:#fee2e2; color:#991b1b; padding:3px 8px; border-radius:7px; font-size:11.5px; font-weight:700; display:inline-block; }
        .alert-ok { background:#dcfce7; color:#166534; padding:12px 16px; border-radius:10px; margin-bottom:14px; font-weight:700; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
        .alert-err { background:#fef2f2; color:#991b1b; padding:12px 16px; border-radius:10px; margin-bottom:14px; font-weight:700; }
        .temp-chip { background:#081726; color:#2dd4bf; padding:4px 10px; border-radius:6px; font-family:monospace; }
        @media (max-width:860px) { .grid { grid-template-columns:1fr; } }
    </style>
</head>
<body>
<div class="topbar">
    <a href="dashboard.php" class="brand">+ HIRA General Hospital</a>
    <div class="nav">
        <a href="dashboard.php">Dashboard</a>
        <a href="appointments.php">Appointments</a>
        <a href="lab_tests.php">Lab Tests</a>
        <a href="billing.php">Billing</a>
        <a href="admin_staff_payroll.php">Payroll</a>
        <a href="admin_users.php" class="active">Staff Accounts</a>
        <a href="logout.php">Logout (<?= h($userName) ?>)</a>
    </div>
</div>

<div class="wrap">
    <?php if ($notice !== ''): ?>
        <div class="alert-ok">
            <div>
                <?= h($notice) ?>
                <?php if ($tempPassBox !== ''): ?>
                    Temp Pass: <span class="temp-chip" id="tempPassVal"><?= h($tempPassBox) ?></span>
                <?php endif; ?>
            </div>
            <?php if ($tempPassBox !== ''): ?>
                <button type="button" class="btn-copy" onclick="copyTempPass()">Copy</button>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert-err"><?= h($error) ?></div><?php endif; ?>

    <div class="card">
        <h2 style="margin:0 0 14px;">Create Staff / Doctor Account (Patients Self-Register)</h2>
        <form method="POST">
            <div class="grid">
                <div><label>Full Name *</label><input type="text" name="full_name" required></div>
                <div><label>Email (@hira.com) *</label><input type="email" name="email" placeholder="doctor3@hira.com" required></div>
                <div><label>Phone</label><input type="text" name="phone" placeholder="017XXXXXXXX"></div>
                <div>
                    <label>Role *</label>
                    <select name="role" required>
                        <option value="doctor">Doctor</option>
                        <option value="receptionist">Receptionist</option>
                        <option value="billing_staff">Billing Staff</option>
                        <option value="lab_staff">Laboratory Staff</option>
                    </select>
                </div>
                <div><label>Temp Password (blank = auto)</label><input type="text" name="initial_password" placeholder="8-char auto"></div>
                <div style="display:flex;align-items:end;"><button type="submit" name="create_staff_user" class="btn-teal" style="width:100%;">Create Account</button></div>
            </div>
        </form>
    </div>

    <div class="card">
        <h2 style="margin:0 0 14px;">Staff &amp; Doctor Accounts (<?= count($staffUsers) ?>)</h2>
        <div style="overflow-x:auto;">
            <table>
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Email / Phone</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Password</th>
                        <th>Reset</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($staffUsers)): ?>
                    <tr><td colspan="6">No staff or doctor accounts found.</td></tr>
                <?php else: foreach ($staffUsers as $u): ?>
                    <?php
                        $nm        = (string) ($u['full_name'] ?? $u['name'] ?? 'User');
                        $mustChg   = !empty($u['must_change_password']);
                        $accStatus = strcasecmp((string) ($u['status'] ?? 'Active'), 'Active') === 0 ? 'Active' : 'Inactive';
                    ?>
                    <tr>
                        <td><strong><?= h($nm) ?></strong></td>
                        <td><?= h($u['email'] ?? '') ?><div style="font-size:12px;color:#64748b;"><?= h($u['phone'] ?? '-') ?></div></td>
                        <td><span class="pill"><?= h($u['role'] ?? '') ?></span></td>
                        <td>
                            <span class="<?= $accStatus === 'Active' ? 'pill-ok' : 'pill-off' ?>"><?= h($accStatus) ?></span>
                            <form method="POST" style="margin-top:6px;">
                                <input type="hidden" name="target_user_id" value="<?= (int) $u['id'] ?>">
                                <button type="submit" name="toggle_user_status" class="btn-soft">
                                    <?= $accStatus === 'Active' ? 'Deactivate' : 'Activate' ?>
                                </button>
                            </form>
                        </td>
                        <td>
                            <span class="<?= $mustChg ? 'pill-warn' : 'pill-ok' ?>">
                                <?= $mustChg ? 'Temp (Must Change)' : 'Changed' ?>
                            </span>
                        </td>
                        <td>
                            <form method="POST" style="display:flex;gap:8px;align-items:center;margin:0;">
                                <input type="hidden" name="target_user_id" value="<?= (int) $u['id'] ?>">
                                <input type="text" name="new_password" placeholder="Blank = auto" style="max-width:150px;padding:7px 10px;">
                                <button type="submit" name="reset_user_password" class="btn-dark">Reset</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<script>
function copyTempPass() {
    const el = document.getElementById('tempPassVal');
    if (!el) return;
    const t = el.textContent.trim();
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(t).then(() => alert('Copied: ' + t));
    } else {
        prompt('Copy password:', t);
    }
}
</script>
</body>
</html>
