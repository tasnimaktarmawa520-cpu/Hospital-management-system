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

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

if (!function_exists('h')) {
    function h($v): string {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}

function hira_sp_norm_role(string $r): string {
    $r = strtolower(trim($r));
    if (in_array($r, ['super_admin', 'administrator'], true)) return 'admin';
    if (in_array($r, ['lab', 'laboratory_staff'], true)) return 'lab_staff';
    if (in_array($r, ['billing', 'accountant'], true)) return 'billing_staff';
    return $r !== '' ? $r : 'patient';
}

$sessionUserId = (int) ($_SESSION['user_id'] ?? 0);
$sessionRole   = hira_sp_norm_role((string) ($_SESSION['role'] ?? 'patient'));

if ($sessionRole === 'patient') {
    header('Location: patient_profile.php');
    exit;
}

$isAdminSess = ($sessionRole === 'admin');
$targetId    = ($isAdminSess && isset($_GET['user_id']) && (int) $_GET['user_id'] > 0)
    ? (int) $_GET['user_id']
    : $sessionUserId;

$cols = [];
$cRes = @mysqli_query($conn, "SHOW COLUMNS FROM users");
if ($cRes) {
    while ($cr = mysqli_fetch_assoc($cRes)) {
        $cols[strtolower((string) ($cr['Field'] ?? ''))] = true;
    }
    mysqli_free_result($cRes);
}

$extraCols = [
    'department'    => "VARCHAR(120) NULL",
    'designation'   => "VARCHAR(120) NULL",
    'shift'         => "VARCHAR(80) NULL",
    'room_no'       => "VARCHAR(60) NULL",
    'qualification' => "VARCHAR(150) NULL",
    'address'       => "TEXT NULL",
    'photo'         => "VARCHAR(255) NULL",
];
foreach ($extraCols as $col => $def) {
    if (!isset($cols[$col])) {
        @mysqli_query($conn, "ALTER TABLE users ADD COLUMN `{$col}` {$def}");
        $cols[$col] = true;
    }
}

$flash = null;
$targetQuery = ($isAdminSess && $targetId !== $sessionUserId) ? ('?user_id=' . $targetId) : '';

// Load current photo path before actions
$currentPhotoDb = '';
$stCur = @mysqli_prepare($conn, "SELECT photo FROM users WHERE id = ? LIMIT 1");
if ($stCur) {
    mysqli_stmt_bind_param($stCur, "i", $targetId);
    mysqli_stmt_execute($stCur);
    $rCur = mysqli_stmt_get_result($stCur);
    if ($rCur && ($crRow = mysqli_fetch_assoc($rCur))) {
        $currentPhotoDb = (string) ($crRow['photo'] ?? '');
    }
    mysqli_stmt_close($stCur);
}

// Save staff profile
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_staff_profile'])) {
    $name  = trim((string) ($_POST['full_name'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $dept  = trim((string) ($_POST['department'] ?? ''));
    $desig = trim((string) ($_POST['designation'] ?? ''));
    $shift = trim((string) ($_POST['shift'] ?? ''));
    $room  = trim((string) ($_POST['room_no'] ?? ''));
    $qual  = trim((string) ($_POST['qualification'] ?? ''));
    $addr  = trim((string) ($_POST['address'] ?? ''));

    if ($name === '') {
        $_SESSION['sp_flash'] = ['type' => 'error', 'msg' => 'Full name is required.'];
    } else {
        $sets = []; $types = ''; $vals = [];
        $map = [
            'full_name' => $name, 'name' => $name, 'phone' => $phone, 'department' => $dept,
            'designation' => $desig, 'shift' => $shift, 'room_no' => $room,
            'qualification' => $qual, 'address' => $addr,
        ];
        foreach ($map as $k => $v) {
            if (isset($cols[$k])) { $sets[] = "`{$k}` = ?"; $types .= 's'; $vals[] = $v; }
        }
        if (!empty($sets)) {
            $sql = "UPDATE users SET " . implode(', ', $sets) . " WHERE id = ?";
            $types .= 'i'; $vals[] = $targetId;
            $st = @mysqli_prepare($conn, $sql);
            if ($st) {
                mysqli_stmt_bind_param($st, $types, ...$vals);
                mysqli_stmt_execute($st);
                mysqli_stmt_close($st);
                if ($targetId === $sessionUserId) {
                    $_SESSION['full_name'] = $name; $_SESSION['name'] = $name; $_SESSION['phone'] = $phone;
                }
                $_SESSION['sp_flash'] = ['type' => 'success', 'msg' => 'Staff profile updated.'];
            }
        }
    }
    header('Location: staff_profile.php' . $targetQuery);
    exit;
}

// Upload photo (all staff & admin)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_photo']) && !empty($_FILES['photo']['name'])) {
    $tmp = (string) ($_FILES['photo']['tmp_name'] ?? '');
    $info = is_uploaded_file($tmp) ? @getimagesize($tmp) : false;
    $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
    if (isset($extMap[$mime])) {
        $dir = __DIR__ . '/uploads/avatars';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        foreach (glob($dir . '/user_' . $targetId . '.*') ?: [] as $oldFile) {
            @unlink($oldFile);
        }
        $rel = 'uploads/avatars/user_' . $targetId . '.' . $extMap[$mime];
        if (move_uploaded_file($tmp, __DIR__ . '/' . $rel)) {
            if (isset($cols['photo'])) {
                $st = @mysqli_prepare($conn, "UPDATE users SET photo = ? WHERE id = ?");
                if ($st) { mysqli_stmt_bind_param($st, "si", $rel, $targetId); mysqli_stmt_execute($st); mysqli_stmt_close($st); }
            }
            $_SESSION['sp_flash'] = ['type' => 'success', 'msg' => 'Photo updated.'];
        }
    } else {
        $_SESSION['sp_flash'] = ['type' => 'error', 'msg' => 'Only JPG, PNG, or WEBP allowed.'];
    }
    header('Location: staff_profile.php' . $targetQuery);
    exit;
}

// Remove / delete photo (all staff & admin)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remove_photo'])) {
    $avatarDir = __DIR__ . '/uploads/avatars';
    foreach (glob($avatarDir . '/user_' . $targetId . '.*') ?: [] as $oldFile) {
        @unlink($oldFile);
    }
    if ($currentPhotoDb !== '') {
        $oldAbs = realpath(__DIR__ . '/' . ltrim($currentPhotoDb, '/'));
        $dirAbs = realpath($avatarDir);
        if ($oldAbs && $dirAbs && str_starts_with($oldAbs, $dirAbs) && is_file($oldAbs)) {
            @unlink($oldAbs);
        }
    }
    if (isset($cols['photo'])) {
        $st = @mysqli_prepare($conn, "UPDATE users SET photo = NULL WHERE id = ?");
        if ($st) {
            mysqli_stmt_bind_param($st, "i", $targetId);
            mysqli_stmt_execute($st);
            mysqli_stmt_close($st);
        }
    }
    $_SESSION['sp_flash'] = ['type' => 'success', 'msg' => 'Photo removed.'];
    header('Location: staff_profile.php' . $targetQuery);
    exit;
}

// Change password
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $currPass = (string) ($_POST['current_password'] ?? '');
    $newPass  = (string) ($_POST['new_password'] ?? '');
    $confPass = (string) ($_POST['confirm_password'] ?? '');

    if (strlen($newPass) < 6) {
        $_SESSION['sp_flash'] = ['type' => 'error', 'msg' => 'New password must be at least 6 characters.'];
    } elseif ($newPass !== $confPass) {
        $_SESSION['sp_flash'] = ['type' => 'error', 'msg' => 'New password and confirmation do not match.'];
    } else {
        $passCol = isset($cols['password_hash']) ? 'password_hash' : (isset($cols['password']) ? 'password' : '');
        if ($passCol === '') {
            $_SESSION['sp_flash'] = ['type' => 'error', 'msg' => 'Password column not found in users table.'];
        } else {
            $dbPass = '';
            $st = @mysqli_prepare($conn, "SELECT `{$passCol}` AS p_val FROM users WHERE id = ? LIMIT 1");
            if ($st) {
                mysqli_stmt_bind_param($st, "i", $targetId);
                mysqli_stmt_execute($st);
                $res = mysqli_stmt_get_result($st);
                if ($res && ($row = mysqli_fetch_assoc($res))) {
                    $dbPass = (string) ($row['p_val'] ?? '');
                }
                mysqli_stmt_close($st);
            }

            $isAdminResetOther = ($isAdminSess && $targetId !== $sessionUserId);
            $verified = $isAdminResetOther
                || ($dbPass !== '' && (password_verify($currPass, $dbPass) || hash_equals($dbPass, $currPass)));

            if (!$verified) {
                $_SESSION['sp_flash'] = ['type' => 'error', 'msg' => 'Current password is incorrect.'];
            } else {
                $hash = password_hash($newPass, PASSWORD_DEFAULT);
                $sqlPw = "UPDATE users SET `{$passCol}` = ?"
                    . (isset($cols['must_change_password']) ? ", must_change_password = 0" : "")
                    . " WHERE id = ?";
                $up = @mysqli_prepare($conn, $sqlPw);
                if ($up) {
                    mysqli_stmt_bind_param($up, "si", $hash, $targetId);
                    if (mysqli_stmt_execute($up)) {
                        $_SESSION['sp_flash'] = ['type' => 'success', 'msg' => 'Password changed successfully.'];
                    } else {
                        $_SESSION['sp_flash'] = ['type' => 'error', 'msg' => 'Could not update password.'];
                    }
                    mysqli_stmt_close($up);
                }
            }
        }
    }
    header('Location: staff_profile.php' . $targetQuery);
    exit;
}

if (!empty($_SESSION['sp_flash'])) {
    $flash = $_SESSION['sp_flash'];
    unset($_SESSION['sp_flash']);
}

// Load staff row
$staff = [
    'id' => $targetId, 'name' => 'Staff #' . $targetId, 'email' => '', 'phone' => '',
    'role' => $sessionRole, 'status' => 'Active', 'department' => '', 'designation' => '',
    'shift' => '', 'room_no' => '', 'qualification' => '', 'address' => '', 'photo' => '',
];
$st = @mysqli_prepare($conn, "SELECT * FROM users WHERE id = ? LIMIT 1");
if ($st) {
    mysqli_stmt_bind_param($st, "i", $targetId);
    mysqli_stmt_execute($st);
    $res = mysqli_stmt_get_result($st);
    if ($res && ($u = mysqli_fetch_assoc($res))) {
        $staff['name']          = (string) ($u['full_name'] ?? $u['name'] ?? $staff['name']);
        $staff['email']         = (string) ($u['email'] ?? '');
        $staff['phone']         = (string) ($u['phone'] ?? '');
        $staff['role']          = hira_sp_norm_role((string) ($u['role'] ?? $sessionRole));
        $staff['status']        = (string) ($u['status'] ?? 'Active');
        $staff['department']    = (string) ($u['department'] ?? '');
        $staff['designation']   = (string) ($u['designation'] ?? '');
        $staff['shift']         = (string) ($u['shift'] ?? '');
        $staff['room_no']       = (string) ($u['room_no'] ?? '');
        $staff['qualification'] = (string) ($u['qualification'] ?? '');
        $staff['address']       = (string) ($u['address'] ?? '');
        $staff['photo']         = (string) ($u['photo'] ?? '');
    }
    mysqli_stmt_close($st);
}

$r = $staff['role'];
$isDoctorTarget = ($r === 'doctor');
$pad = str_pad((string) $targetId, 4, '0', STR_PAD_LEFT);
$yr  = date('Y');

$metaMap = [
    'admin' => [
        'label' => 'Administrator', 'id_lbl' => 'Admin ID', 'code' => "ADM-{$yr}-{$pad}",
        'dept' => 'Hospital Administration', 'desig' => 'System Administrator',
        'room_lbl' => 'Office / Room', 'room' => 'Admin Block 101', 'shift' => 'Full-Time',
        'rooms'  => ['Admin Block 101', 'Admin Block 102', 'Director Chamber'],
        'shifts' => ['Full-Time', 'Day Shift (8 AM - 4 PM)', 'On-Call'],
    ],
    'doctor' => [
        'label' => 'Doctor', 'id_lbl' => 'Doctor ID', 'code' => "DOC-{$yr}-{$pad}",
        'dept' => 'Clinical Consultation', 'desig' => 'Consultant Physician',
        'room_lbl' => 'Chamber / Room', 'room' => 'OPD Room 204', 'shift' => 'OPD Duty',
        'rooms'  => ['OPD Room 201', 'OPD Room 202', 'OPD Room 203', 'OPD Room 204', 'OPD Room 205', 'OPD Room 216'],
        'shifts' => ['OPD Duty', 'Morning Shift (08:00 AM - 02:00 PM)', 'Evening Shift (02:00 PM - 08:00 PM)', 'Night Shift (08:00 PM - 08:00 AM)', 'On-Call / Roster'],
    ],
    'receptionist' => [
        'label' => 'Receptionist', 'id_lbl' => 'Staff ID', 'code' => "REC-{$yr}-{$pad}",
        'dept' => 'Front Desk', 'desig' => 'Receptionist',
        'room_lbl' => 'Desk No.', 'room' => 'Reception Desk 01', 'shift' => 'Day Shift',
        'rooms'  => ['Reception Desk 01', 'Reception Desk 02', 'Help Desk'],
        'shifts' => ['Day Shift', 'Evening Shift', 'Night Shift'],
    ],
    'billing_staff' => [
        'label' => 'Billing Staff', 'id_lbl' => 'Staff ID', 'code' => "BIL-{$yr}-{$pad}",
        'dept' => 'Billing & Accounts', 'desig' => 'Billing Executive',
        'room_lbl' => 'Counter No.', 'room' => 'Billing Counter 02', 'shift' => 'Day Shift',
        'rooms'  => ['Billing Counter 01', 'Billing Counter 02', 'Accounts Office'],
        'shifts' => ['Day Shift', 'Evening Shift', 'Night Shift'],
    ],
    'lab_staff' => [
        'label' => 'Laboratory Staff', 'id_lbl' => 'Staff ID', 'code' => "LAB-{$yr}-{$pad}",
        'dept' => 'Diagnostic Laboratory', 'desig' => 'Lab Technologist',
        'room_lbl' => 'Lab Unit', 'room' => 'Lab Room 302', 'shift' => 'Lab Shift',
        'rooms'  => ['Lab Room 301', 'Lab Room 302', 'Biochemistry Unit', 'Pathology Unit', 'Microbiology Unit', 'Imaging & X-Ray'],
        'shifts' => ['Lab Shift', 'Morning Shift (8 AM - 2 PM)', 'Afternoon Shift (2 PM - 8 PM)', 'Night Shift (8 PM - 8 AM)'],
    ],
];
$m = $metaMap[$r] ?? $metaMap['lab_staff'];

$doctorDesignationOptions = [
    'Consultant Physician',
    'Senior Consultant',
    'Associate Professor',
    'Assistant Professor',
    'Registrar',
    'Medical Officer',
    'Resident Surgeon',
];
$doctorDepartmentOptions = [
    'Clinical Consultation',
    'Medicine',
    'Cardiology',
    'Neurology',
    'Orthopedics',
    'Gynecology',
    'Pediatrics',
    'Dermatology',
    'ENT',
    'General Surgery',
    'Gastroenterology',
    'Ophthalmology',
    'Urology',
    'Psychiatry',
    'Dental',
];
$doctorQualificationOptions = [
    'MBBS',
    'MBBS, FCPS',
    'MBBS, MD',
    'MBBS, MS',
    'MBBS, BCS (Health)',
    'BDS, FCPS',
];

$curDesig = trim($staff['designation']) !== '' ? trim($staff['designation']) : $m['desig'];
$curDept  = trim($staff['department']) !== '' ? trim($staff['department']) : $m['dept'];
$curQual  = trim($staff['qualification']);

if ($isDoctorTarget) {
    if ($curDesig !== '' && !in_array($curDesig, $doctorDesignationOptions, true)) array_unshift($doctorDesignationOptions, $curDesig);
    if ($curDept !== '' && !in_array($curDept, $doctorDepartmentOptions, true)) array_unshift($doctorDepartmentOptions, $curDept);
    if ($curQual !== '' && !in_array($curQual, $doctorQualificationOptions, true)) array_unshift($doctorQualificationOptions, $curQual);
}

$roomOptions = $m['rooms'];
$curRoom = trim($staff['room_no']) !== '' ? trim($staff['room_no']) : $m['room'];
if (!in_array($curRoom, $roomOptions, true)) array_unshift($roomOptions, $curRoom);

$shiftOptions = $m['shifts'];
$curShift = trim($staff['shift']) !== '' ? trim($staff['shift']) : $m['shift'];
if (!in_array($curShift, $shiftOptions, true)) array_unshift($shiftOptions, $curShift);

$avatar = '';
foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
    $p = __DIR__ . '/uploads/avatars/user_' . $targetId . '.' . $ext;
    if (is_file($p)) { $avatar = 'uploads/avatars/user_' . $targetId . '.' . $ext . '?v=' . filemtime($p); break; }
}
if ($avatar === '' && $staff['photo'] !== '' && is_file(__DIR__ . '/' . ltrim($staff['photo'], '/'))) {
    $avatar = ltrim($staff['photo'], '/');
}
$initials = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $staff['name']), 0, 2) ?: 'S');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= h($m['label']) ?> Profile - HIRA General Hospital</title>
    <style>
        * { box-sizing:border-box; font-family:"Segoe UI",Tahoma,Geneva,Verdana,sans-serif; }
        body { margin:0; background:#eef4f6; color:#0f172a; }
        .topbar { background:#081726; color:#fff; padding:14px 24px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; }
        .brand { color:#fff; text-decoration:none; font-weight:800; font-size:18px; }
        .nav { display:flex; gap:8px; flex-wrap:wrap; }
        .nav a { color:#e2e8f0; text-decoration:none; padding:8px 13px; border-radius:8px; font-weight:600; font-size:14px; }
        .nav a.active { background:#0d9488; color:#fff; }
        .nav a.logout { background:#dc2626; color:#fff; }
        .wrap { max-width:940px; margin:28px auto; padding:0 18px; }
        .card { background:#fff; border:1px solid #e2e8f0; border-radius:18px; padding:26px; box-shadow:0 8px 24px rgba(15,23,42,.05); margin-bottom:20px; }
        .head { display:flex; gap:20px; align-items:center; flex-wrap:wrap; padding-bottom:20px; border-bottom:1px solid #e2e8f0; margin-bottom:20px; }
        .avatar { width:96px; height:96px; border-radius:50%; border:3px solid #0d9488; background:#f0fdfa; color:#0f766e; display:flex; align-items:center; justify-content:center; font-size:30px; font-weight:800; overflow:hidden; }
        .avatar img { width:100%; height:100%; object-fit:cover; }
        .grid { display:grid; grid-template-columns:1fr 1fr; gap:14px; }
        .full { grid-column:1 / -1; }
        label { display:block; font-size:12px; font-weight:800; color:#475569; text-transform:uppercase; margin-bottom:6px; }
        input, select { width:100%; padding:10px 12px; border:1.5px solid #cbd5e1; border-radius:10px; font-size:14.5px; background:#fff; color:#0f172a; }
        input[readonly] { background:#f8fafc; color:#475569; }
        .btn { background:#0f766e; color:#fff; border:none; padding:10px 18px; border-radius:10px; font-weight:700; cursor:pointer; }
        .btn-del { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; padding:10px 14px; border-radius:10px; font-weight:700; cursor:pointer; }
        .flash { padding:12px 16px; border-radius:10px; margin-bottom:16px; font-weight:700; }
        .ok { background:#dcfce7; color:#166534; }
        .err { background:#fef2f2; color:#991b1b; }
        @media (max-width:640px) { .grid { grid-template-columns:1fr; } }
    </style>
</head>
<body>
<div class="topbar">
    <a href="index.php" class="brand">+ HIRA General Hospital</a>
    <div class="nav">
        <a href="index.php">Portal Home</a>
        <?php if ($r === 'admin'): ?><a href="dashboard.php">Dashboard</a><a href="admin_users.php">Staff Accounts</a><?php endif; ?>
        <?php if (in_array($r, ['admin', 'doctor', 'receptionist'], true)): ?><a href="appointments.php">Appointments</a><?php endif; ?>
        <?php if (in_array($r, ['admin', 'doctor', 'lab_staff'], true)): ?><a href="lab_tests.php">Lab Tests</a><?php endif; ?>
        <?php if (in_array($r, ['admin', 'billing_staff'], true)): ?><a href="billing.php">Billing</a><?php endif; ?>
        <a href="staff_profile.php" class="active">Staff Profile</a>
        <a href="logout.php" class="logout">Logout</a>
    </div>
</div>
<div class="wrap">
    <?php if ($flash): ?><div class="flash <?= $flash['type'] === 'error' ? 'err' : 'ok' ?>"><?= h($flash['msg']) ?></div><?php endif; ?>
    <div class="card">
        <div class="head">
            <div class="avatar">
                <?php if ($avatar !== ''): ?><img src="<?= h($avatar) ?>" alt="Avatar"><?php else: ?><?= h($initials) ?><?php endif; ?>
            </div>
            <div>
                <h1 style="margin:0;font-size:26px;"><?= h($staff['name']) ?></h1>
                <div style="color:#475569;font-size:14px;margin-top:4px;">
                    <?= h($m['id_lbl']) ?>: <strong><?= h($m['code']) ?></strong> &bull; Role: <strong><?= h(strtoupper($r)) ?></strong> (<?= h($m['label']) ?>)
                </div>
                <form method="POST" enctype="multipart/form-data" style="display:flex;gap:8px;align-items:center;margin-top:10px;flex-wrap:wrap;">
                    <input type="file" name="photo" accept="image/*" style="width:auto;padding:6px;">
                    <button type="submit" name="upload_photo" class="btn">Upload Photo</button>
                    <?php if ($avatar !== ''): ?>
                        <button type="submit" name="remove_photo" class="btn-del" onclick="return confirm('Remove profile photo?');">Remove Photo</button>
                    <?php endif; ?>
                </form>
            </div>
        </div>
        <form method="POST">
            <div class="grid">
                <div><label>Full Name</label><input type="text" name="full_name" value="<?= h($staff['name']) ?>" required></div>
                <div><label>Phone</label><input type="text" name="phone" value="<?= h($staff['phone']) ?>"></div>
                <div><label>Email</label><input type="email" value="<?= h($staff['email']) ?>" readonly></div>
                <div>
                    <label>Designation</label>
                    <?php if ($isDoctorTarget): ?>
                        <select name="designation">
                            <?php foreach ($doctorDesignationOptions as $opt): ?>
                                <option value="<?= h($opt) ?>" <?= strcasecmp($curDesig, $opt) === 0 ? 'selected' : '' ?>><?= h($opt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <input type="text" name="designation" value="<?= h($curDesig) ?>">
                    <?php endif; ?>
                </div>
                <div>
                    <label>Department / Section</label>
                    <?php if ($isDoctorTarget): ?>
                        <select name="department">
                            <?php foreach ($doctorDepartmentOptions as $opt): ?>
                                <option value="<?= h($opt) ?>" <?= strcasecmp($curDept, $opt) === 0 ? 'selected' : '' ?>><?= h($opt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <input type="text" name="department" value="<?= h($curDept) ?>">
                    <?php endif; ?>
                </div>
                <div>
                    <label><?= h($m['room_lbl']) ?></label>
                    <select name="room_no">
                        <?php foreach ($roomOptions as $ro): ?>
                            <option value="<?= h($ro) ?>" <?= $ro === $curRoom ? 'selected' : '' ?>><?= h($ro) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Duty Shift</label>
                    <select name="shift">
                        <?php foreach ($shiftOptions as $so): ?>
                            <option value="<?= h($so) ?>" <?= $so === $curShift ? 'selected' : '' ?>><?= h($so) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Qualification</label>
                    <?php if ($isDoctorTarget): ?>
                        <select name="qualification">
                            <option value="">-- Select Qualification --</option>
                            <?php foreach ($doctorQualificationOptions as $opt): ?>
                                <option value="<?= h($opt) ?>" <?= strcasecmp($curQual, $opt) === 0 ? 'selected' : '' ?>><?= h($opt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <input type="text" name="qualification" value="<?= h($curQual) ?>">
                    <?php endif; ?>
                </div>
                <div class="full"><label>Address</label><input type="text" name="address" value="<?= h($staff['address']) ?>"></div>
            </div>
            <div style="margin-top:18px;"><button type="submit" name="save_staff_profile" class="btn">Save Staff Profile</button></div>
        </form>
    </div>

    <div class="card">
        <h2 style="margin:0 0 14px;font-size:19px;">Change Password</h2>
        <form method="POST">
            <div class="grid">
                <?php if (!($isAdminSess && $targetId !== $sessionUserId)): ?>
                    <div class="full"><label>Current Password</label><input type="password" name="current_password" required></div>
                <?php endif; ?>
                <div><label>New Password</label><input type="password" name="new_password" minlength="6" required></div>
                <div><label>Confirm New Password</label><input type="password" name="confirm_password" minlength="6" required></div>
            </div>
            <div style="margin-top:16px;"><button type="submit" name="change_password" class="btn">Update Password</button></div>
        </form>
    </div>
</div>
</body>
</html>
```[cite: 7]
