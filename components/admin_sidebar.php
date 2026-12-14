<?php
$currentAdminPage = basename($_SERVER['PHP_SELF'] ?? '');
$adminNavItems = [
    ['dashboard.php', 'Dashboard'],
    ['members.php', 'Members'],
    ['subscription.php', 'Subscription'],
    ['payment.php', 'Payments'],
    ['reminder.php', 'Reminder'],
    ['qr_checkin.php', 'QR Check-in'],
    ['student_verification.php', 'Student Verification'],
    ['walk_ins.php', 'Walk-in / Non-Member'],
    ['equipment.php', 'Equipment'],
    ['exercise.php', 'Exercise'],
];
?>
<aside class="sidebar">
    <div class="logo-area">
        <img src="gym_photo/logo.png" alt="Uniques Plus Gym Logo">
    </div>
    <nav class="admin-navigation" aria-label="Admin navigation">
        <?php foreach ($adminNavItems as [$href, $label]): ?>
            <a href="<?= htmlspecialchars($href, ENT_QUOTES) ?>" class="<?= $currentAdminPage === $href ? 'active' : '' ?>" <?= $currentAdminPage === $href ? 'aria-current="page"' : '' ?>><?= htmlspecialchars($label) ?></a>
        <?php endforeach; ?>
    </nav>
</aside>
