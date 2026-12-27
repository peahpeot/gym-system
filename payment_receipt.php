<?php
/**
 * Payment receipt for one recorded member payment (payments ledger).
 * Same access rules as payment_proof.php: admins/owners may view any member
 * payment; a member may view only their own. Read-only: no payment logic here.
 */
session_start();
if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    exit('Access denied. Please login first.');
}
require_once __DIR__ . '/connection.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set('Asia/Kuala_Lumpur');

$user_id = (int) $_SESSION['user_id'];
$role = strtolower(trim((string) ($_SESSION['role'] ?? '')));
$is_admin = in_array($role, ['admin', 'owner'], true);
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) {
    http_response_code(400);
    exit('Invalid payment ID.');
}

function receiptRow(mysqli $conn, string $sql, string $types, ...$params): ?array
{
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

$payment = receiptRow($conn,
    "SELECT p.id, p.member_id, p.subscription_id, p.plan_type, p.amount, p.payment_date, p.payment_method,
            m.member_code, m.fullname, m.membership_category, m.user_id,
            s.plan_type AS subscription_plan
     FROM payments p
     JOIN members m ON m.id = p.member_id
     LEFT JOIN subscriptions s ON s.id = p.subscription_id
     WHERE p.id = ? AND p.payment_type = 'Member'
     LIMIT 1", 'i', $id);

// A member may open only their own receipts; other IDs look the same as missing ones.
if (!$payment || (!$is_admin && (int) $payment['user_id'] !== $user_id)) {
    http_response_code(404);
    exit('Payment receipt not found.');
}

// Selected plan: the plan recorded on the payment, or its subscription's plan for older rows.
$plan_name = trim((string) ($payment['plan_type'] ?: $payment['subscription_plan'] ?: ''));

// Payment purpose, from the records linked to this payment.
$change = receiptRow($conn, 'SELECT id, plan_id FROM subscription_requests WHERE payment_id = ? LIMIT 1', 'i', $id);
if ($change) {
    $purpose = 'Change Plan';
} else {
    $earlier = $payment['subscription_id'] ? receiptRow($conn,
        "SELECT id FROM payments
         WHERE subscription_id = ? AND member_id = ? AND payment_type = 'Member'
           AND (payment_date < ? OR (payment_date = ? AND id < ?))
         LIMIT 1", 'iissi',
        $payment['subscription_id'], $payment['member_id'], $payment['payment_date'], $payment['payment_date'], $id) : null;
    $purpose = $earlier ? 'Renewal' : 'New Subscription';
}

// Membership category charged: matched against the plan's General/Student price;
// falls back to the member's current category when the price does not match either.
$amount = (float) $payment['amount'];
$plan = $change && !empty($change['plan_id'])
    ? receiptRow($conn, 'SELECT general_price, student_price FROM subscription_plans WHERE id = ? LIMIT 1', 'i', (int) $change['plan_id'])
    : ($plan_name !== '' ? receiptRow($conn, 'SELECT general_price, student_price FROM subscription_plans WHERE plan_name = ? LIMIT 1', 's', $plan_name) : null);
$category = ($payment['membership_category'] ?? 'General') === 'Student' ? 'Student' : 'General';
if ($plan) {
    $paid_cents = (int) round($amount * 100);
    $is_student_price = $paid_cents === (int) round((float) $plan['student_price'] * 100);
    $is_general_price = $paid_cents === (int) round((float) $plan['general_price'] * 100);
    if ($is_student_price !== $is_general_price) {
        $category = $is_student_price ? 'Student' : 'General';
    }
}

// Transaction date: Stripe records the exact paid time; other payments record the date.
$stripe = receiptRow($conn, "SELECT paid_at FROM stripe_payments WHERE payment_id = ? AND status = 'Paid' LIMIT 1", 'i', $id);
$transaction_date = !empty($stripe['paid_at'])
    ? date('d F Y, h:i A', strtotime($stripe['paid_at']))
    : (!empty($payment['payment_date']) ? date('d F Y', strtotime($payment['payment_date'])) : '-');

$receipt_no = 'UPG-R' . str_pad((string) $payment['id'], 6, '0', STR_PAD_LEFT);
$back_url = $is_admin ? 'payment.php' : 'member_payment.php#history';
$e = fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: no-referrer');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Payment Receipt <?= $e($receipt_no) ?> - Unique Plus Gym</title>
<link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
/* Layout and theme shared with payment_proof.php (admin receipt viewer). */
:root{--gold:#c99a24;--gold-soft:#e0b84f;--gold-hover:#a87908}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;font-family:'Urbanist',Arial,sans-serif;color:#fff;background:radial-gradient(ellipse at 88% 0%,rgba(201,154,36,.075),transparent 34%),#151515}
.topbar{display:flex;align-items:center;justify-content:flex-start;gap:22px;padding:22px clamp(18px,5vw,72px);background:linear-gradient(180deg,rgba(34,25,10,.97),rgba(14,14,14,.98));border-bottom:1px solid rgba(201,154,36,.22);box-shadow:0 8px 24px rgba(0,0,0,.18)}
.brand{display:flex;align-items:center;gap:13px;min-width:0}.brand-mark{width:42px;height:42px;display:grid;place-items:center;border-radius:12px;background:linear-gradient(145deg,#e2bd60,var(--gold),#8e6508);color:#17130b;font-size:21px;font-weight:800;box-shadow:inset 0 1px 0 rgba(255,255,255,.35),0 5px 13px rgba(0,0,0,.2)}
.brand-copy{display:flex;flex-direction:column;gap:2px}.brand-copy strong{font-size:15px;letter-spacing:1.15px;text-transform:uppercase}.brand-copy span{font-size:11px;color:#b8ad96;letter-spacing:1.5px;text-transform:uppercase}
.back,.print{display:inline-flex;align-items:center;justify-content:center;gap:7px;text-decoration:none;font-weight:800;border-radius:9px;padding:12px 19px;font-size:13px;letter-spacing:.35px;cursor:pointer;font-family:inherit;transition:transform .2s ease,box-shadow .2s ease,background .2s ease}
.back{color:#17130b;background:linear-gradient(115deg,#d5aa3d 0%,#bd8c17 58%,#a9780b 100%);border:1px solid rgba(255,226,153,.32);box-shadow:inset 0 1px 0 rgba(255,255,255,.22),0 5px 13px rgba(0,0,0,.18)}
.back:hover{background:linear-gradient(115deg,#e4bd5c,#c99a24 58%,#ad7c0d);box-shadow:0 7px 18px rgba(201,154,36,.25),inset 0 1px 0 rgba(255,255,255,.25);transform:translateY(-2px)}
.print{margin-left:auto;color:#e0b84f;background:transparent;border:1px solid rgba(201,154,36,.45)}
.print:hover{background:rgba(201,154,36,.12);transform:translateY(-2px)}
main{width:min(760px,calc(100% - 40px));margin:0 auto;padding:42px 0 54px}
.page-heading{text-align:center;margin:0 auto 28px}.eyebrow{display:inline-flex;align-items:center;gap:8px;margin-bottom:12px;color:var(--gold-soft);font-size:11px;font-weight:800;letter-spacing:2px;text-transform:uppercase}.eyebrow:before,.eyebrow:after{content:"";width:24px;height:1px;background:linear-gradient(90deg,transparent,var(--gold))}.eyebrow:after{transform:rotate(180deg)}
h1{margin:0;color:#f5f3ee;font-size:clamp(27px,4vw,36px);font-weight:800;letter-spacing:-.9px;text-shadow:0 2px 16px rgba(201,154,36,.10)}h1:after{content:"";display:block;width:48px;height:3px;margin:12px auto 0;border-radius:4px;background:linear-gradient(90deg,var(--gold-soft),transparent)}
.subtitle{margin:13px 0 0;color:#aaa397;font-size:14px;line-height:1.6}
.receipt-panel{position:relative;overflow:hidden;margin:0 auto;background:linear-gradient(145deg,#e2dfd8 0%,#cbc8c1 100%);border:1px solid rgba(255,255,255,.38);border-radius:14px;padding:clamp(16px,3vw,28px);box-shadow:0 12px 28px rgba(0,0,0,.22),inset 0 1px 0 rgba(255,255,255,.48)}
.receipt-panel:before{content:"";position:absolute;inset:0 auto 0 0;width:4px;background:linear-gradient(180deg,#e2bd60,var(--gold),#8e6508)}
.receipt-panel:after{content:"";position:absolute;width:150px;height:150px;right:-70px;top:-82px;border:1px solid rgba(153,108,8,.14);border-radius:50%;box-shadow:0 0 0 14px rgba(153,108,8,.035),0 0 0 29px rgba(153,108,8,.025);pointer-events:none}
.panel-heading{position:relative;z-index:1;display:flex;align-items:center;justify-content:space-between;gap:12px;margin:0 2px 16px;color:#61563e;font-size:12px;font-weight:800;letter-spacing:1.1px;text-transform:uppercase}.secure-label{display:inline-flex;align-items:center;gap:6px;padding:7px 10px;border-radius:20px;background:rgba(201,154,36,.13);color:#76560d;font-size:10px;letter-spacing:.65px;white-space:nowrap}
.sheet{position:relative;z-index:1;background:linear-gradient(145deg,#f8f7f3,#ece9e1);border:1px solid #d9d3c7;border-radius:10px;padding:clamp(16px,3vw,26px);color:#24221e;box-shadow:inset 0 1px 0 #fff,0 4px 12px rgba(0,0,0,.06)}
.meta{display:flex;justify-content:space-between;flex-wrap:wrap;gap:12px;padding-bottom:16px;margin-bottom:6px;border-bottom:1px dashed #cfc7b6;font-size:13px;color:#625f58}
.meta strong{display:block;color:#24221e;font-size:15px;margin-top:3px}
.row{display:flex;justify-content:space-between;gap:16px;padding:12px 0;border-bottom:1px solid rgba(0,0,0,.07);font-size:14px}
.row span:first-child{color:#625f58;font-weight:600}.row span:last-child{font-weight:800;text-align:right}
.row.total{border-bottom:0;border-top:2px solid var(--gold);margin-top:6px;padding-top:15px;font-size:17px}
.row.total span:last-child{color:#246b3c}
.status{display:inline-block;background:#d9f0df;color:#287a43;padding:5px 10px;border-radius:5px;font-size:12px;font-weight:800}
.confidential{display:flex;align-items:center;justify-content:center;gap:8px;margin:22px 0 0;color:#a9a194;font-size:12px;letter-spacing:.25px}.confidential span{color:var(--gold-soft);font-size:15px}
a:focus-visible,button:focus-visible{outline:2px solid var(--gold-soft);outline-offset:3px}
@media(max-width:650px){.topbar{padding:15px;gap:10px}.brand-mark{width:36px;height:36px}.brand-copy strong{font-size:12px}.brand-copy span{font-size:9px}.back,.print{font-size:11px;padding:11px 12px}main{width:calc(100% - 24px);padding:30px 0 38px}.receipt-panel{padding:14px}.panel-heading{font-size:10px}}
@media print{body{background:#fff;color:#000}.topbar,.confidential{display:none}main{padding:0;width:100%}.subtitle,h1{color:#000}.receipt-panel{box-shadow:none;background:#fff;border:1px solid #ccc}}
@media(prefers-reduced-motion:reduce){*,*:before,*:after{transition-duration:.01ms!important}}
</style>
</head>
<body>
<header class="topbar">
<a class="back" href="<?= $e($back_url) ?>">&larr; Back</a>
<div class="brand"><div class="brand-mark" aria-hidden="true">U</div><div class="brand-copy"><strong>Unique Plus Gym</strong><span>Payment Receipt</span></div></div>
<button type="button" class="print" onclick="window.print()">&#128424; Print Receipt</button>
</header>
<main>
<div class="page-heading"><div class="eyebrow">Official Receipt</div><h1>Payment Receipt</h1><p class="subtitle">Details of your recorded membership payment.</p></div>
<section class="receipt-panel">
<div class="panel-heading"><span>Receipt <?= $e($receipt_no) ?></span><span class="secure-label">&#128274; Confidential Document</span></div>
<div class="sheet">
<div class="meta">
<div>Issued to<strong><?= $e(trim(($payment['member_code'] ?? '') . ' - ' . ($payment['fullname'] ?? ''), ' -')) ?></strong></div>
<div style="text-align:right">Receipt No.<strong><?= $e($receipt_no) ?></strong></div>
</div>
<div class="row"><span>Selected Plan</span><span><?= $e($plan_name !== '' ? $plan_name : 'Membership') ?></span></div>
<div class="row"><span>Payment Purpose</span><span><?= $e($purpose) ?></span></div>
<div class="row"><span>Membership Category</span><span><?= $e($category) ?></span></div>
<div class="row"><span>Membership Fee</span><span>RM <?= number_format($amount, 2) ?></span></div>
<div class="row"><span>Discount</span><span>-</span></div>
<div class="row"><span>Payment Method</span><span><?= $e($payment['payment_method'] ?: '-') ?></span></div>
<div class="row"><span>Transaction Date</span><span><?= $e($transaction_date) ?></span></div>
<div class="row"><span>Status</span><span><span class="status">Success</span></span></div>
<div class="row total"><span>Total Amount</span><span>RM <?= number_format($amount, 2) ?></span></div>
</div>
</section>
<p class="confidential"><span>&#128274;</span> Confidential &mdash; This receipt is generated from the gym's payment records</p>
</main>
</body>
</html>
