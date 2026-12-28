<?php
if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}
$nav_logged = !empty($_SESSION['user_id']) && !empty($_SESSION['role']);
$current_page = basename($_SERVER['PHP_SELF'] ?? '');
?>
<style>
    .hira-nav {
        background: linear-gradient(135deg, #0f172a 0%, #0f766e 100%);
        color: #fff;
        padding: 0 24px;
        box-shadow: 0 4px 16px rgba(15, 23, 42, 0.12);
        position: sticky;
        top: 0;
        z-index: 1000;
    }
    .hira-nav-inner {
        max-width: 1120px;
        margin: 0 auto;
        min-height: 60px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        flex-wrap: wrap;
    }
    .hira-brand {
        display: inline-flex;
        align-items: center;
        gap: 10px;
        color: #fff;
        text-decoration: none;
        font-weight: 700;
        font-size: 16px;
        letter-spacing: 0.2px;
    }
    .hira-brand-badge {
        width: 28px;
        height: 28px;
        border-radius: 8px;
        background: #14b8a6;
        color: #042f2e;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-weight: 800;
        font-size: 18px;
    }
    .hira-links {
        display: flex;
        align-items: center;
        gap: 6px;
        flex-wrap: wrap;
    }
    .hira-links a {
        color: #e2e8f0;
        text-decoration: none;
        padding: 7px 12px;
        border-radius: 8px;
        font-size: 13.5px;
        font-weight: 600;
        transition: background 0.2s ease, color 0.2s ease;
    }
    .hira-links a:hover,
    .hira-links a.active {
        background: rgba(255, 255, 255, 0.14);
        color: #ffffff;
    }
    .hira-links a.hira-login-btn {
        background: #14b8a6;
        color: #042f2e;
        font-weight: 700;
        margin-left: 4px;
    }
    .hira-links a.hira-login-btn:hover {
        background: #2dd4bf;
    }
    .hira-links a.hira-logout-btn {
        background: #dc2626;
        color: #ffffff;
        font-weight: 700;
        margin-left: 4px;
    }
    .hira-links a.hira-logout-btn:hover {
        background: #b91c1c;
    }
</style>
<header class="hira-nav">
    <div class="hira-nav-inner">
        <a href="index.php" class="hira-brand">
            <span class="hira-brand-badge">+</span>
            <span>HIRA General Hospital</span>
        </a>
        <nav class="hira-links" aria-label="Primary Navigation">
            <a href="index.php" class="<?= $current_page === 'index.php' ? 'active' : '' ?>">Portal Home</a>
            <a href="doctors.php" class="<?= $current_page === 'doctors.php' ? 'active' : '' ?>">Doctors</a>
            <a href="appointments.php" class="<?= $current_page === 'appointments.php' ? 'active' : '' ?>">Appointments</a>
            <a href="lab_tests.php" class="<?= $current_page === 'lab_tests.php' ? 'active' : '' ?>">Lab Tests</a>
            <?php if ($nav_logged): ?>
                <a href="dashboard.php" class="<?= $current_page === 'dashboard.php' ? 'active' : '' ?>">Dashboard</a>
                <a href="logout.php" class="hira-logout-btn">Logout</a>
            <?php else: ?>
                <a href="login.php?msg=login_required" class="hira-login-btn">Login</a>
            <?php endif; ?>
        </nav>
    </div>
</header>
