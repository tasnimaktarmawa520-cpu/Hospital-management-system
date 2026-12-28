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
$userId     = (int) ($_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);
$userName   = (string) ($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['email'] ?? 'Patient');
$userEmail  = (string) ($_SESSION['email'] ?? '');
$rawRole    = $isLoggedIn ? strtolower(trim((string) ($_SESSION['role'] ?? 'patient'))) : 'guest';

if (in_array($rawRole, ['super_admin', 'administrator'], true)) {
    $rawRole = 'admin';
}
if (in_array($rawRole, ['lab', 'laboratory_staff'], true)) {
    $rawRole = 'lab_staff';
}
if (in_array($rawRole, ['billing', 'accountant'], true)) {
    $rawRole = 'billing_staff';
}

// Keep lab_staff on lab_tests.php; billing_staff stays on appointments.php independently
if ($isLoggedIn && $rawRole === 'lab_staff') {
    header('Location: lab_tests.php');
    exit;
}

$role                  = $rawRole;
$isBillingStaff        = ($isLoggedIn && $role === 'billing_staff');
$isAdmin               = ($isLoggedIn && in_array($role, ['admin', 'receptionist'], true));
$isDoctor              = ($isLoggedIn && $role === 'doctor');
$canManageAppointments = ($isAdmin || $isDoctor);

$notice = (string) ($_SESSION['appt_flash_notice'] ?? '');
$error  = (string) ($_SESSION['appt_flash_error'] ?? '');
unset($_SESSION['appt_flash_notice'], $_SESSION['appt_flash_error']);

$doctors = [
    ['id' => 0, 'name' => 'Dr. Ashraful Alam',  'dept' => 'General Surgery', 'status' => 'Available'],
    ['id' => 0, 'name' => 'Dr. Nusrat Jahan',   'dept' => 'Cardiology',      'status' => 'Available'],
    ['id' => 0, 'name' => 'Dr. Imran Hossain',  'dept' => 'Dental',          'status' => 'Available'],
    ['id' => 0, 'name' => 'Dr. Mahmudul Hasan', 'dept' => 'Cardiology',      'status' => 'Available'],
    ['id' => 0, 'name' => 'Dr. Kamrul Hasan',   'dept' => 'Medicine',        'status' => 'Available'],
];

$slots = ['09:00 AM', '10:00 AM', '10:30 AM', '11:00 AM', '02:00 PM', '04:00 PM', '06:00 PM'];

$colsNow       = [];
$dbDoctorsById = [];
$firstDoctorId = 0;

if (isset($conn) && ($conn instanceof mysqli)) {
    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS appointments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL DEFAULT 0,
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

    $existingCols = [];
    $colRes = @mysqli_query($conn, "SHOW COLUMNS FROM appointments");
    if ($colRes) {
        while ($cr = mysqli_fetch_assoc($colRes)) {
            $field = strtolower((string) ($cr['Field'] ?? ''));
            $existingCols[] = $field;
            $colsNow[$field] = $cr;
        }
        mysqli_free_result($colRes);
    }

    $neededCols = [
        'user_id'      => "INT NOT NULL DEFAULT 0",
        'patient_name' => "VARCHAR(150) NOT NULL DEFAULT 'Patient'",
        'doctor_name'  => "VARCHAR(150) NOT NULL DEFAULT ''",
        'department'   => "VARCHAR(100) NOT NULL DEFAULT 'General'",
        'appt_date'    => "DATE NULL",
        'time_slot'    => "VARCHAR(30) NOT NULL DEFAULT '10:00 AM'",
        'reason'       => "TEXT NULL",
        'admin_reply'  => "TEXT NULL",
        'is_emergency' => "TINYINT(1) NOT NULL DEFAULT 0",
        'status'       => "VARCHAR(30) NOT NULL DEFAULT 'Waiting'",
        'created_at'   => "TIMESTAMP DEFAULT CURRENT_TIMESTAMP",
    ];
    foreach ($neededCols as $col => $def) {
        if (!in_array($col, $existingCols, true)) {
            @mysqli_query($conn, "ALTER TABLE appointments ADD COLUMN `{$col}` {$def}");
            $colsNow[$col] = ['Field' => $col];
        }
    }

    $docRes = @mysqli_query($conn, "SELECT * FROM doctors ORDER BY id ASC LIMIT 100");
    if ($docRes) {
        $dbList = [];
        while ($dr = mysqli_fetch_assoc($docRes)) {
            $did   = (int) ($dr['id'] ?? 0);
            $dname = (string) ($dr['name'] ?? $dr['doctor_name'] ?? $dr['full_name'] ?? ('Doctor #' . $did));
            $ddept = (string) ($dr['department'] ?? $dr['specialization'] ?? $dr['dept'] ?? 'General');
            $dstat = (string) ($dr['status'] ?? 'Available');
            if ($did > 0) {
                if ($firstDoctorId === 0) $firstDoctorId = $did;
                $dbDoctorsById[$did] = $dname;
                $dbList[] = ['id' => $did, 'name' => $dname, 'dept' => $ddept, 'status' => $dstat];
            }
        }
        mysqli_free_result($docRes);
        if (!empty($dbList)) {
            $doctors = $dbList;
        }
    }
}

// Strict ownership WHERE for logged-in doctor
$docOwnerWhere = '1 = 0';
$docRowId = 0;
if ($isDoctor && isset($conn) && ($conn instanceof mysqli)) {
    $docConds = [];
    if (isset($colsNow['doctor_user_id'])) $docConds[] = "doctor_user_id = {$userId}";
    $dSql = "SELECT id, name FROM doctors WHERE user_id = {$userId}";
    if ($userEmail !== '') {
        $dSql .= " OR LOWER(email) = LOWER('" . mysqli_real_escape_string($conn, $userEmail) . "')";
    }
    $dSql .= " OR LOWER(TRIM(name)) = LOWER('" . mysqli_real_escape_string($conn, trim($userName)) . "') LIMIT 1";
    $dRes = @mysqli_query($conn, $dSql);
    if ($dRes && ($dr = mysqli_fetch_assoc($dRes))) {
        $docRowId = (int) ($dr['id'] ?? 0);
        if (!empty($dr['name'])) {
            $userName = (string) $dr['name'];
        }
        mysqli_free_result($dRes);
    }
    if ($docRowId > 0 && isset($colsNow['doctor_id'])) {
        $docConds[] = "doctor_id = {$docRowId}";
    }
    if (isset($colsNow['doctor_name'])) {
        $docConds[] = "LOWER(TRIM(doctor_name)) = LOWER('" . mysqli_real_escape_string($conn, trim($userName)) . "')";
    }
    if (!empty($docConds)) {
        $docOwnerWhere = '(' . implode(' OR ', $docConds) . ')';
    }
}

// Patient / Receptionist: Book Appointment (with double-booking lock)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['book_appointment'])) {
    if (!$isLoggedIn) {
        header('Location: login.php?msg=login_required');
        exit;
    }
    if ($isDoctor || $isBillingStaff) {
        $_SESSION['appt_flash_error'] = 'Billing staff and doctors cannot book appointments from this form.';
        header('Location: appointments.php');
        exit;
    }

    $patientName = trim((string) ($_POST['patient_name'] ?? $userName));
    $doctorRaw   = trim((string) ($_POST['doctor_name'] ?? ''));
    $apptDate    = trim((string) ($_POST['appt_date'] ?? date('Y-m-d')));
    $timeSlot    = trim((string) ($_POST['time_slot'] ?? '11:00 AM'));
    $reason      = trim((string) ($_POST['reason'] ?? ''));
    $isEmergency = !empty($_POST['is_emergency']) ? 1 : 0;

    $dept     = 'General';
    $docName  = $doctorRaw;
    $doctorId = 0;
    if (preg_match('/^(.+?)\s*\((.+?)\)/', $doctorRaw, $m)) {
        $docName = trim($m[1]);
        $dept    = trim($m[2]);
    }

    foreach ($doctors as $d) {
        $opt = $d['name'] . ' (' . $d['dept'] . ') - ' . $d['status'];
        if ($opt === $doctorRaw || strcasecmp($d['name'], $docName) === 0) {
            $doctorId = (int) ($d['id'] ?? 0);
            $dept     = $d['dept'];
            $docName  = $d['name'];
            break;
        }
    }
    if ($doctorId <= 0 && $firstDoctorId > 0) {
        $doctorId = $firstDoctorId;
    }

    if ($patientName === '' || $apptDate === '') {
        $_SESSION['appt_flash_error'] = 'Please fill in Patient and Date.';
    } elseif (!isset($conn) || !($conn instanceof mysqli)) {
        $_SESSION['appt_flash_error'] = 'Database connection ($conn) is missing. Check db.php.';
    } elseif (isset($colsNow['doctor_id']) && $doctorId <= 0) {
        $_SESSION['appt_flash_error'] = 'No valid doctor found in doctors table for foreign key doctor_id.';
    } else {
        $txStarted = false;
        $slotBlocked = false;

        if (isset($colsNow['appt_date'])) {
            $txStarted = (bool) @mysqli_begin_transaction($conn);
            $safeDoc = mysqli_real_escape_string($conn, $docName);
            $safeDt  = mysqli_real_escape_string($conn, $apptDate);
            $safeSl  = mysqli_real_escape_string($conn, $timeSlot);
            $docCond = ($doctorId > 0 && isset($colsNow['doctor_id']))
                ? "(doctor_id = {$doctorId} OR LOWER(TRIM(doctor_name)) = LOWER('{$safeDoc}'))"
                : "LOWER(TRIM(doctor_name)) = LOWER('{$safeDoc}')";

            $lockSql = "SELECT id FROM appointments
                        WHERE {$docCond}
                          AND appt_date = '{$safeDt}'
                          AND TRIM(time_slot) = TRIM('{$safeSl}')
                          AND LOWER(TRIM(status)) IN ('waiting', 'accepted', 'scheduled')
                        LIMIT 1 FOR UPDATE";
            $lRes = @mysqli_query($conn, $lockSql);
            if ($lRes && mysqli_num_rows($lRes) > 0) {
                $slotBlocked = true;
            }
            if ($lRes) mysqli_free_result($lRes);

            if ($slotBlocked) {
                if ($txStarted) @mysqli_rollback($conn);
                $_SESSION['appt_flash_error'] = "Slot {$timeSlot} on {$apptDate} is already booked for {$docName}. Please choose another slot.";
                header('Location: appointments.php');
                exit;
            }
        }

        $data = [
            'user_id'      => $userId,
            'patient_id'   => $userId,
            'doctor_id'    => $doctorId,
            'patient_name' => $patientName,
            'doctor_name'  => $docName,
            'department'   => $dept,
            'appt_date'    => $apptDate,
            'time_slot'    => $timeSlot,
            'reason'       => $reason,
            'admin_reply'  => 'Pending acceptance from Admin/Reception.',
            'is_emergency' => $isEmergency,
            'status'       => 'Waiting',
        ];
        if (isset($colsNow['hospital_id'])) {
            $data['hospital_id'] = (int) ($_SESSION['hospital_id'] ?? 1);
        }

        $fields = [];
        $vals   = [];
        foreach ($data as $k => $v) {
            if (isset($colsNow[$k]) && $k !== 'id') {
                if ($k === 'doctor_id' && (int) $v <= 0) {
                    continue;
                }
                $fields[] = "`{$k}`";
                $vals[]   = is_int($v) ? (string) $v : "'" . mysqli_real_escape_string($conn, (string) $v) . "'";
            }
        }

        $sqlIns = "INSERT INTO appointments (" . implode(',', $fields) . ") VALUES (" . implode(',', $vals) . ")";
        if (!mysqli_query($conn, $sqlIns)) {
            if ($txStarted) @mysqli_rollback($conn);
            $_SESSION['appt_flash_error'] = 'SQL Error: ' . mysqli_error($conn) . ' | Query: ' . $sqlIns;
        } else {
            $newApptId = (int) mysqli_insert_id($conn);

            $docUserIdForNotif = 0;
            if ($doctorId > 0) {
                $duRes = @mysqli_query($conn, "SELECT user_id FROM doctors WHERE id = {$doctorId} LIMIT 1");
                if ($duRes && ($dur = mysqli_fetch_assoc($duRes))) {
                    $docUserIdForNotif = (int) ($dur['user_id'] ?? 0);
                    mysqli_free_result($duRes);
                }
            }
            if ($docUserIdForNotif <= 0 && $docName !== '') {
                $dnEsc = mysqli_real_escape_string($conn, $docName);
                $duRes = @mysqli_query($conn, "SELECT id FROM users WHERE LOWER(role) = 'doctor' AND LOWER(COALESCE(full_name, name, '')) = LOWER('{$dnEsc}') LIMIT 1");
                if ($duRes && ($dur = mysqli_fetch_assoc($duRes))) {
                    $docUserIdForNotif = (int) ($dur['id'] ?? 0);
                    mysqli_free_result($duRes);
                }
            }

            $notifMsg = "New patient booking: {$patientName} for {$apptDate} ({$timeSlot})" . ($isEmergency ? " [EMERGENCY]" : "") . ".";
            $stNotif = @mysqli_prepare($conn, "INSERT INTO doctor_notifications (doctor_user_id, doctor_id, doctor_name, appointment_id, patient_name, message, is_read) VALUES (?, ?, ?, ?, ?, ?, 0)");
            if ($stNotif) {
                mysqli_stmt_bind_param($stNotif, "iisiss", $docUserIdForNotif, $doctorId, $docName, $newApptId, $patientName, $notifMsg);
                mysqli_stmt_execute($stNotif);
                mysqli_stmt_close($stNotif);
            }

            if ($txStarted) @mysqli_commit($conn);
            $_SESSION['appt_flash_notice'] = 'Appointment request sent for ' . $patientName . ' with ' . $docName . ' (Status: Waiting).';
        }
    }
    header('Location: appointments.php');
    exit;
}

// Patient: Reject / Cancel own appointment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reject_appointment'])) {
    if (!$isLoggedIn) {
        header('Location: login.php?msg=login_required');
        exit;
    }
    if ($isBillingStaff) {
        header('Location: appointments.php');
        exit;
    }

    $apptId = (int) ($_POST['appt_id'] ?? 0);
    if ($apptId > 0 && isset($conn) && ($conn instanceof mysqli)) {
        $conds = [];
        if (isset($colsNow['user_id']))    $conds[] = "user_id = {$userId}";
        if (isset($colsNow['patient_id'])) $conds[] = "patient_id = {$userId}";
        $whereOwner = !empty($conds) ? '(' . implode(' OR ', $conds) . ')' : '1=1';

        $sqlUpd = "UPDATE appointments SET status = 'Rejected', admin_reply = 'Cancelled by patient.' WHERE id = {$apptId} AND {$whereOwner}";
        if (mysqli_query($conn, $sqlUpd)) {
            $_SESSION['appt_flash_notice'] = "Appointment #{$apptId} rejected.";
        } else {
            $_SESSION['appt_flash_error'] = 'Update failed: ' . mysqli_error($conn);
        }
    }
    header('Location: appointments.php');
    exit;
}

// Admin / Receptionist / Doctor: Update appointment & save reply
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canManageAppointments && isset($_POST['admin_update_appointment'])) {
    $apptId    = (int) ($_POST['appt_id'] ?? 0);
    $newStatus = trim((string) ($_POST['status'] ?? 'Accepted'));
    $replyTxt  = trim((string) ($_POST['admin_reply'] ?? ''));

    if (!in_array($newStatus, ['Waiting', 'Accepted', 'Completed', 'Rejected'], true)) {
        $newStatus = 'Accepted';
    }
    if ($replyTxt === '') {
        $replyTxt = match ($newStatus) {
            'Accepted'  => 'Accepted. Please arrive 15 mins early.',
            'Completed' => 'Consultation completed.',
            'Rejected'  => 'Rejected. Please choose another slot.',
            default     => 'Pending acceptance.',
        };
    }

    if ($apptId > 0 && isset($conn) && ($conn instanceof mysqli)) {
        $safeSt    = mysqli_real_escape_string($conn, $newStatus);
        $safeReply = mysqli_real_escape_string($conn, $replyTxt);
        $ownerGuard = $isDoctor ? " AND {$docOwnerWhere}" : '';
        $sqlUpd    = "UPDATE appointments SET status = '{$safeSt}', admin_reply = '{$safeReply}' WHERE id = {$apptId}{$ownerGuard}";
        if (mysqli_query($conn, $sqlUpd)) {
            $_SESSION['appt_flash_notice'] = "Appointment #{$apptId} updated to {$newStatus}.";
        } else {
            $_SESSION['appt_flash_error'] = 'Update failed: ' . mysqli_error($conn);
        }
    }
    header('Location: appointments.php');
    exit;
}

$filterStatus = trim((string) ($_GET['status'] ?? ''));
$searchQ      = trim((string) ($_GET['q'] ?? ''));

$appointments = [];
if ($isLoggedIn && isset($conn) && ($conn instanceof mysqli)) {
    $whereParts = [];
    if ($isAdmin || $isBillingStaff) {
        // Admin / Receptionist / Billing Staff sees appointment queue
    } elseif ($isDoctor) {
        $whereParts[] = $docOwnerWhere;
    } else {
        $ownerConds = [];
        if (isset($colsNow['user_id']))    $ownerConds[] = "user_id = {$userId}";
        if (isset($colsNow['patient_id'])) $ownerConds[] = "patient_id = {$userId}";
        if (!empty($ownerConds)) {
            $whereParts[] = '(' . implode(' OR ', $ownerConds) . ')';
        }
    }
    if ($filterStatus !== '' && in_array($filterStatus, ['Waiting', 'Accepted', 'Completed', 'Rejected'], true)) {
        $safeF = mysqli_real_escape_string($conn, $filterStatus);
        $whereParts[] = "status = '{$safeF}'";
    }
    if ($searchQ !== '') {
        $safeQ = mysqli_real_escape_string($conn, $searchQ);
        $whereParts[] = "(patient_name LIKE '%{$safeQ}%' OR doctor_name LIKE '%{$safeQ}%' OR department LIKE '%{$safeQ}%' OR reason LIKE '%{$safeQ}%')";
    }

    $whereSql = !empty($whereParts) ? ('WHERE ' . implode(' AND ', $whereParts)) : '';
    $qList    = "SELECT * FROM appointments {$whereSql} ORDER BY is_emergency DESC, id DESC LIMIT 100";

    $res = mysqli_query($conn, $qList);
    if ($res) {
        while ($r = mysqli_fetch_assoc($res)) {
            $appointments[] = $r;
        }
        mysqli_free_result($res);
    } else {
        $error = 'Load failed: ' . mysqli_error($conn);
    }
}

// Track affected active appointments when a doctor is On Leave / Unavailable
$unavailableDocs = [];
$affectedAppts   = [];
if (isset($conn) && ($conn instanceof mysqli)) {
    $uRes = @mysqli_query($conn, "SELECT id, name, department, status FROM doctors WHERE LOWER(TRIM(status)) IN ('on leave', 'unavailable')");
    if ($uRes) {
        while ($ur = mysqli_fetch_assoc($uRes)) {
            $unavailableDocs[] = $ur;
        }
        mysqli_free_result($uRes);
    }

    if ($canManageAppointments && !empty($unavailableDocs)) {
        $namesSql = implode(',', array_map(
            fn($d) => "'" . mysqli_real_escape_string($conn, strtolower(trim((string) $d['name']))) . "'",
            $unavailableDocs
        ));
        $idsSql = implode(',', array_map(fn($d) => (int) $d['id'], $unavailableDocs));
        $affSql = "SELECT id, patient_name, doctor_name, appt_date, time_slot, status
                   FROM appointments
                   WHERE LOWER(TRIM(status)) IN ('waiting', 'accepted', 'scheduled')
                     AND (doctor_id IN ({$idsSql}) OR LOWER(TRIM(doctor_name)) IN ({$namesSql}))
                   ORDER BY appt_date ASC, id DESC LIMIT 30";
        $aRes = @mysqli_query($conn, $affSql);
        if ($aRes) {
            while ($ar = mysqli_fetch_assoc($aRes)) {
                $affectedAppts[] = $ar;
            }
            mysqli_free_result($aRes);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Appointments - HIRA Hospital</title>
    <style>
        * { box-sizing:border-box; font-family:"Segoe UI",Tahoma,Geneva,Verdana,sans-serif; }
        body { margin:0; background:#f1f5f9; color:#0f172a; }
        .topbar { background:#0f766e; color:#fff; padding:14px 36px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; position:sticky; top:0; z-index:40; }
        .brand { color:#fff; text-decoration:none; font-weight:800; font-size:21px; }
        .nav { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
        .nav a { color:#ecfdf5; text-decoration:none; padding:8px 14px; border-radius:8px; font-weight:600; font-size:14px; }
        .nav a.active { background:rgba(255,255,255,.18); color:#fff; }
        .nav .user-pill { color:#ecfdf5; font-weight:700; font-size:14px; padding:6px 10px; }
        .nav a.logout { background:#dc2626; color:#fff; }
        .wrap { max-width:1280px; margin:28px auto; padding:0 22px; }
        .head-row { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:20px; }
        .head-row h1 { margin:0; font-size:28px; font-weight:800; color:#0f172a; }
        .live-pill { background:#fff; border:1px solid #e2e8f0; color:#334155; padding:9px 15px; border-radius:10px; font-size:13.5px; font-weight:600; }
        .card { background:#fff; border:1px solid #e2e8f0; border-radius:18px; padding:26px 28px; margin-bottom:20px; box-shadow:0 8px 24px rgba(15,23,42,.04); }
        .card h2 { margin:0 0 18px; font-size:20px; font-weight:800; color:#0f172a; }
        .form-grid { display:grid; grid-template-columns:1fr 1fr; gap:16px; }
        .full { grid-column:1 / -1; }
        label { display:block; font-size:13.5px; font-weight:700; color:#1e293b; margin-bottom:7px; }
        input, select { width:100%; padding:11px 14px; border:1.5px solid #cbd5e1; border-radius:10px; font-size:14.5px; background:#fff; color:#0f172a; }
        .check-row { display:flex; align-items:center; gap:9px; margin:14px 0 18px; font-size:14px; color:#334155; }
        .check-row input { width:auto; }
        .btn-teal { background:#0f766e; color:#fff; border:none; padding:11px 20px; border-radius:10px; font-weight:700; font-size:14.5px; cursor:pointer; }
        .btn-teal:hover { background:#115e59; }
        .filter-bar { display:flex; gap:10px; flex-wrap:wrap; margin-bottom:16px; }
        .filter-bar input, .filter-bar select { width:auto; min-width:200px; padding:9px 12px; font-size:13.5px; }
        table { width:100%; border-collapse:collapse; font-size:14px; }
        th { text-align:left; padding:13px 14px; background:#f8fafc; color:#334155; font-weight:700; font-size:13px; border-bottom:1px solid #e2e8f0; }
        td { text-align:left; padding:16px 14px; border-bottom:1px solid #eef2f6; vertical-align:top; }
        .sub { font-size:12.5px; color:#64748b; margin-top:3px; }
        .applied { font-size:12.5px; color:#0f766e; font-weight:600; margin-top:4px; }
        .reply-note { background:#f0fdfa; border:1px solid #99f6e4; color:#0f766e; padding:6px 10px; border-radius:8px; font-size:12.5px; margin-top:6px; }
        .badge-wait { background:#fef3c7; color:#b45309; padding:4px 11px; border-radius:8px; font-size:12.5px; font-weight:700; display:inline-block; }
        .badge-ok   { background:#dcfce7; color:#15803d; padding:4px 11px; border-radius:8px; font-size:12.5px; font-weight:700; display:inline-block; }
        .badge-acc  { background:#dbeafe; color:#1d4ed8; padding:4px 11px; border-radius:8px; font-size:12.5px; font-weight:700; display:inline-block; }
        .badge-rej  { background:#fee2e2; color:#b91c1c; padding:4px 11px; border-radius:8px; font-size:12.5px; font-weight:700; display:inline-block; }
        .badge-emer { background:#dc2626; color:#fff; padding:2px 8px; border-radius:5px; font-size:11px; font-weight:800; margin-left:6px; }
        .btn-rej { background:#dc2626; color:#fff; border:none; padding:7px 14px; border-radius:7px; font-weight:700; cursor:pointer; font-size:13px; }
        .btn-acc { background:#1d4ed8; color:#fff; border:none; padding:7px 12px; border-radius:7px; font-weight:700; cursor:pointer; font-size:12.5px; }
        .alert-ok  { background:#dcfce7; color:#166534; padding:12px 16px; border-radius:10px; margin-bottom:16px; font-weight:700; }
        .alert-err { background:#fef2f2; color:#991b1b; padding:12px 16px; border-radius:10px; margin-bottom:16px; font-weight:700; word-break:break-word; }
        .alert-warn { background:#fffbeb; color:#92400e; border:1px solid #fcd34d; padding:12px 16px; border-radius:10px; margin-bottom:16px; font-weight:700; }
        @media (max-width:820px) { .form-grid { grid-template-columns:1fr; } }
    </style>
</head>
<body>
<div class="topbar">
    <a href="index.php" class="brand">HIRA Hospital</a>
    <div class="nav">
        <a href="index.php">Portal Home</a>
        <?php if ($role === 'admin'): ?>
            <a href="dashboard.php">Dashboard</a>
        <?php endif; ?>
        <?php if ($role === 'doctor'): ?>
            <a href="doctor_schedule.php">My Time &amp; Patients</a>
        <?php endif; ?>
        <a href="appointments.php" class="active">Appointments</a>
        <?php if (in_array($role, ['admin', 'doctor', 'patient'], true)): ?>
            <a href="prescriptions.php">Prescriptions</a>
        <?php endif; ?>
        <?php if (!$isBillingStaff): ?>
            <a href="lab_tests.php">Lab Results</a>
        <?php endif; ?>
        <?php if (in_array($role, ['admin', 'billing_staff', 'patient'], true)): ?>
            <a href="billing.php">Billing</a>
        <?php endif; ?>
        <span class="user-pill"><?= h($userName) ?> (<?= h(strtoupper($role)) ?>)</span>
        <?php if ($isLoggedIn): ?>
            <a href="logout.php" class="logout">Logout</a>
        <?php else: ?>
            <a href="login.php">Login</a>
        <?php endif; ?>
    </div>
</div>

<div class="wrap">
    <?php if ($notice !== ''): ?><div class="alert-ok"><?= h($notice) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert-err"><?= h($error) ?></div><?php endif; ?>

    <div class="head-row">
        <h1><?= $isDoctor ? 'My Patient Appointments' : ($canManageAppointments ? 'Appointments Queue & Approval' : 'Appointments') ?></h1>
        <span class="live-pill">Live Time: <?= h(date('d M Y h:i:s a')) ?></span>
    </div>

    <?php if (!$canManageAppointments && !$isBillingStaff): ?>
        <div class="card">
            <h2>Book Appointment</h2>
            <form method="POST">
                <div class="form-grid">
                    <div>
                        <label>Patient *</label>
                        <input type="text" name="patient_name" value="<?= h($userName) ?>" required>
                    </div>
                    <div>
                        <label>Doctor *</label>
                        <select name="doctor_name" required>
                            <?php foreach ($doctors as $d): ?>
                                <?php $opt = $d['name'] . ' (' . $d['dept'] . ') - ' . $d['status']; ?>
                                <option value="<?= h($opt) ?>"><?= h($opt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>Date *</label>
                        <input type="date" name="appt_date" value="<?= h(date('Y-m-d')) ?>" required>
                    </div>
                    <div>
                        <label>Time Slot *</label>
                        <select name="time_slot" required>
                            <?php foreach ($slots as $sl): ?>
                                <option value="<?= h($sl) ?>" <?= $sl === '11:00 AM' ? 'selected' : '' ?>><?= h($sl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="full">
                        <label>Reason / Symptoms</label>
                        <input type="text" name="reason" placeholder="Brief reason for visit...">
                    </div>
                </div>
                <label class="check-row">
                    <input type="checkbox" name="is_emergency" value="1">
                    <span>Mark as Emergency Priority</span>
                </label>
                <button type="submit" name="book_appointment" class="btn-teal">Confirm Appointment</button>
            </form>
        </div>
    <?php endif; ?>

    <div class="card">
        <h2><?= $isDoctor ? 'My Assigned Appointments' : ($canManageAppointments ? 'All Patient Appointments' : 'Appointment List') ?> (<?= count($appointments) ?>)</h2>

        <?php if ($canManageAppointments && !empty($affectedAppts)): ?>
            <div class="alert-warn">
                <strong>Doctor Unavailable / On Leave — Affected Appointments (<?= count($affectedAppts) ?>):</strong>
                <ul style="margin:6px 0 0 18px;font-size:13px;font-weight:600;">
                    <?php foreach ($affectedAppts as $af): ?>
                        <li>#<?= (int) $af['id'] ?> — <?= h($af['patient_name']) ?> (<?= h($af['doctor_name']) ?>, <?= h($af['appt_date']) ?> <?= h($af['time_slot']) ?>)</li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($canManageAppointments || $isBillingStaff): ?>
            <form method="GET" class="filter-bar">
                <input type="text" name="q" value="<?= h($searchQ) ?>" placeholder="Search patient, doctor, reason...">
                <select name="status">
                    <option value="">All Status</option>
                    <?php foreach (['Waiting', 'Accepted', 'Completed', 'Rejected'] as $stOpt): ?>
                        <option value="<?= $stOpt ?>" <?= $filterStatus === $stOpt ? 'selected' : '' ?>><?= $stOpt ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn-teal" style="padding:9px 16px;">Filter</button>
            </form>
        <?php endif; ?>

        <div style="overflow-x:auto;">
            <table>
                <thead>
                    <tr>
                        <th>Date &amp; Time</th>
                        <th>Patient</th>
                        <th>Doctor</th>
                        <th>Reason &amp; Reply</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($appointments)): ?>
                    <tr><td colspan="6">No appointments found.</td></tr>
                <?php else: foreach ($appointments as $a): ?>
                    <?php
                        $aid     = (int) ($a['id'] ?? 0);
                        $status  = (string) ($a['status'] ?? 'Waiting');
                        $emer    = !empty($a['is_emergency']);
                        $badge   = match (strtolower($status)) {
                            'completed' => 'badge-ok',
                            'accepted'  => 'badge-acc',
                            'rejected'  => 'badge-rej',
                            default     => 'badge-wait',
                        };
                        $applied = !empty($a['created_at']) ? date('d M Y, h:i A', strtotime((string) $a['created_at'])) : '';
                        $ownerId = (int) ($a['user_id'] ?? $a['patient_id'] ?? $aid);
                        $ptCode  = 'PT-' . date('Y') . '-' . str_pad((string) $ownerId, 4, '0', STR_PAD_LEFT);
                        $docId   = (int) ($a['doctor_id'] ?? 0);
                        $docShow = (string) ($a['doctor_name'] ?? '');
                        if ($docShow === '' && $docId > 0 && isset($dbDoctorsById[$docId])) {
                            $docShow = $dbDoctorsById[$docId];
                        }
                        $replyShow = (string) ($a['admin_reply'] ?? '');
                    ?>
                    <tr>
                        <td>
                            <strong><?= h($a['appt_date'] ?? '') ?></strong>
                            <div class="sub">Slot: <?= h($a['time_slot'] ?? '') ?></div>
                            <?php if ($applied !== ''): ?>
                                <div class="applied">Applied: <?= h($applied) ?> <?php if ($emer): ?><span class="badge-emer">EMERGENCY</span><?php endif; ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <strong><?= h($a['patient_name'] ?? 'Patient') ?></strong>
                            <div class="sub"><?= h($ptCode) ?></div>
                        </td>
                        <td>
                            <strong><?= h($docShow) ?></strong>
                            <div class="sub"><?= h($a['department'] ?? '') ?></div>
                        </td>
                        <td>
                            <?= h(($a['reason'] ?? '') !== '' ? $a['reason'] : '-') ?>
                            <?php if ($replyShow !== ''): ?>
                                <div class="reply-note"><?= h($replyShow) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><span class="<?= $badge ?>"><?= h($status) ?></span></td>
                        <td style="min-width:220px;">
                            <?php if ($canManageAppointments): ?>
                                <form method="POST" style="display:flex;flex-direction:column;gap:6px;margin:0;">
                                    <input type="hidden" name="appt_id" value="<?= $aid ?>">
                                    <div style="display:flex;gap:6px;">
                                        <select name="status" style="padding:6px 8px;font-size:13px;">
                                            <?php foreach (['Waiting', 'Accepted', 'Completed', 'Rejected'] as $stOpt): ?>
                                                <option value="<?= $stOpt ?>" <?= strcasecmp($status, $stOpt) === 0 ? 'selected' : '' ?>><?= $stOpt ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" name="admin_update_appointment" class="btn-acc">Update</button>
                                    </div>
                                    <input type="text" name="admin_reply" value="<?= h($replyShow) ?>" placeholder="Note / room / time..." style="padding:6px 8px;font-size:12.5px;">
                                </form>
                            <?php elseif (!$isBillingStaff && (strcasecmp($status, 'Waiting') === 0 || strcasecmp($status, 'Accepted') === 0)): ?>
                                <form method="POST" style="margin:0;">
                                    <input type="hidden" name="appt_id" value="<?= $aid ?>">
                                    <button type="submit" name="reject_appointment" value="1" class="btn-rej">Reject</button>
                                </form>
                            <?php else: ?>
                                <span class="sub">View only</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>
```[cite: 48]
