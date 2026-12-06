<?php
require_once 'db.php';
require_roles(['admin', 'receptionist', 'doctor', 'patient']);

$role = $_SESSION['role'];
$user_id = (int) $_SESSION['user_id'];
$is_staff = ($role === 'admin' || $role === 'receptionist');

// Grab the patient or doctor ID linked to the current user
$my_patient_id = 0;
$my_doctor_id = 0;

if ($role === 'patient') {
    $stmt = mysqli_prepare($conn, "SELECT id FROM patients WHERE user_id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    if ($row = mysqli_fetch_assoc($res)) {
        $my_patient_id = (int) $row['id'];
    }
} elseif ($role === 'doctor') {
    $stmt = mysqli_prepare($conn, "SELECT id FROM doctors WHERE user_id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    if ($row = mysqli_fetch_assoc($res)) {
        $my_doctor_id = (int) $row['id'];
    }
}

// Check if a doctor's time slot is already taken on a given date
function slot_already_taken($conn, $doctor_id, $date, $slot, $skip_id = 0) {
    $sql = "SELECT id FROM appointments 
            WHERE doctor_id = ? AND appointment_date = ? AND time_slot = ? 
            AND status IN ('Scheduled', 'Completed')";

    if ($skip_id > 0) {
        $sql .= " AND id != ?";
        $stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param($stmt, "issi", $doctor_id, $date, $slot, $skip_id);
    } else {
        $stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param($stmt, "iss", $doctor_id, $date, $slot);
    }

    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    return (bool) mysqli_fetch_assoc($result);
}

// Handle all form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // 1. Book or request a new appointment
    if ($action === 'book' && ($is_staff || $role === 'patient')) {
        $patient_id = ($role === 'patient') ? $my_patient_id : (int) ($_POST['patient_id'] ?? 0);
        $doctor_id  = (int) ($_POST['doctor_id'] ?? 0);
        $date       = trim($_POST['appointment_date'] ?? '');
        $slot       = trim($_POST['time_slot'] ?? '');
        $reason     = trim($_POST['reason'] ?? '');
        $emergency  = ($is_staff && isset($_POST['is_emergency'])) ? 1 : 0;

        $back_url = "appointments.php?doctor_id=$doctor_id&date=" . urlencode($date);

        if ($patient_id <= 0 || $doctor_id <= 0 || empty($date) || empty($slot)) {
            set_flash('error', 'Please select patient, doctor, date and time slot.');
            header("Location: $back_url");
            exit;
        }

        // Make sure the doctor is currently marked Available
        $doc_stmt = mysqli_prepare($conn, "SELECT status FROM doctors WHERE id = ?");
        mysqli_stmt_bind_param($doc_stmt, "i", $doctor_id);
        mysqli_stmt_execute($doc_stmt);
        $doctor = mysqli_fetch_assoc(mysqli_stmt_get_result($doc_stmt));

        if (!$doctor || $doctor['status'] !== 'Available') {
            set_flash('error', 'This doctor is not available right now.');
            header("Location: $back_url");
            exit;
        }

        if (slot_already_taken($conn, $doctor_id, $date, $slot)) {
            set_flash('error', 'This time slot is already booked. Pick another one.');
            header("Location: $back_url");
            exit;
        }

        // Patients send a request; staff can book directly
        $status = ($role === 'patient') ? 'Requested' : 'Scheduled';

        $ins = mysqli_prepare(
            $conn,
            "INSERT INTO appointments (patient_id, doctor_id, appointment_date, time_slot, status, is_emergency, reason, created_by) 
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        mysqli_stmt_bind_param($ins, "iisssisi", $patient_id, $doctor_id, $date, $slot, $status, $emergency, $reason, $user_id);

        if (mysqli_stmt_execute($ins)) {
            $msg = ($status === 'Requested') ? 'Appointment request sent.' : 'Appointment booked.';
            set_flash('success', $msg);
        } else {
            set_flash('error', 'Could not save appointment.');
        }

        header("Location: $back_url");
        exit;
    }

    // 2. Cancel appointment
    if ($action === 'cancel' && $is_staff) {
        $appt_id = (int) ($_POST['appointment_id'] ?? 0);
        $stmt = mysqli_prepare($conn, "UPDATE appointments SET status = 'Cancelled' WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $appt_id);
        mysqli_stmt_execute($stmt);

        set_flash('success', 'Appointment cancelled.');
        header("Location: appointments.php");
        exit;
    }

    // 3. Approve a patient's appointment request
    if ($action === 'approve' && $is_staff) {
        $appt_id = (int) ($_POST['appointment_id'] ?? 0);

        $stmt = mysqli_prepare($conn, "SELECT doctor_id, appointment_date, time_slot FROM appointments WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $appt_id);
        mysqli_stmt_execute($stmt);
        $appt = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

        if ($appt && !slot_already_taken($conn, $appt['doctor_id'], $appt['appointment_date'], $appt['time_slot'], $appt_id)) {
            $upd = mysqli_prepare($conn, "UPDATE appointments SET status = 'Scheduled' WHERE id = ?");
            mysqli_stmt_bind_param($upd, "i", $appt_id);
            mysqli_stmt_execute($upd);
            set_flash('success', 'Appointment approved.');
        } else {
            set_flash('error', 'Slot is already taken by someone else.');
        }

        header("Location: appointments.php");
        exit;
    }

    // 4. Reschedule / change doctor or time
    if ($action === 'reschedule' && $is_staff) {
        $appt_id    = (int) ($_POST['appointment_id'] ?? 0);
        $new_doc    = (int) ($_POST['new_doctor_id'] ?? 0);
        $new_date   = trim($_POST['new_date'] ?? '');
        $new_slot   = trim($_POST['new_slot'] ?? '');

        if ($appt_id <= 0 || $new_doc <= 0 || empty($new_date) || empty($new_slot)) {
            set_flash('error', 'Fill in doctor, date and time slot.');
            header("Location: appointments.php");
            exit;
        }

        if (slot_already_taken($conn, $new_doc, $new_date, $new_slot, $appt_id)) {
            set_flash('error', 'That slot is already booked.');
            header("Location: appointments.php?reschedule=$appt_id");
            exit;
        }

        $upd = mysqli_prepare($conn, "UPDATE appointments SET doctor_id = ?, appointment_date = ?, time_slot = ?, status = 'Scheduled' WHERE id = ?");
        mysqli_stmt_bind_param($upd, "issi", $new_doc, $new_date, $new_slot, $appt_id);
        mysqli_stmt_execute($upd);

        set_flash('success', 'Appointment updated.');
        header("Location: appointments.php");
        exit;
    }

    // 5. Toggle emergency priority
    if ($action === 'toggle_emergency' && ($is_staff || $role === 'doctor')) {
        $appt_id = (int) ($_POST['appointment_id'] ?? 0);
        $is_em   = ((int) ($_POST['is_emergency'] ?? 0) === 1) ? 1 : 0;

        $upd = mysqli_prepare($conn, "UPDATE appointments SET is_emergency = ? WHERE id = ?");
        mysqli_stmt_bind_param($upd, "ii", $is_em, $appt_id);
        mysqli_stmt_execute($upd);

        set_flash('success', 'Priority updated.');
        header("Location: appointments.php");
        exit;
    }
}

// Load doctors list for the booking & reschedule dropdowns
$doctors = [];
$doc_query = mysqli_query($conn, "SELECT * FROM doctors ORDER BY name ASC");
while ($row = mysqli_fetch_assoc($doc_query)) {
    $doctors[] = $row;
}

$selected_doc_id = isset($_GET['doctor_id']) ? (int) $_GET['doctor_id'] : (!empty($doctors) ? (int) $doctors[0]['id'] : 0);
$selected_date   = !empty($_GET['date']) ? trim($_GET['date']) : date('Y-m-d');

$selected_doc = null;
foreach ($doctors as $doc) {
    if ((int) $doc['id'] === $selected_doc_id) {
        $selected_doc = $doc;
        break;
    }
}

// Figure out which slots are still free for the chosen doctor & date
$booked_slots = [];
if ($selected_doc) {
    $stmt = mysqli_prepare($conn, "SELECT time_slot FROM appointments WHERE doctor_id = ? AND appointment_date = ? AND status IN ('Scheduled', 'Completed')");
    mysqli_stmt_bind_param($stmt, "is", $selected_doc_id, $selected_date);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($res)) {
        $booked_slots[] = $row['time_slot'];
    }
}

$free_slots = [];
if ($selected_doc && !empty($selected_doc['time_slots'])) {
    $all_slots = explode(',', $selected_doc['time_slots']);
    foreach ($all_slots as $raw_slot) {
        $slot = trim($raw_slot);
        if ($slot !== '' && !in_array($slot, $booked_slots, true)) {
            $free_slots[] = $slot;
        }
    }
}

// Check if staff clicked "Change" on an appointment
$edit_appt = null;
if ($is_staff && isset($_GET['reschedule'])) {
    $reschedule_id = (int) $_GET['reschedule'];
    $stmt = mysqli_prepare(
        $conn,
        "SELECT a.*, p.full_name, p.patient_code 
         FROM appointments a 
         JOIN patients p ON a.patient_id = p.id 
         WHERE a.id = ?"
    );
    mysqli_stmt_bind_param($stmt, "i", $reschedule_id);
    mysqli_stmt_execute($stmt);
    $edit_appt = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
}

// Patients dropdown (staff only)
$patients_res = $is_staff ? mysqli_query($conn, "SELECT id, patient_code, full_name FROM patients ORDER BY id DESC") : null;

// Build the appointment list query with role + search filters
$search = trim($_GET['q'] ?? '');
$list_sql = "SELECT a.*, p.patient_code, p.full_name, p.phone, d.name AS doctor_name, d.status AS doctor_status
             FROM appointments a
             JOIN patients p ON a.patient_id = p.id
             JOIN doctors d ON a.doctor_id = d.id
             WHERE 1=1";

$types = "";
$params = [];

if ($role === 'patient') {
    $list_sql .= " AND a.patient_id = ?";
    $types .= "i";
    $params[] = $my_patient_id;
} elseif ($role === 'doctor') {
    $list_sql .= " AND a.doctor_id = ?";
    $types .= "i";
    $params[] = $my_doctor_id;
}

if ($search !== '') {
    $list_sql .= " AND (p.full_name LIKE ? OR p.patient_code LIKE ? OR d.name LIKE ? OR a.appointment_date LIKE ?)";
    $like = '%' . $search . '%';
    $types .= "ssss";
    array_push($params, $like, $like, $like, $like);
}

$list_sql .= " ORDER BY a.is_emergency DESC, a.appointment_date DESC, a.time_slot ASC";

$list_stmt = mysqli_prepare($conn, $list_sql);
if ($types !== '') {
    mysqli_stmt_bind_param($list_stmt, $types, ...$params);
}
mysqli_stmt_execute($list_stmt);
$appointments = mysqli_stmt_get_result($list_stmt);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Appointments - HIRA Hospital</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<?php include 'navbar.php'; ?>

<div class="container">
    <div class="page-header">
        <h1>Appointments</h1>
    </div>

    <?php show_flash(); ?>

    <?php if ($edit_appt): ?>
    <div class="card" style="border: 2px solid #d97706;">
        <h2>Change Appointment - <?= h($edit_appt['full_name']) ?> (<?= h($edit_appt['patient_code']) ?>)</h2>
        <form method="POST">
            <input type="hidden" name="action" value="reschedule">
            <input type="hidden" name="appointment_id" value="<?= (int) $edit_appt['id'] ?>">

            <div class="form-grid">
                <div class="form-group">
                    <label>Doctor *</label>
                    <select name="new_doctor_id" required>
                        <?php foreach ($doctors as $d): ?>
                            <option value="<?= (int) $d['id'] ?>" <?= ((int) $d['id'] === (int) $edit_appt['doctor_id']) ? 'selected' : '' ?>>
                                <?= h($d['name']) ?> (<?= h($d['department']) ?> - <?= h($d['status']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label>New Date *</label>
                    <input type="date" name="new_date" required value="<?= h($edit_appt['appointment_date']) ?>">
                </div>

                <div class="form-group">
                    <label>New Time Slot *</label>
                    <input type="text" name="new_slot" required value="<?= h($edit_appt['time_slot']) ?>" placeholder="e.g. 11:00 AM">
                </div>
            </div>

            <button type="submit" class="btn btn-warning">Save Change</button>
            <a href="appointments.php" class="btn btn-secondary">Cancel</a>
        </form>
    </div>
    <?php endif; ?>

    <?php if ($is_staff || ($role === 'patient' && $my_patient_id > 0)): ?>
    <div class="card">
        <h2><?= ($role === 'patient') ? 'Request Appointment' : 'Book Appointment' ?></h2>

        <!-- Filter form to reload available slots by doctor & date -->
        <form method="GET" class="form-grid" style="margin-bottom: 16px; padding-bottom: 14px; border-bottom: 1px solid #e2e8f0;">
            <div class="form-group" style="margin-bottom: 0;">
                <label>Doctor</label>
                <select name="doctor_id" onchange="this.form.submit()">
                    <?php foreach ($doctors as $d): ?>
                        <option value="<?= (int) $d['id'] ?>" <?= ((int) $d['id'] === $selected_doc_id) ? 'selected' : '' ?>>
                            <?= h($d['name']) ?> - <?= h($d['department']) ?> (<?= h($d['status']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group" style="margin-bottom: 0;">
                <label>Date</label>
                <input type="date" name="date" value="<?= h($selected_date) ?>" onchange="this.form.submit()">
            </div>

            <div class="form-group" style="margin-bottom: 0; display: flex; align-items: flex-end;">
                <button type="submit" class="btn btn-secondary">Check Slots</button>
            </div>
        </form>

        <?php if ($selected_doc): ?>
            <p style="margin-bottom: 12px; font-size: 0.9rem;">
                <strong>Days:</strong> <?= h($selected_doc['available_days']) ?> |
                <strong>Status:</strong>
                <span class="badge <?= ($selected_doc['status'] === 'Available') ? 'badge-green' : 'badge-red' ?>">
                    <?= h($selected_doc['status']) ?>
                </span>
            </p>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="action" value="book">
            <input type="hidden" name="doctor_id" value="<?= $selected_doc_id ?>">
            <input type="hidden" name="appointment_date" value="<?= h($selected_date) ?>">

            <div class="form-grid">
                <?php if ($is_staff && $patients_res): ?>
                <div class="form-group">
                    <label>Patient *</label>
                    <select name="patient_id" required>
                        <option value="">Select Patient</option>
                        <?php while ($p = mysqli_fetch_assoc($patients_res)): ?>
                            <option value="<?= (int) $p['id'] ?>"><?= h($p['patient_code']) ?> - <?= h($p['full_name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <?php endif; ?>

                <div class="form-group">
                    <label>Free Time Slot *</label>
                    <select name="time_slot" required>
                        <?php if (empty($free_slots)): ?>
                            <option value="">No free slot</option>
                        <?php else: ?>
                            <option value="">Select Slot</option>
                            <?php foreach ($free_slots as $s): ?>
                                <option value="<?= h($s) ?>"><?= h($s) ?></option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label>Reason</label>
                    <input type="text" name="reason" placeholder="Short symptom or reason">
                </div>

                <?php if ($is_staff): ?>
                <div class="form-group" style="display: flex; align-items: center; gap: 8px; padding-top: 24px;">
                    <input type="checkbox" id="is_emergency" name="is_emergency" value="1" style="width: auto;">
                    <label for="is_emergency" style="margin: 0; color: #b91c1c;">Emergency</label>
                </div>
                <?php endif; ?>
            </div>

            <button type="submit" class="btn"><?= ($role === 'patient') ? 'Send Request' : 'Book Appointment' ?></button>
        </form>
    </div>
    <?php endif; ?>

    <div class="card">
        <div class="page-header" style="margin-bottom: 12px;">
            <h2 style="margin: 0;">Appointment List</h2>
            <form method="GET" style="display: flex; gap: 8px;">
                <input type="text" name="q" value="<?= h($search) ?>" placeholder="Search patient, doctor or date" style="padding: 7px 10px; border: 1px solid #cbd5e1; border-radius: 6px;">
                <button type="submit" class="btn btn-sm">Search</button>
                <?php if ($search !== ''): ?>
                    <a href="appointments.php" class="btn btn-secondary btn-sm">Reset</a>
                <?php endif; ?>
            </form>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Date &amp; Time</th>
                        <th>Patient</th>
                        <th>Doctor</th>
                        <th>Priority</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (mysqli_num_rows($appointments) === 0): ?>
                        <tr><td colspan="6">No appointments found.</td></tr>
                    <?php else: ?>
                        <?php while ($row = mysqli_fetch_assoc($appointments)): ?>
                        <?php
                            $status_class = 'badge-blue';
                            if ($row['status'] === 'Completed') {
                                $status_class = 'badge-green';
                            } elseif ($row['status'] === 'Cancelled') {
                                $status_class = 'badge-red';
                            } elseif ($row['status'] === 'Requested') {
                                $status_class = 'badge-yellow';
                            }
                        ?>
                        <tr>
                            <td>
                                <strong><?= h($row['appointment_date']) ?></strong><br>
                                <?= h($row['time_slot']) ?>
                            </td>
                            <td>
                                <?= h($row['full_name']) ?><br>
                                <small><?= h($row['patient_code']) ?> | <?= h($row['phone']) ?></small>
                            </td>
                            <td>
                                <?= h($row['doctor_name']) ?>
                                <?php if ($row['doctor_status'] === 'Unavailable' && $row['status'] === 'Scheduled'): ?>
                                    <br><span class="badge badge-red">Doctor Unavailable</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ((int) $row['is_emergency'] === 1): ?>
                                    <span class="badge badge-red">EMERGENCY</span>
                                <?php else: ?>
                                    <span class="badge badge-gray">Normal</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?= $status_class ?>"><?= h($row['status']) ?></span>
                            </td>
                            <td>
                                <?php if ($is_staff && $row['status'] === 'Requested'): ?>
                                    <form method="POST" style="display: inline;">
                                        <input type="hidden" name="action" value="approve">
                                        <input type="hidden" name="appointment_id" value="<?= (int) $row['id'] ?>">
                                        <button type="submit" class="btn btn-sm">Approve</button>
                                    </form>
                                <?php endif; ?>

                                <?php if ($is_staff && ($row['status'] === 'Scheduled' || $row['status'] === 'Requested')): ?>
                                    <a href="appointments.php?reschedule=<?= (int) $row['id'] ?>" class="btn btn-warning btn-sm">Change</a>
                                    <form method="POST" style="display: inline;" onsubmit="return confirm('Cancel this appointment?');">
                                        <input type="hidden" name="action" value="cancel">
                                        <input type="hidden" name="appointment_id" value="<?= (int) $row['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm">Cancel</button>
                                    </form>
                                <?php endif; ?>

                                <?php if (($is_staff || $role === 'doctor') && $row['status'] === 'Scheduled'): ?>
                                    <form method="POST" style="display: inline;">
                                        <input type="hidden" name="action" value="toggle_emergency">
                                        <input type="hidden" name="appointment_id" value="<?= (int) $row['id'] ?>">
                                        <input type="hidden" name="is_emergency" value="<?= ((int) $row['is_emergency'] === 1) ? 0 : 1 ?>">
                                        <button type="submit" class="btn btn-secondary btn-sm">
                                            <?= ((int) $row['is_emergency'] === 1) ? 'Normal' : 'Priority' ?>
                                        </button>
                                    </form>
                                <?php endif; ?>

                                <?php if ($role === 'doctor' && $row['status'] === 'Scheduled'): ?>
                                    <a href="consultations.php?appt_id=<?= (int) $row['id'] ?>" class="btn btn-sm">Write Rx</a>
                                <?php endif; ?>
                            </td>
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