<?php
// The including page must define: $member_name, $membership_category, and $current_page.
$current_page = $current_page ?? basename($_SERVER['PHP_SELF']);
?>
<aside class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <h2>Unique <span>Plus Gym</span></h2>
        <button class="close-btn" type="button" onclick="closeSidebar()" aria-label="Close menu">
            <i class="fa-solid fa-xmark"></i>
        </button>
    </div>

    <div class="member-profile">
        <div class="profile-icon"><i class="fa-solid fa-user"></i></div>
        <div class="profile-details">
            <h3><?= htmlspecialchars($member_name ?? '', ENT_QUOTES, 'UTF-8') ?></h3>
            <p><?= htmlspecialchars($membership_category ?? 'General', ENT_QUOTES, 'UTF-8') ?> Member</p>
        </div>
    </div>

    <nav class="menu-list" aria-label="Member navigation">
        <a href="member_subscription.php" class="menu-item <?= $current_page === 'member_subscription.php' ? 'active' : '' ?>">
            <i class="fa-solid fa-crown"></i><span>My Subscription</span>
        </a>
        <a href="member_payment.php" class="menu-item <?= $current_page === 'member_payment.php' ? 'active' : '' ?>">
            <i class="fa-solid fa-credit-card"></i><span>Payment</span>
        </a>
        <a href="member_checkin.php" class="menu-item <?= $current_page === 'member_checkin.php' ? 'active' : '' ?>">
            <i class="fa-solid fa-clock-rotate-left"></i><span>Check-in Record</span>
        </a>
        <a href="member_reminder.php" class="menu-item <?= $current_page === 'member_reminder.php' ? 'active' : '' ?>">
            <i class="fa-solid fa-bell"></i><span>Reminder</span>
        </a>
        <a href="member_equipment.php" class="menu-item <?= $current_page === 'member_equipment.php' ? 'active' : '' ?>">
            <i class="fa-solid fa-dumbbell"></i><span>Equipment</span>
        </a>
        <a href="member_exercise.php" class="menu-item <?= $current_page === 'member_exercise.php' ? 'active' : '' ?>">
            <i class="fa-solid fa-person-running"></i><span>Exercise Finder</span>
        </a>
    </nav>
</aside>
<div class="overlay" id="overlay" onclick="closeSidebar()"></div>
