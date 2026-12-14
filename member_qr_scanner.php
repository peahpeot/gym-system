<?php
session_start();
include('connection.php');
date_default_timezone_set('Asia/Kuala_Lumpur');
if (!isset($_SESSION['user_id']) || strtolower($_SESSION['role'] ?? '') !== 'member') {
    header('Location: login.php');
    exit;
}
$user_id = (int) $_SESSION['user_id'];
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$stmt = $conn->prepare('SELECT id, fullname FROM members WHERE user_id = ? LIMIT 1');
$stmt->bind_param('i', $user_id);
$stmt->execute();
$member = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$member) {
    exit('Member record not found. Please contact the gym administrator.');
}
$member_id = (int) $member['id'];
$fullname = $member['fullname'];
require_once __DIR__ . '/subscription_status.php';
if (empty($_SESSION['checkin_csrf']))
    $_SESSION['checkin_csrf'] = bin2hex(random_bytes(32));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $message = '';
    $type = 'error';
    $csrf = $_POST['csrf'] ?? '';
    $qr = $_POST['qr_value'] ?? '';
    if (!is_string($csrf) || !hash_equals($_SESSION['checkin_csrf'], $csrf)) {
        $message = 'Invalid request. Please scan again.';
    } elseif (!is_string($qr) || trim($qr) !== 'UNIQUEPLUSGYM_CHECKIN') {
        $message = "Invalid QR code. Please scan the gym's official QR code.";
    } else {
        $transaction = false;
        try {
            // Refresh outside the attendance transaction.
            refreshSubscriptionStatuses($conn);
            $conn->begin_transaction();
            $transaction = true;
            // Serialize check-ins for this member when using InnoDB.
            $lock = $conn->prepare('SELECT id FROM members WHERE id = ? AND user_id = ? FOR UPDATE');
            $lock->bind_param('ii', $member_id, $user_id);
            $lock->execute();
            $exists = $lock->get_result()->fetch_assoc();
            $lock->close();
            if (!$exists)
                throw new RuntimeException('Member record missing');
            $today = date('Y-m-d');
            $now = date('H:i:s');
            // A future plan must not hide a currently valid membership.
            // For a linked change plan, require matching recorded payment evidence.
            $sub = $conn->prepare("SELECT s.status, s.start_date, s.end_date
                FROM subscriptions s
                WHERE s.member_id = ? AND s.status = 'Active'
                  AND s.start_date <= ? AND s.end_date >= ?
                  AND s.end_date >= s.start_date
                  AND NOT EXISTS (
                      SELECT 1 FROM subscription_requests r
                      WHERE r.new_subscription_id = s.id
                        AND (r.member_id <> s.member_id OR r.requested_plan <> s.plan_type
                          OR NOT EXISTS (SELECT 1 FROM payments p
                              WHERE p.id = r.payment_id AND p.member_id = s.member_id
                                AND p.subscription_id = s.id AND p.plan_type = s.plan_type
                                AND p.amount = r.amount AND p.payment_type = 'Member'))
                  )
                ORDER BY s.end_date DESC, s.id DESC LIMIT 1 FOR UPDATE");
            $sub->bind_param('iss', $member_id, $today, $today);
            $sub->execute();
            $subscription = $sub->get_result()->fetch_assoc();
            $sub->close();
            if (!$subscription || strtolower(trim($subscription['status'] ?? '')) !== 'active' || empty($subscription['start_date']) || empty($subscription['end_date']) || $subscription['start_date'] > $today || $subscription['end_date'] < $today) {
                $message = 'Check-in denied. Your membership is not active.';
            } else {
                $check = $conn->prepare('SELECT id FROM attendance WHERE member_id = ? AND check_date = ? LIMIT 1');
                $check->bind_param('is', $member_id, $today);
                $check->execute();
                $duplicate = $check->get_result()->num_rows > 0;
                $check->close();
                if ($duplicate) {
                    $message = 'You have already checked in today.';
                } else {
                    $insert = $conn->prepare("INSERT INTO attendance (member_id, check_date, check_time, status) VALUES (?, ?, ?, 'Present')");
                    $insert->bind_param('iss', $member_id, $today, $now);
                    $insert->execute();
                    $insert->close();
                    $conn->commit();
                    $transaction = false;
                    $_SESSION['checkin_csrf'] = bin2hex(random_bytes(32));
                    $message = 'Your gym attendance has been recorded successfully.';
                    $type = 'success';
                }
            }
            if ($transaction) {
                $conn->rollback();
                $transaction = false;
            }
        } catch (Throwable $e) {
            if ($transaction)
                $conn->rollback();
            error_log('Check-in: ' . $e->getMessage());
            $message = 'Unable to record check-in. Please try again.';
        }
    }
    $_SESSION['checkin_flash'] = ['text' => $message, 'type' => $type];
    header('Location: member_qr_scanner.php');
    exit;
}
$flash = $_SESSION['checkin_flash'] ?? null;
unset($_SESSION['checkin_flash']);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scan QR Code | Unique Plus Gym</title>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;600;700;800&display=swap" rel="stylesheet">
    <script src="https://unpkg.com/html5-qrcode"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            padding: 25px;
            display: flex;
            justify-content: center;
            align-items: center;
            background: #111;
            color: #fff;
            font-family: 'Urbanist', sans-serif;
        }

        .scanner-card {
            width: 100%;
            max-width: 520px;
            padding: 30px;
            background: #1b1b1b;
            border: 1px solid #333;
            border-radius: 18px;
            text-align: center;
        }

        h1 {
            margin-top: 0;
            font-size: 28px;
        }

        .gold {
            color: #b8860b;
        }

        p {
            color: #ccc;
            line-height: 1.6;
        }

        #reader {
            width: 100%;
            margin: 25px auto;
            overflow: hidden;
            border-radius: 12px;
            background: #fff;
        }

        .message {
            padding: 13px;
            margin: 15px 0;
            border-radius: 8px;
            font-weight: 700;
        }

        .error {
            background: #4a2020;
            color: #ffbaba;
        }

        .success {
            background: #204a30;
            color: #baf5ca;
        }

        .button {
            display: inline-block;
            padding: 12px 20px;
            margin-top: 10px;
            border: none;
            border-radius: 25px;
            background: #b8860b;
            color: #111;
            text-decoration: none;
            font-family: inherit;
            font-weight: 800;
            cursor: pointer;
        }

        .button:hover {
            background: #d5a323;
        }

        #scan-status {
            font-size: 14px;
            color: #bbb;
        }
    
/* QR scanner uses the same V3 palette in a focused standalone layout. */
body { background:radial-gradient(ellipse at 50% 0%,rgba(201,154,36,.15),transparent 48%),#0e0e0e; color:#f5f3ee; }
.scanner-card {
    background:linear-gradient(145deg,#242017 0%,#171717 70%);
    border:1px solid rgba(201,154,36,.35);
    border-radius:18px;
    box-shadow:0 18px 48px rgba(0,0,0,.42);
    position:relative;
    overflow:hidden;
}
.scanner-card::before { content:"";position:absolute;left:0;top:0;right:0;height:4px;background:linear-gradient(90deg,#e0b84f,#a87908); }
.scanner-card h1 { color:#f5f3ee; }
.gold { color:#e0b84f; }
.scanner-card p { color:#c9c3b6; }
#reader { border:2px solid rgba(201,154,36,.45); border-radius:12px; }
.button { background:linear-gradient(115deg,#d5aa3d,#a9780b); color:#111; border-radius:9px; }
.message.error { background:#401f1f;color:#ffbaba;border:1px solid #713333; }
.message.success { background:#173523;color:#a9edbd;border:1px solid #286c43; }

    </style>
</head>

<body>
    <div class="scanner-card">
        <h1><span class="gold">QR</span> Check-in</h1>
        <p>Hello, <strong><?= htmlspecialchars($fullname) ?></strong>! Point your camera at the QR code displayed by the
            gym administrator.</p>
        <?php if ($flash): ?>
            <div class="message <?= $flash['type'] === 'success' ? 'success' : 'error' ?>">
                <?= htmlspecialchars($flash['text']) ?></div>
        <?php endif; ?>
        <div id="reader"></div>
        <p id="scan-status">Starting camera...</p>
        <form method="POST" id="scan-form">
            <input type="hidden" name="csrf"
                value="<?= htmlspecialchars($_SESSION['checkin_csrf'], ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="qr_value" id="qr_value">
        </form>
        <button type="button" class="button" id="retry" hidden>Scan Again</button><br>
        <a href="member_checkin.php" class="button">View Check-in Record</a><br>
        <a href="member_subscription.php" class="button">Back </a>
    </div>
    <script>
        const statusText = document.getElementById('scan-status');
        const retry = document.getElementById('retry');
        const flash = <?= json_encode($flash, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        const theme = { background: '#1e1e1e', color: '#fff', confirmButtonColor: '#b8860b', cancelButtonColor: '#555' };
        let hasScanned = false;
        let scanner;
        async function notify(title, text, icon) {
            if (typeof Swal !== 'undefined') await Swal.fire({ ...theme, title, text, icon });
            else alert(title + '\n' + text);
        }
        async function onScanSuccess(decodedText) {
            if (hasScanned) return;
            hasScanned = true;
            // Stop scanning while the dialog is displayed; retry requires explicit action.
            try { await scanner.clear(); } catch (e) { /* callback remains locked */ }
            if (decodedText.trim() !== 'UNIQUEPLUSGYM_CHECKIN') {
                statusText.textContent = 'Invalid QR code.';
                await notify('Invalid QR Code', 'Please scan the gym QR code.', 'error');
                retry.hidden = false; return;
            }
            statusText.textContent = 'QR detected. Waiting for confirmation...';
            const text = 'Are you sure you want to record your gym attendance?';
            const yes = typeof Swal !== 'undefined' ? (await Swal.fire({ ...theme, title: 'Confirm Check-in?', text, icon: 'question', showCancelButton: true, confirmButtonText: 'Yes, Check-in', cancelButtonText: 'No, Cancel', allowOutsideClick: false })).isConfirmed : confirm(text);
            if (!yes) { statusText.textContent = 'Check-in cancelled. No record was saved.'; retry.hidden = false; return; }
            statusText.textContent = 'Recording check-in...';
            document.getElementById('qr_value').value = decodedText.trim();
            document.getElementById('scan-form').submit();
        }
        function startScanner() {
            if (typeof Html5QrcodeScanner === 'undefined') { statusText.textContent = 'Scanner library could not load. Check your internet connection.'; retry.hidden = false; return; }
            hasScanned = false;
            scanner = new Html5QrcodeScanner('reader', { fps: 10, qrbox: { width: 230, height: 230 } }, false);
            scanner.render(onScanSuccess, function () { });
            statusText.textContent = 'Point your camera at the gym QR code.';
        }
        retry.addEventListener('click', () => location.replace('member_qr_scanner.php'));
        (async function init() {
            if (flash) {
                statusText.textContent = flash.text;
                await notify(flash.type === 'success' ? 'Check-in Successful!' : 'Check-in Failed', flash.text, flash.type);
                if (flash.type === 'success') { location.replace('member_checkin.php?checkin=success'); return; }
                retry.hidden = false; return;
            }
            startScanner();
        })();
    </script>
</body>

</html>