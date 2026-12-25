<?php
session_start();
include('connection.php');

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit();
}
if (isset($_SESSION['role']) && strtolower($_SESSION['role']) === 'member') {
    header('Location: member_reminder.php');
    exit();
}

if (!in_array(strtolower(trim($_SESSION['role'] ?? '')), ['admin', 'owner'], true)) {
    http_response_code(403);
    exit('Access denied.');
}

if (empty($_SESSION['reminder_csrf'])) {
    $_SESSION['reminder_csrf'] = bin2hex(random_bytes(32));
}

function h($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// Refresh outside the reminder transaction; use Malaysia local date consistently.
date_default_timezone_set('Asia/Kuala_Lumpur');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__ . '/subscription_status.php';
require_once __DIR__ . '/components/admin_pagination.php';
require_once __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

// SMTP settings: Docker supplies SMTP_* environment variables;
// XAMPP loads the credentials file stored outside the public htdocs directory.
$smtpConfigPath = 'C:/xampp/private/email_config.php';
if (getenv('SMTP_HOST')) {
    $smtpConfig = [
        'host' => getenv('SMTP_HOST'),
        'port' => getenv('SMTP_PORT') ?: 587,
        'username' => getenv('SMTP_USERNAME') ?: '',
        'password' => getenv('SMTP_PASSWORD') ?: '',
        'from_email' => getenv('SMTP_FROM_EMAIL') ?: '',
        'from_name' => getenv('SMTP_FROM_NAME') ?: 'Unique Plus Gym',
    ];
} elseif (!is_file($smtpConfigPath)) {
    error_log('Email configuration file not found: ' . $smtpConfigPath);
    $smtpConfig = null;
} else {
    $smtpConfig = require $smtpConfigPath;
}

function sendMembershipReminderEmail(array $config, string $recipient, string $memberName, string $title, string $message): void
{
    // Remove accidental leading/trailing whitespace stored in the member record.
    $recipient = trim($recipient);
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Member email address is missing or invalid.');
    }

    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $config['host'];
    $mail->SMTPAuth = true;
    $mail->Username = $config['username'];
    $mail->Password = $config['password'];
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = (int)($config['port'] ?? 587);
    $mail->CharSet = 'UTF-8';

    $mail->setFrom($config['from_email'], $config['from_name'] ?? 'Unique Plus Gym');
    $mail->addAddress($recipient, $memberName);
    $mail->isHTML(true);
    $mail->Subject = $title;
    $safeName = htmlspecialchars($memberName, ENT_QUOTES, 'UTF-8');
    $safeMessage = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
    $mail->Body = '<div style="font-family:Arial,sans-serif;line-height:1.6;color:#222;max-width:600px;margin:auto;">'
        . '<h2 style="color:#b8860b;">Unique Plus Gym</h2>'
        . '<p>Dear ' . $safeName . ',</p><p>' . $safeMessage . '</p>'
        . '<p>Thank you,<br><strong>Unique Plus Gym</strong></p></div>';
    $mail->AltBody = "Dear {$memberName},\n\n{$message}\n\nThank you,\nUnique Plus Gym";
    $mail->send();
}

refreshSubscriptionStatuses($conn);
$today = date('Y-m-d');
// Select the latest started subscription, not a future plan.
$eligibleSql = "SELECT s.id AS subscription_id, s.member_id, s.plan_type, s.end_date,
                       m.fullname, m.member_code, m.email,
                       DATEDIFF(s.end_date, '$today') AS days_left,
                       r.id AS reminder_id, r.sent_at, r.email_status
                FROM subscriptions s
                JOIN members m ON m.id = s.member_id
                LEFT JOIN reminders r ON r.id = (
                    SELECT MAX(rr.id) FROM reminders rr
                    WHERE rr.subscription_id=s.id AND rr.member_id=s.member_id
                      AND rr.reminder_status='Sent')
                WHERE s.status IN ('Active','Expired')
                  AND s.start_date <= '$today' AND s.end_date >= s.start_date
                  AND s.end_date <= DATE_ADD('$today', INTERVAL 7 DAY)
                  AND NOT EXISTS (
                      SELECT 1 FROM subscriptions newer
                      WHERE newer.member_id = s.member_id
                        AND newer.status IN ('Active','Expired')
                        AND newer.start_date <= '$today' AND newer.end_date >= newer.start_date
                        AND (newer.end_date > s.end_date
                             OR (newer.end_date = s.end_date AND newer.id > s.id))
                  )
                  AND NOT EXISTS (
                      SELECT 1 FROM subscriptions upcoming
                      JOIN subscription_requests cr ON cr.new_subscription_id=upcoming.id
                        AND cr.member_id=s.member_id AND cr.requested_plan=upcoming.plan_type
                        AND cr.status='Scheduled'
                      JOIN payments p ON p.id=cr.payment_id AND p.member_id=s.member_id
                        AND p.subscription_id=upcoming.id AND p.plan_type=cr.requested_plan
                        AND p.amount=cr.amount AND p.payment_type='Member'
                      WHERE upcoming.member_id=s.member_id AND upcoming.status='Scheduled'
                        AND upcoming.start_date > '$today' AND upcoming.end_date >= upcoming.start_date
                  )
                  AND NOT EXISTS (SELECT 1 FROM payment_requests pr WHERE pr.member_id=s.member_id AND pr.status='Pending')
                  AND NOT EXISTS (SELECT 1 FROM stripe_payments sp WHERE sp.member_id=s.member_id AND sp.status='Pending')
                  AND NOT EXISTS (SELECT 1 FROM subscription_requests cr WHERE cr.member_id=s.member_id AND cr.status='Payment Pending')
                ORDER BY s.end_date ASC, m.fullname ASC";

$notice = $_SESSION['reminder_notice'] ?? '';
$error = $_SESSION['reminder_error'] ?? '';
unset($_SESSION['reminder_notice'], $_SESSION['reminder_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($_SESSION['reminder_csrf'], $_POST['csrf_token'])) {
        $error = 'Invalid request. Please refresh the page and try again.';
    } else {
        $action = $_POST['action'] ?? '';
        $selectedId = filter_input(INPUT_POST, 'subscription_id', FILTER_VALIDATE_INT);
        if ($action !== 'send_all' && ($action !== 'send_one' || !$selectedId || $selectedId < 1)) {
            $error = 'Invalid reminder action.';
        } else {
            try {
                mysqli_begin_transaction($conn);
                // Lock members in a consistent order before checking eligibility again.
                $lockSql = $action === 'send_all'
                    ? "SELECT id FROM members ORDER BY id FOR UPDATE"
                    : "SELECT m.id FROM members m JOIN subscriptions s ON s.member_id=m.id WHERE s.id=" . (int)$selectedId . " FOR UPDATE";
                $locked = mysqli_query($conn, $lockSql);
                mysqli_free_result($locked);
                $eligible = mysqli_query($conn, $eligibleSql);
                if (!$eligible) {
                    throw new Exception(mysqli_error($conn));
                }
                $insert = mysqli_prepare(
                    $conn,
                    "INSERT INTO reminders
                     (member_id, subscription_id, title, message, reminder_status, email_status)
                     VALUES (?, ?, ?, ?, 'Sent', 'Pending')"
                );
                if (!$insert) {
                    throw new Exception(mysqli_error($conn));
                }

                $sent = 0;
                $already = 0;
                $matched = false;
                $emailJobs = [];
                while ($row = mysqli_fetch_assoc($eligible)) {
                    if ($action === 'send_one' && (int) $row['subscription_id'] !== (int) $selectedId) {
                        continue;
                    }
                    $matched = true;
                    if ($row['reminder_id'] !== null) {
                        $already++;
                        continue;
                    }
                    $days = (int) $row['days_left'];
                    $title = $days < 0 ? 'Your Membership Has Expired' : ($days === 0 ? 'Your Membership Expires Today' : 'Your Membership Is Expiring Soon');
                    $date = date('d M Y', strtotime($row['end_date']));
                    $message = $days < 0
                        ? "Your {$row['plan_type']} membership expired on {$date}. Please renew your subscription to continue enjoying gym access."
                        : "Your {$row['plan_type']} membership will expire on {$date}. Please renew your subscription to avoid interruption to your gym access.";
                    $memberId = (int) $row['member_id'];
                    $subscriptionId = (int) $row['subscription_id'];
                    mysqli_stmt_bind_param($insert, 'iiss', $memberId, $subscriptionId, $title, $message);
                    if (!mysqli_stmt_execute($insert)) {
                        throw new Exception(mysqli_stmt_error($insert));
                    }
                    $emailJobs[] = [
                        'reminder_id' => (int)$conn->insert_id,
                        'email' => trim((string)($row['email'] ?? '')),
                        'fullname' => (string)($row['fullname'] ?? 'Member'),
                        'title' => $title,
                        'message' => $message
                    ];
                    $sent++;
                }
                mysqli_stmt_close($insert);
                mysqli_commit($conn);
                mysqli_free_result($eligible);

                $emailSent = 0;
                $emailFailed = 0;
                $emailUpdate = $conn->prepare("UPDATE reminders SET email_status = ?, sent_at = NOW() WHERE id = ?");
                foreach ($emailJobs as $job) {
                    $emailStatus = 'Failed';
                    try {
                        if (!is_array($smtpConfig)) {
                            throw new RuntimeException('SMTP configuration is unavailable.');
                        }
                        sendMembershipReminderEmail(
                            $smtpConfig,
                            $job['email'],
                            $job['fullname'],
                            $job['title'],
                            $job['message']
                        );
                        $emailStatus = 'Sent';
                        $emailSent++;
                    } catch (Throwable $mailError) {
                        $emailFailed++;
                        error_log('Reminder email failed for reminder #' . $job['reminder_id'] . ': ' . $mailError->getMessage());
                    }
                    $emailUpdate->bind_param('si', $emailStatus, $job['reminder_id']);
                    $emailUpdate->execute();
                }
                $emailUpdate->close();

                if (!$matched) {
                    $error = 'This subscription is not eligible for a reminder.';
                } elseif ($sent > 0) {
                    $notice = "$sent reminder(s) saved. Email sent: $emailSent; email failed: $emailFailed.";
                } else {
                    $notice = 'No new reminders sent. The selected member(s) already received a reminder.';
                }
            } catch (Throwable $e) {
                mysqli_rollback($conn);
                error_log('Reminder error: ' . $e->getMessage());
                $error = 'Unable to save reminder. Please check the reminders table and try again.';
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['reminder_notice'] = $notice;
    $_SESSION['reminder_error'] = $error;
    header('Location: reminder.php');
    exit();
}

// Totals cover every eligible member (Send All count); only 10 are listed per page.
$rows = [];
$unsentCount = 0;
$reminderPagination = adminPagination(0, 'page');
try {
    $totals = mysqli_fetch_assoc(mysqli_query($conn,
        "SELECT COUNT(*) AS total, COALESCE(SUM(t.reminder_id IS NULL), 0) AS unsent FROM ($eligibleSql) t"));
    $unsentCount = (int) $totals['unsent'];
    $reminderPagination = adminPagination((int) $totals['total'], 'page');
    $result = mysqli_query($conn,
        "SELECT t.* FROM ($eligibleSql) t
         ORDER BY t.end_date ASC, t.fullname ASC, t.subscription_id ASC
         LIMIT {$reminderPagination['per_page']} OFFSET {$reminderPagination['offset']}");
    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
} catch (Throwable $e) {
    error_log('Reminder listing error: ' . $e->getMessage());
    $error = 'Unable to load membership reminders.';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Unique Plus Gym - Reminder Management</title>
    <link rel="stylesheet" href="assets/css/admin.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;600;700;800&display=swap" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>

<body class="admin-reminder-page">
<?php require_once __DIR__ . '/components/admin_sidebar.php'; ?>
<main class="main">
        <?php $pageTitle = 'Reminder Management'; require_once __DIR__ . '/components/admin_header.php'; ?>
        <?php if ($notice): ?>
            <div class="notice success"><?= h($notice) ?></div><?php endif; ?>
        <?php if ($error): ?>
            <div class="notice error"><?= h($error) ?></div><?php endif; ?>
        <div class="card" id="expiry-reminders">
            <h3>Membership Expiry Reminder</h3>
            <p class="description">Members whose current subscriptions have expired or will expire within 7 days. Members with pending payments or a verified upcoming plan are excluded.</p>
            <?php if (!$rows): ?>
                <div class="no-data">No members currently require an expiry reminder.</div>
            <?php else: ?>
                <?php foreach ($rows as $row):
                    $days = (int) $row['days_left'];
                    $expired = $days < 0;
                    $expiryText = $expired ? 'Subscription expired ' . abs($days) . ' day(s) ago.' : ($days === 0 ? 'Subscription expires TODAY!' : 'Subscription expires in ' . $days . ' day(s).');
                    $alreadySent = $row['reminder_id'] !== null;
                    ?>
                    <div class="reminder-box <?= $expired ? 'expired' : '' ?>">
                        <div class="row-actions">
                            <div><strong>Member: <?= h($row['member_code']) ?> - <?= h($row['fullname']) ?></strong><span
                                    class="status-badge <?= $expired ? 'expired-badge' : 'warning-badge' ?>"><?= $expired ? 'Expired' : ($days === 0 ? 'Expires Today' : $days . ' Days Left') ?></span>
                            </div>
                            <span
                                class="status-badge <?= $alreadySent ? 'sent-badge' : 'pending-badge' ?>"><?= $alreadySent ? 'Sent' : 'Not Sent' ?></span>
                        </div>
                        <div class="reminder-meta">
                            Plan Type: <?= h($row['plan_type']) ?> | End Date: <?= h($row['end_date']) ?><br>
                            Email: <?= h($row['email'] ?: 'Not provided') ?><br>
                            <strong><?= h($expiryText) ?></strong>
                            <?php if ($alreadySent): ?><br>Sent at: <?= h($row['sent_at']) ?> | Email:
                                <?= h($row['email_status']) ?>         <?php endif; ?>
                        </div>
                        <form method="post" class="reminder-form">
                            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['reminder_csrf']) ?>">
                            <input type="hidden" name="action" value="send_one">
                            <input type="hidden" name="subscription_id" value="<?= (int) $row['subscription_id'] ?>">
                            <button type="submit" class="btn-send" <?= $alreadySent ? 'disabled' : '' ?>><?= $alreadySent ? 'Reminder Sent' : 'Send Reminder' ?></button>
                        </form>
                    </div>
                <?php endforeach; ?>
                <?= adminPaginationLinks($reminderPagination, 'expiry-reminders', 'Expiry reminder pages') ?>
                <form method="post" class="btn-container reminder-form">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['reminder_csrf']) ?>">
                    <input type="hidden" name="action" value="send_all">
                    <button type="submit" class="btn-send" <?= $unsentCount === 0 ? 'disabled' : '' ?>>Send All Reminders
                        (<?= $unsentCount ?>)</button>
                </form>
                <p class="small-note">Reminders are saved in the system and email delivery is attempted through Gmail SMTP.</p>
            <?php endif; ?>
        </div>
    </main>
<script>
        const reminderTheme = { background: '#1e1e1e', color: '#fff', confirmButtonColor: '#b8860b', cancelButtonColor: '#555555' };
        let reminderBusy = false;
        document.querySelectorAll('.reminder-form').forEach(form => {
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (reminderBusy || form.querySelector('button').disabled) return;
                reminderBusy = true;
                const all = form.elements.namedItem('action').value === 'send_all';
                const title = all ? 'Send All Reminders?' : 'Send Reminder?';
                const text = all ? 'Send in-system reminders to all eligible members who have not received one?' : 'Send an in-system membership expiry reminder to this member?';
                try {
                    const confirmed = window.Swal ? (await Swal.fire({ ...reminderTheme, title, text, icon: 'question', showCancelButton: true, confirmButtonText: 'Yes, Send', cancelButtonText: 'No, Cancel', allowOutsideClick: false })).isConfirmed : window.confirm(title + '\n' + text);
                    if (!confirmed) { reminderBusy = false; return; }
                    document.querySelectorAll('.reminder-form button').forEach(button => { button.dataset.wasDisabled = button.disabled ? '1' : '0'; button.disabled = true; });
                    HTMLFormElement.prototype.submit.call(form);
                } catch (err) { reminderBusy = false; alert('Unable to submit. Please refresh and try again.'); }
            });
        });
        window.addEventListener('pageshow', event => {
            if (event.persisted) {
                reminderBusy = false;
                document.querySelectorAll('.reminder-form button[data-was-disabled]').forEach(button => { button.disabled = button.dataset.wasDisabled === '1'; });
            }
        });
        const reminderError = <?= json_encode($error, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        const reminderNotice = <?= json_encode($notice, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        if (reminderError || reminderNotice) {
            const message = reminderError || reminderNotice;
            if (window.Swal) Swal.fire({ ...reminderTheme, icon: reminderError ? 'error' : (message.startsWith('No new') ? 'info' : 'success'), title: reminderError ? 'Error' : (message.startsWith('No new') ? 'Information' : 'Successful!'), text: message });
            else alert(message);
        }
    </script>
</body>

</html>