<?php
require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/vendor/autoload.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

date_default_timezone_set('Asia/Kuala_Lumpur');

// Calculate membership end date using the duration stored in subscription_plans.
function calculateMembershipEndDate(
    DateTimeImmutable $baseDate,
    int $durationMonths
): string {
    if ($durationMonths < 1) {
        throw new RuntimeException('Invalid subscription duration.');
    }

    $originalDay = (int) $baseDate->format('j');
    $targetMonth = $baseDate
        ->modify('first day of this month')
        ->modify("+{$durationMonths} months");

    $targetDay = min($originalDay, (int) $targetMonth->format('t'));

    return $targetMonth
        ->setDate(
            (int) $targetMonth->format('Y'),
            (int) $targetMonth->format('m'),
            $targetDay
        )
        ->format('Y-m-d');
}

// Load a plan by ID. Inactive plans remain valid for a checkout that was
// already created, so this lookup intentionally does not filter is_active.
function getWebhookPlan(mysqli $conn, int $planId): array {
    if ($planId < 1) {
        throw new RuntimeException('Missing subscription plan ID.');
    }

    $stmt = $conn->prepare(
        'SELECT id, plan_name, duration_months FROM subscription_plans WHERE id=? LIMIT 1 FOR UPDATE'
    );
    $stmt->bind_param('i', $planId);
    $stmt->execute();
    $plan = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$plan || (int)$plan['duration_months'] < 1) {
        throw new RuntimeException('Subscription plan details could not be verified.');
    }

    return $plan;
}

// Read and verify Stripe webhook.
$payload = file_get_contents('php://input');
$signature = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
$webhookSecret = getenv('STRIPE_WEBHOOK_SECRET');

if (!$webhookSecret) {
    error_log('Stripe webhook secret missing.');
    http_response_code(500);
    exit('Webhook configuration error.');
}

try {
    $event = \Stripe\Webhook::constructEvent(
        $payload,
        $signature,
        $webhookSecret
    );
} catch (\UnexpectedValueException $e) {
    http_response_code(400);
    exit('Invalid payload.');
} catch (\Stripe\Exception\SignatureVerificationException $e) {
    http_response_code(400);
    exit('Invalid signature.');
}

// Only process successful Checkout payments.
if (
    $event->type !== 'checkout.session.completed' &&
    $event->type !== 'checkout.session.async_payment_succeeded'
) {
    http_response_code(200);
    exit('Event ignored.');
}

$session = $event->data->object;

if ($session->payment_status !== 'paid') {
    http_response_code(200);
    exit('Payment not completed.');
}

try {
    mysqli_begin_transaction($conn);

    // Lock transaction to prevent duplicate processing.
    $stmt = $conn->prepare(
        "SELECT id, member_id, subscription_id,
                plan_type, amount, status, subscription_request_id
         FROM stripe_payments
         WHERE stripe_session_id = ?
         FOR UPDATE"
    );

    $stmt->bind_param('s', $session->id);
    $stmt->execute();
    $payment = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$payment) {
        throw new Exception('Stripe payment not found.');
    }

    if ($payment['status'] === 'Paid') {
        mysqli_commit($conn);
        http_response_code(200);
        exit('Payment already processed.');
    }

    if ($payment['status'] !== 'Pending') {
        throw new Exception('Invalid payment status.');
    }

    // Verify amount and currency.
    $expectedAmount = (int) round(
        (float) $payment['amount'] * 100
    );

    if (
        (int) $session->amount_total !== $expectedAmount ||
        strtolower((string) $session->currency) !== 'myr'
    ) {
        throw new Exception(
            'Payment amount or currency mismatch.'
        );
    }

    $memberId = (int) $payment['member_id'];
    $planType = $payment['plan_type'];
    $amount = (float) $payment['amount'];


    /* ==========================================
       LOCK MEMBER BEFORE SUBSCRIPTION PROCESSING
    ========================================== */

    $lockMemberStmt = $conn->prepare(
        "SELECT id
     FROM members
     WHERE id = ?
     FOR UPDATE"
    );

    $lockMemberStmt->bind_param('i', $memberId);
    $lockMemberStmt->execute();

    $lockedMember = $lockMemberStmt
        ->get_result()
        ->fetch_assoc();

    $lockMemberStmt->close();

    if (!$lockedMember) {
        throw new Exception('Member not found.');
    }


    $subscriptionId = $payment['subscription_id'] !== null
        ? (int) $payment['subscription_id']
        : null;

    $today = new DateTimeImmutable('today');
    $todayDate = $today->format('Y-m-d');

    // ==========================================
    // FIRST SUBSCRIPTION
    // ==========================================
    $changeId = $payment['subscription_request_id'] !== null
        ? (int)$payment['subscription_request_id'] : null;
    $changeStatus = null;
    if ($changeId !== null) {
        $stmt = $conn->prepare("SELECT * FROM subscription_requests WHERE id=? AND member_id=? FOR UPDATE");
        $stmt->bind_param('ii', $changeId, $memberId);
        $stmt->execute();
        $request = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$request || $request['status'] !== 'Payment Pending' ||
            $request['payment_id'] !== null || $request['new_subscription_id'] !== null ||
            $request['requested_plan'] !== $planType ||
            empty($request['plan_id']) ||
            (int)($session->metadata->plan_id ?? 0) !== (int)$request['plan_id'] ||
            (int)round((float)$request['amount']*100) !== $expectedAmount ||
            (string)($session->metadata->subscription_request_id ?? '') !== (string)$changeId ||
            (string)($session->metadata->member_id ?? '') !== (string)$memberId ||
            (string)($session->metadata->subscription_id ?? '') !== (string)$subscriptionId ||
            (string)($session->metadata->payment_type ?? '') !== 'change_plan' ||
            (string)($session->metadata->plan_type ?? '') !== $planType ||
            !$subscriptionId) {
            throw new RuntimeException('Paid change checkout requires manual review: request mismatch.');
        }
        $stmt = $conn->prepare("SELECT id FROM payment_requests WHERE member_id=? AND status='Pending' LIMIT 1 FOR UPDATE");
        $stmt->bind_param('i',$memberId); $stmt->execute();
        $manual = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($manual) throw new RuntimeException('Paid change checkout conflicts with manual payment.');
        $stmt = $conn->prepare("SELECT id,plan_type,start_date,end_date FROM subscriptions WHERE member_id=? ORDER BY end_date DESC,id DESC FOR UPDATE");
        $stmt->bind_param('i',$memberId); $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        $old = $rows[0] ?? null;
        if (!$old || (int)$old['id'] !== $subscriptionId || $old['plan_type'] !== $request['current_plan'] ||
            empty($old['start_date']) || empty($old['end_date']) || $old['start_date'] > $todayDate) {
            throw new RuntimeException('Paid change checkout conflicts with existing subscription.');
        }
        $planId = (int)$request['plan_id'];
        $planDetails = getWebhookPlan($conn, $planId);
        if ($planDetails['plan_name'] !== $planType ||
            (int)($session->metadata->plan_id ?? 0) !== $planId ||
            (int)($session->metadata->duration_months ?? 0) !== (int)$planDetails['duration_months']) {
            throw new RuntimeException('Plan details do not match the paid checkout.');
        }

        $start = $old['end_date'] >= $todayDate
            ? (new DateTimeImmutable($old['end_date']))->modify('+1 day') : $today;
        $startDate = $start->format('Y-m-d');
        $endDate = calculateMembershipEndDate($start, (int)$planDetails['duration_months']);
        $newStatus = $start > $today ? 'Scheduled' : 'Active';
        $changeStatus = $newStatus === 'Scheduled' ? 'Scheduled' : 'Completed';
        $stmt = $conn->prepare("INSERT INTO subscriptions (member_id,plan_id,plan_type,amount,start_date,end_date,status) VALUES (?,?,?,?,?,?,?)");
        $stmt->bind_param('iisdsss',$memberId,$planId,$planType,$amount,$startDate,$endDate,$newStatus);
        $stmt->execute(); $subscriptionId = $conn->insert_id; $stmt->close();
    } elseif ($subscriptionId === null) {

        $planId = (int)($session->metadata->plan_id ?? 0);
        $planDetails = getWebhookPlan($conn, $planId);
        if ($planDetails['plan_name'] !== $planType ||
            (int)($session->metadata->duration_months ?? 0) !== (int)$planDetails['duration_months']) {
            throw new RuntimeException('Plan details do not match the paid checkout.');
        }

        // Prevent an older checkout from creating a
        // second subscription after another payment.
        $stmt = $conn->prepare(
            "SELECT id
             FROM subscriptions
             WHERE member_id = ?
             ORDER BY id DESC
             LIMIT 1
             FOR UPDATE"
        );

        $stmt->bind_param('i', $memberId);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();


        if ($existing) {

            // Stripe payment is successful, but another
            // subscription already exists for this member.
            // Do not create a duplicate subscription.

            error_log(
                '[STRIPE MANUAL REVIEW] ' .
                'Paid checkout conflicts with existing subscription. ' .
                'Session ID: ' . $session->id .
                ' | Member ID: ' . $memberId .
                ' | Existing Subscription ID: ' . $existing['id']
            );

            throw new RuntimeException(
                'Paid Stripe checkout requires manual review. ' .
                'An existing subscription was found.'
            );
        }


        $endDate = calculateMembershipEndDate(
            $today,
            (int)$planDetails['duration_months']
        );

        $stmt = $conn->prepare(
            "INSERT INTO subscriptions
             (member_id, plan_id, plan_type, amount,
              start_date, end_date, status)
             VALUES (?, ?, ?, ?, ?, ?, 'Active')"
        );

        $stmt->bind_param(
            'iisdss',
            $memberId,
            $planId,
            $planType,
            $amount,
            $todayDate,
            $endDate
        );

        $stmt->execute();
        $subscriptionId = $conn->insert_id;
        $stmt->close();

    } else {

        // ==========================================
        // RENEW EXISTING SUBSCRIPTION
        // ==========================================
        $stmt = $conn->prepare(
            "SELECT id, plan_id, plan_type, start_date, end_date
             FROM subscriptions
             WHERE id = ? AND member_id = ?
             FOR UPDATE"
        );

        $stmt->bind_param(
            'ii',
            $subscriptionId,
            $memberId
        );

        $stmt->execute();
        $subscription = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$subscription) {
            throw new Exception(
                'Subscription not found for renewal.'
            );
        }

        if ($subscription['plan_type'] !== $planType || empty($subscription['start_date']) || $subscription['start_date'] > $todayDate) {
            throw new Exception(
                'Subscription plan mismatch.'
            );
        }

        $planId = (int)($subscription['plan_id'] ?? 0);
        if ($planId < 1 || (int)($session->metadata->plan_id ?? 0) !== $planId) {
            throw new RuntimeException('Renewal plan ID does not match the current subscription.');
        }
        $planDetails = getWebhookPlan($conn, $planId);
        if ($planDetails['plan_name'] !== $planType ||
            (int)($session->metadata->duration_months ?? 0) !== (int)$planDetails['duration_months']) {
            throw new RuntimeException('Renewal plan details could not be verified.');
        }

        $currentEnd = !empty($subscription['end_date'])
            ? new DateTimeImmutable($subscription['end_date'])
            : null;

        $isActive = $currentEnd && $currentEnd >= $today;

        $baseDate = $isActive ? $currentEnd : $today;

        $newEndDate = calculateMembershipEndDate(
            $baseDate,
            (int)$planDetails['duration_months']
        );

        $newStartDate = $isActive &&
            !empty($subscription['start_date'])
            ? $subscription['start_date']
            : $todayDate;

        $stmt = $conn->prepare(
            "UPDATE subscriptions
             SET plan_id = ?,
                 start_date = ?,
                 end_date = ?,
                 status = 'Active'
             WHERE id = ? AND member_id = ?"
        );

        $stmt->bind_param(
            'issii',
            $planId,
            $newStartDate,
            $newEndDate,
            $subscriptionId,
            $memberId
        );

        $stmt->execute();
        $stmt->close();
    }

    // ==========================================
    // SAVE PAYMENT HISTORY
    // ==========================================
    $paymentMethod = 'Stripe';


    $stmt = $conn->prepare(
        "INSERT INTO payments
     (member_id, plan_type, subscription_id,
      amount, payment_date, payment_method, payment_type)
     VALUES (?, ?, ?, ?, ?, ?, 'Member')"
    );


    $stmt->bind_param(
        'isidss',
        $memberId,
        $planType,
        $subscriptionId,
        $amount,
        $todayDate,
        $paymentMethod
    );

    $stmt->execute();
    $paymentId = $conn->insert_id;
    $stmt->close();

    // ==========================================
    // UPDATE STRIPE PAYMENT RECORD
    // ==========================================
    if ($changeId !== null) {
        $stmt = $conn->prepare("UPDATE subscription_requests SET status=?,new_subscription_id=?,payment_id=? WHERE id=? AND member_id=? AND status='Payment Pending' AND payment_id IS NULL AND new_subscription_id IS NULL");
        $stmt->bind_param('siiii',$changeStatus,$subscriptionId,$paymentId,$changeId,$memberId);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) throw new RuntimeException('Change request update failed.');
        $stmt->close();
    }

    $paymentIntent = is_string($session->payment_intent)
        ? $session->payment_intent
        : ($session->payment_intent->id ?? null);

    $stripePaymentId = (int) $payment['id'];

    $stmt = $conn->prepare(
        "UPDATE stripe_payments
         SET subscription_id = ?,
             status = 'Paid',
             payment_id = ?,
             stripe_payment_intent_id = ?,
             paid_at = NOW()
         WHERE id = ?"
    );

    $stmt->bind_param(
        'iisi',
        $subscriptionId,
        $paymentId,
        $paymentIntent,
        $stripePaymentId
    );

    $stmt->execute();
    $stmt->close();

    mysqli_commit($conn);

    error_log(
        'Stripe payment successfully processed: ' .
        $session->id
    );

    http_response_code(200);
    exit('Payment processed successfully.');

} catch (Throwable $e) {

    mysqli_rollback($conn);

    error_log(
        'Stripe webhook processing error: ' .
        $e->getMessage()
    );

    http_response_code(500);
    exit('Payment processing failed.');
}
