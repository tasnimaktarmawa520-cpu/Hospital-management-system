<?php
date_default_timezone_set('Asia/Dhaka');
require_once __DIR__ . '/auth.php';
require_admin('dashboard.php');

$notice = '';
$error  = '';

if (isset($conn) && ($conn instanceof mysqli)) {
    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS staff_payroll (
        id INT AUTO_INCREMENT PRIMARY KEY,
        staff_name VARCHAR(150) NOT NULL,
        designation VARCHAR(100) NOT NULL DEFAULT 'Staff',
        attendance_days INT NOT NULL DEFAULT 26,
        base_salary DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        bonus DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        deduction DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        net_salary DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        pay_status VARCHAR(30) NOT NULL DEFAULT 'Pending',
        pay_month VARCHAR(20) NOT NULL DEFAULT '',
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($conn) && ($conn instanceof mysqli)) {
    if (isset($_POST['save_staff_payroll'])) {
        $name   = trim((string) ($_POST['staff_name'] ?? ''));
        $role   = trim((string) ($_POST['designation'] ?? 'Staff'));
        $days   = max(0, min(31, (int) ($_POST['attendance_days'] ?? 26)));
        $base   = max(0, (float) ($_POST['base_salary'] ?? 0));
        $bonus  = max(0, (float) ($_POST['bonus'] ?? 0));
        $deduct = max(0, (float) ($_POST['deduction'] ?? 0));
        $month  = trim((string) ($_POST['pay_month'] ?? date('Y-m')));
        $status = in_array(($_POST['pay_status'] ?? 'Pending'), ['Pending', 'Paid'], true) ? $_POST['pay_status'] : 'Pending';

        $net = max(0, ($base + $bonus) - $deduct);

        if ($name === '') {
            $error = 'Staff name is required.';
        } else {
            $st = @mysqli_prepare($conn, "INSERT INTO staff_payroll (staff_name, designation, attendance_days, base_salary, bonus, deduction, net_salary, pay_status, pay_month) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            if ($st) {
                mysqli_stmt_bind_param($st, "ssiddddss", $name, $role, $days, $base, $bonus, $deduct, $net, $status, $month);
                if (mysqli_stmt_execute($st)) {
                    $notice = "Payroll record saved for {$name} (Net: " . number_format($net, 2) . " BDT).";
                } else {
                    $error = 'Could not save payroll record.';
                }
                mysqli_stmt_close($st);
            }
        }
    } elseif (isset($_POST['mark_payroll_paid'])) {
        $pid = (int) ($_POST['payroll_id'] ?? 0);
        if ($pid > 0) {
            $st = @mysqli_prepare($conn, "UPDATE staff_payroll SET pay_status = 'Paid' WHERE id = ?");
            if ($st) {
                mysqli_stmt_bind_param($st, "i", $pid);
                mysqli_stmt_execute($st);
                mysqli_stmt_close($st);
                $notice = "Payroll #{$pid} marked as Paid.";
            }
        }
    } elseif (isset($_POST['delete_payroll'])) {
        $pid = (int) ($_POST['payroll_id'] ?? 0);
        if ($pid > 0) {
            $st = @mysqli_prepare($conn, "DELETE FROM staff_payroll WHERE id = ?");
            if ($st) {
                mysqli_stmt_bind_param($st, "i", $pid);
                mysqli_stmt_execute($st);
                mysqli_stmt_close($st);
                $notice = "Payroll #{$pid} deleted.";
            }
        }
    }
}

$records = [];
$totals  = ['count' => 0, 'net' => 0.0, 'paid' => 0.0, 'pending' => 0.0];

if (isset($conn) && ($conn instanceof mysqli)) {
    $res = @mysqli_query($conn, "SELECT * FROM staff_payroll ORDER BY id DESC LIMIT 100");
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $records[] = $r;
        $net = (float) ($r['net_salary'] ?? 0);
        $totals['count']++;
        $totals['net'] += $net;
        if (strcasecmp((string) ($r['pay_status'] ?? ''), 'Paid') === 0) {
            $totals['paid'] += $net;
        } else {
            $totals['pending'] += $net;
        }
    }
    if ($res) mysqli_free_result($res);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Attendance &amp; Payroll (Admin) - HIRA General Hospital</title>
    <style>
        * { box-sizing:border-box; font-family:"Segoe UI",Tahoma,Geneva,Verdana,sans-serif; }
        body { margin:0; background:#eef4f6; color:#0f172a; }
        .topbar { background:#06283d; color:#fff; padding:14px 28px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; }
        .nav { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
        .nav a { color:#e2e8f0; text-decoration:none; padding:8px 13px; border-radius:8px; font-weight:600; font-size:14px; }
        .nav a.active { background:#0d9488; color:#fff; }
        .badge-admin { background:#f59e0b; color:#0f172a; padding:4px 10px; border-radius:999px; font-size:12px; font-weight:800; }
        .wrap { max-width:1180px; margin:24px auto; padding:0 18px; }
        .card { background:#fff; border:1px solid #e2e8f0; border-radius:16px; padding:22px; margin-bottom:18px; box-shadow:0 8px 24px rgba(15,23,42,.05); }
        .grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:12px; }
        label { display:block; font-size:13px; font-weight:700; margin-bottom:5px; color:#334155; }
        input, select { width:100%; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px; font-size:14px; background:#fff; }
        .btn { background:#0d9488; color:#fff; border:none; padding:10px 16px; border-radius:9px; font-weight:700; cursor:pointer; }
        .kpi-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:12px; margin-top:12px; }
        .kpi { background:#0f172a; color:#fff; border-radius:12px; padding:14px 16px; }
        .kpi span { font-size:12px; color:#94a3b8; display:block; }
        .kpi strong { font-size:20px; color:#5eead4; }
        table { width:100%; border-collapse:collapse; font-size:14px; margin-top:10px; }
        th, td { text-align:left; padding:10px; border-bottom:1px solid #e2e8f0; }
        .alert-ok { background:#dcfce7; color:#166534; padding:12px 16px; border-radius:10px; margin-bottom:14px; font-weight:700; }
        .alert-err { background:#fef2f2; color:#991b1b; padding:12px 16px; border-radius:10px; margin-bottom:14px; font-weight:700; }
    </style>
</head>
<body>
<div class="topbar">
    <a href="index.php" style="color:#fff;text-decoration:none;font-weight:800;font-size:18px;">+ HIRA General Hospital</a>
    <div class="nav">
        <a href="dashboard.php">Dashboard</a>
        <a href="doctors.php">Doctors</a>
        <a href="appointments.php">Appointments</a>
        <a href="lab_tests.php">Lab Tests</a>
        <a href="billing.php">Billing</a>
        <a href="reports.php">Reports</a>
        <span class="badge-admin">ADMIN</span>
        <a href="admin_staff_payroll.php" class="active">Payroll</a>
        <a href="logout.php" style="background:#dc2626;color:#fff;">Logout</a>
    </div>
</div>

<div class="wrap">
    <?php if ($notice !== ''): ?><div class="alert-ok"><?= h($notice) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert-err"><?= h($error) ?></div><?php endif; ?>

    <div class="card">
        <h1 style="margin:0;">Staff Attendance &amp; Payroll Desk</h1>
        <div class="kpi-grid">
            <div class="kpi"><span>Staff Entries</span><strong><?= (int) $totals['count'] ?></strong></div>
            <div class="kpi"><span>Total Net Payroll</span><strong><?= number_format($totals['net'], 2) ?> BDT</strong></div>
            <div class="kpi"><span>Paid</span><strong style="color:#4ade80;"><?= number_format($totals['paid'], 2) ?> BDT</strong></div>
            <div class="kpi"><span>Pending</span><strong style="color:#fbbf24;"><?= number_format($totals['pending'], 2) ?> BDT</strong></div>
        </div>
    </div>

    <div class="card">
        <h2 style="margin:0 0 12px;">Add Attendance &amp; Salary</h2>
        <form method="POST">
            <div class="grid">
                <div><label>Staff Name *</label><input type="text" name="staff_name" required></div>
                <div><label>Designation</label><input type="text" name="designation" value="Nurse / Lab Staff"></div>
                <div><label>Present Days</label><input type="number" name="attendance_days" value="26" min="0" max="31"></div>
                <div><label>Base Salary (BDT)</label><input type="number" step="0.01" name="base_salary" value="18000"></div>
                <div><label>Bonus (BDT)</label><input type="number" step="0.01" name="bonus" value="0"></div>
                <div><label>Deduction (BDT)</label><input type="number" step="0.01" name="deduction" value="0"></div>
                <div><label>Month</label><input type="text" name="pay_month" value="<?= h(date('Y-m')) ?>"></div>
                <div>
                    <label>Status</label>
                    <select name="pay_status">
                        <option value="Pending">Pending</option>
                        <option value="Paid">Paid</option>
                    </select>
                </div>
            </div>
            <button type="submit" name="save_staff_payroll" class="btn" style="margin-top:14px;">Save Payroll</button>
        </form>
    </div>

    <div class="card">
        <h2 style="margin:0;">Payroll Records (<?= count($records) ?>)</h2>
        <div style="overflow-x:auto;">
            <table>
                <thead>
                    <tr><th>ID</th><th>Staff</th><th>Role</th><th>Days</th><th>Month</th><th>Net Salary</th><th>Status</th><th>Actions</th></tr>
                </thead>
                <tbody>
                <?php if (empty($records)): ?>
                    <tr><td colspan="8">No payroll records yet.</td></tr>
                <?php else: foreach ($records as $r): ?>
                    <?php $pid = (int) $r['id']; $isPaid = strcasecmp((string) $r['pay_status'], 'Paid') === 0; ?>
                    <tr>
                        <td>#<?= $pid ?></td>
                        <td><strong><?= h($r['staff_name']) ?></strong></td>
                        <td><?= h($r['designation']) ?></td>
                        <td><?= (int) $r['attendance_days'] ?></td>
                        <td><?= h($r['pay_month']) ?></td>
                        <td><strong><?= number_format((float) $r['net_salary'], 2) ?> BDT</strong></td>
                        <td><?= h($r['pay_status']) ?></td>
                        <td style="display:flex;gap:6px;">
                            <?php if (!$isPaid): ?>
                                <form method="POST" style="margin:0;">
                                    <input type="hidden" name="payroll_id" value="<?= $pid ?>">
                                    <button type="submit" name="mark_payroll_paid" class="btn" style="background:#16a34a;padding:6px 10px;">Mark Paid</button>
                                </form>
                            <?php endif; ?>
                            <form method="POST" style="margin:0;" onsubmit="return confirm('Delete payroll #<?= $pid ?>?');">
                                <input type="hidden" name="payroll_id" value="<?= $pid ?>">
                                <button type="submit" name="delete_payroll" class="btn" style="background:#dc2626;padding:6px 10px;">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>
