<?php
session_start();
include("connection.php");
date_default_timezone_set("Asia/Kuala_Lumpur");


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


$user_id = $_SESSION['user_id'];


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

$fullname = $member['fullname'];

$member_code = $member['member_code'];
$member_name = $fullname;
$membership_category = $member['membership_category'] ?? 'General';


/* =========================================================
   CURRENT PAGE
========================================================= */

$current_page = basename($_SERVER['PHP_SELF']);


/* =========================================================
   TOTAL CHECK-IN
========================================================= */

$total_query = mysqli_query(
    $conn,
    "SELECT COUNT(*) AS total
     FROM attendance
     WHERE member_id = '$member_id'"
);


$total_data = mysqli_fetch_assoc($total_query);

$total_checkin = $total_data['total'];


/* =========================================================
   CHECK-IN THIS MONTH
========================================================= */

$month_query = mysqli_query(
    $conn,
    "SELECT COUNT(*) AS total
     FROM attendance
     WHERE member_id = '$member_id'
     AND MONTH(check_date) = MONTH(CURDATE())
     AND YEAR(check_date) = YEAR(CURDATE())"
);


$month_data = mysqli_fetch_assoc($month_query);

$monthly_checkin = $month_data['total'];


/* =========================================================
   LATEST CHECK-IN
========================================================= */

$latest_query = mysqli_query(
    $conn,
    "SELECT *
     FROM attendance
     WHERE member_id = '$member_id'
     ORDER BY check_date DESC, check_time DESC
     LIMIT 1"
);


$latest_data = null;


if (
    $latest_query &&
    mysqli_num_rows($latest_query) > 0
) {

    $latest_data = mysqli_fetch_assoc($latest_query);

}


/* =========================================================
   CHECK-IN HISTORY
========================================================= */

$attendance_query = mysqli_query(
    $conn,
    "SELECT *
     FROM attendance
     WHERE member_id = '$member_id'
     ORDER BY check_date DESC, check_time DESC"
);

?>


<!DOCTYPE html>

<html lang="en">


<head>


    <meta charset="UTF-8">


    <meta name="viewport" content="width=device-width, initial-scale=1.0">


    <title>
        Check-in Record - Unique Plus Gym
    </title>


    <!-- =====================================================
     GOOGLE FONT
====================================================== -->

    <link rel="preconnect" href="https://fonts.googleapis.com">


    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>


    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">


    <!-- =====================================================
     FONT AWESOME
====================================================== -->

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">


    <style>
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

            color: #1f1f1f;

        }


        /* =========================================================
   TOP HEADER
========================================================= */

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

        }


        .logo-title {

            font-size: 22px;

            font-weight: 800;

        }


        .logo-title span {

            color: #b8860b;

        }


        /* =========================================================
   PROFILE BUTTON and REMINDER BUTTON
========================================================= */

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

            transition: 0.2s;

        }


        .profile-btn:hover {

            background: #d3a31a;

            transform: scale(1.05);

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
            transition: 0.2s;
        }

        .reminder-btn:hover {
            background: #b8860b;
            color: #111111;
            transform: scale(1.05);
        }

        @media (max-width: 768px) {
            .reminder-btn {
                width: 42px;
                height: 42px;
                font-size: 19px;
            }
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

            transition: 0.3s ease;

            box-shadow: 5px 0 20px rgba(0, 0, 0, 0.4);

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

            margin: 0;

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

            padding: 0;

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

            color: #ffffff;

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

            transition: 0.25s ease;

        }


        .menu-item i {

            width: 25px;

            text-align: center;

            font-size: 20px;

        }


        .menu-item:hover {

            background: #222222;

            color: #ffffff;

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

            background: rgba(0, 0, 0, 0.55);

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

            max-width: 950px;

            margin: 0 auto;

            padding: 35px 30px 100px;

        }


        /* =========================================================
   PAGE HEADER
========================================================= */

        .page-header {

            margin-bottom: 25px;

        }


        .page-header h1 {

            font-size: 32px;

            font-weight: 800;

            margin-bottom: 5px;

        }


        .page-header h1 span {

            color: #b8860b;

        }


        .page-header p {

            color: #777777;

            font-size: 15px;

        }


        /* =========================================================
   SUMMARY GRID
========================================================= */

        .summary-grid {

            display: grid;

            grid-template-columns: repeat(3, 1fr);

            gap: 18px;

            margin-bottom: 25px;

        }


        .summary-card {

            background: #ffffff;

            border-radius: 16px;

            padding: 22px;

            box-shadow: 0 5px 18px rgba(0, 0, 0, 0.08);

        }


        .summary-icon {

            width: 48px;

            height: 48px;

            border-radius: 12px;

            background: #f3e7ca;

            color: #b8860b;

            display: flex;

            align-items: center;

            justify-content: center;

            font-size: 20px;

            margin-bottom: 15px;

        }


        .summary-card h4 {

            color: #777777;

            font-size: 14px;

            margin-bottom: 8px;

        }


        .summary-card h2 {

            font-size: 30px;

            color: #222222;

        }


        /* =========================================================
   LATEST CHECK-IN
========================================================= */

        .latest-card {

            background: #121212;

            border-radius: 20px;

            padding: 28px;

            color: white;

            margin-bottom: 25px;

            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.15);

        }


        .latest-header {

            display: flex;

            justify-content: space-between;

            align-items: center;

            margin-bottom: 20px;

        }


        .latest-header h2 {

            font-size: 21px;

        }


        .status-present {

            background: #1f5c38;

            color: #9ee6b8;

            padding: 8px 15px;

            border-radius: 20px;

            font-size: 13px;

            font-weight: 700;

        }


        .latest-info {

            display: grid;

            grid-template-columns: 1fr 1fr;

            gap: 15px;

        }


        .latest-box {

            background: #262626;

            padding: 18px;

            border-radius: 12px;

        }


        .latest-box span {

            display: block;

            color: #999999;

            font-size: 13px;

            margin-bottom: 7px;

        }


        .latest-box strong {

            font-size: 18px;

        }


        /* =========================================================
   NO LATEST CHECK-IN
========================================================= */

        .latest-empty {

            text-align: center;

            padding: 20px;

            color: #999999;

        }


        .latest-empty i {

            font-size: 40px;

            color: #b8860b;

            margin-bottom: 12px;

        }


        /* =========================================================
   HISTORY CARD
========================================================= */

        .history-card {

            background: #ffffff;

            border-radius: 18px;

            padding: 25px;

            box-shadow: 0 5px 18px rgba(0, 0, 0, 0.08);

        }


        .history-title {

            display: flex;

            justify-content: space-between;

            align-items: center;

            margin-bottom: 20px;

        }


        .history-title h2 {

            font-size: 23px;

        }


        .history-title span {

            color: #b8860b;

            font-size: 14px;

            font-weight: 700;

        }


        /* =========================================================
   RECORD
========================================================= */

        .record {

            display: flex;

            align-items: center;

            justify-content: space-between;

            padding: 18px 0;

            border-bottom: 1px solid #eeeeee;

        }


        .record:last-child {

            border-bottom: none;

        }


        .record-left {

            display: flex;

            align-items: center;

            gap: 15px;

        }


        .record-icon {

            width: 45px;

            height: 45px;

            background: #f4ead5;

            color: #b8860b;

            border-radius: 12px;

            display: flex;

            align-items: center;

            justify-content: center;

            font-size: 18px;

        }


        .record-date {

            font-weight: 700;

            font-size: 16px;

        }


        .record-time {

            color: #777777;

            font-size: 13px;

            margin-top: 5px;

        }


        .present-badge {

            background: #e3f5e8;

            color: #26834b;

            padding: 7px 13px;

            border-radius: 15px;

            font-size: 12px;

            font-weight: 700;

        }


        /* =========================================================
   EMPTY HISTORY
========================================================= */

        .empty-history {

            text-align: center;

            padding: 45px 20px;

            color: #777777;

        }


        .empty-history i {

            display: block;

            font-size: 45px;

            color: #b8860b;

            margin-bottom: 15px;

        }


        .empty-history p {

            font-size: 15px;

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

            color: #222222;

            display: flex;

            align-items: center;

            justify-content: center;

            font-size: 24px;

            cursor: pointer;

            box-shadow: 0 5px 15px rgba(0, 0, 0, 0.15);

            transition: 0.2s;

        }


        .qr-button:hover {

            background: #b8860b;

            color: #111111;

            transform: scale(1.05);

        }


        /* =========================================================
   MOBILE
========================================================= */

        @media(max-width:768px) {

            .sidebar {

                width: 300px;

                left: -320px;

            }


            .sidebar.active {

                left: 0;

            }


            .top-header {

                height: 75px;

                padding: 0 22px;

            }


            .logo-title {

                font-size: 18px;

            }


            .profile-btn {

                width: 42px;

                height: 42px;

                font-size: 19px;

            }


            .main-content {

                width: 100%;

                padding: 25px 12px 100px;

            }


            .page-header {

                padding: 0 4px;

            }


            .page-header h1 {

                font-size: 26px;

            }


            .summary-grid {

                grid-template-columns: 1fr;

                gap: 12px;

            }


            .summary-card {

                padding: 20px;

            }


            .latest-card {

                border-radius: 16px;

                padding: 22px;

            }


            .latest-info {

                grid-template-columns: 1fr;

            }


            .history-card {

                padding: 20px 16px;

                border-radius: 15px;

            }


            .history-title h2 {

                font-size: 21px;

            }


            .record {

                padding: 16px 0;

            }


            .record-icon {

                width: 40px;

                height: 40px;

                font-size: 16px;

            }


            .record-date {

                font-size: 14px;

            }


            .record-time {

                font-size: 12px;

            }


            .present-badge {

                padding: 6px 10px;

                font-size: 11px;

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

    </style>

    <link rel="stylesheet" href="assets/css/member.css">

</head>


<body>


    <?php require_once __DIR__ . '/components/member_header.php'; ?>
    <?php require_once __DIR__ . '/components/member_sidebar.php'; ?>

    <!-- =========================================================
     MAIN CONTENT
========================================================= -->

    <div class="main-content">


        <!-- PAGE HEADER -->

        <div class="page-header">


            <h1>

                Check-in <span>Record</span>

            </h1>


            <p>

                View your gym attendance and check-in history.

            </p>


        </div>



        <!-- =====================================================
         SUMMARY CARDS
    ====================================================== -->

        <div class="summary-grid">


            <!-- TOTAL CHECK-INS -->

            <div class="summary-card">


                <div class="summary-icon">

                    <i class="fa-solid fa-calendar-check"></i>

                </div>


                <h4>

                    Total Check-ins

                </h4>


                <h2>

                    <?php
                    echo $total_checkin;
                    ?>

                </h2>


            </div>



            <!-- THIS MONTH -->

            <div class="summary-card">


                <div class="summary-icon">

                    <i class="fa-solid fa-calendar-days"></i>

                </div>


                <h4>

                    This Month

                </h4>


                <h2>

                    <?php
                    echo $monthly_checkin;
                    ?>

                </h2>


            </div>



            <!-- ATTENDANCE STATUS -->

            <div class="summary-card">


                <div class="summary-icon">

                    <i class="fa-solid fa-user-check"></i>

                </div>


                <h4>

                    Attendance Status

                </h4>


                <h2>

                    Active

                </h2>


            </div>


        </div>



        <!-- =====================================================
         LATEST CHECK-IN
    ====================================================== -->

        <div class="latest-card">


            <div class="latest-header">


                <h2>

                    Latest Check-in

                </h2>


                <?php

                if ($latest_data) {

                    ?>


                    <div class="status-present">

                        <?php

                        echo htmlspecialchars(
                            $latest_data['status']
                        );

                        ?>

                    </div>


                    <?php

                }

                ?>


            </div>



            <?php

            if ($latest_data) {

                ?>


                <div class="latest-info">


                    <!-- DATE -->

                    <div class="latest-box">


                        <span>

                            <i class="fa-solid fa-calendar"></i>

                            Check-in Date

                        </span>


                        <strong>

                            <?php

                            echo date(
                                "d M Y",
                                strtotime(
                                    $latest_data['check_date']
                                )
                            );

                            ?>

                        </strong>


                    </div>



                    <!-- TIME -->

                    <div class="latest-box">


                        <span>

                            <i class="fa-solid fa-clock"></i>

                            Check-in Time

                        </span>


                        <strong>

                            <?php

                            echo date(
                                "h:i A",
                                strtotime(
                                    $latest_data['check_time']
                                )
                            );

                            ?>

                        </strong>


                    </div>


                </div>


                <?php

            } else {

                ?>


                <div class="latest-empty">


                    <i class="fa-solid fa-calendar-xmark"></i>


                    <p>

                        No check-in record available.

                    </p>


                </div>


                <?php

            }


            ?>


        </div>



        <!-- =====================================================
         CHECK-IN HISTORY
    ====================================================== -->

        <div class="history-card">


            <div class="history-title">


                <h2>

                    Check-in History

                </h2>


                <span>

                    <?php
                    echo $total_checkin;
                    ?>

                    Records

                </span>


            </div>



            <?php

            if (
                $attendance_query &&
                mysqli_num_rows($attendance_query) > 0
            ) {

                ?>


                <?php

                while (
                    $attendance =
                    mysqli_fetch_assoc(
                        $attendance_query
                    )
                ) {

                    ?>


                    <div class="record">


                        <!-- LEFT -->

                        <div class="record-left">


                            <div class="record-icon">

                                <i class="fa-solid fa-door-open"></i>

                            </div>


                            <div>


                                <div class="record-date">

                                    <?php

                                    echo date(
                                        "d F Y",
                                        strtotime(
                                            $attendance['check_date']
                                        )
                                    );

                                    ?>

                                </div>


                                <div class="record-time">

                                    <i class="fa-solid fa-clock"></i>

                                    <?php

                                    echo date(
                                        "h:i A",
                                        strtotime(
                                            $attendance['check_time']
                                        )
                                    );

                                    ?>

                                </div>


                            </div>


                        </div>



                        <!-- STATUS -->

                        <div class="present-badge">

                            <?php

                            echo htmlspecialchars(
                                $attendance['status']
                            );

                            ?>

                        </div>


                    </div>


                    <?php

                }

                ?>


                <?php

            } else {

                ?>


                <div class="empty-history">


                    <i class="fa-solid fa-calendar-xmark"></i>


                    <p>

                        You do not have any check-in
                        record yet.

                    </p>


                </div>


                <?php

            }


            ?>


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



    <script src="assets/js/member.js"></script>

</body>

</html>