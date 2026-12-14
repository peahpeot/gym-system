<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    exit('Access denied. Please login first.');
}
require_once __DIR__ . '/connection.php';
$user_id = (int) $_SESSION['user_id'];
$role = strtolower(trim((string) ($_SESSION['role'] ?? '')));
$is_admin = in_array($role, ['admin', 'owner'], true);
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) {
    http_response_code(400);
    exit('Invalid payment request ID.');
}
$stmt = mysqli_prepare($conn, 'SELECT member_id, proof_path FROM payment_requests WHERE id = ? LIMIT 1');
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$proof = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);
if (!$proof || empty($proof['proof_path'])) {
    http_response_code(404);
    exit('Payment receipt not found.');
}
if (!$is_admin) {
    $stmt = mysqli_prepare($conn, 'SELECT id FROM members WHERE user_id = ? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $member = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$member || (int) $member['id'] !== (int) $proof['member_id']) {
        http_response_code(403);
        exit('Access denied.');
    }
}
$back_url = $is_admin ? 'payment.php#payment-requests' : 'member_payment.php';
$filename = basename(str_replace(chr(92), '/', (string) $proof['proof_path']));
$directory = __DIR__ . DIRECTORY_SEPARATOR . 'private_payment_proofs';
$root = realpath($directory);
$file = realpath($directory . DIRECTORY_SEPARATOR . $filename);
if ($root === false || $file === false || dirname($file) !== $root || !is_file($file) || !is_readable($file)) {
    http_response_code(404);
    exit('Payment receipt file not found.');
}
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($file);
$extensions = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'application/pdf'=>'pdf'];
if (!isset($extensions[$mime])) {
    http_response_code(415);
    exit('Unsupported file format.');
}
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: no-referrer');
// The same protected endpoint serves the actual document only in raw mode.
if (($_GET['raw'] ?? '') === '1') {
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="payment-receipt.' . $extensions[$mime] . '"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}
header('Content-Type: text/html; charset=UTF-8');
$preview_url = 'payment_proof.php?id=' . $id . '&raw=1';
$preview_url = htmlspecialchars($preview_url, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Payment Receipt Preview - Unique Plus Gym</title>
<link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
:root{--gold:#c99a24;--gold-soft:#e0b84f;--gold-hover:#a87908;--surface:#d8d5ce;--surface-light:#f5f3ee;--line:rgba(17,17,17,.12);--shadow:0 12px 28px rgba(0,0,0,.22)}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;font-family:'Urbanist',Arial,sans-serif;color:#fff;background:radial-gradient(ellipse at 88% 0%,rgba(201,154,36,.075),transparent 34%),#151515}
.topbar{display:flex;align-items:center;justify-content:flex-start;gap:22px;padding:22px clamp(18px,5vw,72px);background:linear-gradient(180deg,rgba(34,25,10,.97),rgba(14,14,14,.98));border-bottom:1px solid rgba(201,154,36,.22);box-shadow:0 8px 24px rgba(0,0,0,.18)}
.brand{display:flex;align-items:center;gap:13px;min-width:0}.brand-mark{width:42px;height:42px;display:grid;place-items:center;border-radius:12px;background:linear-gradient(145deg,#e2bd60,var(--gold),#8e6508);color:#17130b;font-size:21px;font-weight:800;box-shadow:inset 0 1px 0 rgba(255,255,255,.35),0 5px 13px rgba(0,0,0,.2)}
.brand-copy{display:flex;flex-direction:column;gap:2px}.brand-copy strong{font-size:15px;letter-spacing:1.15px;text-transform:uppercase}.brand-copy span{font-size:11px;color:#b8ad96;letter-spacing:1.5px;text-transform:uppercase}
.back{display:inline-flex;align-items:center;justify-content:center;text-decoration:none;font-weight:800;border-radius:9px;transition:transform .2s ease,box-shadow .2s ease,background .2s ease}
.back{padding:12px 19px;color:#17130b;background:linear-gradient(115deg,#d5aa3d 0%,#bd8c17 58%,#a9780b 100%);border:1px solid rgba(255,226,153,.32);box-shadow:inset 0 1px 0 rgba(255,255,255,.22),0 5px 13px rgba(0,0,0,.18);font-size:13px;letter-spacing:.35px}
.back:hover{background:linear-gradient(115deg,#e4bd5c,#c99a24 58%,#ad7c0d);box-shadow:0 7px 18px rgba(201,154,36,.25),inset 0 1px 0 rgba(255,255,255,.25);transform:translateY(-2px)}
main{width:min(1120px,calc(100% - 40px));margin:0 auto;padding:42px 0 54px}
.page-heading{text-align:center;margin:0 auto 28px}.eyebrow{display:inline-flex;align-items:center;gap:8px;margin-bottom:12px;color:var(--gold-soft);font-size:11px;font-weight:800;letter-spacing:2px;text-transform:uppercase}.eyebrow:before,.eyebrow:after{content:"";width:24px;height:1px;background:linear-gradient(90deg,transparent,var(--gold))}.eyebrow:after{transform:rotate(180deg)}
h1{margin:0;color:#f5f3ee;font-size:clamp(27px,4vw,36px);font-weight:800;letter-spacing:-.9px;text-shadow:0 2px 16px rgba(201,154,36,.10)}h1:after{content:"";display:block;width:48px;height:3px;margin:12px auto 0;border-radius:4px;background:linear-gradient(90deg,var(--gold-soft),transparent)}
.subtitle{margin:13px 0 0;color:#aaa397;font-size:14px;line-height:1.6}
.receipt-panel{position:relative;overflow:hidden;margin:0 auto;background:linear-gradient(145deg,#e2dfd8 0%,#cbc8c1 100%);border:1px solid rgba(255,255,255,.38);border-radius:14px;padding:clamp(16px,3vw,28px);box-shadow:0 12px 28px rgba(0,0,0,.22),inset 0 1px 0 rgba(255,255,255,.48)}
.receipt-panel:before{content:"";position:absolute;inset:0 auto 0 0;width:4px;background:linear-gradient(180deg,#e2bd60,var(--gold),#8e6508)}
.receipt-panel:after{content:"";position:absolute;width:150px;height:150px;right:-70px;top:-82px;border:1px solid rgba(153,108,8,.14);border-radius:50%;box-shadow:0 0 0 14px rgba(153,108,8,.035),0 0 0 29px rgba(153,108,8,.025);pointer-events:none}
.panel-heading{position:relative;z-index:1;display:flex;align-items:center;justify-content:space-between;gap:12px;margin:0 2px 16px;color:#61563e;font-size:12px;font-weight:800;letter-spacing:1.1px;text-transform:uppercase}.secure-label{display:inline-flex;align-items:center;gap:6px;padding:7px 10px;border-radius:20px;background:rgba(201,154,36,.13);color:#76560d;font-size:10px;letter-spacing:.65px;white-space:nowrap}
.preview{position:relative;z-index:1;min-height:300px;margin:0;background:linear-gradient(145deg,#f8f7f3,#ece9e1);border:1px solid #d9d3c7;border-radius:10px;padding:clamp(10px,2vw,20px);display:flex;align-items:center;justify-content:center;box-shadow:inset 0 1px 0 #fff,0 4px 12px rgba(0,0,0,.06)}
.preview img{display:block;max-width:100%;max-height:72vh;object-fit:contain;border-radius:4px}.preview iframe{display:block;width:100%;height:72vh;min-height:480px;border:1px solid #d8d4cb;border-radius:5px;background:#fff}
.open-wrap{text-align:center;margin:18px 0 0}.open{display:inline-flex;align-items:center;gap:8px;color:#75550d;font-size:13px;font-weight:800;text-decoration:none;border-bottom:1px solid rgba(201,154,36,.45);padding-bottom:3px}.open:hover{color:#a87908}
.confidential{display:flex;align-items:center;justify-content:center;gap:8px;margin:22px 0 0;color:#a9a194;font-size:12px;letter-spacing:.25px}.confidential span{color:var(--gold-soft);font-size:15px}
a:focus-visible{outline:2px solid var(--gold-soft);outline-offset:3px}
@media(max-width:650px){.topbar{padding:15px;gap:10px}.brand-mark{width:36px;height:36px}.brand-copy strong{font-size:12px}.brand-copy span{font-size:9px}.back{font-size:11px;padding:11px 12px}main{width:calc(100% - 24px);padding:30px 0 38px}.receipt-panel{padding:14px}.panel-heading{font-size:10px}.preview{min-height:220px;padding:8px}.preview iframe{height:65vh;min-height:360px}.preview img{max-height:65vh}}
@media(prefers-reduced-motion:reduce){*,*:before,*:after{transition-duration:.01ms!important}}
</style>
</head>
<body>
<header class="topbar">
<a class="back" href="<?= htmlspecialchars($back_url, ENT_QUOTES, 'UTF-8') ?>" onclick="return returnToPayment(event)">&larr; Back</a>
<div class="brand"><div class="brand-mark" aria-hidden="true">U</div><div class="brand-copy"><strong>Unique Plus Gym</strong><span>Payment Verification</span></div></div>
</header>
<main>
<div class="page-heading"><div class="eyebrow">Secure Document Viewer</div><h1>Payment Receipt Preview</h1><p class="subtitle">Review the submitted payment receipt and verify the payment details.</p></div>
<section class="receipt-panel">
<div class="panel-heading"><span>Submitted Receipt</span><span class="secure-label">&#128274; Confidential Document</span></div>
<div class="preview">
<?php if ($mime === 'application/pdf'): ?>
<iframe src="<?= $preview_url ?>" title="Payment Receipt PDF"></iframe>
<?php else: ?>
<img src="<?= $preview_url ?>" alt="Submitted Payment Receipt">
<?php endif; ?>
</div>
</section>
<?php if ($mime === 'application/pdf'): ?>
<div class="open-wrap"><a class="open" href="<?= $preview_url ?>" target="_blank" rel="noopener noreferrer">Open PDF in a new tab &#8599;</a><p class="subtitle">Use this option if the embedded preview is unavailable.</p></div>
<?php endif; ?>
<p class="confidential"><span>&#128274;</span> Confidential &mdash; For verification purposes only</p>
</main>
<script>
function returnToPayment(event) {
    // If this receipt was opened in a separate tab/window, return to the
    // original payment tab and close this preview tab.
    if (window.opener && !window.opener.closed) {
        event.preventDefault();
        try {
            window.opener.location.href = <?= json_encode($back_url) ?>;
            window.opener.focus();
            window.close();
        } catch (error) {
            window.location.href = <?= json_encode($back_url) ?>;
        }
        return false;
    }
    // If opened in the same tab, use the normal link destination.
    return true;
}
</script>
</body>
</html>
