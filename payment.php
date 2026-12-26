<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit();
}
if (!in_array(strtolower($_SESSION['role'] ?? ''), ['admin', 'owner'], true)) {
    http_response_code(403);
    exit('Access denied. Admin or Owner only.');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
include("connection.php");
require_once __DIR__ . '/components/admin_pagination.php';

// Use Malaysia local date for new payments.
date_default_timezone_set('Asia/Kuala_Lumpur');
require_once __DIR__ . '/subscription_status.php';
require_once __DIR__ . '/subscription_activation.php';
require_once __DIR__ . '/stripe_payment_reviews.php';
refreshSubscriptionStatuses($conn);
$todaySql = date('Y-m-d');

function paymentRows(mysqli $conn, string $sql, string $types, ...$params): array {
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/* =========================================
   CALCULATE MEMBERSHIP END DATE
========================================= */

function calculateManualMembershipEndDate(
    DateTimeImmutable $baseDate,
    int $months
): string {
    if ($months < 1) {
        throw new RuntimeException('Invalid membership duration.');
    }

    // Preserve the original day where possible.
    // Example: 31 January + 1 month = 28 February.
    $originalDay = (int) $baseDate->format('j');

    $targetMonth = $baseDate
        ->modify('first day of this month')
        ->modify("+{$months} months");

    $targetDay = min(
        $originalDay,
        (int) $targetMonth->format('t')
    );

    return $targetMonth->setDate(
        (int) $targetMonth->format('Y'),
        (int) $targetMonth->format('m'),
        $targetDay
    )->format('Y-m-d');
}

/**
 * Resolve a plan by its stable ID when available, otherwise by its name
 * for legacy payment requests. Inactive plans remain resolvable for
 * requests submitted before the plan was deactivated.
 */
function getManualPlan(mysqli $conn, ?int $planId, string $planName): array {
    if ($planId !== null && $planId > 0) {
        $rows = paymentRows(
            $conn,
            'SELECT id, plan_name, duration_months FROM subscription_plans WHERE id=? LIMIT 1',
            'i',
            $planId
        );
    } else {
        $rows = paymentRows(
            $conn,
            'SELECT id, plan_name, duration_months FROM subscription_plans WHERE plan_name=? LIMIT 1',
            's',
            $planName
        );
    }

    if (!$rows) {
        throw new RuntimeException('Membership plan was not found. Manual review is required.');
    }

    $plan = $rows[0];
    if ($plan['plan_name'] !== $planName || (int)$plan['duration_months'] < 1) {
        throw new RuntimeException('Membership plan details do not match. Manual review is required.');
    }

    return [
        'id' => (int)$plan['id'],
        'name' => $plan['plan_name'],
        'duration_months' => (int)$plan['duration_months']
    ];
}

$payment_error = '';
$approval_error = '';
if (empty($_SESSION['payment_csrf'])) {
    $_SESSION['payment_csrf'] = bin2hex(random_bytes(32));
}

/* =========================================================
   MEMBER PAYMENT REQUESTS: APPROVE / REJECT
   Keep unverified payments out of the payments table.
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['review_payment_request'])) {
    if (!hash_equals($_SESSION['payment_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Invalid security token. Refresh the page and try again.');
    }

    $request_id = filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT);
    $decision = (string) ($_POST['decision'] ?? '');

    if (!$request_id || !in_array($decision, ['Approved', 'Rejected'], true)) {
        $approval_error = 'Invalid payment request or action.';
    } else {
        try {
            mysqli_begin_transaction($conn);

            // Acquire member lock before request/subscription locks.
            $lookup = paymentRows($conn, "SELECT member_id FROM payment_requests WHERE id=?", 'i', $request_id);
            if (!$lookup) throw new RuntimeException('Payment request not found.');
            $lockedId = (int)$lookup[0]['member_id'];
            if (!paymentRows($conn, "SELECT id FROM members WHERE id=? FOR UPDATE", 'i', $lockedId))
                throw new RuntimeException('Member not found.');
            // Row lock makes repeated approvals of the same request safe.

            $stmt = mysqli_prepare($conn, "
    SELECT
        pr.*,
        s.member_id AS subscription_member_id,
        s.status AS subscription_status
    FROM payment_requests pr
    LEFT JOIN subscriptions s
        ON s.id = pr.subscription_id
    WHERE pr.id = ?
      AND pr.status = 'Pending'
    FOR UPDATE
");

            mysqli_stmt_bind_param($stmt, 'i', $request_id);
            mysqli_stmt_execute($stmt);
            $request = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);

            if (!$request) {
                throw new RuntimeException('Request not found, already reviewed, or subscription unavailable.');
            }

            if ((int)$request['member_id'] !== $lockedId) throw new RuntimeException('Request ownership changed.');
            if ($decision === 'Approved') {
                if (paymentRows($conn, "SELECT id FROM stripe_payments WHERE member_id=? AND status='Pending' LIMIT 1 FOR UPDATE", 'i', $lockedId))
                    throw new RuntimeException('Unresolved Stripe payment. Reconcile before approval.');
                if (paymentRows($conn, "SELECT id FROM payment_requests WHERE member_id=? AND id<>? AND status='Pending' LIMIT 1 FOR UPDATE", 'ii', $lockedId, $request_id))
                    throw new RuntimeException('Multiple pending receipts. Review before approval.');
            }
            $change_id = (int) ($request['subscription_request_id'] ?? 0);
            $change = null;
            if ($change_id > 0) {
                $stmt = mysqli_prepare($conn, "SELECT * FROM subscription_requests WHERE id=? FOR UPDATE");
                mysqli_stmt_bind_param($stmt, 'i', $change_id);
                mysqli_stmt_execute($stmt);
                $change = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                mysqli_stmt_close($stmt);
                if (
                    !$change || (int) $change['member_id'] !== (int) $request['member_id'] ||
                    $change['status'] !== 'Payment Pending' || !empty($change['payment_id']) ||
                    !empty($change['new_subscription_id']) || $change['requested_plan'] !== $request['plan_type'] ||
                    abs((float) $change['amount'] - (float) $request['amount']) > 0.001 ||
                    empty($request['subscription_id'])
                ) {
                    throw new RuntimeException('Invalid or already processed plan change.');
                }
                if ($decision === 'Approved') {
                    $change_plan = getManualPlan(
                        $conn,
                        isset($change['plan_id']) ? (int)$change['plan_id'] : null,
                        (string)$change['requested_plan']
                    );
                }
            }

            /* =========================================
               VALIDATE SUBSCRIPTION OWNERSHIP
            ========================================= */

            if ($request['subscription_id'] !== null) {

                // EXISTING MEMBER: subscription must belong to member
                if (
                    $request['subscription_member_id'] === null ||
                    (int) $request['member_id'] !==
                    (int) $request['subscription_member_id']
                ) {
                    throw new RuntimeException(
                        'Member and subscription do not match.'
                    );
                }

            } else {

                // FIRST SUBSCRIPTION: member must not already
                // have an existing subscription.
                $member_id = (int) $request['member_id'];


                // Lock member row to prevent simultaneous
                // first-subscription approvals.
                $lock_member_stmt = mysqli_prepare($conn, "
        SELECT id
        FROM members
        WHERE id = ?
        FOR UPDATE
    ");

                mysqli_stmt_bind_param(
                    $lock_member_stmt,
                    'i',
                    $member_id
                );

                mysqli_stmt_execute($lock_member_stmt);

                $locked_member = mysqli_fetch_assoc(
                    mysqli_stmt_get_result($lock_member_stmt)
                );

                mysqli_stmt_close($lock_member_stmt);

                if (!$locked_member) {
                    throw new RuntimeException(
                        'Member not found.'
                    );
                }

                $check_stmt = mysqli_prepare($conn, "
        SELECT id
        FROM subscriptions
        WHERE member_id = ? AND status <> 'Cancelled'
        LIMIT 1
        FOR UPDATE
    ");

                mysqli_stmt_bind_param($check_stmt, 'i', $member_id);
                mysqli_stmt_execute($check_stmt);

                $existing_subscription = mysqli_fetch_assoc(
                    mysqli_stmt_get_result($check_stmt)
                );

                mysqli_stmt_close($check_stmt);

                if ($existing_subscription) {
                    throw new RuntimeException(
                        'Member already has a subscription. Manual review required.'
                    );
                }
            }

            if (!in_array($request['payment_method'], ['DuitNow QR', 'Bank Transfer'], true)) {
                throw new RuntimeException('Only manual DuitNow QR and Bank Transfer requests can be reviewed here.');
            }
            if ((float) $request['amount'] <= 0 || empty($request['proof_path'])) {
                throw new RuntimeException('Request amount or receipt is invalid.');
            }

            if ($decision === 'Approved') {
                if (!$change && paymentRows($conn, "SELECT id FROM subscription_requests WHERE member_id=? AND status IN ('Pending','Awaiting Payment','Payment Pending','Scheduled') LIMIT 1 FOR UPDATE", 'i', $lockedId))
                    throw new RuntimeException('Outstanding plan change. Manual review required.');
                // An approved request for this same subscription already recorded a payment.

                // Subscription ID for this payment request.
                // NULL means this is a first subscription.
                $sub_id = $request['subscription_id'] !== null
                    ? (int) $request['subscription_id']
                    : null;


                // Approve only after independently confirming the money arrived.
                $member_id = (int) $request['member_id'];
                $plan_type = (string) $request['plan_type'];
                $amount = (float) $request['amount'];
                $payment_method = (string) $request['payment_method'];
                $payment_date = date('Y-m-d');

                /* =========================================
                   FIRST SUBSCRIPTION CREATION
                ========================================= */

                if ($change) {
                    // Lock the member and all subscriptions before scheduling a paid plan.
                    $stmt = mysqli_prepare($conn, "SELECT id FROM members WHERE id=? FOR UPDATE");
                    mysqli_stmt_bind_param($stmt, 'i', $member_id);
                    mysqli_stmt_execute($stmt);
                    $member = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                    mysqli_stmt_close($stmt);
                    if (!$member)
                        throw new RuntimeException('Member not found.');
                    $stmt = mysqli_prepare($conn, "SELECT * FROM subscriptions WHERE member_id=? ORDER BY end_date DESC, id DESC FOR UPDATE");
                    mysqli_stmt_bind_param($stmt, 'i', $member_id);
                    mysqli_stmt_execute($stmt);
                    $rows = mysqli_stmt_get_result($stmt);
                    $original = null;
                    while ($row = mysqli_fetch_assoc($rows)) {
                        if ((int) $row['id'] === $sub_id)
                            $original = $row;
                        elseif ($row['end_date'] >= $payment_date)
                            throw new RuntimeException('Another current or future subscription exists. Manual review required.');
                    }
                    mysqli_stmt_close($stmt);
                    if (!$original || $original['plan_type'] !== $change['current_plan'] || empty($original['start_date']) || empty($original['end_date']) || $original['end_date'] < $original['start_date'] || !in_array($original['status'], ['Active','Expired'], true) || $original['start_date'] > $payment_date) {
                        throw new RuntimeException('Original subscription no longer matches the approved change.');
                    }
                    $today = new DateTimeImmutable($payment_date);
                    $next = (new DateTimeImmutable($original['end_date']))->modify('+1 day');
                    $start = $next > $today ? $next : $today;
                    $start_date = $start->format('Y-m-d');
                    $end_date = calculateManualMembershipEndDate($start, $change_plan['duration_months']);
                    $new_status = $start > $today ? 'Scheduled' : 'Active';
                    $new_plan_id = $change_plan['id'];
                    $stmt = mysqli_prepare($conn, "INSERT INTO subscriptions (member_id,plan_id,plan_type,amount,start_date,end_date,status) VALUES (?,?,?,?,?,?,?)");
                    mysqli_stmt_bind_param($stmt, 'iisdsss', $member_id, $new_plan_id, $plan_type, $amount, $start_date, $end_date, $new_status);
                    mysqli_stmt_execute($stmt);
                    $sub_id = mysqli_insert_id($conn);
                    mysqli_stmt_close($stmt);
                    $stmt = mysqli_prepare($conn, "UPDATE payment_requests SET subscription_id=? WHERE id=?");
                    mysqli_stmt_bind_param($stmt, 'ii', $sub_id, $request_id);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);
                } else if ($request['subscription_id'] === null) {

                    // Verify membership category and expected price.
                    $member_stmt = mysqli_prepare($conn, "
        SELECT membership_category
        FROM members
        WHERE id = ?
        FOR UPDATE
    ");

                    mysqli_stmt_bind_param($member_stmt, 'i', $member_id);
                    mysqli_stmt_execute($member_stmt);

                    $member_data = mysqli_fetch_assoc(
                        mysqli_stmt_get_result($member_stmt)
                    );

                    mysqli_stmt_close($member_stmt);

                    if (!$member_data) {
                        throw new RuntimeException('Member not found.');
                    }

                    // The payment request stores the amount submitted by the member.
                    // Resolve the plan duration from the database; do not re-price an
                    // already-submitted receipt if an admin later edits the plan price.
                    $selected_plan = getManualPlan($conn, null, $plan_type);
                    if ($amount <= 0) {
                        throw new RuntimeException('Invalid payment amount.');
                    }

                    // Create subscription only after admin approval.
                    $start_date = $payment_date;
                    $end_date = calculateManualMembershipEndDate(
                        new DateTimeImmutable($start_date),
                        $selected_plan['duration_months']
                    );
                    $new_plan_id = $selected_plan['id'];

                    $insert_stmt = mysqli_prepare($conn, "
        INSERT INTO subscriptions
            (member_id, plan_id, plan_type, amount,
             start_date, end_date, status)
        VALUES (?, ?, ?, ?, ?, ?, 'Active')
    ");

                    mysqli_stmt_bind_param(
                        $insert_stmt,
                        'iisdss',
                        $member_id,
                        $new_plan_id,
                        $plan_type,
                        $amount,
                        $start_date,
                        $end_date
                    );

                    mysqli_stmt_execute($insert_stmt);

                    $sub_id = mysqli_insert_id($conn);

                    mysqli_stmt_close($insert_stmt);

                    // Link the approved payment request to its subscription.
                    $link_stmt = mysqli_prepare($conn, "
        UPDATE payment_requests
        SET subscription_id = ?
        WHERE id = ?
    ");

                    mysqli_stmt_bind_param(
                        $link_stmt,
                        'ii',
                        $sub_id,
                        $request_id
                    );

                    mysqli_stmt_execute($link_stmt);
                    mysqli_stmt_close($link_stmt);
                } else if (($request['subscription_status'] ?? null) === SUBSCRIPTION_PENDING_PAYMENT) {

                    /* =========================================
                       ACTIVATE ADMIN-CREATED PENDING SUBSCRIPTION
                       Dates are set now; never treated as a renewal.
                    ========================================= */
                    $pending_rows = paymentRows($conn, "SELECT plan_type FROM subscriptions WHERE id=? AND member_id=? FOR UPDATE", 'ii', $sub_id, $member_id);
                    if (!$pending_rows || $pending_rows[0]['plan_type'] !== $plan_type) {
                        throw new RuntimeException('Receipt plan does not match the pending subscription.');
                    }
                    activatePendingSubscription($conn, $sub_id, $member_id, $amount, $payment_date);
                } else {

                    /* =========================================
                       EXISTING MEMBER SUBSCRIPTION RENEWAL
                    ========================================= */

                    $renew_stmt = mysqli_prepare($conn, "
        SELECT
            s.id,
            s.member_id,
            s.plan_id,
            s.end_date, s.start_date, s.plan_type, s.status,
            m.membership_category
        FROM subscriptions s
        JOIN members m ON m.id = s.member_id
        WHERE s.id = ?
          AND s.member_id = ?
        FOR UPDATE
    ");

                    mysqli_stmt_bind_param(
                        $renew_stmt,
                        'ii',
                        $sub_id,
                        $member_id
                    );

                    mysqli_stmt_execute($renew_stmt);

                    $renewal = mysqli_fetch_assoc(
                        mysqli_stmt_get_result($renew_stmt)
                    );

                    mysqli_stmt_close($renew_stmt);

                    if (!$renewal) {
                        throw new RuntimeException(
                            'Subscription not found for renewal.'
                        );
                    }

                    $stmt = mysqli_prepare($conn, "SELECT id FROM subscription_requests WHERE member_id=? AND status IN ('Awaiting Payment','Payment Pending','Scheduled') LIMIT 1 FOR UPDATE");
                    mysqli_stmt_bind_param($stmt, 'i', $member_id);
                    mysqli_stmt_execute($stmt);
                    $conflict = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                    mysqli_stmt_close($stmt);
                    if ($conflict)
                        throw new RuntimeException('An outstanding plan change requires manual review before renewal.');
                    if ($renewal['plan_type'] !== $plan_type || !in_array($renewal['status'], ['Active','Expired'], true) || empty($renewal['start_date']) || empty($renewal['end_date']) || $renewal['start_date'] > $payment_date || $renewal['end_date'] < $renewal['start_date'])
                        throw new RuntimeException('Invalid renewal subscription or plan mismatch.');
                    if (paymentRows($conn, "SELECT id FROM subscriptions WHERE member_id=? AND id<>? AND (start_date>? OR end_date>=?) LIMIT 1 FOR UPDATE", 'iiss', $member_id, $sub_id, $payment_date, $payment_date))
                        throw new RuntimeException('Another current or future subscription exists.');
                    // Preserve the amount submitted with this payment request,
                    // while obtaining the renewal duration from the linked plan.
                    $renewal_plan = getManualPlan(
                        $conn,
                        isset($renewal['plan_id']) ? (int)$renewal['plan_id'] : null,
                        $plan_type
                    );
                    if ($amount <= 0) {
                        throw new RuntimeException('Invalid renewal amount.');
                    }

                    // Extend from current end date if membership is still valid.
                    $today = new DateTimeImmutable($payment_date);

                    $current_end = !empty($renewal['end_date'])
                        ? new DateTimeImmutable($renewal['end_date'])
                        : $today;

                    $base_date = $current_end > $today
                        ? $current_end
                        : $today;

                    $new_end_date = calculateManualMembershipEndDate(
                        $base_date,
                        $renewal_plan['duration_months']
                    );

                    $renew_start = $current_end < $today ? $payment_date : $renewal['start_date'];
                    // Update subscription after approval.
                    $update_stmt = mysqli_prepare($conn, "
        UPDATE subscriptions
        SET
            plan_type = ?,
            amount = ?,
            end_date = ?,
            start_date = ?,
            status = 'Active'
        WHERE id = ?
          AND member_id = ?
    ");

                    mysqli_stmt_bind_param(
                        $update_stmt,
                        'sdssii',
                        $plan_type,
                        $amount,
                        $new_end_date,
                        $renew_start,
                        $sub_id,
                        $member_id
                    );

                    mysqli_stmt_execute($update_stmt);
                    mysqli_stmt_close($update_stmt);
                }


                $stmt = mysqli_prepare($conn, "INSERT INTO payments
                    (member_id, subscription_id, plan_type, amount, payment_date, payment_method, payment_type)
                    VALUES (?, ?, ?, ?, ?, ?, 'Member')");
                mysqli_stmt_bind_param($stmt, 'iisdss', $member_id, $sub_id, $plan_type, $amount, $payment_date, $payment_method);
                mysqli_stmt_execute($stmt);
                $payment_id = mysqli_insert_id($conn);
                mysqli_stmt_close($stmt);
                if ($change) {
                    $change_status = $new_status === 'Scheduled' ? 'Scheduled' : 'Completed';
                    $stmt = mysqli_prepare($conn, "UPDATE subscription_requests SET status=?,new_subscription_id=?,payment_id=? WHERE id=? AND status='Payment Pending'");
                    mysqli_stmt_bind_param($stmt, 'siii', $change_status, $sub_id, $payment_id, $change_id);
                    mysqli_stmt_execute($stmt);
                    if (mysqli_stmt_affected_rows($stmt) !== 1)
                        throw new RuntimeException('Plan change was already processed.');
                    mysqli_stmt_close($stmt);
                }
            } elseif ($change) {
                $stmt = mysqli_prepare($conn, "UPDATE subscription_requests SET status='Awaiting Payment' WHERE id=? AND status='Payment Pending'");
                mysqli_stmt_bind_param($stmt, 'i', $change_id);
                mysqli_stmt_execute($stmt);
                if (mysqli_stmt_affected_rows($stmt) !== 1)
                    throw new RuntimeException('Plan change status has changed.');
                mysqli_stmt_close($stmt);
            }

            $reviewer_id = (int) $_SESSION['user_id'];
            $stmt = mysqli_prepare($conn, "UPDATE payment_requests
                SET status = ?, reviewed_at = NOW(), reviewed_by = ?
                WHERE id = ? AND status = 'Pending'");
            mysqli_stmt_bind_param($stmt, 'sii', $decision, $reviewer_id, $request_id);
            mysqli_stmt_execute($stmt);
            if (mysqli_stmt_affected_rows($stmt) !== 1) throw new RuntimeException('Request already reviewed.');
            mysqli_stmt_close($stmt);

            mysqli_commit($conn);
            $_SESSION['payment_flash'] = 'Payment request ' . strtolower($decision) . ' successfully.';
            header('Location: payment.php?reviewed=' . urlencode(strtolower($decision)) . '#payment-requests');
            exit();
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            error_log('Payment review: ' . $e->getMessage());
            $approval_error = get_class($e) === RuntimeException::class ? $e->getMessage() : 'Unable to review payment. Please retry or reconcile.';
        }
    }
}


/* =========================================================
   STRIPE PAYMENTS NEEDING REVIEW (refused by stripe_webhook.php)
   Refunded / Dismiss: close the review and release the unpaid record.
   Allow Retry: the next resend of the event from Stripe is processed.
========================================================= */
$review_error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['stripe_review_action'])) {
    if (!hash_equals($_SESSION['payment_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $review_id = filter_var($_POST['review_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $review_action = (string) ($_POST['stripe_review_action'] ?? '');
    $resolution = (string) ($_POST['resolution'] ?? '');
    $note = trim((string) ($_POST['resolution_note'] ?? ''));
    $inTransaction = false;
    try {
        if (!$review_id || !in_array($review_action, ['resolve', 'retry'], true)) {
            throw new RuntimeException('Invalid review action.');
        }
        if ($review_action === 'resolve' && !in_array($resolution, ['Refunded', 'Dismissed'], true)) {
            throw new RuntimeException('Choose Refunded or Dismissed.');
        }
        if ($review_action === 'resolve' && ($note === '' || mb_strlen($note) > 500)) {
            throw new RuntimeException('Please enter a note (maximum 500 characters), e.g. the refund reference.');
        }
        $conn->begin_transaction();
        $inTransaction = true;
        // Lock order: review row, then stripe_payments row (same as the webhook).
        $rows = paymentRows($conn, "SELECT * FROM stripe_payment_reviews WHERE id=? FOR UPDATE", 'i', $review_id);
        $review = $rows[0] ?? null;
        if (!$review || $review['status'] === 'Resolved') {
            throw new RuntimeException('This review was already resolved.');
        }
        $reviewer_id = (int) $_SESSION['user_id'];
        if ($review_action === 'retry') {
            if ($review['status'] !== 'Open') throw new RuntimeException('Retry is already allowed for this payment.');
            $stmt = $conn->prepare("UPDATE stripe_payment_reviews SET status='Retry', resolved_by=? WHERE id=? AND status='Open'");
            $stmt->bind_param('ii', $reviewer_id, $review_id);
            $stmt->execute();
            $stmt->close();
            $_SESSION['payment_flash'] = 'Retry allowed. Resend this event from the Stripe Dashboard to process the payment again.';
        } else {
            if (!empty($review['stripe_payment_id'])) {
                $payment_rows = paymentRows($conn, "SELECT id, member_id, status, subscription_request_id FROM stripe_payments WHERE id=? FOR UPDATE", 'i', (int) $review['stripe_payment_id']);
                if ($payment_rows && $payment_rows[0]['status'] === 'Paid') {
                    throw new RuntimeException('This payment has already been processed. Refresh the page.');
                }
                if ($payment_rows && $payment_rows[0]['status'] === 'Pending') {
                    markStripePaymentFailed($conn, $payment_rows[0]);
                }
            }
            $stmt = $conn->prepare("UPDATE stripe_payment_reviews SET status='Resolved', resolution=?, resolution_note=?, resolved_by=?, resolved_at=NOW() WHERE id=? AND status IN ('Open','Retry')");
            $stmt->bind_param('ssii', $resolution, $note, $reviewer_id, $review_id);
            $stmt->execute();
            if ($stmt->affected_rows !== 1) throw new RuntimeException('This review was already resolved.');
            $stmt->close();
            $_SESSION['payment_flash'] = 'Stripe payment review marked as ' . strtolower($resolution) . '.';
        }
        $conn->commit();
        $inTransaction = false;
        header('Location: payment.php#stripe-reviews');
        exit();
    } catch (Throwable $e) {
        if ($inTransaction) $conn->rollback();
        error_log('Stripe review action: ' . $e->getMessage());
        $review_error = get_class($e) === RuntimeException::class ? $e->getMessage() : 'Unable to update the review. Please try again.';
    }
}

// ADD PAYMENT: verify the selected subscription belongs to the selected member.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add'])) {
    if (!hash_equals($_SESSION['payment_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $member_id = filter_var($_POST['member_id'] ?? null, FILTER_VALIDATE_INT);
    $subscription_id = filter_var($_POST['subscription_id'] ?? null, FILTER_VALIDATE_INT);
    $method = trim((string) ($_POST['payment_method'] ?? ''));
    $allowed_methods = ['Cash', 'Online Transfer', 'Debit/Credit Card', 'E-Wallet'];

    if (!$member_id || !$subscription_id || !in_array($method, $allowed_methods, true)) {
        $payment_error = 'Please select a valid member, subscription and payment method.';
    } else {
        try {
            $conn->begin_transaction();
            if (!paymentRows($conn, "SELECT id FROM members WHERE id=? FOR UPDATE", 'i', $member_id)) throw new RuntimeException('Member not found.');
            foreach (['payment_requests','stripe_payments'] as $table) {
                if (paymentRows($conn, "SELECT id FROM $table WHERE member_id=? AND status='Pending' LIMIT 1 FOR UPDATE", 'i', $member_id)) throw new RuntimeException('Pending online payment requires review.');
            }
            if (paymentRows($conn, "SELECT id FROM subscription_requests WHERE member_id=? AND status IN ('Pending','Awaiting Payment','Payment Pending','Scheduled') LIMIT 1 FOR UPDATE", 'i', $member_id)) throw new RuntimeException('Outstanding plan change.');
            $rows = paymentRows($conn, "SELECT s.* FROM subscriptions s WHERE s.id=? AND s.member_id=? AND s.status='Pending Payment' FOR UPDATE", 'ii', $subscription_id, $member_id);
            if (!$rows) throw new RuntimeException('Select an unpaid (Pending Payment) subscription belonging to this member. It may already have been paid or cancelled.');
            $plan_type = $rows[0]['plan_type'];
            $amount = (float)$rows[0]['amount'];
            if ($amount <= 0) throw new RuntimeException('Invalid subscription amount.');
            // Activates once only: sets start/end dates and status Active, or throws.
            activatePendingSubscription($conn, (int) $subscription_id, (int) $member_id, $amount, $todaySql);
            $stmt = $conn->prepare("INSERT INTO payments (member_id,subscription_id,plan_type,amount,payment_date,payment_method,payment_type) VALUES (?,?,?,?,?,?,'Member')");
            $stmt->bind_param('iisdss',$member_id,$subscription_id,$plan_type,$amount,$todaySql,$method);
            $stmt->execute();
            $stmt->close();
            $conn->commit();
            $_SESSION['payment_flash']='Payment recorded and subscription activated.';
            header('Location: payment.php?added=1'); exit();
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('Add payment: '.$e->getMessage());
            $payment_error = get_class($e) === RuntimeException::class ? $e->getMessage() : 'Unable to record payment.';
        }
    }
}

$payment_flash = $_SESSION['payment_flash'] ?? '';
unset($_SESSION['payment_flash']);

// Options are prepared on the server; never trust an amount posted from the browser.
// Only subscriptions the Add Payment handler above would accept: unpaid Pending
// Payment subscriptions of members with no online payment or plan change in progress.
// The handler still re-checks all of this under row locks.
$subscription_options = [];
$payment_member_options = [];
$option_query = mysqli_query($conn, "SELECT s.id, s.member_id, s.plan_type, s.amount,
    m.fullname, m.member_code, m.membership_category
    FROM subscriptions s
    JOIN members m ON m.id = s.member_id
    WHERE s.status = 'Pending Payment' AND s.start_date IS NULL AND s.end_date IS NULL AND s.amount > 0
      AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.subscription_id=s.id AND p.payment_type='Member')
      AND NOT EXISTS (SELECT 1 FROM payment_requests pr WHERE pr.member_id=s.member_id AND pr.status='Pending')
      AND NOT EXISTS (SELECT 1 FROM stripe_payments sp WHERE sp.member_id=s.member_id AND sp.status='Pending')
      AND NOT EXISTS (SELECT 1 FROM subscription_requests sr WHERE sr.member_id=s.member_id
                      AND sr.status IN ('Pending','Awaiting Payment','Payment Pending','Scheduled'))
    ORDER BY m.fullname, s.id DESC");
while ($option = mysqli_fetch_assoc($option_query)) {
    $category = $option['membership_category'] === 'Student' ? 'Student' : 'General';
    $option['calculated_amount'] = (float) $option['amount'];
    $option['category_label'] = $category;
    $subscription_options[] = $option;
    $memberKey = (int) $option['member_id'];
    if (!isset($payment_member_options[$memberKey])) {
        $payment_member_options[$memberKey] = ['code' => $option['member_code'], 'name' => $option['fullname'], 'plans' => []];
    }
    $payment_member_options[$memberKey]['plans'][] = $option['plan_type'];
}
// Unpaid subscriptions hidden because an online payment or plan change is still open.
$blocked_pending_count = (int) mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total
    FROM subscriptions s
    WHERE s.status = 'Pending Payment' AND s.start_date IS NULL AND s.end_date IS NULL"))['total'] - count($subscription_options);

// Pending first, followed by previously reviewed requests (10 per page).
$request_total = (int) mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total
    FROM payment_requests pr
    JOIN members m ON m.id = pr.member_id"))['total'];
$request_pagination = adminPagination($request_total, 'request_page');
$request_result = mysqli_query($conn, "SELECT pr.*, m.fullname, m.member_code
    FROM payment_requests pr
    JOIN members m ON m.id = pr.member_id
    ORDER BY CASE WHEN pr.status = 'Pending' THEN 0 ELSE 1 END, pr.id DESC
    LIMIT {$request_pagination['per_page']} OFFSET {$request_pagination['offset']}");
$pending_count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM payment_requests WHERE status = 'Pending'");
$pending_count = (int) mysqli_fetch_assoc($pending_count_result)['total'];

// Stripe payments refused by the webhook and still awaiting an admin decision.
$review_total = (int) mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total FROM stripe_payment_reviews WHERE status IN ('Open','Retry')"))['total'];
$review_pagination = adminPagination($review_total, 'review_page');
$review_result = mysqli_query($conn, "SELECT r.*, m.member_code, m.fullname
    FROM stripe_payment_reviews r
    LEFT JOIN members m ON m.id = r.member_id
    WHERE r.status IN ('Open','Retry')
    ORDER BY r.created_at DESC, r.id DESC
    LIMIT " . (int) $review_pagination['per_page'] . " OFFSET " . (int) $review_pagination['offset']);
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Uniques Plus Gym - Payments</title>

    <link rel="stylesheet" href="assets/css/admin.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;600;700&display=swap" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>

<body class="admin-payment-page">

    <?php require_once __DIR__ . '/components/admin_sidebar.php'; ?>

    <main class="main">
        <?php $pageTitle = 'Payment Management'; require_once __DIR__ . '/components/admin_header.php'; ?>

        <div class="card">
            <h3>Add Payment (Member Only)</h3>
            <?php if ($payment_error !== ''): ?>
                <p class="payment-notice" style="background:#ffe3e3;color:#9d1e1e;padding:12px;border-radius:8px;width:100%;font-weight:700;">
                    <?= htmlspecialchars($payment_error) ?>
                </p>
            <?php elseif ($payment_flash === 'Payment recorded and subscription activated.'): ?>
                <p class="payment-notice" style="background:#d4edda;color:#155724;padding:12px;border-radius:8px;width:100%;font-weight:700;">
                    Payment recorded and subscription activated.
                </p>
            <?php endif; ?>
            <form method="POST" id="paymentForm" data-payment-action="add">
                <input type="hidden" name="add" value="1">
                <input type="hidden" name="csrf"
                    value="<?= htmlspecialchars($_SESSION['payment_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                <select name="member_id" id="memberSelect" onchange="filterSubscriptions()" required>
                    <option value=""><?= $payment_member_options ? 'Select Member (unpaid subscription)' : 'No members with an unpaid subscription' ?></option>
                    <?php foreach ($payment_member_options as $option_member_id => $option_member): ?>
                        <option value="<?= (int) $option_member_id ?>">
                            <?= htmlspecialchars($option_member['code'] . ' - ' . $option_member['name'] . ' (' . implode(', ', $option_member['plans']) . ')', ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="subscription_id" id="subscriptionSelect" onchange="updateAmount()" required disabled>
                    <option value="">Select Subscription</option>
                    <?php foreach ($subscription_options as $option): ?>
                        <option value="<?= (int) $option['id'] ?>" data-member="<?= (int) $option['member_id'] ?>"
                            data-price="<?= number_format($option['calculated_amount'], 2, '.', '') ?>" hidden>
                            <?= htmlspecialchars($option['member_code'] . ' - ' . $option['fullname'] . ' (' . $option['plan_type'] . ', ' . $option['category_label'] . ')') ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <input type="number" id="amountInput" placeholder="Amount (RM)" step="0.01" readonly required>
                <input type="date" id="paymentDate" value="<?= date('Y-m-d') ?>" readonly required
                    style="background:#e9ecef;cursor:not-allowed;">

                <select name="payment_method" required>
                    <option value="">Payment Method</option>
                    <option value="Cash">Cash</option>
                    <option value="Online Transfer">Online Transfer</option>
                    <option value="Debit/Credit Card">Debit/Credit Card</option>
                    <option value="E-Wallet">E-Wallet</option>
                </select>

                <p class="request-help">Record only a payment that has been received for an unpaid (Pending Payment) subscription. Recording it activates the subscription and sets its start and end dates.<?php if ($blocked_pending_count > 0): ?>
                    <?= (int) $blocked_pending_count ?> unpaid subscription<?= $blocked_pending_count === 1 ? ' is' : 's are' ?> not listed because an online payment or plan change is still in progress for that member.<?php endif; ?></p>
                <button type="submit" class="btn-submit">Add Payment</button>
            </form>
        </div>

        <!-- PAYMENT REQUESTS: member-uploaded DuitNow QR / Bank Transfer receipts -->
        <div class="card" id="payment-requests">
            <div class="request-summary">
                <h3>Payment Requests</h3>
                <span class="pending-count">Pending: <?= $pending_count ?></span>
            </div>

            <?php if ($approval_error !== ''): ?>
                <div class="request-notice error"><?= htmlspecialchars($approval_error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php elseif (in_array($payment_flash, ['Payment request approved successfully.', 'Payment request rejected successfully.'], true)): ?>
                <div class="request-notice ok"><?= htmlspecialchars($payment_flash, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <div class="request-table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Member</th>
                            <th>Plan</th>
                            <th>Amount</th>
                            <th>Method</th>
                            <th>Submitted</th>
                            <th>Receipt</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (mysqli_num_rows($request_result) === 0): ?>
                            <tr>
                                <td colspan="8" style="text-align:center;color:#666;">No payment requests yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php while ($request = mysqli_fetch_assoc($request_result)): ?>
                                <?php $status_class = strtolower($request['status']); ?>
                                <tr>
                                    <td><?= htmlspecialchars($request['member_code'] . ' - ' . $request['fullname'], ENT_QUOTES, 'UTF-8') ?>
                                    </td>
                                    <td><?= htmlspecialchars($request['plan_type'], ENT_QUOTES, 'UTF-8') ?><?php if (!empty($request['subscription_request_id'])): ?><br><small>Change
                                                Plan</small><?php endif; ?></td>
                                    <td class="amount-text">RM <?= number_format((float) $request['amount'], 2) ?></td>
                                    <td><span
                                            class="method-badge"><?= htmlspecialchars($request['payment_method'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </td>
                                    <td><?= htmlspecialchars(date('d-m-Y H:i', strtotime($request['created_at'])), ENT_QUOTES, 'UTF-8') ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($request['proof_path'])): ?>
                                            <a class="receipt-link" href="payment_proof.php?id=<?= (int) $request['id'] ?>"
                                                target="_blank" rel="noopener noreferrer">View Receipt</a>
                                        <?php else: ?>—<?php endif; ?>
                                    </td>
                                    <td><span
                                            class="status-pill status-<?= htmlspecialchars($status_class, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($request['status'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </td>
                                    <td>
                                        <?php if ($request['status'] === 'Pending'): ?>
                                            <div class="review-actions">
                                                <form method="POST" data-payment-action="approve">
                                                    <input type="hidden" name="csrf"
                                                        value="<?= htmlspecialchars($_SESSION['payment_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                                    <input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
                                                    <input type="hidden" name="review_payment_request" value="1">
                                                    <input type="hidden" name="decision" value="Approved">
                                                    <button class="review-btn approve" type="submit">Approve</button>
                                                </form>
                                                <form method="POST" data-payment-action="reject">
                                                    <input type="hidden" name="csrf"
                                                        value="<?= htmlspecialchars($_SESSION['payment_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                                    <input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
                                                    <input type="hidden" name="review_payment_request" value="1">
                                                    <input type="hidden" name="decision" value="Rejected">
                                                    <button class="review-btn reject" type="submit">Reject</button>
                                                </form>
                                            </div>
                                        <?php else: ?>—<?php endif; ?>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= adminPaginationLinks($request_pagination, 'payment-requests', 'Payment request pages') ?>
            <p class="request-help">Approve only after checking that funds have been received. A screenshot or uploaded
                receipt alone does not prove settlement. Approved requests are recorded in Payment Records below.</p>
        </div>

        <div class="card" id="stripe-reviews">
            <div class="list-header-wrapper">
                <h3>Stripe Payments Needing Review</h3>
                <span class="pending-count"><?= (int) $review_total ?> open</span>
            </div>
            <div class="request-table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Member</th>
                            <th>Amount</th>
                            <th>Reason</th>
                            <th>Attempts</th>
                            <th>Status</th>
                            <th>Stripe Session</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (mysqli_num_rows($review_result) === 0): ?>
                            <tr>
                                <td colspan="8" style="text-align:center;color:#666;">No Stripe payments need review.</td>
                            </tr>
                        <?php else: ?>
                            <?php while ($review = mysqli_fetch_assoc($review_result)): ?>
                                <tr>
                                    <td class="review-date"><?= htmlspecialchars(date('d-m-Y H:i', strtotime($review['created_at'])), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= !empty($review['member_code'])
                                        ? htmlspecialchars($review['member_code'] . ' - ' . $review['fullname'], ENT_QUOTES, 'UTF-8')
                                        : 'Unknown member' ?></td>
                                    <td class="amount-text"><?= htmlspecialchars(strtoupper((string) ($review['currency'] ?: 'myr')), ENT_QUOTES, 'UTF-8') ?>
                                        <?= number_format((float) $review['amount'], 2) ?></td>
                                    <td class="review-reason"><?= htmlspecialchars($review['reason'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= (int) $review['occurrences'] ?></td>
                                    <td><span class="status-pill status-<?= $review['status'] === 'Retry' ? 'retry' : 'pending' ?>"><?= $review['status'] === 'Retry' ? 'Retry Allowed' : 'Open' ?></span></td>
                                    <td><code class="stripe-session-id" title="<?= htmlspecialchars($review['stripe_session_id'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(strlen($review['stripe_session_id']) > 18 ? '…' . substr($review['stripe_session_id'], -16) : $review['stripe_session_id'], ENT_QUOTES, 'UTF-8') ?></code></td>
                                    <td>
                                        <div class="stripe-review-actions">
                                            <form method="POST" data-payment-action="review-resolve" class="stripe-resolve-form">
                                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['payment_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="review_id" value="<?= (int) $review['id'] ?>">
                                                <input type="hidden" name="stripe_review_action" value="resolve">
                                                <select name="resolution" required aria-label="Resolution">
                                                    <option value="Refunded">Refunded</option>
                                                    <option value="Dismissed">Dismiss</option>
                                                </select>
                                                <input type="text" name="resolution_note" maxlength="500" required placeholder="Note / refund ref" aria-label="Resolution note">
                                                <button class="review-btn reject" type="submit">Resolve</button>
                                            </form>
                                            <?php if ($review['status'] === 'Open'): ?>
                                                <form method="POST" data-payment-action="review-retry">
                                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['payment_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                                    <input type="hidden" name="review_id" value="<?= (int) $review['id'] ?>">
                                                    <input type="hidden" name="stripe_review_action" value="retry">
                                                    <button class="review-btn approve" type="submit">Allow Retry</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= adminPaginationLinks($review_pagination, 'stripe-reviews', 'Stripe review pages') ?>
            <p class="request-help">These Stripe payments were charged but refused automatically (for example a plan
                conflict or a mismatched amount), so no subscription was changed. Refund the customer in the Stripe
                Dashboard and choose <strong>Refunded</strong>, or <strong>Dismiss</strong> if no action is needed. After
                fixing the cause, <strong>Allow Retry</strong> and resend the event from the Stripe Dashboard.</p>
        </div>

        <div class="card">
            <div class="list-header-wrapper">
                <h3>Payment Records</h3>

                <div class="search-container">
                    <input type="date" id="searchDate" class="date-search-input" onchange="liveCombinedSearch()">
                    <input type="text" id="searchGeneral" class="global-search-input" onkeyup="liveCombinedSearch()"
                        placeholder="Search name, plan, type, method...">
                </div>
            </div>

            <table id="paymentTable" data-admin-paginate data-pagination-label="Payment record pages">
                <thead>
                    <tr>
                        <th>Customer / Member</th>
                        <th>Type</th>
                        <th>Plan</th>
                        <th>Amount</th>
                        <th>Date</th>
                        <th>Method</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $sql = "SELECT p.*, 
                           m.fullname,
                           m.member_code,
                           s.plan_type AS sub_plan_type
                    FROM payments p
                    LEFT JOIN members m ON p.member_id = m.id
                    LEFT JOIN subscriptions s ON p.subscription_id = s.id
                    ORDER BY p.id DESC";

                    $result = mysqli_query($conn, $sql);

                    while ($row = mysqli_fetch_assoc($result)) {
                        $raw_date = $row['payment_date'];
                        ?>
                        <tr data-date="<?php echo $raw_date; ?>">
                            <td>
                                <?php
                                if ($row['payment_type'] == 'Walk-in') {
                                    echo htmlspecialchars($row['non_member_name'] ?? '', ENT_QUOTES, 'UTF-8') . " (Walk-in)";
                                } else {
                                    echo htmlspecialchars(($row['member_code'] ?? '') . " - " . ($row['fullname'] ?? ''), ENT_QUOTES, 'UTF-8');
                                }
                                ?>
                            </td>
                            <td>
                                <span
                                    class="type-badge <?php echo ($row['payment_type'] == 'Walk-in') ? 'type-walkin' : 'type-member'; ?>">
                                    <?php echo $row['payment_type']; ?>
                                </span>
                            </td>
                            <td>
                                <?php
                                if ($row['payment_type'] == 'Walk-in') {
                                    echo 'Daily Entry';
                                } else {
                                    if (!empty($row['plan_type'])) {
                                        echo $row['plan_type'];
                                    } elseif (!empty($row['sub_plan_type'])) {
                                        echo $row['sub_plan_type'];
                                    } else {
                                        echo 'No Active Plan';
                                    }
                                }
                                ?>
                            </td>
                            <td class="amount-text">
                                RM <?php echo number_format($row['amount'], 2); ?>
                            </td>
                            <td><?php echo date('d-m-Y', strtotime($raw_date)); ?></td>
                            <td>
                                <span class="method-badge"><?php echo $row['payment_method']; ?></span>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>

    </main>

    <script src="assets/js/admin-pagination.js"></script>
    <script>
        // Filter subscriptions by member to prevent accidental cross-member selection.
        function filterSubscriptions() {
            const memberId = document.getElementById('memberSelect').value;
            const subscriptionSelect = document.getElementById('subscriptionSelect');
            subscriptionSelect.value = '';
            subscriptionSelect.disabled = !memberId;
            Array.from(subscriptionSelect.options).forEach((option, index) => {
                if (index === 0) return;
                const matches = option.dataset.member === memberId;
                option.hidden = !matches;
                option.disabled = !matches;
            });
            // A member normally has one unpaid subscription: pre-select it.
            const matching = Array.from(subscriptionSelect.options).filter((option, index) => index > 0 && !option.disabled);
            if (matching.length === 1) subscriptionSelect.value = matching[0].value;
            updateAmount();
        }

        function updateAmount() {
            const select = document.getElementById('subscriptionSelect');
            const selected = select.options[select.selectedIndex];
            document.getElementById('amountInput').value = selected && selected.dataset.price
                ? Number(selected.dataset.price).toFixed(2) : '';
        }

        // Live combined search logic
        function liveCombinedSearch() {
            const dateKeyword = document.getElementById('searchDate').value;
            const generalKeyword = document.getElementById('searchGeneral').value.toLowerCase();

            const table = document.getElementById('paymentTable');
            const tr = table.getElementsByTagName('tr');

            for (let i = 1; i < tr.length; i++) {
                const rowDate = tr[i].getAttribute('data-date');
                const tds = tr[i].getElementsByTagName('td');

                let matchesDate = true;
                let matchesGeneral = false;

                if (dateKeyword !== "" && rowDate !== dateKeyword) {
                    matchesDate = false;
                }

                if (generalKeyword === "") {
                    matchesGeneral = true;
                } else {
                    for (let j = 0; j < tds.length; j++) {
                        if (tds[j] && j !== 4) {
                            const textValue = (tds[j].textContent || tds[j].innerText).toLowerCase();
                            if (textValue.indexOf(generalKeyword) > -1) {
                                matchesGeneral = true;
                                break;
                            }
                        }
                    }
                }

                // Mark the match; pagination then shows 10 matching rows per page.
                tr[i].dataset.match = (matchesDate && matchesGeneral) ? '1' : '0';
            }
            window.AdminPagination?.refresh('#paymentTable', { reset: true });
        }

        const paymentTheme = { background: '#1e1e1e', color: '#ffffff', confirmButtonColor: '#b8860b', cancelButtonColor: '#555555' };
        const paymentActions = {
            add: ['Add Payment?', 'Confirm that this payment has actually been received before recording it.', 'Yes, Add'],
            approve: ['Approve Payment?', 'Have you verified that the money has actually reached the gym bank account?', 'Yes, Approve'],
            reject: ['Reject Payment?', 'Are you sure you want to reject this payment request?', 'Yes, Reject'],
            'review-resolve': ['Resolve Review?', 'Confirm that the payment has been refunded in Stripe, or that no action is needed. The subscription will not be changed.', 'Yes, Resolve'],
            'review-retry': ['Allow Retry?', 'Only allow this after fixing the cause. The next resend of this event from Stripe will be processed.', 'Yes, Allow']
        };
        document.querySelectorAll('form[data-payment-action]').forEach(form => {
            let busy = false;
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (busy || !form.reportValidity()) return;
                const action = form.dataset.paymentAction;
                if (action === 'add' && (!document.getElementById('subscriptionSelect').value || !(Number(document.getElementById('amountInput').value) > 0))) {
                    if (window.Swal) await Swal.fire({ ...paymentTheme, icon: 'error', title: 'Invalid Payment', text: 'Please select a valid subscription.' });
                    else alert('Please select a valid subscription.');
                    return;
                }
                busy = true;
                const [title, text, confirmButtonText] = paymentActions[action];
                try {
                    const confirmed = window.Swal ? (await Swal.fire({ ...paymentTheme, title, text, icon: 'question', showCancelButton: true, confirmButtonText, cancelButtonText: 'No, Cancel', reverseButtons: true, allowOutsideClick: false })).isConfirmed : confirm(title + '\n' + text);
                    if (confirmed) {
                        form.querySelectorAll('button').forEach(button => button.disabled = true);
                        HTMLFormElement.prototype.submit.call(form);
                        return;
                    }
                } finally { busy = false; }
            });
        });
        const paymentError = <?= json_encode($payment_error ?: ($approval_error ?: $review_error),JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        const paymentFlash = <?= json_encode($payment_flash, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        if (paymentError || paymentFlash) {
            if (window.Swal) Swal.fire({ ...paymentTheme, icon: paymentError ? 'error' : 'success', title: paymentError ? 'Unable to Process' : 'Successful!', text: paymentError || paymentFlash });
            else alert(paymentError || paymentFlash);
        }
    </script>

</body>

</html>