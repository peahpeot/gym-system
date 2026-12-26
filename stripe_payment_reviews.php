<?php
/**
 * Stripe payments refused by stripe_webhook.php are kept in stripe_payment_reviews
 * for an admin to resolve in payment.php.
 *
 * - A business refusal throws WebhookReviewRequired. The webhook rolls back,
 *   records one review row per Checkout Session (unique key), and answers
 *   HTTP 200 so Stripe stops retrying a payment that would fail the same way.
 * - Any other error (database outage, deadlock, bug) still answers HTTP 500,
 *   so Stripe retries it later.
 * - While a review is Open or Resolved, the webhook never processes that
 *   session. It is processed again only after an admin chooses Allow Retry
 *   and resends the event from the Stripe Dashboard.
 */

/** Permanent refusal of a paid checkout: record for admin review, acknowledge with 200. */
class WebhookReviewRequired extends RuntimeException
{
}

/** The review row for a Checkout Session, or null. Locks it when called inside a transaction. */
function findStripeReview(mysqli $conn, string $sessionId, bool $lock = true): ?array
{
    $stmt = $conn->prepare('SELECT * FROM stripe_payment_reviews WHERE stripe_session_id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->bind_param('s', $sessionId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Record a refusal in its own transaction. Idempotent per session: a repeated
 * refusal only increments occurrences. A Resolved review is never reopened.
 * Throws on database errors (the webhook then answers 500 and Stripe retries).
 */
function recordStripeReview(mysqli $conn, array $data): void
{
    $sessionId = substr((string) $data['session_id'], 0, 255);
    $paymentId = isset($data['stripe_payment_id']) ? (int) $data['stripe_payment_id'] : null;
    $memberId = isset($data['member_id']) ? (int) $data['member_id'] : null;
    $amount = isset($data['amount']) ? (float) $data['amount'] : null;
    $currency = isset($data['currency']) ? substr((string) $data['currency'], 0, 10) : null;
    $intent = isset($data['payment_intent_id']) ? substr((string) $data['payment_intent_id'], 0, 255) : null;
    $eventId = isset($data['event_id']) ? substr((string) $data['event_id'], 0, 255) : null;
    $eventType = isset($data['event_type']) ? substr((string) $data['event_type'], 0, 100) : null;
    $reason = mb_substr((string) $data['reason'], 0, 500);

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare(
            "INSERT INTO stripe_payment_reviews
                (stripe_session_id, stripe_payment_id, member_id, amount, currency,
                 payment_intent_id, event_id, event_type, reason, status, last_seen_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Open', NOW())
             ON DUPLICATE KEY UPDATE
                occurrences = occurrences + 1,
                last_seen_at = NOW(),
                event_id = VALUES(event_id),
                event_type = VALUES(event_type),
                payment_intent_id = COALESCE(VALUES(payment_intent_id), payment_intent_id),
                stripe_payment_id = COALESCE(stripe_payment_id, VALUES(stripe_payment_id)),
                member_id = COALESCE(member_id, VALUES(member_id)),
                reason = IF(status = 'Resolved', reason, VALUES(reason)),
                status = IF(status = 'Resolved', status, 'Open')"
        );
        $stmt->bind_param('siidsssss', $sessionId, $paymentId, $memberId, $amount, $currency, $intent, $eventId, $eventType, $reason);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/**
 * Mark an unpaid Pending Stripe payment as Failed (expired/failed checkout, or
 * an admin resolved its review). The caller must hold a transaction and have
 * locked the stripe_payments row. A linked plan-change request that was waiting
 * only for this checkout goes back to 'Awaiting Payment' so the member can pay
 * again. Returns true if the payment row changed.
 */
function markStripePaymentFailed(mysqli $conn, array $payment): bool
{
    $paymentRowId = (int) $payment['id'];
    $stmt = $conn->prepare("UPDATE stripe_payments SET status = 'Failed' WHERE id = ? AND status = 'Pending'");
    $stmt->bind_param('i', $paymentRowId);
    $stmt->execute();
    $changed = $stmt->affected_rows === 1;
    $stmt->close();

    $requestId = isset($payment['subscription_request_id']) ? (int) $payment['subscription_request_id'] : 0;
    if ($changed && $requestId > 0) {
        $stmt = $conn->prepare(
            "SELECT
                EXISTS(SELECT 1 FROM stripe_payments WHERE subscription_request_id = ? AND id <> ? AND status = 'Pending') AS other_stripe,
                EXISTS(SELECT 1 FROM payment_requests WHERE subscription_request_id = ? AND status = 'Pending') AS manual"
        );
        $stmt->bind_param('iii', $requestId, $paymentRowId, $requestId);
        $stmt->execute();
        $busy = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$busy['other_stripe'] && !$busy['manual']) {
            $stmt = $conn->prepare(
                "UPDATE subscription_requests SET status = 'Awaiting Payment'
                 WHERE id = ? AND status = 'Payment Pending' AND payment_id IS NULL AND new_subscription_id IS NULL"
            );
            $stmt->bind_param('i', $requestId);
            $stmt->execute();
            $stmt->close();
        }
    }
    return $changed;
}
