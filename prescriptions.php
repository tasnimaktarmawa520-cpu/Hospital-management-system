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

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    die('Database connection failed.');
}

$userId    = (int) ($_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);
$userName  = (string) ($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['email'] ?? 'User');
$userEmail = (string) ($_SESSION['email'] ?? '');

$rawRole = strtolower(trim((string) ($_SESSION['role'] ?? 'patient')));
if (in_array($rawRole, ['super_admin', 'administrator'], true)) $rawRole = 'admin';
if (in_array($rawRole, ['lab', 'laboratory_staff'], true)) $rawRole = 'lab_staff';
if (in_array($rawRole, ['billing', 'accountant'], true)) $rawRole = 'billing_staff';
if (in_array($rawRole, ['reception', 'front_desk'], true)) $rawRole = 'receptionist';

if ($rawRole === 'lab_staff') { header('Location: lab_tests.php'); exit; }
if ($rawRole === 'billing_staff') { header('Location: billing.php'); exit; }
if ($rawRole === 'receptionist') { header('Location: appointments.php'); exit; }

$isDoctor  = ($rawRole === 'doctor');
$isAdmin   = ($rawRole === 'admin');
$isPatient = ($rawRole === 'patient');

@mysqli_query($conn, "CREATE TABLE IF NOT EXISTS prescriptions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    appointment_id INT NOT NULL DEFAULT 0,
    doctor_user_id INT NOT NULL DEFAULT 0,
    doctor_id INT NOT NULL DEFAULT 0,
    doctor_name VARCHAR(150) NOT NULL DEFAULT '',
    department VARCHAR(120) NOT NULL DEFAULT 'General Consultation',
    patient_user_id INT NOT NULL DEFAULT 0,
    patient_name VARCHAR(150) NOT NULL DEFAULT 'Patient',
    symptoms TEXT NULL,
    diagnosis TEXT NULL,
    medicines TEXT NOT NULL,
    lab_tests_suggested TEXT NULL,
    advice TEXT NULL,
    follow_up_date DATE NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$doctorRowId = 0;
$doctorDept  = 'Clinical Consultation';
$docCols = [];
if ($isDoctor) {
    $dcRes = @mysqli_query($conn, "SHOW COLUMNS FROM doctors");
    if ($dcRes) {
        while ($cr = mysqli_fetch_assoc($dcRes)) {
            $docCols[strtolower((string) ($cr['Field'] ?? ''))] = true;
        }
        mysqli_free_result($dcRes);

        $conds = [];
        if (isset($docCols['user_id'])) $conds[] = "user_id = {$userId}";
        if ($userEmail !== '' && isset($docCols['email'])) {
            $conds[] = "LOWER(email) = LOWER('" . mysqli_real_escape_string($conn, $userEmail) . "')";
        }
        $conds[] = "LOWER(COALESCE(name, full_name, doctor_name, '')) = LOWER('" . mysqli_real_escape_string($conn, $userName) . "')";
        $dRes = @mysqli_query($conn, "SELECT * FROM doctors WHERE (" . implode(' OR ', $conds) . ") LIMIT 1");
        if ($dRes && ($dr = mysqli_fetch_assoc($dRes))) {
            $doctorRowId = (int) ($dr['id'] ?? 0);
            $doctorDept  = (string) ($dr['department'] ?? $dr['specialization'] ?? $dr['dept'] ?? $doctorDept);
            $userName    = (string) ($dr['name'] ?? $dr['full_name'] ?? $dr['doctor_name'] ?? $userName);
            mysqli_free_result($dRes);
        }
    }
}

$notice = (string) ($_SESSION['rx_flash_ok'] ?? '');
$error  = (string) ($_SESSION['rx_flash_err'] ?? '');
unset($_SESSION['rx_flash_ok'], $_SESSION['rx_flash_err']);

$apptCols = [];
$acRes = @mysqli_query($conn, "SHOW COLUMNS FROM appointments");
if ($acRes) {
    while ($cr = mysqli_fetch_assoc($acRes)) {
        $apptCols[strtolower((string) ($cr['Field'] ?? ''))] = true;
    }
    mysqli_free_result($acRes);
}

$docApptConds = [];
if (isset($apptCols['doctor_user_id'])) $docApptConds[] = "a.doctor_user_id = {$userId}";
if ($doctorRowId > 0 && isset($apptCols['doctor_id'])) $docApptConds[] = "a.doctor_id = {$doctorRowId}";
if (isset($apptCols['doctor_name'])) {
    $docApptConds[] = "LOWER(TRIM(a.doctor_name)) = LOWER('" . mysqli_real_escape_string($conn, trim($userName)) . "')";
}
$docApptWhere = !empty($docApptConds) ? '(' . implode(' OR ', $docApptConds) . ')' : '1 = 0';

$selectedPatients = [];
if ($isDoctor) {
    $sqlPat = "SELECT a.*, COALESCE(NULLIF(u.full_name,''), NULLIF(u.name,''), a.patient_name, u.email, 'Patient') AS resolved_patient_name
               FROM appointments a
               LEFT JOIN users u ON u.id = a.user_id
               WHERE {$docApptWhere}
               ORDER BY a.id DESC LIMIT 150";
    $aRes = @mysqli_query($conn, $sqlPat);
    if ($aRes) {
        while ($ar = mysqli_fetch_assoc($aRes)) {
            $selectedPatients[] = $ar;
        }
        mysqli_free_result($aRes);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_prescription']) && $isDoctor) {
    $apptId        = (int) ($_POST['appointment_id'] ?? 0);
    $symptoms      = trim((string) ($_POST['symptoms'] ?? ''));
    $diagnosis     = trim((string) ($_POST['diagnosis'] ?? ''));
    $medicines     = trim((string) ($_POST['medicines'] ?? ''));
    $labSuggested  = trim((string) ($_POST['lab_tests_suggested'] ?? ''));
    $advice        = trim((string) ($_POST['advice'] ?? ''));
    $followUpDate  = trim((string) ($_POST['follow_up_date'] ?? ''));
    $followUpVal   = ($followUpDate !== '') ? $followUpDate : null;

    $matchedAppt = null;
    if ($apptId > 0) {
        $chk = @mysqli_query($conn, "SELECT a.*, COALESCE(NULLIF(u.full_name,''), NULLIF(u.name,''), a.patient_name, 'Patient') AS resolved_patient_name
                             FROM appointments a
                             LEFT JOIN users u ON u.id = a.user_id
                             WHERE a.id = {$apptId} AND {$docApptWhere} LIMIT 1");
        if ($chk && ($ar = mysqli_fetch_assoc($chk))) {
            $matchedAppt = $ar;
            mysqli_free_result($chk);
        }
    }

    if (!$matchedAppt) {
        $_SESSION['rx_flash_err'] = 'Please select a patient from your appointment list (only patients who selected you).';
    } elseif ($medicines === '') {
        $_SESSION['rx_flash_err'] = 'Medicines (Rx) are required.';
    } else {
        $patientUserId = (int) ($matchedAppt['user_id'] ?? $matchedAppt['patient_id'] ?? 0);
        $patientName   = (string) ($matchedAppt['resolved_patient_name'] ?? $matchedAppt['patient_name'] ?? 'Patient');

        $st = @mysqli_prepare($conn, "INSERT INTO prescriptions
            (appointment_id, doctor_user_id, doctor_id, doctor_name, department, patient_user_id, patient_name, symptoms, diagnosis, medicines, lab_tests_suggested, advice, follow_up_date)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        if ($st) {
            mysqli_stmt_bind_param(
                $st,
                "iiississsssss",
                $apptId, $userId, $doctorRowId, $userName, $doctorDept,
                $patientUserId, $patientName, $symptoms, $diagnosis, $medicines, $labSuggested, $advice, $followUpVal
            );
            if (mysqli_stmt_execute($st)) {
                $noteSafe = mysqli_real_escape_string($conn, "Prescription issued by {$userName}.");
                @mysqli_query($conn, "UPDATE appointments a SET a.status = 'Completed', a.admin_reply = '{$noteSafe}' WHERE a.id = {$apptId} AND {$docApptWhere}");
                $_SESSION['rx_flash_ok'] = "Prescription sent to {$patientName}.";
            } else {
                $_SESSION['rx_flash_err'] = 'Database error: ' . mysqli_error($conn);
            }
            mysqli_stmt_close($st);
        }
    }
    header('Location: prescriptions.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_rx']) && $isDoctor) {
    $rxId = (int) ($_POST['rx_id'] ?? 0);
    if ($rxId > 0) {
        $st = @mysqli_prepare($conn, "DELETE FROM prescriptions WHERE id = ? AND doctor_user_id = ?");
        if ($st) {
            mysqli_stmt_bind_param($st, "ii", $rxId, $userId);
            mysqli_stmt_execute($st);
            mysqli_stmt_close($st);
            $_SESSION['rx_flash_ok'] = "Prescription #{$rxId} deleted.";
        }
    }
    header('Location: prescriptions.php');
    exit;
}

$prescriptions = [];
if ($isAdmin) {
    $sqlRx = "SELECT * FROM prescriptions ORDER BY id DESC LIMIT 100";
} elseif ($isDoctor) {
    $sqlRx = "SELECT * FROM prescriptions WHERE doctor_user_id = {$userId} ORDER BY id DESC LIMIT 100";
} else {
    $pNameEsc = mysqli_real_escape_string($conn, $userName);
    $sqlRx = "SELECT * FROM prescriptions WHERE patient_user_id = {$userId} OR LOWER(TRIM(patient_name)) = LOWER('{$pNameEsc}') ORDER BY id DESC LIMIT 100";
}
$rxRes = @mysqli_query($conn, $sqlRx);
if ($rxRes) {
    while ($rr = mysqli_fetch_assoc($rxRes)) $prescriptions[] = $rr;
    mysqli_free_result($rxRes);
}

$preselectAppt = isset($_GET['appt_id']) ? (int) $_GET['appt_id'] : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Prescriptions - HIRA General Hospital</title>
    <style>
        * { box-sizing:border-box; font-family:"Segoe UI",Tahoma,Geneva,Verdana,sans-serif; }
        body { margin:0; background:#eef4f6; color:#0f172a; }
        .topbar { background:#081726; color:#fff; padding:14px 28px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; }
        .brand { color:#fff; text-decoration:none; font-weight:800; font-size:18px; }
        .nav { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
        .nav a { color:#e2e8f0; text-decoration:none; padding:8px 13px; border-radius:8px; font-weight:600; font-size:14px; }
        .nav a.active { background:#0d9488; color:#fff; }
        .nav a.logout { background:#dc2626; color:#fff; }
        .wrap { max-width:1160px; margin:26px auto; padding:0 20px; }
        .card { background:#fff; border:1px solid #e2e8f0; border-radius:18px; padding:24px; margin-bottom:20px; box-shadow:0 6px 20px rgba(15,23,42,.04); }
        .grid { display:grid; grid-template-columns:1fr 1fr; gap:14px; }
        .full { grid-column:1 / -1; }
        label { display:block; font-size:12px; font-weight:800; color:#334155; text-transform:uppercase; margin-bottom:6px; }
        input, select, textarea { width:100%; padding:10px 12px; border:1.5px solid #cbd5e1; border-radius:10px; font-size:14px; background:#fff; color:#0f172a; }
        textarea { resize:vertical; min-height:82px; }
        .btn { background:#0f766e; color:#fff; border:none; padding:10px 18px; border-radius:10px; font-weight:700; cursor:pointer; font-size:14px; }
        .btn-dark { background:#1e293b; color:#fff; border:none; padding:8px 14px; border-radius:8px; font-weight:700; cursor:pointer; font-size:13px; }
        .btn-del { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; padding:8px 12px; border-radius:8px; font-weight:700; cursor:pointer; font-size:13px; }
        .rx-card { border:1px solid #cbd5e1; border-left:5px solid #0d9488; border-radius:14px; padding:18px; margin-bottom:14px; background:#f8fafc; }
        .rx-head { display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:10px; border-bottom:1px solid #e2e8f0; padding-bottom:10px; margin-bottom:12px; }
        .rx-meds { background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:12px; white-space:pre-line; font-size:14px; line-height:1.6; }
        .ok { background:#dcfce7; color:#166534; padding:12px 16px; border-radius:10px; margin-bottom:16px; font-weight:700; }
        .err { background:#fef2f2; color:#991b1b; padding:12px 16px; border-radius:10px; margin-bottom:16px; font-weight:700; }
        @media (max-width:720px) { .grid { grid-template-columns:1fr; } }
    </style>
</head>
<body>
<div class="topbar">
    <a href="index.php" class="brand">+ HIRA General Hospital</a>
    <div class="nav">
        <a href="index.php">Portal Home</a>
        <?php if ($isAdmin): ?><a href="dashboard.php">Dashboard</a><?php endif; ?>
        <?php if ($isDoctor): ?><a href="doctor_schedule.php">My Time &amp; Patients</a><?php endif; ?>
        <a href="appointments.php">Appointments</a>
        <a href="prescriptions.php" class="active">Prescriptions</a>
        <a href="lab_tests.php">Lab Tests</a>
        <?php if ($isPatient): ?><a href="billing.php">Billing</a><?php endif; ?>
        <a href="<?= $isPatient ? 'patient_profile.php' : 'staff_profile.php' ?>">Profile</a>
        <a href="logout.php" class="logout">Logout</a>
    </div>
</div>

<div class="wrap">
    <?php if ($notice !== ''): ?><div class="ok"><?= h($notice) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="err"><?= h($error) ?></div><?php endif; ?>

    <h1 style="margin:0 0 6px;font-size:28px;">
        <?= $isDoctor ? 'Write Prescription (My Selected Patients)' : ($isAdmin ? 'All Prescriptions (Admin)' : 'My Prescriptions') ?>
    </h1>
    <div style="color:#475569;font-size:14px;margin-bottom:18px;">
        <?= $isDoctor ? 'Dropdown shows only patients who selected you in appointments.' : 'View and print/save your digital prescriptions as PDF.' ?>
    </div>

    <?php if ($isDoctor): ?>
        <div class="card">
            <h2 style="margin:0 0 14px;font-size:19px;">New Prescription (Rx)</h2>
            <?php if (empty($selectedPatients)): ?>
                <p style="color:#b45309;font-weight:700;margin:0;">No patients have selected you yet. Once a patient books an appointment with you, their name will appear here.</p>
            <?php else: ?>
                <form method="POST">
                    <div class="grid">
                        <div class="full">
                            <label>Patient Who Selected You *</label>
                            <select name="appointment_id" id="apptSelect" required onchange="fillReasonFromAppt(this)">
                                <option value="">-- Select Patient --</option>
                                <?php foreach ($selectedPatients as $a):
                                    $aid = (int) $a['id'];
                                    $pn  = (string) ($a['resolved_patient_name'] ?? $a['patient_name'] ?? 'Patient');
                                    $dt  = (string) ($a['appt_date'] ?? '');
                                    $sl  = (string) ($a['time_slot'] ?? '');
                                    $rsn = (string) ($a['reason'] ?? '');
                                    $st  = (string) ($a['status'] ?? 'Waiting');
                                ?>
                                    <option value="<?= $aid ?>" data-reason="<?= h($rsn) ?>" <?= $preselectAppt === $aid ? 'selected' : '' ?>>
                                        <?= h($pn) ?> — <?= h($dt) ?> (<?= h($sl) ?>) [<?= h($st) ?>]
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label>Chief Complaints / Symptoms</label>
                            <input type="text" name="symptoms" id="symptomsInput" placeholder="e.g. Fever, cough for 3 days">
                        </div>
                        <div>
                            <label>Diagnosis</label>
                            <input type="text" name="diagnosis" placeholder="e.g. Viral Fever / Acute Bronchitis">
                        </div>
                        <div class="full">
                            <label>Rx — Medicines (Name, Dose, Frequency, Duration) *</label>
                            <textarea name="medicines" required placeholder="1. Tab. Napa Extend 665mg — 1+0+1 (After meal) — 5 days&#10;2. Cap. Seclo 20mg — 1+0+1 (Before meal) — 7 days"></textarea>
                        </div>
                        <div>
                            <label>Suggested Lab Tests</label>
                            <input type="text" name="lab_tests_suggested" placeholder="e.g. CBC, Dengue NS1, Chest X-Ray">
                        </div>
                        <div>
                            <label>Next Follow-Up Date</label>
                            <input type="date" name="follow_up_date">
                        </div>
                        <div class="full">
                            <label>Advice / Instructions</label>
                            <input type="text" name="advice" placeholder="e.g. Drink plenty of water, take proper rest">
                        </div>
                    </div>
                    <div style="margin-top:16px;">
                        <button type="submit" name="save_prescription" class="btn">Save &amp; Send Prescription</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="card">
        <h2 style="margin:0 0 14px;font-size:19px;">Prescriptions (<?= count($prescriptions) ?>)</h2>
        <?php if (empty($prescriptions)): ?>
            <p style="color:#64748b;margin:0;">No prescriptions found.</p>
        <?php else: foreach ($prescriptions as $rx):
            $rxId = (int) $rx['id'];
            $dt   = !empty($rx['created_at']) ? date('d M Y, h:i A', strtotime((string) $rx['created_at'])) : '';
        ?>
            <div class="rx-card" id="rx-<?= $rxId ?>">
                <div class="rx-head">
                    <div>
                        <strong style="font-size:17px;color:#0f766e;">Rx #<?= $rxId ?> — <?= h($rx['patient_name']) ?></strong>
                        <div style="font-size:13px;color:#475569;margin-top:3px;">
                            Doctor: <strong><?= h($rx['doctor_name']) ?></strong> (<?= h($rx['department']) ?>) &bull; Date: <?= h($dt) ?>
                        </div>
                    </div>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;">
                        <button type="button" class="btn-dark" onclick='printRx(<?= json_encode($rx, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>Print / PDF</button>
                        <?php if ($isDoctor): ?>
                            <form method="POST" style="margin:0;" onsubmit="return confirm('Delete this prescription?');">
                                <input type="hidden" name="rx_id" value="<?= $rxId ?>">
                                <button type="submit" name="delete_rx" class="btn-del">Delete</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (!empty($rx['symptoms']) || !empty($rx['diagnosis'])): ?>
                    <div style="font-size:13.5px;margin-bottom:8px;">
                        <?php if (!empty($rx['symptoms'])): ?><strong>Symptoms:</strong> <?= h($rx['symptoms']) ?> &nbsp;|&nbsp; <?php endif; ?>
                        <?php if (!empty($rx['diagnosis'])): ?><strong>Diagnosis:</strong> <?= h($rx['diagnosis']) ?><?php endif; ?>
                    </div>
                <?php endif; ?>
                <div class="rx-meds"><strong>Rx (Medicines):</strong><br><?= h($rx['medicines']) ?></div>
                <?php if (!empty($rx['lab_tests_suggested'])): ?>
                    <div style="font-size:13.5px;margin-top:8px;"><strong>Suggested Lab Tests:</strong> <?= h($rx['lab_tests_suggested']) ?></div>
                <?php endif; ?>
                <?php if (!empty($rx['advice'])): ?>
                    <div style="font-size:13.5px;margin-top:6px;"><strong>Advice:</strong> <?= h($rx['advice']) ?></div>
                <?php endif; ?>
                <?php if (!empty($rx['follow_up_date'])): ?>
                    <div style="font-size:13px;color:#0f766e;font-weight:700;margin-top:6px;">Next Follow-Up: <?= h($rx['follow_up_date']) ?></div>
                <?php endif; ?>
            </div>
        <?php endforeach; endif; ?>
    </div>
</div>

<script>
function fillReasonFromAppt(sel) {
    const opt = sel.options[sel.selectedIndex];
    if (!opt) return;
    const rsn = opt.getAttribute('data-reason') || '';
    if (rsn && !document.getElementById('symptomsInput').value) {
        document.getElementById('symptomsInput').value = rsn;
    }
}

function escapeHtml(s) {
    return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function printRx(rx) {
    const w = window.open('', '_blank', 'width=820,height=720');
    if (!w) { alert('Please allow popups to print the prescription.'); return; }
    const meds = escapeHtml(rx.medicines || '').replace(/\n/g, '<br>');
    w.document.write(`<!DOCTYPE html><html><head><title>Prescription #${rx.id}</title>
    <style>
        body { font-family:"Segoe UI",Arial,sans-serif; padding:34px; color:#0f172a; }
        .hdr { border-bottom:3px solid #0f766e; padding-bottom:12px; margin-bottom:18px; display:flex; justify-content:space-between; }
        .hdr h1 { margin:0; color:#0f766e; font-size:24px; }
        .meta { background:#f8fafc; border:1px solid #cbd5e1; padding:12px 14px; border-radius:8px; margin-bottom:18px; font-size:14px; }
        .rx-title { font-size:22px; font-weight:800; color:#0f766e; margin:14px 0 8px; }
        .meds { border:1px solid #e2e8f0; border-radius:8px; padding:16px; min-height:180px; line-height:1.8; font-size:15px; }
        .foot { margin-top:40px; display:flex; justify-content:space-between; font-size:13px; color:#475569; }
        @media print { button { display:none; } }
    </style></head><body>
    <div class="hdr">
        <div><h1>HIRA General Hospital — Rajshahi</h1><div>Digital Medical Prescription (Rx #${escapeHtml(rx.id)})</div></div>
        <div style="text-align:right;"><strong>${escapeHtml(rx.doctor_name)}</strong><br>${escapeHtml(rx.department)}</div>
    </div>
    <div class="meta">
        <strong>Patient:</strong> ${escapeHtml(rx.patient_name)} &nbsp;&nbsp;|&nbsp;&nbsp;
        <strong>Date:</strong> ${escapeHtml(rx.created_at || '')}<br>
        ${rx.symptoms ? `<strong>Symptoms:</strong> ${escapeHtml(rx.symptoms)}<br>` : ''}
        ${rx.diagnosis ? `<strong>Diagnosis:</strong> ${escapeHtml(rx.diagnosis)}` : ''}
    </div>
    <div class="rx-title">Rx</div>
    <div class="meds">${meds}</div>
    ${rx.lab_tests_suggested ? `<p><strong>Suggested Lab Tests:</strong> ${escapeHtml(rx.lab_tests_suggested)}</p>` : ''}
    ${rx.advice ? `<p><strong>Advice:</strong> ${escapeHtml(rx.advice)}</p>` : ''}
    ${rx.follow_up_date ? `<p><strong>Next Follow-Up:</strong> ${escapeHtml(rx.follow_up_date)}</p>` : ''}
    <div class="foot">
        <div>Generated electronically by HIRA General Hospital</div>
        <div>___________________________<br>Doctor's Signature</div>
    </div>
    <div style="margin-top:20px;text-align:center;"><button onclick="window.print()" style="padding:10px 20px;background:#0f766e;color:#fff;border:none;border-radius:8px;font-weight:700;cursor:pointer;">Print / Save as PDF</button></div>
    </body></html>`);
    w.document.close();
}

document.addEventListener('DOMContentLoaded', () => {
    const sel = document.getElementById('apptSelect');
    if (sel && sel.value) fillReasonFromAppt(sel);
});
</script>
</body>
</html>
