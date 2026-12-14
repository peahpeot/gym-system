<?php
session_start();
date_default_timezone_set("Asia/Kuala_Lumpur");
include("connection.php");

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}
if (!isset($_SESSION['role']) || strtolower($_SESSION['role']) !== 'member') {
    header("Location: dashboard.php");
    exit();
}

function safeText($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$user_id = (int) $_SESSION['user_id'];
$memberStmt = mysqli_prepare($conn, "SELECT id, fullname, member_code FROM members WHERE user_id = ? LIMIT 1");
mysqli_stmt_bind_param($memberStmt, 'i', $user_id);
mysqli_stmt_execute($memberStmt);
$member = mysqli_fetch_assoc(mysqli_stmt_get_result($memberStmt));
mysqli_stmt_close($memberStmt);
if (!$member) {
    die("Member profile not found. Please contact the gym administrator.");
}
$member_id = (int) $member['id'];
$fullname = $member['fullname'];
$member_name = $fullname;
$membership_category = 'Gym Member';
$member_code = $member['member_code'];
$current_page = basename($_SERVER['PHP_SELF']);

require_once __DIR__ . '/subscription_status.php';
refreshSubscriptionStatuses($conn);
$today = date('Y-m-d');
function reminderRows($conn, $sql, $types, ...$args) {
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$args);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}
// Prefer an active subscription, otherwise the latest expired subscription.
$subscriptionStmt = mysqli_prepare(
    $conn,
    "SELECT id, plan_type, start_date, end_date
     FROM subscriptions WHERE member_id = ? AND start_date <= ?
       AND end_date >= start_date AND status IN ('Active','Expired')
     ORDER BY CASE WHEN end_date >= ? THEN 0 ELSE 1 END, end_date DESC, id DESC LIMIT 1"
);
mysqli_stmt_bind_param($subscriptionStmt, 'iss', $member_id, $today, $today);
mysqli_stmt_execute($subscriptionStmt);
$subscription = mysqli_fetch_assoc(mysqli_stmt_get_result($subscriptionStmt));
mysqli_stmt_close($subscriptionStmt);
$currentSubscriptionId = $subscription ? (int) $subscription['id'] : 0;
$upcoming = reminderRows($conn, "SELECT s.*, EXISTS(SELECT 1 FROM subscription_requests r JOIN payments p ON p.id=r.payment_id AND p.member_id=s.member_id AND p.subscription_id=s.id AND p.plan_type=s.plan_type AND p.amount=r.amount AND p.payment_type='Member' WHERE r.new_subscription_id=s.id AND r.member_id=s.member_id AND r.requested_plan=s.plan_type AND r.status='Scheduled' AND r.amount=s.amount) AS verified_payment FROM subscriptions s WHERE s.member_id=? AND s.start_date>? ORDER BY s.start_date,s.id LIMIT 1", 'is', $member_id,$today)[0] ?? null;
$requests = reminderRows($conn, "SELECT id,status FROM subscription_requests WHERE member_id=? AND status IN ('Pending','Awaiting Payment','Payment Pending','Scheduled') ORDER BY id DESC", 'i',$member_id);
$manualPending = (bool) reminderRows($conn,"SELECT id FROM payment_requests WHERE member_id=? AND status='Pending' LIMIT 1",'i',$member_id);
$stripePending = (bool) reminderRows($conn,"SELECT id FROM stripe_payments WHERE member_id=? AND status='Pending' LIMIT 1",'i',$member_id);
$blocked = $upcoming || $requests || $manualPending || $stripePending;
$canProceed = !$upcoming && !$manualPending && !$stripePending && count($requests)===1 && $requests[0]['status']==='Awaiting Payment';
$daysCurrent = $subscription ? (int)(new DateTimeImmutable($today))->diff(new DateTimeImmutable($subscription['end_date']))->format('%r%a') : null;


// Only reminders actually sent by admin are displayed.
$reminderStmt = mysqli_prepare(
    $conn,
    "SELECT r.id, r.subscription_id, r.title, r.message, r.reminder_status,
            r.sent_at, s.plan_type, s.start_date, s.end_date
     FROM reminders r
     INNER JOIN subscriptions s ON s.id = r.subscription_id
     WHERE r.member_id = ? AND s.member_id = ? AND r.reminder_status = 'Sent'
     ORDER BY r.sent_at DESC, r.id DESC"
);
mysqli_stmt_bind_param($reminderStmt, 'ii', $member_id, $member_id);
mysqli_stmt_execute($reminderStmt);
$reminders = mysqli_fetch_all(mysqli_stmt_get_result($reminderStmt), MYSQLI_ASSOC);
mysqli_stmt_close($reminderStmt);

$currentReminders = [];
$pastReminders = [];
foreach ($reminders as $reminder) {
    if ((int) $reminder['subscription_id'] === $currentSubscriptionId && !$blocked && $daysCurrent <= 7) {
        $currentReminders[] = $reminder;
    } else {
        $pastReminders[] = $reminder;
    }
}
?>

<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Membership Reminder - Unique Plus Gym</title>


    <!-- GOOGLE FONT -->

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">


    <!-- FONT AWESOME -->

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
   PROFILE BUTTON AND REMINDER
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
   REMINDER CARD
========================================================= */

        .reminder-card {
            border-radius: 20px;
            padding: 28px;
            margin-bottom: 25px;
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.08);
        }

        .reminder-card.active {
            background: #ffffff;
            border-left: 6px solid #26834b;
        }

        .reminder-card.warning {
            background: #fff9ed;
            border-left: 6px solid #d99b00;
        }

        .reminder-card.expired {
            background: #fff2f2;
            border-left: 6px solid #c0392b;
        }

        .reminder-card.no-membership {
            background: #ffffff;
            border-left: 6px solid #777777;
        }

        .reminder-top {
            display: flex;
            align-items: center;
            gap: 18px;
            margin-bottom: 25px;
        }

        .reminder-icon {
            width: 58px;
            height: 58px;
            min-width: 58px;
            border-radius: 15px;
            background: #f4ead5;
            color: #b8860b;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 24px;
        }

        .reminder-text {
            flex: 1;
        }

        .reminder-text h2 {
            font-size: 22px;
            margin-bottom: 7px;
        }

        .reminder-text p {
            color: #777;
            font-size: 14px;
            line-height: 1.5;
        }

        .status-badge {
            background: #222;
            color: white;
            padding: 8px 15px;
            border-radius: 20px;
            font-size: 13px;
            font-weight: 700;
            white-space: nowrap;
        }

        .reminder-card.active .status-badge {
            background: #e3f5e8;
            color: #26834b;
        }

        .reminder-card.warning .status-badge {
            background: #fff0c2;
            color: #9a6800;
        }

        .reminder-card.expired .status-badge {
            background: #ffdede;
            color: #b02a20;
        }

        .reminder-card.no-membership .status-badge {
            background: #eeeeee;
            color: #666666;
        }


        /* =========================================================
   MEMBERSHIP INFO
========================================================= */

        .membership-info {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
            margin-bottom: 25px;
        }

        .info-box {
            background: rgba(255, 255, 255, 0.7);
            border: 1px solid #eeeeee;
            padding: 18px;
            border-radius: 13px;
        }

        .info-box span {
            display: block;
            color: #777;
            font-size: 13px;
            margin-bottom: 7px;
        }

        .info-box strong {
            font-size: 17px;
        }


        /* =========================================================
   RENEW BUTTON
========================================================= */

        .renew-btn {
            width: 100%;
            padding: 16px;
            background: #b8860b;
            color: #111111;
            text-decoration: none;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            font-weight: 800;
            transition: 0.2s;
        }

        .renew-btn:hover {
            background: #a87508;
            transform: translateY(-2px);
        }


        /* =========================================================
   DAYS REMAINING
========================================================= */

        .days-card {
            background: #111111;
            border-radius: 20px;
            padding: 30px;
            text-align: center;
            color: white;
            margin-bottom: 25px;
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.15);
        }

        .days-card h4 {
            color: #aaaaaa;
            font-size: 14px;
            margin-bottom: 12px;
        }

        .days-number {
            font-size: 52px;
            font-weight: 800;
            color: #b8860b;
            margin-bottom: 5px;
        }

        .days-label {
            color: #dddddd;
            font-size: 14px;
        }


        /* =========================================================
   REMINDER INFORMATION
========================================================= */

        .info-card {
            background: white;
            border-radius: 18px;
            padding: 25px;
            box-shadow: 0 5px 18px rgba(0, 0, 0, .07);
        }

        .info-card h2 {
            font-size: 21px;
            margin-bottom: 20px;
        }

        .info-item {
            display: flex;
            align-items: flex-start;
            gap: 15px;
            padding: 15px 0;
            border-bottom: 1px solid #eee;
        }

        .info-item:last-child {
            border-bottom: none;
        }

        .info-item i {
            width: 40px;
            height: 40px;
            min-width: 40px;
            background: #f4ead5;
            color: #b8860b;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .info-item strong {
            display: block;
            margin-bottom: 5px;
        }

        .info-item p {
            color: #777;
            font-size: 14px;
            line-height: 1.5;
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

            .reminder-card {
                padding: 22px;
                border-radius: 16px;
            }

            .reminder-top {
                align-items: flex-start;
                flex-wrap: wrap;
            }

            .reminder-text {
                min-width: calc(100% - 76px);
            }

            .status-badge {
                margin-left: 76px;
                margin-top: -10px;
            }

            .membership-info {
                grid-template-columns: 1fr;
            }

            .days-card {
                padding: 25px;
            }

            .days-number {
                font-size: 45px;
            }

            .info-card {
                padding: 20px 16px;
                border-radius: 15px;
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

        /* Admin-sent reminders; retain the original member layout. */
        .empty-reminder {
            background: #fff;
            border-radius: 20px;
            padding: 45px 25px;
            text-align: center;
            box-shadow: 0 8px 20px rgba(0, 0, 0, .08);
            margin-bottom: 25px;
        }

        .empty-reminder i {
            font-size: 40px;
            color: #b8860b;
            margin-bottom: 18px;
        }

        .empty-reminder h2 {
            font-size: 23px;
            margin-bottom: 12px;
        }

        .empty-reminder p {
            color: #777;
            line-height: 1.6;
        }

        .sent-time {
            color: #777;
            font-size: 13px;
            margin-top: 12px;
            display: block;
        }

        .reminder-card {
            margin-bottom: 20px;
        }

        .reminder-card .reminder-text p {
            white-space: pre-line;
        }

        .reminder-card.history {
            background: #fff;
            border-left: 6px solid #999;
        }

        .reminder-card.history .status-badge {
            background: #eee;
            color: #555;
        }

        .section-heading {
            font-size: 21px;
            font-weight: 800;
            margin: 25px 0 15px;
        }

        .info-card {
            margin-top: 25px;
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

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>


<body>

    <?php
    require_once __DIR__ . '/components/member_header.php';
    require_once __DIR__ . '/components/member_sidebar.php';
    ?>

    <div class="main-content">
        <div class="page-header">
            <h1>Membership <span>Reminder</span></h1>
            <p>View membership reminders sent by the gym administrator.</p>
        </div>

        <?php if ($subscription || $blocked): ?>
            <div class="reminder-card active">
                <h2 class="section-heading" style="margin-top:0">Current Membership</h2>
                <?php if ($subscription): ?>
                <div class="membership-info">
                    <div class="info-box"><span>Plan</span><strong><?= safeText($subscription['plan_type']) ?></strong></div>
                    <div class="info-box"><span>Expiry Date</span><strong><?= safeText(date('d M Y',strtotime($subscription['end_date']))) ?></strong></div>
                    <div class="info-box"><span>Status / Days Remaining</span><strong><?= $daysCurrent < 0 ? 'Expired' : 'Active · '. $daysCurrent .' day(s)' ?></strong></div>
                </div>
                <?php else: ?><p>No current subscription.</p><?php endif; ?>
                <?php if ($upcoming): ?>
                    <h2 class="section-heading">Upcoming Subscription</h2>
                    <div class="membership-info">
                        <div class="info-box"><span>Next Plan</span><strong><?= safeText($upcoming['plan_type']) ?></strong></div>
                        <div class="info-box"><span>Start Date</span><strong><?= safeText(date('d M Y',strtotime($upcoming['start_date']))) ?></strong></div>
                        <div class="info-box"><span>Payment Status</span><strong><?= $upcoming['verified_payment'] ? 'Paid' : 'Requires review' ?></strong></div>
                    </div>
                    <p><?= $upcoming['verified_payment'] ? 'Your upcoming membership has already been paid. No renewal payment is required at this time.' : 'An upcoming subscription requires administrator review. Do not pay again.' ?></p>
                <?php elseif ($manualPending || $stripePending): ?>
                    <p>A payment is awaiting verification. Please do not pay again.</p>
                <?php elseif ($requests): ?>
                    <p>Change Plan: <?= safeText($requests[0]['status']) ?>. Please resolve your existing request before renewing.</p>
                    <?php if ($canProceed): ?><a class="renew-btn" data-purpose="change" href="member_payment.php?subscription_request_id=<?= (int)$requests[0]['id'] ?>">Proceed to Payment</a><?php endif; ?>
                <?php endif; ?>
                <?php if ($blocked): ?><button type="button" class="renew-btn" disabled style="background:#ddd;color:#777;cursor:not-allowed;margin-top:12px">Renew Now</button><?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if (empty($currentReminders)): ?>
            <div class="empty-reminder">
                <i class="fa-regular fa-bell-slash"></i>
                <h2>No Current Reminders</h2>
                <p>There are no current actionable reminders. Previously received reminders may appear in Reminder History.</p>
            </div>
        <?php else: ?>
            <?php foreach ($currentReminders as $reminder):
                $days = (int) floor((strtotime($reminder['end_date']) - strtotime(date('Y-m-d'))) / 86400);
                $isExpired = $days < 0;
                $className = $isExpired ? 'expired' : ($days <= 7 ? 'warning' : 'active');
                $statusName = $isExpired ? 'Expired' : ($days === 0 ? 'Expires Today' : ($days <= 7 ? 'Expiring Soon' : 'Active'));
                ?>
                <div class="reminder-card <?= $className ?>">
                    <div class="reminder-top">
                        <div class="reminder-icon"><i class="fa-solid fa-bell"></i></div>
                        <div class="reminder-text">
                            <h2><?= safeText($reminder['title']) ?></h2>
                            <p><?= safeText($reminder['message']) ?></p>
                            <span class="sent-time"><i class="fa-regular fa-clock"></i> Sent by admin:
                                <?= safeText(date('d M Y, h:i A', strtotime($reminder['sent_at']))) ?></span>
                        </div>
                        <div class="status-badge"><?= safeText($statusName) ?></div>
                    </div>
                    <div class="membership-info">
                        <div class="info-box"><span>Plan</span><strong><?= safeText(ucfirst($reminder['plan_type'])) ?></strong>
                        </div>
                        <div class="info-box"><span>Start
                                Date</span><strong><?= safeText(date('d M Y', strtotime($reminder['start_date']))) ?></strong>
                        </div>
                        <div class="info-box"><span>Expiry
                                Date</span><strong><?= safeText(date('d M Y', strtotime($reminder['end_date']))) ?></strong>
                        </div>
                    </div>
                    <?php if ($days <= 7 && !$blocked): ?>
                        <a href="member_payment.php" class="renew-btn" data-plan="<?= safeText($reminder['plan_type']) ?>"><i
                                class="fa-solid fa-rotate"></i> Renew Now</a>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if (!empty($pastReminders)): ?>
            <h2 class="section-heading">Reminder History</h2>
            <?php foreach ($pastReminders as $reminder): ?>
                <div class="reminder-card history">
                    <div class="reminder-top">
                        <div class="reminder-icon"><i class="fa-solid fa-clock-rotate-left"></i></div>
                        <div class="reminder-text">
                            <h2><?= safeText($reminder['title']) ?></h2>
                            <p><?= safeText($reminder['message']) ?></p>
                            <span class="sent-time">Sent:
                                <?= safeText(date('d M Y, h:i A', strtotime($reminder['sent_at']))) ?></span>
                        </div>
                        <div class="status-badge">History</div>
                    </div>
                    <div class="membership-info">
                        <div class="info-box"><span>Plan</span><strong><?= safeText(ucfirst($reminder['plan_type'])) ?></strong>
                        </div>
                        <div class="info-box"><span>Start
                                Date</span><strong><?= safeText(date('d M Y', strtotime($reminder['start_date']))) ?></strong>
                        </div>
                        <div class="info-box"><span>Expiry
                                Date</span><strong><?= safeText(date('d M Y', strtotime($reminder['end_date']))) ?></strong>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <div class="info-card">
            <h2>Reminder Information</h2>
            <div class="info-item">
                <i class="fa-solid fa-bell"></i>
                <div><strong>Admin Reminder</strong>
                    <p>Membership reminders appear here only after the gym administrator sends them.</p>
                </div>
            </div>
            <div class="info-item">
                <i class="fa-solid fa-calendar-days"></i>
                <div><strong>Expiry Date</strong>
                    <p>Check your subscription expiry date and renew before access is interrupted.</p>
                </div>
            </div>
            <div class="info-item">
                <i class="fa-solid fa-rotate"></i>
                <div><strong>Renew Membership</strong>
                    <p>Use Renew Now to continue to the payment page and begin renewal.</p>
                </div>
            </div>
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

    <script src="assets/js/member.js"></script>
    <script>
        let renewalBusy = false;
        document.querySelectorAll('a.renew-btn').forEach(link => {
            link.addEventListener('click', async event => {
                event.preventDefault();
                if (renewalBusy) return;
                renewalBusy = true;
                const change = link.dataset.purpose === 'change';
                const message = change ? 'Continue to the approved Change Plan payment page? No payment will be made at this step.' : 'Continue to the payment page to renew your membership? No payment will be made at this step.';
                try {
                    const confirmed = typeof Swal !== 'undefined'
                        ? (await Swal.fire({
                            title: change ? 'Proceed to Payment?' : 'Renew Membership?', text: message, icon: 'question',
                            background: '#1e1e1e', color: '#ffffff',
                            showCancelButton: true, confirmButtonColor: '#b8860b',
                            cancelButtonColor: '#555555', confirmButtonText: 'Yes, Proceed',
                            cancelButtonText: 'No, Cancel', reverseButtons: true
                        })).isConfirmed
                        : window.confirm(message);
                    if (confirmed) window.location.href = link.href;
                } finally { renewalBusy = false; }
            });
        });
    </script>


</body>

</html>