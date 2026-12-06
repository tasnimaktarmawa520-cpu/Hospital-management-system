<?php
require_once 'db.php';
require_login();

$role = $_SESSION['role'];
$is_staff = ($role === 'admin' || $role === 'receptionist');

// Helper to run simple COUNT(*) queries without repeating fetch boilerplate
function get_count($conn, $sql) {
    $res = mysqli_query($conn, $sql);
    if (!$res) {
        return 0;
    }
    $row = mysqli_fetch_row($res);
    return $row ? (int) $row[0] : 0;
}

// Dashboard summary counters (shown to staff & doctors, hidden from patients)
$total_patients = 0;
$today_appts = 0;
$emergency_cnt = 0;
$unpaid_bills = 0;

if ($role !== 'patient') {
    $total_patients = get_count($conn, "SELECT COUNT(*) FROM patients");
    $today_appts = get_count($conn, "SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE() AND status = 'Scheduled'");
    $emergency_cnt = get_count($conn, "SELECT COUNT(*) FROM appointments WHERE is_emergency = 1 AND status = 'Scheduled'");
    $unpaid_bills = get_count($conn, "SELECT COUNT(*) FROM bills WHERE payment_status IN ('Unpaid', 'Partly Paid')");
}

// Warn reception/admin if any upcoming scheduled appointments belong to an unavailable doctor
$affected_appts = [];
if ($is_staff) {
    $sql = "SELECT a.id, a.appointment_date, a.time_slot, p.patient_code, p.full_name AS patient_name, p.phone, d.name AS doctor_name
            FROM appointments a
            JOIN doctors d ON a.doctor_id = d.id
            JOIN patients p ON a.patient_id = p.id
            WHERE d.status = 'Unavailable'
              AND a.status = 'Scheduled'
              AND a.appointment_date >= CURDATE()
            ORDER BY a.appointment_date ASC, a.time_slot ASC";

    $res = mysqli_query($conn, $sql);
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $affected_appts[] = $row;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - HIRA Hospital</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<?php include 'navbar.php'; ?>

<div class="container">
    <div class="page-header">
        <h1>Welcome, <?= h($_SESSION['full_name']) ?></h1>
        <span class="badge badge-blue"><?= h(role_label($role)) ?></span>
    </div>

    <?php show_flash(); ?>

    <?php if ($is_staff && !empty($affected_appts)): ?>
        <div class="alert alert-warning">
            <strong>Attention (Doctor Unavailable):</strong> These scheduled appointments need to be rescheduled from <a href="appointments.php">Appointments</a>.
            <ul style="margin-top: 8px; margin-left: 18px;">
                <?php foreach ($affected_appts as $row): ?>
                    <li>
                        <?= h($row['patient_name']) ?> (<?= h($row['patient_code']) ?>, <?= h($row['phone']) ?>) -
                        <?= h($row['doctor_name']) ?> on <?= h($row['appointment_date']) ?> at <?= h($row['time_slot']) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($role !== 'patient'): ?>
        <div class="grid-4">
            <div class="stat-card">
                <div class="stat-label">Registered Patients</div>
                <div class="stat-value"><?= $total_patients ?></div>
            </div>
            <div class="stat-card info">
                <div class="stat-label">Today's Appointments</div>
                <div class="stat-value"><?= $today_appts ?></div>
            </div>
            <div class="stat-card danger">
                <div class="stat-label">Active Emergency Cases</div>
                <div class="stat-value"><?= $emergency_cnt ?></div>
            </div>
            <div class="stat-card warn">
                <div class="stat-label">Unpaid / Partly Paid Bills</div>
                <div class="stat-value"><?= $unpaid_bills ?></div>
            </div>
        </div>
    <?php endif; ?>

    <div class="card">
        <h2>Quick Actions</h2>
        <div style="display: flex; flex-wrap: wrap; gap: 10px;">
            <?php if ($is_staff): ?>
                <a href="patients.php" class="btn">Register / Search Patient</a>
                <a href="appointments.php" class="btn">Manage Appointments</a>
            <?php endif; ?>

            <?php if ($role === 'admin'): ?>
                <a href="doctors.php" class="btn">Doctors &amp; Staff</a>
                <a href="reports.php" class="btn">Reports &amp; Backup</a>
            <?php endif; ?>

            <?php if ($role === 'doctor'): ?>
                <a href="consultations.php" class="btn">My Appointments &amp; Prescriptions</a>
                <a href="lab_tests.php" class="btn btn-secondary">View Lab Results</a>
            <?php endif; ?>

            <?php if ($role === 'lab_staff'): ?>
                <a href="lab_tests.php" class="btn">Add Lab Result</a>
            <?php endif; ?>

            <?php if ($role === 'billing_staff'): ?>
                <a href="billing.php" class="btn">Bills &amp; Payments</a>
            <?php endif; ?>

            <?php if ($role === 'patient'): ?>
                <a href="appointments.php" class="btn">Request / View Appointments</a>
                <a href="consultations.php" class="btn btn-secondary">My Prescriptions</a>
                <a href="lab_tests.php" class="btn btn-secondary">My Lab Reports</a>
                <a href="billing.php" class="btn btn-secondary">My Bills</a>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>