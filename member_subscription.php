<?php
session_start();
require_once "connection.php";
// Generate CSRF token for membership payment
if (empty($_SESSION['payment_csrf'])) {
    $_SESSION['payment_csrf'] = bin2hex(random_bytes(32));
}
if (empty($_SESSION['plan_csrf'])) {
    $_SESSION['plan_csrf'] = bin2hex(random_bytes(32));
}
date_default_timezone_set("Asia/Kuala_Lumpur");

/* =========================================
   MEMBER AUTHENTICATION
========================================= */
if (
    !isset($_SESSION['user_id']) ||
    !isset($_SESSION['role']) ||
    strtolower($_SESSION['role']) !== 'member'
) {
    header("Location: login.php");
    exit();
}

$user_id = (int) $_SESSION['user_id'];

/* =========================================
   GET MEMBER
========================================= */
$stmt = mysqli_prepare(
    $conn,
    "SELECT id, fullname, membership_category
     FROM members
     WHERE user_id = ?
     LIMIT 1"
);

mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$member = mysqli_fetch_assoc($result);
mysqli_stmt_close($stmt);

if (!$member) {
    die("Member profile not found. Please contact the gym administrator.");
}

$member_id = (int) $member['id'];
$member_name = $member['fullname'];
require_once __DIR__ . '/subscription_status.php';
require_once __DIR__ . '/subscription_activation.php';
refreshSubscriptionStatuses($conn);
// Subscription created by admin and awaiting payment (no dates until paid).
$pending_payment = findPendingPaymentSubscription($conn, $member_id);

// Find any upcoming subscription, including records requiring review.
$todayDate = date('Y-m-d');
$stmt = $conn->prepare("SELECT s.*, EXISTS(SELECT 1 FROM subscription_requests r JOIN payments p ON p.id=r.payment_id AND p.member_id=r.member_id AND p.subscription_id=s.id AND p.plan_type=r.requested_plan AND p.amount=r.amount AND p.payment_type='Member' WHERE r.new_subscription_id=s.id AND r.member_id=s.member_id AND r.requested_plan=s.plan_type AND r.status='Scheduled') AS verified_payment FROM subscriptions s WHERE s.member_id=? AND s.start_date>? AND s.status='Scheduled' ORDER BY s.start_date,s.id LIMIT 1");
$stmt->bind_param('is', $member_id, $todayDate);
$stmt->execute();
$upcoming = $stmt->get_result()->fetch_assoc();
$stmt->close();

/* =========================================
   VERIFIED MEMBERSHIP CATEGORY AND PRICES
========================================= */
$membership_category = ($member['membership_category'] ?? 'General') === 'Student'
    ? 'Student' : 'General';

// Load currently active plans and category-specific prices from the database.
$plans = [];
$planStmt = $conn->prepare(
    "SELECT id, plan_name, duration_months, general_price, student_price
     FROM subscription_plans
     WHERE is_active = 1
     ORDER BY duration_months ASC, id ASC"
);
$planStmt->execute();
$planResult = $planStmt->get_result();

while ($planRow = $planResult->fetch_assoc()) {
    $planName = trim((string) $planRow['plan_name']);
    if ($planName === '') {
        continue;
    }

    $durationMonths = (int) $planRow['duration_months'];
    $price = $membership_category === 'Student'
        ? (float) $planRow['student_price']
        : (float) $planRow['general_price'];

    $plans[$planName] = [
        'id' => (int) $planRow['id'],
        'price' => $price,
        'duration_months' => $durationMonths,
        'period' => '/' . $durationMonths . ($durationMonths === 1 ? ' Month' : ' Months')
    ];
}
$planStmt->close();

/* =========================================
   GET LATEST SUBSCRIPTION
========================================= */
function getSubscription($conn, $member_id)
{
    $stmt = mysqli_prepare(
        $conn,
        "SELECT *
         FROM subscriptions
         WHERE member_id = ?
         AND start_date <= ?
         ORDER BY CASE WHEN end_date >= ? THEN 0 ELSE 1 END, end_date DESC, id DESC
         LIMIT 1"
    );

    $today = date("Y-m-d");
    mysqli_stmt_bind_param($stmt, "iss", $member_id, $today, $today);
    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);
    $subscription = mysqli_fetch_assoc($result);

    mysqli_stmt_close($stmt);

    return $subscription ?: null;
}

/* =========================================
   REQUEST PLAN CHANGE (ADMIN APPROVAL REQUIRED)
========================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_plan_change'])) {
    if (!is_string($_POST['plan_csrf'] ?? null) || !hash_equals($_SESSION['plan_csrf'], $_POST['plan_csrf'])) {
        $_SESSION['plan_message'] = ['type' => 'error', 'text' => 'Invalid request. Please refresh and try again.'];
        header('Location: member_subscription.php');
        exit();
    }
    $new_plan_id = filter_var($_POST['new_plan_id'] ?? null, FILTER_VALIDATE_INT);
    $newPlanRow = null;

    if ($new_plan_id) {
        $planLookup = $conn->prepare(
            "SELECT id, plan_name, duration_months, general_price, student_price
             FROM subscription_plans
             WHERE id = ? AND is_active = 1
             LIMIT 1"
        );
        $planLookup->bind_param('i', $new_plan_id);
        $planLookup->execute();
        $newPlanRow = $planLookup->get_result()->fetch_assoc();
        $planLookup->close();
    }

    $new_plan = $newPlanRow ? trim((string) $newPlanRow['plan_name']) : '';
    $new_plan_price = $newPlanRow
        ? (float) ($membership_category === 'Student' ? $newPlanRow['student_price'] : $newPlanRow['general_price'])
        : 0.0;
    $subscription = getSubscription($conn, $member_id);

    if ($pending_payment) {
        $_SESSION['plan_message'] = ['type' => 'error', 'text' => 'Please complete payment for your pending subscription first.'];
    } elseif (!$newPlanRow || $new_plan === '') {
        $_SESSION['plan_message'] = ['type' => 'error', 'text' => 'Please select a valid active membership plan.'];
    } elseif ($upcoming) {
        $_SESSION['plan_message'] = ['type' => 'error', 'text' => 'You already have an upcoming subscription.'];
    } elseif (!$subscription) {
        $_SESSION['plan_message'] = ['type' => 'error', 'text' => 'You do not have a subscription to change.'];

    } elseif (
        !in_array(
            $subscription['plan_type'] ?? '',
            ['Weekly', 'Monthly', '3 Months', 'Yearly'],
            true
        )
    ) {
        $_SESSION['plan_message'] = [
            'type' => 'error',
            'text' => 'Your current membership plan is invalid. Please contact the administrator.'
        ];
    } elseif (strcasecmp(trim((string) $subscription['plan_type']), $new_plan) === 0) {
        $_SESSION['plan_message'] = ['type' => 'error', 'text' => 'You are already subscribed to this plan.'];
    } else {
        $pending_stmt = mysqli_prepare(
            $conn,
            "SELECT id FROM subscription_requests WHERE member_id = ? AND status IN ('Pending','Awaiting Payment','Payment Pending','Scheduled') LIMIT 1"
        );
        mysqli_stmt_bind_param($pending_stmt, 'i', $member_id);
        mysqli_stmt_execute($pending_stmt);
        $has_pending = mysqli_num_rows(mysqli_stmt_get_result($pending_stmt)) > 0;
        mysqli_stmt_close($pending_stmt);

        if ($has_pending) {
            $_SESSION['plan_message'] = ['type' => 'error', 'text' => 'You already have an unfinished plan change request.'];
        } else {
            // Price and plan ID are read from the active database plan, never from browser input.
            $amount = $new_plan_price;
            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO subscription_requests (member_id, plan_id, current_plan, requested_plan, amount, request_date, status)
                 VALUES (?, ?, ?, ?, ?, NOW(), 'Pending')"
            );
            $old_plan = $subscription['plan_type'];
            mysqli_stmt_bind_param($stmt, 'iissd', $member_id, $new_plan_id, $old_plan, $new_plan, $amount);
            $saved = mysqli_stmt_execute($stmt);
            if ($saved) {
                $_SESSION['plan_csrf'] = bin2hex(random_bytes(32));
            }
            mysqli_stmt_close($stmt);

            $_SESSION['plan_message'] = $saved
                ? ['type' => 'success', 'text' => 'Your plan change request has been submitted. Please wait for admin approval.']
                : ['type' => 'error', 'text' => 'Unable to submit your request. Please try again.'];
        }
    }

    header('Location: member_subscription.php');
    exit();
}

/* =========================================
   FLASH MESSAGE
========================================= */
$plan_message = $_SESSION['plan_message'] ?? null;
unset($_SESSION['plan_message']);

/* =========================================
   LOAD SUBSCRIPTION AFTER UPDATE
========================================= */
$subscription = getSubscription($conn, $member_id);

$plan_type = $subscription['plan_type'] ?? 'No Plan';
$start_date = $subscription['start_date'] ?? '';
$end_date = $subscription['end_date'] ?? '';
$status = 'Inactive';
$days_remaining = 0;

if ($subscription && !empty($end_date)) {
    $today = new DateTime(date('Y-m-d'));
    $expiry = new DateTime($end_date);

    if (!empty($start_date) && new DateTime($start_date) <= $today && $expiry >= $today) {
        $status = 'Active';
        $days_remaining = (int) $today->diff($expiry)->days;
    } else {
        $status = 'Expired';
    }
}

$normalized_plan = trim((string) $plan_type);

// Show the amount originally recorded for the current subscription.
$plan_price = $subscription ? (float) ($subscription['amount'] ?? 0) : 0;
$plan_period = [
    'Weekly' => '/Week',
    'Monthly' => '/Month',
    '3 Months' => '/3 Months',
    'Yearly' => '/Year'
][$normalized_plan] ?? '';

$pending_stmt = mysqli_prepare(
    $conn,
    "SELECT r.*, s.start_date AS scheduled_start, s.end_date AS scheduled_end FROM subscription_requests r LEFT JOIN subscriptions s ON s.id = r.new_subscription_id AND s.member_id = r.member_id WHERE r.member_id = ? AND r.status IN ('Pending','Awaiting Payment','Payment Pending','Scheduled','Completed','Rejected') ORDER BY CASE WHEN r.status IN ('Pending','Awaiting Payment','Payment Pending','Scheduled') THEN 0 ELSE 1 END, r.id DESC LIMIT 1"
);
mysqli_stmt_bind_param($pending_stmt, 'i', $member_id);
mysqli_stmt_execute($pending_stmt);
$change_request = mysqli_fetch_assoc(mysqli_stmt_get_result($pending_stmt));
$pending_request = (bool) $upcoming || ($change_request && in_array($change_request['status'], ['Pending', 'Awaiting Payment', 'Payment Pending', 'Scheduled'], true));
mysqli_stmt_close($pending_stmt);

$formatted_start_date = $start_date
    ? date('d M Y', strtotime($start_date))
    : '-';

$formatted_end_date = $end_date
    ? date('d M Y', strtotime($end_date))
    : '-';

// No started subscription yet, but one is awaiting payment: show it as the current plan.
if (!$subscription && $pending_payment) {
    $status = 'Pending Payment';
    $plan_type = $pending_payment['plan_type'];
    $normalized_plan = trim((string) $plan_type);
    $plan_price = (float) $pending_payment['amount'];
    $plan_period = [
        'Weekly' => '/Week',
        'Monthly' => '/Month',
        '3 Months' => '/3 Months',
        'Yearly' => '/Year'
    ][$normalized_plan] ?? '';
}
// Plan changes are unavailable until the pending subscription is paid.
if ($pending_payment) {
    $pending_request = true;
}

$current_page = basename($_SERVER['PHP_SELF']);
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Subscription - Unique Plus Gym</title>

    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Urbanist', sans-serif;
            background: #f3f3f5;
            color: #222;
            min-height: 100vh;
        }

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
   PROFILE BUTTON & REMINDER BUTTON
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
            left: -385px;
            width: 365px;
            height: 100vh;
            background: #151515;
            z-index: 2000;
            padding: 24px 22px;
            transition: .3s ease;
            box-shadow: 5px 0 20px rgba(0, 0, 0, .4);
            overflow-y: auto;
        }

        .sidebar.active {
            left: 0;
        }

        .sidebar-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 35px;
        }

        .sidebar-header h2 {
            color: #f5f5f5;
            font-size: 25px;
        }

        .sidebar-header h2 span {
            color: #c99100;
        }

        .close-btn {
            background: none;
            border: none;
            color: white;
            font-size: 27px;
            cursor: pointer;
        }

        .member-profile {
            background: #252525;
            border-radius: 16px;
            padding: 18px;
            display: flex;
            align-items: center;
            gap: 14px;
            margin-bottom: 28px;
        }

        .profile-icon {
            width: 54px;
            height: 54px;
            min-width: 54px;
            border-radius: 50%;
            background: #c99100;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #151515;
            font-size: 23px;
        }

        .profile-details h3 {
            color: white;
            font-size: 18px;
            margin-bottom: 4px;
        }

        .profile-details p {
            color: #999;
            font-size: 14px;
        }

        .menu-list {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .menu-item {
            display: flex;
            align-items: center;
            gap: 18px;
            padding: 16px 18px;
            border-radius: 12px;
            text-decoration: none;
            color: #e8e8e8;
            font-size: 17px;
            font-weight: 600;
            transition: .2s;
        }

        .menu-item i {
            width: 24px;
            text-align: center;
        }

        .menu-item:hover {
            background: #252525;
        }

        .menu-item.active {
            background: #c99100;
            color: #151515;
        }

        .overlay {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, .55);
            display: none;
            z-index: 1500;
        }

        .overlay.active {
            display: block;
        }

        .main-container {
            width: 100%;
            max-width: 900px;
            margin: auto;
            padding: 30px 24px 45px;
        }

        .page-title {
            font-size: 29px;
            font-weight: 800;
            margin-bottom: 7px;
        }

        .page-subtitle {
            color: #777;
            font-size: 14px;
            margin-bottom: 22px;
        }

        .membership-card,
        .change-plan-card {
            background: white;
            border-radius: 16px;
            padding: 22px;
            box-shadow: 0 4px 14px rgba(0, 0, 0, .09);
            margin-bottom: 24px;
        }

        .membership-title {
            font-size: 19px;
            font-weight: 800;
            margin-bottom: 18px;
        }

        .membership-content {
            display: flex;
            align-items: stretch;
            gap: 20px;
        }

        .membership-info {
            flex: 1;
            padding: 5px 0;
        }

        .status-box {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 9px 14px;
            border-radius: 5px;
            font-size: 13px;
            font-weight: 800;
            margin-bottom: 20px;
        }

        .status-active {
            background: #d7f0d8;
            color: #43804a;
        }

        .status-expired {
            background: #f6d9d5;
            color: #b03b30;
        }

        .status-inactive {
            background: #eee;
            color: #666;
        }

        .info-row {
            margin-bottom: 17px;
        }

        .info-label {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            font-weight: 800;
            margin-bottom: 5px;
        }

        .info-label i {
            color: #b8860b;
            width: 16px;
        }

        .info-value {
            font-size: 14px;
            color: #555;
            margin-left: 24px;
        }

        .vertical-divider {
            width: 1px;
            background: #ddd;
        }

        .plan-card {
            width: 200px;
            min-width: 180px;
            background: #050505;
            border-radius: 13px;
            color: white;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 24px 12px;
        }

        .crown-icon {
            width: 65px;
            height: 65px;
            border: 2px solid #c99100;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #c99100;
            font-size: 29px;
            margin-bottom: 13px;
        }

        .plan-name {
            color: #c99100;
            font-size: 14px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 1px;
            margin-bottom: 9px;
        }

        .plan-price {
            font-size: 25px;
            font-weight: 800;
        }

        .plan-period {
            font-size: 13px;
            color: #bbb;
            margin-top: 3px;
        }

        .change-title {
            font-size: 19px;
            font-weight: 800;
            margin-bottom: 5px;
        }

        .change-subtitle {
            font-size: 14px;
            color: #777;
            margin-bottom: 20px;
        }

        .plan-options {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 15px;
        }

        .plan-option {
            display: block;
            width: 100%;
            min-height: 150px;
            border: 1px solid #d2d2d2;
            border-radius: 10px;
            padding: 16px 8px;
            text-align: center;
            cursor: pointer;
            transition: .2s;
            background: #fafafa;
            color: #222;
            font-family: inherit;
            position: relative;
        }

        .plan-option:hover {
            border-color: #c99100;
            transform: translateY(-2px);
        }

        .plan-option.selected {
            border: 2px solid #c99100;
            background: #fff8e8;
            box-shadow: 0 0 0 2px rgba(201, 145, 0, .08);
        }

        .plan-option:focus-visible {
            outline: 3px solid rgba(201, 145, 0, .45);
            outline-offset: 3px;
        }

        .plan-option h4 {
            font-size: 15px;
            margin-bottom: 13px;
        }

        .calendar-icon {
            font-size: 22px;
            margin-bottom: 9px;
            color: #b8860b;
        }

        .option-price {
            font-weight: 800;
            font-size: 17px;
        }

        .option-period {
            font-size: 12px;
            color: #777;
            margin-top: 3px;
        }

        .radio-circle {
            width: 17px;
            height: 17px;
            border: 1.5px solid #aaa;
            border-radius: 50%;
            margin: 12px auto 0;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .plan-option.selected .radio-circle {
            border: 5px solid #c99100;
        }

        .plan-option.current-plan::after {
            content: "CURRENT";
            position: absolute;
            top: 7px;
            right: 7px;
            font-size: 8px;
            font-weight: 800;
            color: #8b6500;
        }

        .notice-box {
            display: flex;
            gap: 12px;
            background: #f7f1e3;
            padding: 14px;
            border-radius: 8px;
            margin: 16px 0;
        }

        .notice-icon {
            color: #a87b18;
            font-size: 19px;
        }

        .notice-title {
            font-size: 13px;
            font-weight: 800;
            color: #8a6514;
            margin-bottom: 4px;
        }

        .notice-text {
            font-size: 12px;
            color: #777;
            line-height: 1.6;
        }

        .request-btn {
            width: 100%;
            border: none;
            background: #050505;
            color: white;
            padding: 15px;
            border-radius: 7px;
            font-family: inherit;
            font-weight: 800;
            font-size: 14px;
            cursor: pointer;
            transition: .2s;
        }

        .request-btn:hover {
            background: #c99100;
            color: #111;
        }

        .request-btn:disabled {
            background: #bbb;
            color: #666;
            cursor: not-allowed;
        }

        .flash-message {
            padding: 14px 16px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
            font-weight: 700;
            line-height: 1.5;
        }

        .flash-message.success {
            background: #d7f0d8;
            color: #286c34;
            border: 1px solid #b5dfb8;
        }

        .flash-message.error {
            background: #f6d9d5;
            color: #a12e25;
            border: 1px solid #edc0ba;
        }

        /* Confirmation dialog */
        .modal-backdrop {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, .65);
            display: none;
            align-items: center;
            justify-content: center;
            padding: 20px;
            z-index: 3000;
        }

        .modal-backdrop.show {
            display: flex;
        }

        .confirm-modal {
            background: white;
            width: 100%;
            max-width: 420px;
            padding: 28px;
            border-radius: 16px;
            text-align: center;
            box-shadow: 0 20px 60px rgba(0, 0, 0, .3);
            animation: modalIn .2s ease;
        }

        @keyframes modalIn {
            from {
                opacity: 0;
                transform: translateY(10px) scale(.98);
            }

            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        .confirm-icon {
            width: 65px;
            height: 65px;
            border-radius: 50%;
            background: #fff3d2;
            color: #b8860b;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 27px;
            margin: 0 auto 16px;
        }

        .confirm-modal h2 {
            font-size: 23px;
            margin-bottom: 10px;
        }

        .confirm-modal p {
            font-size: 14px;
            color: #666;
            line-height: 1.6;
            margin-bottom: 22px;
        }

        .confirm-plan-name {
            color: #9a7000;
            font-weight: 800;
        }

        .modal-actions {
            display: flex;
            gap: 12px;
        }

        .modal-btn {
            flex: 1;
            border: none;
            border-radius: 8px;
            padding: 13px;
            font-family: inherit;
            font-size: 14px;
            font-weight: 800;
            cursor: pointer;
        }

        .no-btn {
            background: #eee;
            color: #333;
        }

        .yes-btn {
            background: #c99100;
            color: #111;
        }

        .yes-btn:hover {
            background: #b17f00;
        }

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


        @media (max-width: 768px) {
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

            .reminder-btn {
                width: 42px;
                height: 42px;
                font-size: 19px;
            }
        }

        @media(max-width:600px) {
            .sidebar {
                width: 300px;
                left: -320px;
            }

            .sidebar.active {
                left: 0;
            }

            .main-container {
                padding: 23px 15px 100px;
            }

            .page-title {
                font-size: 25px;
            }

            .membership-card,
            .change-plan-card {
                padding: 17px;
            }

            .membership-content {
                flex-direction: column;
            }

            .vertical-divider {
                width: 100%;
                height: 1px;
            }

            .plan-card {
                width: 100%;
                min-width: 0;
                padding: 20px;
            }

            .plan-options {
                gap: 7px;
            }

            .plan-option {
                min-height: 140px;
                padding: 13px 4px;
            }

            .plan-option h4 {
                font-size: 13px;
            }

            .option-price {
                font-size: 14px;
            }

            .option-period {
                font-size: 11px;
            }

            .qr-area {
                right: 18px;
                bottom: 18px;
            }

            .modal-actions {
                gap: 8px;
            }
        }

        /* =========================================================
           DASHBOARD V3 THEME - MEMBER SUBSCRIPTION
           Styling only: existing PHP, forms and JavaScript retained.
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
        body {
            background: radial-gradient(circle at top right, rgba(201,154,36,.10), transparent 34%), #0e0e0e;
            color: #f5f3ee;
        }
        .top-header {
            background: linear-gradient(110deg, #111 0%, #211a0d 55%, #111 100%);
            border-bottom: 1px solid rgba(201,154,36,.35);
            box-shadow: 0 8px 24px rgba(0,0,0,.25);
        }
        .menu-btn { color: var(--gold-soft); transition: .2s ease; }
        .menu-btn:hover { color: #fff; transform: scale(1.06); }
        .logo-title span { color: var(--gold-soft); }
        .profile-btn {
            background: linear-gradient(135deg,var(--gold-soft),var(--gold-hover));
            box-shadow: 0 4px 12px rgba(201,154,36,.22);
        }
        .profile-btn:hover { background: linear-gradient(135deg,#efd078,var(--gold)); }
        .reminder-btn { border-color: var(--gold); color: var(--gold-soft); }
        .reminder-btn:hover { background: linear-gradient(135deg,var(--gold-soft),var(--gold-hover)); color:#111; }
        .sidebar {
            background: linear-gradient(160deg,rgba(34,25,10,.98),rgba(14,14,14,.99) 58%);
            border-right: 1px solid rgba(201,154,36,.28);
            box-shadow: 12px 0 34px rgba(0,0,0,.38);
        }
        .sidebar-header h2 span { color: var(--gold-soft); }
        .close-btn { transition: .2s ease; }
        .close-btn:hover { color: var(--gold-soft); transform: rotate(90deg); }
        .member-profile {
            background: linear-gradient(135deg,rgba(201,154,36,.18),rgba(255,255,255,.045));
            border: 1px solid rgba(201,154,36,.24);
            box-shadow: inset 0 1px rgba(255,255,255,.05);
        }
        .profile-icon {
            background: linear-gradient(135deg,var(--gold-soft),var(--gold-hover));
            box-shadow: 0 0 0 4px rgba(201,154,36,.12);
        }
        .menu-item { border: 1px solid transparent; transition: .22s ease; }
        .menu-item:hover {
            background: rgba(201,154,36,.12);
            border-color: rgba(201,154,36,.22);
            transform: translateX(3px);
        }
        .menu-item.active {
            background: linear-gradient(110deg,#d5aa3d,#a9780b);
            color: #111;
            box-shadow: 0 5px 14px rgba(201,154,36,.2);
        }
        .overlay { backdrop-filter: blur(3px); }
        .main-container { max-width: 980px; }
        .page-title {
            color: #f5f3ee;
            letter-spacing: -.5px;
            text-shadow: 0 2px 12px rgba(201,154,36,.12);
            position: relative;
            display: inline-block;
        }
        .page-title::after {
            content:"";
            display:block;
            width:58px;
            height:3px;
            margin-top:9px;
            border-radius:4px;
            background:linear-gradient(90deg,var(--gold-soft),transparent);
        }
        .page-subtitle { color:#aaa69d; line-height:1.65; }
        .page-subtitle strong { color:var(--gold-soft); }
        .membership-card, .change-plan-card {
            position:relative;
            overflow:hidden;
            background:linear-gradient(145deg,var(--surface-light),var(--surface));
            color:#171717;
            border:1px solid rgba(201,154,36,.34);
            border-radius:14px;
            box-shadow:var(--shadow);
        }
        .membership-card::before, .change-plan-card::before {
            content:"";
            position:absolute;
            top:0;left:0;right:0;
            height:4px;
            background:linear-gradient(90deg,var(--gold-hover),var(--gold-soft),transparent);
        }
        .membership-title, .change-title { color:#171717; }
        .info-label { color:#242424; }
        .info-label i, .calendar-icon { color:var(--gold-hover); }
        .info-value { color:#55524b; }
        .vertical-divider { background:rgba(17,17,17,.16); }
        .plan-card {
            background:linear-gradient(145deg,#202020,#080808);
            border:1px solid rgba(201,154,36,.48);
            box-shadow:0 8px 20px rgba(0,0,0,.2);
        }
        .crown-icon {
            border-color:var(--gold-soft);
            color:var(--gold-soft);
            background:rgba(201,154,36,.08);
        }
        .plan-name { color:var(--gold-soft); }
        .plan-option {
            background:linear-gradient(145deg,#fff,#eeeae1);
            border:1px solid rgba(17,17,17,.16);
            box-shadow:0 3px 10px rgba(0,0,0,.045);
        }
        .plan-option:hover {
            border-color:var(--gold);
            box-shadow:0 8px 18px rgba(201,154,36,.14);
        }
        .plan-option.selected {
            border:2px solid var(--gold);
            background:linear-gradient(145deg,#fff9e9,#f3e5c1);
            box-shadow:0 0 0 3px rgba(201,154,36,.12);
        }
        .plan-option.selected .radio-circle { border-color:var(--gold-hover); }
        .plan-option.current-plan::after { color:var(--gold-hover); }
        .notice-box {
            background:linear-gradient(120deg,rgba(201,154,36,.16),rgba(201,154,36,.07));
            border:1px solid rgba(201,154,36,.28);
        }
        .notice-icon, .notice-title { color:var(--gold-hover); }
        .notice-text { color:#625e55; }
        .request-btn {
            background:linear-gradient(110deg,#d5aa3d,#a9780b);
            color:#111;
            border:1px solid rgba(17,17,17,.12);
            box-shadow:0 5px 14px rgba(201,154,36,.18);
        }
        .request-btn:hover {
            background:linear-gradient(110deg,#e4bd5c,#c99a24);
            color:#111;
            transform:translateY(-2px);
        }
        .request-btn:disabled { background:#bcb8ae; color:#69655e; box-shadow:none; }
        .flash-message { border-radius:10px; }
        .confirm-modal {
            border:1px solid rgba(201,154,36,.32);
            box-shadow:0 20px 60px rgba(0,0,0,.38);
        }
        .confirm-icon { background:rgba(201,154,36,.16); color:var(--gold-hover); }
        .confirm-plan-name { color:var(--gold-hover); }
        .yes-btn {
            background:linear-gradient(110deg,#d5aa3d,#a9780b);
            color:#111;
        }
        .yes-btn:hover { background:linear-gradient(110deg,#e4bd5c,#c99a24); }
        .no-btn { background:#e7e4dc; }
        .qr-button {
            background:linear-gradient(135deg,var(--gold-soft),var(--gold-hover));
            border:1px solid rgba(255,255,255,.18);
            box-shadow:0 8px 22px rgba(0,0,0,.34);
        }
        .qr-button:hover { background:linear-gradient(135deg,#efd078,var(--gold)); }
        @media(max-width:600px) {
            .page-title { font-size:25px; }
            .membership-card, .change-plan-card { box-shadow:0 8px 20px rgba(0,0,0,.24); }
        }
    </style>

    <link rel="stylesheet" href="assets/css/member.css">
</head>

<body>

    <?php require_once __DIR__ . '/components/member_header.php'; ?>

    <?php require_once __DIR__ . '/components/member_sidebar.php'; ?>

    <main class="main-container">

        <h1 class="page-title">My Subscription</h1>
        <p class="page-subtitle">View your membership details and choose a different plan. Pricing category:
            <strong><?= htmlspecialchars($membership_category) ?></strong>.
        </p>

        <?php if ($plan_message): ?>
            <div class="flash-message <?= $plan_message['type'] === 'success' ? 'success' : 'error' ?>">
                <i
                    class="fa-solid <?= $plan_message['type'] === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
                <?= htmlspecialchars($plan_message['text']) ?>
            </div>
        <?php endif; ?>

        <section class="membership-card">
            <h2 class="membership-title">Membership Status</h2>

            <div class="membership-content">
                <div class="membership-info">

                    <?php if ($status === 'Pending Payment'): ?>
                        <div class="status-box" style="background:#fff3cd;color:#856404">
                            <i class="fa-regular fa-clock"></i> Pending Payment
                        </div>
                    <?php else: ?>
                    <div
                        class="status-box <?= $status === 'Active' ? 'status-active' : ($status === 'Expired' ? 'status-expired' : 'status-inactive') ?>">
                        <i class="fa-solid <?= $status === 'Active' ? 'fa-circle-check' : 'fa-circle-xmark' ?>"></i>
                        <?= htmlspecialchars($status) ?>
                    </div>
                    <?php endif; ?>

                    <div class="info-row">
                        <div class="info-label">
                            <i class="fa-regular fa-credit-card"></i> Current Plan
                        </div>
                        <div class="info-value"><?= htmlspecialchars($plan_type) ?></div>
                    </div>

                    <div class="info-row">
                        <div class="info-label">
                            <i class="fa-regular fa-calendar"></i> Start Date
                        </div>
                        <div class="info-value"><?= htmlspecialchars($formatted_start_date) ?></div>
                    </div>

                    <div class="info-row">
                        <div class="info-label">
                            <i class="fa-regular fa-calendar"></i> End Date
                        </div>
                        <div class="info-value"><?= htmlspecialchars($formatted_end_date) ?></div>
                    </div>

                    <div class="info-row">
                        <div class="info-label">
                            <i class="fa-solid fa-hourglass-half"></i> Days Remaining
                        </div>
                        <div class="info-value">
                            <?= $status === 'Active' ? $days_remaining . ' days' : '0 days' ?>
                        </div>
                    </div>
                </div>

                <div class="vertical-divider"></div>

                <div class="plan-card">
                    <div class="crown-icon">
                        <i class="fa-solid fa-crown"></i>
                    </div>
                    <div class="plan-name"><?= htmlspecialchars($plan_type) ?></div>
                    <div class="plan-price">RM <?= number_format($plan_price, 2) ?></div>
                    <div class="plan-period"><?= htmlspecialchars($plan_period) ?></div>
                </div>
            </div>
        </section>

        <?php if ($upcoming): ?>
            <section class="membership-card">
                <h2 class="membership-title">Upcoming Subscription</h2>
                <div class="membership-content">
                    <div class="membership-info">
                        <div class="status-box" style="background:#fff3cd;color:#856404"><i class="fa-regular fa-clock"></i>
                            Scheduled</div>
                        <div class="info-row">
                            <div class="info-label"><i class="fa-regular fa-calendar"></i> Start Date</div>
                            <div class="info-value">
                                <?= htmlspecialchars(date('d M Y', strtotime($upcoming['start_date']))) ?></div>
                        </div>
                        <div class="info-row">
                            <div class="info-label"><i class="fa-regular fa-calendar"></i> End Date</div>
                            <div class="info-value"><?= htmlspecialchars(date('d M Y', strtotime($upcoming['end_date']))) ?>
                            </div>
                        </div>
                        <div class="info-row">
                            <div class="info-label"><i class="fa-regular fa-credit-card"></i> Payment Status</div>
                            <div class="info-value"><?= $upcoming['verified_payment'] ? 'Paid' : 'Requires review' ?></div>
                        </div>
                    </div>
                    <div class="vertical-divider"></div>
                    <div class="plan-card">
                        <div class="crown-icon"><i class="fa-solid fa-crown"></i></div>
                        <div class="plan-name"><?= htmlspecialchars($upcoming['plan_type']) ?></div>
                        <div class="plan-price">RM <?= number_format((float) $upcoming['amount'], 2) ?></div>
                    </div>
                </div>
                <div class="notice-box">
                    <div class="notice-icon"><i class="fa-solid fa-circle-info"></i></div>
                    <div class="notice-text">
                        <?= $upcoming['verified_payment'] ? 'Your paid plan will become active on its start date when the system refreshes subscription statuses.' : 'Please contact the gym administrator to review this upcoming subscription.' ?>
                    </div>
                </div>
            </section>
        <?php endif; ?>

        <section class="change-plan-card">
            <h2 class="change-title">Change Plan</h2>
            <p class="change-subtitle">Choose a new plan that suits your needs.</p>


            <?php if ($pending_payment): ?>
                <div class="notice-box">
                    <div class="notice-icon"><i class="fa-solid fa-circle-info"></i></div>
                    <div>
                        <div class="notice-title">Subscription Awaiting Payment</div>
                        <div class="notice-text">
                            The gym has created a <strong><?= htmlspecialchars($pending_payment['plan_type']) ?></strong>
                            subscription for you (RM<?= number_format((float) $pending_payment['amount'], 2) ?>).
                            It will be activated once payment is confirmed, and your start and end dates are set on that day.
                            Plan changes are available after it is active.
                        </div>
                    </div>
                </div>
                <a class="request-btn" id="payPendingBtn" style="display:block;text-align:center;text-decoration:none;margin-top:12px"
                    href="member_payment.php"><i class="fa-solid fa-credit-card"></i> Pay Now</a>
            <?php elseif (!$subscription && $upcoming): ?>
                <div class="notice-box">You already have an upcoming subscription. Please contact the administrator if you
                    need assistance.</div>
            <?php elseif (!$subscription): ?>

                <div class="notice-box">
                    <div class="notice-icon">
                        <i class="fa-solid fa-circle-info"></i>
                    </div>
                    <div>
                        <div class="notice-title">Choose Your Membership</div>
                        <div class="notice-text">
                            You do not have a subscription yet.
                            Select a membership plan below to get started.
                        </div>
                    </div>
                </div>

                <form method="POST" action="member_payment.php" id="firstSubscriptionForm">

                    <input type="hidden" name="csrf"
                        value="<?= htmlspecialchars($_SESSION['payment_csrf'] ?? '', ENT_QUOTES, 'UTF-8') ?>">

                    <?php if (!$plans): ?>
                        <div class="notice-box">There are currently no active subscription plans. Please contact the gym administrator.</div>
                    <?php else: ?>
                    <div class="plan-options">

                        <?php foreach ($plans as $name => $details): ?>

                            <button type="button" class="plan-option first-plan-option"
                                data-plan="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>"
                                data-plan-id="<?= (int) $details['id'] ?>"
                                data-price="<?= number_format($details['price'], 2, '.', '') ?>" aria-pressed="false">

                                <h4><?= htmlspecialchars($name) ?></h4>

                                <div class="calendar-icon">
                                    <i class="fa-regular fa-calendar"></i>
                                </div>

                                <div class="option-price">
                                    RM<?= number_format($details['price'], 2) ?>
                                </div>

                                <div class="option-period">
                                    <?= htmlspecialchars($details['period']) ?>
                                </div>

                                <div class="radio-circle"></div>
                            </button>

                        <?php endforeach; ?>

                    </div>
                    <?php endif; ?>

                    <input type="hidden" name="selected_plan" id="firstSelectedPlan" value="">
                    <input type="hidden" name="selected_plan_id" id="firstSelectedPlanId" value="">

                    <button type="submit" class="request-btn" id="firstSubscribeBtn" disabled <?= !$plans ? 'disabled' : '' ?>>
                        <i class="fa-solid fa-credit-card"></i>
                        Proceed to Payment
                    </button>

                </form>

            <?php else: ?>

                <?php if ($change_request): ?>
                    <div class="notice-box" style="display:block">
                        <h3 class="change-title">Change Plan Request</h3>
                        <p><strong>Status:</strong> <?= htmlspecialchars($change_request['status']) ?></p>
                        <p>Requested Plan: <strong><?= htmlspecialchars($change_request['requested_plan']) ?></strong></p>
                        <p>Requested Amount: <strong>RM<?= number_format((float) $change_request['amount'], 2) ?></strong></p>
                        <p class="notice-text" style="margin:10px 0">
                            <?= htmlspecialchars([
                                'Pending' => 'Waiting for admin approval. Your current plan remains unchanged.',
                                'Awaiting Payment' => 'Approved. Complete payment before the new plan can begin.',
                                'Payment Pending' => 'Waiting for payment verification.',
                                'Scheduled' => 'Payment confirmed. Your new plan will begin after the current plan expires.',
                                'Completed' => 'Your plan change has been completed.',
                                'Rejected' => 'Your request was rejected. You may submit another request.'
                            ][$change_request['status']] ?? '') ?>
                        </p>
                        <?php if ($change_request['status'] === 'Scheduled' && $change_request['scheduled_start']): ?>
                            <p>New Start Date: <?= htmlspecialchars(date('d M Y', strtotime($change_request['scheduled_start']))) ?>
                            </p>
                            <p>New End Date: <?= htmlspecialchars(date('d M Y', strtotime($change_request['scheduled_end']))) ?></p>
                        <?php endif; ?>
                        <?php if ($change_request['status'] === 'Awaiting Payment' && !$upcoming): ?>
                            <a class="request-btn" style="display:block;text-align:center;text-decoration:none;margin-top:12px"
                                href="member_payment.php?subscription_request_id=<?= (int) $change_request['id'] ?>">Proceed to
                                Payment</a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <form method="POST" id="planForm">
                    <input type="hidden" name="plan_csrf"
                        value="<?= htmlspecialchars($_SESSION['plan_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="confirm_plan_change" value="1">
                    <input type="hidden" name="new_plan" id="newPlanInput" value="">
                    <input type="hidden" name="new_plan_id" id="newPlanIdInput" value="">

                    <?php if (!$plans): ?>
                        <div class="notice-box">There are currently no active subscription plans. Please contact the gym administrator.</div>
                    <?php else: ?>
                    <div class="plan-options" role="group" aria-label="Membership plans">

                        <?php foreach ($plans as $name => $details): ?>
                            <button type="button"
                                class="plan-option <?= $normalized_plan === $name ? 'selected current-plan' : '' ?>"
                                data-plan="<?= htmlspecialchars($name) ?>"
                                data-plan-id="<?= (int) $details['id'] ?>"
                                data-price="<?= number_format($details['price'], 2, '.', '') ?>"
                                aria-pressed="<?= $normalized_plan === $name ? 'true' : 'false' ?>" <?= $pending_request ? 'disabled' : '' ?>>
                                <h4><?= htmlspecialchars($name) ?></h4>

                                <div class="calendar-icon">
                                    <i class="fa-regular fa-calendar"></i>
                                </div>

                                <div class="option-price">
                                    RM<?= number_format($details['price'], 2) ?>
                                </div>

                                <div class="option-period">
                                    <?= htmlspecialchars($details['period']) ?>
                                </div>

                                <div class="radio-circle"></div>
                            </button>
                        <?php endforeach; ?>

                    </div>
                    <?php endif; ?>

                    <div class="notice-box">
                        <div class="notice-icon">
                            <i class="fa-solid fa-circle-info"></i>
                        </div>
                        <div>
                            <div class="notice-title">Please Note</div>
                            <div class="notice-text">
                                Admin approval and full payment are required. Your current plan remains unchanged until it
                                expires. The paid new plan begins after expiry, or immediately if the current plan has
                                already expired.
                            </div>
                        </div>
                    </div>

                    <button type="button" class="request-btn" id="requestBtn" <?= $pending_request ? 'disabled' : '' ?>>
                        <i class="fa-solid fa-rotate"></i>
                        Request Plan Change
                    </button>
                </form>

            <?php endif; ?>
        </section>
    </main>

    <div class="qr-area">
        <button class="qr-button" onclick="window.location.href='member_qr_scanner.php'" title="Scan QR Code">
            <i class="fa-solid fa-qrcode"></i>
        </button>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="assets/js/member.js"></script>
    <script>
        const theme = { background: '#1e1e1e', color: '#fff', confirmButtonColor: '#b8860b', cancelButtonColor: '#555' };
        const plans = <?= json_encode($plans, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const currentPlan = <?= json_encode($normalized_plan, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const pending = <?= $pending_request ? 'true' : 'false' ?>;
        let busy = false;
        function validPlan(plan) { return Object.prototype.hasOwnProperty.call(plans, plan); }
        async function notify(title, text, icon = 'error') {
            if (window.Swal) return Swal.fire({ ...theme, title, text, icon });
            alert(text);
        }
        async function confirmAction(title, text, label) {
            if (!window.Swal) return window.confirm(title + '\n' + text);
            return (await Swal.fire({ ...theme, title, text, icon: 'question', showCancelButton: true, confirmButtonText: label, cancelButtonText: 'No, Cancel', reverseButtons: true, focusCancel: true })).isConfirmed;
        }
        function setup(formId, inputId, buttonId, first) {
            const form = document.getElementById(formId);
            if (!form) return;
            const input = document.getElementById(inputId);
            const planIdInput = document.getElementById(first ? 'firstSelectedPlanId' : 'newPlanIdInput');
            const button = document.getElementById(buttonId);
            const options = [...form.querySelectorAll('.plan-option')];
            if (!first && validPlan(currentPlan)) input.value = currentPlan;
            options.forEach(option => option.addEventListener('click', () => {
                if (busy || (!first && pending)) return;
                input.value = option.dataset.plan;
                if (planIdInput) planIdInput.value = option.dataset.planId || '';
                options.forEach(item => {
                    item.classList.toggle('selected', item === option);
                    item.setAttribute('aria-pressed', String(item === option));
                });
                if (first) button.disabled = false;
            }));
            async function proceed(event) {
                event.preventDefault();
                if (busy || (!first && pending)) return;
                const plan = input.value;
                if (planIdInput && !planIdInput.value) {
                    await notify('Select a Plan', 'Please select a membership plan first.');
                    return;
                }
                busy = true;
                try {
                    if (!validPlan(plan)) { await notify('Select a Plan', 'Please select a valid membership plan first.'); return; }
                    if (!first && plan.toLowerCase() === currentPlan.toLowerCase()) { await notify('Same Plan', 'You are already subscribed to this plan. Please choose a different plan.'); return; }
                    const price = Number(plans[plan].price).toFixed(2);
                    const text = first ? `Proceed to payment for ${plan} (RM${price})? No payment is made at this step.` : `Request ${plan} (RM${price})? Admin approval is required. Your current plan will not change yet.`;
                    if (!await confirmAction(first ? 'Proceed to Payment?' : 'Request Plan Change?', text, first ? 'Yes, Proceed' : 'Yes, Request')) return;
                    button.disabled = true;
                    options.forEach(option => option.disabled = true);
                    HTMLFormElement.prototype.submit.call(form);
                } finally { busy = false; }
            }
            form.addEventListener('submit', proceed);
            if (!first) button.addEventListener('click', proceed);
            window.addEventListener('pageshow', event => {
                if (!event.persisted) return;
                busy = false;
                options.forEach(option => option.disabled = !first && pending);
                button.disabled = first ? !validPlan(input.value) : pending;
            });
        }
        setup('firstSubscriptionForm', 'firstSelectedPlan', 'firstSubscribeBtn', true);
        setup('planForm', 'newPlanInput', 'requestBtn', false);
        const flash = <?= json_encode($plan_message, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        if (flash) notify(flash.type === 'success' ? 'Successful!' : 'Unable to Continue', flash.text, flash.type === 'success' ? 'success' : 'error');
    </script>

</body>

</html>