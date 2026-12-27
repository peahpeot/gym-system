<?php
session_start();
include("connection.php");
require_once __DIR__ . '/subscription_activation.php';
date_default_timezone_set("Asia/Kuala_Lumpur");

/* =========================================================
   SECURITY CHECK
========================================================= */

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

if (!isset($_SESSION['role']) || strtolower($_SESSION['role']) != 'member') {
    header("Location: dashboard.php");
    exit();
}

$user_id = (int) $_SESSION['user_id'];


/* =========================================
   FIRST SUBSCRIPTION PLAN SELECTION
========================================= */

// Generate payment CSRF token if needed
if (empty($_SESSION['payment_csrf'])) {
    $_SESSION['payment_csrf'] = bin2hex(random_bytes(32));
}

// Save selected active plan from My Subscription.
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    (isset($_POST['selected_plan_id']) || isset($_POST['selected_plan'])) &&
    !isset($_POST['submit_manual_payment']) &&
    !isset($_POST['submit_stripe_payment'])
) {
    if (
        !is_string($_POST['csrf'] ?? null) ||
        !hash_equals($_SESSION['payment_csrf'], $_POST['csrf'] ?? '')
    ) {
        http_response_code(403);
        exit('Invalid plan selection request.');
    }

    // A subscription created by admin and awaiting payment must be paid as is.
    $owner_stmt = mysqli_prepare($conn, 'SELECT id FROM members WHERE user_id=? LIMIT 1');
    mysqli_stmt_bind_param($owner_stmt, 'i', $user_id);
    mysqli_stmt_execute($owner_stmt);
    $owner_row = mysqli_fetch_assoc(mysqli_stmt_get_result($owner_stmt));
    mysqli_stmt_close($owner_stmt);
    if ($owner_row && findPendingPaymentSubscription($conn, (int) $owner_row['id'])) {
        unset($_SESSION['first_subscription_plan_id'], $_SESSION['first_subscription_plan']);
        header('Location: member_payment.php');
        exit();
    }

    $selected_plan_id = filter_var(
        $_POST['selected_plan_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    // Compatibility fallback for an older form that submits the plan name.
    if (!$selected_plan_id && isset($_POST['selected_plan']) && is_string($_POST['selected_plan'])) {
        $legacy_plan_name = trim($_POST['selected_plan']);
        $legacy_stmt = mysqli_prepare(
            $conn,
            "SELECT id FROM subscription_plans WHERE plan_name=? AND is_active=1 LIMIT 1"
        );
        mysqli_stmt_bind_param($legacy_stmt, 's', $legacy_plan_name);
        mysqli_stmt_execute($legacy_stmt);
        $legacy_result = mysqli_stmt_get_result($legacy_stmt);
        $legacy_row = mysqli_fetch_assoc($legacy_result);
        mysqli_stmt_close($legacy_stmt);
        $selected_plan_id = $legacy_row ? (int) $legacy_row['id'] : 0;
    }

    if (!$selected_plan_id || $selected_plan_id < 1) {
        http_response_code(400);
        exit('Invalid membership plan.');
    }

    $plan_stmt = mysqli_prepare(
        $conn,
        "SELECT id, plan_name FROM subscription_plans WHERE id=? AND is_active=1 LIMIT 1"
    );
    mysqli_stmt_bind_param($plan_stmt, 'i', $selected_plan_id);
    mysqli_stmt_execute($plan_stmt);
    $plan_result = mysqli_stmt_get_result($plan_stmt);
    $selected_plan_row = mysqli_fetch_assoc($plan_result);
    mysqli_stmt_close($plan_stmt);

    if (!$selected_plan_row) {
        http_response_code(400);
        exit('This membership plan is unavailable. Please select an active plan.');
    }

    $_SESSION['first_subscription_plan_id'] = (int) $selected_plan_row['id'];
    $_SESSION['first_subscription_plan'] = $selected_plan_row['plan_name'];

    header('Location: member_payment.php');
    exit();
}


/* =========================================================
   GET MEMBER INFORMATION
========================================================= */

$member_query = mysqli_query(
    $conn,
    "SELECT * FROM members
     WHERE user_id = '$user_id'
     LIMIT 1"
);

if (!$member_query || mysqli_num_rows($member_query) == 0) {
    die("Member profile not found.");
}

$member = mysqli_fetch_assoc($member_query);

$member_id = (int) $member['id'];
$fullname = $member['fullname'];
$member_name = $fullname;
$member_code = $member['member_code'];


/* =========================================================
   CURRENT PAGE
========================================================= */

$current_page = basename($_SERVER['PHP_SELF']);


/* =========================================================
   GET CURRENT SUBSCRIPTION
========================================================= */

$subscription_query = mysqli_query(
    $conn,
    "SELECT *
     FROM subscriptions
     WHERE member_id = '$member_id'
     AND status NOT IN ('Scheduled','Pending Payment','Cancelled') AND (start_date IS NULL OR start_date <= CURDATE())
     ORDER BY CASE WHEN end_date >= CURDATE() THEN 0 ELSE 1 END, end_date DESC, id DESC
     LIMIT 1"
);

// Load active subscription plans and calculate the correct price by membership category.
$membership_category = ($member['membership_category'] ?? 'General') === 'Student'
    ? 'Student' : 'General';

$plan_options = [];
$plan_query = mysqli_query(
    $conn,
    "SELECT id, plan_name, duration_months, general_price, student_price
     FROM subscription_plans
     WHERE is_active=1
     ORDER BY duration_months ASC, id ASC"
);

if ($plan_query) {
    while ($plan_row = mysqli_fetch_assoc($plan_query)) {
        $plan_options[(int) $plan_row['id']] = [
            'id' => (int) $plan_row['id'],
            'name' => $plan_row['plan_name'],
            'duration_months' => (int) $plan_row['duration_months'],
            'price' => $membership_category === 'Student'
                ? (float) $plan_row['student_price']
                : (float) $plan_row['general_price']
        ];
    }
}

$current_plan = 'No Subscription';
$membership_fee = 0.00;
$subscription = null;
$current_plan_id = null;
$current_plan_duration = null;
$pending_subscription = findPendingPaymentSubscription($conn, $member_id);

if ($pending_subscription) {
    // ADMIN-CREATED SUBSCRIPTION AWAITING PAYMENT: pay the saved plan and amount.
    $subscription = $pending_subscription;
    $current_plan = $pending_subscription['plan_type'];
    $current_plan_id = !empty($pending_subscription['plan_id']) ? (int) $pending_subscription['plan_id'] : null;
    $membership_fee = (float) $pending_subscription['amount'];
    if ($current_plan_id) {
        $duration_stmt = mysqli_prepare($conn, 'SELECT duration_months FROM subscription_plans WHERE id=? LIMIT 1');
        mysqli_stmt_bind_param($duration_stmt, 'i', $current_plan_id);
        mysqli_stmt_execute($duration_stmt);
        $duration_row = mysqli_fetch_assoc(mysqli_stmt_get_result($duration_stmt));
        mysqli_stmt_close($duration_stmt);
        $current_plan_duration = $duration_row ? (int) $duration_row['duration_months'] : null;
    }
    unset($_SESSION['first_subscription_plan_id'], $_SESSION['first_subscription_plan']);
} elseif ($subscription_query && mysqli_num_rows($subscription_query) > 0) {
    // EXISTING MEMBER: use the current subscription.
    $subscription = mysqli_fetch_assoc($subscription_query);
    $current_plan = $subscription['plan_type'] ?: 'No Subscription';
    $current_plan_id = !empty($subscription['plan_id'])
        ? (int) $subscription['plan_id'] : null;

    // Prefer the current plan's database price; retain the recorded amount
    // as a fallback for legacy subscriptions whose plan is no longer active.
    $current_plan_row = null;
    if ($current_plan_id) {
        $current_plan_stmt = mysqli_prepare(
            $conn,
            "SELECT id, duration_months,
                    CASE WHEN ?='Student' THEN student_price ELSE general_price END AS plan_price
             FROM subscription_plans WHERE id=? LIMIT 1"
        );
        mysqli_stmt_bind_param($current_plan_stmt, 'si', $membership_category, $current_plan_id);
        mysqli_stmt_execute($current_plan_stmt);
        $current_plan_result = mysqli_stmt_get_result($current_plan_stmt);
        $current_plan_row = mysqli_fetch_assoc($current_plan_result);
        mysqli_stmt_close($current_plan_stmt);
    }

    if ($current_plan_row) {
        $membership_fee = (float) $current_plan_row['plan_price'];
        $current_plan_duration = (int) $current_plan_row['duration_months'];
    } else {
        $membership_fee = (float) ($subscription['amount'] ?? 0);
    }

    unset($_SESSION['first_subscription_plan_id'], $_SESSION['first_subscription_plan']);
} else {
    // NEW MEMBER: use the active plan selected from My Subscription.
    $selected_plan_id = (int) ($_SESSION['first_subscription_plan_id'] ?? 0);

    if ($selected_plan_id && isset($plan_options[$selected_plan_id])) {
        $selected_plan = $plan_options[$selected_plan_id];
        $current_plan = $selected_plan['name'];
        $current_plan_id = $selected_plan['id'];
        $current_plan_duration = $selected_plan['duration_months'];
        $membership_fee = $selected_plan['price'];
    } else {
        unset($_SESSION['first_subscription_plan_id'], $_SESSION['first_subscription_plan']);
    }
}


/* Change-plan context: derive price and ownership from the database. */
$change_stmt = mysqli_prepare($conn, "SELECT * FROM subscription_requests WHERE member_id=? AND status IN ('Pending','Awaiting Payment','Payment Pending','Scheduled') ORDER BY id DESC LIMIT 1");
mysqli_stmt_bind_param($change_stmt, 'i', $member_id);
mysqli_stmt_execute($change_stmt);
$change_request = mysqli_fetch_assoc(mysqli_stmt_get_result($change_stmt));
mysqli_stmt_close($change_stmt);
$requested_id = $_POST['subscription_request_id'] ?? $_GET['subscription_request_id'] ?? null;
$change_id = $change_request ? (int) $change_request['id'] : 0;
if ($requested_id !== null && (!is_scalar($requested_id) || (string) $requested_id !== (string) $change_id)) {
    http_response_code(403);
    exit('Invalid or outdated plan change request.');
}
$is_change = $change_request && in_array($change_request['status'], ['Awaiting Payment', 'Payment Pending'], true);
$change_plan_id = !empty($change_request['plan_id']) ? (int) $change_request['plan_id'] : null;
$original_plan = $subscription['plan_type'] ?? 'No Subscription';
$change_blocked = $change_request && $change_request['status'] !== 'Awaiting Payment';
if ($is_change) {
    $current_plan = $change_request['requested_plan'];
    $membership_fee = (float) $change_request['amount'];
    if (!$subscription || $original_plan !== $change_request['current_plan'])
        $change_blocked = true;
}
$payment_purpose = $is_change ? 'Change Plan' : ($pending_subscription ? 'Subscription Activation' : ($subscription ? 'Renewal' : 'New Subscription'));
// Integration guard: enable only after BOTH admin payment and Stripe handlers are updated.
$change_integration_ready = false;
$integration_blocked = $is_change && !$change_integration_ready;

/* =========================================================
   GET PAYMENT HISTORY
========================================================= */

$payment_query = mysqli_query(
    $conn,
    "SELECT *
     FROM payments
     WHERE member_id = '$member_id'
     ORDER BY payment_date DESC, id DESC"
);


/* DEMO manual payment requests: only admins confirm receipt of funds. */
if (empty($_SESSION['payment_csrf']))
    $_SESSION['payment_csrf'] = bin2hex(random_bytes(32));
$payment_message = '';
$payment_success = $_SESSION['manual_payment_success'] ?? '';
unset($_SESSION['manual_payment_success']);
$check_pending = mysqli_prepare($conn, "SELECT id FROM payment_requests WHERE member_id = ? AND status = 'Pending' LIMIT 1");
mysqli_stmt_bind_param($check_pending, 'i', $member_id);
mysqli_stmt_execute($check_pending);
$has_pending = mysqli_num_rows(mysqli_stmt_get_result($check_pending)) > 0;
mysqli_stmt_close($check_pending);
$valid_plan = $membership_fee > 0 && (($is_change && !empty($change_request['plan_id'])) || ($subscription !== null) || ($current_plan_id && isset($plan_options[$current_plan_id]))) && !$change_blocked && !$integration_blocked;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_manual_payment'])) {
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['payment_csrf'], $_POST['csrf'])) {
        http_response_code(403);
        exit('Invalid request');
    }
    $method = $_POST['payment_method'] ?? '';
    if (!in_array($method, ['DuitNow QR', 'Bank Transfer'], true)) {
        $payment_message = 'Please choose a manual payment method.';

    } elseif (!$valid_plan || ($is_change && (string) ($_POST['subscription_request_id'] ?? '') !== (string) $change_id)) {
        $payment_message = 'Please select a valid membership plan first.';

    } elseif ($has_pending) {
        $payment_message = 'You already have a pending manual payment request. Please wait for admin verification.';
    } elseif (!isset($_FILES['receipt']) || $_FILES['receipt']['error'] !== UPLOAD_ERR_OK) {
        $payment_message = 'Please upload your receipt.';
    } elseif ($_FILES['receipt']['size'] <= 0 || $_FILES['receipt']['size'] > 3 * 1024 * 1024) {
        $payment_message = 'Receipt must be non-empty and no larger than 3 MB.';
    } else {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($_FILES['receipt']['tmp_name']);
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];
        if (!isset($extensions[$mime])) {
            $payment_message = 'Only JPG, PNG or PDF receipts are allowed.';
        } else {
            $dir = __DIR__ . '/private_payment_proofs';
            if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
                $payment_message = 'Unable to create receipt directory.';
            } else {
                $filename = bin2hex(random_bytes(20)) . '.' . $extensions[$mime];
                if (!move_uploaded_file($_FILES['receipt']['tmp_name'], $dir . '/' . $filename))
                    $payment_message = 'Unable to save receipt.';
                else {

                    $sub_id = !empty($subscription['id'])
                        ? (int) $subscription['id']
                        : null;

                    $member_id = (int) $member_id;
                    $plan = $current_plan;
                    $amount = (float) $membership_fee;
                    $request_link = $is_change ? $change_id : null;
                    $saved = false;
                    mysqli_begin_transaction($conn);
                    try {
                        $lock = mysqli_prepare($conn, 'SELECT id FROM members WHERE id=? FOR UPDATE');
                        mysqli_stmt_bind_param($lock, 'i', $member_id);
                        mysqli_stmt_execute($lock);
                        mysqli_stmt_close($lock);
                        $check = mysqli_prepare($conn, "SELECT id FROM payment_requests WHERE member_id=? AND status='Pending' LIMIT 1 FOR UPDATE");
                        mysqli_stmt_bind_param($check, 'i', $member_id);
                        mysqli_stmt_execute($check);
                        $duplicate = mysqli_num_rows(mysqli_stmt_get_result($check)) > 0;
                        mysqli_stmt_close($check);
                        if ($duplicate)
                            throw new RuntimeException('Pending payment exists');
                        if ($pending_subscription) {
                            // Re-check under lock: admin may have cancelled it meanwhile.
                            $pending_lock = mysqli_prepare($conn, "SELECT plan_type, amount FROM subscriptions WHERE id=? AND member_id=? AND status='Pending Payment' FOR UPDATE");
                            mysqli_stmt_bind_param($pending_lock, 'ii', $sub_id, $member_id);
                            mysqli_stmt_execute($pending_lock);
                            $pending_now = mysqli_fetch_assoc(mysqli_stmt_get_result($pending_lock));
                            mysqli_stmt_close($pending_lock);
                            if (!$pending_now || $pending_now['plan_type'] !== $plan || abs((float) $pending_now['amount'] - $amount) > 0.001)
                                throw new RuntimeException('Pending subscription changed');
                        }
                        if ($is_change) {
                            $update = mysqli_prepare($conn, "UPDATE subscription_requests SET status='Payment Pending' WHERE id=? AND member_id=? AND status='Awaiting Payment' AND requested_plan=? AND amount=?");
                            mysqli_stmt_bind_param($update, 'iisd', $change_id, $member_id, $plan, $amount);
                            if (!mysqli_stmt_execute($update) || mysqli_stmt_affected_rows($update) !== 1)
                                throw new RuntimeException('Request changed');
                            mysqli_stmt_close($update);
                        }
                        $stmt = mysqli_prepare($conn, "INSERT INTO payment_requests (member_id,subscription_id,plan_type,amount,payment_method,proof_path,subscription_request_id,status) VALUES (?,?,?,?,?,?,?,'Pending')");
                        mysqli_stmt_bind_param($stmt, 'iisdssi', $member_id, $sub_id, $plan, $amount, $method, $filename, $request_link);
                        if (!mysqli_stmt_execute($stmt))
                            throw new RuntimeException('Insert failed');
                        mysqli_stmt_close($stmt);
                        mysqli_commit($conn);
                        $saved = true;
                    } catch (Throwable $e) {
                        mysqli_rollback($conn);
                        error_log('Manual payment: ' . $e->getMessage());
                    }
                    if ($saved) {
                        $_SESSION['manual_payment_success'] = 'Receipt submitted. Payment is pending admin verification.';
                        $_SESSION['payment_csrf'] = bin2hex(random_bytes(32));
                        header('Location: member_payment.php');
                        exit;
                    }
                    unlink($dir . '/' . $filename);
                    $payment_message = 'Unable to save payment request.';
                }
            }
        }
    }
}
$pending_stmt = mysqli_prepare($conn, 'SELECT id,plan_type,amount,payment_method,status,created_at,subscription_request_id FROM payment_requests WHERE member_id=? ORDER BY id DESC LIMIT 10');
mysqli_stmt_bind_param($pending_stmt, 'i', $member_id);
mysqli_stmt_execute($pending_stmt);
$pending_requests = mysqli_stmt_get_result($pending_stmt);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Payment - Unique Plus Gym</title>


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

            max-width: 750px;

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

        .page-header p {

            color: #777777;

            font-size: 15px;
        }


        /* =========================================================
   PAYMENT SECTION
========================================================= */

        .payment-section {

            background: #ffffff;

            padding: 28px;

            border-radius: 20px;

            box-shadow: 0 5px 20px rgba(0, 0, 0, 0.08);

            margin-bottom: 30px;
        }


        /* =========================================================
   STEP TITLE
========================================================= */

        .step-title {

            font-size: 17px;

            font-weight: 800;

            margin-bottom: 14px;
        }


        /* =========================================================
   PLAN BADGE
========================================================= */

        .plan-badge {

            display: inline-block;

            background: #e6e6e6;

            padding: 10px 25px;

            border-radius: 6px;

            font-size: 15px;

            font-weight: 800;

            text-transform: uppercase;

            margin-bottom: 28px;
        }


        /* =========================================================
   PAYMENT DETAILS
========================================================= */

        .payment-details {

            margin-bottom: 30px;
        }

        .payment-row {

            display: flex;

            justify-content: space-between;

            align-items: center;

            padding: 10px 0;

            font-size: 15px;
        }

        .payment-label {
            color: #666666;
        }

        .payment-value {
            font-weight: 700;
        }

        .total-row {

            border-top: 1px solid #cccccc;

            margin-top: 5px;

            padding-top: 15px;
        }

        .total-label {
            font-weight: 800;
        }

        .total-value {

            font-size: 19px;

            font-weight: 800;

            color: #a87516;
        }


        /* =========================================================
   PAYMENT METHOD
========================================================= */

        .payment-methods {
            margin-bottom: 25px;
        }

        .payment-option {

            display: flex;

            align-items: center;

            gap: 10px;

            margin: 15px 0;

            font-size: 16px;

            cursor: pointer;
        }

        .payment-option input {

            appearance: none;

            width: 17px;

            height: 17px;

            border: 2px solid #333333;

            border-radius: 50%;

            cursor: pointer;

            position: relative;
        }

        .payment-option input:checked {

            border-color: #b8860b;
        }

        .payment-option input:checked:after {

            content: "";

            width: 9px;

            height: 9px;

            background: #b8860b;

            border-radius: 50%;

            position: absolute;

            top: 2px;

            left: 2px;
        }


        /* =========================================================
   PAY BUTTON
========================================================= */

        .pay-btn {

            width: 100%;

            border: none;

            padding: 16px;

            background: #b8860b;

            color: #111111;

            font-family: 'Urbanist', sans-serif;

            font-size: 16px;

            font-weight: 800;

            border-radius: 8px;

            cursor: pointer;

            transition: 0.2s;
        }

        .pay-btn:hover {

            background: #966d09;

            color: white;
        }


        /* =========================================================
   PAYMENT HISTORY HEADER
========================================================= */

        .history-header {

            display: flex;

            justify-content: space-between;

            align-items: center;

            margin-bottom: 15px;
        }

        .history-header h2 {

            font-size: 27px;

            font-weight: 800;
        }

        .see-all {

            color: #777777;

            font-size: 14px;

            text-decoration: none;
        }

        .see-all:hover {
            color: #b8860b;
        }


        /* =========================================================
   MONTH TITLE
========================================================= */

        .month-title {

            color: #666666;

            font-size: 15px;

            margin: 18px 0 8px;
        }


        /* =========================================================
   PAYMENT HISTORY ITEM
========================================================= */

        .payment-history-item {

            background: #ffffff;

            padding: 17px 18px;

            border-radius: 8px;

            margin-bottom: 10px;

            display: flex;

            align-items: center;

            justify-content: space-between;

            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.05);
        }

        .payment-history-left {

            display: flex;

            align-items: center;

            gap: 14px;
        }

        .payment-icon {

            width: 48px;

            height: 48px;

            background: #b8860b;

            border-radius: 8px;

            display: flex;

            align-items: center;

            justify-content: center;

            color: white;

            font-size: 21px;
        }

        .payment-info h3 {

            font-size: 16px;

            margin-bottom: 6px;
        }

        .payment-info p {

            font-size: 13px;

            color: #777777;
        }

        .receipt-link {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            margin-top: 7px;
            color: #8a6508;
            font-size: 13px;
            font-weight: 700;
            text-decoration: none;
            border-bottom: 1px solid rgba(184, 134, 11, .45);
        }

        .receipt-link:hover {
            color: #b8860b;
        }

        .payment-history-right {
            text-align: right;
        }

        .payment-amount {

            color: #24834a;

            font-size: 17px;

            font-weight: 800;

            margin-bottom: 6px;
        }

        .success-badge {

            display: inline-block;

            background: #d9f0df;

            color: #287a43;

            padding: 5px 10px;

            border-radius: 5px;

            font-size: 12px;

            font-weight: 700;
        }


        /* =========================================================
   EMPTY HISTORY
========================================================= */

        .empty-history {

            background: white;

            padding: 45px 20px;

            text-align: center;

            border-radius: 15px;
        }

        .empty-history i {

            font-size: 45px;

            color: #b8860b;

            margin-bottom: 15px;
        }

        .empty-history h3 {
            margin-bottom: 5px;
        }

        .empty-history p {
            color: #777777;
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

                padding: 25px 8px 100px;
            }

            .page-header {

                padding: 0 8px;
            }

            .page-header h1 {

                font-size: 24px;
            }

            .payment-section {

                border-radius: 15px;

                padding: 22px 16px;

                margin-left: 0;

                margin-right: 0;
            }

            .history-header {

                padding: 0 8px;
            }

            .history-header h2 {

                font-size: 23px;
            }

            .payment-history-item {

                border-radius: 10px;

                padding: 15px;
            }

            .payment-icon {

                display: none;
            }

            .payment-history-left {

                gap: 0;
            }

            .payment-info h3 {

                font-size: 15px;
            }

            .payment-info p {

                font-size: 12px;
            }

            .payment-amount {

                font-size: 15px;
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

        .pay-btn:disabled {
            opacity: .55;
            cursor: not-allowed;
        }
    

        /* Demo-only manual payment visuals */
        .demo-payment-panel { padding: 18px; background: #fff3d6; border-radius: 12px; margin-bottom: 15px; color: #252525; }
        .demo-warning { font-weight: 800; font-size: 15px; letter-spacing: .2px; }
        .demo-description { margin: 8px 0 14px; line-height: 1.5; }
        .demo-qr-card { width: 190px; max-width: 100%; margin: 12px auto 0; padding: 12px; background: #fff; border: 1px solid #b8860b; border-radius: 12px; text-align: center; box-sizing: border-box; }
        .demo-qr-heading { display: flex; justify-content: center; align-items: center; gap: 8px; margin-bottom: 9px; text-align: left; }
        .demo-qr-mark { display: grid; place-items: center; width: 34px; height: 34px; border-radius: 9px; background: #c2185b; color: #fff; font-weight: 800; font-size: 20px; }
        .demo-qr-heading small { color: #666; letter-spacing: 1px; }
        .demo-qr-image { display: block; width: 145px; height: 145px; max-width: 100%; object-fit: contain; margin: 0 auto 9px; }
        .demo-qr-label { background: #c2185b; color: #fff; padding: 8px 5px; border-radius: 7px; font-size: 12px; font-weight: 800; }
        .demo-bank-card { display: flex; align-items: center; gap: 22px; padding: 16px; background: #fff; border-radius: 10px; margin-top: 12px; }
        .demo-bank-brand { min-width: 145px; display: flex; align-items: center; gap: 9px; padding: 13px; border-radius: 9px; background: #252525; color: #fff; }
        .demo-bank-symbol { display: grid; place-items: center; width: 39px; height: 39px; border-radius: 50%; background: #b8860b; color: #171717; font-weight: 900; font-size: 13px; }
        .demo-bank-brand strong { font-size: 19px; }
        .demo-bank-brand small { display: block; font-size: 9px; letter-spacing: 1px; color: #f0d78c; }
        .demo-bank-details { flex: 1; min-width: 0; border-left: 2px solid #b8860b; padding-left: 20px; }
        .demo-bank-details div { display: flex; flex-wrap: wrap; gap: 8px; margin: 7px 0; }
        .demo-bank-details span { min-width: 112px; color: #666; }
        .demo-account-number { letter-spacing: 1.5px; font-size: 18px; }
        @media (max-width: 560px) { .demo-bank-card { flex-direction: column; align-items: stretch; gap: 14px; } .demo-bank-brand { width: fit-content; } .demo-bank-details { border-left: 0; border-top: 2px solid #b8860b; padding: 12px 0 0; } }

    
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
/* "Payment History" sits on the dark page background: keep it readable. */
.history-header h2 { color:#FFFFFF; }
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


    <!-- =========================================================
     SIDEBAR
========================================================= -->

    <?php require_once __DIR__ . '/components/member_header.php'; ?>
    <?php require_once __DIR__ . '/components/member_sidebar.php'; ?>

    <div class="main-content">


        <!-- PAGE HEADER -->

        <div class="page-header">

            <h1>
                Payment
            </h1>

            <p>
                Complete your payment
            </p>

        </div>



        <!-- =====================================================
         PAYMENT SECTION
    ====================================================== -->

        <div class="payment-section">


            <?php if ($change_request): ?>
                <div style="padding:15px;background:#fff3d6;border-radius:10px;margin-bottom:20px">
                    <strong>Plan Change — <?= htmlspecialchars($change_request['status']) ?></strong>
                    <p style="margin-top:8px">Current plan: <?= htmlspecialchars($original_plan) ?> · Requested plan:
                        <?= htmlspecialchars($change_request['requested_plan']) ?></p>
                    <p style="margin-top:8px">Your new plan will begin after your current subscription expires, once payment
                        is confirmed.</p>
                    <?php if ($integration_blocked): ?>
                        <p style="margin-top:8px">Change plan payment is temporarily unavailable while payment integration is
                            being updated.</p><?php endif; ?>
                    <?php if ($change_blocked && !$integration_blocked): ?>
                        <p style="margin-top:8px">Payment is unavailable while your plan change is being processed.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($pending_subscription): ?>
                <div style="padding:15px;background:#fff3d6;border-radius:10px;margin-bottom:20px">
                    <strong>Subscription Awaiting Payment</strong>
                    <p style="margin-top:8px">The gym has created a <?= htmlspecialchars($pending_subscription['plan_type']) ?>
                        subscription for you. It will be activated once your payment is confirmed. Your membership
                        start and end dates are set on the day the payment is confirmed.</p>
                </div>
            <?php endif; ?>
            <!-- SELECTED PLAN -->

            <div class="step-title">

                1. Selected Plan:

            </div>


            <div class="plan-badge">

                <?php
                echo htmlspecialchars($current_plan);
                ?>

            </div>



            <!-- PAYMENT DETAILS -->

            <div class="step-title">

                2. Payment Details:

            </div>


            <div class="payment-details">
                <div class="payment-row">
                    <div class="payment-label">Payment Purpose</div>
                    <div class="payment-value"><?= htmlspecialchars($payment_purpose) ?></div>
                </div>
                <div class="payment-row">
                    <div class="payment-label">Membership Category</div>
                    <div class="payment-value"><?= htmlspecialchars($membership_category) ?></div>
                </div>


                <div class="payment-row">

                    <div class="payment-label">

                        Membership fee

                    </div>


                    <div class="payment-value">

                        RM
                        <?php
                        echo number_format(
                            $membership_fee,
                            2
                        );
                        ?>

                    </div>

                </div>


                <div class="payment-row">

                    <div class="payment-label">

                        Discount

                    </div>


                    <div class="payment-value">

                        -

                    </div>

                </div>


                <div class="payment-row total-row">

                    <div class="total-label">

                        Total Amount

                    </div>


                    <div class="total-value">

                        RM
                        <?php
                        echo number_format(
                            $membership_fee,
                            2
                        );
                        ?>

                    </div>

                </div>


            </div>



            <!-- PAYMENT METHOD -->

            <div class="step-title">

                3. Payment Method:

            </div>


            <?php if ($payment_success): ?>
                <p style="color:green;margin-bottom:15px">Receipt submitted. Payment is Pending admin verification.</p>
            <?php endif; ?>
            <?php if ($payment_message): ?>
                <p style="color:#a00;margin-bottom:15px"><?= htmlspecialchars($payment_message) ?></p><?php endif; ?>
            <?php if ($has_pending): ?>
                <p style="color:#8a6514;margin-bottom:15px">A manual payment request is pending. Please wait for admin
                    verification before making another payment.</p>
            <?php endif; ?>
            <form method="post" enctype="multipart/form-data" id="paymentForm" action="member_payment.php">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['payment_csrf']) ?>">
                <?php if ($current_plan_id): ?>
                    <input type="hidden" name="selected_plan_id" value="<?= (int) $current_plan_id ?>">
                <?php endif; ?>
                <?php if ($is_change): ?><input type="hidden" name="subscription_request_id"
                        value="<?= $change_id ?>"><?php endif; ?>
                <div class="payment-methods">
                    <label class="payment-option"><input type="radio" name="payment_method" value="Stripe" checked
                            onchange="togglePaymentMethod()"> Stripe (Test Mode)</label>
                    <label class="payment-option"><input type="radio" name="payment_method" value="DuitNow QR"
                            onchange="togglePaymentMethod()"> DuitNow QR (Manual)</label>
                    <label class="payment-option"><input type="radio" name="payment_method" value="Bank Transfer"
                            onchange="togglePaymentMethod()"> Bank Transfer (Manual)</label>
                </div>
                <div id="stripeInfo" style="padding:15px;background:#fff3d6;border-radius:10px;margin-bottom:15px">
                    <strong>Stripe Checkout (Test Mode)</strong>
                    <p style="margin-top:8px">
                        You will be redirected to Stripe's secure checkout page
                        to complete your payment using a test card.
                        No real money will be charged.
                    </p>
                </div>
                <div id="qrInfo" hidden class="demo-payment-panel">
                    <div class="demo-warning">DEMO ONLY</div>
                    <p class="demo-description">DuitNow QR for demonstration purposes only.</p>
                    <div class="demo-qr-card">
                        <div class="demo-qr-heading"><span class="demo-qr-mark">D</span><span><strong>DuitNow</strong><br><small>QR DEMO</small></span></div>
                        <img src="demo_payment_qr.png" alt="DuitNow demo QR code" class="demo-qr-image">
                        <div class="demo-qr-label">DEMO ONLY</div>
                    </div>
                </div>
                <div id="bankInfo" hidden class="demo-payment-panel">
                    <div class="demo-warning">DEMO ONLY</div>
                    <p class="demo-description">Bank transfer details for demonstration purposes only.</p>
                    <div class="demo-bank-card">
                        <div class="demo-bank-brand"><span class="demo-bank-symbol">UPG</span><span><strong>UPG</strong><small> DEMO BANK</small></span></div>
                        <div class="demo-bank-details">
                            <div><span>Account Name</span><strong>Unique Plus Gym (DEMO)</strong></div>
                            <div><span>Account Number</span><strong class="demo-account-number">0000 0000 0000</strong></div>
                        </div>
                    </div>
                </div>
                <div id="receiptInfo" hidden style="margin-bottom:18px"><label for="receipt">Upload receipt (JPG, PNG,
                        PDF; max 3MB)</label><input type="file" name="receipt" id="receipt"
                        accept="image/jpeg,image/png,application/pdf" style="display:block;margin-top:8px;width:100%">
                </div>
                <button class="pay-btn" id="payButton" type="submit" name="submit_manual_payment" <?= (!$valid_plan || $has_pending) ? 'disabled' : '' ?>>
                    Pay Now
                </button>
            </form>
        </div>



        <!-- =====================================================
         PAYMENT HISTORY
    ====================================================== -->

        <div class="payment-section">
            <h2 style="margin-bottom:15px">Payment Requests</h2>
            <?php if (mysqli_num_rows($pending_requests) === 0): ?>
                <p>No manual payment requests yet.</p><?php endif; ?>
            <?php while ($req = mysqli_fetch_assoc($pending_requests)): ?>
                <p style="padding:10px 0;border-bottom:1px solid #eee">
                    <?= !empty($req['subscription_request_id']) ? 'Change Plan · ' : '' ?>    <?= htmlspecialchars($req['plan_type']) ?>
                    · RM
                    <?= number_format($req['amount'], 2) ?> · <?= htmlspecialchars($req['payment_method']) ?> —
                    <strong><?= htmlspecialchars($req['status']) ?></strong>
                </p>
            <?php endwhile; ?>
        </div>
        <div class="history-header">


            <h2>

                Payment History

            </h2>


            <a href="#history" class="see-all">

                See All

            </a>


        </div>



        <div id="history">


            <?php

            if ($payment_query && mysqli_num_rows($payment_query) > 0) {

                $current_month = "";

                while ($payment = mysqli_fetch_assoc($payment_query)) {

                    $payment_month = date(
                        "F Y",
                        strtotime($payment['payment_date'])
                    );


                    if ($current_month != $payment_month) {

                        $current_month = $payment_month;

                        ?>


                        <div class="month-title">

                            <?php
                            echo htmlspecialchars($current_month);
                            ?>

                        </div>


                        <?php

                    }

                    ?>


                    <!-- PAYMENT ITEM -->

                    <div class="payment-history-item">


                        <div class="payment-history-left">


                            <div class="payment-icon">

                                <i class="fa-regular fa-calendar"></i>

                            </div>


                            <div class="payment-info">


                                <h3>

                                    <?php

                                    if (!empty($payment['plan_type'])) {

                                        echo htmlspecialchars(
                                            $payment['plan_type']
                                        );

                                    } else {

                                        echo "Membership";

                                    }

                                    ?>

                                    Plan

                                </h3>


                                <p>

                                    <?php

                                    if (!empty($payment['payment_date'])) {

                                        echo date(
                                            "d F Y",
                                            strtotime(
                                                $payment['payment_date']
                                            )
                                        );

                                    } else {

                                        echo "-";

                                    }

                                    ?>

                                    •

                                    <?php

                                    if (!empty($payment['payment_method'])) {

                                        echo htmlspecialchars(
                                            $payment['payment_method']
                                        );

                                    } else {

                                        echo "-";

                                    }

                                    ?>

                                </p>

                                <?php if (($payment['payment_type'] ?? '') === 'Member'): ?>
                                    <a class="receipt-link" href="payment_receipt.php?id=<?= (int) $payment['id'] ?>">
                                        <i class="fa-solid fa-receipt"></i> View Receipt
                                    </a>
                                <?php endif; ?>


                            </div>


                        </div>



                        <div class="payment-history-right">


                            <div class="payment-amount">

                                RM
                                <?php

                                echo number_format(
                                    (float) $payment['amount'],
                                    2
                                );

                                ?>

                            </div>


                            <div class="success-badge">

                                Success

                            </div>


                        </div>


                    </div>


                    <?php

                }

            } else {

                ?>


                <!-- EMPTY HISTORY -->

                <div class="empty-history">


                    <i class="fa-solid fa-receipt"></i>


                    <h3>

                        No Payment History

                    </h3>


                    <p>

                        You do not have any payment records yet.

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



    <!-- =========================================================
     JAVASCRIPT
========================================================= -->

    <script src="assets/js/member.js"></script>
    <script>



        /* =========================================================
           PAY NOW
        ========================================================= */


        function togglePaymentMethod() {
            const method = document.querySelector(
                'input[name="payment_method"]:checked'
            ).value;

            document.getElementById('stripeInfo').hidden =
                method !== 'Stripe';

            document.getElementById('qrInfo').hidden =
                method !== 'DuitNow QR';

            document.getElementById('bankInfo').hidden =
                method !== 'Bank Transfer';

            document.getElementById('receiptInfo').hidden =
                method === 'Stripe';

            const form = document.getElementById('paymentForm');
            const btn = document.getElementById('payButton');
            const receipt = document.getElementById('receipt');

            if (method === 'Stripe') {
                form.action = 'create_checkout_session.php';
                btn.textContent = 'Pay with Stripe';
                btn.name = 'submit_stripe_payment';
                btn.disabled = paymentBlocked || paymentBusy;
                receipt.required = false;
            } else {
                form.action = 'member_payment.php';
                btn.textContent = 'Submit Receipt for Approval';
                btn.name = 'submit_manual_payment';
                btn.disabled = paymentBlocked || paymentBusy;
                receipt.required = true;
            }
        }

        const paymentBlocked = <?= json_encode(!$valid_plan || $has_pending) ?>;
        const validPlan = <?= json_encode($valid_plan) ?>;
        const planName = <?= json_encode($current_plan, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const total = <?= json_encode(number_format($membership_fee, 2, '.', '')) ?>;
        let paymentBusy = false;
        const paymentForm = document.getElementById('paymentForm');
        const payButton = document.getElementById('payButton');
        const receiptInput = document.getElementById('receipt');
        const theme = { background: '#1e1e1e', color: '#fff', confirmButtonColor: '#b8860b', cancelButtonColor: '#555' };
        function paymentAlert(title, text, icon) {
            if (window.Swal) return Swal.fire({ ...theme, title, text, icon });
            alert(title + ': ' + text);
        }
        paymentForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (paymentBusy) return;
            if (!validPlan || paymentBlocked) { paymentAlert('Unable to proceed', 'Select a valid plan and ensure no manual request is pending.', 'error'); return; }
            const method = paymentForm.querySelector('input[name="payment_method"]:checked')?.value;
            if (!['Stripe', 'DuitNow QR', 'Bank Transfer'].includes(method)) { paymentAlert('Select payment method', 'Please select a valid payment method.', 'error'); return; }
            const manual = method !== 'Stripe';
            if (manual) {
                const file = receiptInput.files[0];
                if (!file || file.size <= 0 || file.size > 3 * 1024 * 1024 || !/\.(jpe?g|png|pdf)$/i.test(file.name) || (file.type && !['image/jpeg', 'image/png', 'application/pdf'].includes(file.type))) {
                    paymentAlert('Invalid receipt', 'Upload a JPG, PNG or PDF receipt no larger than 3 MB.', 'error'); return;
                }
            }
            paymentBusy = true;
            payButton.disabled = true;
            const title = manual ? 'Submit Receipt?' : 'Proceed to Stripe?';
            const message = planName + ' — RM' + total + ' via ' + method + '. ' + (manual ? 'Your demo receipt will be pending admin verification.' : 'Test mode only. No real money will be charged.');
            let confirmed = false;
            try {
                confirmed = window.Swal ? (await Swal.fire({ ...theme, title, text: message, icon: 'question', showCancelButton: true, confirmButtonText: manual ? 'Yes, Submit' : 'Yes, Proceed', cancelButtonText: 'No, Cancel', reverseButtons: true })).isConfirmed : confirm(title + '\n' + message);
                if (!confirmed) return;
                paymentForm.action = manual ? 'member_payment.php' : 'create_checkout_session.php';
                const action = document.createElement('input');
                action.type = 'hidden'; action.name = manual ? 'submit_manual_payment' : 'submit_stripe_payment'; action.value = '1'; action.dataset.confirmedAction = '1';
                paymentForm.appendChild(action);
                receiptInput.disabled = !manual;
                HTMLFormElement.prototype.submit.call(paymentForm);
            } finally {
                if (!confirmed) { paymentBusy = false; togglePaymentMethod(); }
            }
        });
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) { paymentBusy = false; receiptInput.disabled = false; paymentForm.querySelectorAll('[data-confirmed-action]').forEach(el => el.remove()); togglePaymentMethod(); }
        });
        togglePaymentMethod();
        const paymentError = <?= json_encode($payment_message, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const paymentSuccess = <?= json_encode($payment_success, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        if (paymentError) paymentAlert('Payment Request Failed', paymentError, 'error');
        else if (paymentSuccess) paymentAlert('Receipt Submitted', paymentSuccess, 'success');


    </script>


</body>

</html>