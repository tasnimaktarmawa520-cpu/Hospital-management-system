<?php
date_default_timezone_set('Asia/Dhaka');
require_once __DIR__ . '/auth.php';
require_roles(['admin']);

@mysqli_query($conn, "CREATE TABLE IF NOT EXISTS hospitals (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    address VARCHAR(255) NOT NULL DEFAULT '',
    phone VARCHAR(30) NOT NULL DEFAULT '',
    total_beds INT NOT NULL DEFAULT 150,
    icu_beds INT NOT NULL DEFAULT 20,
    general_beds INT NOT NULL DEFAULT 100,
    cabin_beds INT NOT NULL DEFAULT 30,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

foreach ([
    'total_beds'   => "ALTER TABLE hospitals ADD COLUMN total_beds INT NOT NULL DEFAULT 150",
    'icu_beds'     => "ALTER TABLE hospitals ADD COLUMN icu_beds INT NOT NULL DEFAULT 20",
    'general_beds' => "ALTER TABLE hospitals ADD COLUMN general_beds INT NOT NULL DEFAULT 100",
    'cabin_beds'   => "ALTER TABLE hospitals ADD COLUMN cabin_beds INT NOT NULL DEFAULT 30",
] as $col => $sql) {
    $chk = @mysqli_query($conn, "SHOW COLUMNS FROM hospitals LIKE '" . mysqli_real_escape_string($conn, $col) . "'");
    if ($chk && mysqli_num_rows($chk) === 0) {
        @mysqli_query($conn, $sql);
    }
    if ($chk) {
        mysqli_free_result($chk);
    }
}

@mysqli_query($conn, "INSERT IGNORE INTO hospitals (id, name, address, phone, total_beds, icu_beds, general_beds, cabin_beds)
    VALUES (1, 'HIRA General Hospital', 'Rajshahi, Bangladesh', '+880 1700-000000', 150, 20, 100, 30)");

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_beds'])) {
    require_db();
    $icu_beds     = max(0, (int) ($_POST['icu_beds'] ?? 0));
    $general_beds = max(0, (int) ($_POST['general_beds'] ?? 0));
    $cabin_beds   = max(0, (int) ($_POST['cabin_beds'] ?? 0));
    $total_input  = (int) ($_POST['total_beds'] ?? 0);
    $total_beds   = ($total_input > 0) ? $total_input : ($icu_beds + $general_beds + $cabin_beds);

    $stmt = mysqli_prepare(
        $conn,
        "UPDATE hospitals
         SET name = 'HIRA General Hospital',
             address = 'Rajshahi, Bangladesh',
             total_beds = ?,
             icu_beds = ?,
             general_beds = ?,
             cabin_beds = ?
         WHERE id = 1"
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, "iiii", $total_beds, $icu_beds, $general_beds, $cabin_beds);
        if (mysqli_stmt_execute($stmt)) {
            set_flash('success', "Updated: Total {$total_beds} Beds, {$icu_beds} ICU Beds.");
        } else {
            set_flash('error', 'Could not update beds: ' . mysqli_error($conn));
        }
        mysqli_stmt_close($stmt);
    }
    header('Location: admin_beds.php');
    exit;
}

$total_beds   = 150;
$icu_beds     = 20;
$general_beds = 100;
$cabin_beds   = 30;

$res = mysqli_query($conn, "SELECT total_beds, icu_beds, general_beds, cabin_beds FROM hospitals WHERE id = 1 LIMIT 1");
if ($res && ($row = mysqli_fetch_assoc($res))) {
    $total_beds   = (int) ($row['total_beds'] ?? 150);
    $icu_beds     = (int) ($row['icu_beds'] ?? 20);
    $general_beds = (int) ($row['general_beds'] ?? 100);
    $cabin_beds   = (int) ($row['cabin_beds'] ?? 30);
    mysqli_free_result($res);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage ICU &amp; Beds - HIRA General Hospital</title>
    <style>
        * { box-sizing: border-box; font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; }
        body { margin: 0; background: #f1f5f9; color: #1e293b; }
        .top-bar { background: #0f172a; color: #fff; padding: 12px 24px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
        .top-bar a { color: #e2e8f0; text-decoration: none; margin-left: 14px; font-size: 14px; font-weight: 600; }
        .top-bar a:hover { color: #2dd4bf; }
        .container { max-width: 820px; margin: 26px auto; padding: 0 16px; }
        .card { background: #fff; border-radius: 12px; padding: 22px; border: 1px solid #e2e8f0; box-shadow: 0 4px 14px rgba(15, 23, 42, 0.04); }
        .grid-2 { display: grid; grid-template-columns: repeat(2, 1fr); gap: 14px; }
        .form-group { margin-bottom: 14px; }
        .form-group label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 5px; color: #334155; }
        .form-group input { width: 100%; padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; }
        .btn { display: inline-block; padding: 9px 16px; border-radius: 8px; border: none; font-weight: 700; font-size: 14px; cursor: pointer; text-decoration: none; }
        .btn-primary { background: #0d9488; color: #fff; }
        .btn-primary:hover { background: #0f766e; }
        .btn-secondary { background: #475569; color: #fff; }
        .alert { padding: 10px 14px; border-radius: 8px; margin-bottom: 14px; font-weight: 600; font-size: 13.5px; }
        .alert-success { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
        @media (max-width: 640px) { .grid-2 { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<div class="top-bar">
    <strong>HIRA General Hospital &mdash; Rajshahi</strong>
    <div>
        <a href="index.php">Home</a>
        <a href="dashboard.php">Dashboard</a>
        <a href="doctors.php">Doctors</a>
        <a href="admin_staff_payroll.php">Staff &amp; Payroll</a>
        <a href="logout.php">Logout</a>
    </div>
</div>

<div class="container">
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; flex-wrap:wrap; gap:10px;">
        <h1 style="margin:0;">ICU &amp; Bed Capacity (Admin)</h1>
        <a href="index.php" class="btn btn-secondary">View on Home Page</a>
    </div>

    <?php show_flash(); ?>

    <div class="card">
        <form method="POST">
            <input type="hidden" name="save_beds" value="1">
            <div class="grid-2">
                <div class="form-group">
                    <label>ICU Beds *</label>
                    <input type="number" name="icu_beds" min="0" value="<?= (int) $icu_beds ?>" required>
                </div>
                <div class="form-group">
                    <label>Total Beds *</label>
                    <input type="number" name="total_beds" min="0" value="<?= (int) $total_beds ?>" required>
                </div>
                <div class="form-group">
                    <label>General Ward Beds</label>
                    <input type="number" name="general_beds" min="0" value="<?= (int) $general_beds ?>">
                </div>
                <div class="form-group">
                    <label>Private Cabin Beds</label>
                    <input type="number" name="cabin_beds" min="0" value="<?= (int) $cabin_beds ?>">
                </div>
            </div>
            <button type="submit" class="btn btn-primary">Save Bed &amp; ICU Counts</button>
        </form>
    </div>
</div>
</body>
</html>
