<?php
date_default_timezone_set('Asia/Dhaka');

require_once __DIR__ . '/db.php';
if (file_exists(__DIR__ . '/auth.php')) {
    require_once __DIR__ . '/auth.php';
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

$sessRole = strtolower(trim((string) ($_SESSION['role'] ?? 'guest')));
if (in_array($sessRole, ['super_admin', 'administrator'], true)) {
    $sessRole = 'admin';
}

$roleHome = [
    'admin'         => 'dashboard.php',
    'doctor'        => 'appointments.php',
    'receptionist'  => 'appointments.php',
    'billing_staff' => 'billing.php',
    'lab_staff'     => 'lab_tests.php',
    'patient'       => 'index.php',
];

if (empty($_SESSION['user_id'])) {
    header('Location: login.php?msg=login_required');
    exit;
}

if ($sessRole !== 'admin') {
    if (function_exists('set_flash')) {
        set_flash('error', 'Admin access only.');
    }
    header('Location: ' . ($roleHome[$sessRole] ?? 'index.php'));
    exit;
}

if (!function_exists('h')) {
    function h($v): string {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}

function hira_table_exists(mysqli $conn, string $table): bool {
    $safe = mysqli_real_escape_string($conn, $table);
    $res = @mysqli_query($conn, "SHOW TABLES LIKE '{$safe}'");
    if (!$res) return false;
    $ok = mysqli_num_rows($res) > 0;
    mysqli_free_result($res);
    return $ok;
}

function hira_scalar_int(mysqli $conn, string $sql): int {
    $res = @mysqli_query($conn, $sql);
    if (!$res) return 0;
    $row = mysqli_fetch_row($res);
    mysqli_free_result($res);
    return $row ? (int) $row[0] : 0;
}

function hira_scalar_float(mysqli $conn, string $sql): float {
    $res = @mysqli_query($conn, $sql);
    if (!$res) return 0.0;
    $row = mysqli_fetch_row($res);
    mysqli_free_result($res);
    return $row ? (float) $row[0] : 0.0;
}

$totalUsers   = (isset($conn) && hira_table_exists($conn, 'users')) ? hira_scalar_int($conn, "SELECT COUNT(*) FROM users") : 0;
$totalDoctors = (isset($conn) && hira_table_exists($conn, 'doctors')) ? hira_scalar_int($conn, "SELECT COUNT(*) FROM doctors") : 0;
$labOrders    = (isset($conn) && hira_table_exists($conn, 'lab_orders')) ? hira_scalar_int($conn, "SELECT COUNT(*) FROM lab_orders") : 0;
$paidRevenue  = (isset($conn) && hira_table_exists($conn, 'lab_orders'))
    ? hira_scalar_float($conn, "SELECT COALESCE(SUM(total_amount), 0) FROM lab_orders WHERE LOWER(payment_status) = 'paid'")
    : 0.0;

$staffList = [];
if (isset($conn) && hira_table_exists($conn, 'users')) {
    $cols = [];
    $colRes = @mysqli_query($conn, "SHOW COLUMNS FROM users");
    if ($colRes) {
        while ($c = mysqli_fetch_assoc($colRes)) {
            $cols[strtolower((string) ($c['Field'] ?? ''))] = true;
        }
        mysqli_free_result($colRes);
    }
    $nameExpr = isset($cols['full_name']) && isset($cols['name'])
        ? "COALESCE(NULLIF(full_name,''), name)"
        : (isset($cols['full_name']) ? "full_name" : "name");
    $statusSel = isset($cols['status']) ? "status" : "'Active' AS status";

    $sqlS = "SELECT id, {$nameExpr} AS display_name, email, role, {$statusSel}
             FROM users
             WHERE LOWER(role) IN ('admin', 'doctor', 'receptionist', 'billing_staff', 'lab_staff')
             ORDER BY id DESC
             LIMIT 50";
    $resS = @mysqli_query($conn, $sqlS);
    if ($resS) {
        while ($row = mysqli_fetch_assoc($resS)) {
            $staffList[] = $row;
        }
        mysqli_free_result($resS);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Control Dashboard - HIRA General Hospital</title>
    <style>
        :root {
            --teal: #0d9488;
            --teal-dark: #0f766e;
            --slate: #081726;
            --bg: #eef4f6;
            --border: #e2e8f0;
        }
        * { box-sizing: border-box; font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; }
        body { margin: 0; background: var(--bg); color: #0f172a; }
        .topbar {
            background: var(--slate); color: #fff; padding: 14px 24px;
            display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;
        }
        .brand { font-weight: 800; font-size: 18px; color: #fff; text-decoration: none; }
        .nav { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .nav a {
            color: #e2e8f0; text-decoration: none; padding: 8px 13px;
            border-radius: 8px; font-weight: 600; font-size: 14px;
        }
        .nav a.active { background: var(--teal); color: #fff; }
        .nav a.logout { background: #b91c1c; color: #fff; }
        .admin-badge {
            background: #f59e0b; color: #0f172a; font-weight: 800;
            font-size: 11px; padding: 4px 8px; border-radius: 6px; letter-spacing: .5px;
        }
        .wrap { max-width: 1160px; margin: 28px auto; padding: 0 18px; }
        .panel {
            background: #fff; border: 1px solid var(--border); border-radius: 22px;
            padding: 28px; margin-bottom: 22px; box-shadow: 0 10px 28px rgba(15, 23, 42, .05);
        }
        h1 { margin: 0 0 20px; font-size: 32px; font-weight: 800; color: #0f172a; }
        .stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; }
        .stat { background: var(--slate); color: #fff; border-radius: 18px; padding: 20px 22px; }
        .stat small { display: block; color: #94a3b8; font-size: 13px; font-weight: 600; margin-bottom: 8px; }
        .stat strong { font-size: 28px; font-weight: 800; color: #2dd4bf; }
        .section-head {
            display: flex; justify-content: space-between; align-items: center;
            flex-wrap: wrap; gap: 12px; margin-bottom: 18px;
        }
        .section-head h2 { margin: 0; font-size: 24px; font-weight: 800; }
        .btn-add {
            background: var(--teal-dark); color: #fff; text-decoration: none;
            padding: 10px 16px; border-radius: 10px; font-weight: 700; font-size: 14px;
        }
        table { width: 100%; border-collapse: collapse; font-size: 14.5px; }
        th, td { text-align: left; padding: 14px 12px; border-bottom: 1px solid var(--border); }
        th { color: #334155; font-weight: 700; }
        .role-pill {
            background: #f1f5f9; color: #0f172a; padding: 5px 10px;
            border-radius: 8px; font-weight: 700; font-size: 13px; display: inline-block;
        }
        .st-active { color: #15803d; font-weight: 700; }
        .st-inactive { color: #b91c1c; font-weight: 700; }
        @media (max-width: 900px) { .stats { grid-template-columns: repeat(2, 1fr); } }
        @media (max-width: 560px) { .stats { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<div class="topbar">
    <a href="index.php" class="brand">+ HIRA General Hospital</a>
    <div class="nav">
        <a href="index.php">Home</a>
        <a href="doctors.php">Doctors</a>
        <a href="appointments.php">Appointments</a>
        <a href="lab_tests.php">Lab Tests</a>
        <a href="billing.php">Billing</a>
        <a href="dashboard.php" class="active">Dashboard</a>
        <span class="admin-badge">ADMIN</span>
        <a href="reports.php">Reports</a>
        <a href="admin_staff_payroll.php">Payroll</a>
        <a href="admin_users.php">Staff Accounts</a>
        <a href="logout.php" class="logout">Logout</a>
    </div>
</div>

<div class="wrap">
    <div class="panel">
        <h1>Admin Control Dashboard</h1>
        <div class="stats">
            <div class="stat"><small>Total Users</small><strong><?= number_format($totalUsers) ?></strong></div>
            <div class="stat"><small>Doctors</small><strong><?= number_format($totalDoctors) ?></strong></div>
            <div class="stat"><small>Lab Orders</small><strong><?= number_format($labOrders) ?></strong></div>
            <div class="stat"><small>Paid Revenue</small><strong><?= number_format($paidRevenue, 2) ?> BDT</strong></div>
        </div>
    </div>

    <div class="panel">
        <div class="section-head">
            <h2>Staff &amp; Doctor Accounts</h2>
            <a href="admin_users.php" class="btn-add">+ Add Staff / Doctor</a>
        </div>
        <div style="overflow-x:auto;">
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($staffList)): ?>
                    <tr><td colspan="5">No staff or doctor accounts found. Use "+ Add Staff / Doctor" to create one.</td></tr>
                <?php else: foreach ($staffList as $u): ?>
                    <?php $isAct = strcasecmp((string) ($u['status'] ?? 'Active'), 'Active') === 0; ?>
                    <tr>
                        <td>#<?= (int) $u['id'] ?></td>
                        <td><?= h($u['display_name'] ?? '-') ?></td>
                        <td><?= h($u['email'] ?? '-') ?></td>
                        <td><span class="role-pill"><?= h($u['role'] ?? 'staff') ?></span></td>
                        <td class="<?= $isAct ? 'st-active' : 'st-inactive' ?>"><?= h($u['status'] ?? 'Active') ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>
