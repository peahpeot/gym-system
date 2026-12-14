<?php
session_start();
include("connection.php");

/* =========================================================
   SECURITY CHECK
========================================================= */

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

if (
    !isset($_SESSION['role']) ||
    strtolower($_SESSION['role']) != 'member'
) {

    header("Location: dashboard.php");
    exit();
}

$user_id = (int) $_SESSION['user_id'];


/* =========================================================
   GET MEMBER INFORMATION
========================================================= */

$member_query = mysqli_query(
    $conn,
    "SELECT *
     FROM members
     WHERE user_id = '$user_id'
     LIMIT 1"
);

if (
    !$member_query ||
    mysqli_num_rows($member_query) == 0
) {

    die("Member profile not found.");
}

$member = mysqli_fetch_assoc($member_query);

$member_id = $member['id'];
$member_name = $member['fullname'];
$membership_category = $member['membership_category'] ?? 'General';
$current_page = basename($_SERVER['PHP_SELF']);


/* =========================================================
   SUBMIT EQUIPMENT DAMAGE REPORT
========================================================= */
$report_message = $_SESSION['equipment_report_flash'] ?? '';
unset($_SESSION['equipment_report_flash']);
$report_error = '';
$_SESSION['equipment_report_csrf'] ??= bin2hex(random_bytes(32));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_damage_report'])) {
    $equipment_id = filter_input(INPUT_POST, 'equipment_id', FILTER_VALIDATE_INT);
    $issue_type = is_string($_POST['issue_type'] ?? null) ? trim($_POST['issue_type']) : '';
    $description = is_string($_POST['description'] ?? null) ? trim($_POST['description']) : '';
    $allowed_issues = ['Not Working', 'Damaged Part', 'Unusual Noise', 'Safety Concern', 'Other'];
    $token = $_POST['csrf'] ?? null;
    if (!is_string($token) || !hash_equals($_SESSION['equipment_report_csrf'], $token)) {
        $report_error = 'Invalid request. Please refresh and try again.';
    } elseif (!$equipment_id || $equipment_id < 1 || !in_array($issue_type, $allowed_issues, true) || mb_strlen($description) < 10 || mb_strlen($description) > 1000) {
        $report_error = 'Please select an issue and describe the problem (10–1000 characters).';
    } else {
        try {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $conn->begin_transaction();
            $check = $conn->prepare('SELECT id FROM equipment WHERE id = ? FOR UPDATE');
            $check->bind_param('i', $equipment_id);
            $check->execute();
            $exists = $check->get_result()->num_rows > 0;
            $check->close();
            if (!$exists) {
                $report_error = 'The selected equipment was not found.';
            } else {
                $check = $conn->prepare("SELECT id FROM equipment_reports WHERE equipment_id = ? AND member_id = ? AND issue_type = ? AND status IN ('Pending', 'In Progress') LIMIT 1 FOR UPDATE");
                $check->bind_param('iis', $equipment_id, $member_id, $issue_type);
                $check->execute();
                $duplicate = $check->get_result()->num_rows > 0;
                $check->close();
                if ($duplicate) {
                    $report_error = 'You already have an unresolved report for this equipment and damage type.';
                } else {
                    $stmt = $conn->prepare("INSERT INTO equipment_reports (equipment_id, member_id, issue_type, description, status) VALUES (?, ?, ?, ?, 'Pending')");
                    $stmt->bind_param('iiss', $equipment_id, $member_id, $issue_type, $description);
                    $stmt->execute();
                    $stmt->close();
                    $conn->commit();
                    $_SESSION['equipment_report_csrf'] = bin2hex(random_bytes(32));
                    $_SESSION['equipment_report_flash'] = 'Your damage report has been submitted successfully.';
                    header('Location: member_equipment.php');
                    exit();
                }
            }
            $conn->rollback();
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('Equipment report failed: ' . $e->getMessage());
            $report_error = 'Unable to save the report. Please try again.';
        }
    }
}

/* =========================================================
   GET EQUIPMENT
========================================================= */

$equipment_query = mysqli_query(
    $conn,
    "SELECT *
     FROM equipment
     ORDER BY equipment_name ASC"
);


/* =========================================================
   CURRENT PAGE
========================================================= */

$current_page = basename($_SERVER['PHP_SELF']);

?>

<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Equipment - Unique Plus Gym</title>


    <!-- GOOGLE FONT -->

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">


    <!-- FONT AWESOME -->

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">


    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        .swal2-container {
            z-index: 10001 !important;
        }

        /* =========================================================
   GLOBAL
========================================================= */

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Urbanist', sans-serif;
            background: #f3f3f3;
            color: #222;
        }


        /* =========================================================
   TOP HEADER
========================================================= */

        /* Top header follows the Member Payment page */
        .top-header {
            height: 90px;
            background: #111111;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 35px;
            color: white;
        }

        .menu-btn {
            font-size: 28px;
            cursor: pointer;
            color: white;
            background: none;
            border: none;
        }

        .logo-title {
            font-size: 22px;
            font-weight: 800;
        }

        .header-actions {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .reminder-btn {
            width: 48px;
            height: 48px;
            border: 2px solid #b8860b;
            border-radius: 50%;
            background: transparent;
            color: #b8860b;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 21px;
            cursor: pointer;
            transition: .2s;
        }

        .reminder-btn:hover {
            background: #b8860b;
            color: #111111;
            transform: scale(1.05);
        }

        .profile-btn {
            width: 48px;
            height: 48px;
            border: none;
            border-radius: 50%;
            background: #b8860b;
            color: #111111;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 22px;
            cursor: pointer;
            transition: .2s;
        }

        .profile-btn:hover {
            background: #d3a31a;
            transform: scale(1.05);
        }

        /* =========================================================
   SIDEBAR
========================================================= */

        .sidebar {
            position: fixed;

            top: 0;
            left: -365px;

            width: 365px;
            height: 100vh;

            background: #151515;

            z-index: 1000;

            padding: 24px 22px;

            transition: .3s ease;

            box-shadow: 5px 0 20px rgba(0, 0, 0, .4);

            overflow-y: auto;
        }

        .sidebar.active {
            left: 0;
        }


        /* =========================================================
   SIDEBAR HEADER
========================================================= */

        .sidebar-header {
            display: flex;
            justify-content: space-between;
            align-items: center;

            margin-bottom: 45px;
        }

        .sidebar-header h2 {
            color: #f5f5f5;

            font-size: 27px;
            font-weight: 700;
        }

        .sidebar-header h2 span {
            color: #c99100;
        }

        .close-btn {
            background: none;
            border: none;

            color: #f5f5f5;

            font-size: 28px;

            cursor: pointer;
        }


        /* =========================================================
   MEMBER PROFILE
========================================================= */

        .member-profile {
            background: #252525;

            border-radius: 18px;

            padding: 20px;

            display: flex;
            align-items: center;

            gap: 16px;

            margin-bottom: 35px;
        }

        .profile-icon {
            width: 58px;
            height: 58px;

            min-width: 58px;

            border-radius: 50%;

            background: #c99100;

            display: flex;
            align-items: center;
            justify-content: center;
        }

        .profile-icon i {
            font-size: 24px;
            color: #151515;
        }

        .profile-details h3 {
            margin: 0 0 5px 0;

            color: white;

            font-size: 20px;
            font-weight: 700;
        }

        .profile-details p {
            margin: 0;

            color: #9a9a9a;

            font-size: 16px;
        }


        /* =========================================================
   MENU
========================================================= */

        .menu-list {
            display: flex;
            flex-direction: column;

            gap: 12px;
        }

        .menu-item {
            display: flex;
            align-items: center;

            gap: 24px;

            padding: 19px 20px;

            border-radius: 14px;

            text-decoration: none;

            color: #e8e8e8;

            font-size: 19px;
            font-weight: 600;

            transition: .25s ease;
        }

        .menu-item i {
            width: 25px;

            text-align: center;

            font-size: 20px;
        }

        .menu-item:hover {
            background: #222222;
            color: white;
        }

        .menu-item.active {
            background: #c99100;
            color: #151515;
            font-weight: 700;
        }


        /* =========================================================
   OVERLAY
========================================================= */

        .overlay {
            position: fixed;

            top: 0;
            left: 0;

            width: 100%;
            height: 100%;

            background: rgba(0, 0, 0, .55);

            display: none;

            z-index: 999;
        }

        .overlay.active {
            display: block;
        }


        /* =========================================================
   MAIN CONTENT
========================================================= */

        .main-content {
            max-width: 1100px;

            margin: 0 auto;

            padding: 35px 30px 100px;
        }


        /* =========================================================
   PAGE HEADER
========================================================= */

        .page-header {
            margin-bottom: 28px;
        }

        .page-header h1 {
            font-size: 32px;

            font-weight: 800;

            margin-bottom: 7px;
        }

        .page-header h1 span {
            color: #b8860b;
        }

        .page-header p {
            color: #777;

            font-size: 15px;
        }


        /* =========================================================
   SEARCH SECTION
========================================================= */

        .search-section {
            background: white;

            border-radius: 18px;

            padding: 18px;

            margin-bottom: 28px;

            box-shadow: 0 8px 25px rgba(0, 0, 0, .06);
        }

        .search-box {
            position: relative;
        }

        .search-box i {
            position: absolute;

            left: 18px;
            top: 50%;

            transform: translateY(-50%);

            color: #888;
        }

        .search-box input {
            width: 100%;

            padding: 16px 20px 16px 50px;

            border: 1px solid #ddd;

            border-radius: 12px;

            outline: none;

            font-family: 'Urbanist', sans-serif;

            font-size: 15px;

            transition: .2s;
        }

        .search-box input:focus {
            border-color: #b8860b;
            box-shadow: 0 0 0 3px rgba(184, 134, 11, .08);
        }


        /* =========================================================
   EQUIPMENT GRID
========================================================= */

        .equipment-grid {
            display: grid;

            grid-template-columns: repeat(3, 1fr);

            gap: 22px;
        }


        /* =========================================================
   EQUIPMENT CARD
========================================================= */

        .equipment-card {
            background: white;

            border-radius: 18px;

            overflow: hidden;

            box-shadow: 0 8px 25px rgba(0, 0, 0, .07);

            transition: .25s;

            animation: fadeIn .3s ease;
        }

        .equipment-card:hover {
            transform: translateY(-5px);

            box-shadow: 0 12px 30px rgba(0, 0, 0, .10);
        }

        @keyframes fadeIn {

            from {
                opacity: 0;
                transform: translateY(5px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }

        }


        /* =========================================================
   EQUIPMENT IMAGE
========================================================= */

        .equipment-image {
            height: 200px;

            background: #1a1a1a;

            overflow: hidden;

            position: relative;
        }

        .equipment-image img {
            width: 100%;
            height: 100%;

            object-fit: cover;

            display: block;
        }

        .no-image {
            width: 100%;
            height: 100%;

            display: flex;

            flex-direction: column;

            align-items: center;
            justify-content: center;

            color: #b8860b;
        }

        .no-image i {
            font-size: 55px;

            margin-bottom: 10px;
        }

        .no-image p {
            color: #888;

            font-size: 13px;
        }


        /* =========================================================
   STATUS BADGE
========================================================= */

        .status-badge {
            position: absolute;

            top: 14px;
            right: 14px;

            padding: 8px 12px;

            border-radius: 20px;

            font-size: 12px;

            font-weight: 700;

            z-index: 2;
        }


        /* AVAILABLE */

        .status-available {
            background: #dff3e5;
            color: #218838;
        }


        /* MAINTENANCE */

        .status-maintenance {
            background: #fff1d6;
            color: #b57600;
        }


        /* OUT OF SERVICE */

        .status-out {
            background: #f8dddd;
            color: #c0392b;
        }


        /* =========================================================
   CARD CONTENT
========================================================= */

        .equipment-info {
            padding: 20px;
        }

        .equipment-info h3 {
            font-size: 20px;

            margin-bottom: 8px;

            font-weight: 800;
        }

        .equipment-code {
            color: #999;

            font-size: 12px;

            margin-bottom: 15px;
        }

        .info-row {
            display: flex;

            align-items: center;

            gap: 9px;

            margin-bottom: 10px;

            font-size: 14px;

            color: #666;
        }

        .info-row i {
            color: #b8860b;

            width: 18px;

            text-align: center;
        }

        .description {
            margin-top: 15px;

            padding-top: 15px;

            border-top: 1px solid #eee;

            color: #777;

            font-size: 13px;

            line-height: 1.6;
        }


        /* =========================================================
   EMPTY DATA
========================================================= */

        .empty-equipment {
            grid-column: 1/-1;

            text-align: center;

            background: white;

            padding: 60px 20px;

            border-radius: 18px;

            box-shadow: 0 5px 18px rgba(0, 0, 0, .05);
        }

        .empty-equipment i {
            font-size: 60px;

            color: #b8860b;

            margin-bottom: 18px;
        }

        .empty-equipment h3 {
            margin-bottom: 8px;

            font-size: 21px;
        }

        .empty-equipment p {
            color: #888;

            font-size: 14px;
        }


        /* =========================================================
   NO SEARCH RESULT
========================================================= */

        .no-result {
            display: none;

            text-align: center;

            background: white;

            border-radius: 18px;

            padding: 35px 20px;

            color: #777;

            margin-top: 20px;

            box-shadow: 0 5px 18px rgba(0, 0, 0, .05);
        }

        .no-result i {
            font-size: 35px;

            color: #b8860b;

            margin-bottom: 10px;
        }


        /* =========================================================
   QR BUTTON
========================================================= */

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

            color: #222;

            display: flex;

            align-items: center;
            justify-content: center;

            font-size: 24px;

            cursor: pointer;

            box-shadow: 0 5px 15px rgba(0, 0, 0, .15);

            transition: .2s;
        }

        .qr-button:hover {
            background: #b8860b;

            color: #111;

            transform: scale(1.05);
        }


        /* =========================================================
   MOBILE / TABLET
========================================================= */

        @media(max-width:1000px) {

            .equipment-grid {
                grid-template-columns: repeat(2, 1fr);
            }

        }


        @media(max-width:768px) {

            .top-header {
                height: 75px;

                padding: 0 22px;
            }

            .logo-title {
                font-size: 18px;
            }

            .header-actions {
                gap: 12px;
            }

            .reminder-btn {
                width: 42px;
                height: 42px;
                font-size: 19px;
            }

            .profile-btn {
                width: 42px;
                height: 42px;

                font-size: 19px;
            }

            .sidebar {
                width: 300px;

                left: -320px;
            }

            .sidebar.active {
                left: 0;
            }

            .main-content {
                width: 100%;

                padding: 25px 16px 100px;
            }

            .page-header h1 {
                font-size: 27px;
            }

            .equipment-grid {
                grid-template-columns: 1fr;
            }

            .equipment-image {
                height: 210px;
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


        @media(max-width:400px) {

            .sidebar {
                width: 285px;
                left: -305px;
            }

            .sidebar-header h2 {
                font-size: 23px;
            }

            .menu-item {
                font-size: 17px;
                padding: 17px 18px;
            }

            .member-profile {
                padding: 17px;
            }

            .page-header h1 {
                font-size: 25px;
            }

        }

        /* DAMAGE REPORT ADDITIONS */
        .report-btn {
            margin-top: 16px;
            width: 100%;
            border: 1px solid #b8860b;
            background: #fff9e8;
            color: #8a6100;
            padding: 12px;
            border-radius: 10px;
            font: 700 14px 'Urbanist', sans-serif;
            cursor: pointer;
        }

        .report-btn:hover {
            background: #b8860b;
            color: #111;
        }

        .report-alert {
            padding: 14px 18px;
            border-radius: 12px;
            margin-bottom: 20px;
            background: #e4f7e9;
            color: #17632c;
            font-weight: 700;
        }

        .report-alert.error {
            background: #ffe8e8;
            color: #a51f1f;
        }

        /* REPORT DAMAGE POPUP */

        .report-modal {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.65);
            z-index: 9999;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .report-modal.open {
            display: flex;
        }

        .report-modal-content {
            background: white;
            width: 100%;
            max-width: 480px;
            padding: 28px;
            border-radius: 18px;
            font-family: 'Urbanist', sans-serif;
            max-height: 90vh;
            overflow-y: auto;
        }

        .report-modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        .report-modal-header h2 {
            font-size: 22px;
            color: #111;
        }

        .report-close {
            background: none;
            border: none;
            font-size: 28px;
            cursor: pointer;
        }

        #reportEquipmentName {
            margin-bottom: 20px;
            font-weight: 600;
            color: #b8860b;
        }

        .report-modal-content label {
            display: block;
            margin: 15px 0 8px;
            font-weight: 600;
        }

        .report-modal-content select,
        .report-modal-content textarea {
            width: 100%;
            padding: 12px;
            border: 1px solid #ddd;
            border-radius: 8px;
            font-family: inherit;
            font-size: 14px;
            box-sizing: border-box;
        }

        .report-modal-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 24px;
        }

        .report-cancel,
        .report-submit {
            padding: 12px 18px;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 600;
        }

        .report-cancel {
            background: #eee;
            color: #111;
        }

        .report-submit {
            background: #b8860b;
            color: white;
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

    </style>

    <link rel="stylesheet" href="assets/css/member.css">

</head>


<body>


    <?php
    require_once __DIR__ . '/components/member_header.php';
    require_once __DIR__ . '/components/member_sidebar.php';
    ?>

    <!-- =========================================================
     MAIN CONTENT
========================================================= -->

    <div class="main-content">


        <!-- PAGE HEADER -->

        <div class="page-header">

            <h1>
                Gym <span>Equipment</span>
            </h1>

            <p>
                Check the availability and status of gym equipment before your workout.
            </p>

        </div>



        <!-- =====================================================
         SEARCH
    ====================================================== -->

        <!-- DAMAGE REPORT FEEDBACK -->
        <?php if ($report_message !== ''): ?>
            <div class="report-alert" role="status">
                <?php echo htmlspecialchars($report_message, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>
        <?php if ($report_error !== ''): ?>
            <div class="report-alert error" role="alert">
                <?php echo htmlspecialchars($report_error, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <div class="search-section">

            <div class="search-box">

                <i class="fa-solid fa-magnifying-glass"></i>

                <input type="text" id="searchEquipment" placeholder="Search equipment name or category..."
                    onkeyup="searchEquipment()">

            </div>

        </div>



        <!-- =====================================================
         EQUIPMENT GRID
    ====================================================== -->

        <div class="equipment-grid" id="equipmentGrid">


            <?php if (
                $equipment_query &&
                mysqli_num_rows($equipment_query) > 0
            ): ?>


                <?php while (
                    $equipment =
                    mysqli_fetch_assoc($equipment_query)
                ): ?>


                    <?php

                    /* -----------------------------------------
                       STATUS CLASS
                    ----------------------------------------- */

                    $status =
                        strtolower(
                            trim($equipment['status'])
                        );

                    $status_class =
                        "status-available";


                    if (
                        $status == "under maintenance" ||
                        $status == "maintenance"
                    ) {

                        $status_class =
                            "status-maintenance";

                    } else if (
                        $status == "out of service" ||
                        $status == "broken" ||
                        $status == "damaged" ||
                        $status == "unavailable"
                    ) {

                        $status_class =
                            "status-out";

                    }

                    ?>


                    <!-- EQUIPMENT CARD -->

                    <div class="equipment-card" data-search="<?php

                    echo htmlspecialchars(strtolower(
                        $equipment['equipment_name']
                        . " "
                        . $equipment['category']
                        . " "
                        . $equipment['location']
                        . " "
                        . $equipment['status']
                    ), ENT_QUOTES, 'UTF-8');

                    ?>">


                        <!-- IMAGE -->

                        <div class="equipment-image">


                            <!-- STATUS -->

                            <div class="status-badge
                                    <?php
                                    echo $status_class;
                                    ?>">

                                <?php
                                echo htmlspecialchars(
                                    $equipment['status']
                                );
                                ?>

                            </div>



                            <?php
                            if (!empty($equipment['image'])):

                                $image_path = "gym_photo/equipment/" . basename($equipment['image']);

                                if (file_exists($image_path)):
                                    ?>

                                    <img src="<?php echo htmlspecialchars($image_path); ?>"
                                        alt="<?php echo htmlspecialchars($equipment['equipment_name']); ?>">

                                    <?php
                                else:
                                    ?>

                                    <div class="no-image">
                                        <i class="fa-solid fa-dumbbell"></i>
                                        <p>Image Not Found</p>
                                    </div>

                                    <?php
                                endif;
                            else:
                                ?>

                                <div class="no-image">
                                    <i class="fa-solid fa-dumbbell"></i>
                                    <p>No Equipment Image</p>
                                </div>

                            <?php endif; ?>



                        </div>



                        <!-- EQUIPMENT INFO -->

                        <div class="equipment-info">


                            <!-- NAME -->

                            <h3>

                                <?php
                                echo htmlspecialchars(
                                    $equipment['equipment_name']
                                );
                                ?>

                            </h3>


                            <!-- CODE -->

                            <div class="equipment-code">

                                Equipment Code:

                                <?php
                                echo htmlspecialchars(
                                    $equipment['equipment_code']
                                );
                                ?>

                            </div>


                            <!-- CATEGORY -->

                            <div class="info-row">

                                <i class="fa-solid fa-layer-group"></i>

                                <span>

                                    <?php
                                    echo htmlspecialchars(
                                        $equipment['category']
                                    );
                                    ?>

                                </span>

                            </div>


                            <!-- LOCATION -->

                            <div class="info-row">

                                <i class="fa-solid fa-location-dot"></i>

                                <span>

                                    <?php
                                    echo htmlspecialchars(
                                        $equipment['location']
                                    );
                                    ?>

                                </span>

                            </div>


                            <!-- DESCRIPTION -->

                            <?php
                            if (
                                !empty(
                                $equipment['description']
                            )
                            ):
                                ?>


                                <div class="description">

                                    <?php
                                    echo htmlspecialchars(
                                        $equipment['description']
                                    );
                                    ?>

                                </div>


                            <?php endif; ?>



                            <button type="button" class="report-btn"
                                onclick='openReport(<?php echo (int) $equipment["id"]; ?>, <?php echo json_encode($equipment["equipment_name"], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>)'>
                                <i class="fa-solid fa-triangle-exclamation"></i> Report Damage
                            </button>

                        </div>

                    </div>


                <?php endwhile; ?>


            <?php else: ?>


                <!-- EMPTY -->

                <div class="empty-equipment">

                    <i class="fa-solid fa-dumbbell"></i>

                    <h3>
                        No Equipment Available
                    </h3>

                    <p>
                        Equipment information has not been added yet.
                    </p>

                </div>


            <?php endif; ?>


        </div>



        <!-- NO SEARCH RESULT -->

        <div class="no-result" id="noResult">

            <i class="fa-solid fa-magnifying-glass"></i>

            <br>

            No equipment found.

        </div>


    </div>



    <!-- =========================================================
     QR BUTTON
========================================================= -->

    <div class="qr-area">

        <button class="qr-button" onclick="window.location.href='member_qr_scanner.php'" title="Scan QR Code">
            <i class="fa-solid fa-qrcode"></i>
        </button>

    </div>



    <!-- =========================================================
     JAVASCRIPT
========================================================= -->

    <script>

        function openReport(id, name) {
            document.getElementById('reportEquipmentId').value = id;
            document.getElementById('reportEquipmentName').textContent = 'Equipment: ' + name;
            document.getElementById('issueType').value = '';
            document.getElementById('damageDescription').value = '';
            document.getElementById('reportModal').classList.add('open');
            document.getElementById('issueType').focus();
        }
        let reportBusy = false;
        const popupTheme = { background: '#1e1e1e', color: '#fff', confirmButtonColor: '#b8860b', cancelButtonColor: '#555' };
        async function askReport(title, text, yes) {
            if (typeof Swal === 'undefined') return confirm(title + '\n' + text);
            return (await Swal.fire({ ...popupTheme, title, text, icon: 'question', showCancelButton: true, confirmButtonText: yes, cancelButtonText: 'No, Cancel', allowOutsideClick: false })).isConfirmed;
        }
        async function closeReport() {
            const modal = document.getElementById('reportModal');
            if (reportBusy || !modal.classList.contains('open')) return;
            reportBusy = true;
            try {
                if (document.getElementById('issueType').value || document.getElementById('damageDescription').value.trim()) {
                    if (!await askReport('Discard Report?', 'Your unsaved report will be discarded.', 'Yes, Discard')) return;
                }
                modal.classList.remove('open');
            } finally { reportBusy = false; }
        }
        document.addEventListener('keydown', e => { if (e.key === 'Escape') closeReport(); });

        /* =========================================================
           OPEN SIDEBAR
        ========================================================= */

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


        /* =========================================================
           CLOSE SIDEBAR
        ========================================================= */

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


        /* =========================================================
           SEARCH EQUIPMENT
        ========================================================= */

        function searchEquipment() {

            let input =
                document
                    .getElementById("searchEquipment")
                    .value
                    .toLowerCase()
                    .trim();


            let cards =
                document
                    .querySelectorAll(".equipment-card");


            let visibleCount = 0;


            cards.forEach(function (card) {

                let searchData =
                    card
                        .getAttribute("data-search");


                if (
                    searchData &&
                    searchData.includes(input)
                ) {

                    card.style.display = "";

                    visibleCount++;

                }

                else {

                    card.style.display = "none";

                }

            });


            let noResult =
                document
                    .getElementById("noResult");


            if (
                cards.length > 0 &&
                visibleCount === 0
            ) {

                noResult.style.display = "block";

            }

            else {

                noResult.style.display = "none";

            }

        }


        /* =========================================================
           CLOSE SIDEBAR AFTER CLICK MENU
        ========================================================= */

        document
            .querySelectorAll(".menu-item")
            .forEach(function (item) {

                item.addEventListener(
                    "click",
                    function () {

                        closeSidebar();

                    }
                );

            });

    </script>
    <!-- REPORT DAMAGE MODAL -->
    <div id="reportModal" class="report-modal">
        <div class="report-modal-content">

            <div class="report-modal-header">
                <h2>Report Equipment Damage</h2>
                <button type="button" onclick="closeReport()" class="report-close">
                    &times;
                </button>
            </div>

            <p id="reportEquipmentName"></p>

            <form method="POST" action="member_equipment.php" id="damageReportForm">
                <input type="hidden" name="submit_damage_report" value="1">
                <input type="hidden" name="csrf"
                    value="<?= htmlspecialchars($_SESSION['equipment_report_csrf'], ENT_QUOTES, 'UTF-8') ?>">

                <input type="hidden" name="equipment_id" id="reportEquipmentId">

                <label for="issueType">Damage Type</label>
                <select name="issue_type" id="issueType" required>
                    <option value="">Select Damage Type</option>
                    <option value="Not Working">Not Working</option>
                    <option value="Damaged Part">Damaged Part</option>
                    <option value="Unusual Noise">Unusual Noise</option>
                    <option value="Safety Concern">Safety Concern</option>
                    <option value="Other">Other</option>
                </select>

                <label for="damageDescription">Description</label>
                <textarea name="description" id="damageDescription" placeholder="Describe the equipment problem..."
                    rows="4" minlength="10" maxlength="1000" required></textarea>

                <div class="report-modal-actions">
                    <button type="button" onclick="closeReport()" class="report-cancel">
                        Cancel
                    </button>

                    <button type="submit" class="report-submit">
                        Submit Report
                    </button>
                </div>

            </form>
        </div>
    </div>

    <script>
        const reportForm = document.getElementById('damageReportForm');
        async function reportAlert(title, text, icon) {
            if (typeof Swal === 'undefined') { alert(title + '\n' + text); return; }
            await Swal.fire({ ...popupTheme, title, text, icon });
        }
        reportForm.addEventListener('submit', async e => {
            e.preventDefault();
            if (reportBusy) return;
            reportBusy = true;
            try {
                const description = document.getElementById('damageDescription');
                const length = Array.from(description.value.trim()).length;
                if (!document.getElementById('issueType').value || length < 10 || length > 1000) {
                    await reportAlert('Invalid Report', 'Please select a damage type and enter 10–1000 characters.', 'error');
                    return;
                }
                if (!await askReport('Submit Damage Report?', 'Send this report to the gym administrator?', 'Yes, Submit')) return;
                reportForm.querySelectorAll('button').forEach(b => b.disabled = true);
                HTMLFormElement.prototype.submit.call(reportForm);
            } finally { reportBusy = false; }
        });
        window.addEventListener('pageshow', e => { if (e.persisted) reportForm.querySelectorAll('button').forEach(b => b.disabled = false); });
        const feedback = document.querySelector('.report-alert.error') || document.querySelector('.report-alert');
        if (feedback) reportAlert(feedback.classList.contains('error') ? 'Unable to Submit' : 'Report Submitted!', feedback.textContent.trim(), feedback.classList.contains('error') ? 'error' : 'success');
    </script>
    <script src="assets/js/member.js"></script>
</body>

</html>