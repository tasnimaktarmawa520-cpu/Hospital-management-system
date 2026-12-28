<?php
date_default_timezone_set('Asia/Dhaka');

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

$rawRole = strtolower(trim((string) ($_SESSION['role'] ?? 'patient')));
if (in_array($rawRole, ['super_admin', 'administrator'], true)) {
    $rawRole = 'admin';
}
if (in_array($rawRole, ['lab', 'laboratory_staff'], true)) {
    $rawRole = 'lab_staff';
}
if (in_array($rawRole, ['billing', 'accountant'], true)) {
    $rawRole = 'billing_staff';
}
if (!in_array($rawRole, ['patient', ''], true)) {
    header('Location: staff_profile.php');
    exit;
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

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

if (!function_exists('h')) {
    function h($v): string {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}

function hira_pp_table_exists(mysqli $conn, string $table): bool {
    $safe = mysqli_real_escape_string($conn, $table);
    $res = @mysqli_query($conn, "SHOW TABLES LIKE '{$safe}'");
    if (!$res) return false;
    $ok = mysqli_num_rows($res) > 0;
    mysqli_free_result($res);
    return $ok;
}

function hira_pp_columns(mysqli $conn, string $table): array {
    $cols = [];
    if (!hira_pp_table_exists($conn, $table)) return $cols;
    $res = @mysqli_query($conn, "SHOW COLUMNS FROM `{$table}`");
    if ($res) {
        while ($r = mysqli_fetch_assoc($res)) {
            $cols[] = strtolower((string) ($r['Field'] ?? ''));
        }
        mysqli_free_result($res);
    }
    return $cols;
}

function hira_pp_find_avatar(int $userId): string {
    $dir = __DIR__ . '/uploads/avatars';
    foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
        $path = $dir . '/user_' . $userId . '.' . $ext;
        if (is_file($path)) {
            return 'uploads/avatars/user_' . $userId . '.' . $ext . '?v=' . filemtime($path);
        }
    }
    return '';
}

function hira_pp_update_table(mysqli $conn, string $table, string $whereCol, int $targetId, array $data): void {
    if (!hira_pp_table_exists($conn, $table)) return;
    $cols = hira_pp_columns($conn, $table);
    if (!in_array($whereCol, $cols, true)) return;

    $sets = [];
    $types = '';
    $vals  = [];
    foreach ($data as $col => $val) {
        if (in_array($col, $cols, true)) {
            $sets[] = "`{$col}` = ?";
            $types .= 's';
            $vals[] = (string) $val;
        }
    }
    if (empty($sets)) return;

    $sql = "UPDATE `{$table}` SET " . implode(', ', $sets) . " WHERE `{$whereCol}` = ?";
    $types .= 'i';
    $vals[] = $targetId;

    $st = @mysqli_prepare($conn, $sql);
    if ($st) {
        mysqli_stmt_bind_param($st, $types, ...$vals);
        mysqli_stmt_execute($st);
        mysqli_stmt_close($st);
    }
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
$flash = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $avatarDir = __DIR__ . '/uploads/avatars';

    if ($action === 'upload_avatar' && !empty($_FILES['avatar']['name'])) {
        $err  = (int) ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE);
        $tmp  = (string) ($_FILES['avatar']['tmp_name'] ?? '');
        $size = (int) ($_FILES['avatar']['size'] ?? 0);

        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
            $flash = ['type' => 'error', 'msg' => 'Photo upload failed.'];
        } elseif ($size > 3 * 1024 * 1024) {
            $flash = ['type' => 'error', 'msg' => 'Image must be 3 MB or smaller.'];
        } else {
            $finfo = @getimagesize($tmp);
            $mime  = is_array($finfo) ? (string) ($finfo['mime'] ?? '') : '';
            $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            if (!isset($extMap[$mime])) {
                $flash = ['type' => 'error', 'msg' => 'Only JPG, PNG, or WEBP images are allowed.'];
            } else {
                if (!is_dir($avatarDir)) @mkdir($avatarDir, 0775, true);
                foreach (['jpg', 'jpeg', 'png', 'webp'] as $oldExt) {
                    $oldFile = $avatarDir . '/user_' . $userId . '.' . $oldExt;
                    if (is_file($oldFile)) @unlink($oldFile);
                }
                $relPath = 'uploads/avatars/user_' . $userId . '.' . $extMap[$mime];
                if (move_uploaded_file($tmp, __DIR__ . '/' . $relPath)) {
                    hira_pp_update_table($conn, 'users', 'id', $userId, ['avatar' => $relPath, 'profile_pic' => $relPath]);
                    hira_pp_update_table($conn, 'patients', 'user_id', $userId, ['avatar' => $relPath, 'profile_pic' => $relPath]);
                    $flash = ['type' => 'success', 'msg' => 'Profile picture updated.'];
                } else {
                    $flash = ['type' => 'error', 'msg' => 'Could not save photo on server.'];
                }
            }
        }
    } elseif ($action === 'remove_avatar') {
        foreach (['jpg', 'jpeg', 'png', 'webp'] as $oldExt) {
            $oldFile = $avatarDir . '/user_' . $userId . '.' . $oldExt;
            if (is_file($oldFile)) @unlink($oldFile);
        }
        hira_pp_update_table($conn, 'users', 'id', $userId, ['avatar' => '', 'profile_pic' => '']);
        hira_pp_update_table($conn, 'patients', 'user_id', $userId, ['avatar' => '', 'profile_pic' => '']);
        $flash = ['type' => 'success', 'msg' => 'Profile picture removed.'];
    } elseif ($action === 'update_profile') {
        $name    = trim((string) ($_POST['full_name'] ?? ''));
        $phone   = trim((string) ($_POST['phone'] ?? ''));
        $email   = trim((string) ($_POST['email'] ?? ''));
        $blood   = trim((string) ($_POST['blood_group'] ?? ''));
        $age     = trim((string) ($_POST['age'] ?? ''));
        $gender  = trim((string) ($_POST['gender'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));

        if ($name === '') {
            $flash = ['type' => 'error', 'msg' => 'Full name is required.'];
        } else {
            $payload = [
                'full_name'    => $name,
                'name'         => $name,
                'patient_name' => $name,
                'phone'        => $phone,
                'mobile'       => $phone,
                'email'        => $email,
                'blood_group'  => $blood,
                'age'          => $age,
                'gender'       => $gender,
                'address'      => $address,
            ];
            hira_pp_update_table($conn, 'users', 'id', $userId, $payload);
            $patCols = hira_pp_columns($conn, 'patients');
            $pWhere  = in_array('user_id', $patCols, true) ? 'user_id' : (in_array('id', $patCols, true) ? 'id' : '');
            if ($pWhere !== '') {
                hira_pp_update_table($conn, 'patients', $pWhere, $userId, $payload);
            }
            $_SESSION['full_name'] = $name;
            $_SESSION['name']      = $name;
            if ($email !== '') $_SESSION['email'] = $email;
            $flash = ['type' => 'success', 'msg' => 'Patient profile updated successfully.'];
        }
    } elseif ($action === 'change_password') {
        $currentPass = (string) ($_POST['current_password'] ?? '');
        $newPass     = (string) ($_POST['new_password'] ?? '');
        $confirmPass = (string) ($_POST['confirm_password'] ?? '');

        if (strlen($newPass) < 6) {
            $flash = ['type' => 'error', 'msg' => 'New password must be at least 6 characters.'];
        } elseif ($newPass !== $confirmPass) {
            $flash = ['type' => 'error', 'msg' => 'New password and confirmation do not match.'];
        } else {
            $uCols = hira_pp_columns($conn, 'users');
            $passCol = in_array('password_hash', $uCols, true) ? 'password_hash' : (in_array('password', $uCols, true) ? 'password' : '');
            if ($passCol === '') {
                $flash = ['type' => 'error', 'msg' => 'Password column not found.'];
            } else {
                $st = @mysqli_prepare($conn, "SELECT `{$passCol}` AS p_val FROM users WHERE id = ? LIMIT 1");
                $dbPass = '';
                if ($st) {
                    mysqli_stmt_bind_param($st, "i", $userId);
                    mysqli_stmt_execute($st);
                    $res = mysqli_stmt_get_result($st);
                    if ($res && ($row = mysqli_fetch_assoc($res))) {
                        $dbPass = (string) ($row['p_val'] ?? '');
                    }
                    mysqli_stmt_close($st);
                }
                $ok = ($dbPass !== '' && (password_verify($currentPass, $dbPass) || hash_equals($dbPass, $currentPass)));
                if (!$ok) {
                    $flash = ['type' => 'error', 'msg' => 'Current password is incorrect.'];
                } else {
                    $hash = password_hash($newPass, PASSWORD_DEFAULT);
                    $up = @mysqli_prepare($conn, "UPDATE users SET `{$passCol}` = ? WHERE id = ?");
                    if ($up) {
                        mysqli_stmt_bind_param($up, "si", $hash, $userId);
                        mysqli_stmt_execute($up);
                        mysqli_stmt_close($up);
                        $flash = ['type' => 'success', 'msg' => 'Password updated successfully.'];
                    }
                }
            }
        }
    }
}

$profile = [
    'id' => $userId, 'name' => 'Patient #' . $userId, 'email' => '', 'phone' => '',
    'blood_group' => '', 'age' => '', 'gender' => '', 'address' => '', 'role' => 'patient', 'avatar_db' => '',
];
$st = @mysqli_prepare($conn, "SELECT * FROM users WHERE id = ? LIMIT 1");
if ($st) {
    mysqli_stmt_bind_param($st, "i", $userId);
    mysqli_stmt_execute($st);
    $res = mysqli_stmt_get_result($st);
    if ($res && ($u = mysqli_fetch_assoc($res))) {
        $profile['name']        = (string) ($u['full_name'] ?? $u['name'] ?? $u['patient_name'] ?? $profile['name']);
        $profile['email']       = (string) ($u['email'] ?? '');
        $profile['phone']       = (string) ($u['phone'] ?? $u['mobile'] ?? '');
        $profile['blood_group'] = (string) ($u['blood_group'] ?? '');
        $profile['age']         = (string) ($u['age'] ?? '');
        $profile['gender']      = (string) ($u['gender'] ?? '');
        $profile['address']     = (string) ($u['address'] ?? '');
        $profile['avatar_db']   = (string) ($u['avatar'] ?? $u['profile_pic'] ?? '');
    }
    mysqli_stmt_close($st);
}

$avatarUrl = hira_pp_find_avatar($userId);
if ($avatarUrl === '' && $profile['avatar_db'] !== '') {
    $cleanDb = ltrim(str_replace('\\', '/', $profile['avatar_db']), '/');
    if (is_file(__DIR__ . '/' . $cleanDb)) {
        $avatarUrl = $cleanDb . '?v=' . filemtime(__DIR__ . '/' . $cleanDb);
    }
}
$initials = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $profile['name']), 0, 2) ?: 'P');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Patient Profile - HIRA General Hospital</title>
    <style>
        :root { --teal:#0d9488; --teal-dark:#0f766e; --slate:#0f172a; --bg:#eef4f6; --border:#e2e8f0; }
        * { box-sizing:border-box; font-family:"Segoe UI",Tahoma,Geneva,Verdana,sans-serif; }
        body { margin:0; background:var(--bg); color:var(--slate); }
        .topbar { background:var(--slate); color:#fff; padding:14px 24px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; }
        .brand { font-weight:800; font-size:18px; color:#fff; text-decoration:none; }
        .nav { display:flex; gap:8px; flex-wrap:wrap; }
        .nav a { color:#e2e8f0; text-decoration:none; padding:8px 14px; border-radius:8px; font-weight:600; font-size:14px; }
        .nav a.active { background:var(--teal); color:#fff; }
        .nav a.logout { background:#dc2626; color:#fff; }
        .wrap { max-width:940px; margin:28px auto; padding:0 18px; }
        .card { background:#fff; border:1px solid var(--border); border-radius:18px; padding:26px; box-shadow:0 8px 24px rgba(15,23,42,.05); margin-bottom:20px; }
        .profile-head { display:flex; gap:22px; align-items:center; flex-wrap:wrap; padding-bottom:20px; border-bottom:1px solid var(--border); }
        .avatar-box { width:108px; height:108px; border-radius:50%; overflow:hidden; border:3px solid var(--teal); background:#f0fdfa; display:flex; align-items:center; justify-content:center; font-size:32px; font-weight:800; color:var(--teal-dark); flex-shrink:0; }
        .avatar-box img { width:100%; height:100%; object-fit:cover; }
        .upload-row { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-top:10px; }
        .btn { background:linear-gradient(135deg,var(--teal),var(--teal-dark)); color:#fff; border:none; padding:9px 16px; border-radius:9px; font-weight:700; cursor:pointer; font-size:13.5px; }
        .btn-del { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; }
        .form-grid { display:grid; grid-template-columns:repeat(2,1fr); gap:14px; margin-top:16px; }
        .field label { display:block; font-size:12px; font-weight:700; color:#475569; text-transform:uppercase; margin-bottom:6px; }
        .field input, .field select { width:100%; padding:10px 12px; border:1.5px solid #cbd5e1; border-radius:10px; font-size:14.5px; }
        .flash { padding:12px 16px; border-radius:12px; margin-bottom:16px; font-weight:700; }
        .flash.ok { background:#dcfce7; color:#166534; }
        .flash.err { background:#fef2f2; color:#991b1b; }
        @media (max-width:640px) { .form-grid { grid-template-columns:1fr; } }
    </style>
</head>
<body>
<div class="topbar">
    <a href="index.php" class="brand">+ HIRA General Hospital</a>
    <div class="nav">
        <a href="index.php">Portal Home</a>
        <a href="doctors.php">Doctors</a>
        <a href="appointments.php">Appointments</a>
        <a href="lab_tests.php">Lab Tests</a>
        <a href="billing.php">Billing</a>
        <a href="patient_profile.php" class="active">Profile</a>
        <a href="logout.php" class="logout">Logout</a>
    </div>
</div>
<div class="wrap">
    <?php if ($flash): ?><div class="flash <?= $flash['type'] === 'error' ? 'err' : 'ok' ?>"><?= h($flash['msg']) ?></div><?php endif; ?>
    <div class="card">
        <div class="profile-head">
            <div class="avatar-box">
                <?php if ($avatarUrl !== ''): ?><img src="<?= h($avatarUrl) ?>" alt="Profile Picture"><?php else: ?><?= h($initials) ?><?php endif; ?>
            </div>
            <div style="flex:1;min-width:240px;">
                <h1 style="margin:0;font-size:26px;"><?= h($profile['name']) ?></h1>
                <div style="color:#64748b;font-size:13.5px;margin-top:4px;">Patient ID: #<?= (int) $profile['id'] ?> &bull; Role: PATIENT</div>
                <form method="POST" enctype="multipart/form-data" class="upload-row">
                    <input type="hidden" name="action" value="upload_avatar">
                    <input type="file" name="avatar" accept="image/jpeg,image/png,image/webp" required>
                    <button type="submit" class="btn">Upload Photo</button>
                </form>
                <?php if ($avatarUrl !== ''): ?>
                    <form method="POST" style="display:inline-block;margin-top:6px;">
                        <input type="hidden" name="action" value="remove_avatar">
                        <button type="submit" class="btn btn-del">Remove Photo</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
        <form method="POST" style="margin-top:20px;">
            <input type="hidden" name="action" value="update_profile">
            <h2 style="margin:0;font-size:18px;">Patient Details</h2>
            <div class="form-grid">
                <div class="field"><label>Full Name</label><input type="text" name="full_name" value="<?= h($profile['name']) ?>" required></div>
                <div class="field"><label>Phone</label><input type="text" name="phone" value="<?= h($profile['phone']) ?>"></div>
                <div class="field"><label>Email</label><input type="email" name="email" value="<?= h($profile['email']) ?>"></div>
                <div class="field"><label>Blood Group</label><input type="text" name="blood_group" value="<?= h($profile['blood_group']) ?>" placeholder="e.g. B-, O+, A+"></div>
                <div class="field"><label>Age</label><input type="text" name="age" value="<?= h($profile['age']) ?>"></div>
                <div class="field"><label>Gender</label>
                    <select name="gender">
                        <?php foreach (['', 'Male', 'Female', 'Other'] as $g): ?>
                            <option value="<?= h($g) ?>" <?= strcasecmp($profile['gender'], $g) === 0 ? 'selected' : '' ?>><?= $g === '' ? 'Select' : h($g) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field" style="grid-column:1 / -1;"><label>Address</label><input type="text" name="address" value="<?= h($profile['address']) ?>"></div>
            </div>
            <div style="margin-top:16px;"><button type="submit" class="btn">Save Profile Changes</button></div>
        </form>
    </div>
    <div class="card">
        <form method="POST">
            <input type="hidden" name="action" value="change_password">
            <h2 style="margin:0;font-size:18px;">Change Password</h2>
            <div class="form-grid">
                <div class="field" style="grid-column:1 / -1;"><label>Current Password</label><input type="password" name="current_password" required></div>
                <div class="field"><label>New Password</label><input type="password" name="new_password" minlength="6" required></div>
                <div class="field"><label>Confirm New Password</label><input type="password" name="confirm_password" minlength="6" required></div>
            </div>
            <div style="margin-top:16px;"><button type="submit" class="btn">Update Password</button></div>
        </form>
    </div>
</div>
</body>
</html>
