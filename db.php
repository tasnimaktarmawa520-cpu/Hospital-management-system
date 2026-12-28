<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Dhaka');

$GEMINI_API_KEY = getenv('GEMINI_API_KEY') ?: '';

$current_host = strtolower($_SERVER['HTTP_HOST'] ?? 'localhost');
$current_host = explode(':', $current_host)[0];
$is_local = in_array($current_host, ['localhost', '127.0.0.1', '::1'], true)
    || substr($current_host, -6) === '.local'
    || substr($current_host, -5) === '.test';

if ($is_local) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);

    $host = 'localhost';
    $user = 'root';
    $pass = '';
    $db   = 'hira_db';
} else {
    ini_set('display_errors', '0');
    error_reporting(0);

    $host = 'sql204.infinityfree.com';
    $user = 'if0_43585331';
    $pass = '153292nur';
    $db   = 'if0_43585331_hira_db';
}

if (file_exists(__DIR__ . '/db_config.php')) {
    include __DIR__ . '/db_config.php';
}

mysqli_report(MYSQLI_REPORT_OFF);
$conn = @mysqli_connect($host, $user, $pass, $db);

if (!$conn && $is_local) {
    $tmp_conn = @mysqli_connect($host, $user, $pass);
    if ($tmp_conn) {
        @mysqli_query($tmp_conn, 'CREATE DATABASE IF NOT EXISTS `' . $db . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        @mysqli_close($tmp_conn);
        $conn = @mysqli_connect($host, $user, $pass, $db);
    }
}

if ($conn) {
    mysqli_set_charset($conn, 'utf8mb4');
    @mysqli_query($conn, "SET time_zone = '+06:00'");
    init_hospital_db($conn);
}

function init_hospital_db($conn) {
    static $done = false;
    if ($done || !$conn) {
        return;
    }
    $done = true;

    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        email VARCHAR(100) NOT NULL UNIQUE,
        password VARCHAR(255) NOT NULL,
        role VARCHAR(50) NOT NULL DEFAULT 'patient',
        phone VARCHAR(25) DEFAULT '',
        hospital_id INT NULL,
        status ENUM('Active', 'Inactive') DEFAULT 'Active',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($conn, "UPDATE users SET role = 'admin' WHERE LOWER(role) = 'super_admin'");
    @mysqli_query($conn, "UPDATE users SET role = 'admin' WHERE email = 'admin@hira.com' AND (role IS NULL OR role = '' OR LOWER(role) = 'super_admin')");

    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS doctors (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NULL,
        name VARCHAR(120) NOT NULL,
        department VARCHAR(80) NOT NULL,
        qualification VARCHAR(150) NOT NULL,
        available_days VARCHAR(120) NOT NULL,
        time_slots VARCHAR(255) NOT NULL,
        consultation_fee DECIMAL(10, 2) NOT NULL DEFAULT 500.00,
        status ENUM('Available', 'Unavailable') DEFAULT 'Available',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS patients (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_code VARCHAR(30) NOT NULL UNIQUE,
        user_id INT NULL,
        full_name VARCHAR(120) NOT NULL,
        age INT NOT NULL,
        gender ENUM('Male', 'Female', 'Other') NOT NULL,
        phone VARCHAR(25) NOT NULL,
        blood_group VARCHAR(10) DEFAULT '',
        address VARCHAR(255) DEFAULT '',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS appointments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NOT NULL,
        doctor_id INT NOT NULL,
        appointment_date DATE NOT NULL,
        time_slot VARCHAR(30) NOT NULL,
        status ENUM('Requested', 'Scheduled', 'Completed', 'Cancelled') DEFAULT 'Scheduled',
        is_emergency TINYINT(1) DEFAULT 0,
        reason VARCHAR(255) DEFAULT '',
        created_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS visit_notes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        appointment_id INT NOT NULL,
        patient_id INT NOT NULL,
        doctor_id INT NOT NULL,
        symptoms TEXT NOT NULL,
        diagnosis TEXT NOT NULL,
        prescription TEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS lab_results (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NOT NULL,
        test_name VARCHAR(150) NOT NULL,
        result_value TEXT NOT NULL,
        normal_range VARCHAR(100) DEFAULT '',
        remarks TEXT,
        test_date DATE NOT NULL,
        added_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS lab_tests_catalog (
        id INT AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(30) NOT NULL UNIQUE,
        name VARCHAR(200) NOT NULL,
        category VARCHAR(80) NOT NULL DEFAULT 'Pathology',
        prep VARCHAR(150) NOT NULL DEFAULT 'No fasting required',
        report VARCHAR(100) NOT NULL DEFAULT 'Same Day',
        fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS bills (
        id INT AUTO_INCREMENT PRIMARY KEY,
        bill_no VARCHAR(30) NOT NULL UNIQUE,
        patient_id INT NOT NULL,
        appointment_id INT NULL,
        service_details TEXT NOT NULL,
        total_amount DECIMAL(10, 2) NOT NULL,
        paid_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        due_amount DECIMAL(10, 2) NOT NULL,
        payment_status ENUM('Unpaid', 'Partly Paid', 'Paid') DEFAULT 'Unpaid',
        correction_reason TEXT NULL,
        created_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS payments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        bill_id INT NOT NULL,
        amount DECIMAL(10, 2) NOT NULL,
        payment_method VARCHAR(50) NOT NULL DEFAULT 'Cash',
        received_by INT NULL,
        paid_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS hospitals (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(150) NOT NULL,
        address VARCHAR(255) NOT NULL,
        phone VARCHAR(30) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS live_notices (
        id INT AUTO_INCREMENT PRIMARY KEY,
        message VARCHAR(255) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS password_resets (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(100) NOT NULL,
        token VARCHAR(100) NOT NULL,
        expires_at DATETIME NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $uRes = @mysqli_query($conn, 'SELECT COUNT(*) FROM users');
    $uRow = $uRes ? mysqli_fetch_row($uRes) : [0];
    if ($uRes) mysqli_free_result($uRes);
    if ((int) ($uRow[0] ?? 0) === 0) {
        $passHash = password_hash('123456', PASSWORD_DEFAULT);
        @mysqli_query($conn, "INSERT IGNORE INTO users (id, name, email, password, role, phone) VALUES
            (1, 'System Admin',     'admin@hira.com',     '$passHash', 'admin',         '01711000001'),
            (2, 'Sadia Afrin',      'reception@hira.com', '$passHash', 'receptionist',  '01711000002'),
            (3, 'Dr. Kamrul Hasan', 'doctor1@hira.com',   '$passHash', 'doctor',        '01711000003'),
            (4, 'Dr. Nusrat Jahan', 'doctor2@hira.com',   '$passHash', 'doctor',        '01711000004'),
            (5, 'Mehedi Lab Tech',  'lab@hira.com',       '$passHash', 'lab_staff',     '01711000005'),
            (6, 'Rashed Accounts',  'billing@hira.com',   '$passHash', 'billing_staff', '01711000006'),
            (7, 'Rahim Uddin',      'patient@hira.com',   '$passHash', 'patient',       '01811000007')");

        @mysqli_query($conn, "INSERT IGNORE INTO patients (id, patient_code, user_id, full_name, age, gender, phone, blood_group, address) VALUES
            (1, 'PT-2026-0001', 7,    'Rahim Uddin',   34, 'Male',   '01811000007', 'B+', 'Uttara Sector 7, Dhaka'),
            (2, 'PT-2026-0002', NULL, 'Farhana Akter', 27, 'Female', '01911000008', 'O+', 'Mirpur 10, Dhaka')");
    }

    $dRes = @mysqli_query($conn, 'SELECT COUNT(*) FROM doctors');
    $dRow = $dRes ? mysqli_fetch_row($dRes) : [0];
    if ($dRes) mysqli_free_result($dRes);
    if ((int) ($dRow[0] ?? 0) < 3) {
        @mysqli_query($conn, "INSERT IGNORE INTO doctors (id, user_id, name, department, qualification, available_days, time_slots, consultation_fee, status) VALUES
            (1,  3,    'Dr. Kamrul Hasan',    'Medicine',         'MBBS, FCPS (Medicine)',    'Sat, Sun, Mon, Tue, Wed', '09:00 AM,09:30 AM,10:00 AM,10:30 AM,11:00 AM,04:00 PM,04:30 PM', 800.00,  'Available'),
            (2,  4,    'Dr. Nusrat Jahan',    'Cardiology',       'MBBS, MD (Cardiology)',    'Sun, Tue, Thu',           '10:00 AM,10:30 AM,11:00 AM,11:30 AM,05:00 PM,05:30 PM',          1000.00, 'Available'),
            (3,  NULL, 'Dr. Mahmudul Hasan',  'Cardiology',       'MBBS, FCPS (Cardiology)',  'Sat, Mon, Wed',           '10:00 AM,10:30 AM,11:00 AM,03:00 PM,03:30 PM',                   800.00,  'Available'),
            (4,  NULL, 'Dr. Tahmina Akter',   'Medicine',         'MBBS, MD (Medicine)',      'Sun, Tue, Thu',           '05:00 PM,05:30 PM,06:00 PM,07:00 PM,08:00 PM',                   600.00,  'Available'),
            (5,  NULL, 'Dr. Farhana Rahman',  'Neurology',        'MBBS, MD (Neurology)',     'Sun, Tue, Thu',           '11:00 AM,11:30 AM,12:00 PM,02:00 PM,02:30 PM',                   800.00,  'Available'),
            (6,  NULL, 'Dr. Sharmin Sultana', 'Gynecology',       'MBBS, FCPS (Gynecology)',  'Daily',                   '10:00 AM,10:30 AM,11:00 AM,12:00 PM,01:00 PM',                   700.00,  'Available'),
            (7,  NULL, 'Dr. Tanvir Ahmed',    'Orthopedics',      'MBBS, MS (Orthopedics)',   'Sat, Mon, Wed',           '03:00 PM,03:30 PM,04:00 PM,05:00 PM,06:00 PM',                   700.00,  'Available'),
            (8,  NULL, 'Dr. Samia Islam',     'Pediatrics',       'MBBS, DCH (Pediatrics)',   'Sat, Sun, Mon, Tue, Wed', '04:00 PM,04:30 PM,05:00 PM,06:00 PM,07:00 PM',                   600.00,  'Available'),
            (9,  NULL, 'Dr. Nadia Chowdhury', 'Dermatology',      'MBBS, DDV (Dermatology)',  'Sun, Tue, Thu',           '03:00 PM,03:30 PM,04:00 PM,05:00 PM,06:00 PM',                   600.00,  'Available'),
            (10, NULL, 'Dr. Rafiqul Islam',   'ENT',              'MBBS, DLO (ENT)',          'Sat, Mon, Wed',           '05:00 PM,05:30 PM,06:00 PM,07:00 PM,08:00 PM',                   600.00,  'Available'),
            (11, NULL, 'Dr. Ashraful Alam',   'General Surgery',  'MBBS, FCPS (Surgery)',     'Sat, Mon, Thu',           '11:00 AM,11:30 AM,12:00 PM,01:00 PM,02:00 PM',                   800.00,  'Available'),
            (12, NULL, 'Dr. Rehana Parvin',   'Gastroenterology', 'MBBS, MD (Gastro)',        'Sun, Tue, Wed',           '04:00 PM,04:30 PM,05:00 PM,06:00 PM,07:00 PM',                   800.00,  'Available'),
            (13, NULL, 'Dr. Tariqul Haque',   'Ophthalmology',    'MBBS, DO (Eye)',           'Sat, Sun, Mon, Tue, Wed', '10:00 AM,10:30 AM,11:00 AM,12:00 PM,01:00 PM',                   650.00,  'Available'),
            (14, NULL, 'Dr. Zahidul Karim',   'Urology',          'MBBS, MS (Urology)',       'Sun, Tue, Thu',           '05:00 PM,05:30 PM,06:00 PM,07:00 PM',                            850.00,  'Available'),
            (15, NULL, 'Dr. Maliha Tabassum', 'Psychiatry',       'MBBS, MPhil (Psychiatry)', 'Sat, Mon, Wed',           '03:00 PM,03:30 PM,04:00 PM,05:00 PM,06:00 PM',                   800.00,  'Available'),
            (16, NULL, 'Dr. Imran Hossain',   'Dental',           'BDS, FCPS (Oral Surgery)', 'Daily',                   '10:00 AM,11:00 AM,12:00 PM,04:00 PM,05:00 PM',                   500.00,  'Available')");
    }

    $cRes = @mysqli_query($conn, 'SELECT COUNT(*) FROM lab_tests_catalog');
    $cRow = $cRes ? mysqli_fetch_row($cRes) : [0];
    if ($cRes) mysqli_free_result($cRes);
    if ((int) ($cRow[0] ?? 0) === 0) {
        @mysqli_query($conn, "INSERT IGNORE INTO lab_tests_catalog (code, name, category, prep, report, fee, is_active) VALUES
            ('2HABF-01', '2 Hours After Breakfast / Glucose (2HABF)', 'Biochemistry', 'Exactly 2 hrs after meal', 'Same Day (2 Hours)', 200.00, 1),
            ('BUN-02',   'Blood Urea / BUN', 'Biochemistry', 'No special preparation', 'Same Day (3 Hours)', 400.00, 1),
            ('FBS-03',   'Fasting Blood Sugar (FBS)', 'Biochemistry', '8 - 10 hours overnight fasting', 'Same Day (2 Hours)', 200.00, 1),
            ('HBA1C-04', 'HbA1c (3-Month Diabetes Average)', 'Biochemistry', 'No fasting required', 'Same Day (5 Hours)', 900.00, 1),
            ('LIP-05',   'Lipid Profile (Total Cholesterol, TG, HDL, LDL)', 'Biochemistry', '10 - 12 hours overnight fasting', 'Same Day (5 Hours)', 600.00, 1),
            ('LFT-06',   'Liver Function Test (LFT: Bilirubin, SGPT, SGOT, ALP)', 'Biochemistry', 'No special preparation', 'Same Day (5 Hours)', 1100.00, 1),
            ('CBC-07',   'Complete Blood Count (CBC) with ESR', 'Pathology', 'No fasting required', 'Same Day (6 Hours)', 400.00, 1),
            ('RBS-08',   'Random Blood Sugar (RBS)', 'Biochemistry', 'No fasting required', 'Same Day (2 Hours)', 200.00, 1),
            ('ECG-09',   '12-Lead ECG', 'Cardiac', 'Rest 5 mins before test', '30 Mins', 350.00, 1),
            ('CXR-10',   'Chest X-Ray (PA View)', 'Imaging', 'Remove metal items', 'Same Day (1 Hour)', 500.00, 1),
            ('USG-11',   'Ultrasonography Whole Abdomen', 'Imaging', 'Full bladder / fasting', 'Same Day (1 Hour)', 1100.00, 1),
            ('DEN-12',   'Dengue NS1 Antigen', 'Serology', 'No fasting required', 'Same Day (2 Hours)', 700.00, 1),
            ('TSH-13',   'TSH (Thyroid Stimulating Hormone)', 'Hormone', 'Morning sample preferred', '24 Hours', 800.00, 1)");
    }
}

if (!function_exists('h')) {
    function h($value) {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

function clean($value) {
    return h($value);
}

function is_logged_in() {
    return !empty($_SESSION['user_id']);
}

function role_label($role) {
    $role = strtolower((string) $role);
    if ($role === 'super_admin') {
        $role = 'admin';
    }
    $names = [
        'admin'         => 'Administrator',
        'receptionist'  => 'Receptionist',
        'doctor'        => 'Doctor',
        'lab_staff'     => 'Lab Staff',
        'billing_staff' => 'Billing Staff',
        'patient'       => 'Patient'
    ];
    return $names[$role] ?? ucfirst($role);
}

function set_flash($type, $message) {
    $_SESSION['flash_type'] = $type;
    $_SESSION['flash_msg'] = $message;
}

function show_flash() {
    if (empty($_SESSION['flash_msg'])) {
        return;
    }

    $type = $_SESSION['flash_type'] ?? 'warning';
    $msg = $_SESSION['flash_msg'];
    unset($_SESSION['flash_type'], $_SESSION['flash_msg']);

    $class = 'alert-warning';
    if ($type === 'success') {
        $class = 'alert-success';
    } elseif ($type === 'error') {
        $class = 'alert-error';
    }

    echo '<div class="alert ' . $class . '">' . h($msg) . '</div>';
}

function require_db() {
    global $conn;
    if (!$conn) {
        die('Database connection failed. Please check db.php settings.');
    }
}

function require_login() {
    require_db();
    if (!is_logged_in()) {
        if (!empty($_SERVER['REQUEST_URI'])) {
            $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'];
        }
        set_flash('error', 'Please log in first.');
        header('Location: login.php');
        exit;
    }
}

function require_roles($allowed_roles) {
    require_login();
    $role = strtolower((string) ($_SESSION['role'] ?? ''));
    if ($role === 'super_admin') {
        $role = 'admin';
        $_SESSION['role'] = 'admin';
    }
    if (!in_array($role, $allowed_roles, true)) {
        set_flash('error', 'You do not have permission to open that page.');
        header('Location: dashboard.php');
        exit;
    }
}
