<?php
require_once 'db.php';
require_roles(['admin', 'doctor', 'patient']);

$role = $_SESSION['role'] ?? 'patient';
$user_id = (int) ($_SESSION['user_id'] ?? 0);

$my_patient_id = 0;
$my_doctor_id = 0;

if ($conn && $role === 'patient') {
    $s = mysqli_prepare($conn, "SELECT id FROM patients WHERE user_id = ? LIMIT 1");
    if ($s) {
        mysqli_stmt_bind_param($s, "i", $user_id);
        mysqli_stmt_execute($s);
        $res = mysqli_stmt_get_result($s);
        if ($res && ($r = mysqli_fetch_assoc($res))) {
            $my_patient_id = (int) $r['id'];
        }
        mysqli_stmt_close($s);
    }
} elseif ($conn && $role === 'doctor') {
    $s = mysqli_prepare($conn, "SELECT id FROM doctors WHERE user_id = ? LIMIT 1");
    if ($s) {
        mysqli_stmt_bind_param($s, "i", $user_id);
        mysqli_stmt_execute($s);
        $res = mysqli_stmt_get_result($s);
        if ($res && ($r = mysqli_fetch_assoc($res))) {
            $my_doctor_id = (int) $r['id'];
        }
        mysqli_stmt_close($s);
    }
}

// Save doctor's consultation note and prescription, then mark appointment Completed
if ($role === 'doctor' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_db();
    $appt_id      = (int) ($_POST['appointment_id'] ?? 0);
    $symptoms     = trim($_POST['symptoms'] ?? '');
    $diagnosis    = trim($_POST['diagnosis'] ?? '');
    $prescription = trim($_POST['prescription'] ?? '');

    if ($appt_id <= 0 || $symptoms === '' || $diagnosis === '' || $prescription === '') {
        set_flash('error', 'Please fill in symptoms, diagnosis, and prescription.');
        header('Location: consultations.php?appt_id=' . $appt_id);
        exit;
    }

    $aStmt = mysqli_prepare($conn, "SELECT id, patient_id FROM appointments WHERE id = ? AND doctor_id = ? LIMIT 1");
    $appt = null;
    if ($aStmt) {
        mysqli_stmt_bind_param($aStmt, "ii", $appt_id, $my_doctor_id);
        mysqli_stmt_execute($aStmt);
        $aRes = mysqli_stmt_get_result($aStmt);
        $appt = $aRes ? mysqli_fetch_assoc($aRes) : null;
        mysqli_stmt_close($aStmt);
    }

    if (!$appt) {
        set_flash('error', 'Invalid appointment selected.');
        header('Location: consultations.php');
        exit;
    }

    mysqli_begin_transaction($conn);
    $saved = false;

    $ins = mysqli_prepare(
        $conn,
        "INSERT INTO visit_notes (appointment_id, patient_id, doctor_id, symptoms, diagnosis, prescription)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    $upd = mysqli_prepare($conn, "UPDATE appointments SET status = 'Completed' WHERE id = ?");

    if ($ins && $upd) {
        $pid = (int) $appt['patient_id'];
        mysqli_stmt_bind_param($ins, "iiisss", $appt_id, $pid, $my_doctor_id, $symptoms, $diagnosis, $prescription);
        mysqli_stmt_bind_param($upd, "i", $appt_id);
        if (mysqli_stmt_execute($ins) && mysqli_stmt_execute($upd)) {
            $saved = true;
        }
    }

    if ($ins) {
        mysqli_stmt_close($ins);
    }
    if ($upd) {
        mysqli_stmt_close($upd);
    }

    if ($saved) {
        mysqli_commit($conn);
        set_flash('success', 'Consultation note & prescription saved.');
    } else {
        mysqli_rollback($conn);
        set_flash('error', 'Failed to save prescription.');
    }

    header('Location: consultations.php');
    exit;
}

// Load doctor's scheduled appointments for the dropdown
$doctor_appts = [];
$selected_appt_id = (int) ($_GET['appt_id'] ?? 0);
if ($conn && $role === 'doctor' && $my_doctor_id > 0) {
    $q = mysqli_prepare(
        $conn,
        "SELECT a.id, a.appointment_date, a.time_slot, p.full_name, p.patient_code
         FROM appointments a
         JOIN patients p ON a.patient_id = p.id
         WHERE a.doctor_id = ? AND a.status = 'Scheduled'
         ORDER BY a.is_emergency DESC, a.appointment_date ASC"
    );
    if ($q) {
        mysqli_stmt_bind_param($q, "i", $my_doctor_id);
        mysqli_stmt_execute($q);
        $res = mysqli_stmt_get_result($q);
        while ($res && ($row = mysqli_fetch_assoc($res))) {
            $doctor_appts[] = $row;
        }
        mysqli_stmt_close($q);
    }
}

// Load prescription history based on user role
$notes = null;
if ($conn) {
    $notes_sql = "SELECT v.*, p.full_name AS patient_name, p.patient_code, d.name AS doctor_name, a.appointment_date
                  FROM visit_notes v
                  JOIN patients p ON v.patient_id = p.id
                  JOIN doctors d ON v.doctor_id = d.id
                  JOIN appointments a ON v.appointment_id = a.id
                  WHERE 1=1";
    $types = '';
    $params = [];

    if ($role === 'patient') {
        $notes_sql .= " AND v.patient_id = ?";
        $types = 'i';
        $params[] = $my_patient_id;
    } elseif ($role === 'doctor') {
        $notes_sql .= " AND v.doctor_id = ?";
        $types = 'i';
        $params[] = $my_doctor_id;
    }
    $notes_sql .= " ORDER BY v.id DESC";

    $nStmt = mysqli_prepare($conn, $notes_sql);
    if ($nStmt) {
        if ($types !== '') {
            mysqli_stmt_bind_param($nStmt, $types, ...$params);
        }
        mysqli_stmt_execute($nStmt);
        $notes = mysqli_stmt_get_result($nStmt);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Consultations &amp; Prescriptions - HIRA Hospital</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<?php include 'navbar.php'; ?>

<div class="container">
    <div class="page-header">
        <h1>Consultations &amp; Prescriptions</h1>
    </div>

    <?php show_flash(); ?>

    <?php if ($role === 'doctor'): ?>
    <div class="card">
        <h2>Write Consultation &amp; Prescription</h2>
        <form method="POST">
            <div class="form-group">
                <label>Scheduled Appointment *</label>
                <select name="appointment_id" required>
                    <option value="">Select Appointment</option>
                    <?php foreach ($doctor_appts as $a): ?>
                        <option value="<?= (int) $a['id'] ?>" <?= ((int) $a['id'] === $selected_appt_id) ? 'selected' : '' ?>>
                            <?= h($a['appointment_date']) ?> (<?= h($a['time_slot']) ?>) - <?= h($a['full_name']) ?> (<?= h($a['patient_code']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Symptoms *</label>
                <textarea name="symptoms" required placeholder="Observed symptoms..."></textarea>
            </div>
            <div class="form-group">
                <label>Diagnosis *</label>
                <textarea name="diagnosis" required placeholder="Clinical diagnosis..."></textarea>
            </div>
            <div class="form-group">
                <label>Prescription (Rx) *</label>
                <textarea name="prescription" required placeholder="Medications, dosage, and advice..."></textarea>
            </div>
            <button type="submit" class="btn">Save Prescription &amp; Complete Visit</button>
        </form>
    </div>
    <?php endif; ?>

    <div class="card">
        <h2>Prescription History</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Patient</th>
                        <th>Doctor</th>
                        <th>Symptoms &amp; Diagnosis</th>
                        <th>Prescription</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$notes || mysqli_num_rows($notes) === 0): ?>
                        <tr><td colspan="5">No consultation notes found.</td></tr>
                    <?php else: ?>
                        <?php while ($n = mysqli_fetch_assoc($notes)): ?>
                            <tr>
                                <td><?= h($n['appointment_date']) ?></td>
                                <td><?= h($n['patient_name']) ?><br><small><?= h($n['patient_code']) ?></small></td>
                                <td><?= h($n['doctor_name']) ?></td>
                                <td>
                                    <strong>Symptoms:</strong> <?= nl2br(h($n['symptoms'])) ?><br>
                                    <strong>Diagnosis:</strong> <?= nl2br(h($n['diagnosis'])) ?>
                                </td>
                                <td><?= nl2br(h($n['prescription'])) ?></td>
                            </tr>
                        <?php endwhile; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>