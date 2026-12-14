<?php
/** Refresh subscription lifecycle using Malaysia local date.
 * Call outside any existing transaction, after authentication.
 */
function refreshSubscriptionStatuses(mysqli $conn): void
{
    $today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kuala_Lumpur')))->format('Y-m-d');
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conn->begin_transaction();
    try {
        // Preserve ordinary legacy subscriptions. Scheduled plans and all
        // subscriptions linked to a change request require verified payment.
        // Match linked requests using plan_id as well as the stored plan name.
        $stmt = $conn->prepare("UPDATE subscriptions s
            SET s.status = CASE WHEN s.end_date < ? THEN 'Expired'
                                WHEN s.start_date > ? THEN 'Scheduled'
                                ELSE 'Active' END
            WHERE s.status IN ('Active','Expired','Scheduled')
              AND s.start_date IS NOT NULL AND s.end_date IS NOT NULL
              AND s.end_date >= s.start_date
              AND (
                  (s.status IN ('Active','Expired') AND s.start_date <= ?
                   AND NOT EXISTS (SELECT 1 FROM subscription_requests r
                                   WHERE r.new_subscription_id = s.id))
                  OR EXISTS (
                      SELECT 1 FROM subscription_requests r
                      JOIN payments p ON p.id = r.payment_id
                        AND p.member_id = s.member_id AND p.subscription_id = s.id
                        AND p.plan_type = s.plan_type AND p.amount = r.amount
                        AND p.payment_type = 'Member'
                      WHERE r.new_subscription_id = s.id
                        AND r.member_id = s.member_id
                        AND r.plan_id = s.plan_id
                        AND r.requested_plan = s.plan_type
                        AND r.amount = s.amount
                        AND r.status IN ('Scheduled','Completed')
                  )
              )
              AND s.status <> CASE WHEN s.end_date < ? THEN 'Expired'
                                   WHEN s.start_date > ? THEN 'Scheduled'
                                   ELSE 'Active' END");
        $stmt->bind_param('sssss', $today, $today, $today, $today, $today);
        $stmt->execute();
        $stmt->close();

        // Complete only linked, paid changes whose new plan has begun.
        // The plan_id condition prevents a similarly named/different plan
        // from being treated as the approved request's subscription.
        $stmt = $conn->prepare("UPDATE subscription_requests r
            JOIN subscriptions s ON s.id = r.new_subscription_id
                AND s.member_id = r.member_id
                AND s.plan_id = r.plan_id
                AND s.plan_type = r.requested_plan
                AND s.amount = r.amount
            JOIN payments p ON p.id = r.payment_id
                AND p.member_id = r.member_id AND p.subscription_id = s.id
                AND p.plan_type = r.requested_plan AND p.amount = s.amount
                AND p.payment_type = 'Member'
            SET r.status = 'Completed'
            WHERE r.status = 'Scheduled'
              AND s.status IN ('Active','Expired')
              AND s.start_date <= ? AND s.end_date >= s.start_date");
        $stmt->bind_param('s', $today);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('Subscription status refresh failed: ' . $e->getMessage());
        throw $e;
    }
}
