<?php
session_start();
include("connection.php");

mysqli_report(MYSQLI_REPORT_OFF);

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = (int) $_SESSION['user_id'];
$success_message = $_SESSION['profile_success'] ?? '';
unset($_SESSION['profile_success']);
$error_message = "";
$edit_mode = isset($_GET['edit']) && $_GET['edit'] === '1';

/* CSRF protection */
if (empty($_SESSION['profile_csrf'])) {
    $_SESSION['profile_csrf'] = bin2hex(random_bytes(32));
}

/* GET USER INFORMATION */
$stmt = mysqli_prepare(
    $conn,
    "SELECT id, fullname, email, role, nric, phone, gender, employee_id
     FROM users WHERE id = ? LIMIT 1"
);

if (!$stmt) {
    die("Unable to load profile. Please check your database columns.");
}

mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$user = mysqli_fetch_assoc($result);
mysqli_stmt_close($stmt);

if (!$user) {
    session_destroy();
    header("Location: login.php");
    exit();
}

$actual_role = strtolower(trim($user['role'] ?? ''));
if ($actual_role === 'member') {
    header('Location: member_profile.php');
    exit();
}
if (!in_array($actual_role, ['admin', 'owner'], true)) {
    http_response_code(403);
    exit('Access denied.');
}

/* HANDLE FORM SUBMISSION */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $edit_mode = true;

    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['profile_csrf'], $token)
    ) {

        $error_message = "Invalid request. Please refresh the page.";

    } else {

        $fullname = (is_string($_POST['fullname'] ?? null) ? trim($_POST['fullname']) : '');
        $email = (is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '');
        $nric = (is_string($_POST['nric'] ?? null) ? trim($_POST['nric']) : '');
        $phone = (is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '');
        $gender = (is_string($_POST['gender'] ?? null) ? trim($_POST['gender']) : '');

        // Keep submitted values in the form if validation fails.
        $user['fullname'] = $fullname;
        $user['email'] = $email;
        $user['nric'] = $nric;
        $user['phone'] = $phone;
        $user['gender'] = $gender;

        if ($fullname === '' || $email === '') {
            $error_message = "Full Name and Email are required.";

        } elseif (mb_strlen($fullname) > 100) {
            $error_message = "Full Name cannot exceed 100 characters.";

        } elseif (
            mb_strlen($email) > 100 ||
            !filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            $error_message = "Please enter a valid email address.";

        } elseif ($nric !== '' && !preg_match('/^[0-9]{12}$/D', $nric)) {
            $error_message = 'NRIC must contain exactly 12 digits.';

        } elseif ($phone !== '' && (mb_strlen($phone) > 20 || !preg_match('/^(?:01|\+601)[0-9][ -]?[0-9]{7,8}$/D', $phone))) {
            $error_message = "Please enter a valid Malaysian mobile number.";

        } elseif (
            $gender !== '' &&
            !in_array($gender, ['Male', 'Female', 'Other'], true)
        ) {
            $error_message = "Please select a valid gender.";

        } else {

            // Check whether the email belongs to another account.
            $check = mysqli_prepare(
                $conn,
                "SELECT id FROM users
                 WHERE email = ? AND id != ? LIMIT 1"
            );

            if (!$check) {
                $error_message = 'Unable to validate email. Please try again.';
            } else {
                mysqli_stmt_bind_param($check, "si", $email, $user_id);
                $checked = mysqli_stmt_execute($check);
                $duplicate = $checked ? mysqli_stmt_get_result($check) : false;
                $email_exists = $duplicate && mysqli_num_rows($duplicate) > 0;
                mysqli_stmt_close($check);

                if (!$duplicate) {
                    $error_message = "Unable to validate email. Please try again.";
                } elseif ($email_exists) {
                    $error_message =
                        "This email is already being used by another account.";

                } else {

                    $update = mysqli_prepare(
                        $conn,
                        "UPDATE users
                     SET fullname = ?, email = ?, nric = ?,
                         phone = ?, gender = ?
                     WHERE id = ?"
                    );

                    if ($update) {
                        mysqli_stmt_bind_param(
                            $update,
                            "sssssi",
                            $fullname,
                            $email,
                            $nric,
                            $phone,
                            $gender,
                            $user_id
                        );

                        if (mysqli_stmt_execute($update)) {

                            $_SESSION['fullname'] = $fullname;
                            $_SESSION['email'] = $email;
                            $_SESSION['profile_csrf'] = bin2hex(random_bytes(32));
                            $_SESSION['profile_success'] = 'Your profile has been updated successfully.';
                            header('Location: profile.php');
                            exit();

                        } else {
                            $error_message =
                                "Unable to save your profile. Please try again.";
                        }

                        mysqli_stmt_close($update);

                    } else {
                        $error_message =
                            "Unable to prepare the update. Please check your database.";
                    }
                }
            }
        }
    }

}

/* DISPLAY VALUES */
$fullname = $user['fullname'] ?? '';
$email = $user['email'] ?? '';
$phone = $user['phone'] ?? '';
$nric = $user['nric'] ?? '';
$gender = $user['gender'] ?? '';
$role = $user['role'] ?? 'admin';

$employee_id = $user['employee_id'] ?? '';

if ($employee_id === '') {
    $prefix = strtolower($role) === 'admin' ? 'ADM' : 'STF';
    $employee_id = $prefix . str_pad((string) $user_id, 3, '0', STR_PAD_LEFT);
}

$display_name = $fullname !== '' ? $fullname : 'Admin';

function e($value)
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
?>

<!DOCTYPE html>
<html lang="ms">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Uniques Plus Gym - Profile</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link rel="stylesheet" href="assets/css/admin.css">
</head>

<body>

    <body class="admin-profile-page">
        <?php require_once __DIR__ . '/components/admin_sidebar.php'; ?>

        <main class="main">
            <?php $pageTitle = 'Profile';
            require_once __DIR__ . '/components/admin_header.php'; ?>

            <div class="profile-utility-row">
                <a href="logout.php" class="logout-icon-btn" title="Logout" id="logoutLink" aria-label="Logout">
                    <svg viewBox="0 0 24 24" aria-hidden="true">
                        <path
                            d="M14.08 15.59L16.66 13H7v-2h9.66l-2.58-2.59L15.5 7l5 5-5 5-1.42-1.41M19 3a2 2 0 0 1 2 2v2h-2V5H5v14h14v-2h2v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h14z" />
                    </svg>
                    <span>Logout</span>
                </a>
            </div>
            <?php if ($success_message !== ''): ?>
                <div class="message success">
                    <?php echo e($success_message); ?>
                </div>
            <?php endif; ?>

            <?php if ($error_message !== ''): ?>
                <div class="message error">
                    <?php echo e($error_message); ?>
                </div>
            <?php endif; ?>

            <!-- MAIN PROFILE CARD - ORIGINAL LAYOUT -->
            <div class="card-figma">
                <div class="profile-main-info">

                    <div class="avatar-area">
                        <div class="avatar-circle">
                            <svg viewBox="0 0 24 24">
                                <path
                                    d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 4c1.93 0 3.5 1.57 3.5 3.5S13.93 13 12 13s-3.5-1.57-3.5-3.5S10.07 6 12 6zm0 14c-2.03 0-4.43-.82-6.14-2.88C7.55 15.8 10.15 15 12 15s4.45.8 6.14 2.12C16.43 19.18 14.03 20 12 20z" />
                            </svg>
                        </div>
                    </div>

                    <div class="primary-details">
                        <h2><?php echo e($display_name); ?></h2>
                        <div class="staff-tag"><?php echo e(ucfirst($role)); ?></div>
                        <div class="status-badge">Active</div>

                        <div class="meta-row">

                            <div class="meta-item">
                                <svg viewBox="0 0 24 24">
                                    <path
                                        d="M20 4H4c-1.1 0-1.99.9-1.99 2L2 18c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 4l-8 5-8-5V6l8 5 8-5v2z" />
                                </svg>
                                <span><?php echo e($email ?: 'Not provided'); ?></span>
                            </div>

                            <div class="meta-item">
                                <svg viewBox="0 0 24 24">
                                    <path
                                        d="M6.62 10.79a15.15 15.15 0 0 0 6.59 6.59l2.2-2.2c.27-.27.67-.36 1.02-.24 1.12.37 2.33.57 3.57.57.55 0 1 .45 1 1V20c0 .55-.45 1-1 1-9.39 0-17-7.61-17-17 0-.55.45-1 1-1h3.5c.55 0 1 .45 1 1 0 1.25.2 2.45.57 3.57.11.35.03.74-.25 1.02l-2.2 2.2z" />
                                </svg>
                                <span><?php echo e($phone ?: 'Not provided'); ?></span>
                            </div>

                            <div class="meta-item">
                                <svg viewBox="0 0 24 24">
                                    <path
                                        d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5s1.12-2.5 2.5-2.5 2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5z" />
                                </svg>
                                <span>Employee ID: <?php echo e($employee_id); ?></span>
                            </div>

                        </div>
                    </div>

                    <div class="vertical-divider"></div>

                    <div class="secondary-details">
                        <div class="label-group">
                            <span class="title-label">Employee ID</span>
                            <span class="value-label"><?php echo e($employee_id); ?></span>
                        </div>

                        <div class="label-group">
                            <span class="title-label">Role</span>
                            <span class="value-label"><?php echo e(ucfirst($role)); ?></span>
                        </div>
                    </div>

                </div>
            </div>

            <!-- PERSONAL INFORMATION CARD - SAME ORIGINAL DESIGN -->
            <div class="card-figma">

                <div
                    style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; border-bottom:2px solid rgba(0,0,0,0.05); padding-bottom:12px; margin-bottom:15px;">
                    <h3 style="margin:0; font-size:22px; font-weight:700;">
                        Personal Information
                    </h3>

                    <?php if (!$edit_mode): ?>
                        <button type="button" class="edit-button" onclick="showEditForm()">
                            &#9998; Edit
                        </button>
                    <?php endif; ?>
                </div>

                <?php if (!$edit_mode): ?>

                    <!-- VIEW MODE -->
                    <div class="personal-info-container">

                        <div class="info-row">
                            <div class="info-label">
                                <svg viewBox="0 0 24 24">
                                    <path
                                        d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z" />
                                </svg>
                                Full Name
                            </div>
                            <div class="info-value"><?php echo e($fullname); ?></div>
                        </div>

                        <div class="info-row">
                            <div class="info-label">
                                <svg viewBox="0 0 24 24">
                                    <path
                                        d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-5 16H6v-2h8v2zm3-4H6v-2h11v2zm0-4H6V9h11v2z" />
                                </svg>
                                NRIC
                            </div>
                            <div class="info-value">
                                <?php echo e($nric ?: 'Not provided'); ?>
                            </div>
                        </div>

                        <div class="info-row">
                            <div class="info-label">
                                <svg viewBox="0 0 24 24">
                                    <path
                                        d="M20 4H4c-1.1 0-1.99.9-1.99 2L2 18c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 4l-8 5-8-5V6l8 5 8-5v2z" />
                                </svg>
                                Email
                            </div>
                            <div class="info-value">
                                <?php echo e($email ?: 'Not provided'); ?>
                            </div>
                        </div>

                        <div class="info-row">
                            <div class="info-label">
                                <svg viewBox="0 0 24 24">
                                    <path
                                        d="M6.62 10.79a15.15 15.15 0 0 0 6.59 6.59l2.2-2.2c.27-.27.67-.36 1.02-.24 1.12.37 2.33.57 3.57.57.55 0 1 .45 1 1V20c0 .55-.45 1-1 1-9.39 0-17-7.61-17-17 0-.55.45-1 1-1h3.5c.55 0 1 .45 1 1 0 1.25.2 2.45.57 3.57.11.35.03.74-.25 1.02l-2.2 2.2z" />
                                </svg>
                                Phone Number
                            </div>
                            <div class="info-value">
                                <?php echo e($phone ?: 'Not provided'); ?>
                            </div>
                        </div>

                        <div class="info-row">
                            <div class="info-label">
                                <svg viewBox="0 0 24 24">
                                    <path
                                        d="M16 11c0 2.21-1.79 4-4 4s-4-1.79-4-4 1.79-4 4-4 4 1.79 4 4zm-4 6c-2.67 0-8 1.34-8 4v1h16v-1c0-2.66-5.33-4-8-4z" />
                                </svg>
                                Gender
                            </div>
                            <div class="info-value">
                                <?php echo e($gender ?: 'Not provided'); ?>
                            </div>
                        </div>

                    </div>

                <?php else: ?>

                    <!-- EDIT MODE: SAME ROW STYLE -->
                    <form method="POST" action="profile.php" id="profileForm">
                        <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION['profile_csrf']); ?>">

                        <div class="personal-info-container">

                            <div class="info-row">
                                <label class="info-label" for="fullname">
                                    <svg viewBox="0 0 24 24">
                                        <path
                                            d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z" />
                                    </svg>
                                    Full Name *
                                </label>
                                <input class="edit-field" type="text" id="fullname" name="fullname" maxlength="100" required
                                    value="<?php echo e($fullname); ?>">
                            </div>

                            <div class="info-row">
                                <label class="info-label" for="nric">
                                    <svg viewBox="0 0 24 24">
                                        <path
                                            d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-5 16H6v-2h8v2zm3-4H6v-2h11v2zm0-4H6V9h11v2z" />
                                    </svg>
                                    NRIC
                                </label>
                                <input class="edit-field" type="text" id="nric" name="nric" maxlength="12"
                                    inputmode="numeric" pattern="[0-9]{12}" title="Enter 12 digits without dashes"
                                    placeholder="Enter NRIC" value="<?php echo e($nric); ?>">
                            </div>

                            <div class="info-row">
                                <label class="info-label" for="email">
                                    <svg viewBox="0 0 24 24">
                                        <path
                                            d="M20 4H4c-1.1 0-1.99.9-1.99 2L2 18c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 4l-8 5-8-5V6l8 5 8-5v2z" />
                                    </svg>
                                    Email *
                                </label>
                                <input class="edit-field" type="email" id="email" name="email" maxlength="100" required
                                    value="<?php echo e($email); ?>">
                            </div>

                            <div class="info-row">
                                <label class="info-label" for="phone">
                                    <svg viewBox="0 0 24 24">
                                        <path
                                            d="M6.62 10.79a15.15 15.15 0 0 0 6.59 6.59l2.2-2.2c.27-.27.67-.36 1.02-.24 1.12.37 2.33.57 3.57.57.55 0 1 .45 1 1V20c0 .55-.45 1-1 1-9.39 0-17-7.61-17-17 0-.55.45-1 1-1h3.5c.55 0 1 .45 1 1 0 1.25.2 2.45.57 3.57.11.35.03.74-.25 1.02l-2.2 2.2z" />
                                    </svg>
                                    Phone Number
                                </label>
                                <input class="edit-field" type="tel" id="phone" name="phone" maxlength="20"
                                    placeholder="e.g. 012-3456789" value="<?php echo e($phone); ?>">
                            </div>

                            <div class="info-row">
                                <label class="info-label" for="gender">
                                    <svg viewBox="0 0 24 24">
                                        <path
                                            d="M16 11c0 2.21-1.79 4-4 4s-4-1.79-4-4 1.79-4 4-4 4 1.79 4 4zm-4 6c-2.67 0-8 1.34-8 4v1h16v-1c0-2.66-5.33-4-8-4z" />
                                    </svg>
                                    Gender
                                </label>
                                <select class="edit-field" id="gender" name="gender">
                                    <option value="">Select Gender</option>
                                    <option value="Male" <?php echo $gender === 'Male' ? 'selected' : ''; ?>>
                                        Male
                                    </option>
                                    <option value="Female" <?php echo $gender === 'Female' ? 'selected' : ''; ?>>
                                        Female
                                    </option>
                                    <option value="Other" <?php echo $gender === 'Other' ? 'selected' : ''; ?>>
                                        Other
                                    </option>
                                </select>
                            </div>

                        </div>

                        <div class="edit-actions">
                            <button type="submit" class="edit-button">
                                Save Changes
                            </button>

                            <button type="button" class="cancel-button" id="cancelEdit">
                                Cancel
                            </button>
                        </div>

                        <p style="font-size:12px; color:#555; margin-top:15px;">
                            Employee ID and Role cannot be changed from this page.
                        </p>
                    </form>

                <?php endif; ?>

            </div>

        </main>

        <script>
            function showEditForm() {
                // Reload into edit mode through the query string.
                window.location.href = 'profile.php?edit=1';
            }

            let busy = false;
            const form = document.getElementById('profileForm');
            const theme = { background: '#1e1e1e', color: '#fff', confirmButtonColor: '#b8860b', cancelButtonColor: '#555555' };
            async function confirmAction(title, text, label) {
                if (!window.Swal) return window.confirm(title + '\n' + text);
                const result = await Swal.fire({ ...theme, title, text, icon: 'question', showCancelButton: true, confirmButtonText: label, cancelButtonText: 'No, Cancel', reverseButtons: true, allowOutsideClick: false });
                return result.isConfirmed;
            }
            function notify(title, text, icon) {
                if (window.Swal) return Swal.fire({ ...theme, title, text, icon });
                window.alert(text);
            }
            if (form) form.addEventListener('submit', async event => {
                event.preventDefault();
                if (busy) return;
                const name = form.elements.fullname.value.trim();
                const phone = form.elements.phone.value.trim();
                if (!name) { notify('Invalid input', 'Full Name is required.', 'error'); return; }
                if (phone && !/^(?:01|\+601)[0-9][ -]?[0-9]{7,8}$/.test(phone)) { notify('Invalid input', 'Please enter a valid Malaysian mobile number.', 'error'); return; }
                busy = true;
                try {
                    if (await confirmAction('Save Changes?', 'Are you sure you want to update your profile?', 'Yes, Save')) {
                        form.querySelectorAll('button').forEach(b => b.disabled = true);
                        HTMLFormElement.prototype.submit.call(form);
                        return;
                    }
                } finally { if (!form.querySelector('button[type=submit]').disabled) busy = false; }
            });
            async function confirmNavigation(event, url, title, text, label) {
                event.preventDefault();
                if (busy) return;
                busy = true;
                try { if (await confirmAction(title, text, label)) window.location.href = url; }
                finally { busy = false; }
            }
            document.getElementById('logoutLink').addEventListener('click', e => confirmNavigation(e, 'logout.php', 'Logout?', 'Are you sure you want to log out?', 'Yes, Logout'));
            document.getElementById('cancelEdit')?.addEventListener('click', e => confirmNavigation(e, 'profile.php', 'Cancel Editing?', 'Unsaved changes will be lost.', 'Yes, Discard'));
            window.addEventListener('pageshow', e => { if (e.persisted) { busy = false; form?.querySelectorAll('button').forEach(b => b.disabled = false); } });
            const success = <?php echo json_encode($success_message, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
            const error = <?php echo json_encode($error_message, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
            if (error) notify('Unable to Save', error, 'error');
            else if (success) notify('Successful!', success, 'success');
        </script>

    </body>

</html>