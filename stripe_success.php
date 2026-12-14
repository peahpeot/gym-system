
<?php
session_start();

if (
    !isset($_SESSION['user_id']) ||
    strtolower($_SESSION['role'] ?? '') !== 'member'
) {
    header('Location: login.php');
    exit();
}

require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/stripe_config.php';

$session_id = $_GET['session_id'] ?? '';
$status = 'pending';

if (preg_match('/^cs_(test|live)_[A-Za-z0-9]+$/', $session_id)) {
    try {
        $checkout = $stripe->checkout->sessions->retrieve($session_id);

        // Confirm this session belongs to the logged-in member.
        $stmt = $conn->prepare(
            "SELECT sp.member_id
             FROM stripe_payments sp
             JOIN members m ON m.id = sp.member_id
             WHERE sp.stripe_session_id = ?
               AND m.user_id = ?
             LIMIT 1"
        );

        $user_id = (int) $_SESSION['user_id'];
        $stmt->bind_param('si', $session_id, $user_id);
        $stmt->execute();

        $record = $stmt->get_result()->fetch_assoc();

        if ($record) {
            $status = $checkout->payment_status === 'paid'
                ? 'paid'
                : 'pending';
        } else {
            $status = 'invalid';
        }
    } catch (Throwable $e) {
        error_log('Stripe success page: ' . $e->getMessage());
        $status = 'error';
    }
} else {
    $status = 'invalid';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Stripe Payment - Unique Plus Gym</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            background: #f3f3f3;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            margin: 0;
        }
        .card {
            background: white;
            padding: 40px;
            border-radius: 18px;
            max-width: 440px;
            width: 90%;
            text-align: center;
            box-shadow: 0 5px 20px rgba(0,0,0,.08);
        }
        h1 { color: #b8860b; }
        p { line-height: 1.6; color: #555; }
        a {
            display: inline-block;
            background: #b8860b;
            color: #111;
            padding: 13px 24px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: bold;
            margin-top: 18px;
        }
    </style>
</head>
<body>
    <div class="card">
        <?php if ($status === 'paid'): ?>
            <h1>Payment Received!</h1>
            <p>
                Stripe has confirmed your payment.
                Your payment history will be updated
                after the system processes the webhook.
            </p>
        <?php elseif ($status === 'pending'): ?>
            <h1>Payment Processing</h1>
            <p>
                Your payment has not been confirmed yet.
                Please check again shortly.
            </p>
        <?php else: ?>
            <h1>Unable to Verify Payment</h1>
            <p>
                We could not verify this payment session.
                Please check your payment history.
            </p>
        <?php endif; ?>

        <a href="member_payment.php">Back to Payment</a>
    </div>
</body>
</html>
