<?php
require_once 'db.php';

$isLoggedIn = function_exists('is_logged_in') ? is_logged_in() : !empty($_SESSION['user_id']);
$loggedUserId = (int) ($_SESSION['user_id'] ?? 0);
$loggedUserName = trim((string) (
    $_SESSION['full_name']
    ?? $_SESSION['name']
    ?? $_SESSION['patient_name']
    ?? $_SESSION['username']
    ?? $_SESSION['email']
    ?? ''
));

if ($isLoggedIn && $loggedUserName === '' && $loggedUserId > 0 && isset($conn) && ($conn instanceof mysqli)) {
    $chk = @mysqli_query($conn, "SHOW COLUMNS FROM users");
    if ($chk) {
        $cols = [];
        while ($c = mysqli_fetch_assoc($chk)) {
            $cols[] = strtolower((string) ($c['Field'] ?? ''));
        }
        mysqli_free_result($chk);
        $pick = [];
        foreach (['full_name', 'name', 'patient_name', 'username', 'email'] as $col) {
            if (in_array($col, $cols, true)) {
                $pick[] = "NULLIF(`{$col}`, '')";
            }
        }
        if (!empty($pick)) {
            $expr = 'COALESCE(' . implode(', ', $pick) . ') AS u_name';
            $st = @mysqli_prepare($conn, "SELECT {$expr} FROM users WHERE id = ? LIMIT 1");
            if ($st) {
                mysqli_stmt_bind_param($st, "i", $loggedUserId);
                mysqli_stmt_execute($st);
                $res = mysqli_stmt_get_result($st);
                if ($res && ($row = mysqli_fetch_assoc($res))) {
                    $loggedUserName = trim((string) ($row['u_name'] ?? ''));
                }
                mysqli_stmt_close($st);
            }
        }
    }
}

$profileLabel = $loggedUserName !== '' ? $loggedUserName : 'Profile';
$loggedUserRole = strtolower(trim((string) ($_SESSION['role'] ?? 'patient')));
if (in_array($loggedUserRole, ['super_admin', 'administrator'], true)) {
    $loggedUserRole = 'admin';
}
if (in_array($loggedUserRole, ['lab', 'laboratory_staff'], true)) {
    $loggedUserRole = 'lab_staff';
}
if (in_array($loggedUserRole, ['billing', 'accountant'], true)) {
    $loggedUserRole = 'billing_staff';
}
if (in_array($loggedUserRole, ['reception', 'front_desk'], true)) {
    $loggedUserRole = 'receptionist';
}

$profileHref = ($loggedUserRole === 'patient') ? 'patient_profile.php' : 'staff_profile.php';

// Live notices
$notices = [];
if ($conn) {
    $nRes = @mysqli_query($conn, "SELECT message FROM live_notices ORDER BY id DESC LIMIT 5");
    if ($nRes) {
        while ($row = mysqli_fetch_assoc($nRes)) {
            if (!empty($row['message'])) {
                $notices[] = $row['message'];
            }
        }
        mysqli_free_result($nRes);
    }
}
if (empty($notices)) {
    $notices = [
        "24/7 Emergency, ICU & Ambulance Service Available at HIRA General Hospital — Hotline: +880 1700-000000",
        "Use HIRA AI Symptom Guide to find the right specialist doctor instantly in English or Bangla.",
        "Digital Diagnostic Lab & Pharmacy Open 24 Hours — Same-day OPD consultation available."
    ];
}

// Hospital profile
$hospitalInfo = [
    'name' => 'HIRA General Hospital',
    'tagline' => '24/7 Multispecialty Healthcare, Modern Diagnostic & Critical Care Center',
    'about' => 'HIRA General Hospital is committed to providing accessible, accurate, and compassionate medical care under one roof. Equipped with modern diagnostic technology, dedicated critical care units, and experienced consultants, we ensure rapid diagnosis and patient-centered treatment around the clock.',
    'address' => 'Rajshahi, Bangladesh',
    'hotline' => '+880 1700-000000',
    'ambulance' => '+880 1711-999888',
    'email' => 'care@hirahospital.com',
    'hours' => 'Emergency & Inpatient: 24/7 | OPD Consultation: 9:00 AM - 9:00 PM'
];

if ($conn) {
    $hRes = @mysqli_query($conn, "SELECT * FROM hospitals LIMIT 1");
    if ($hRes && ($hRow = mysqli_fetch_assoc($hRes))) {
        $hospitalInfo['name'] = $hRow['name'] ?? $hospitalInfo['name'];
        $hospitalInfo['address'] = $hRow['address'] ?? $hospitalInfo['address'];
        $hospitalInfo['hotline'] = $hRow['phone'] ?? $hospitalInfo['hotline'];
        mysqli_free_result($hRes);
    }
}

$facilities = [
    ['badge' => 'Critical Care', 'title' => 'Modern ICU, NICU & CCU', 'desc' => '24/7 ventilator-supported Intensive Care, Neonatal Care, and Cardiac Care units monitored by specialized critical care teams.'],
    ['badge' => 'Rapid Response', 'title' => '24/7 Emergency & Ambulance', 'desc' => 'Fully equipped cardiac and life-support ambulances on standby with an immediate trauma and emergency triage unit.'],
    ['badge' => 'Diagnostics', 'title' => 'Digital Pathology & Imaging Lab', 'desc' => 'Automated biochemistry, PCR, Digital X-Ray, 4D Ultrasonography, ECG, and Echocardiography with fast online report delivery.'],
    ['badge' => 'Inpatient Care', 'title' => 'Deluxe Cabins, Wards & Pharmacy', 'desc' => 'Clean, air-conditioned private cabins, general wards, and an in-house 24-hour model pharmacy with verified medicines.']
];

$sampleDoctors = [
    ['id' => 1,  'name' => 'Dr. Kamrul Hasan',    'department' => 'Medicine',         'qualification' => 'MBBS, FCPS (Medicine)',    'available_days' => 'Sat, Sun, Mon, Tue, Wed', 'time_slots' => '09:00 AM,10:00 AM,11:00 AM', 'consultation_fee' => '800'],
    ['id' => 2,  'name' => 'Dr. Nusrat Jahan',    'department' => 'Cardiology',       'qualification' => 'MBBS, MD (Cardiology)',    'available_days' => 'Sun, Tue, Thu',           'time_slots' => '10:00 AM,11:00 AM,05:00 PM', 'consultation_fee' => '1000'],
    ['id' => 3,  'name' => 'Dr. Mahmudul Hasan',  'department' => 'Cardiology',       'qualification' => 'MBBS, FCPS (Cardiology)',  'available_days' => 'Sat, Mon, Wed',           'time_slots' => '10:00 AM,11:00 AM,03:00 PM', 'consultation_fee' => '800'],
    ['id' => 4,  'name' => 'Dr. Tahmina Akter',   'department' => 'Medicine',         'qualification' => 'MBBS, MD (Medicine)',      'available_days' => 'Sun, Tue, Thu',           'time_slots' => '05:00 PM,06:00 PM,07:00 PM', 'consultation_fee' => '600'],
    ['id' => 5,  'name' => 'Dr. Farhana Rahman',  'department' => 'Neurology',        'qualification' => 'MBBS, MD (Neurology)',     'available_days' => 'Sun, Tue, Thu',           'time_slots' => '11:00 AM,12:00 PM,02:00 PM', 'consultation_fee' => '800'],
    ['id' => 6,  'name' => 'Dr. Sharmin Sultana', 'department' => 'Gynecology',       'qualification' => 'MBBS, FCPS (Gynecology)',  'available_days' => 'Daily',                   'time_slots' => '10:00 AM,11:00 AM,12:00 PM', 'consultation_fee' => '700'],
    ['id' => 7,  'name' => 'Dr. Tanvir Ahmed',    'department' => 'Orthopedics',      'qualification' => 'MBBS, MS (Orthopedics)',   'available_days' => 'Sat, Mon, Wed',           'time_slots' => '03:00 PM,04:00 PM,05:00 PM', 'consultation_fee' => '700'],
    ['id' => 8,  'name' => 'Dr. Samia Islam',     'department' => 'Pediatrics',       'qualification' => 'MBBS, DCH (Pediatrics)',   'available_days' => 'Sat, Sun, Mon, Tue, Wed', 'time_slots' => '04:00 PM,05:00 PM,06:00 PM', 'consultation_fee' => '600'],
    ['id' => 9,  'name' => 'Dr. Nadia Chowdhury', 'department' => 'Dermatology',      'qualification' => 'MBBS, DDV (Dermatology)',  'available_days' => 'Sun, Tue, Thu',           'time_slots' => '03:00 PM,04:00 PM,05:00 PM', 'consultation_fee' => '600'],
    ['id' => 10, 'name' => 'Dr. Rafiqul Islam',   'department' => 'ENT',              'qualification' => 'MBBS, DLO (ENT)',          'available_days' => 'Sat, Mon, Wed',           'time_slots' => '05:00 PM,06:00 PM,07:00 PM', 'consultation_fee' => '600'],
    ['id' => 11, 'name' => 'Dr. Ashraful Alam',   'department' => 'General Surgery',  'qualification' => 'MBBS, FCPS (Surgery)',     'available_days' => 'Sat, Mon, Thu',           'time_slots' => '11:00 AM,12:00 PM,01:00 PM', 'consultation_fee' => '800'],
    ['id' => 12, 'name' => 'Dr. Rehana Parvin',   'department' => 'Gastroenterology', 'qualification' => 'MBBS, MD (Gastro)',        'available_days' => 'Sun, Tue, Wed',           'time_slots' => '04:00 PM,05:00 PM,06:00 PM', 'consultation_fee' => '800'],
    ['id' => 13, 'name' => 'Dr. Tariqul Haque',   'department' => 'Ophthalmology',    'qualification' => 'MBBS, DO (Eye)',           'available_days' => 'Sat, Sun, Mon, Tue, Wed', 'time_slots' => '10:00 AM,11:00 AM,12:00 PM', 'consultation_fee' => '650'],
    ['id' => 14, 'name' => 'Dr. Zahidul Karim',   'department' => 'Urology',          'qualification' => 'MBBS, MS (Urology)',       'available_days' => 'Sun, Tue, Thu',           'time_slots' => '05:00 PM,06:00 PM,07:00 PM', 'consultation_fee' => '850'],
    ['id' => 15, 'name' => 'Dr. Maliha Tabassum', 'department' => 'Psychiatry',       'qualification' => 'MBBS, MPhil (Psychiatry)', 'available_days' => 'Sat, Mon, Wed',           'time_slots' => '03:00 PM,04:00 PM,05:00 PM', 'consultation_fee' => '800'],
    ['id' => 16, 'name' => 'Dr. Imran Hossain',   'department' => 'Dental',           'qualification' => 'BDS, FCPS (Oral Surgery)', 'available_days' => 'Daily',                   'time_slots' => '10:00 AM,11:00 AM,04:00 PM', 'consultation_fee' => '500']
];

$departments = [
    'Medicine', 'Cardiology', 'Neurology', 'Orthopedics', 'Gynecology',
    'Pediatrics', 'Dermatology', 'ENT', 'General Surgery', 'Gastroenterology',
    'Ophthalmology', 'Urology', 'Psychiatry', 'Dental'
];

$allDoctors = [];
$seenDoctorKeys = [];
if ($conn) {
    $res = @mysqli_query($conn, "SELECT * FROM doctors WHERE status = 'Available' ORDER BY id ASC LIMIT 100");
    if ($res && mysqli_num_rows($res) > 0) {
        while ($row = mysqli_fetch_assoc($res)) {
            $dName = trim((string) ($row['name'] ?? ''));
            $dDept = trim((string) ($row['department'] ?? ($row['specialization'] ?? '')));
            if ($dName === '') continue;
            $key = strtolower($dName) . '|' . strtolower($dDept);
            if (isset($seenDoctorKeys[$key])) continue;
            $seenDoctorKeys[$key] = true;
            $allDoctors[] = $row;
            if ($dDept !== '' && !in_array($dDept, $departments, true)) {
                $departments[] = $dDept;
            }
        }
        mysqli_free_result($res);
    }
}
if (empty($allDoctors)) {
    $allDoctors = $sampleDoctors;
} else {
    foreach ($sampleDoctors as $sd) {
        $key = strtolower(trim($sd['name'])) . '|' . strtolower(trim($sd['department']));
        if (!isset($seenDoctorKeys[$key])) {
            $seenDoctorKeys[$key] = true;
            $allDoctors[] = $sd;
        }
    }
}
$featuredDoctors = $allDoctors;
$labTestsHref = file_exists(__DIR__ . '/Lab_tests.php') ? 'Lab_tests.php' : 'lab_tests.php';
$symptomHref  = file_exists(__DIR__ . '/symptom_guide.php') ? 'symptom_guide.php' : 'symptom-guide.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HIRA General Hospital — Official Portal</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; }
        html { scroll-behavior: smooth; }
        body { background: #f8fafc; color: #1e293b; line-height: 1.6; }

        .notice-bar {
            background: #0f766e; color: #ffffff; padding: 8px 6%; font-size: 13.5px;
            display: flex; align-items: center; gap: 14px; overflow: hidden;
        }
        .notice-tag {
            background: #fef08a; color: #0f172a; font-weight: 800; padding: 2px 10px;
            border-radius: 999px; font-size: 11px; white-space: nowrap; z-index: 2;
            animation: livePulse 1.8s infinite;
        }
        .marquee-wrapper { flex: 1; overflow: hidden; white-space: nowrap; position: relative; }
        .marquee-track { display: inline-block; padding-left: 100%; animation: liveTicker 24s linear infinite; }
        .marquee-wrapper:hover .marquee-track { animation-play-state: paused; }
        @keyframes liveTicker { 0% { transform: translateX(0%); } 100% { transform: translateX(-100%); } }
        @keyframes livePulse { 0%, 100% { opacity: 1; transform: scale(1); } 50% { opacity: 0.78; transform: scale(1.05); } }

        .navbar {
            background: #ffffff; border-bottom: 1px solid #e2e8f0; padding: 14px 6%;
            display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 14px;
            position: sticky; top: 0; z-index: 100;
        }
        .brand-box { display: flex; align-items: center; gap: 10px; text-decoration: none; color: #0f172a; font-weight: 700; font-size: 20px; }
        .brand-icon {
            width: 36px; height: 36px; border-radius: 9px; background: #0d9488; color: #fff;
            display: inline-flex; align-items: center; justify-content: center; font-weight: 800; font-size: 20px;
        }
        .nav-links { display: flex; align-items: center; gap: 16px; list-style: none; flex-wrap: wrap; }
        .nav-links a { text-decoration: none; color: #334155; font-weight: 500; font-size: 15px; }
        .nav-links a:hover, .nav-links a.active { color: #0d9488; font-weight: 600; }

        .auth-group { display: flex; align-items: center; gap: 10px; }
        .btn-auth {
            display: inline-flex; align-items: center; gap: 6px; padding: 8px 15px;
            border-radius: 8px; font-size: 14px; font-weight: 600; text-decoration: none;
            transition: all 0.2s ease;
        }
        .btn-login { background: #0d9488; color: #ffffff !important; }
        .btn-login:hover { background: #0f766e; }
        .btn-register { background: #ffffff; color: #0d9488 !important; border: 1.5px solid #0d9488; }
        .btn-register:hover { background: #f0fdfa; }
        .user-pill {
            display: inline-flex; align-items: center; gap: 6px; background: #ecfdf5;
            border: 1px solid #6ee7b7; color: #065f46 !important; padding: 6px 14px; border-radius: 999px;
            font-size: 13.5px; font-weight: 700; text-decoration: none; min-width: 72px; justify-content: center;
        }
        .user-pill:hover { background: #d1fae5; }
        .btn-logout { background: #ef4444; color: #ffffff !important; }
        .btn-logout:hover { background: #dc2626; }

        .hero {
            background: linear-gradient(135deg, #0f172a, #0f766e); color: #ffffff;
            padding: 52px 6%; text-align: center;
        }
        .hero h1 { font-size: 34px; margin-bottom: 10px; }
        .hero p { color: #cbd5e1; max-width: 680px; margin: 0 auto 24px; font-size: 16px; }
        .hero-actions { display: flex; justify-content: center; gap: 12px; flex-wrap: wrap; margin-bottom: 24px; }
        .btn-ai-hero {
            display: inline-block; text-decoration: none; background: #f59e0b; color: #0f172a;
            padding: 12px 22px; border-radius: 10px; font-weight: 700; font-size: 15px;
            box-shadow: 0 8px 20px rgba(245, 158, 11, 0.35);
        }
        .btn-ai-hero:hover { background: #fbbf24; }

        .search-card {
            background: #ffffff; max-width: 920px; margin: 0 auto; padding: 14px; border-radius: 12px;
            display: flex; gap: 10px; flex-wrap: wrap; box-shadow: 0 12px 30px rgba(0, 0, 0, 0.18);
        }
        .search-card input, .search-card select {
            flex: 1; min-width: 175px; padding: 11px 13px; border: 1px solid #cbd5e1;
            border-radius: 8px; font-size: 14.5px; color: #0f172a; outline: none; background: #fff;
        }
        .search-card button {
            background: #0d9488; color: #fff; border: none; padding: 11px 22px;
            border-radius: 8px; font-weight: 600; font-size: 15px; cursor: pointer;
        }
        .search-card button:hover { background: #0f766e; }

        .section { max-width: 1140px; margin: 38px auto; padding: 0 20px; }
        .hospital-profile-card {
            background: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 28px;
            box-shadow: 0 8px 24px rgba(15, 23, 42, 0.05);
        }
        .hospital-top {
            display: flex; justify-content: space-between; align-items: flex-start;
            flex-wrap: wrap; gap: 22px; padding-bottom: 22px; border-bottom: 1px solid #e2e8f0;
        }
        .hospital-info-col { flex: 1; min-width: 280px; }
        .hospital-info-col h2 { font-size: 26px; color: #0f172a; margin-bottom: 4px; }
        .hospital-info-col p.tag { color: #0d9488; font-weight: 600; font-size: 15px; margin-bottom: 10px; }
        .hospital-info-col p.about { color: #475569; font-size: 14.5px; margin-bottom: 14px; }
        .hospital-meta-list { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 8px; font-size: 14px; color: #334155; }

        .hospital-stats { display: flex; gap: 12px; flex-wrap: wrap; }
        .stat-box {
            background: #f0fdfa; border: 1px solid #99f6e4; padding: 14px 18px;
            border-radius: 12px; text-align: center; min-width: 115px;
        }
        .stat-box strong { display: block; font-size: 21px; color: #0f766e; }
        .stat-box span { font-size: 12.5px; color: #334155; font-weight: 500; }

        .facilities-title { font-size: 18px; color: #0f172a; margin: 20px 0 14px; }
        .facilities-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 14px; }
        .facility-item { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px; }
        .facility-item h4 { font-size: 15.5px; color: #0f172a; margin: 6px 0; }
        .facility-item p { font-size: 13px; color: #475569; }

        .section-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
        .section-head h2 { font-size: 24px; color: #0f172a; }

        .dept-pills { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 20px; }
        .dept-pill {
            text-decoration: none; padding: 6px 14px; border-radius: 999px; font-size: 13.5px;
            border: 1px solid #cbd5e1; color: #334155; background: #fff; font-weight: 500;
        }
        .dept-pill:hover { background: #0d9488; color: #fff; border-color: #0d9488; }

        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 18px; }
        .card {
            background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 18px;
            display: flex; flex-direction: column; justify-content: space-between; gap: 12px;
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.04);
        }
        .card h3 { font-size: 17.5px; color: #0f172a; }
        .badge {
            display: inline-block; background: #ccfbf1; color: #0f766e; font-size: 12px;
            font-weight: 700; padding: 3px 10px; border-radius: 999px; margin-bottom: 4px;
        }
        .meta { font-size: 13.5px; color: #475569; margin-top: 3px; }
        .btn-card {
            display: inline-block; text-align: center; background: #2563eb; color: #fff;
            text-decoration: none; padding: 9px 14px; border-radius: 8px; font-size: 14px; font-weight: 600;
        }
        .btn-card:hover { background: #1d4ed8; }

        .ai-widget {
            position: fixed; right: 20px; bottom: 20px; border: none; cursor: pointer;
            background: linear-gradient(135deg, #0d9488, #0284c7);
            color: #fff; border-radius: 14px; padding: 12px 16px;
            box-shadow: 0 12px 26px rgba(13, 148, 136, 0.35);
            display: flex; align-items: center; gap: 12px; z-index: 200; text-align: left;
        }
        .ai-widget strong { display: block; font-size: 14px; }
        .ai-widget span { font-size: 12px; color: #e0f2fe; }
        .ai-avatar {
            width: 38px; height: 38px; border-radius: 50%; background: #fff; color: #0d9488;
            display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 15px;
        }
        .ai-popup {
            display: none; position: fixed; right: 20px; bottom: 86px; width: 350px; max-width: calc(100vw - 40px);
            background: #fff; border: 1px solid #cbd5e1; border-radius: 14px;
            box-shadow: 0 18px 40px rgba(15, 23, 42, 0.22); z-index: 250; overflow: hidden;
        }
        .ai-popup-head {
            background: #0f766e; color: #fff; padding: 12px 15px;
            display: flex; justify-content: space-between; align-items: center; font-weight: 700; font-size: 14.5px;
        }
        .ai-popup-close { background: none; border: none; color: #fff; font-size: 18px; cursor: pointer; }
        .ai-popup-body { padding: 14px; max-height: 390px; overflow-y: auto; font-size: 13.5px; }
        .ai-popup-body textarea {
            width: 100%; min-height: 70px; padding: 9px; border: 1px solid #cbd5e1; border-radius: 8px;
            font-size: 13.5px; margin-bottom: 8px; resize: vertical;
        }
        .ai-popup-btn {
            width: 100%; background: #0d9488; color: #fff; border: none; padding: 9px;
            border-radius: 8px; font-weight: 600; cursor: pointer;
        }
        .ai-popup-res { margin-top: 12px; background: #f0fdfa; border: 1px solid #99f6e4; border-radius: 8px; padding: 10px; }

        footer {
            background: #0f172a; color: #cbd5e1; text-align: center; padding: 24px 6%;
            margin-top: 50px; font-size: 13.5px;
        }
    </style>
</head>
<body>

<div class="notice-bar">
    <span class="notice-tag">LIVE NOTICE</span>
    <div class="marquee-wrapper">
        <div class="marquee-track"><?php echo h(implode('   •   ', $notices)); ?></div>
    </div>
</div>

<nav class="navbar">
    <a href="index.php" class="brand-box">
        <span class="brand-icon">+</span>
        <span><?php echo h($hospitalInfo['name']); ?></span>
    </a>
    <ul class="nav-links">
        <li><a href="index.php" class="active">Home</a></li>
        <li><a href="doctors.php">Doctors</a></li>
        <li><a href="appointments.php">Appointments</a></li>
        <li><a href="<?php echo h($labTestsHref); ?>">Lab Tests &amp; Bill</a></li>
        <li><a href="<?php echo h($symptomHref); ?>">Symptom Guide (AI)</a></li>

        <?php if ($isLoggedIn): ?>
            <?php if ($loggedUserRole === 'billing_staff'): ?>
                <li><a href="billing.php">Billing</a></li>
            <?php elseif ($loggedUserRole === 'doctor'): ?>
                <li><a href="doctor_schedule.php">My Time &amp; Schedule</a></li>
                <li><a href="prescriptions.php">Prescriptions</a></li>
            <?php elseif ($loggedUserRole === 'patient'): ?>
                <li><a href="prescriptions.php">My Prescriptions</a></li>
            <?php endif; ?>
            <li><a href="<?php echo h($profileHref); ?>" class="user-pill" title="Open Profile"><?php echo h($profileLabel); ?></a></li>
            <?php if ($loggedUserRole === 'admin'): ?>
                <li><a href="dashboard.php">Dashboard</a></li>
                <li><a href="reports.php">Reports</a></li>
            <?php endif; ?>
            <li><a href="logout.php" class="btn-auth btn-logout">Logout</a></li>
        <?php else: ?>
            <li class="auth-group">
                <a href="login.php" class="btn-auth btn-login">Login</a>
                <a href="registration.php" class="btn-auth btn-register">Register</a>
            </li>
        <?php endif; ?>
    </ul>
</nav>

<section class="hero">
    <h1>Welcome to <?php echo h($hospitalInfo['name']); ?></h1>
    <p>Book appointments with experienced specialists or use our HIRA AI Symptom Guide for instant department &amp; doctor recommendations.</p>

    <div class="hero-actions">
        <a href="<?php echo h($symptomHref); ?>" class="btn-ai-hero">+ Check Symptoms with HIRA AI</a>
    </div>

    <form class="search-card" method="GET" action="doctors.php" onsubmit="return goToSelectedDoctor(event)">
        <select name="department" id="searchDept" onchange="updateDoctorDropdown()">
            <option value="">All Specialists / Departments</option>
            <?php foreach ($departments as $dept): ?>
                <option value="<?php echo h($dept); ?>"><?php echo h($dept); ?> Specialist</option>
            <?php endforeach; ?>
        </select>

        <select name="doctor" id="searchDoctor">
            <option value="">All Specialist Doctors</option>
        </select>

        <button type="submit">Find Doctor</button>
    </form>
</section>

<section class="section" id="hospital-about">
    <div class="hospital-profile-card">
        <div class="hospital-top">
            <div class="hospital-info-col">
                <h2>About <?php echo h($hospitalInfo['name']); ?></h2>
                <p class="tag"><?php echo h($hospitalInfo['tagline']); ?></p>
                <p class="about"><?php echo h($hospitalInfo['about']); ?></p>
                <div class="hospital-meta-list">
                    <div><strong>Address:</strong> <?php echo h($hospitalInfo['address']); ?></div>
                    <div><strong>Emergency Hotline:</strong> <?php echo h($hospitalInfo['hotline']); ?></div>
                    <div><strong>24/7 Ambulance:</strong> <?php echo h($hospitalInfo['ambulance']); ?></div>
                    <div><strong>Email:</strong> <?php echo h($hospitalInfo['email']); ?></div>
                    <div><strong>Service Hours:</strong> <?php echo h($hospitalInfo['hours']); ?></div>
                </div>
            </div>

            <div class="hospital-stats">
                <div class="stat-box"><strong>24/7</strong><span>Emergency &amp; ICU</span></div>
                <div class="stat-box"><strong>15+</strong><span>Departments</span></div>
                <div class="stat-box"><strong>120+</strong><span>Beds &amp; Cabins</span></div>
                <div class="stat-box"><strong>AI</strong><span>Symptom Guide</span></div>
            </div>
        </div>

        <h3 class="facilities-title">Key Hospital Facilities &amp; Services</h3>
        <div class="facilities-grid">
            <?php foreach ($facilities as $fac): ?>
                <div class="facility-item">
                    <span class="badge"><?php echo h($fac['badge']); ?></span>
                    <h4><?php echo h($fac['title']); ?></h4>
                    <p><?php echo h($fac['desc']); ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section">
    <div class="section-head">
        <h2>Browse by Specialist Department</h2>
        <a href="doctors.php" style="color:#0d9488; font-weight:600; text-decoration:none;">View All Doctors &rarr;</a>
    </div>

    <div class="dept-pills">
        <a href="doctors.php" class="dept-pill">All</a>
        <?php foreach ($departments as $dept): ?>
            <a href="doctors.php?department=<?php echo urlencode($dept); ?>" class="dept-pill">
                <?php echo h($dept); ?>
            </a>
        <?php endforeach; ?>
    </div>

    <div class="grid">
        <?php foreach ($featuredDoctors as $doc): ?>
            <?php
                $dId   = (int) ($doc['id'] ?? 1);
                $dName = $doc['name'] ?? 'Doctor';
                $dDept = $doc['department'] ?? ($doc['specialization'] ?? 'Medicine');
                $dQual = $doc['qualification'] ?? 'MBBS, FCPS';
                $dDays = $doc['available_days'] ?? 'Sat, Mon, Wed';
                $dTime = $doc['time_slots'] ?? ($doc['available_time'] ?? '10:00 AM - 04:00 PM');
                $dFee  = $doc['consultation_fee'] ?? '500';
            ?>
            <div class="card">
                <div>
                    <span class="badge"><?php echo h($dDept); ?></span>
                    <h3><?php echo h($dName); ?></h3>
                    <div class="meta"><strong>Qualification:</strong> <?php echo h($dQual); ?></div>
                    <div class="meta"><strong>Schedule:</strong> <?php echo h($dDays); ?> (<?php echo h($dTime); ?>)</div>
                    <div class="meta"><strong>Consultation Fee:</strong> BDT <?php echo h($dFee); ?></div>
                </div>
                <a href="appointments.php?doctor_id=<?php echo $dId; ?>&department=<?php echo urlencode($dDept); ?>" class="btn-card">Book Appointment</a>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<footer>
    &copy; <?php echo date('Y'); ?> <?php echo h($hospitalInfo['name']); ?> — <?php echo h($hospitalInfo['address']); ?> | Emergency: <?php echo h($hospitalInfo['hotline']); ?>
</footer>

<button type="button" class="ai-widget" onclick="toggleAiPopup()">
    <div class="ai-avatar">AI</div>
    <div>
        <strong>HIRA AI Symptom Guide</strong>
        <span>Ask AI &amp; Get Doctor</span>
    </div>
</button>

<div class="ai-popup" id="aiPopup">
    <div class="ai-popup-head">
        <span>HIRA AI Assistant</span>
        <button type="button" class="ai-popup-close" onclick="toggleAiPopup()">&times;</button>
    </div>
    <div class="ai-popup-body">
        <textarea id="miniSymptom" placeholder="Describe symptoms (English, Banglish, বাংলা)..."></textarea>
        <button type="button" class="ai-popup-btn" id="miniAiBtn" onclick="askMiniAi()">Check Symptoms</button>
        <div id="miniAiOutput"></div>
        <div style="margin-top:10px; text-align:center;">
            <a href="<?php echo h($symptomHref); ?>" style="color:#0d9488; font-weight:600; font-size:12.5px;">Open Full Symptom Guide &rarr;</a>
        </div>
    </div>
</div>

<script>
const dbDoctors = <?php echo json_encode($allDoctors, JSON_UNESCAPED_UNICODE); ?>;

function deptMatchesStrict(dDeptRaw, deptLower) {
    if (!deptLower) return true;
    const dDept = (dDeptRaw || '').trim().toLowerCase();
    if (!dDept) return false;
    if (dDept === deptLower) return true;
    if (dDept.startsWith(deptLower + ' ') || dDept.startsWith(deptLower + ' (')) return true;
    if (deptLower === 'dental' && dDept.includes('dent')) return true;
    if (deptLower === 'ent' && dDept.includes('ear')) return true;
    return false;
}

function updateDoctorDropdown() {
    const deptSelect = document.getElementById('searchDept');
    const deptRaw = (deptSelect?.value || '').trim();
    const dept = deptRaw.toLowerCase();
    const docSelect = document.getElementById('searchDoctor');
    if (!docSelect) return;

    docSelect.innerHTML = '';

    const defaultOpt = document.createElement('option');
    defaultOpt.value = '';
    defaultOpt.textContent = deptRaw ? ('All ' + deptRaw + ' Doctors') : 'All Specialist Doctors';
    docSelect.appendChild(defaultOpt);

    const seen = new Set();
    const matches = (Array.isArray(dbDoctors) ? dbDoctors : []).filter(d => {
        const dName = (d.name || '').trim();
        const dDeptRaw = (d.department || d.specialization || '').trim();
        if (!dName || !deptMatchesStrict(dDeptRaw, dept)) return false;
        const key = dName.toLowerCase() + '|' + dDeptRaw.toLowerCase();
        if (seen.has(key)) return false;
        seen.add(key);
        return true;
    });

    matches.forEach(d => {
        const opt = document.createElement('option');
        opt.value = d.name || '';
        const deptLabel = (d.department || d.specialization || 'Specialist').trim();
        opt.textContent = (d.name || 'Doctor') + ' (' + deptLabel + ')';
        docSelect.appendChild(opt);
    });

    docSelect.selectedIndex = 0;
}

function goToSelectedDoctor(e) {
    const deptVal = (document.getElementById('searchDept')?.value || '').trim();
    const docName = (document.getElementById('searchDoctor')?.value || '').trim();
    if (!docName) return true;

    const match = (Array.isArray(dbDoctors) ? dbDoctors : []).find(d =>
        (d.name || '').trim().toLowerCase() === docName.toLowerCase()
    );
    const docId = match && match.id ? parseInt(match.id, 10) : 0;
    const params = new URLSearchParams();
    if (docId > 0) params.set('doctor_id', String(docId));
    params.set('doctor', docName);
    if (deptVal) params.set('department', deptVal);

    window.location.href = 'doctors.php?' + params.toString();
    return false;
}

function toggleAiPopup() {
    const box = document.getElementById('aiPopup');
    box.style.display = (box.style.display === 'block') ? 'none' : 'block';
}

function escapeText(str) {
    const div = document.createElement('div');
    div.textContent = str || '';
    return div.innerHTML;
}

async function askMiniAi() {
    const text = document.getElementById('miniSymptom').value.trim();
    const out = document.getElementById('miniAiOutput');
    const btn = document.getElementById('miniAiBtn');
    if (!text) return;

    btn.disabled = true;
    btn.textContent = 'Checking...';
    out.innerHTML = '';

    try {
        const res = await fetch('ai_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ symptom: text })
        });
        const data = await res.json();

        if (!data.ok) {
            out.innerHTML = '<div class="ai-popup-res">Could not analyze symptoms.</div>';
            return;
        }

        let html = '<div class="ai-popup-res">';
        if (data.urgent) {
            html += '<div style="color:#b91c1c; font-weight:700; margin-bottom:5px;">Urgent: Please visit emergency if severe!</div>';
        }
        html += '<div><strong>Department:</strong> ' + escapeText(data.department) + '</div>';
        html += '<div style="margin-top:5px;">' + escapeText(data.reason) + '</div>';
        if (data.doctors && data.doctors.length > 0) {
            const firstDoc = data.doctors[0];
            html += '<div style="margin-top:8px;"><strong>Suggested:</strong> ' + escapeText(firstDoc.name) + '</div>';
            html += '<a href="appointments.php?doctor_id=' + parseInt(firstDoc.id || 1, 10) + '" style="display:inline-block; margin-top:6px; background:#2563eb; color:#fff; padding:5px 10px; border-radius:6px; text-decoration:none; font-weight:600;">Book Now</a>';
        }
        html += '</div>';
        out.innerHTML = html;
    } catch (e) {
        out.innerHTML = '<div class="ai-popup-res">Please use the full <a href="<?php echo h($symptomHref); ?>">Symptom Guide</a> page.</div>';
    } finally {
        btn.disabled = false;
        btn.textContent = 'Check Symptoms';
    }
}

document.addEventListener('DOMContentLoaded', updateDoctorDropdown);
</script>

</body>
</html>
```[cite: 16]
