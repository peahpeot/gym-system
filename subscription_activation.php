<?php
/**
 * Pending Payment subscriptions.
 *
 * An admin-created subscription is saved as 'Pending Payment' with empty
 * start/end dates. It becomes Active only after a verified payment, through
 * activatePendingSubscription(), which is shared by:
 *   - payment.php      (cash/counter payment and approved manual receipts)
 *   - stripe_webhook.php (paid Stripe Checkout, payment_type activate_subscription)
 *
 * Callers must already be inside a transaction and hold the members row lock.
 * The activation is single-use: it requires status 'Pending Payment' with empty
 * dates under a row lock, then updates with the same conditions and checks that
 * exactly one row changed. A repeated or concurrent payment therefore cannot
 * activate the subscription again or extend its term.
 */

const SUBSCRIPTION_PENDING_PAYMENT = 'Pending Payment';
const SUBSCRIPTION_CANCELLED = 'Cancelled';

/** Month-based end date with day clamping (same rule as the other payment paths). */
function pendingSubscriptionEndDate(DateTimeImmutable $start, int $months): string
{
    if ($months < 1) {
        throw new RuntimeException('Invalid membership duration.');
    }
    $target = $start->modify('first day of this month')->modify("+{$months} months");
    return $target->setDate(
        (int) $target->format('Y'),
        (int) $target->format('m'),
        min((int) $start->format('j'), (int) $target->format('t'))
    )->format('Y-m-d');
}

/** The member's Pending Payment subscription, or null. Pass $lock inside a transaction. */
function findPendingPaymentSubscription(mysqli $conn, int $memberId, bool $lock = false): ?array
{
    $stmt = $conn->prepare(
        "SELECT * FROM subscriptions WHERE member_id = ? AND status = 'Pending Payment'
         ORDER BY id DESC LIMIT 1" . ($lock ? ' FOR UPDATE' : '')
    );
    $stmt->bind_param('i', $memberId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Activate a Pending Payment subscription after its payment was verified.
 * Returns the activated subscription details. Throws RuntimeException (and
 * changes nothing) if the subscription is no longer awaiting payment, the
 * amount or plan does not match, or another current/future subscription exists.
 */
function activatePendingSubscription(
    mysqli $conn,
    int $subscriptionId,
    int $memberId,
    float $paidAmount,
    string $paymentDate,
    ?int $expectedPlanId = null
): array {
    $stmt = $conn->prepare('SELECT * FROM subscriptions WHERE id = ? AND member_id = ? FOR UPDATE');
    $stmt->bind_param('ii', $subscriptionId, $memberId);
    $stmt->execute();
    $sub = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$sub) {
        throw new RuntimeException('Pending subscription not found for this member.');
    }
    if ($sub['status'] !== SUBSCRIPTION_PENDING_PAYMENT || $sub['start_date'] !== null || $sub['end_date'] !== null) {
        throw new RuntimeException('This subscription is not awaiting payment (already activated or cancelled).');
    }
    if (!is_finite($paidAmount) || $paidAmount <= 0 || abs((float) $sub['amount'] - $paidAmount) > 0.001) {
        throw new RuntimeException('Payment amount does not match the subscription amount.');
    }

    $planId = (int) ($sub['plan_id'] ?? 0);
    if ($planId < 1 || ($expectedPlanId !== null && $expectedPlanId !== $planId)) {
        throw new RuntimeException('Payment plan does not match the subscription plan.');
    }
    // Inactive plans stay valid for a subscription created before deactivation.
    $stmt = $conn->prepare('SELECT id, plan_name, duration_months FROM subscription_plans WHERE id = ? FOR UPDATE');
    $stmt->bind_param('i', $planId);
    $stmt->execute();
    $plan = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$plan || $plan['plan_name'] !== $sub['plan_type'] || (int) $plan['duration_months'] < 1) {
        throw new RuntimeException('Subscription plan details could not be verified.');
    }

    // A pending subscription never has a recorded membership payment.
    $stmt = $conn->prepare("SELECT id FROM payments WHERE subscription_id = ? AND payment_type = 'Member' LIMIT 1 FOR UPDATE");
    $stmt->bind_param('i', $subscriptionId);
    $stmt->execute();
    $alreadyPaid = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($alreadyPaid) {
        throw new RuntimeException('A payment is already recorded for this subscription.');
    }

    // Do not overlap another current, future or pending subscription.
    $stmt = $conn->prepare(
        "SELECT id FROM subscriptions
         WHERE member_id = ? AND id <> ?
           AND (status IN ('Active','Scheduled','Pending Payment') OR end_date >= ? OR start_date > ?)
         LIMIT 1 FOR UPDATE"
    );
    $stmt->bind_param('iiss', $memberId, $subscriptionId, $paymentDate, $paymentDate);
    $stmt->execute();
    $conflict = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($conflict) {
        throw new RuntimeException('Another current or upcoming subscription exists. Manual review required.');
    }

    $start = new DateTimeImmutable($paymentDate);
    $startDate = $start->format('Y-m-d');
    $endDate = pendingSubscriptionEndDate($start, (int) $plan['duration_months']);

    $stmt = $conn->prepare(
        "UPDATE subscriptions SET start_date = ?, end_date = ?, status = 'Active'
         WHERE id = ? AND member_id = ? AND status = 'Pending Payment'
           AND start_date IS NULL AND end_date IS NULL"
    );
    $stmt->bind_param('ssii', $startDate, $endDate, $subscriptionId, $memberId);
    $stmt->execute();
    $changed = $stmt->affected_rows;
    $stmt->close();
    if ($changed !== 1) {
        throw new RuntimeException('Subscription was already activated.');
    }

    return [
        'id' => $subscriptionId,
        'plan_id' => $planId,
        'plan_type' => (string) $sub['plan_type'],
        'amount' => (float) $sub['amount'],
        'start_date' => $startDate,
        'end_date' => $endDate,
    ];
}
