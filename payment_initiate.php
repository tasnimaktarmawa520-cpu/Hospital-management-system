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
if (file_exists(__DIR__ . '/ai_config.php')) {
    require_once __DIR__ . '/ai_config.php';
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    die('Database connection failed.');
}

if (empty($_SESSION['user_id'])) {
    if (!headers_sent()) {
        header('Location: login.php');
        exit;
    }
    exit('Please login first.');
}

if (!function_exists('h')) {
    function h($v): string {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}

$labTestsHref = file_exists(__DIR__ . '/lab_tests.php') ? 'lab_tests.php' : 'Lab_tests.php';

@mysqli_query($conn, "CREATE TABLE IF NOT EXISTS lab_orders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    merchant_ref VARCHAR(40) NOT NULL UNIQUE,
    user_id INT NOT NULL,
    tests_summary TEXT NOT NULL,
    total_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    payment_method VARCHAR(20) NOT NULL DEFAULT 'CASH',
    trx_id VARCHAR(60) DEFAULT NULL,
    payment_status VARCHAR(30) NOT NULL DEFAULT 'Cash Due',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

@mysqli_query($conn, "CREATE TABLE IF NOT EXISTS lab_payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    merchant_ref VARCHAR(40) NOT NULL,
    user_id INT NOT NULL,
    gateway VARCHAR(20) NOT NULL,
    amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    currency VARCHAR(10) NOT NULL DEFAULT 'BDT',
    val_id VARCHAR(80) DEFAULT NULL,
    trx_id VARCHAR(80) DEFAULT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'initiated',
    raw_payload TEXT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ref (merchant_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$userId = (int) ($_SESSION['user_id'] ?? 0);
$role   = strtolower(trim((string) ($_SESSION['role'] ?? 'patient')));
if ($userId <= 0 || in_array($role, ['', 'guest', 'viewer'], true)) {
    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Please login with a patient/staff/admin account to order.'];
    header('Location: ' . $labTestsHref);
    exit;
}

$catalog = [
    1  => ['code' => 'CBC-01',  'name' => 'Complete Blood Count (CBC)', 'price' => 500.00],
    2  => ['code' => 'ESR-02',  'name' => 'ESR (Erythrocyte Sedimentation Rate)', 'price' => 200.00],
    3  => ['code' => 'PLT-03',  'name' => 'Platelet Count', 'price' => 300.00],
    4  => ['code' => 'BTCT-04', 'name' => 'BT / CT (Bleeding & Clotting Time)', 'price' => 250.00],
    5  => ['code' => 'BGR-05',  'name' => 'Blood Grouping & Rh Typing', 'price' => 200.00],
    6  => ['code' => 'FBS-06',  'name' => 'Fasting Blood Sugar (FBS / FPG)', 'price' => 250.00],
    7  => ['code' => '2HABF-07','name' => '2 Hours After Breakfast (2HABF)', 'price' => 250.00],
    8  => ['code' => 'RBS-08',  'name' => 'Random Blood Sugar (RBS)', 'price' => 200.00],
    9  => ['code' => 'HBA1C-09','name' => 'HbA1c (Glycated Hemoglobin)', 'price' => 1100.00],
    10 => ['code' => 'LIP-10',  'name' => 'Lipid Profile (Fasting)', 'price' => 1200.00],
    11 => ['code' => 'LFT-11',  'name' => 'Liver Function Test (LFT)', 'price' => 1400.00],
    12 => ['code' => 'CRE-12',  'name' => 'Serum Creatinine', 'price' => 400.00],
    13 => ['code' => 'URE-13',  'name' => 'Blood Urea', 'price' => 350.00],
    14 => ['code' => 'URIC-14', 'name' => 'Serum Uric Acid', 'price' => 400.00],
    15 => ['code' => 'ELE-15',  'name' => 'Serum Electrolytes (Na+, K+, Cl-)', 'price' => 1100.00],
    16 => ['code' => 'CAL-16',  'name' => 'Serum Calcium', 'price' => 500.00],
    17 => ['code' => 'TSH-17',  'name' => 'TSH (Thyroid Stimulating Hormone)', 'price' => 900.00],
    18 => ['code' => 'FT4-18',  'name' => 'Free T4 (FT4)', 'price' => 1100.00],
    19 => ['code' => 'FT3-19',  'name' => 'Free T3 (FT3)', 'price' => 1100.00],
    20 => ['code' => 'BHG-20',  'name' => 'Beta hCG (Quantitative)', 'price' => 1200.00],
    21 => ['code' => 'DNG-21',  'name' => 'Dengue NS1 Antigen', 'price' => 800.00],
    22 => ['code' => 'DNGAB-22','name' => 'Dengue IgG & IgM', 'price' => 1000.00],
    23 => ['code' => 'WID-23',  'name' => 'Widal Test (Typhoid)', 'price' => 400.00],
    24 => ['code' => 'HBS-24',  'name' => 'HBsAg (Screening)', 'price' => 500.00],
    25 => ['code' => 'HCV-25',  'name' => 'Anti-HCV', 'price' => 700.00],
    26 => ['code' => 'CRP-26',  'name' => 'CRP (Quantitative)', 'price' => 700.00],
    27 => ['code' => 'ASO-27',  'name' => 'ASO Titre', 'price' => 600.00],
    28 => ['code' => 'RA-28',   'name' => 'RA Factor', 'price' => 600.00],
    29 => ['code' => 'URI-29',  'name' => 'Urine R/M/E', 'price' => 300.00],
    30 => ['code' => 'STO-30',  'name' => 'Stool R/M/E', 'price' => 300.00],
    31 => ['code' => 'ECG-31',  'name' => 'ECG (12 Lead)', 'price' => 350.00],
    32 => ['code' => 'TRP-32',  'name' => 'Troponin-I', 'price' => 1500.00],
    33 => ['code' => 'CXR-33',  'name' => 'Chest X-Ray (PA View)', 'price' => 600.00],
    34 => ['code' => 'USG-34',  'name' => 'Ultrasonography of Whole Abdomen', 'price' => 1500.00],
    35 => ['code' => 'CTB-35',  'name' => 'CT Scan of Brain (Plain)', 'price' => 4500.00],
    36 => ['code' => 'MRI-36',  'name' => 'MRI of Lumbosacral Spine', 'price' => 8500.00],
    37 => ['code' => 'VITD-37', 'name' => 'Vitamin D (25-OH)', 'price' => 2200.00],
    38 => ['code' => 'B12-38',  'name' => 'Vitamin B12', 'price' => 1800.00],
    39 => ['code' => 'PSA-39',  'name' => 'PSA (Total)', 'price' => 1600.00],
    40 => ['code' => 'FER-40',  'name' => 'Serum Ferritin', 'price' => 1300.00],
];

$cardTypes = [
    'VISA'        => 'Visa Card',
    'MASTERCARD'  => 'Mastercard',
    'AMEX'        => 'American Express (Amex)',
    'NEXUSPAY'    => 'NexusPay Card',
    'ROCKET_CARD' => 'DBBL Rocket Card',
];

$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['step'] ?? '') === 'confirm_otp_pin') {
    $ref       = trim((string) ($_POST['merchant_ref'] ?? ''));
    $gateway   = strtolower(trim((string) ($_POST['gateway'] ?? 'bkash')));
    $cardBrand = strtoupper(trim((string) ($_POST['card_type'] ?? 'VISA')));
    if (!isset($cardTypes[$cardBrand])) $cardBrand = 'VISA';

    $phone     = preg_replace('/\D+/', '', (string) ($_POST['phone'] ?? ''));
    $otpInput  = preg_replace('/\D+/', '', (string) ($_POST['otp_code'] ?? ''));
    $pinInput  = preg_replace('/\D+/', '', (string) ($_POST['pin_code'] ?? ''));
    $expected  = (string) ($_SESSION['hira_pay_otp'][$ref] ?? '');

    $q = mysqli_prepare($conn, "SELECT merchant_ref, tests_summary, total_amount, payment_method FROM lab_orders WHERE merchant_ref = ? LIMIT 1");
    mysqli_stmt_bind_param($q, "s", $ref);
    mysqli_stmt_execute($q);
    $ord = mysqli_fetch_assoc(mysqli_stmt_get_result($q));
    mysqli_stmt_close($q);
    if (!$ord) {
        header('Location: ' . $labTestsHref);
        exit;
    }
    $merchantRef = $ord['merchant_ref'];
    $summary     = $ord['tests_summary'];
    $total       = (float) $ord['total_amount'];
    $payAmount   = (float) ($_POST['pay_amount'] ?? $total);

    $phoneOk = ($gateway === 'card')
        ? (strlen($phone) >= 4 && strlen($phone) <= 19)
        : (bool) preg_match('/^01[3-9]\d{8}$/', $phone);

    if (!$phoneOk) {
        $errorMsg = ($gateway === 'card')
            ? 'সঠিক কার্ড নম্বর (অথবা শেষ ৪ ডিজিট) দিন।'
            : 'সঠিক ১১ সংখ্যার মোবাইল নম্বর দিন (যেমন 017XXXXXXXX)।';
    } elseif ($expected === '' || $otpInput !== $expected) {
        $errorMsg = 'ভেরিফিকেশন কোড (OTP) মেলেনি। নম্বর দিয়ে Send Code চাপুন।';
    } elseif (strlen($pinInput) < 4 || strlen($pinInput) > 5) {
        $errorMsg = 'সঠিক PIN (৪ বা ৫ ডিজিট) দিন।';
    } elseif ($payAmount <= 0 || $payAmount > $total) {
        $errorMsg = 'পেমেন্টের পরিমাণ ১ থেকে ' . number_format($total, 2) . ' BDT-এর মধ্যে হতে হবে।';
    } else {
        unset($_SESSION['hira_pay_otp'][$ref]);
        $payAmount = round($payAmount, 2);
        $dueAmount = round(max(0, $total - $payAmount), 2);
        $isFullPay = (abs($total - $payAmount) < 0.01) || ($dueAmount <= 0.01);
        if ($isFullPay) {
            $payAmount = $total;
            $dueAmount = 0.00;
        }
        $newStatus = $isFullPay ? 'Paid' : 'Partial Due';
        $payStatus = $isFullPay ? 'paid' : 'partial_paid';

        $prefix  = ($gateway === 'card') ? substr($cardBrand, 0, 3) : strtoupper(substr($gateway, 0, 3));
        $trxId   = $prefix . date('ymd') . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $paidAt  = date('Y-m-d h:i:s A');
        $masked  = ($gateway === 'card')
            ? ('•••• ' . substr($phone, -4))
            : (substr($phone, 0, 3) . '*****' . substr($phone, -3));

        $payload = json_encode([
            'mode'         => 'otp_pin_checkout',
            'gateway'      => $gateway,
            'card_type'    => ($gateway === 'card') ? $cardBrand : null,
            'phone'        => $masked,
            'otp_ok'       => true,
            'trx_id'       => $trxId,
            'paid_at'      => $paidAt,
            'total_amount' => $total,
            'paid_amount'  => $payAmount,
            'due_amount'   => $dueAmount,
        ]);

        $lastPayId = 0;
        $pSel = @mysqli_prepare($conn, "SELECT id FROM lab_payments WHERE merchant_ref = ? ORDER BY id DESC LIMIT 1");
        if ($pSel) {
            mysqli_stmt_bind_param($pSel, "s", $ref);
            mysqli_stmt_execute($pSel);
            $pRes = mysqli_stmt_get_result($pSel);
            if ($pRes && ($pr = mysqli_fetch_assoc($pRes))) {
                $lastPayId = (int) ($pr['id'] ?? 0);
            }
            mysqli_stmt_close($pSel);
        }

        if ($lastPayId > 0) {
            $uPay = mysqli_prepare($conn, "UPDATE lab_payments SET amount = ?, status = ?, trx_id = ?, raw_payload = ? WHERE id = ?");
            if ($uPay) {
                mysqli_stmt_bind_param($uPay, "dsssi", $payAmount, $payStatus, $trxId, $payload, $lastPayId);
                mysqli_stmt_execute($uPay);
                mysqli_stmt_close($uPay);
            }
        } else {
            $uPay = mysqli_prepare($conn, "UPDATE lab_payments SET amount = ?, status = ?, trx_id = ?, raw_payload = ? WHERE merchant_ref = ?");
            if ($uPay) {
                mysqli_stmt_bind_param($uPay, "dssss", $payAmount, $payStatus, $trxId, $payload, $ref);
                mysqli_stmt_execute($uPay);
                mysqli_stmt_close($uPay);
            }
        }

        $gwLabel = ($gateway === 'card')
            ? ($cardBrand . ' (' . substr($phone, -4) . ')')
            : (strtoupper($gateway) . ' (' . substr($phone, -4) . ')');

        $uOrd = mysqli_prepare($conn, "UPDATE lab_orders SET payment_status = ?, payment_method = ?, trx_id = ? WHERE merchant_ref = ?");
        if ($uOrd) {
            mysqli_stmt_bind_param($uOrd, "ssss", $newStatus, $gwLabel, $trxId, $ref);
            mysqli_stmt_execute($uOrd);
            mysqli_stmt_close($uOrd);
        }

        header('Location: payment_receipt.php?ref=' . urlencode($ref));
        exit;
    }
} else {
    $selectedIds = isset($_POST['test_ids']) && is_array($_POST['test_ids']) ? array_map('intval', $_POST['test_ids']) : [];
    $gateway     = strtolower(trim((string) ($_POST['payment_method'] ?? 'bkash')));
    if (!in_array($gateway, ['bkash', 'nagad', 'card', 'cash', 'hand_cash'], true)) $gateway = 'bkash';

    $chosen = [];
    $total  = 0.0;
    foreach ($selectedIds as $tid) {
        if (isset($catalog[$tid])) {
            $chosen[] = $catalog[$tid]['code'] . ' - ' . $catalog[$tid]['name'];
            $total   += (float) $catalog[$tid]['price'];
        }
    }
    if (empty($chosen) || $total <= 0) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Please select at least one lab test.'];
        header('Location: ' . $labTestsHref);
        exit;
    }

    $merchantRef = 'HIRA-' . date('YmdHis') . '-' . random_int(100, 999);
    $summary     = implode(', ', $chosen);
    $isCash      = in_array($gateway, ['cash', 'hand_cash'], true);
    $gwSave      = $isCash ? 'cash' : $gateway;
    $gwUpper     = $isCash ? 'CASH' : strtoupper($gateway);
    $orderStatus = $isCash ? 'Cash Due' : 'Pending Payment';
    $payAmount   = $total;

    $oStmt = mysqli_prepare($conn, "INSERT INTO lab_orders (merchant_ref, user_id, tests_summary, total_amount, payment_method, payment_status) VALUES (?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($oStmt, "sisdss", $merchantRef, $userId, $summary, $total, $gwUpper, $orderStatus);
    mysqli_stmt_execute($oStmt);
    mysqli_stmt_close($oStmt);

    $pStmt = mysqli_prepare($conn, "INSERT INTO lab_payments (merchant_ref, user_id, gateway, amount, currency, status) VALUES (?, ?, ?, ?, 'BDT', 'initiated')");
    mysqli_stmt_bind_param($pStmt, "sisd", $merchantRef, $userId, $gwSave, $total);
    mysqli_stmt_execute($pStmt);
    mysqli_stmt_close($pStmt);

    if ($isCash) {
        header('Location: payment_receipt.php?ref=' . urlencode($merchantRef));
        exit;
    }
}

if (empty($_SESSION['hira_pay_otp'][$merchantRef])) {
    $_SESSION['hira_pay_otp'][$merchantRef] = (string) random_int(100000, 999999);
}
$demoOtp   = (string) $_SESSION['hira_pay_otp'][$merchantRef];
$activeGw  = in_array($gateway ?? 'bkash', ['bkash', 'nagad', 'card'], true) ? $gateway : 'bkash';
$curPayAmt = isset($payAmount) ? (float) $payAmount : (float) $total;
$curDueAmt = round(max(0, (float) $total - $curPayAmt), 2);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OTP & PIN Checkout - HIRA General Hospital</title>
    <style>
        body { margin:0; font-family:"Segoe UI",sans-serif; background:#eef4f6; color:#0f172a; padding:24px 14px; }
        .wrap { max-width:860px; margin:0 auto; display:grid; grid-template-columns:1.25fr .85fr; gap:18px; }
        .card { background:#fff; border:1px solid #e2e8f0; border-radius:18px; padding:22px; box-shadow:0 12px 30px rgba(15,23,42,.06); }
        .gw-tabs { display:grid; grid-template-columns:repeat(3,1fr); gap:10px; margin:14px 0 18px; }
        .gw-tab { border:2px solid #cbd5e1; border-radius:12px; padding:11px; text-align:center; font-weight:800; cursor:pointer; background:#fff; }
        .gw-tab.active[data-gw="bkash"] { border-color:#e2136e; background:#fdf2f8; color:#be185d; }
        .gw-tab.active[data-gw="nagad"] { border-color:#f26522; background:#fff7ed; color:#c2410c; }
        .gw-tab.active[data-gw="card"]  { border-color:#0d9488; background:#f0fdfa; color:#0f766e; }
        label { display:block; font-size:13px; font-weight:700; margin:12px 0 5px; color:#334155; }
        input, select { width:100%; padding:11px 12px; border:1.5px solid #cbd5e1; border-radius:10px; font-size:14px; box-sizing:border-box; background:#fff; }
        .card-box { display:none; margin-top:8px; }
        .phone-row { display:flex; gap:8px; }
        .btn-otp { background:#0f172a; color:#fff; border:none; padding:0 14px; border-radius:10px; font-weight:700; cursor:pointer; white-space:nowrap; }
        .otp-hint { margin-top:6px; font-size:12.5px; background:#f0fdfa; border:1px solid #99f6e4; color:#0f766e; padding:8px 10px; border-radius:8px; display:none; }
        .err { background:#fef2f2; color:#991b1b; border:1px solid #fca5a5; padding:10px 12px; border-radius:10px; margin-bottom:12px; font-weight:700; font-size:13.5px; }
        .btn { width:100%; margin-top:16px; background:linear-gradient(135deg,#0d9488,#0f766e); color:#fff; border:none; padding:13px; border-radius:12px; font-weight:800; font-size:15px; cursor:pointer; }
        .row { display:flex; justify-content:space-between; padding:8px 0; border-bottom:1px dashed #e2e8f0; font-size:14px; }
        .tot { display:flex; justify-content:space-between; padding-top:14px; font-size:20px; font-weight:800; color:#0f766e; }
        .due-note { font-size:12.5px; color:#92400e; background:#fef3c7; border:1px solid #fcd34d; padding:8px 10px; border-radius:8px; margin-top:10px; font-weight:600; }
        @media (max-width:760px) { .wrap { grid-template-columns:1fr; } }
    </style>
</head>
<body>
<div class="wrap">
    <form method="POST" class="card">
        <div style="font-size:12px;font-weight:800;color:#0d9488;">BDTICKETS-STYLE WALLET VERIFICATION</div>
        <h2 style="margin:4px 0 0;">Verify Phone, OTP & PIN</h2>

        <?php if ($errorMsg !== ''): ?><div class="err"><?= h($errorMsg) ?></div><?php endif; ?>

        <input type="hidden" name="step" value="confirm_otp_pin">
        <input type="hidden" name="merchant_ref" value="<?= h($merchantRef) ?>">
        <input type="hidden" name="gateway" id="gwInput" value="<?= h($activeGw) ?>">

        <div class="gw-tabs" id="gwTabs">
            <div class="gw-tab <?= $activeGw==='bkash'?'active':'' ?>" data-gw="bkash">bKash</div>
            <div class="gw-tab <?= $activeGw==='nagad'?'active':'' ?>" data-gw="nagad">Nagad</div>
            <div class="gw-tab <?= $activeGw==='card'?'active':'' ?>" data-gw="card">Card</div>
        </div>

        <div class="card-box" id="cardTypeBox">
            <label for="cardTypeSelect">Select Card Network</label>
            <select name="card_type" id="cardTypeSelect">
                <?php foreach ($cardTypes as $code => $label): ?>
                    <option value="<?= h($code) ?>" <?= ($cardBrand ?? 'VISA') === $code ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <label id="phoneLabel">1. Mobile / Account Number (01XXXXXXXXX)</label>
        <div class="phone-row">
            <input type="text" name="phone" id="phoneInput" maxlength="19" placeholder="017XXXXXXXX" required>
            <button type="button" class="btn-otp" id="sendOtpBtn">Send Code</button>
        </div>
        <div class="otp-hint" id="otpHint">
            Verification code sent (Sandbox): <strong id="otpCodeShow"><?= h($demoOtp) ?></strong>
        </div>

        <label>2. Verification Code (6-digit OTP)</label>
        <input type="text" name="otp_code" id="otpInput" maxlength="6" placeholder="Enter 6-digit OTP" required>

        <label id="pinLabel">3. bKash / Nagad PIN (4-5 digits)</label>
        <input type="password" name="pin_code" maxlength="5" placeholder="••••" required>

        <label for="payAmountInput">4. Payment Amount (BDT — Full or Partial)</label>
        <input type="number" name="pay_amount" id="payAmountInput" step="0.01" min="1" max="<?= h((string)$total) ?>" value="<?= h(number_format($curPayAmt, 2, '.', '')) ?>" required>

        <button type="submit" class="btn" id="submitPayBtn">Confirm & Pay <?= number_format($curPayAmt, 2) ?> BDT</button>
    </form>

    <div class="card">
        <h3 style="margin:0 0 12px;">Order Summary</h3>
        <div class="row"><span>Hospital</span><strong>HIRA General Hospital</strong></div>
        <div class="row"><span>Invoice Ref</span><strong><?= h($merchantRef) ?></strong></div>
        <div class="row"><span>Tests</span><span><?= h($summary) ?></span></div>
        <div class="row"><span>Total Bill</span><strong><?= number_format($total, 2) ?> BDT</strong></div>
        <div class="row"><span>Paying Now</span><strong id="summaryPaying"><?= number_format($curPayAmt, 2) ?> BDT</strong></div>
        <div class="tot"><span>Remaining Due</span><span id="summaryDue"><?= number_format($curDueAmt, 2) ?> BDT</span></div>
        <div class="due-note" id="dueStatusNote">
            <?= $curDueAmt <= 0.009 ? 'Full payment selected — Status will be Paid.' : 'Partial payment selected — Status will be Partial Due.' ?>
        </div>
    </div>
</div>

<script>
const totalBill = <?= json_encode((float) $total) ?>;
const tabs = document.querySelectorAll('.gw-tab');
const gwInput = document.getElementById('gwInput');
const cardTypeBox = document.getElementById('cardTypeBox');
const phoneLabel = document.getElementById('phoneLabel');
const pinLabel = document.getElementById('pinLabel');
const sendOtpBtn = document.getElementById('sendOtpBtn');
const phoneInput = document.getElementById('phoneInput');
const otpHint = document.getElementById('otpHint');
const otpInput = document.getElementById('otpInput');
const otpCodeShow = document.getElementById('otpCodeShow');
const payAmountInput = document.getElementById('payAmountInput');
const submitPayBtn = document.getElementById('submitPayBtn');
const summaryPaying = document.getElementById('summaryPaying');
const summaryDue = document.getElementById('summaryDue');
const dueStatusNote = document.getElementById('dueStatusNote');

function syncGatewayUI(gw) {
    gwInput.value = gw;
    if (gw === 'card') {
        cardTypeBox.style.display = 'block';
        phoneLabel.textContent = '1. Card Number (or Last 4 digits)';
        phoneInput.placeholder = '4242 •••• •••• 4242';
        pinLabel.textContent = '3. Card Security PIN (4 digits)';
    } else {
        cardTypeBox.style.display = 'none';
        phoneLabel.textContent = '1. Mobile / Account Number (01XXXXXXXXX)';
        phoneInput.placeholder = '017XXXXXXXX';
        pinLabel.textContent = '3. ' + gw.toUpperCase() + ' PIN (4-5 digits)';
    }
}

function syncAmountUI() {
    let val = parseFloat(payAmountInput.value || '0');
    if (isNaN(val) || val < 0) val = 0;
    if (val > totalBill) val = totalBill;
    const due = Math.max(0, totalBill - val);
    summaryPaying.textContent = val.toFixed(2) + ' BDT';
    summaryDue.textContent = due.toFixed(2) + ' BDT';
    submitPayBtn.textContent = 'Confirm & Pay ' + val.toFixed(2) + ' BDT';
    dueStatusNote.textContent = due <= 0.009
        ? 'Full payment selected — Status will be Paid.'
        : 'Partial payment selected — Status will be Partial Due.';
}

tabs.forEach(t => {
    t.addEventListener('click', () => {
        tabs.forEach(x => x.classList.remove('active'));
        t.classList.add('active');
        syncGatewayUI(t.dataset.gw);
    });
});

payAmountInput.addEventListener('input', syncAmountUI);
syncGatewayUI(gwInput.value || 'bkash');
syncAmountUI();

sendOtpBtn.addEventListener('click', () => {
    const gw = gwInput.value;
    const p = phoneInput.value.replace(/\D+/g, '');
    if (gw === 'card') {
        if (p.length < 4) {
            alert('সঠিক কার্ড নম্বর (অথবা শেষ ৪ ডিজিট) দিন।');
            phoneInput.focus();
            return;
        }
    } else if (!/^01[3-9]\d{8}$/.test(p)) {
        alert('সঠিক ১১ সংখ্যার মোবাইল নম্বর দিন (যেমন 017XXXXXXXX)।');
        phoneInput.focus();
        return;
    }
    otpHint.style.display = 'block';
    otpInput.value = otpCodeShow.textContent.trim();
    otpInput.focus();
});
</script>
</body>
</html>
