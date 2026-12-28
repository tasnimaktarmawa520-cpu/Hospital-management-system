<?php
date_default_timezone_set('Asia/Dhaka');
require_once __DIR__ . '/auth.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    die('Database connection failed. Please start MySQL in XAMPP and check db.php.');
}

if (!empty($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}

function hira_ensure_patient_reg_columns(mysqli $conn): void {
    $cols = [];
    $res = @mysqli_query($conn, "SHOW COLUMNS FROM users");
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $cols[] = strtolower((string) ($row['Field'] ?? ''));
        }
        mysqli_free_result($res);
    }
    if (!in_array('phone_verified', $cols, true)) {
        @mysqli_query($conn, "ALTER TABLE users ADD COLUMN phone_verified TINYINT(1) NOT NULL DEFAULT 0");
    }
}

hira_ensure_patient_reg_columns($conn);

function normalize_bd_phone(string $raw): string {
    $digits = preg_replace('/\D+/', '', $raw);
    if (str_starts_with($digits, '880')) {
        $digits = substr($digits, 3);
    }
    return $digits;
}

function is_valid_bd_phone(string $phone): bool {
    return (bool) preg_match('/^\d{7,11}$/', $phone);
}

function send_bd_otp_sms(string $phoneDigits, string $otp): bool {
    $international = '880' . ltrim($phoneDigits, '0');
    error_log("[HIRA OTP DEMO] Phone: +{$international} | OTP: {$otp}");
    return true;
}

function hira_clear_expired_otp_session(): void {
    $otpSession = $_SESSION['reg_otp'] ?? null;
    if (is_array($otpSession) && ((int) ($otpSession['expires_at'] ?? 0) <= time())) {
        unset($_SESSION['reg_otp'], $_SESSION['otp_sent_at']);
    }
}

hira_clear_expired_otp_session();

$errors = [];
$demo_notice = '';

$divisionInput = trim($_POST['division'] ?? ($_SESSION['reg_draft']['division'] ?? ''));
$districtInput = trim($_POST['district'] ?? ($_SESSION['reg_draft']['district'] ?? ''));
$thanaInput    = trim($_POST['thana'] ?? ($_SESSION['reg_draft']['thana'] ?? ''));

$addrParts = array_values(array_filter([$thanaInput, $districtInput, $divisionInput], fn($v) => $v !== ''));
$computedAddr = !empty($addrParts) ? implode(', ', $addrParts) : trim($_POST['address'] ?? ($_SESSION['reg_draft']['address'] ?? ''));

$form = [
    'full_name'   => trim($_POST['full_name'] ?? ($_SESSION['reg_draft']['full_name'] ?? '')),
    'phone'       => trim($_POST['phone'] ?? ($_SESSION['reg_draft']['phone'] ?? '')),
    'email'       => trim($_POST['email'] ?? ($_SESSION['reg_draft']['email'] ?? '')),
    'age'         => trim($_POST['age'] ?? ($_SESSION['reg_draft']['age'] ?? '')),
    'gender'      => $_POST['gender'] ?? ($_SESSION['reg_draft']['gender'] ?? 'Female'),
    'blood_group' => trim($_POST['blood_group'] ?? ($_SESSION['reg_draft']['blood_group'] ?? '')),
    'division'    => $divisionInput,
    'district'    => $districtInput,
    'thana'       => $thanaInput,
    'address'     => $computedAddr,
    'otp_code'    => trim($_POST['otp_code'] ?? ''),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_db();
    $action = $_POST['action'] ?? 'register';
    $phone  = normalize_bd_phone($form['phone']);
    $form['phone'] = $phone;

    $_SESSION['reg_draft'] = $form;

    if ($action === 'send_otp') {
        if (!is_valid_bd_phone($phone)) {
            $errors[] = 'Valid phone number required (7 to 11 digits after +880).';
        } else {
            $lastSent = (int) ($_SESSION['otp_sent_at'] ?? 0);
            if ((time() - $lastSent) < 20) {
                $errors[] = 'Please wait ' . (20 - (time() - $lastSent)) . ' seconds before requesting another OTP.';
            } else {
                $now = time();
                $otp = (string) random_int(100000, 999999);
                $_SESSION['reg_otp'] = [
                    'phone'      => $phone,
                    'hash'       => password_hash($otp, PASSWORD_DEFAULT),
                    'plain_demo' => $otp,
                    'expires_at' => $now + 300,
                    'attempts'   => 0,
                ];
                $_SESSION['otp_sent_at'] = $now;

                send_bd_otp_sms($phone, $otp);
                $demo_notice = "OTP: {$otp}";
            }
        }
    }

    if ($action === 'register') {
        $password         = $_POST['password'] ?? '';
        $confirm_password = $_POST['confirm_password'] ?? '';
        $otp_input        = $form['otp_code'];

        if ($form['full_name'] === '') {
            $errors[] = 'Full Name is required.';
        }
        if (!is_valid_bd_phone($phone)) {
            $errors[] = 'Enter a valid phone number (7 to 11 digits after +880).';
        }
        if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid email address.';
        }
        if (strlen($password) < 6) {
            $errors[] = 'Password must be at least 6 characters.';
        } elseif ($password !== $confirm_password) {
            $errors[] = 'Passwords do not match.';
        }
        if ($form['division'] === '' || $form['district'] === '' || $form['thana'] === '') {
            $errors[] = 'Please select Division, District, and Thana.';
        }
        if (!preg_match('/^\d{6}$/', $otp_input)) {
            $errors[] = 'Enter the 6-digit OTP code.';
        }

        $ageVal = null;
        if ($form['age'] !== '') {
            $ageNum = (int) $form['age'];
            if ($ageNum < 1 || $ageNum > 120) {
                $errors[] = 'Age must be between 1 and 120.';
            } else {
                $ageVal = $ageNum;
            }
        }

        $otpSession = $_SESSION['reg_otp'] ?? null;
        if (empty($errors)) {
            if (!$otpSession || ($otpSession['phone'] ?? '') !== $phone) {
                $errors[] = 'Please click Send OTP first for this phone number.';
            } elseif (time() > (int) $otpSession['expires_at']) {
                unset($_SESSION['reg_otp'], $_SESSION['otp_sent_at']);
                $errors[] = 'OTP expired. Please request a new OTP.';
            } elseif ((int) $otpSession['attempts'] >= 5) {
                unset($_SESSION['reg_otp'], $_SESSION['otp_sent_at']);
                $errors[] = 'Too many wrong OTP attempts. Request a new OTP.';
            } elseif (!password_verify($otp_input, (string) $otpSession['hash'])) {
                $_SESSION['reg_otp']['attempts'] = (int) $otpSession['attempts'] + 1;
                $errors[] = 'Invalid OTP code.';
            }
        }

        $storedPhone = '0' . ltrim($phone, '0');

        if (empty($errors)) {
            $chk = mysqli_prepare($conn, "SELECT id FROM users WHERE phone IN (?, ?) OR LOWER(email) = LOWER(?) LIMIT 1");
            if ($chk) {
                mysqli_stmt_bind_param($chk, "sss", $storedPhone, $phone, $form['email']);
                mysqli_stmt_execute($chk);
                if (mysqli_fetch_assoc(mysqli_stmt_get_result($chk))) {
                    $errors[] = 'An account with this phone number or email already exists.';
                }
                mysqli_stmt_close($chk);
            }
        }

        if (empty($errors)) {
            $hash = password_hash($password, PASSWORD_DEFAULT);

            $uCols = [];
            $uRes = @mysqli_query($conn, "SHOW COLUMNS FROM users");
            if ($uRes) {
                while ($r = mysqli_fetch_assoc($uRes)) {
                    $uCols[] = strtolower((string) ($r['Field'] ?? ''));
                }
                mysqli_free_result($uRes);
            }
            $nameCol = in_array('full_name', $uCols, true) ? 'full_name' : 'name';
            $passCol = in_array('password_hash', $uCols, true) ? 'password_hash' : 'password';
            $hasStatus = in_array('status', $uCols, true);

            $txStarted = (bool) @mysqli_begin_transaction($conn);
            $sqlUsers = $hasStatus
                ? "INSERT INTO users (`{$nameCol}`, phone, email, role, phone_verified, status, `{$passCol}`) VALUES (?, ?, ?, 'patient', 1, 'Active', ?)"
                : "INSERT INTO users (`{$nameCol}`, phone, email, role, phone_verified, `{$passCol}`) VALUES (?, ?, ?, 'patient', 1, ?)";

            $ins = mysqli_prepare($conn, $sqlUsers);
            if ($ins) {
                mysqli_stmt_bind_param($ins, "ssss", $form['full_name'], $storedPhone, $form['email'], $hash);
                if (mysqli_stmt_execute($ins)) {
                    $newUserId = (int) mysqli_insert_id($conn);
                    mysqli_stmt_close($ins);

                    $code = 'PAT-' . date('ymd') . '-' . $newUserId;
                    $pIns = mysqli_prepare(
                        $conn,
                        "INSERT INTO patients (user_id, patient_code, full_name, phone, age, gender, blood_group, address)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
                    );
                    if ($pIns) {
                        mysqli_stmt_bind_param(
                            $pIns,
                            "isssisss",
                            $newUserId,
                            $code,
                            $form['full_name'],
                            $storedPhone,
                            $ageVal,
                            $form['gender'],
                            $form['blood_group'],
                            $form['address']
                        );
                        mysqli_stmt_execute($pIns);
                        mysqli_stmt_close($pIns);
                    }

                    if ($txStarted) @mysqli_commit($conn);
                    unset($_SESSION['reg_otp'], $_SESSION['otp_sent_at'], $_SESSION['reg_draft']);
                    set_flash('success', 'Patient account created and phone verified! Please login.');
                    header('Location: login.php');
                    exit;
                }
                if ($txStarted) @mysqli_rollback($conn);
                $errors[] = 'Registration failed: ' . mysqli_error($conn);
                mysqli_stmt_close($ins);
            } else {
                if ($txStarted) @mysqli_rollback($conn);
                $errors[] = 'Database error: ' . mysqli_error($conn);
            }
        }
    }
}

$displayPhone  = normalize_bd_phone($form['phone']);
$otpSession    = $_SESSION['reg_otp'] ?? null;
$otpExpiresAt  = (int) ($otpSession['expires_at'] ?? 0);
$otpSentAt     = (int) ($_SESSION['otp_sent_at'] ?? 0);
$otpActive     = is_array($otpSession) && !empty($otpSession['plain_demo']) && ($otpExpiresAt > time());
$activeDemoOtp = $otpActive ? (string) $otpSession['plain_demo'] : '';
$activeDemoPh  = $otpActive ? (string) ($otpSession['phone'] ?? '') : '';
$otpRemaining  = ($otpSentAt > 0) ? max(0, 20 - (time() - $otpSentAt)) : 0;
$showOtpBox    = $otpActive && ($otpRemaining > 0 || $demo_notice !== '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Patient Registration - HIRA General Hospital</title>
    <style>
        :root {
            --teal: #0d9488;
            --teal-dark: #0f766e;
            --slate-dark: #0f172a;
            --teal-deep: #134e4a;
            --amber: #f59e0b;
            --border: #cbd5e1;
            --bg: #eef4f6;
        }
        * { box-sizing: border-box; font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; }
        body {
            margin: 0; min-height: 100vh;
            background: radial-gradient(circle at top left, rgba(13, 148, 136, 0.12), transparent 42%),
                        radial-gradient(circle at bottom right, rgba(245, 158, 11, 0.08), transparent 40%), var(--bg);
            color: var(--slate-dark); padding: 32px 16px;
        }
        .auth-card {
            position: relative; overflow: hidden; max-width: 580px; margin: 0 auto;
            background: #ffffff; padding: 30px 28px 28px; border-radius: 18px;
            border: 1px solid #e2e8f0; box-shadow: 0 18px 42px rgba(15, 23, 42, 0.09);
        }
        .auth-card::before {
            content: ""; position: absolute; top: 0; left: 0; right: 0; height: 5px;
            background: linear-gradient(90deg, var(--teal-deep), var(--teal), var(--amber));
        }
        h1 { margin: 4px 0 0; text-align: center; font-size: 29px; font-weight: 800; color: var(--slate-dark); }
        .sub { text-align: center; color: #64748b; margin: 6px 0 22px; font-size: 14px; font-weight: 500; }
        .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 13px; }
        .grid-3 { display: grid; grid-template-columns: repeat(3, 1fr); gap: 11px; }
        .form-group { margin-bottom: 14px; }
        label { display: block; font-size: 13px; font-weight: 700; margin-bottom: 6px; color: #334155; }
        input, select {
            width: 100%; padding: 11px 13px; border: 1.5px solid var(--border); border-radius: 10px;
            font-size: 14px; background: #ffffff; color: var(--slate-dark);
        }
        input:focus, select:focus { outline: none; border-color: var(--teal); box-shadow: 0 0 0 3.5px rgba(13, 148, 136, 0.15); }
        .role-pill {
            display: inline-flex; align-items: center; gap: 6px; background: #ccfbf1; color: var(--teal-dark);
            border: 1px solid #99f6e4; font-weight: 700; font-size: 12.5px; padding: 6px 13px; border-radius: 999px;
        }
        .phone-wrap { display: flex; align-items: stretch; }
        .phone-prefix {
            display: inline-flex; align-items: center; padding: 0 14px;
            background: linear-gradient(135deg, var(--teal-deep), var(--slate-dark)); color: #fff;
            border: 1.5px solid var(--teal-deep); border-right: none; border-radius: 10px 0 0 10px; font-weight: 700;
        }
        .phone-wrap input { border-radius: 0 10px 10px 0; flex: 1; }
        .otp-action-row { margin-top: 9px; }
        .otp-verify-row { display: flex; gap: 8px; align-items: stretch; }
        .otp-verify-row input { flex: 1; }
        .btn-otp-ok {
            padding: 0 16px; border: none; border-radius: 10px;
            background: linear-gradient(135deg, var(--teal) 0%, var(--teal-dark) 100%);
            color: #fff; font-weight: 700; font-size: 13.5px; cursor: pointer; white-space: nowrap;
        }
        .btn-otp-ok.done { background: #dcfce7; color: #166534; border: 1.5px solid #22c55e; }
        .otp-status { margin-top: 6px; font-size: 12.5px; font-weight: 700; display: none; }
        .otp-status.done { display: block; color: #15803d; }
        .otp-status.err { display: block; color: #b91c1c; }
        .btn {
            width: 100%; padding: 12.5px 16px; border: none; border-radius: 10px;
            background: linear-gradient(135deg, var(--teal) 0%, var(--teal-dark) 100%);
            color: #fff; font-weight: 700; font-size: 15px; cursor: pointer;
        }
        .btn-otp {
            width: auto; white-space: nowrap; padding: 9px 18px;
            background: linear-gradient(135deg, var(--teal-deep) 0%, var(--slate-dark) 100%);
            color: #fff; font-size: 13px; border-radius: 10px;
        }
        .btn-otp.sent { background: linear-gradient(135deg, #fbbf24 0%, var(--amber) 100%); color: var(--slate-dark); }
        .otp-input-verified { border-color: var(--teal) !important; background: #f0fdfa !important; }
        .alert-err { background: #fef2f2; color: #991b1b; padding: 11px 14px; border-radius: 10px; margin-bottom: 15px; font-size: 13.5px; border: 1px solid #fecaca; }
        .demo-box { background: #fef3c7; color: #92400e; border: 1px solid var(--amber); padding: 11px 14px; border-radius: 10px; margin-bottom: 15px; font-size: 13px; font-weight: 600; }
        .footer-link { text-align: center; margin-top: 18px; font-size: 14px; color: #475569; }
        .footer-link a { color: var(--teal-dark); font-weight: 700; text-decoration: none; }
        @media (max-width: 640px) { .auth-card { padding: 24px 18px; } .grid-2, .grid-3 { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<div class="auth-card">
    <h1>Patient Registration</h1>
    <div class="sub">HIRA General Hospital — Patient Portal Account</div>

    <?php show_flash(); ?>

    <?php if ($showOtpBox): ?>
        <div class="demo-box" id="otpBox">
            <?= ($demo_notice !== '') ? h($demo_notice) : 'OTP: <strong>' . h($activeDemoOtp) . '</strong>' ?>
            (+880<?= h($activeDemoPh) ?>)
        </div>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
        <div class="alert-err" id="errorBox">
            <?php foreach ($errors as $e): ?><div>• <?= h($e) ?></div><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <form method="POST" id="regForm" autocomplete="off">
        <div class="form-group">
            <label>Account Type</label>
            <span class="role-pill">Patient Only</span>
        </div>

        <div class="form-group">
            <label>Full Name *</label>
            <input type="text" name="full_name" value="<?= h($form['full_name']) ?>" placeholder="Enter full name" required>
        </div>

        <div class="form-group">
            <label>1. Phone Number (BD) *</label>
            <div class="phone-wrap">
                <span class="phone-prefix">+880</span>
                <input type="tel" name="phone" id="phoneInput" value="<?= h($displayPhone) ?>" placeholder="7 to 11 digits" minlength="7" maxlength="11" pattern="[0-9]{7,11}" required>
            </div>
            <div class="otp-action-row">
                <button type="submit" name="action" value="send_otp" formnovalidate id="otpBtn" class="btn btn-otp <?= $otpActive ? 'sent' : '' ?>" <?= ($otpRemaining > 0) ? 'disabled' : '' ?>>
                    <?= ($otpRemaining > 0) ? ('Resend OTP (' . (int) $otpRemaining . 's)') : ($otpActive ? 'Resend OTP' : 'Send OTP') ?>
                </button>
            </div>
        </div>

        <div class="form-group">
            <label>2. Phone OTP Verification *</label>
            <div class="otp-verify-row">
                <input type="text" name="otp_code" id="otpInput" class="<?= $otpActive ? 'otp-input-verified' : '' ?>" value="<?= h($form['otp_code']) ?>" placeholder="6-digit OTP" maxlength="6" pattern="[0-9]{6}">
                <button type="button" id="otpOkBtn" class="btn-otp-ok">OK</button>
            </div>
            <div id="otpStatus" class="otp-status"></div>
        </div>

        <div class="form-group">
            <label>Email Address *</label>
            <input type="email" name="email" autocomplete="email" value="<?= h($form['email']) ?>" placeholder="example@gmail.com" required>
        </div>

        <div class="grid-2">
            <div class="form-group">
                <label>Age</label>
                <input type="number" name="age" id="ageInput" value="<?= h($form['age']) ?>" placeholder="Enter age (1-120)" min="1" max="120" inputmode="numeric">
            </div>
            <div class="form-group">
                <label>Gender</label>
                <select name="gender">
                    <option value="Female" <?= $form['gender'] === 'Female' ? 'selected' : '' ?>>Female</option>
                    <option value="Male" <?= $form['gender'] === 'Male' ? 'selected' : '' ?>>Male</option>
                    <option value="Other" <?= $form['gender'] === 'Other' ? 'selected' : '' ?>>Other</option>
                </select>
            </div>
        </div>

        <div class="form-group">
            <label>Blood Group</label>
            <select name="blood_group">
                <option value="" <?= $form['blood_group'] === '' ? 'selected' : '' ?>>Select Blood Group</option>
                <?php foreach (['A+', 'A-', 'B+', 'B-', 'O+', 'O-', 'AB+', 'AB-'] as $bg): ?>
                    <option value="<?= h($bg) ?>" <?= $form['blood_group'] === $bg ? 'selected' : '' ?>><?= h($bg) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="grid-3">
            <div class="form-group">
                <label>Division (বিভাগ) *</label>
                <select name="division" id="divisionSelect" required><option value="">Select Division</option></select>
            </div>
            <div class="form-group">
                <label>District (জেলা) *</label>
                <select name="district" id="districtSelect" required><option value="">Select District</option></select>
            </div>
            <div class="form-group">
                <label>Thana / Upazila *</label>
                <select name="thana" id="thanaSelect" required><option value="">Select Thana</option></select>
            </div>
        </div>

        <div class="grid-2">
            <div class="form-group">
                <label>Password *</label>
                <input type="password" name="password" autocomplete="new-password" placeholder="At least 6 characters" required minlength="6">
            </div>
            <div class="form-group">
                <label>Confirm Password *</label>
                <input type="password" name="confirm_password" autocomplete="new-password" placeholder="Re-enter password" required minlength="6">
            </div>
        </div>

        <button type="submit" name="action" value="register" class="btn">Register Patient Account</button>
    </form>

    <div class="footer-link">Already have an account? <a href="login.php">Login here</a></div>
</div>

<script>
(function () {
    const otpInput = document.getElementById('otpInput');
    const otpOkBtn = document.getElementById('otpOkBtn');
    const otpStatus = document.getElementById('otpStatus');
    const otpBox = document.getElementById('otpBox');
    const errorBox = document.getElementById('errorBox');
    const otpBtn = document.getElementById('otpBtn');
    const expectedOtp = <?= json_encode($activeDemoOtp) ?>;
    let left = <?= (int) $otpRemaining ?>;

    function setOtpDone() {
        if (otpOkBtn) { otpOkBtn.textContent = '✓ Done'; otpOkBtn.classList.add('done'); }
        if (otpInput) otpInput.classList.add('otp-input-verified');
        if (otpStatus) { otpStatus.textContent = '✓ OTP verified — Done'; otpStatus.className = 'otp-status done'; }
    }
    function setOtpError(msg) {
        if (otpOkBtn) { otpOkBtn.textContent = 'OK'; otpOkBtn.classList.remove('done'); }
        if (otpStatus) { otpStatus.textContent = msg; otpStatus.className = 'otp-status err'; }
    }
    if (otpOkBtn && otpInput) {
        otpOkBtn.addEventListener('click', () => {
            const val = otpInput.value.trim();
            if (!/^\d{6}$/.test(val)) return setOtpError('6-digit OTP লিখুন');
            if (!expectedOtp) return setOtpError('আগে Send OTP চাপুন');
            if (val === expectedOtp) setOtpDone(); else setOtpError('OTP মেলেনি');
        });
    }
    function clearOtpUi() {
        if (otpBox) otpBox.remove();
        if (errorBox) errorBox.remove();
        if (otpBtn) { otpBtn.disabled = false; otpBtn.classList.remove('sent'); otpBtn.textContent = 'Send OTP'; }
    }
    if (left > 0) {
        const timer = setInterval(() => {
            left -= 1;
            if (left <= 0) { clearInterval(timer); clearOtpUi(); }
            else if (otpBtn) otpBtn.textContent = `Resend OTP (${left}s)`;
        }, 1000);
    } else {
        clearOtpUi();
    }
})();

const bdData = {
    "Dhaka": { "Dhaka": ["Mirpur", "Uttara", "Dhanmondi", "Mohammadpur", "Gulshan", "Banani", "Savar", "Ashulia"], "Gazipur": ["Gazipur Sadar", "Kaliakair", "Sreepur"], "Narayanganj": ["Narayanganj Sadar", "Rupganj", "Sonargaon"] },
    "Rajshahi": { "Rajshahi": ["Boalia", "Rajpara", "Motihar", "Shah Makhdum", "Paba", "Godagari"], "Bogura": ["Bogura Sadar", "Sherpur", "Shibganj"], "Naogaon": ["Naogaon Sadar", "Atrai", "Mohadevpur"], "Natore": ["Natore Sadar", "Singra"], "Pabna": ["Pabna Sadar", "Ishwardi"], "Sirajganj": ["Sirajganj Sadar", "Shahjadpur", "Ullapara"] },
    "Chattogram": { "Chattogram": ["Kotwali", "Panchlaish", "Halishahar", "Agrabad", "Sitakunda"], "Cox's Bazar": ["Cox's Bazar Sadar", "Teknaf", "Ukhiya"], "Cumilla": ["Cumilla Sadar", "Daudkandi", "Laksam"] },
    "Khulna": { "Khulna": ["Khulna Sadar", "Sonadanga", "Daulatpur"], "Jashore": ["Jashore Sadar", "Benapole"], "Kushtia": ["Kushtia Sadar"] },
    "Sylhet": { "Sylhet": ["Sylhet Sadar", "Beanibazar", "Golapganj"], "Moulvibazar": ["Moulvibazar Sadar", "Sreemangal"] },
    "Rangpur": { "Rangpur": ["Rangpur Sadar", "Mithapukur"], "Dinajpur": ["Dinajpur Sadar", "Birampur"] },
    "Barishal": { "Barishal": ["Barishal Sadar", "Bakerganj"], "Bhola": ["Bhola Sadar"] },
    "Mymensingh": { "Mymensingh": ["Mymensingh Sadar", "Trishal"], "Jamalpur": ["Jamalpur Sadar"] }
};
const divisionSelect = document.getElementById('divisionSelect');
const districtSelect = document.getElementById('districtSelect');
const thanaSelect = document.getElementById('thanaSelect');
const savedDivision = <?= json_encode($form['division']) ?>;
const savedDistrict = <?= json_encode($form['district']) ?>;
const savedThana = <?= json_encode($form['thana']) ?>;
Object.keys(bdData).forEach(div => {
    const opt = document.createElement('option');
    opt.value = div; opt.textContent = div;
    if (div === savedDivision) opt.selected = true;
    divisionSelect.appendChild(opt);
});
function loadDistricts(div, preDist = '', preThana = '') {
    districtSelect.innerHTML = '<option value="">Select District</option>';
    thanaSelect.innerHTML = '<option value="">Select Thana</option>';
    Object.keys(bdData[div] || {}).forEach(dist => {
        const opt = document.createElement('option');
        opt.value = dist; opt.textContent = dist;
        if (dist === preDist) opt.selected = true;
        districtSelect.appendChild(opt);
    });
    if (preDist && bdData[div]?.[preDist]) loadThanas(div, preDist, preThana);
}
function loadThanas(div, dist, preThana = '') {
    thanaSelect.innerHTML = '<option value="">Select Thana</option>';
    (bdData[div]?.[dist] || []).forEach(thana => {
        const opt = document.createElement('option');
        opt.value = thana; opt.textContent = thana;
        if (thana === preThana) opt.selected = true;
        thanaSelect.appendChild(opt);
    });
}
divisionSelect.addEventListener('change', () => loadDistricts(divisionSelect.value));
districtSelect.addEventListener('change', () => loadThanas(divisionSelect.value, districtSelect.value));
if (savedDivision) loadDistricts(savedDivision, savedDistrict, savedThana);
</script>
</body>
</html>
