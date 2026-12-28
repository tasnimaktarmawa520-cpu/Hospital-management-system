<?php
date_default_timezone_set('Asia/Dhaka');
require_once __DIR__ . '/auth.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    die('Database connection failed. Please start MySQL in XAMPP and check db.php.');
}

$is_logged = !empty($_SESSION['user_id']);
$user_id   = (int) ($_SESSION['user_id'] ?? 0);
$role      = $is_logged ? strtolower((string) ($_SESSION['role'] ?? 'patient')) : 'guest';
if ($role === 'super_admin') {
    $role = 'admin';
}

// Only Admin can add/toggle doctors. Guest & Patient are strictly View-Only.
$can_manage_doctors = ($is_logged && $role === 'admin');

// Block ALL POST actions for Guests (redirect to login) and non-admin (View-Only)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$is_logged) {
        header('Location: login.php?msg=login_required');
        exit;
    }
    if (!$can_manage_doctors) {
        set_flash('error', 'View-only access: Only Admin can modify doctors.');
        header('Location: doctors.php');
        exit;
    }
}

// 1. Ensure doctors table exists (compatible with XAMPP & InfinityFree)
@mysqli_query($conn, "CREATE TABLE IF NOT EXISTS doctors (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    name VARCHAR(150) NOT NULL,
    department VARCHAR(120) NOT NULL DEFAULT 'General',
    time_slots VARCHAR(255) NOT NULL DEFAULT '09:00 AM,10:00 AM,04:00 PM',
    consultation_fee DECIMAL(10, 2) NOT NULL DEFAULT 500.00,
    status VARCHAR(30) NOT NULL DEFAULT 'Available',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// 2. Detect column names safely
$dCols = [];
$dColRes = @mysqli_query($conn, "SHOW COLUMNS FROM doctors");
while ($dColRes && ($c = mysqli_fetch_assoc($dColRes))) {
    $dCols[] = $c['Field'];
}
if ($dColRes) {
    mysqli_free_result($dColRes);
}

$nameCol = in_array('name', $dCols, true) ? 'name' : (in_array('full_name', $dCols, true) ? 'full_name' : 'id');
$deptCol = in_array('department', $dCols, true) ? 'department' : (in_array('specialization', $dCols, true) ? 'specialization' : "''");
$slotCol = in_array('time_slots', $dCols, true) ? 'time_slots' : "''";
$feeCol  = in_array('consultation_fee', $dCols, true) ? 'consultation_fee' : '0';
$statCol = in_array('status', $dCols, true) ? 'status' : "'Available'";

// Department auto-presets (matches BD seed fees & slots)
$deptPresets = [
    'Medicine'                    => ['slots' => '09:00 AM,10:00 AM,11:00 AM,04:00 PM', 'fee' => 800.00],
    'Cardiology'                  => ['slots' => '04:00 PM,05:00 PM,06:00 PM',           'fee' => 1000.00],
    'Gynecology & Obstetrics'     => ['slots' => '09:00 AM,10:00 AM,11:00 AM',           'fee' => 900.00],
    'Pediatrics (Child)'          => ['slots' => '09:00 AM,10:00 AM,04:00 PM',           'fee' => 700.00],
    'Orthopedics'                 => ['slots' => '03:00 PM,04:00 PM,05:00 PM',           'fee' => 800.00],
    'Neurology'                   => ['slots' => '05:00 PM,06:00 PM,07:00 PM',           'fee' => 1000.00],
    'Dermatology (Skin & VD)'     => ['slots' => '10:00 AM,11:00 AM,04:00 PM',           'fee' => 700.00],
    'ENT (Ear, Nose, Throat)'     => ['slots' => '09:00 AM,10:00 AM,05:00 PM',           'fee' => 700.00],
    'Ophthalmology (Eye)'         => ['slots' => '10:00 AM,11:00 AM,12:00 PM',           'fee' => 600.00],
    'Gastroenterology'            => ['slots' => '04:00 PM,05:00 PM,06:00 PM',           'fee' => 900.00],
    'Nephrology (Kidney)'         => ['slots' => '10:00 AM,11:00 AM,05:00 PM',           'fee' => 900.00],
    'Urology'                     => ['slots' => '05:00 PM,06:00 PM,07:00 PM',           'fee' => 900.00],
    'Pulmonology (Chest)'         => ['slots' => '09:00 AM,10:00 AM,04:00 PM',           'fee' => 800.00],
    'Endocrinology & Diabetes'    => ['slots' => '10:00 AM,11:00 AM,05:00 PM',           'fee' => 800.00],
    'Psychiatry (Mental Health)'  => ['slots' => '05:00 PM,06:00 PM,07:00 PM',           'fee' => 900.00],
    'General Surgery'             => ['slots' => '11:00 AM,12:00 PM,04:00 PM',           'fee' => 800.00],
    'Dentistry (Dental)'          => ['slots' => '09:00 AM,10:00 AM,11:00 AM',           'fee' => 500.00],
];

function normalize_doctor_name(string $name): string {
    $name = trim(preg_replace('/\s+/', ' ', $name) ?? $name);
    if ($name === '') return '';
    if (!preg_match('/^dr\.?\s+/i', $name)) {
        return 'Dr. ' . $name;
    }
    return preg_replace('/^dr\.?\s+/i', 'Dr. ', $name) ?? $name;
}

function find_dept_preset(string $dept, array $presets): ?array {
    $needle = strtolower(trim($dept));
    if ($needle === '') return null;
    foreach ($presets as $k => $v) {
        if (strtolower($k) === $needle) return $v;
    }
    foreach ($presets as $k => $v) {
        if (str_contains(strtolower($k), $needle) || str_contains($needle, strtolower($k))) {
            return $v;
        }
    }
    return null;
}

// 3. Auto-seed 46 Bangladeshi doctors ONLY when table is completely empty
function seed_bd_doctors($conn, $dCols) {
    if (!($conn instanceof mysqli)) return;
    $nameField = in_array('name', $dCols, true) ? 'name' : (in_array('full_name', $dCols, true) ? 'full_name' : '');
    $deptField = in_array('department', $dCols, true) ? 'department' : (in_array('specialization', $dCols, true) ? 'specialization' : '');
    if ($nameField === '' || $deptField === '') return;

    $cntRes = @mysqli_query($conn, "SELECT COUNT(*) AS c FROM doctors");
    $cntRow = $cntRes ? mysqli_fetch_assoc($cntRes) : null;
    if ($cntRes) mysqli_free_result($cntRes);
    if ((int)($cntRow['c'] ?? 0) > 0) return;

    $hasSlot = in_array('time_slots', $dCols, true);
    $hasFee  = in_array('consultation_fee', $dCols, true);
    $hasStat = in_array('status', $dCols, true);

    $seedDoctors = [
        ['Dr. Md. Kamrul Hasan', 'Medicine', '09:00 AM,10:00 AM,11:00 AM,04:00 PM', 800.00, 'Available'],
        ['Dr. Farhana Rahman', 'Medicine', '10:00 AM,11:00 AM,05:00 PM,06:00 PM', 800.00, 'Available'],
        ['Dr. Monirul Islam', 'Medicine', '04:00 PM,05:00 PM,07:00 PM,08:00 PM', 800.00, 'Available'],
        ['Dr. A. K. M. Rafiqul Islam', 'Cardiology', '04:00 PM,05:00 PM,06:00 PM', 1000.00, 'Available'],
        ['Dr. Nasrin Sultana', 'Cardiology', '10:00 AM,11:00 AM,12:00 PM', 1000.00, 'Available'],
        ['Dr. Zahidul Karim', 'Cardiology', '06:00 PM,07:00 PM,08:00 PM', 1000.00, 'Available'],
        ['Dr. Sharmin Akter', 'Gynecology & Obstetrics', '09:00 AM,10:00 AM,11:00 AM', 900.00, 'Available'],
        ['Dr. Taslima Begum', 'Gynecology & Obstetrics', '04:00 PM,05:00 PM,06:00 PM', 900.00, 'Available'],
        ['Dr. Rowshan Ara', 'Gynecology & Obstetrics', '06:00 PM,07:00 PM,08:00 PM', 900.00, 'Available'],
        ['Dr. Mahbubur Rahman', 'Pediatrics (Child)', '09:00 AM,10:00 AM,04:00 PM', 700.00, 'Available'],
        ['Dr. Nusrat Jahan', 'Pediatrics (Child)', '11:00 AM,12:00 PM,05:00 PM', 700.00, 'Available'],
        ['Dr. Saiful Azam', 'Pediatrics (Child)', '06:00 PM,07:00 PM,08:00 PM', 700.00, 'Available'],
        ['Dr. Sajidul Islam', 'Orthopedics', '03:00 PM,04:00 PM,05:00 PM', 800.00, 'Available'],
        ['Dr. Enamul Haque', 'Orthopedics', '05:00 PM,06:00 PM,07:00 PM', 800.00, 'Available'],
        ['Dr. Habibur Rahman', 'Orthopedics', '10:00 AM,11:00 AM,04:00 PM', 800.00, 'Available'],
        ['Dr. Tanvir Ahmed', 'Neurology', '05:00 PM,06:00 PM,07:00 PM', 1000.00, 'Available'],
        ['Dr. Rubina Yasmin', 'Neurology', '10:00 AM,11:00 AM,04:00 PM', 1000.00, 'Available'],
        ['Dr. Golam Mawla', 'Neurology', '06:00 PM,07:00 PM,08:00 PM', 1000.00, 'Available'],
        ['Dr. Rumana Karim', 'Dermatology (Skin & VD)', '10:00 AM,11:00 AM,04:00 PM', 700.00, 'Available'],
        ['Dr. Shahriar Kabir', 'Dermatology (Skin & VD)', '05:00 PM,06:00 PM,07:00 PM', 700.00, 'Available'],
        ['Dr. Lamia Islam', 'Dermatology (Skin & VD)', '09:00 AM,10:00 AM,05:00 PM', 700.00, 'Available'],
        ['Dr. Mizanur Rahman', 'ENT (Ear, Nose, Throat)', '09:00 AM,10:00 AM,05:00 PM', 700.00, 'Available'],
        ['Dr. Ferdous Alam', 'ENT (Ear, Nose, Throat)', '04:00 PM,05:00 PM,06:00 PM', 700.00, 'Available'],
        ['Dr. Selina Parvin', 'ENT (Ear, Nose, Throat)', '11:00 AM,12:00 PM,06:00 PM', 700.00, 'Available'],
        ['Dr. Sabrina Yasmin', 'Ophthalmology (Eye)', '10:00 AM,11:00 AM,12:00 PM', 600.00, 'Available'],
        ['Dr. Anwar Hossain', 'Ophthalmology (Eye)', '04:00 PM,05:00 PM,06:00 PM', 600.00, 'Available'],
        ['Dr. Morshed Alam', 'Ophthalmology (Eye)', '09:00 AM,10:00 AM,04:00 PM', 600.00, 'Available'],
        ['Dr. Zahidul Haque', 'Gastroenterology', '04:00 PM,05:00 PM,06:00 PM', 900.00, 'Available'],
        ['Dr. Mahmudul Hasan', 'Gastroenterology', '10:00 AM,11:00 AM,05:00 PM', 900.00, 'Available'],
        ['Dr. Afroz Begum', 'Gastroenterology', '06:00 PM,07:00 PM,08:00 PM', 900.00, 'Available'],
        ['Dr. Aminul Islam', 'Nephrology (Kidney)', '10:00 AM,11:00 AM,05:00 PM', 900.00, 'Available'],
        ['Dr. Faisal Mahmud', 'Urology', '05:00 PM,06:00 PM,07:00 PM', 900.00, 'Available'],
        ['Dr. Khaled Mahmud', 'Nephrology (Kidney)', '04:00 PM,05:00 PM,06:00 PM', 900.00, 'Available'],
        ['Dr. Shafiqul Islam', 'Pulmonology (Chest)', '09:00 AM,10:00 AM,04:00 PM', 800.00, 'Available'],
        ['Dr. Delwar Hossain', 'Pulmonology (Chest)', '05:00 PM,06:00 PM,07:00 PM', 800.00, 'Available'],
        ['Dr. Nadia Chowdhury', 'Endocrinology & Diabetes', '10:00 AM,11:00 AM,05:00 PM', 800.00, 'Available'],
        ['Dr. Shamsul Huda', 'Endocrinology & Diabetes', '04:00 PM,05:00 PM,06:00 PM', 800.00, 'Available'],
        ['Dr. Meherunnesa', 'Endocrinology & Diabetes', '09:00 AM,10:00 AM,04:00 PM', 800.00, 'Available'],
        ['Dr. Imran Hossain', 'Psychiatry (Mental Health)', '05:00 PM,06:00 PM,07:00 PM', 900.00, 'Available'],
        ['Dr. Fahmida Khatun', 'Psychiatry (Mental Health)', '04:00 PM,05:00 PM,06:00 PM', 900.00, 'Available'],
        ['Dr. Rezaul Karim', 'General Surgery', '11:00 AM,12:00 PM,04:00 PM', 800.00, 'Available'],
        ['Dr. Nurul Amin', 'General Surgery', '05:00 PM,06:00 PM,07:00 PM', 800.00, 'Available'],
        ['Dr. Towhidul Islam', 'General Surgery', '09:00 AM,10:00 AM,05:00 PM', 800.00, 'Available'],
        ['Dr. Mehedi Hasan', 'Dentistry (Dental)', '09:00 AM,10:00 AM,11:00 AM', 500.00, 'Available'],
        ['Dr. Arpita Das', 'Dentistry (Dental)', '04:00 PM,05:00 PM,06:00 PM', 500.00, 'Available'],
        ['Dr. Rakibul Hasan', 'Dentistry (Dental)', '06:00 PM,07:00 PM,08:00 PM', 500.00, 'Available'],
    ];

    foreach ($seedDoctors as $d) {
        $n     = mysqli_real_escape_string($conn, $d[0]);
        $dept  = mysqli_real_escape_string($conn, $d[1]);
        $slots = mysqli_real_escape_string($conn, $d[2]);
        $fee   = (float) $d[3];
        $st    = mysqli_real_escape_string($conn, $d[4]);

        if ($hasSlot && $hasFee && $hasStat) {
            @mysqli_query($conn, "INSERT INTO doctors ({$nameField}, {$deptField}, time_slots, consultation_fee, status) VALUES ('{$n}', '{$dept}', '{$slots}', {$fee}, '{$st}')");
        } else {
            @mysqli_query($conn, "INSERT INTO doctors ({$nameField}, {$deptField}) VALUES ('{$n}', '{$dept}')");
        }
    }
}

seed_bd_doctors($conn, $dCols);

// 4. Handle Admin Add Doctor (with auto-preset fallback)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_manage_doctors && isset($_POST['add_doctor'])) {
    require_db();
    $name   = normalize_doctor_name((string) ($_POST['name'] ?? ''));
    $dept   = trim((string) ($_POST['department'] ?? 'General'));
    $preset = find_dept_preset($dept, $deptPresets);

    $slotRaw = trim((string) ($_POST['time_slots'] ?? ''));
    $slot    = $slotRaw !== '' ? $slotRaw : ($preset['slots'] ?? '09:00 AM,10:00 AM,04:00 PM');

    $feeRaw = trim((string) ($_POST['consultation_fee'] ?? ''));
    $fee    = ($feeRaw !== '' && is_numeric($feeRaw))
        ? max(0, (float) $feeRaw)
        : (float) ($preset['fee'] ?? 500.00);

    $st = trim((string) ($_POST['status'] ?? 'Available'));
    if (!in_array($st, ['Available', 'On Leave'], true)) {
        $st = 'Available';
    }

    if ($name !== '') {
        $ins = mysqli_prepare($conn, "INSERT INTO doctors ({$nameCol}, {$deptCol}, time_slots, consultation_fee, status) VALUES (?, ?, ?, ?, ?)");
        if ($ins) {
            mysqli_stmt_bind_param($ins, "sssds", $name, $dept, $slot, $fee, $st);
            if (mysqli_stmt_execute($ins)) {
                set_flash('success', 'Doctor added successfully.');
            } else {
                set_flash('error', 'Failed to add doctor: ' . mysqli_error($conn));
            }
            mysqli_stmt_close($ins);
        }
    }
    header('Location: doctors.php');
    exit;
}

// 5. Handle Admin Toggle Status (Available <-> On Leave)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_manage_doctors && isset($_POST['toggle_doctor_status'])) {
    require_db();
    $doc_id = (int) ($_POST['doctor_id'] ?? 0);
    $new_st = trim($_POST['status'] ?? 'On Leave');
    if (!in_array($new_st, ['Available', 'On Leave'], true)) {
        $new_st = 'On Leave';
    }
    if ($doc_id > 0 && in_array('status', $dCols, true)) {
        $upd = mysqli_prepare($conn, "UPDATE doctors SET status = ? WHERE id = ?");
        if ($upd) {
            mysqli_stmt_bind_param($upd, "si", $new_st, $doc_id);
            mysqli_stmt_execute($upd);
            mysqli_stmt_close($upd);
            set_flash('success', "Doctor status updated to {$new_st}.");
        }
    }
    header('Location: doctors.php');
    exit;
}

// 6. Search, Department & Specific Doctor Filter
$search     = trim((string) ($_GET['q'] ?? ''));
$deptFilter = trim((string) ($_GET['department'] ?? ''));
$docFilter  = trim((string) ($_GET['doctor'] ?? ''));
$docIdFilter = (int) ($_GET['doctor_id'] ?? 0);

$doctors = [];
$whereClause = $can_manage_doctors ? "WHERE 1=1" : "WHERE LOWER(TRIM({$statCol})) = 'available'";

$selectSql = "SELECT id,
                     COALESCE(NULLIF({$nameCol}, ''), CONCAT('Doctor #', id)) AS name,
                     COALESCE(NULLIF({$deptCol}, ''), 'General') AS department,
                     {$slotCol} AS time_slots,
                     {$feeCol} AS consultation_fee,
                     {$statCol} AS status
              FROM doctors
              {$whereClause}";

$res = @mysqli_query($conn, $selectSql . " ORDER BY department ASC, name ASC");
while ($res && ($row = mysqli_fetch_assoc($res))) {
    $rowName = trim((string) ($row['name'] ?? ''));
    $rowDept = trim((string) ($row['department'] ?? ''));
    $rowId   = (int) ($row['id'] ?? 0);

    if ($docIdFilter > 0 && $rowId !== $docIdFilter) {
        if ($docFilter === '' || strcasecmp($rowName, $docFilter) !== 0) {
            continue;
        }
    }
    if ($docFilter !== '') {
        $cleanFilter = preg_replace('/\s*\([^)]*\)\s*$/', '', $docFilter) ?? $docFilter;
        if (stripos($rowName, $cleanFilter) === false && strcasecmp($rowName, $docFilter) !== 0) {
            continue;
        }
    }
    if ($deptFilter !== '') {
        $deptMatch = (strcasecmp($rowDept, $deptFilter) === 0)
            || (stripos($rowDept, $deptFilter) !== false)
            || (stripos($deptFilter, $rowDept) !== false);
        if (!$deptMatch) {
            continue;
        }
    }
    if ($search !== '') {
        $hay = strtolower($rowName . ' ' . $rowDept);
        if (!str_contains($hay, strtolower($search))) {
            continue;
        }
    }

    $doctors[] = $row;
}
if ($res) {
    mysqli_free_result($res);
}

// Fallback if index.php sent a sample/preset doctor name not yet in DB table
if (empty($doctors) && ($docFilter !== '' || $deptFilter !== '')) {
    $fallbackName = preg_replace('/\s*\([^)]*\)\s*$/', '', $docFilter) ?: $docFilter;
    $preset = find_dept_preset($deptFilter, $deptPresets);
    $doctors[] = [
        'id' => $docIdFilter > 0 ? $docIdFilter : 0,
        'name' => $fallbackName !== '' ? normalize_doctor_name($fallbackName) : 'Specialist Doctor',
        'department' => $deptFilter !== '' ? $deptFilter : 'General',
        'time_slots' => $preset['slots'] ?? '09:00 AM,10:00 AM,04:00 PM',
        'consultation_fee' => $preset['fee'] ?? 500.00,
        'status' => 'Available',
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Available Doctors - HIRA General Hospital</title>
    <?php if (file_exists(__DIR__ . '/style.css')): ?>
        <link rel="stylesheet" href="style.css">
    <?php endif; ?>
    <style>
        * { box-sizing: border-box; font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; }
        body { background: #f1f5f9; color: #1e293b; margin: 0; }
        .container { max-width: 1120px; width: 100%; margin: 22px auto; padding: 0 16px; }
        .page-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 16px; }
        .page-header h1 { margin: 0; font-size: 24px; }
        .card { background: #fff; border-radius: 12px; padding: 20px; border: 1px solid #e2e8f0; box-shadow: 0 4px 14px rgba(15, 23, 42, 0.04); margin-bottom: 18px; }
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; }
        .form-group label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 5px; }
        .form-group input, .form-group select { width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; }
        .btn { display: inline-block; padding: 8px 15px; border-radius: 8px; border: none; font-weight: 600; font-size: 13px; cursor: pointer; text-decoration: none; background: #0d9488; color: #fff; transition: background 0.18s ease, box-shadow 0.18s ease; }
        .btn:hover { background: #0f766e; box-shadow: 0 4px 12px rgba(13, 148, 136, 0.25); }
        .btn-secondary { background: #134e4a; color: #fff; }
        .btn-secondary:hover { background: #0f172a; }
        .btn-accent { background: #f59e0b; color: #0f172a; font-weight: 700; }
        .btn-accent:hover { background: #d97706; color: #fff; }
        .btn-danger { background: #dc2626; color: #fff; }
        .btn-danger:hover { background: #b91c1c; }
        .btn-sm { padding: 6px 12px; font-size: 12.5px; }
        .table-wrap { width: 100%; overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        th, td { padding: 10px 12px; border-bottom: 1px solid #e2e8f0; text-align: left; font-size: 13.5px; }
        th { background: #f8fafc; font-weight: 700; color: #334155; }
        .badge { display: inline-block; padding: 3px 9px; border-radius: 6px; font-size: 12px; font-weight: 700; }
        .badge-on { background: #dcfce7; color: #166534; }
        .badge-off { background: #fee2e2; color: #991b1b; }
        .alert { padding: 10px 14px; border-radius: 8px; margin-bottom: 14px; font-weight: 600; font-size: 13.5px; }
        .alert-warning { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
        .alert-success { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    </style>
</head>
<body>
<?php if (file_exists(__DIR__ . '/navbar.php')) include __DIR__ . '/navbar.php'; ?>

<div class="container">
    <div class="page-header">
        <h1><?= $can_manage_doctors ? 'Manage Doctors &amp; Availability' : 'Available Doctors &amp; Visiting Hours' ?></h1>
        <form method="GET" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <?php if ($deptFilter !== ''): ?>
                <input type="hidden" name="department" value="<?= h($deptFilter) ?>">
            <?php endif; ?>
            <input type="text" name="q" value="<?= h($search !== '' ? $search : $docFilter) ?>" placeholder="Search doctor or department..." style="width:280px;max-width:100%;padding:7px 12px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;">
            <button type="submit" class="btn btn-secondary btn-sm">Search</button>
            <?php if ($search !== '' || $deptFilter !== '' || $docFilter !== '' || $docIdFilter > 0): ?>
                <a href="doctors.php" class="btn btn-light btn-sm" style="background:#e2e8f0;color:#0f172a;">Reset</a>
            <?php endif; ?>
            <?php if (!$is_logged): ?>
                <a href="login.php?msg=login_required" class="btn btn-accent btn-sm">Login to Book</a>
            <?php endif; ?>
        </form>
    </div>

    <?php show_flash(); ?>

    <?php if (!$is_logged): ?>
        <div class="alert alert-warning">
            Guest View: You can browse all available doctor names, departments, time slots, and fees without logging in. To book an appointment, please
            <a href="login.php?msg=login_required" style="font-weight:700;text-decoration:underline;color:#92400e;">login first</a>.
        </div>
    <?php endif; ?>

    <?php if ($can_manage_doctors): ?>
    <div class="card">
        <h2 style="margin-top:0;">Add Doctor (Admin)</h2>
        <form method="POST" id="addDoctorForm">
            <div class="form-grid">
                <div class="form-group">
                    <label>Name *</label>
                    <input type="text" name="name" id="docName" placeholder="e.g. Mahmudul Hasan" required>
                </div>
                <div class="form-group">
                    <label>Department *</label>
                    <input type="text" name="department" id="docDept" list="deptPresetsList" placeholder="Select or type department" required>
                    <datalist id="deptPresetsList">
                        <?php foreach (array_keys($deptPresets) as $dName): ?>
                            <option value="<?= h($dName) ?>">
                        <?php endforeach; ?>
                    </datalist>
                </div>
                <div class="form-group">
                    <label>Time Slots (Auto)</label>
                    <input type="text" name="time_slots" id="docSlots" value="09:00 AM,10:00 AM,04:00 PM">
                </div>
                <div class="form-group">
                    <label>Fee (BDT) (Auto)</label>
                    <input type="number" step="0.01" name="consultation_fee" id="docFee" value="500">
                </div>
                <div class="form-group">
                    <label>Status</label>
                    <select name="status">
                        <option value="Available">Available</option>
                        <option value="On Leave">On Leave</option>
                    </select>
                </div>
            </div>
            <button type="submit" name="add_doctor" class="btn" style="margin-top:12px;">Save Doctor</button>
        </form>
    </div>
    <?php endif; ?>

    <div class="card">
        <h2 style="margin-top:0;">
            <?= $can_manage_doctors ? 'All Doctors' : 'Available Doctor Directory' ?> (<?= count($doctors) ?>)
        </h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Doctor Name</th>
                        <th>Department</th>
                        <th>Time Slots</th>
                        <th>Fee (BDT)</th>
                        <th>Status</th>
                        <th>Action</th>
                        <?php if ($can_manage_doctors): ?>
                            <th>Availability Control</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($doctors)): ?>
                        <tr><td colspan="<?= $can_manage_doctors ? 7 : 6 ?>">No doctors found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($doctors as $doc): ?>
                            <?php $is_avail = (strtolower(trim((string) $doc['status'])) === 'available'); ?>
                            <tr>
                                <td><strong><?= h($doc['name']) ?></strong></td>
                                <td><?= h($doc['department']) ?></td>
                                <td><?= h($doc['time_slots'] ?: '09:00 AM - 05:00 PM') ?></td>
                                <td><?= number_format((float)$doc['consultation_fee'], 2) ?></td>
                                <td>
                                    <span class="badge <?= $is_avail ? 'badge-on' : 'badge-off' ?>">
                                        <?= h($doc['status']) ?>
                                    </span>
                                </td>
                                <td>
                                    <a href="appointments.php?doctor_id=<?= (int)$doc['id'] ?>&amp;doctor=<?= urlencode((string)$doc['name']) ?>&amp;department=<?= urlencode((string)$doc['department']) ?>" class="btn btn-sm">Book</a>
                                </td>
                                <?php if ($can_manage_doctors): ?>
                                    <td>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="toggle_doctor_status" value="1">
                                            <input type="hidden" name="doctor_id" value="<?= (int)$doc['id'] ?>">
                                            <input type="hidden" name="status" value="<?= $is_avail ? 'On Leave' : 'Available' ?>">
                                            <button type="submit" class="btn <?= $is_avail ? 'btn-danger' : '' ?> btn-sm">
                                                <?= $is_avail ? 'Turn Off' : 'Set Available' ?>
                                            </button>
                                        </form>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
(function() {
    const presets = <?= json_encode($deptPresets, JSON_UNESCAPED_UNICODE) ?>;
    const deptEl  = document.getElementById('docDept');
    const slotsEl = document.getElementById('docSlots');
    const feeEl   = document.getElementById('docFee');
    const nameEl  = document.getElementById('docName');
    const formEl  = document.getElementById('addDoctorForm');

    function matchPreset(raw) {
        const needle = (raw || '').trim().toLowerCase();
        if (!needle) return null;
        for (const [k, v] of Object.entries(presets)) {
            if (k.toLowerCase() === needle) return v;
        }
        for (const [k, v] of Object.entries(presets)) {
            const kl = k.toLowerCase();
            if (kl.includes(needle) || needle.includes(kl)) return v;
        }
        return null;
    }

    function applyPreset() {
        if (!deptEl) return;
        const p = matchPreset(deptEl.value);
        if (!p) return;
        if (slotsEl) slotsEl.value = p.slots;
        if (feeEl)   feeEl.value   = Number(p.fee).toFixed(2);
    }

    if (deptEl) {
        deptEl.addEventListener('input', applyPreset);
        deptEl.addEventListener('change', applyPreset);
    }

    function normalizeName() {
        if (!nameEl) return;
        const v = nameEl.value.trim().replace(/\s+/g, ' ');
        if (!v) return;
        nameEl.value = /^dr\.?\s+/i.test(v) ? v.replace(/^dr\.?\s+/i, 'Dr. ') : ('Dr. ' + v);
    }

    if (nameEl) nameEl.addEventListener('blur', normalizeName);
    if (formEl) formEl.addEventListener('submit', normalizeName);
})();
</script>
</body>
</html>
```[cite: 3, 16]
