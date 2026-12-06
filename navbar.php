<?php
$current_page = basename($_SERVER['PHP_SELF']);
$user_role = $_SESSION['role'] ?? '';
$user_name = $_SESSION['full_name'] ?? '';

// Menu items and which roles can see each link
$nav_items = [
    ['file' => 'dashboard.php', 'label' => 'Dashboard', 'roles' => []],
    ['file' => 'patients.php', 'label' => 'Patients', 'roles' => ['admin', 'receptionist', 'doctor', 'lab_staff', 'billing_staff']],
    ['file' => 'doctors.php', 'label' => 'Doctors & Staff', 'roles' => ['admin']],
    ['file' => 'appointments.php', 'label' => 'Appointments', 'roles' => ['admin', 'receptionist', 'doctor', 'patient']],
    ['file' => 'consultations.php', 'label' => 'Prescriptions', 'roles' => ['admin', 'doctor', 'patient']],
    ['file' => 'lab_tests.php', 'label' => 'Lab Results', 'roles' => ['admin', 'lab_staff', 'doctor', 'patient']],
    ['file' => 'billing.php', 'label' => 'Billing', 'roles' => ['admin', 'billing_staff', 'patient']],
    ['file' => 'reports.php', 'label' => 'Reports', 'roles' => ['admin']],
];
?>
<nav class="navbar">
    <div class="nav-container">
        <a href="dashboard.php" class="nav-brand">HIRA Hospital</a>

        <div class="nav-links">
            <?php foreach ($nav_items as $item): ?>
                <?php if (empty($item['roles']) || in_array($user_role, $item['roles'], true)): ?>
                    <a href="<?= $item['file'] ?>" class="<?= ($current_page === $item['file']) ? 'active' : '' ?>">
                        <?= h($item['label']) ?>
                    </a>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>

        <div class="nav-user">
            <span><?= h($user_name) ?></span>
            <a href="logout.php" class="btn-logout">Logout</a>
        </div>
    </div>
</nav>