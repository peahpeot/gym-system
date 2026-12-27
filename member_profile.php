<?php
session_start();
include 'connection.php';

/* =========================
   MEMBER AUTHENTICATION
========================= */
if (
    !isset($_SESSION['user_id']) ||
    !isset($_SESSION['role']) ||
    strtolower($_SESSION['role']) != 'member'
) {
    header("Location: ../login.php");
    exit();
}


$user_id = (int) $_SESSION['user_id'];

date_default_timezone_set('Asia/Kuala_Lumpur');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
if (empty($_SESSION['member_profile_csrf']))
    $_SESSION['member_profile_csrf'] = bin2hex(random_bytes(32));
// Each section has its own messages so a notice appears only where the action happened:
// member_profile_flash / $error_message -> Personal Information,
// member_student_flash / $student_error_message -> Student Membership Verification,
// member_password_flash / $password_error_message -> Change Password.
$success_message = $_SESSION['member_profile_flash'] ?? '';
$student_success_message = $_SESSION['member_student_flash'] ?? '';
$password_success_message = $_SESSION['member_password_flash'] ?? '';
unset($_SESSION['member_profile_flash'], $_SESSION['member_student_flash'], $_SESSION['member_password_flash']);
$student_error_message = '';
$password_error_message = '';
function profileInput($key)
{
    return is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
}
$error_message = '';
$edit_mode = isset($_GET['edit']) && $_GET['edit'] === '1';

/* GET MEMBER INFORMATION */
$stmt = $conn->prepare(
    "SELECT * FROM members WHERE user_id = ? LIMIT 1"
);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();
$member = $result->fetch_assoc();
$stmt->close();

if (!$member) {
    die("Member profile not found. Please contact the gym administrator.");
}

$member_id = (int) $member['id'];

/* STUDENT VERIFICATION REQUEST */
if (empty($_SESSION['student_application_csrf'])) {
    $_SESSION['student_application_csrf'] = bin2hex(random_bytes(32));
}

function latestStudentApplication(mysqli $conn, int $member_id): ?array
{
    $stmt = $conn->prepare("SELECT id, status, submitted_at, reviewed_at, rejection_reason FROM student_verifications WHERE member_id = ? ORDER BY id DESC LIMIT 1");
    $stmt->bind_param('i', $member_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply_student'])) {
    $token = profileInput('student_csrf');
    if (!hash_equals($_SESSION['student_application_csrf'], $token)) {
        $student_error_message = 'Invalid request. Please refresh the page and try again.';
    } elseif (($member['membership_category'] ?? 'General') === 'Student') {
        $student_error_message = 'Your Student membership has already been approved.';
    } else {
        $latest = latestStudentApplication($conn, $member_id);
        if ($latest && $latest['status'] === 'Pending') {
            $student_error_message = 'You already have a pending Student verification request.';
        } elseif (!isset($_FILES['student_proof']) || $_FILES['student_proof']['error'] !== UPLOAD_ERR_OK) {
            $student_error_message = 'Please upload a valid Student ID image or PDF (maximum 5 MB).';
        } else {
            $upload = $_FILES['student_proof'];
            $max_size = 5 * 1024 * 1024;
            $allowed_mimes = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'application/pdf' => 'pdf'
            ];
            $mime = is_uploaded_file($upload['tmp_name'])
                ? (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name'])
                : false;

            if ($upload['size'] <= 0 || $upload['size'] > $max_size || !isset($allowed_mimes[$mime])) {
                $student_error_message = 'Only JPG, PNG, WEBP or PDF files up to 5 MB are allowed.';
            } else {
                // Same protected directory used by view_student_proof.php.
                // Docker sets PRIVATE_UPLOADS_DIR to the mounted volume (/private_uploads).
                // For C:\xampp\htdocs\gym-system the fallback resolves to C:\xampp\private_uploads\student_ids.
                $base = getenv('PRIVATE_UPLOADS_DIR') ?: dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'private_uploads';
                $directory = $base . DIRECTORY_SEPARATOR . 'student_ids';
                if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                    $student_error_message = 'Unable to prepare the private upload directory.';
                } else {
                    $random_name = bin2hex(random_bytes(20)) . '.' . $allowed_mimes[$mime];
                    $destination = $directory . DIRECTORY_SEPARATOR . $random_name;
                    if (!move_uploaded_file($upload['tmp_name'], $destination)) {
                        $student_error_message = 'Unable to save your Student ID. Please try again.';
                    } else {
                        $original_name = substr(basename((string) $upload['name']), 0, 255);
                        try {
                            $stmt = $conn->prepare("INSERT INTO student_verifications (member_id, proof_filename, proof_original_name, status) VALUES (?, ?, ?, 'Pending')");
                            $stmt->bind_param('iss', $member_id, $random_name, $original_name);
                            if (!$stmt->execute()) {
                                throw new RuntimeException('Unable to submit request.');
                            }
                            $stmt->close();
                            $_SESSION['student_application_csrf'] = bin2hex(random_bytes(32));
                            $_SESSION['member_student_flash'] = 'Your Student verification request has been submitted. Please wait for admin approval.';
                            header('Location: member_profile.php');
                            exit();
                        } catch (Throwable $e) {
                            @unlink($destination);
                            $student_error_message = 'Unable to submit your request. Please try again.';
                        }
                    }
                }
            }
        }
    }
}

/* SAVE PROFILE CHANGES */
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['save_profile'])
) {

    $fullname = profileInput('fullname');
    $nric = profileInput('nric');
    $phone = profileInput('phone');
    $gender = profileInput('gender');
    $email = profileInput('email');

    $allowed_genders = ['Male', 'Female'];

    if (!hash_equals($_SESSION['member_profile_csrf'], profileInput('profile_csrf'))) {
        $error_message = 'Invalid request. Please refresh the page.';
        $edit_mode = true;
    } elseif ($fullname === '' || $email === '') {
        $error_message = "Full Name and Email are required.";
        $edit_mode = true;
    } elseif (mb_strlen($fullname) > 100 || strlen($email) > 100) {
        $error_message = 'Full Name and Email must not exceed 100 characters.';
        $edit_mode = true;
    } elseif ($nric !== '' && !preg_match('/^[0-9]{12}$/D', $nric)) {
        $error_message = 'NRIC must contain exactly 12 digits.';
        $edit_mode = true;
    } elseif ($phone !== '' && !preg_match('/^(?:01|\+601)[0-9][ -]?[0-9]{7,8}$/D', $phone)) {
        $error_message = 'Please enter a valid Malaysian mobile number.';
        $edit_mode = true;
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error_message = "Please enter a valid email address.";
        $edit_mode = true;
    } elseif (
        $gender !== '' &&
        !in_array($gender, $allowed_genders, true)
    ) {
        $error_message = "Please select a valid gender.";
        $edit_mode = true;
    } else {
        // Ensure the email is not used by another account.
        $check = $conn->prepare(
            "SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1"
        );
        $check->bind_param("si", $email, $user_id);
        $check->execute();
        $email_exists = $check->get_result()->num_rows > 0;
        $check->close();

        $check = $conn->prepare("SELECT id FROM members WHERE id <> ? AND (email = ? OR (? <> '' AND nric = ?)) LIMIT 1");
        $check->bind_param('isss', $member_id, $email, $nric, $nric);
        $check->execute();
        $member_duplicate = $check->get_result()->num_rows > 0;
        $check->close();
        $check = $conn->prepare("SELECT id FROM users WHERE id <> ? AND ? <> '' AND nric = ? LIMIT 1");
        $check->bind_param('iss', $user_id, $nric, $nric);
        $check->execute();
        $nric_duplicate = $check->get_result()->num_rows > 0;
        $check->close();
        if ($member_duplicate || $nric_duplicate) {
            $error_message = 'This email or NRIC is already used by another member or account.';
            $edit_mode = true;
        } elseif ($email_exists) {
            $error_message = "This email is already used by another account.";
            $edit_mode = true;
        } else {
            $conn->begin_transaction();

            try {
                // Update member profile.
                $update_member = $conn->prepare(
                    "UPDATE members
                     SET fullname = ?, nric = ?, phone = ?,
                         gender = ?, email = ?
                     WHERE id = ? AND user_id = ?"
                );

                $update_member->bind_param(
                    "sssssii",
                    $fullname,
                    $nric,
                    $phone,
                    $gender,
                    $email,
                    $member_id,
                    $user_id
                );

                if (!$update_member->execute()) {
                    throw new Exception("Unable to update member profile.");
                }
                $update_member->close();

                // Keep the account name and email in sync.
                $update_user = $conn->prepare(
                    "UPDATE users SET fullname = ?, email = ?, nric = ?, phone = ?, gender = ? WHERE id = ?"
                );
                $update_user->bind_param(
                    "sssssi",
                    $fullname,
                    $email,
                    $nric,
                    $phone,
                    $gender,
                    $user_id
                );

                if (!$update_user->execute()) {
                    throw new Exception("Unable to update account information.");
                }
                $update_user->close();

                $conn->commit();

                $_SESSION['fullname'] = $fullname;
                $_SESSION['email'] = $email;
                $_SESSION['member_profile_csrf'] = bin2hex(random_bytes(32));
                $_SESSION['member_profile_flash'] = 'Your profile has been updated successfully.';
                header("Location: member_profile.php");
                exit();

            } catch (Throwable $e) {
                $conn->rollback();
                $error_message = "Unable to save your profile. Please try again.";
                $edit_mode = true;
            }
        }
    }
}

/* CHANGE PASSWORD */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    // Raw values: passwords are never trimmed.
    $current_password = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
    $new_password = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
    $confirm_password = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
    // Slow down guessing of the current password: 5 wrong attempts lock the form for 15 minutes.
    $locked_until = (int) ($_SESSION['password_change_locked_until'] ?? 0);

    if (!hash_equals($_SESSION['member_profile_csrf'], profileInput('password_csrf'))) {
        $password_error_message = 'Invalid request. Please refresh the page.';
    } elseif ($locked_until > time()) {
        $password_error_message = 'Too many incorrect attempts. Please try again in ' . (int) ceil(($locked_until - time()) / 60) . ' minute(s).';
    } elseif ($current_password === '' || $new_password === '' || $confirm_password === '') {
        $password_error_message = 'Please fill in all password fields.';
    } elseif (strlen($new_password) < 8) {
        $password_error_message = 'New password must contain at least 8 characters.';
    } elseif (strlen($new_password) > 72) {
        $password_error_message = 'New password must not exceed 72 characters.';
    } elseif ($new_password !== $confirm_password) {
        $password_error_message = 'New password and confirmation do not match.';
    } else {
        try {
            $conn->begin_transaction();
            $stmt = $conn->prepare("SELECT password FROM users WHERE id = ? AND role = 'member' LIMIT 1 FOR UPDATE");
            $stmt->bind_param('i', $user_id);
            $stmt->execute();
            $account = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $stored_password = (string) ($account['password'] ?? '');
            // Same check as login.php: hashed passwords, or legacy plaintext ones.
            $current_valid = $stored_password !== '' && (password_get_info($stored_password)['algo'] !== null
                ? password_verify($current_password, $stored_password)
                : hash_equals($stored_password, $current_password));

            if (!$account || !$current_valid) {
                $conn->rollback();
                $failed = (int) ($_SESSION['password_change_failures'] ?? 0) + 1;
                if ($failed >= 5) {
                    $_SESSION['password_change_locked_until'] = time() + 15 * 60;
                    $failed = 0;
                }
                $_SESSION['password_change_failures'] = $failed;
                $password_error_message = 'Current password is incorrect.';
            } elseif (hash_equals($current_password, $new_password)) {
                $conn->rollback();
                $password_error_message = 'New password must be different from your current password.';
            } else {
                $new_hash = password_hash($new_password, PASSWORD_DEFAULT);
                $stmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ? AND role = 'member'");
                $stmt->bind_param('si', $new_hash, $user_id);
                $stmt->execute();
                $stmt->close();
                $conn->commit();

                unset($_SESSION['password_change_failures'], $_SESSION['password_change_locked_until']);
                session_regenerate_id(true);
                $_SESSION['member_profile_csrf'] = bin2hex(random_bytes(32));
                $_SESSION['member_password_flash'] = 'Your password has been changed successfully.';
                header('Location: member_profile.php#change-password');
                exit();
            }
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('Change password: ' . $e->getMessage());
            $password_error_message = 'Unable to change your password. Please try again.';
        }
    }
}

// Reload current data after saving or validation.
$stmt = $conn->prepare(
    "SELECT * FROM members WHERE user_id = ? LIMIT 1"
);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();
$member = $result->fetch_assoc();
$stmt->close();



$student_application = latestStudentApplication($conn, $member_id);
$membership_category = ($member['membership_category'] ?? 'General') === 'Student' ? 'Student' : 'General';


/* ESCAPE OUTPUT */
$member_name = htmlspecialchars($member['fullname'] ?? 'Member');
$member_code = htmlspecialchars($member['member_code'] ?? 'Not provided');
$nric = htmlspecialchars($member['nric'] ?? '');
$phone = htmlspecialchars($member['phone'] ?? '');
$gender = htmlspecialchars($member['gender'] ?? '');
$email = htmlspecialchars($member['email'] ?? '');
$status = htmlspecialchars($member['status'] ?? 'Not provided');

$member_since = 'Not provided';
if (!empty($member['created_at'])) {
    $member_since = date("d M Y", strtotime($member['created_at']));
}

$status_class = 'status-default';
if (strtolower($member['status'] ?? '') === 'active') {
    $status_class = 'status-active';
} elseif (strtolower($member['status'] ?? '') === 'inactive') {
    $status_class = 'status-inactive';
}

/* CURRENT PAGE — used by the shared member components */
$current_page = basename($_SERVER['PHP_SELF']);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Profile - Unique Plus Gym</title>


    <!-- Google Font -->

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">


    <!-- Font Awesome -->

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">


    <style>
        /* =========================
   RESET
========================= */

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }


        /* =========================
   BODY
========================= */

        body {
            font-family: 'Urbanist', sans-serif;
            background: #111111;
            color: #ffffff;
            min-height: 100vh;
        }


        /* =========================
   PAGE TITLE
========================= */

        .page-title {
            margin-bottom: 30px;
        }

        .page-title h1 {
            font-size: 36px;
            font-weight: 800;
            margin-bottom: 8px;
        }

        .page-title p {
            color: #999999;
            font-size: 17px;
        }


        /* =========================
   PROFILE HERO
========================= */

        .profile-hero {
            background: #1c1c1c;
            border: 1px solid #2b2b2b;
            border-radius: 24px;
            padding: 35px;
            display: flex;
            align-items: center;
            gap: 28px;
            margin-bottom: 25px;
        }

        .large-profile-icon {
            width: 105px;
            height: 105px;
            min-width: 105px;
            border-radius: 50%;
            background: #c99100;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .large-profile-icon i {
            font-size: 45px;
            color: #151515;
        }

        .hero-info h2 {
            font-size: 30px;
            font-weight: 800;
            margin-bottom: 7px;
        }

        .hero-info p {
            color: #a0a0a0;
            font-size: 17px;
            margin-bottom: 14px;
        }


        /* =========================
   MEMBER BADGE
========================= */

        .member-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 15px;
            background: rgba(201, 145, 0, .14);
            border: 1px solid rgba(201, 145, 0, .35);
            color: #c99100;
            border-radius: 20px;
            font-size: 14px;
            font-weight: 700;
        }


        /* =========================
   INFORMATION CARD
========================= */

        .info-card {
            background: #1c1c1c;
            border: 1px solid #2b2b2b;
            border-radius: 24px;
            padding: 30px;
            margin-bottom: 25px;
        }


        /* =========================
   CARD TITLE
========================= */

        .card-title {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 28px;
        }

        .card-title i {
            width: 42px;
            height: 42px;
            border-radius: 12px;
            background: rgba(201, 145, 0, .13);
            color: #c99100;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
        }

        .card-title h2 {
            font-size: 22px;
            font-weight: 800;
        }


        /* =========================
   INFORMATION GRID
========================= */

        .info-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 20px;
        }


        /* =========================
   INFO ITEM
========================= */

        .info-item {
            background: #242424;
            border-radius: 16px;
            padding: 20px;
            min-height: 88px;
        }

        .info-label {
            display: flex;
            align-items: center;
            gap: 9px;
            color: #8f8f8f;
            font-size: 14px;
            font-weight: 600;
            margin-bottom: 9px;
        }

        .info-label i {
            color: #c99100;
            width: 17px;
            text-align: center;
        }

        .info-value {
            color: #ffffff;
            font-size: 17px;
            font-weight: 700;
            word-break: break-word;
        }


        /* =========================
   STATUS
========================= */

        .status-active {
            color: #65d68a;
        }

        .status-inactive {
            color: #e58c8c;
        }

        .status-default {
            color: #ffffff;
        }


        /* =========================
   ACCOUNT CARD
========================= */

        .account-card {
            background: #1c1c1c;
            border: 1px solid #2b2b2b;
            border-radius: 24px;
            padding: 30px;
        }

        .account-content {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
        }

        .account-text h3 {
            font-size: 20px;
            margin-bottom: 6px;
        }

        .account-text p {
            color: #909090;
            font-size: 15px;
        }


        /* =========================
   LOGOUT
========================= */

        .logout-btn {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            padding: 15px 24px;
            border-radius: 13px;
            background: #2a2a2a;
            border: 1px solid #3a3a3a;
            color: #ffffff;
            text-decoration: none;
            font-size: 16px;
            font-weight: 700;
            transition: .25s ease;
            white-space: nowrap;
        }

        .logout-btn i {
            color: #c99100;
        }

        .logout-btn:hover {
            background: #c99100;
            color: #151515;
            border-color: #c99100;
        }

        .logout-btn:hover i {
            color: #151515;
        }


        /* =========================
   QR BUTTON
========================= */

        .qr-area {
            position: fixed;
            right: 30px;
            bottom: 25px;
            z-index: 50;
        }

        .qr-button {
            width: 58px;
            height: 58px;
            border: none;
            border-radius: 12px;
            background: #eeeeee;
            color: #222222;
            font-size: 24px;
            cursor: pointer;
            box-shadow: 0 5px 15px rgba(0, 0, 0, .15);
            transition: .2s;
        }

        .qr-button:hover {
            background: #b8860b;
            color: #111111;
            transform: scale(1.05);
        }


        /* EDIT PROFILE */
        .edit-actions {
            display: flex;
            justify-content: flex-end;
            gap: 12px;
            margin-bottom: 24px;
            flex-wrap: wrap;
        }

        .profile-action {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 12px 20px;
            border: 1px solid #c99100;
            border-radius: 12px;
            font-family: inherit;
            font-size: 15px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            transition: .2s ease;
        }

        .edit-button,
        .save-button {
            background: #c99100;
            color: #151515;
        }

        .cancel-button {
            background: #292929;
            color: #ffffff;
            border-color: #444444;
        }

        .profile-action:hover {
            opacity: .85;
            transform: translateY(-1px);
        }

        .info-input,
        .info-select {
            width: 100%;
            padding: 12px;
            border: 1px solid #494949;
            border-radius: 9px;
            background: #181818;
            color: #ffffff;
            font-family: inherit;
            font-size: 16px;
            outline: none;
        }

        .info-input:focus,
        .info-select:focus {
            border-color: #c99100;
        }

        .notice {
            padding: 14px 18px;
            border-radius: 12px;
            margin-bottom: 20px;
            font-weight: 700;
        }

        .notice-success {
            color: #8ce5a5;
            background: #173523;
        }

        .notice-error {
            color: #ffaaaa;
            background: #401f1f;
        }

        .info-item label {
            display: block;
            color: #8f8f8f;
            font-size: 14px;
            font-weight: 600;
            margin-bottom: 9px;
        }


        /* STUDENT VERIFICATION */
        .student-note {
            color: #a0a0a0;
            line-height: 1.6;
            margin-bottom: 18px;
        }

        .student-status {
            display: inline-block;
            padding: 8px 15px;
            border-radius: 20px;
            font-weight: 800;
            margin-bottom: 14px;
        }

        .student-status.general {
            background: #303030;
            color: #f0f0f0;
        }

        .student-status.pending {
            background: #514019;
            color: #ffe19b;
        }

        .student-status.approved {
            background: #173523;
            color: #8ce5a5;
        }

        .student-status.rejected {
            background: #401f1f;
            color: #ffaaaa;
        }

        .student-upload {
            display: flex;
            flex-direction: column;
            gap: 14px;
            max-width: 550px;
        }

        .student-upload label {
            color: #dddddd;
            font-weight: 700;
        }

        .student-upload input[type=file] {
            width: 100%;
            padding: 14px;
            border: 1px dashed #c99100;
            border-radius: 12px;
            background: #242424;
            color: white;
            font: inherit;
        }

        .student-upload button {
            align-self: flex-start;
            background: #c99100;
            color: #151515;
            border: 0;
            border-radius: 12px;
            padding: 13px 22px;
            font: inherit;
            font-weight: 800;
            cursor: pointer;
        }

        .student-upload button:hover {
            background: #e3ad24;
        }

        /* =========================
   RESPONSIVE
========================= */
        @media(max-width:900px) {
.info-grid {
                grid-template-columns: 1fr;
            }

            .account-content {
                flex-direction: column;
                align-items: flex-start;
            }

        }
        @media(max-width:700px) {
            .page-title h1 {
                font-size: 30px;
            }

            .page-title p {
                font-size: 15px;
            }

            .profile-hero {
                padding: 25px 20px;
                flex-direction: column;
                text-align: center;
            }

            .large-profile-icon {
                width: 90px;
                height: 90px;
                min-width: 90px;
            }

            .large-profile-icon i {
                font-size: 38px;
            }

            .hero-info h2 {
                font-size: 25px;
            }

            .info-card,
            .account-card {
                padding: 22px 18px;
            }

            .info-grid {
                gap: 14px;
            }

            .info-item {
                padding: 17px;
            }

            .qr-area {
                right: 20px;
                bottom: 20px;
            }

            .qr-button {
                width: 52px;
                height: 52px;
                font-size: 22px;
            }

        }
    
/* =========================================================
   DASHBOARD V3 SHARED MEMBER THEME
   Shared palette and component styling for Member pages.
========================================================= */
:root {
    --gold: #c99a24;
    --gold-soft: #e0b84f;
    --gold-hover: #a87908;
    --surface: #d8d5ce;
    --surface-light: #f5f3ee;
    --line: rgba(17,17,17,.12);
    --shadow: 0 12px 28px rgba(0,0,0,.22);
}
html { scroll-behavior: smooth; }
body {
    background: #0e0e0e;
    color: #171717;
}
.top-header, .top-bar {
    background: linear-gradient(115deg,#090909 0%,#19150d 58%,#30230c 100%);
    border-bottom: 1px solid rgba(201,154,36,.28);
    box-shadow: 0 8px 24px rgba(0,0,0,.24);
}
.logo-title span, .sidebar-header h2 span { color: var(--gold-soft); }
.menu-btn { color:#f5f3ee; }
.profile-btn {
    background: linear-gradient(135deg,var(--gold-soft),var(--gold-hover));
    color:#111;
    box-shadow:0 5px 14px rgba(201,154,36,.22);
}
.profile-btn:hover { background:linear-gradient(135deg,#f0ce72,var(--gold)); }
.reminder-btn {
    border-color:var(--gold);
    color:var(--gold-soft);
}
.reminder-btn:hover { background:var(--gold); color:#111; }
.sidebar {
    background:linear-gradient(180deg,#17140e 0%,#101010 48%,#090909 100%);
    border-right:1px solid rgba(201,154,36,.24);
    box-shadow:8px 0 30px rgba(0,0,0,.42);
}
.sidebar-header { border-bottom:1px solid rgba(201,154,36,.2); padding-bottom:16px; }
.member-profile, .profile-card, .member-card {
    background:linear-gradient(135deg,#29251b,#1d1d1d);
    border:1px solid rgba(201,154,36,.22);
    border-radius:14px;
}
.profile-icon, .member-avatar, .large-profile-icon, .profile-member-icon {
    background:linear-gradient(135deg,var(--gold-soft),var(--gold-hover));
    color:#111;
    box-shadow:0 0 0 4px rgba(201,154,36,.12);
}
.menu-item {
    border:1px solid transparent;
    border-radius:10px;
    transition:background .2s ease,border-color .2s ease,transform .2s ease;
}
.menu-item:hover {
    background:rgba(201,154,36,.12);
    border-color:rgba(201,154,36,.2);
    transform:translateX(2px);
}
.menu-item.active {
    background:linear-gradient(110deg,#d5aa3d 0%,#a9780b 100%);
    color:#111;
    border-color:rgba(255,225,145,.38);
    box-shadow:0 6px 16px rgba(0,0,0,.2);
}
.overlay { backdrop-filter:blur(2px); }
.page-header, .page-title { margin-bottom:26px; }
.page-header h1, .page-title h1, .page-title {
    color:#f5f3ee;
    letter-spacing:.2px;
    text-shadow:0 2px 14px rgba(201,154,36,.12);
}
.page-header h1::after, .page-title h1::after {
    content:"";
    display:block;
    width:58px;
    height:3px;
    margin-top:11px;
    border-radius:4px;
    background:linear-gradient(90deg,var(--gold-soft),transparent);
}
.page-header p, .page-title p { color:#bdb8ac; }
.main, .main-content, .main-container {
    background:radial-gradient(ellipse at 85% 0%,rgba(201,154,36,.075),transparent 34%),#111;
}
.info-card, .account-card, .payment-section, .payment-history-item,
.reminder-card, .summary-card, .history-card, .exercise-card,
.equipment-card, .latest-card, .latest-box, .history-title,
.info-box, .membership-info, .student-note {
    background:linear-gradient(145deg,var(--surface-light) 0%,var(--surface) 100%);
    color:#171717;
    border:1px solid rgba(201,154,36,.24);
    border-radius:14px;
    box-shadow:var(--shadow);
}
.info-card, .account-card, .payment-section, .reminder-card,
.summary-card, .history-card, .latest-card, .latest-box, .info-box {
    position:relative;
    overflow:hidden;
}
.info-card::before, .account-card::before, .payment-section::before,
.reminder-card::before, .summary-card::before, .history-card::before,
.latest-card::before, .latest-box::before, .info-box::before {
    content:"";
    position:absolute;
    left:0; top:0; bottom:0;
    width:4px;
    background:linear-gradient(180deg,var(--gold-soft),var(--gold-hover));
}
.card-title, .membership-title, .section-title, .history-header h2,
.history-title h2, .latest-header h2, .account-card h2 {
    color:#171717;
}
.info-item, .info-row, .payment-row { border-color:var(--line); }
.info-label, .info-item label, .payment-label { color:#665b43; }
.info-value, .payment-value { color:#171717; }
input, select, textarea, .info-input, .info-select, .search-box input {
    border:1px solid rgba(17,17,17,.18);
    border-radius:9px;
    background:#fff;
    color:#171717;
}
input:focus, select:focus, textarea:focus, .info-input:focus, .info-select:focus {
    outline:none;
    border-color:var(--gold);
    box-shadow:0 0 0 3px rgba(201,154,36,.16);
}
.button, .pay-btn, .watch-btn, .renew-btn, .report-btn,
.edit-button, .save-button, .request-btn, .logout-btn {
    background:linear-gradient(115deg,#d5aa3d 0%,#a9780b 100%);
    color:#111;
    border:1px solid rgba(255,225,145,.35);
    border-radius:9px;
    box-shadow:0 5px 14px rgba(0,0,0,.16);
    transition:transform .2s ease,filter .2s ease,box-shadow .2s ease;
}
.button:hover, .pay-btn:hover, .watch-btn:hover, .renew-btn:hover,
.report-btn:hover, .edit-button:hover, .save-button:hover,
.request-btn:hover, .logout-btn:hover {
    filter:brightness(1.08);
    transform:translateY(-1px);
}
.button:disabled, .pay-btn:disabled, .watch-btn.disabled {
    opacity:.55;
    cursor:not-allowed;
    transform:none;
}
.filter-btn {
    border:1px solid rgba(201,154,36,.45);
    color:#e5d7b5;
    background:#1d1b17;
}
.filter-btn.active, .filter-btn:hover {
    background:linear-gradient(115deg,#d5aa3d,#a9780b);
    color:#111;
}
.status-badge, .present-badge, .status-present {
    border:1px solid rgba(201,154,36,.25);
}
.qr-button {
    background:linear-gradient(135deg,var(--gold-soft),var(--gold-hover));
    color:#111;
    box-shadow:0 8px 22px rgba(0,0,0,.35),0 0 0 4px rgba(201,154,36,.12);
}
.qr-button:hover { filter:brightness(1.1); }
table { border-collapse:separate; border-spacing:0; }
table thead th { background:#17140e; color:#f5f3ee; }
table tbody td { background:#f5f3ee; color:#171717; border-bottom:1px solid var(--line); }
@media(max-width:768px) {
    .top-header,.top-bar { border-bottom-color:rgba(201,154,36,.24); }
    .main,.main-content,.main-container { background:radial-gradient(ellipse at 85% 0%,rgba(201,154,36,.06),transparent 38%),#111; }
    .page-header h1, .page-title h1, .page-title { font-size:27px; }
}

    

/* PROFILE-SPECIFIC CONTENT USING THE SHARED MEMBER DESIGN SYSTEM */
.profile-hero {
    background:linear-gradient(145deg,var(--surface-light) 0%,var(--surface) 100%);
    color:#171717;
    border:1px solid rgba(201,154,36,.24);
    border-radius:14px;
    box-shadow:var(--shadow);
}
.hero-info h2 { color:#171717; }
.hero-info p { color:#665b43; }
.member-badge {
    background:linear-gradient(115deg,#d5aa3d 0%,#a9780b 100%);
    border:1px solid rgba(255,225,145,.35);
    color:#111;
}
.info-item {
    background:rgba(255,255,255,.72);
    border:1px solid var(--line);
    border-radius:10px;
}
.info-value.status-active { color:#187443; }
.info-value.status-inactive { color:#b42318; }
.info-value.status-default { color:#171717; }
.logout-btn {
    background:linear-gradient(115deg,#d5aa3d 0%,#a9780b 100%);
    color:#111;
    border:1px solid rgba(255,225,145,.35);
}
.logout-btn i { color:#111; }
.logout-btn:hover { filter:brightness(1.08); color:#111; }
.logout-btn:hover i { color:#111; }
.student-upload button {
    background:linear-gradient(115deg,#d5aa3d 0%,#a9780b 100%);
    color:#111;
    border:1px solid rgba(255,225,145,.35);
}
.student-upload button:hover { filter:brightness(1.08); }

/* CHANGE PASSWORD (sub-section of the Personal Information card) */
.password-section { margin-top:30px; padding-top:26px; border-top:1px solid var(--line); scroll-margin-top:90px; }
.password-title { display:flex; align-items:center; gap:12px; margin-bottom:20px; }
.password-title i {
    width:36px; height:36px; border-radius:10px;
    background:rgba(201,145,0,.13); color:#c99100;
    display:flex; align-items:center; justify-content:center; font-size:16px;
}
.password-title h3 { font-size:19px; font-weight:800; color:#171717; }
.password-row { display:flex; align-items:center; justify-content:space-between; gap:20px; }
.password-row p { color:#665b43; font-size:15px; line-height:1.5; }
.password-row .profile-action { white-space:nowrap; }

/* RESET PASSWORD MODAL */
.password-modal {
    position:fixed; inset:0; z-index:1000;
    display:flex; align-items:center; justify-content:center;
    padding:20px;
    background:rgba(0,0,0,.65); backdrop-filter:blur(3px);
}
.password-modal[hidden] { display:none; }
.password-dialog {
    position:relative; width:100%; max-width:520px; max-height:calc(100vh - 40px); overflow-y:auto;
    padding:28px 28px 26px 32px;
    background:linear-gradient(145deg,var(--surface-light) 0%,var(--surface) 100%);
    color:#171717;
    border:1px solid rgba(201,154,36,.35); border-radius:14px;
    box-shadow:0 24px 60px rgba(0,0,0,.45);
}
.password-dialog::before {
    content:""; position:absolute; left:0; top:0; bottom:0; width:4px;
    background:linear-gradient(180deg,var(--gold-soft),var(--gold-hover));
}
.password-dialog .password-title { margin-bottom:8px; padding-right:40px; }
.password-dialog .password-intro { color:#665b43; font-size:14px; margin-bottom:20px; }
.password-close {
    position:absolute; top:16px; right:16px;
    width:36px; height:36px; border:0; border-radius:9px;
    background:transparent; color:#665b43; font-size:18px; cursor:pointer;
}
.password-close:hover, .password-close:focus-visible { background:rgba(201,154,36,.14); color:#171717; outline:none; }
.password-fields { display:grid; gap:14px; }
.password-fields .info-item { min-height:0; padding:16px 18px; }
.password-actions { display:flex; justify-content:flex-end; gap:12px; flex-wrap:wrap; }
.modal-cancel { background:#292929; color:#ffffff; border-color:#444444; }
body.modal-open { overflow:hidden; }
.password-field { position:relative; }
.password-field .info-input { padding-right:46px; }
.toggle-password {
    position:absolute; right:6px; top:50%; transform:translateY(-50%);
    width:36px; height:36px; border:0; border-radius:8px;
    background:transparent; color:#665b43; cursor:pointer; font-size:15px;
}
.toggle-password:hover, .toggle-password:focus-visible { color:var(--gold-hover); outline:none; background:rgba(201,154,36,.12); }
.password-hint { color:#665b43; font-size:14px; margin:16px 0 18px; }
@media(max-width:700px) {
    .password-row { flex-direction:column; align-items:flex-start; }
    .password-row .profile-action { width:100%; }
    .password-modal { padding:12px; align-items:flex-end; }
    .password-dialog { max-height:calc(100vh - 24px); padding:22px 18px 20px 22px; }
    .password-actions .profile-action { flex:1 1 100%; }
}
</style>

    <link rel="stylesheet" href="assets/css/member.css">

</head>


<body>

    <?php
    require_once __DIR__ . '/components/member_header.php';
    require_once __DIR__ . '/components/member_sidebar.php';
    ?>

    <main class="main-content">

        <section class="page-header">
            <h1>My <span>Profile</span></h1>
            <p>View your personal and account information.</p>
        </section>

<!-- =========================
         PROFILE HERO
    ========================= -->

        <div class="profile-hero">


            <div class="large-profile-icon">

                <i class="fa-solid fa-user"></i>

            </div>


            <div class="hero-info">

                <h2>
                    <?php echo $member_name; ?>
                </h2>

                <p>
                    <?php echo $email; ?>
                </p>


                <div class="member-badge">

                    <i class="fa-solid fa-circle-check"></i>

                    Gym Member

                </div>

            </div>

        </div>


        <!-- =========================
         PERSONAL INFORMATION
    ========================= -->


        <!-- PERSONAL INFORMATION -->
        <div class="info-card">

            <div class="card-title">
                <i class="fa-solid fa-id-card"></i>
                <h2>Personal Information</h2>
            </div>

            <?php if ($success_message !== ''): ?>
                <div class="notice notice-success">
                    <?= htmlspecialchars($success_message) ?>
                </div>
            <?php endif; ?>

            <?php if ($error_message !== ''): ?>
                <div class="notice notice-error">
                    <?= htmlspecialchars($error_message) ?>
                </div>
            <?php endif; ?>

            <?php if (!$edit_mode): ?>
                <div class="edit-actions">
                    <a href="member_profile.php?edit=1" class="profile-action edit-button">
                        <i class="fa-solid fa-pen"></i>
                        Edit Profile
                    </a>
                </div>

                <div class="info-grid">
                    <div class="info-item">
                        <div class="info-label">
                            <i class="fa-solid fa-user"></i> Full Name
                        </div>
                        <div class="info-value"><?= $member_name ?></div>
                    </div>

                    <div class="info-item">
                        <div class="info-label">
                            <i class="fa-solid fa-id-badge"></i> Member Code
                        </div>
                        <div class="info-value"><?= $member_code ?></div>
                    </div>

                    <div class="info-item">
                        <div class="info-label">
                            <i class="fa-solid fa-address-card"></i> NRIC
                        </div>
                        <div class="info-value">
                            <?= $nric !== '' ? $nric : 'Not provided' ?>
                        </div>
                    </div>

                    <div class="info-item">
                        <div class="info-label">
                            <i class="fa-solid fa-phone"></i> Phone Number
                        </div>
                        <div class="info-value">
                            <?= $phone !== '' ? $phone : 'Not provided' ?>
                        </div>
                    </div>

                    <div class="info-item">
                        <div class="info-label">
                            <i class="fa-solid fa-venus-mars"></i> Gender
                        </div>
                        <div class="info-value">
                            <?= $gender !== '' ? $gender : 'Not provided' ?>
                        </div>
                    </div>

                    <div class="info-item">
                        <div class="info-label">
                            <i class="fa-solid fa-envelope"></i> Email
                        </div>
                        <div class="info-value"><?= $email ?></div>
                    </div>

                    <div class="info-item">
                        <div class="info-label">
                            <i class="fa-solid fa-circle-check"></i> Membership Status
                        </div>
                        <div class="info-value <?= $status_class ?>">
                            <?= $status ?>
                        </div>
                    </div>

                    <div class="info-item">
                        <div class="info-label">
                            <i class="fa-solid fa-calendar-check"></i> Member Since
                        </div>
                        <div class="info-value">
                            <?= htmlspecialchars($member_since) ?>
                        </div>
                    </div>
                </div>

            <?php else: ?>

                <form id="profileForm" method="POST" action="member_profile.php?edit=1">
                    <input type="hidden" name="profile_csrf"
                        value="<?= htmlspecialchars($_SESSION['member_profile_csrf']) ?>">
                    <input type="hidden" name="save_profile" value="1">

                    <div class="info-grid">

                        <div class="info-item">
                            <label for="fullname">Full Name *</label>
                            <input class="info-input" id="fullname" type="text" name="fullname"
                                value="<?= htmlspecialchars(isset($_POST['save_profile']) ? profileInput('fullname') : ($member['fullname'] ?? '')) ?>"
                                maxlength="100" required>
                        </div>

                        <div class="info-item">
                            <label>Member Code</label>
                            <div class="info-value"><?= $member_code ?></div>
                        </div>

                        <div class="info-item">
                            <label for="nric">NRIC</label>
                            <input class="info-input" id="nric" type="text" name="nric"
                                value="<?= htmlspecialchars(isset($_POST['save_profile']) ? profileInput('nric') : ($member['nric'] ?? '')) ?>"
                                maxlength="12" inputmode="numeric" pattern="[0-9]{12}">
                        </div>

                        <div class="info-item">
                            <label for="phone">Phone Number</label>
                            <input class="info-input" id="phone" type="tel" name="phone"
                                value="<?= htmlspecialchars(isset($_POST['save_profile']) ? profileInput('phone') : ($member['phone'] ?? '')) ?>"
                                maxlength="20">
                        </div>

                        <div class="info-item">
                            <label for="gender">Gender</label>
                            <?php $selected_gender = $_POST['gender'] ?? $member['gender'] ?? ''; ?>
                            <select class="info-select" id="gender" name="gender">
                                <option value="">Select gender</option>
                                <option value="Male" <?= $selected_gender === 'Male' ? 'selected' : '' ?>>Male</option>
                                <option value="Female" <?= $selected_gender === 'Female' ? 'selected' : '' ?>>Female</option>
                            </select>
                        </div>

                        <div class="info-item">
                            <label for="email">Email *</label>
                            <input class="info-input" id="email" type="email" name="email"
                                value="<?= htmlspecialchars(isset($_POST['save_profile']) ? profileInput('email') : ($member['email'] ?? '')) ?>"
                                maxlength="100" required>
                        </div>

                        <div class="info-item">
                            <label>Membership Status</label>
                            <div class="info-value <?= $status_class ?>"><?= $status ?></div>
                        </div>

                        <div class="info-item">
                            <label>Member Since</label>
                            <div class="info-value"><?= htmlspecialchars($member_since) ?></div>
                        </div>

                    </div>

                    <div class="edit-actions" style="margin-top:25px; margin-bottom:0;">
                        <a href="member_profile.php" class="profile-action cancel-button">
                            Cancel
                        </a>

                        <button type="submit" class="profile-action save-button">
                            <i class="fa-solid fa-floppy-disk"></i>
                            Save Changes
                        </button>
                    </div>

                </form>

            <?php endif; ?>

            <!-- CHANGE PASSWORD (part of Personal Information; its own form and messages) -->
            <div class="password-section" id="change-password">
                <div class="password-title">
                    <i class="fa-solid fa-key"></i>
                    <h3>Change Password</h3>
                </div>

                <?php if ($password_success_message !== ''): ?>
                    <div class="notice notice-success"><?= htmlspecialchars($password_success_message) ?></div>
                <?php endif; ?>

                <div class="password-row">
                    <p>Update the password you use to log in to your member account.</p>
                    <button type="button" class="profile-action save-button" id="openPasswordModal"
                        aria-haspopup="dialog" aria-controls="passwordModal">
                        <i class="fa-solid fa-key"></i>
                        Reset Password
                    </button>
                </div>
            </div>

        </div>


        <!-- STUDENT MEMBERSHIP VERIFICATION -->
        <section class="info-card">
            <div class="card-title">
                <i class="fa-solid fa-graduation-cap"></i>
                <h2>Student Membership Verification</h2>
            </div>

            <p class="student-note">Membership Category:
                <strong><?= htmlspecialchars($membership_category) ?></strong>
            </p>

            <?php if ($student_success_message !== ''): ?>
                <div class="notice notice-success"><?= htmlspecialchars($student_success_message) ?></div>
            <?php endif; ?>

            <?php if ($membership_category === 'Student'): ?>
                <div class="student-status approved">Approved - Student Member</div>
                <p class="student-note">Your student status is verified. You are eligible for Student membership pricing.
                </p>
            <?php elseif ($student_application && $student_application['status'] === 'Pending'): ?>
                <div class="student-status pending">Pending Approval</div>
                <p class="student-note">Your Student ID has been submitted on
                    <?= htmlspecialchars(date('d M Y, h:i A', strtotime($student_application['submitted_at']))) ?>.
                    Please wait for admin verification.
                </p>
            <?php else: ?>
                <?php if ($student_application && $student_application['status'] === 'Rejected'): ?>
                    <div class="student-status rejected">Application Rejected</div>
                    <?php if (!empty($student_application['rejection_reason'])): ?>
                        <p class="student-note">Reason: <?= htmlspecialchars($student_application['rejection_reason']) ?></p>
                    <?php endif; ?>
                    <p class="student-note">You can submit a new Student ID for verification.</p>
                <?php else: ?>
                    <div class="student-status general">General Member</div>
                    <p class="student-note">Apply for Student membership pricing by uploading a clear Student ID. Approval is
                        required before Student pricing becomes available.</p>
                <?php endif; ?>
                <?php if ($student_error_message !== ''): ?>
                    <div class="notice notice-error"><?= htmlspecialchars($student_error_message) ?></div>
                <?php endif; ?>
                <form id="studentForm" class="student-upload" action="member_profile.php" method="POST"
                    enctype="multipart/form-data">
                    <input type="hidden" name="student_csrf"
                        value="<?= htmlspecialchars($_SESSION['student_application_csrf']) ?>">
                    <label for="student_proof">Upload Student ID (JPG, PNG, WEBP or PDF; max 5 MB)</label>
                    <input type="file" id="student_proof" name="student_proof" accept=".jpg,.jpeg,.png,.webp,.pdf" required>
                    <input type="hidden" name="apply_student" value="1"><button type="submit"><i
                            class="fa-solid fa-paper-plane"></i> Apply Student Membership</button>
                </form>
            <?php endif; ?>
        </section>

        <!-- =========================
         ACCOUNT
    ========================= -->

        <div class="account-card">


            <div class="card-title">

                <i class="fa-solid fa-shield-halved"></i>

                <h2>
                    Account
                </h2>

            </div>


            <div class="account-content">


                <div class="account-text">

                    <h3>
                        Logout from your account
                    </h3>

                    <p>
                        Sign out of your Unique Plus Gym member account.
                    </p>

                </div>


                <a href="logout.php" class="logout-btn">

                    <i class="fa-solid fa-right-from-bracket"></i>

                    Logout

                </a>


            </div>

        </div>


    </main>


    <!-- RESET PASSWORD MODAL: opened by the Reset Password button; reopened by the server when a
         password change fails, so the error is shown next to the fields. -->
    <div class="password-modal" id="passwordModal" <?= $password_error_message === '' ? 'hidden' : '' ?>>
        <div class="password-dialog" role="dialog" aria-modal="true" aria-labelledby="passwordModalTitle">
            <button type="button" class="password-close" id="closePasswordModal" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
            <div class="password-title">
                <i class="fa-solid fa-key"></i>
                <h3 id="passwordModalTitle">Reset Password</h3>
            </div>
            <p class="password-intro">Enter your current password, then choose a new one.</p>

            <?php if ($password_error_message !== ''): ?>
                <div class="notice notice-error" role="alert"><?= htmlspecialchars($password_error_message) ?></div>
            <?php endif; ?>

            <form id="passwordForm" class="password-form" method="POST" action="member_profile.php#change-password" autocomplete="off">
                <input type="hidden" name="password_csrf" value="<?= htmlspecialchars($_SESSION['member_profile_csrf']) ?>">
                <input type="hidden" name="change_password" value="1">
                <div class="password-fields">
                    <div class="info-item">
                        <label for="current_password">Current Password *</label>
                        <div class="password-field">
                            <input class="info-input" id="current_password" type="password" name="current_password" autocomplete="current-password" required>
                            <button type="button" class="toggle-password" aria-label="Show password"><i class="fa-solid fa-eye"></i></button>
                        </div>
                    </div>
                    <div class="info-item">
                        <label for="new_password">New Password *</label>
                        <div class="password-field">
                            <input class="info-input" id="new_password" type="password" name="new_password" minlength="8" maxlength="72" autocomplete="new-password" required>
                            <button type="button" class="toggle-password" aria-label="Show password"><i class="fa-solid fa-eye"></i></button>
                        </div>
                    </div>
                    <div class="info-item">
                        <label for="confirm_password">Confirm New Password *</label>
                        <div class="password-field">
                            <input class="info-input" id="confirm_password" type="password" name="confirm_password" minlength="8" maxlength="72" autocomplete="new-password" required>
                            <button type="button" class="toggle-password" aria-label="Show password"><i class="fa-solid fa-eye"></i></button>
                        </div>
                    </div>
                </div>
                <p class="password-hint">Use at least 8 characters. You will use the new password the next time you log in.</p>
                <div class="password-actions">
                    <button type="button" class="profile-action modal-cancel" id="cancelPasswordModal">Cancel</button>
                    <button type="submit" class="profile-action save-button">
                        <i class="fa-solid fa-paper-plane"></i>
                        Submit
                    </button>
                </div>
            </form>
        </div>
    </div>


    <!-- =========================
     QR BUTTON
========================= -->

    <div class="qr-area">

        <button class="qr-button" onclick="window.location.href='member_qr_scanner.php'" title="Scan QR Code">
            <i class="fa-solid fa-qrcode"></i>
        </button>

    </div>


    <!-- =========================
     JAVASCRIPT
========================= -->

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>

        function openSidebar() {

            document
                .getElementById("sidebar")
                .classList
                .add("active");

            document
                .getElementById("overlay")
                .classList
                .add("active");

        }


        function closeSidebar() {

            document
                .getElementById("sidebar")
                .classList
                .remove("active");

            document
                .getElementById("overlay")
                .classList
                .remove("active");

        }

        const popup = (options) => window.Swal ? Swal.fire({ background: '#1e1e1e', color: '#fff', confirmButtonColor: '#b8860b', cancelButtonColor: '#555', ...options }) : Promise.resolve({ isConfirmed: options.showCancelButton ? confirm(options.title + '\n' + (options.text || '')) : (alert(options.text || options.title), true) });
        let busy = false;
        const profile = document.getElementById('profileForm');
        const student = document.getElementById('studentForm');
        const snapshot = () => profile ? JSON.stringify(Array.from(new FormData(profile))) : '';
        const initial = snapshot();
        async function confirmAction(title, text, label) {
            return (await popup({ icon: 'question', title, text, showCancelButton: true, confirmButtonText: label, cancelButtonText: 'No, Cancel' })).isConfirmed;
        }
        function setup(form, validate, title, text, label) {
            if (!form) return;
            form.addEventListener('submit', async e => {
                e.preventDefault(); if (busy) return; busy = true;
                try {
                    const error = validate();
                    if (error) { await popup({ icon: 'error', title: 'Invalid Input', text: error }); return; }
                    if (await confirmAction(title, text, label)) {
                        form.querySelectorAll('button[type=submit]').forEach(b => b.disabled = true);
                        HTMLFormElement.prototype.submit.call(form);
                    }
                } finally { busy = false; }
            });
        }
        setup(profile, () => {
            const f = profile.elements;
            if (!f.fullname.value.trim() || !f.email.value.trim()) return 'Full Name and Email are required.';
            if (f.nric.value.trim() && !/^[0-9]{12}$/.test(f.nric.value.trim())) return 'NRIC must contain 12 digits.';
            if (f.phone.value.trim() && !/^(?:01|\+601)[0-9][ -]?[0-9]{7,8}$/.test(f.phone.value.trim())) return 'Enter a valid Malaysian mobile number.';
            return '';
        }, 'Save Changes?', 'Update your personal information?', 'Yes, Save');
        setup(student, () => {
            const f = student.elements.student_proof.files[0];
            if (!f || f.size <= 0 || f.size > 5 * 1024 * 1024 || !/\.(jpe?g|png|webp|pdf)$/i.test(f.name)) return 'Upload a JPG, PNG, WEBP or PDF file up to 5 MB.';
            return '';
        }, 'Apply Student Membership?', 'Submit your Student ID for admin verification?', 'Yes, Submit');
        const passwordForm = document.getElementById('passwordForm');
        setup(passwordForm, () => {
            const f = passwordForm.elements;
            if (!f.current_password.value || !f.new_password.value || !f.confirm_password.value) return 'Please fill in all password fields.';
            if (f.new_password.value.length < 8) return 'New password must contain at least 8 characters.';
            if (f.new_password.value !== f.confirm_password.value) return 'New password and confirmation do not match.';
            if (f.new_password.value === f.current_password.value) return 'New password must be different from your current password.';
            return '';
        }, 'Change Password?', 'Update your account password?', 'Yes, Change');
        // Reset Password modal
        const passwordModal = document.getElementById('passwordModal');
        const openPasswordButton = document.getElementById('openPasswordModal');
        function openPasswordModal() {
            passwordModal.hidden = false;
            document.body.classList.add('modal-open');
            setTimeout(() => passwordForm.elements.current_password.focus(), 30);
        }
        function closePasswordModal() {
            if (busy) return;
            passwordModal.hidden = true;
            document.body.classList.remove('modal-open');
            passwordForm.reset();
            passwordModal.querySelectorAll('.toggle-password').forEach(b => {
                b.previousElementSibling.type = 'password';
                b.firstElementChild.className = 'fa-solid fa-eye';
                b.setAttribute('aria-label', 'Show password');
            });
            passwordModal.querySelector('.notice-error')?.remove();
            openPasswordButton.focus();
        }
        openPasswordButton.addEventListener('click', openPasswordModal);
        document.getElementById('closePasswordModal').addEventListener('click', closePasswordModal);
        document.getElementById('cancelPasswordModal').addEventListener('click', closePasswordModal);
        passwordModal.addEventListener('click', e => { if (e.target === passwordModal) closePasswordModal(); });
        document.addEventListener('keydown', e => {
            if (passwordModal.hidden) return;
            if (e.key === 'Escape' && !document.querySelector('.swal2-container')) { e.preventDefault(); closePasswordModal(); }
            if (e.key === 'Tab') { // keep keyboard focus inside the dialog
                const items = [...passwordModal.querySelectorAll('button, input:not([type=hidden])')].filter(el => !el.disabled);
                const first = items[0], last = items[items.length - 1];
                if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
                else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
            }
        });
        if (!passwordModal.hidden) openPasswordModal(); // the server reopened it with an error
        document.querySelectorAll('.toggle-password').forEach(btn => btn.addEventListener('click', () => {
            const input = btn.previousElementSibling, show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.firstElementChild.className = show ? 'fa-solid fa-eye-slash' : 'fa-solid fa-eye';
            btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        }));
        document.querySelectorAll('.cancel-button,.logout-btn').forEach(a => a.addEventListener('click', async e => {
            e.preventDefault(); if (busy) return; busy = true;
            try {
                const logout = a.classList.contains('logout-btn');
                if ((!logout && snapshot() === initial) || await confirmAction(logout ? 'Logout?' : 'Discard Changes?', logout ? 'Sign out of your account?' : 'Unsaved changes will be lost.', logout ? 'Yes, Logout' : 'Yes, Discard')) location.href = a.href;
            } finally { busy = false; }
        }));
        window.addEventListener('pageshow', () => { busy = false; document.querySelectorAll('#profileForm button[type=submit],#studentForm button[type=submit],#passwordForm button[type=submit]').forEach(b => b.disabled = false); });
        const error = <?= json_encode($error_message ?: $student_error_message, /* password errors are shown inside the reopened modal */JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        const success = <?= json_encode($success_message ?: ($student_success_message ?: $password_success_message), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        if (error || success) popup({ icon: error ? 'error' : 'success', title: error ? 'Unable to Proceed' : 'Success!', text: error || success });
    </script>
    <script src="assets/js/member.js"></script>

</body>

</html>