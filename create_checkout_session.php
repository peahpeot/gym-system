<?php
session_start();
require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/stripe_config.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set('Asia/Kuala_Lumpur');

if (!isset($_SESSION['user_id']) || strtolower($_SESSION['role'] ?? '') !== 'member') {
    http_response_code(403);
    exit('Access denied.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Invalid request method.');
}
if (empty($_SESSION['payment_csrf']) || !is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['payment_csrf'], $_POST['csrf'])) {
    http_response_code(403);
    exit('Invalid payment request.');
}

function checkoutRows($conn, $sql, $types, ...$args)
{
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$args);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

$transaction = false;
$checkout = null;

try {
    require_once __DIR__ . '/subscription_status.php';
    require_once __DIR__ . '/subscription_activation.php';
    refreshSubscriptionStatuses($conn);

    $conn->begin_transaction();
    $transaction = true;

    $member = checkoutRows(
        $conn,
        'SELECT id, membership_category FROM members WHERE user_id=? LIMIT 1 FOR UPDATE',
        'i',
        (int) $_SESSION['user_id']
    )[0] ?? null;
    if (!$member) {
        throw new RuntimeException('Member not found.');
    }

    $member_id = (int) $member['id'];
    $today = date('Y-m-d');
    $category = ($member['membership_category'] ?? 'General') === 'Student' ? 'Student' : 'General';

    $subscription = checkoutRows(
        $conn,
        'SELECT id, plan_id, plan_type FROM subscriptions WHERE member_id=? AND start_date<=? ORDER BY CASE WHEN end_date>=? THEN 0 ELSE 1 END,end_date DESC,id DESC LIMIT 1 FOR UPDATE',
        'iss',
        $member_id,
        $today,
        $today
    )[0] ?? null;
    $subscription_id = $subscription ? (int) $subscription['id'] : null;
    // An admin-created subscription awaiting payment takes priority: the member
    // pays for exactly that subscription (saved plan and amount).
    $pending_subscription = findPendingPaymentSubscription($conn, $member_id, true);

    $requests = checkoutRows(
        $conn,
        "SELECT * FROM subscription_requests WHERE member_id=? AND status IN ('Pending','Awaiting Payment','Payment Pending','Scheduled') FOR UPDATE",
        'i',
        $member_id
    );
    if (count($requests) > 1) {
        throw new RuntimeException('Multiple open plan requests. Contact admin.');
    }
    $request = $requests[0] ?? null;
    $change_id = null;
    $posted = $_POST['subscription_request_id'] ?? null;

    if ($posted !== null) {
        $change_id = filter_var($posted, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (
            !$change_id || !$request || (int) $request['id'] !== $change_id ||
            !in_array($request['status'], ['Awaiting Payment', 'Payment Pending'], true) ||
            !$subscription || $subscription['plan_type'] !== $request['current_plan'] ||
            !empty($request['payment_id']) || !empty($request['new_subscription_id'])
        ) {
            throw new RuntimeException('Invalid or unavailable plan change request.');
        }
    }

    if ($request && $change_id === null) {
        throw new RuntimeException('Resolve your existing plan change request before making another payment.');
    }
    if (checkoutRows($conn, "SELECT id FROM subscriptions WHERE member_id=? AND start_date>? LIMIT 1 FOR UPDATE", 'is', $member_id, $today)) {
        throw new RuntimeException('A future subscription already exists.');
    }
    if (checkoutRows($conn, "SELECT id FROM payment_requests WHERE member_id=? AND status='Pending' LIMIT 1 FOR UPDATE", 'i', $member_id)) {
        throw new RuntimeException('A manual payment is pending verification.');
    }

    $plan = '';
    $plan_id = 0;
    $duration_months = 0;
    $amount = 0.0;
    $purpose = $subscription ? 'renewal' : 'first_subscription';

    if ($pending_subscription !== null) {
        if ($change_id !== null) {
            throw new RuntimeException('Please complete payment for your pending subscription first.');
        }
        $subscription_id = (int) $pending_subscription['id'];
        $plan_id = (int) ($pending_subscription['plan_id'] ?? 0);
        // Inactive plans stay payable for a subscription created before deactivation.
        $plan_row = $plan_id > 0 ? (checkoutRows(
            $conn,
            'SELECT id, plan_name, duration_months FROM subscription_plans WHERE id=? LIMIT 1 FOR UPDATE',
            'i',
            $plan_id
        )[0] ?? null) : null;
        if (!$plan_row || $plan_row['plan_name'] !== $pending_subscription['plan_type']) {
            throw new RuntimeException('Your pending subscription plan could not be verified. Please contact admin.');
        }
        $plan = $plan_row['plan_name'];
        $duration_months = (int) $plan_row['duration_months'];
        $amount = (float) $pending_subscription['amount'];
        if ($duration_months < 1 || !is_finite($amount) || $amount <= 0) {
            throw new RuntimeException('Your pending subscription has an invalid duration or amount. Please contact admin.');
        }
        $purpose = 'activate_subscription';
    } elseif ($change_id !== null) {
        // A submitted plan-change request keeps its approved amount even if the plan is later deactivated.
        $plan_id = (int) ($request['plan_id'] ?? 0);
        if ($plan_id < 1) {
            throw new RuntimeException('The requested plan is not linked to a valid subscription plan. Contact admin.');
        }
        $plan_row = checkoutRows(
            $conn,
            'SELECT id, plan_name, duration_months FROM subscription_plans WHERE id=? LIMIT 1 FOR UPDATE',
            'i',
            $plan_id
        )[0] ?? null;
        if (!$plan_row) {
            throw new RuntimeException('The requested subscription plan could not be found. Contact admin.');
        }
        $plan = $plan_row['plan_name'];
        $duration_months = (int) $plan_row['duration_months'];
        $amount = (float) $request['amount'];
        if ($duration_months < 1 || !is_finite($amount) || $amount <= 0 || empty($request['approved_at'])) {
            throw new RuntimeException('Invalid approved plan or amount.');
        }
        $purpose = 'change_plan';
    } else {
        // First subscription uses the selected plan ID saved by member_payment.php.
        // Renewal uses the plan ID attached to the current subscription.
        if ($subscription) {
            $plan_id = (int) ($subscription['plan_id'] ?? 0);
            if ($plan_id > 0) {
                $plan_row = checkoutRows(
                    $conn,
                    'SELECT id, plan_name, duration_months, general_price, student_price, is_active FROM subscription_plans WHERE id=? LIMIT 1 FOR UPDATE',
                    'i',
                    $plan_id
                )[0] ?? null;
            } else {
                // Legacy subscriptions may not have a plan_id; resolve by their saved plan name.
                $plan_row = checkoutRows(
                    $conn,
                    'SELECT id, plan_name, duration_months, general_price, student_price, is_active FROM subscription_plans WHERE plan_name=? LIMIT 1 FOR UPDATE',
                    's',
                    $subscription['plan_type']
                )[0] ?? null;
                if ($plan_row) {
                    $plan_id = (int) $plan_row['id'];
                }
            }
        } else {
            $plan_id = filter_var(
                $_SESSION['first_subscription_plan_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            ) ?: 0;
            if ($plan_id < 1) {
                throw new RuntimeException('Please select a valid membership plan first.');
            }
            $plan_row = checkoutRows(
                $conn,
                'SELECT id, plan_name, duration_months, general_price, student_price, is_active FROM subscription_plans WHERE id=? LIMIT 1 FOR UPDATE',
                'i',
                $plan_id
            )[0] ?? null;
        }

        if (!$plan_row || (int) $plan_row['is_active'] !== 1) {
            throw new RuntimeException('This subscription plan is unavailable. Please return to My Subscription and select an active plan.');
        }
        $plan = $plan_row['plan_name'];
        $duration_months = (int) $plan_row['duration_months'];
        $amount = $category === 'Student'
            ? (float) $plan_row['student_price']
            : (float) $plan_row['general_price'];

        if ($duration_months < 1 || !is_finite($amount) || $amount <= 0) {
            throw new RuntimeException('The selected plan has an invalid duration or price. Contact admin.');
        }
    }

    // Never replace an unresolved paid session. Expire open sessions before retrying.
    $pending = checkoutRows(
        $conn,
        "SELECT id,stripe_session_id,subscription_request_id FROM stripe_payments WHERE member_id=? AND status='Pending' FOR UPDATE",
        'i',
        $member_id
    );
    if ($change_id !== null && $request['status'] === 'Payment Pending') {
        $matching = array_filter($pending, static fn($row) => (int) $row['subscription_request_id'] === $change_id);
        if (!$matching) {
            throw new RuntimeException('Pending change payment requires admin review.');
        }
    }
    foreach ($pending as $row) {
        $old = $stripe->checkout->sessions->retrieve($row['stripe_session_id'], []);
        if ($old->payment_status !== 'unpaid' || $old->status === 'complete') {
            throw new RuntimeException('A previous Stripe payment requires verification. Contact admin before paying again.');
        }
        if ($old->status === 'open') {
            $old = $stripe->checkout->sessions->expire($old->id, []);
        }
        if ($old->status !== 'expired' || $old->payment_status !== 'unpaid') {
            throw new RuntimeException('Previous checkout could not be safely closed.');
        }
        $stmt = $conn->prepare("UPDATE stripe_payments SET status='Failed' WHERE id=? AND status='Pending'");
        $stmt->bind_param('i', $row['id']);
        $stmt->execute();
        $stmt->close();
    }

    if ($change_id !== null && $request['status'] === 'Awaiting Payment') {
        $stmt = $conn->prepare("UPDATE subscription_requests SET status='Payment Pending' WHERE id=? AND member_id=? AND status='Awaiting Payment' AND payment_id IS NULL AND new_subscription_id IS NULL");
        $stmt->bind_param('ii', $change_id, $member_id);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) {
            throw new RuntimeException('Plan request changed. Please refresh.');
        }
        $stmt->close();
    }

    $checkout = $stripe->checkout->sessions->create([
        'mode' => 'payment',
        'line_items' => [[
            'price_data' => [
                'currency' => 'myr',
                'product_data' => [
                    'name' => "Unique Plus Gym - $plan Plan" . ($change_id !== null ? ' (Change Plan)' : ''),
                    'description' => $duration_months . ' month' . ($duration_months === 1 ? '' : 's') . ' membership',
                ],
                'unit_amount' => (int) round($amount * 100),
            ],
            'quantity' => 1,
        ]],
        'metadata' => [
            'member_id' => (string) $member_id,
            'subscription_id' => $subscription_id === null ? '' : (string) $subscription_id,
            'subscription_request_id' => $change_id === null ? '' : (string) $change_id,
            'plan_id' => (string) $plan_id,
            'plan_type' => $plan,
            'duration_months' => (string) $duration_months,
            'payment_type' => $purpose,
        ],
        'success_url' => 'https://uniqueplusgym.my/stripe_success.php?session_id={CHECKOUT_SESSION_ID}',
        'cancel_url' => 'https://uniqueplusgym.my/member_payment.php?stripe=cancel' . ($change_id !== null ? '&subscription_request_id=' . $change_id : ''),
    ]);

    $stmt = $conn->prepare("INSERT INTO stripe_payments (member_id,subscription_id,plan_type,amount,stripe_session_id,subscription_request_id,status) VALUES (?,?,?,?,?,?,'Pending')");
    $session_id = $checkout->id;
    $stmt->bind_param('iisdsi', $member_id, $subscription_id, $plan, $amount, $session_id, $change_id);
    $stmt->execute();
    $stmt->close();

    $conn->commit();
    $transaction = false;

    if ($subscription) {
        unset($_SESSION['first_subscription_plan_id'], $_SESSION['first_subscription_plan']);
    }
    header('Location: ' . $checkout->url, true, 303);
    exit();
} catch (Throwable $e) {
    if ($transaction) {
        $conn->rollback();
        if ($checkout) {
            try {
                $stripe->checkout->sessions->expire($checkout->id, []);
            } catch (Throwable $cleanup) {
                error_log('Stripe checkout cleanup: ' . $cleanup->getMessage());
            }
        }
    }
    error_log('Stripe Checkout error: ' . $e->getMessage());
    http_response_code(409);
    echo '<h3>Unable to start Stripe Checkout</h3><p>' . htmlspecialchars(
        $e instanceof RuntimeException && !($e instanceof mysqli_sql_exception)
            ? $e->getMessage()
            : 'Please contact admin or try again later.',
        ENT_QUOTES,
        'UTF-8'
    ) . '</p><p><a href="member_payment.php">Back to Payment</a></p>';
}
