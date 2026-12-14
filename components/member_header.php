<?php
// Shared Member header. The page must provide no additional variables.
?>
<header class="top-header">
    <button class="menu-btn" type="button" onclick="openSidebar()" aria-label="Open menu">
        <i class="fa-solid fa-bars"></i>
    </button>

    <div class="logo-title">Unique Plus Gym</div>

    <div class="header-actions">
        <button class="reminder-btn" type="button" onclick="window.location.href='member_reminder.php'" title="Reminder" aria-label="Reminder">
            <i class="fa-regular fa-bell"></i>
        </button>
        <button class="profile-btn" type="button" onclick="window.location.href='member_profile.php'" title="My Profile" aria-label="My Profile">
            <i class="fa-regular fa-user"></i>
        </button>
    </div>
</header>
