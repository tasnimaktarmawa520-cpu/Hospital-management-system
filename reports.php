<?php
require_once 'db.php';
require_roles(['admin']);

function get_count($conn, $sql) {
    if (!$conn) {
        return 0;
    }
    $res = mysqli_query($conn, $sql);
    if (!$res) {
        return 0;
    }
    $row = mysqli_fetch_row($res);
    mysqli_free_result($res);
    return $row ? (int) $row[0] : 0;
}

function get_sum($conn, $sql) {
    if (!$conn) {
        return 0.0;
    }
    $res = mysqli_query($conn, $sql);
    if (!$res) {
        return 0.0;
    }
    $row = mysqli_fetch_row($res);
    mysqli_free_result($res);
    return $row ? (float) $row[0] : 0.0;
}

if (isset($_GET['export']) && $conn) {
    $table = $_GET['export'];
    $allowed_tables = ['patients', 'appointments', 'bills', 'lab_results'];
    if (in_array($table, $allowed_tables, true)) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="hira_' . $table . '_' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        $res = mysqli_query($conn, "SELECT * FROM `$table` ORDER BY id ASC");
        if ($res) {
            $wrote_header = false;
            while ($row = mysqli_fetch_assoc($res)) {
                if (!$wrote_header) {
                    fputcsv($out, array_keys($row));
                    $wrote_header = true;
                }
                fputcsv($out, $row);
            }
            mysqli_free_result($res);
        }
        fclose($out);
        exit;
    }
}

$total_users    = get_count($conn, "SELECT COUNT(*) FROM users");
$total_doctors  = get_count($conn, "SELECT COUNT(*) FROM doctors");
$total_patients = get_count($conn, "SELECT COUNT(*) FROM patients");
$total_appts    = get_count($conn, "SELECT COUNT(*) FROM appointments");
$total_labs     = get_count($conn, "SELECT COUNT(*) FROM lab_results");

$billed_total   = get_sum($conn, "SELECT COALESCE(SUM(total_amount), 0) FROM bills");
$paid_total     = get_sum($conn, "SELECT COALESCE(SUM(paid_amount), 0) FROM bills");
$due_total      = get_sum($conn, "SELECT COALESCE(SUM(due_amount), 0) FROM bills");

$dept_data = [];
if ($conn) {
    $dRes = mysqli_query(
        $conn,
        "SELECT d.department,
                COUNT(a.id) AS total_appts,
                SUM(CASE WHEN a.status = 'Completed' THEN 1 ELSE 0 END) AS completed_cnt,
                SUM(CASE WHEN a.status = 'Cancelled' THEN 1 ELSE 0 END) AS cancelled_cnt
         FROM doctors d
         LEFT JOIN appointments a ON d.id = a.doctor_id
         GROUP BY d.department
         ORDER BY d.department ASC"
    );
    if ($dRes) {
        while ($row = mysqli_fetch_assoc($dRes)) {
            $dept_data[] = $row;
        }
        mysqli_free_result($dRes);
    }
}

$bill_data = [];
if ($conn) {
    $bRes = mysqli_query(
        $conn,
        "SELECT b.bill_no, p.full_name AS patient_name, p.patient_code, b.total_amount, b.paid_amount, b.due_amount, b.payment_status
         FROM bills b
         JOIN patients p ON b.patient_id = p.id
         ORDER BY b.id DESC LIMIT 15"
    );
    if ($bRes) {
        while ($row = mysqli_fetch_assoc($bRes)) {
            $bill_data[] = $row;
        }
        mysqli_free_result($bRes);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports &amp; Backup - HIRA Hospital</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<?php include 'navbar.php'; ?>

<div class="container">
    <div class="page-header">
        <h1>Hospital Reports &amp; Backup</h1>
        <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()">Print Report</button>
    </div>

    <?php show_flash(); ?>

    <div class="grid-4">
        <div class="stat-card">
            <div class="stat-label">Total Patients</div>
            <div class="stat-value"><?= $total_patients ?></div>
        </div>
        <div class="stat-card info">
            <div class="stat-label">Appointments</div>
            <div class="stat-value"><?= $total_appts ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Doctors / Users</div>
            <div class="stat-value"><?= $total_doctors ?> / <?= $total_users ?></div>
        </div>
        <div class="stat-card warn">
            <div class="stat-label">Lab Reports</div>
            <div class="stat-value"><?= $total_labs ?></div>
        </div>
    </div>

    <div class="grid-4" style="margin-top: 14px;">
        <div class="stat-card info">
            <div class="stat-label">Total Billed (BDT)</div>
            <div class="stat-value"><?= number_format($billed_total, 2) ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Total Collected (BDT)</div>
            <div class="stat-value"><?= number_format($paid_total, 2) ?></div>
        </div>
        <div class="stat-card danger">
            <div class="stat-label">Total Due (BDT)</div>
            <div class="stat-value"><?= number_format($due_total, 2) ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Collection Rate</div>
            <div class="stat-value">
                <?php
                $rate = ($billed_total > 0) ? (($paid_total / $billed_total) * 100) : 0;
                echo number_format($rate, 1) . '%';
                ?>
            </div>
        </div>
    </div>

    <div class="card">
        <h2>Export CSV Backup</h2>
        <div style="display:flex; flex-wrap:wrap; gap:10px;">
            <a href="reports.php?export=patients" class="btn btn-secondary btn-sm">Download Patients CSV</a>
            <a href="reports.php?export=appointments" class="btn btn-secondary btn-sm">Download Appointments CSV</a>
            <a href="reports.php?export=bills" class="btn btn-secondary btn-sm">Download Bills CSV</a>
            <a href="reports.php?export=lab_results" class="btn btn-secondary btn-sm">Download Lab Results CSV</a>
        </div>
    </div>

    <div class="card">
        <h2>Appointments by Department</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Department</th>
                        <th>Total Appointments</th>
                        <th>Completed</th>
                        <th>Cancelled</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($dept_data)): ?>
                        <tr><td colspan="4">No department data available.</td></tr>
                    <?php else: ?>
                        <?php foreach ($dept_data as $item): ?>
                            <tr>
                                <td><strong><?= h($item['department']) ?></strong></td>
                                <td><?= (int) ($item['total_appts'] ?? 0) ?></td>
                                <td><?= (int) ($item['completed_cnt'] ?? 0) ?></td>
                                <td><?= (int) ($item['cancelled_cnt'] ?? 0) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <h2>Recent Billing Summary</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Bill No</th>
                        <th>Patient</th>
                        <th>Total (BDT)</th>
                        <th>Paid (BDT)</th>
                        <th>Due (BDT)</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($bill_data)): ?>
                        <tr><td colspan="6">No billing records found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($bill_data as $bill): ?>
                            <tr>
                                <td><strong><?= h($bill['bill_no']) ?></strong></td>
                                <td><?= h($bill['patient_name']) ?> <small>(<?= h($bill['patient_code']) ?>)</small></td>
                                <td><?= number_format((float) $bill['total_amount'], 2) ?></td>
                                <td><?= number_format((float) $bill['paid_amount'], 2) ?></td>
                                <td><?= number_format((float) $bill['due_amount'], 2) ?></td>
                                <td><?= h($bill['payment_status']) ?></td>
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