<?php
require_once __DIR__ . '/auth.php';
require_roles(['admin']);

$admin_id = (int)($_SESSION['user_id'] ?? 0);

mysqli_query($conn, "CREATE TABLE IF NOT EXISTS staff_attendance (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    attendance_date DATE NOT NULL,
    check_in_time TIME NULL,
    check_out_time TIME NULL,
    status ENUM('Present', 'Late', 'Absent', 'Leave') NOT NULL DEFAULT 'Present',
    note VARCHAR(255) DEFAULT '',
    marked_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_user_date (user_id, attendance_date),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_attendance') {
        $staff_id  = (int)($_POST['user_id'] ?? 0);
        $att_date  = trim($_POST['attendance_date'] ?? date('Y-m-d'));
        $check_in  = trim($_POST['check_in_time'] ?? '');
        $check_out = trim($_POST['check_out_time'] ?? '');
        $status    = trim($_POST['status'] ?? 'Present');
        $note      = trim($_POST['note'] ?? '');

        $allowed_status = ['Present', 'Late', 'Absent', 'Leave'];
        if (!in_array($status, $allowed_status, true)) {
            $status = 'Present';
        }

        if ($staff_id <= 0 || $att_date === '') {
            set_flash('error', 'Please select a staff member and date.');
            header('Location: admin_attendance.php');
            exit;
        }

        $check_in_val  = ($check_in !== '') ? $check_in : null;
        $check_out_val = ($check_out !== '') ? $check_out : null;

        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO staff_attendance (user_id, attendance_date, check_in_time, check_out_time, status, note, marked_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                check_in_time = VALUES(check_in_time),
                check_out_time = VALUES(check_out_time),
                status = VALUES(status),
                note = VALUES(note),
                marked_by = VALUES(marked_by)"
        );

        if ($stmt) {
            mysqli_stmt_bind_param($stmt, "isssssi", $staff_id, $att_date, $check_in_val, $check_out_val, $status, $note, $admin_id);
            if (mysqli_stmt_execute($stmt)) {
                set_flash('success', 'Attendance saved successfully.');
            } else {
                set_flash('error', 'Could not save attendance.');
            }
            mysqli_stmt_close($stmt);
        } else {
            set_flash('error', 'Database query error.');
        }

        header('Location: admin_attendance.php?date=' . urlencode($att_date));
        exit;
    }

    if ($action === 'checkout_now') {
        $att_id = (int)($_POST['att_id'] ?? 0);
        if ($att_id > 0) {
            $stmt = mysqli_prepare($conn, "UPDATE staff_attendance SET check_out_time = CURTIME() WHERE id = ?");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, "i", $att_id);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                set_flash('success', 'Check-out time recorded.');
            }
        }
        header('Location: admin_attendance.php');
        exit;
    }
}

$filter_date   = trim($_GET['date'] ?? date('Y-m-d'));
$filter_staff  = (int)($_GET['staff_id'] ?? 0);
$filter_status = trim($_GET['status'] ?? '');
$show_all      = isset($_GET['all']) && $_GET['all'] === '1';

$staff_list = [];
$staff_res = mysqli_query($conn, "SELECT id, full_name, role, email, phone FROM users WHERE role != 'patient' ORDER BY role ASC, full_name ASC");
if ($staff_res) {
    while ($row = mysqli_fetch_assoc($staff_res)) {
        $staff_list[] = $row;
    }
}

$sql = "SELECT a.*, u.full_name, u.role, u.phone, m.full_name AS marked_by_name
        FROM staff_attendance a
        JOIN users u ON a.user_id = u.id
        LEFT JOIN users m ON a.marked_by = m.id
        WHERE 1=1";
$types = '';
$params = [];

if (!$show_all && $filter_date !== '') {
    $sql .= " AND a.attendance_date = ?";
    $types .= 's';
    $params[] = $filter_date;
}

if ($filter_staff > 0) {
    $sql .= " AND a.user_id = ?";
    $types .= 'i';
    $params[] = $filter_staff;
}

if ($filter_status !== '' && in_array($filter_status, ['Present', 'Late', 'Absent', 'Leave'], true)) {
    $sql .= " AND a.status = ?";
    $types .= 's';
    $params[] = $filter_status;
}

$sql .= " ORDER BY a.attendance_date DESC, a.check_in_time ASC, u.full_name ASC";

$logs = [];
$stmt = mysqli_prepare($conn, $sql);
if ($stmt) {
    if ($types !== '') {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $logs[] = $row;
        }
    }
    mysqli_stmt_close($stmt);
}

$summary = ['Present' => 0, 'Late' => 0, 'Absent' => 0, 'Leave' => 0];
foreach ($logs as $l) {
    if (isset($summary[$l['status']])) {
        $summary[$l['status']]++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Attendance Log - HIRA General Hospital</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; }
        body { background: #f8fafc; color: #1e293b; line-height: 1.5; }
        .navbar {
            background: #ffffff; border-bottom: 1px solid #e2e8f0; padding: 14px 6%;
            display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 14px;
        }
        .brand-box { display: flex; align-items: center; gap: 10px; text-decoration: none; color: #0f172a; font-weight: 700; font-size: 20px; }
        .brand-icon {
            width: 34px; height: 34px; border-radius: 8px; background: #0d9488; color: #fff;
            display: inline-flex; align-items: center; justify-content: center; font-weight: 800; font-size: 18px;
        }
        .nav-links { display: flex; gap: 18px; list-style: none; flex-wrap: wrap; }
        .nav-links a { text-decoration: none; color: #334155; font-weight: 500; font-size: 14.5px; }
        .nav-links a:hover, .nav-links a.active { color: #0d9488; font-weight: 600; }

        .container { max-width: 1160px; margin: 28px auto; padding: 0 20px; }
        .page-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px; }
        .page-head h1 { font-size: 25px; color: #0f172a; }

        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 14px; margin-bottom: 22px; }
        .stat-card {
            background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px;
            box-shadow: 0 4px 10px rgba(15, 23, 42, 0.04);
        }
        .stat-label { font-size: 13px; color: #64748b; font-weight: 600; }
        .stat-value { font-size: 26px; font-weight: 800; margin-top: 4px; color: #0f172a; }
        .stat-present .stat-value { color: #16a34a; }
        .stat-late .stat-value { color: #d97706; }
        .stat-absent .stat-value { color: #dc2626; }
        .stat-leave .stat-value { color: #2563eb; }

        .card {
            background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 20px;
            margin-bottom: 22px; box-shadow: 0 4px 12px rgba(15, 23, 42, 0.04);
        }
        .card h2 { font-size: 18px; color: #0f172a; margin-bottom: 14px; }

        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; align-items: end; }
        .form-group label { display: block; font-size: 13px; font-weight: 600; color: #334155; margin-bottom: 5px; }
        .form-group input, .form-group select {
            width: 100%; padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 8px;
            font-size: 14px; background: #fff; color: #0f172a;
        }
        .btn {
            background: #0d9488; color: #fff; border: none; padding: 9px 16px; border-radius: 8px;
            font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block;
        }
        .btn:hover { background: #0f766e; }
        .btn-secondary { background: #e2e8f0; color: #1e293b; }
        .btn-secondary:hover { background: #cbd5e1; }
        .btn-sm { padding: 5px 10px; font-size: 12.5px; }

        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th, td { text-align: left; padding: 11px 12px; border-bottom: 1px solid #e2e8f0; }
        th { background: #f1f5f9; color: #334155; font-weight: 700; white-space: nowrap; }

        .badge { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; }
        .badge-green { background: #dcfce7; color: #166534; }
        .badge-yellow { background: #fef3c7; color: #92400e; }
        .badge-red { background: #fee2e2; color: #991b1b; }
        .badge-blue { background: #dbeafe; color: #1e40af; }
        .badge-gray { background: #f1f5f9; color: #475569; }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="dashboard.php" class="brand-box">
        <span class="brand-icon">+</span>
        <span>HIRA Admin</span>
    </a>
    <ul class="nav-links">
        <li><a href="dashboard.php">Dashboard</a></li>
        <li><a href="appointments.php">Appointments</a></li>
        <li><a href="doctors.php">Doctors</a></li>
        <li><a href="admin_attendance.php" class="active">Attendance</a></li>
        <li><a href="logout.php">Logout</a></li>
    </ul>
</nav>

<div class="container">
    <div class="page-head">
        <h1>Staff Attendance Log</h1>
        <span class="badge badge-blue">Admin View</span>
    </div>

    <?php show_flash(); ?>

    <div class="stats-grid">
        <div class="stat-card stat-present">
            <div class="stat-label">Present</div>
            <div class="stat-value"><?= $summary['Present'] ?></div>
        </div>
        <div class="stat-card stat-late">
            <div class="stat-label">Late</div>
            <div class="stat-value"><?= $summary['Late'] ?></div>
        </div>
        <div class="stat-card stat-absent">
            <div class="stat-label">Absent</div>
            <div class="stat-value"><?= $summary['Absent'] ?></div>
        </div>
        <div class="stat-card stat-leave">
            <div class="stat-label">On Leave</div>
            <div class="stat-value"><?= $summary['Leave'] ?></div>
        </div>
    </div>

    <div class="card">
        <h2>Mark / Update Staff Attendance</h2>
        <form method="POST">
            <input type="hidden" name="action" value="save_attendance">
            <div class="form-grid">
                <div class="form-group">
                    <label>Staff Member *</label>
                    <select name="user_id" required>
                        <option value="">Select Staff / Doctor</option>
                        <?php foreach ($staff_list as $s): ?>
                            <option value="<?= (int)$s['id'] ?>">
                                <?= h($s['full_name']) ?> (<?= h(role_label($s['role'])) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label>Date *</label>
                    <input type="date" name="attendance_date" value="<?= h($filter_date ?: date('Y-m-d')) ?>" required>
                </div>

                <div class="form-group">
                    <label>Check-in Time</label>
                    <input type="time" name="check_in_time" value="<?= date('H:i') ?>">
                </div>

                <div class="form-group">
                    <label>Check-out Time</label>
                    <input type="time" name="check_out_time">
                </div>

                <div class="form-group">
                    <label>Status *</label>
                    <select name="status" required>
                        <option value="Present">Present</option>
                        <option value="Late">Late</option>
                        <option value="Absent">Absent</option>
                        <option value="Leave">Leave</option>
                    </select>
                </div>

                <div class="form-group">
                    <label>Note</label>
                    <input type="text" name="note" placeholder="Optional remark">
                </div>

                <div>
                    <button type="submit" class="btn">Save Attendance</button>
                </div>
            </div>
        </form>
    </div>

    <div class="card">
        <div class="page-head" style="margin-bottom: 14px;">
            <h2 style="margin:0;">Attendance Records</h2>
            <form method="GET" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                <input type="date" name="date" value="<?= h($filter_date) ?>" style="padding:7px 10px;border:1px solid #cbd5e1;border-radius:6px;">
                <select name="staff_id" style="padding:7px 10px;border:1px solid #cbd5e1;border-radius:6px;">
                    <option value="0">All Staff</option>
                    <?php foreach ($staff_list as $s): ?>
                        <option value="<?= (int)$s['id'] ?>" <?= ($filter_staff === (int)$s['id']) ? 'selected' : '' ?>>
                            <?= h($s['full_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <select name="status" style="padding:7px 10px;border:1px solid #cbd5e1;border-radius:6px;">
                    <option value="">All Status</option>
                    <option value="Present" <?= ($filter_status === 'Present') ? 'selected' : '' ?>>Present</option>
                    <option value="Late" <?= ($filter_status === 'Late') ? 'selected' : '' ?>>Late</option>
                    <option value="Absent" <?= ($filter_status === 'Absent') ? 'selected' : '' ?>>Absent</option>
                    <option value="Leave" <?= ($filter_status === 'Leave') ? 'selected' : '' ?>>Leave</option>
                </select>
                <button type="submit" class="btn btn-sm">Filter</button>
                <a href="admin_attendance.php?all=1" class="btn btn-secondary btn-sm">Show All Dates</a>
            </form>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Staff Name</th>
                        <th>Role</th>
                        <th>Check-in</th>
                        <th>Check-out</th>
                        <th>Status</th>
                        <th>Note</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs)): ?>
                        <tr>
                            <td colspan="8" style="text-align:center;color:#64748b;padding:20px;">
                                No attendance records found for this filter.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($logs as $row): ?>
                            <?php
                                $badgeClass = 'badge-gray';
                                if ($row['status'] === 'Present') $badgeClass = 'badge-green';
                                elseif ($row['status'] === 'Late') $badgeClass = 'badge-yellow';
                                elseif ($row['status'] === 'Absent') $badgeClass = 'badge-red';
                                elseif ($row['status'] === 'Leave') $badgeClass = 'badge-blue';

                                $inTime  = $row['check_in_time'] ? date('h:i A', strtotime($row['check_in_time'])) : '—';
                                $outTime = $row['check_out_time'] ? date('h:i A', strtotime($row['check_out_time'])) : '—';
                            ?>
                            <tr>
                                <td><strong><?= h($row['attendance_date']) ?></strong></td>
                                <td>
                                    <?= h($row['full_name']) ?><br>
                                    <small style="color:#64748b;"><?= h($row['phone'] ?? '') ?></small>
                                </td>
                                <td><?= h(role_label($row['role'])) ?></td>
                                <td><?= h($inTime) ?></td>
                                <td><?= h($outTime) ?></td>
                                <td><span class="badge <?= $badgeClass ?>"><?= h($row['status']) ?></span></td>
                                <td><?= h($row['note'] ?? '') ?></td>
                                <td>
                                    <?php if (!$row['check_out_time'] && in_array($row['status'], ['Present', 'Late'], true)): ?>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="action" value="checkout_now">
                                            <input type="hidden" name="att_id" value="<?= (int)$row['id'] ?>">
                                            <button type="submit" class="btn btn-secondary btn-sm">Check Out Now</button>
                                        </form>
                                    <?php else: ?>
                                        <span style="color:#94a3b8;font-size:12.5px;">Done</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

</body>
</html>
