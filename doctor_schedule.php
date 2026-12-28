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

if (!function_exists('h')) {
    function h($v): string {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}

$isLoggedIn = function_exists('is_logged_in') ? is_logged_in() : (!empty($_SESSION['user_id']) || !empty($_SESSION['id']));
if (!$isLoggedIn) {
    header('Location: login.php?msg=login_required');
    exit;
}

$userId   = (int) ($_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);
$rawRole  = strtolower(trim((string) ($_SESSION['role'] ?? 'patient')));
if (in_array($rawRole, ['super_admin', 'administrator'], true)) $rawRole = 'admin';

if ($rawRole !== 'doctor') {
    header('Location: ' . ($rawRole === 'admin' ? 'dashboard.php' : 'appointments.php'));
    exit;
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    die('Database connection failed.');
}

$doctorName  = (string) ($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['email'] ?? 'Doctor');
$doctorEmail = (string) ($_SESSION['email'] ?? '');

$doctorRowId = 0;
$doctorDept  = 'Clinical Consultation';
$docCols = [];
$dcRes = @mysqli_query($conn, "SHOW COLUMNS FROM doctors");
if ($dcRes) {
    while ($cr = mysqli_fetch_assoc($dcRes)) {
        $docCols[strtolower((string) ($cr['Field'] ?? ''))] = true;
    }
    mysqli_free_result($dcRes);

    $sqlDoc = "SELECT * FROM doctors WHERE ";
    $conds = [];
    if (isset($docCols['user_id'])) $conds[] = "user_id = {$userId}";
    if ($doctorEmail !== '' && isset($docCols['email'])) {
        $conds[] = "LOWER(email) = LOWER('" . mysqli_real_escape_string($conn, $doctorEmail) . "')";
    }
    $conds[] = "LOWER(COALESCE(name, full_name, doctor_name, '')) = LOWER('" . mysqli_real_escape_string($conn, $doctorName) . "')";
    $sqlDoc .= '(' . implode(' OR ', $conds) . ') LIMIT 1';

    $dRes = @mysqli_query($conn, $sqlDoc);
    if ($dRes && ($dr = mysqli_fetch_assoc($dRes))) {
        $doctorRowId = (int) ($dr['id'] ?? 0);
        $doctorDept  = (string) ($dr['department'] ?? $dr['specialization'] ?? $dr['dept'] ?? $doctorDept);
        $doctorName  = (string) ($dr['name'] ?? $dr['full_name'] ?? $dr['doctor_name'] ?? $doctorName);
        mysqli_free_result($dRes);
    }
}

// Auto Chamber suggestion (kept inside dropdown list, NOT selected by default)
$roomNum = 200 + (($doctorRowId ?: $userId) % 99);
$deptCode = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $doctorDept), 0, 3));
$autoRoomDefault = ($doctorDept !== 'Clinical Consultation' && $deptCode !== '')
    ? "Chamber {$deptCode}-{$roomNum}"
    : "OPD Room {$roomNum}";

$roomOptions = [
    "Auto ({$autoRoomDefault})",
    'Chamber 101',
    'Chamber 102',
    'Chamber 201',
    'Chamber 204',
    'Chamber 301',
    'OPD Room 105',
    'OPD Room 202',
    'OPD Room 305',
];

@mysqli_query($conn, "CREATE TABLE IF NOT EXISTS doctor_time_slots (
    id INT AUTO_INCREMENT PRIMARY KEY,
    doctor_user_id INT NOT NULL,
    doctor_id INT NOT NULL DEFAULT 0,
    doctor_name VARCHAR(150) NOT NULL DEFAULT '',
    slot_date DATE NOT NULL,
    time_slot VARCHAR(40) NOT NULL,
    room_no VARCHAR(60) NOT NULL DEFAULT 'OPD Room',
    max_patients INT NOT NULL DEFAULT 15,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_doc_slot (doctor_user_id, slot_date, time_slot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

@mysqli_query($conn, "CREATE TABLE IF NOT EXISTS doctor_notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    doctor_user_id INT NOT NULL DEFAULT 0,
    doctor_id INT NOT NULL DEFAULT 0,
    doctor_name VARCHAR(150) NOT NULL DEFAULT '',
    appointment_id INT NOT NULL DEFAULT 0,
    patient_name VARCHAR(150) NOT NULL DEFAULT 'Patient',
    message TEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

@mysqli_query($conn, "CREATE TABLE IF NOT EXISTS appointments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL DEFAULT 0,
    doctor_id INT NOT NULL DEFAULT 0,
    patient_name VARCHAR(150) NOT NULL DEFAULT 'Patient',
    doctor_name VARCHAR(150) NOT NULL DEFAULT '',
    department VARCHAR(100) NOT NULL DEFAULT 'General',
    appt_date DATE NULL,
    time_slot VARCHAR(30) NOT NULL DEFAULT '10:00 AM',
    reason TEXT NULL,
    admin_reply TEXT NULL,
    is_emergency TINYINT(1) NOT NULL DEFAULT 0,
    status VARCHAR(30) NOT NULL DEFAULT 'Waiting',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$apptCols = [];
$acRes = @mysqli_query($conn, "SHOW COLUMNS FROM appointments");
if ($acRes) {
    while ($cr = mysqli_fetch_assoc($acRes)) {
        $apptCols[strtolower((string) ($cr['Field'] ?? ''))] = true;
    }
    mysqli_free_result($acRes);
}

$notice = (string) ($_SESSION['doc_flash_ok'] ?? '');
$error  = (string) ($_SESSION['doc_flash_err'] ?? '');
unset($_SESSION['doc_flash_ok'], $_SESSION['doc_flash_err']);

$ownerConds = [];
if (isset($apptCols['doctor_user_id'])) $ownerConds[] = "doctor_user_id = {$userId}";
if ($doctorRowId > 0 && isset($apptCols['doctor_id'])) $ownerConds[] = "doctor_id = {$doctorRowId}";
if (isset($apptCols['doctor_name'])) {
    $ownerConds[] = "LOWER(TRIM(doctor_name)) = LOWER('" . mysqli_real_escape_string($conn, trim($doctorName)) . "')";
}
$ownerWhere = !empty($ownerConds) ? '(' . implode(' OR ', $ownerConds) . ')' : '1 = 0';

$notifConds = ["doctor_user_id = {$userId}"];
if ($doctorRowId > 0) $notifConds[] = "doctor_id = {$doctorRowId}";
$notifConds[] = "LOWER(TRIM(doctor_name)) = LOWER('" . mysqli_real_escape_string($conn, trim($doctorName)) . "')";
$notifWhere = '(' . implode(' OR ', $notifConds) . ')';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_all_read'])) {
    @mysqli_query($conn, "UPDATE doctor_notifications SET is_read = 1 WHERE {$notifWhere}");
    $_SESSION['doc_flash_ok'] = 'All notifications marked as read.';
    header('Location: doctor_schedule.php');
    exit;
}

$availableSlotOptions = [
    '09:00 AM - 10:30 AM',
    '10:30 AM - 12:00 PM',
    '12:00 PM - 01:30 PM',
    '04:00 PM - 06:00 PM',
    '06:00 PM - 08:00 PM',
    '08:00 PM - 10:00 PM',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_slot'])) {
    $slotDate = trim((string) ($_POST['slot_date'] ?? date('Y-m-d')));
    $roomRaw  = trim((string) ($_POST['room_no'] ?? ''));
    $roomNo   = ($roomRaw === '' || str_starts_with($roomRaw, 'Auto (')) ? $autoRoomDefault : $roomRaw;
    $maxPat   = max(1, min(100, (int) ($_POST['max_patients'] ?? 15)));

    $selectedSlots = [];
    if (isset($_POST['time_slots']) && is_array($_POST['time_slots'])) {
        foreach ($_POST['time_slots'] as $ts) {
            $ts = trim((string) $ts);
            if ($ts !== '' && !in_array($ts, $selectedSlots, true)) {
                $selectedSlots[] = $ts;
            }
        }
    } elseif (!empty($_POST['time_slot'])) {
        $selectedSlots[] = trim((string) $_POST['time_slot']);
    }

    if ($slotDate === '' || $roomRaw === '' || empty($selectedSlots)) {
        $_SESSION['doc_flash_err'] = 'Please select a date, chamber/room, and at least one time slot.';
    } else {
        $savedCount = 0;
        $st = @mysqli_prepare($conn, "INSERT INTO doctor_time_slots (doctor_user_id, doctor_id, doctor_name, slot_date, time_slot, room_no, max_patients, is_active)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1)
            ON DUPLICATE KEY UPDATE room_no = VALUES(room_no), max_patients = VALUES(max_patients), is_active = 1");
        if ($st) {
            foreach ($selectedSlots as $timeSlot) {
                mysqli_stmt_bind_param($st, "iissssi", $userId, $doctorRowId, $doctorName, $slotDate, $timeSlot, $roomNo, $maxPat);
                if (mysqli_stmt_execute($st)) {
                    $savedCount++;
                }
            }
            mysqli_stmt_close($st);
        }
        if ($savedCount > 0) {
            $_SESSION['doc_flash_ok'] = "{$savedCount} time slot(s) saved for {$slotDate} ({$roomNo}).";
        } else {
            $_SESSION['doc_flash_err'] = 'Could not save time slots.';
        }
    }
    header('Location: doctor_schedule.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_slot'])) {
    $slotId = (int) ($_POST['slot_id'] ?? 0);
    if ($slotId > 0) {
        $st = @mysqli_prepare($conn, "DELETE FROM doctor_time_slots WHERE id = ? AND doctor_user_id = ?");
        if ($st) {
            mysqli_stmt_bind_param($st, "ii", $slotId, $userId);
            mysqli_stmt_execute($st);
            mysqli_stmt_close($st);
            $_SESSION['doc_flash_ok'] = 'Time slot removed.';
        }
    }
    header('Location: doctor_schedule.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_own_patient'])) {
    $apptId = (int) ($_POST['appt_id'] ?? 0);
    $status = trim((string) ($_POST['status'] ?? 'Accepted'));
    $reply  = trim((string) ($_POST['admin_reply'] ?? ''));
    if (!in_array($status, ['Waiting', 'Accepted', 'Completed', 'Rejected'], true)) {
        $status = 'Accepted';
    }
    if ($apptId > 0) {
        $replySafe = mysqli_real_escape_string($conn, $reply !== '' ? $reply : "Updated by {$doctorName} ({$status}).");
        $stSafe    = mysqli_real_escape_string($conn, $status);
        $sqlUp = "UPDATE appointments SET status = '{$stSafe}', admin_reply = '{$replySafe}' WHERE id = {$apptId} AND {$ownerWhere}";
        if (mysqli_query($conn, $sqlUp) && mysqli_affected_rows($conn) >= 0) {
            $_SESSION['doc_flash_ok'] = "Patient appointment #{$apptId} updated to {$status}.";
        } else {
            $_SESSION['doc_flash_err'] = 'You can only update your own patients.';
        }
    }
    header('Location: doctor_schedule.php');
    exit;
}

$myNotifs = [];
$unreadCount = 0;
$nRes = @mysqli_query($conn, "SELECT * FROM doctor_notifications WHERE {$notifWhere} ORDER BY id DESC LIMIT 15");
if ($nRes) {
    while ($nr = mysqli_fetch_assoc($nRes)) {
        $myNotifs[] = $nr;
        if ((int) ($nr['is_read'] ?? 0) === 0) {
            $unreadCount++;
        }
    }
    mysqli_free_result($nRes);
}

$mySlots = [];
$sRes = @mysqli_query($conn, "SELECT * FROM doctor_time_slots WHERE doctor_user_id = {$userId} ORDER BY slot_date DESC, id DESC LIMIT 100");
if ($sRes) {
    while ($sr = mysqli_fetch_assoc($sRes)) $mySlots[] = $sr;
    mysqli_free_result($sRes);
}

$dateFilter = trim((string) ($_GET['date'] ?? ''));
$wherePat = $ownerWhere;
if ($dateFilter !== '' && isset($apptCols['appt_date'])) {
    $wherePat .= " AND appt_date = '" . mysqli_real_escape_string($conn, $dateFilter) . "'";
}

$myPatients = [];
$pRes = @mysqli_query($conn, "SELECT * FROM appointments WHERE {$wherePat} ORDER BY is_emergency DESC, id DESC LIMIT 200");
if ($pRes) {
    while ($pr = mysqli_fetch_assoc($pRes)) $myPatients[] = $pr;
    mysqli_free_result($pRes);
}

$totalCount = count($myPatients);
$waitingCount = 0;
$acceptedCount = 0;
$completedCount = 0;
foreach ($myPatients as $p) {
    $stLow = strtolower((string) ($p['status'] ?? 'waiting'));
    if ($stLow === 'waiting') $waitingCount++;
    elseif ($stLow === 'accepted') $acceptedCount++;
    elseif ($stLow === 'completed') $completedCount++;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Schedule &amp; Patients - HIRA General Hospital</title>
    <style>
        * { box-sizing:border-box; font-family:"Segoe UI",Tahoma,Geneva,Verdana,sans-serif; }
        body { margin:0; background:#eef4f6; color:#0f172a; }
        .topbar { background:#081726; color:#fff; padding:14px 28px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; }
        .brand { color:#fff; text-decoration:none; font-weight:800; font-size:18px; }
        .nav { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
        .nav a { color:#e2e8f0; text-decoration:none; padding:8px 13px; border-radius:8px; font-weight:600; font-size:14px; }
        .nav a.active { background:#0d9488; color:#fff; }
        .nav a.logout { background:#dc2626; color:#fff; }
        .badge-notif { background:#ef4444; color:#fff; font-size:11px; font-weight:800; padding:2px 7px; border-radius:999px; margin-left:4px; }
        .wrap { max-width:1240px; margin:26px auto; padding:0 20px; }
        .stats { display:grid; grid-template-columns:repeat(4,1fr); gap:14px; margin-bottom:20px; }
        .stat { background:#fff; border:1px solid #e2e8f0; border-radius:16px; padding:18px; box-shadow:0 6px 20px rgba(15,23,42,.04); }
        .stat small { display:block; font-size:12px; font-weight:800; color:#64748b; text-transform:uppercase; }
        .stat strong { font-size:28px; color:#0f766e; display:block; margin-top:6px; }
        .card { background:#fff; border:1px solid #e2e8f0; border-radius:18px; padding:24px; margin-bottom:20px; box-shadow:0 6px 20px rgba(15,23,42,.04); }
        .notif-item { padding:10px 14px; border-radius:10px; border:1px solid #e2e8f0; margin-bottom:8px; font-size:13.5px; display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; }
        .notif-item.unread { background:#f0fdfa; border-color:#5eead4; font-weight:700; }
        .grid-top { display:grid; grid-template-columns:1fr 1fr 140px; gap:12px; margin-bottom:14px; }
        .slot-pills { display:grid; grid-template-columns:repeat(3,1fr); gap:10px; margin-bottom:14px; }
        .slot-pill { display:flex; align-items:center; gap:8px; padding:10px 12px; border:1.5px solid #cbd5e1; border-radius:10px; background:#f8fafc; cursor:pointer; font-size:13.5px; font-weight:600; color:#0f172a; }
        .slot-pill input { width:auto; margin:0; accent-color:#0f766e; }
        label { display:block; font-size:12px; font-weight:800; color:#334155; text-transform:uppercase; margin-bottom:6px; }
        input, select { width:100%; padding:10px 12px; border:1.5px solid #cbd5e1; border-radius:10px; font-size:14px; background:#fff; }
        .btn { background:#0f766e; color:#fff; border:none; padding:10px 18px; border-radius:10px; font-weight:700; cursor:pointer; white-space:nowrap; }
        .btn-del { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; padding:7px 12px; border-radius:8px; font-weight:700; cursor:pointer; }
        table { width:100%; border-collapse:collapse; font-size:14px; }
        th, td { padding:12px 10px; border-bottom:1px solid #e2e8f0; text-align:left; vertical-align:top; }
        .ok { background:#dcfce7; color:#166534; padding:12px 16px; border-radius:10px; margin-bottom:16px; font-weight:700; }
        .err { background:#fef2f2; color:#991b1b; padding:12px 16px; border-radius:10px; margin-bottom:16px; font-weight:700; }
        @media (max-width:900px) { .stats, .grid-top, .slot-pills { grid-template-columns:1fr 1fr; } }
        @media (max-width:600px) { .stats, .grid-top, .slot-pills { grid-template-columns:1fr; } }
    </style>
</head>
<body>
<div class="topbar">
    <a href="index.php" class="brand">+ HIRA General Hospital</a>
    <div class="nav">
        <a href="index.php">Portal Home</a>
        <a href="doctor_schedule.php" class="active">My Time &amp; Patients <?php if ($unreadCount > 0): ?><span class="badge-notif"><?= (int) $unreadCount ?></span><?php endif; ?></a>
        <a href="appointments.php">Appointments</a>
        <a href="prescriptions.php">Prescriptions</a>
        <a href="lab_tests.php">Lab Tests</a>
        <a href="staff_profile.php">Doctor Profile</a>
        <a href="logout.php" class="logout">Logout</a>
    </div>
</div>

<div class="wrap">
    <?php if ($notice !== ''): ?><div class="ok"><?= h($notice) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="err"><?= h($error) ?></div><?php endif; ?>

    <h1 style="margin:0 0 4px;font-size:28px;"><?= h($doctorName) ?> — My Schedule &amp; Patients</h1>
    <div style="color:#475569;font-size:14px;margin-bottom:18px;">Department: <strong><?= h($doctorDept) ?></strong> &bull; Suggested Chamber: <strong><?= h($autoRoomDefault) ?></strong></div>

    <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
            <h2 style="margin:0;font-size:18px;">
                Patient Booking Notifications
                <?php if ($unreadCount > 0): ?><span class="badge-notif"><?= (int) $unreadCount ?> New</span><?php endif; ?>
            </h2>
            <?php if ($unreadCount > 0): ?>
                <form method="POST" style="margin:0;">
                    <button type="submit" name="mark_all_read" class="btn" style="padding:7px 14px;font-size:12.5px;">Mark All Read</button>
                </form>
            <?php endif; ?>
        </div>
        <?php if (empty($myNotifs)): ?>
            <div style="color:#64748b;font-size:13.5px;">No new patient notifications yet.</div>
        <?php else: foreach ($myNotifs as $nf): ?>
            <div class="notif-item <?= (int) ($nf['is_read'] ?? 0) === 0 ? 'unread' : '' ?>">
                <span><?= h($nf['message'] ?? '') ?></span>
                <small style="color:#64748b;"><?= h(!empty($nf['created_at']) ? date('d M Y, h:i A', strtotime((string) $nf['created_at'])) : '') ?></small>
            </div>
        <?php endforeach; endif; ?>
    </div>

    <div class="stats">
        <div class="stat"><small>My Total Patients</small><strong><?= (int) $totalCount ?></strong></div>
        <div class="stat"><small>Waiting</small><strong style="color:#b45309;"><?= (int) $waitingCount ?></strong></div>
        <div class="stat"><small>Accepted</small><strong style="color:#1d4ed8;"><?= (int) $acceptedCount ?></strong></div>
        <div class="stat"><small>Completed</small><strong style="color:#15803d;"><?= (int) $completedCount ?></strong></div>
    </div>

    <div class="card">
        <h2 style="margin:0 0 14px;font-size:19px;">Add My Duty Time Slots (Select 2 / 3 or more)</h2>
        <form method="POST">
            <div class="grid-top">
                <div>
                    <label>Date *</label>
                    <input type="date" name="slot_date" value="<?= h(date('Y-m-d')) ?>" required>
                </div>
                <div>
                    <label>Chamber / Room *</label>
                    <select name="room_no" required>
                        <option value="" selected disabled>-- Select Chamber / Room --</option>
                        <?php foreach ($roomOptions as $rm): ?>
                            <option value="<?= h($rm) ?>"><?= h($rm) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Max Patients</label>
                    <input type="number" name="max_patients" value="15" min="1" max="100">
                </div>
            </div>

            <label>Time Slots (Check 2, 3 or more to add together) *</label>
            <div class="slot-pills">
                <?php foreach ($availableSlotOptions as $idx => $optSlot): ?>
                    <label class="slot-pill">
                        <input type="checkbox" name="time_slots[]" value="<?= h($optSlot) ?>" <?= $idx < 2 ? 'checked' : '' ?>>
                        <span><?= h($optSlot) ?></span>
                    </label>
                <?php endforeach; ?>
            </div>

            <button type="submit" name="add_slot" class="btn">+ Add Selected Times</button>
        </form>

        <h3 style="margin:22px 0 10px;font-size:16px;">My Saved Time Slots (<?= count($mySlots) ?>)</h3>
        <table>
            <thead><tr><th>Date</th><th>Time Slot</th><th>Room</th><th>Limit</th><th>Action</th></tr></thead>
            <tbody>
            <?php if (empty($mySlots)): ?>
                <tr><td colspan="5">You have not added any time slots yet.</td></tr>
            <?php else: foreach ($mySlots as $sl): ?>
                <tr>
                    <td><strong><?= h($sl['slot_date']) ?></strong></td>
                    <td><?= h($sl['time_slot']) ?></td>
                    <td><?= h($sl['room_no']) ?></td>
                    <td><?= (int) $sl['max_patients'] ?></td>
                    <td>
                        <form method="POST" style="margin:0;">
                            <input type="hidden" name="slot_id" value="<?= (int) $sl['id'] ?>">
                            <button type="submit" name="delete_slot" class="btn-del">Remove</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>

    <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
            <h2 style="margin:0;font-size:19px;">My Patients Queue (<?= (int) $totalCount ?>)</h2>
            <form method="GET" style="display:flex;gap:8px;align-items:center;">
                <input type="date" name="date" value="<?= h($dateFilter) ?>" style="width:auto;">
                <button type="submit" class="btn">Filter</button>
                <?php if ($dateFilter !== ''): ?><a href="doctor_schedule.php" style="font-size:13px;font-weight:700;color:#0f766e;">Reset</a><?php endif; ?>
            </form>
        </div>
        <table>
            <thead><tr><th>Date &amp; Slot</th><th>Patient</th><th>Reason &amp; Prescription Note</th><th>Status</th><th>Update</th></tr></thead>
            <tbody>
            <?php if (empty($myPatients)): ?>
                <tr><td colspan="5">No patients assigned to you yet.</td></tr>
            <?php else: foreach ($myPatients as $p): $pid = (int) $p['id']; $st = (string) ($p['status'] ?? 'Waiting'); ?>
                <tr>
                    <td><strong><?= h($p['appt_date'] ?? '') ?></strong><br><small><?= h($p['time_slot'] ?? '') ?></small></td>
                    <td><strong><?= h($p['patient_name'] ?? 'Patient') ?></strong><?php if (!empty($p['is_emergency'])): ?> <span style="color:#dc2626;font-weight:800;">[EMERGENCY]</span><?php endif; ?></td>
                    <td><?= h($p['reason'] ?? '-') ?><?php if (!empty($p['admin_reply'])): ?><br><small style="color:#0f766e;"><?= h($p['admin_reply']) ?></small><?php endif; ?></td>
                    <td><strong><?= h($st) ?></strong></td>
                    <td>
                        <form method="POST" style="display:flex;gap:6px;flex-wrap:wrap;">
                            <input type="hidden" name="appt_id" value="<?= $pid ?>">
                            <select name="status" style="width:auto;">
                                <?php foreach (['Waiting', 'Accepted', 'Completed', 'Rejected'] as $opt): ?>
                                    <option value="<?= $opt ?>" <?= strcasecmp($st, $opt) === 0 ? 'selected' : '' ?>><?= $opt ?></option>
                                <?php endforeach; ?>
                            </select>
                            <input type="text" name="admin_reply" value="<?= h($p['admin_reply'] ?? '') ?>" placeholder="Note / advice..." style="width:160px;">
                            <button type="submit" name="update_own_patient" class="btn">Save</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
</body>
</html>
