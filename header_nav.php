<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

if (!function_exists('hira_nav_h')) {
    function hira_nav_h($v): string {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}

$hiraIsLoggedIn = !empty($_SESSION['user_id']);
$hiraUserId     = (int) ($_SESSION['user_id'] ?? 0);
$hiraRole       = strtolower(trim((string) ($_SESSION['role'] ?? 'guest')));
if ($hiraRole === 'super_admin') {
    $hiraRole = 'admin';
}

$hiraUserName = trim((string) (
    $_SESSION['full_name']
    ?? $_SESSION['name']
    ?? $_SESSION['patient_name']
    ?? $_SESSION['username']
    ?? $_SESSION['email']
    ?? ''
));

if ($hiraIsLoggedIn && $hiraUserName === '' && isset($conn) && ($conn instanceof mysqli)) {
    $chk = @mysqli_query($conn, "SHOW COLUMNS FROM users");
    if ($chk) {
        $cols = [];
        while ($c = mysqli_fetch_assoc($chk)) {
            $cols[] = strtolower((string) ($c['Field'] ?? ''));
        }
        mysqli_free_result($chk);
        $pick = [];
        foreach (['full_name', 'name', 'patient_name', 'username', 'email'] as $col) {
            if (in_array($col, $cols, true)) {
                $pick[] = "NULLIF(`{$col}`, '')";
            }
        }
        if (!empty($pick)) {
            $expr = 'COALESCE(' . implode(', ', $pick) . ') AS u_name';
            $st = @mysqli_prepare($conn, "SELECT {$expr} FROM users WHERE id = ? LIMIT 1");
            if ($st) {
                mysqli_stmt_bind_param($st, "i", $hiraUserId);
                mysqli_stmt_execute($st);
                $res = mysqli_stmt_get_result($st);
                if ($res && ($row = mysqli_fetch_assoc($res))) {
                    $hiraUserName = trim((string) ($row['u_name'] ?? ''));
                }
                mysqli_stmt_close($st);
            }
        }
    }
}

$hiraProfileLabel = $hiraUserName !== '' ? $hiraUserName : 'Profile';
$hiraActivePage   = basename((string) ($_SERVER['PHP_SELF'] ?? 'index.php'));
$hiraLabHref      = file_exists(__DIR__ . '/Lab_tests.php') ? 'Lab_tests.php' : 'lab_tests.php';
$hiraSymptomHref  = file_exists(__DIR__ . '/symptom_guide.php') ? 'symptom_guide.php' : 'symptom-guide.php';
?>
<style>
.hira-nav-wrap { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.hira-nav-wrap a {
    color:#334155;
    text-decoration:none;
    padding:8px 12px;
    border-radius:8px;
    font-weight:600;
    font-size:14px;
    display:inline-flex;
    align-items:center;
    gap:6px;
    white-space:nowrap;
}
.hira-nav-wrap a:hover, .hira-nav-wrap a.active { background:#f0fdfa; color:#0f766e; }
.hira-nav-wrap a.profile-pill {
    background:#ecfdf5;
    color:#065f46;
    border:1px solid #6ee7b7;
    font-weight:700;
    border-radius:999px;
    max-width:190px;
    overflow:hidden;
    text-overflow:ellipsis;
}
.hira-nav-wrap a.logout-btn { background:#dc2626; color:#fff; }
.hira-nav-wrap a.logout-btn:hover { background:#b91c1c; color:#fff; }
.hira-nav-wrap a.login-btn  { background:#0d9488; color:#fff; }
.hira-nav-wrap a.login-btn:hover { background:#0f766e; color:#fff; }
</style>
<nav class="hira-nav-wrap" aria-label="Primary Navigation">
    <a href="index.php" class="<?= $hiraActivePage === 'index.php' ? 'active' : '' ?>">Home</a>
    <a href="doctors.php" class="<?= $hiraActivePage === 'doctors.php' ? 'active' : '' ?>">Doctors</a>
    <a href="appointments.php" class="<?= $hiraActivePage === 'appointments.php' ? 'active' : '' ?>">Appointments</a>
    <a href="<?= hira_nav_h($hiraLabHref) ?>" class="<?= in_array($hiraActivePage, ['Lab_tests.php', 'lab_tests.php', 'billing.php'], true) ? 'active' : '' ?>">Lab Tests &amp; Bill</a>
    <a href="<?= hira_nav_h($hiraSymptomHref) ?>" class="<?= in_array($hiraActivePage, ['symptom_guide.php', 'symptom-guide.php'], true) ? 'active' : '' ?>">Symptom Guide (AI)</a>
    <?php if ($hiraIsLoggedIn): ?>
        <a href="patient_profile.php" class="profile-pill <?= $hiraActivePage === 'patient_profile.php' ? 'active' : '' ?>" title="Patient Profile">
            <?= hira_nav_h($hiraProfileLabel) ?>
        </a>
        <a href="dashboard.php" class="<?= $hiraActivePage === 'dashboard.php' ? 'active' : '' ?>">Dashboard</a>
        <?php if ($hiraRole === 'admin'): ?>
            <a href="reports.php" class="<?= $hiraActivePage === 'reports.php' ? 'active' : '' ?>">Reports</a>
        <?php endif; ?>
        <a href="logout.php" class="logout-btn">Logout</a>
    <?php else: ?>
        <a href="login.php" class="login-btn">Login</a>
    <?php endif; ?>
</nav>
