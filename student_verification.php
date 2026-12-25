<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/components/admin_pagination.php';

// Only administrative accounts may review student identification.
$uid = (int) $_SESSION['user_id'];
$role = strtolower(trim((string) ($_SESSION['role'] ?? '')));
if ($role === '') {
    $rs = mysqli_prepare($conn, 'SELECT role FROM users WHERE id = ? LIMIT 1');
    mysqli_stmt_bind_param($rs, 'i', $uid);
    mysqli_stmt_execute($rs);
    $record = mysqli_fetch_assoc(mysqli_stmt_get_result($rs));
    $role = strtolower(trim((string) ($record['role'] ?? '')));
}
if (!in_array($role, ['admin', 'owner'], true)) {
    http_response_code(403);
    exit('Access denied.');
}

if (empty($_SESSION['student_verification_csrf']))
    $_SESSION['student_verification_csrf'] = bin2hex(random_bytes(32));
$notice = $_SESSION['verification_notice'] ?? '';
unset($_SESSION['verification_notice']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['student_verification_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $error = 'Invalid request. Refresh the page and try again.';
    } else {
        $requestId = filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT);
        $action = (string) ($_POST['action'] ?? '');
        $reason = trim((string) ($_POST['rejection_reason'] ?? ''));
        if (!$requestId || $requestId < 1 || !in_array($action, ['approve', 'reject'], true)) {
            $error = 'Invalid verification request.';
        } elseif ($action === 'reject' && mb_strlen($reason) > 500) {
            $error = 'Rejection reason must be 500 characters or less.';
        } else {
            try {
                mysqli_begin_transaction($conn);
                $stmt = mysqli_prepare($conn, "SELECT member_id FROM student_verifications WHERE id = ? AND status = 'Pending' FOR UPDATE");
                mysqli_stmt_bind_param($stmt, 'i', $requestId);
                mysqli_stmt_execute($stmt);
                $request = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                if (!$request)
                    throw new RuntimeException('This request has already been reviewed or does not exist.');
                $memberId = (int) $request['member_id'];
                if ($action === 'approve') {
                    $stmt = mysqli_prepare($conn, "UPDATE members SET membership_category = 'Student' WHERE id = ?");
                    mysqli_stmt_bind_param($stmt, 'i', $memberId);
                    mysqli_stmt_execute($stmt);
                    if (mysqli_stmt_affected_rows($stmt) === 0) {
                        $check = mysqli_prepare($conn, 'SELECT id FROM members WHERE id = ?');
                        mysqli_stmt_bind_param($check, 'i', $memberId);
                        mysqli_stmt_execute($check);
                        if (!mysqli_fetch_assoc(mysqli_stmt_get_result($check)))
                            throw new RuntimeException('Member no longer exists.');
                    }
                    $stmt = mysqli_prepare($conn, "UPDATE student_verifications SET status = 'Approved', reviewed_at = NOW(), reviewed_by = ?, rejection_reason = NULL WHERE id = ?");
                    mysqli_stmt_bind_param($stmt, 'ii', $uid, $requestId);
                } else {
                    $stmt = mysqli_prepare($conn, "UPDATE student_verifications SET status = 'Rejected', reviewed_at = NOW(), reviewed_by = ?, rejection_reason = ? WHERE id = ?");
                    mysqli_stmt_bind_param($stmt, 'isi', $uid, $reason, $requestId);
                }
                mysqli_stmt_execute($stmt);
                mysqli_commit($conn);
                $_SESSION['verification_notice'] = $action === 'approve' ? 'Student application approved successfully.' : 'Student application rejected.';
                header('Location: student_verification.php');
                exit;
            } catch (Throwable $e) {
                mysqli_rollback($conn);
                $error = $e instanceof RuntimeException ? $e->getMessage() : 'Unable to update the application. Check the database connection.';
            }
        }
    }
}

$countResult = mysqli_query($conn, "SELECT COUNT(*) AS total FROM student_verifications");
$verificationPagination = adminPagination($countResult ? (int) mysqli_fetch_assoc($countResult)['total'] : 0, 'page');
$sql = "SELECT sv.id, sv.member_id, sv.proof_filename, sv.proof_original_name, sv.status,
               sv.submitted_at, sv.reviewed_at, sv.rejection_reason,
               m.member_code, m.fullname, m.email, m.membership_category
        FROM student_verifications sv
        LEFT JOIN members m ON m.id = sv.member_id
        ORDER BY FIELD(sv.status, 'Pending', 'Approved', 'Rejected'), sv.submitted_at DESC, sv.id DESC
        LIMIT {$verificationPagination['per_page']} OFFSET {$verificationPagination['offset']}";
$requests = mysqli_query($conn, $sql);
if (!$requests)
    $error = 'Unable to load applications. Check the student_verifications table.';
function h($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Unique Plus Gym - Student Verification</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link rel="stylesheet" href="assets/css/admin.css">

</head>

<body class="admin-student-verification-page">
    <?php require_once __DIR__ . '/components/admin_sidebar.php'; ?>
    <main class="main">
        <?php $pageTitle = 'Student Verification'; require_once __DIR__ . '/components/admin_header.php'; ?>
        <?php if ($notice): ?>
            <div class="notice"><?= h($notice) ?></div><?php endif; ?>
        <?php if ($error): ?>
            <div class="notice error"><?= h($error) ?></div><?php endif; ?>
        <section class="card" id="student-applications">
            <h3>Student Membership Applications</h3>
            <p class="subtext">Review student ID proof before approving discounted Student membership.</p>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Member Code</th>
                            <th>Member Name</th>
                            <th>Email</th>
                            <th>Submitted</th>
                            <th>Proof</th>
                            <th>Status</th>
                            <th>Action / Review</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($requests && mysqli_num_rows($requests) > 0):
                            while ($row = mysqli_fetch_assoc($requests)): ?>
                                <tr>
                                    <td><?= h($row['member_code'] ?: '—') ?></td>
                                    <td><?= h($row['fullname'] ?: 'Member deleted') ?></td>
                                    <td><?= h($row['email'] ?: '—') ?></td>
                                    <td><?= h($row['submitted_at']) ?></td>
                                    <td><a class="btn btn-view" href="view_student_proof.php?id=<?= (int) $row['id'] ?>"
                                            target="_blank" rel="noopener">View Student ID</a></td>
                                    <td><span
                                            class="badge <?= h(strtolower($row['status'])) ?>"><?= h($row['status']) ?></span><?php if ($row['reviewed_at']): ?>
                                            <div class="muted">Reviewed: <?= h($row['reviewed_at']) ?></div>
                                        <?php endif; ?>         <?php if ($row['rejection_reason']): ?>
                                            <div class="muted">Reason: <?= h($row['rejection_reason']) ?></div><?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($row['status'] === 'Pending' && $row['fullname']): ?>
                                            <div class="actions">
                                                <form method="post" class="verification-form">
                                                    <input type="hidden" name="csrf"
                                                        value="<?= h($_SESSION['student_verification_csrf']) ?>"><input
                                                        type="hidden" name="request_id" value="<?= (int) $row['id'] ?>"><input
                                                        type="hidden" name="action" value="approve"><button class="btn btn-approve"
                                                        type="submit">Approve</button>
                                                </form>
                                                <form method="post" class="verification-form">
                                                    <input type="hidden" name="csrf"
                                                        value="<?= h($_SESSION['student_verification_csrf']) ?>"><input
                                                        type="hidden" name="request_id" value="<?= (int) $row['id'] ?>"><input
                                                        type="hidden" name="action" value="reject"><input class="reject-reason"
                                                        type="text" name="rejection_reason" maxlength="500"
                                                        placeholder="Reason (optional)"><button class="btn btn-reject"
                                                        type="submit">Reject</button>
                                                </form>
                                            </div>
                                        <?php else: ?>—<?php endif; ?>
                                    </td>
                                </tr>
                            <?php endwhile; else: ?>
                            <tr>
                                <td colspan="7" class="empty">No student verification applications yet.</td>
                            </tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= adminPaginationLinks($verificationPagination, 'student-applications', 'Student application pages') ?>
        </section>
    </main>
    <script>
        const popupTheme = {
            background: '#1e1e1e', color: '#ffffff',
            confirmButtonColor: '#b8860b', cancelButtonColor: '#555555'
        };
        let submitting = false;
        document.querySelectorAll('.verification-form').forEach(form => {
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (submitting || !form.reportValidity()) return;
                const approve = form.elements.namedItem('action').value === 'approve';
                const reason = form.elements.rejection_reason;
                if (reason && reason.value.trim().length > 500) {
                    if (window.Swal) await Swal.fire({ ...popupTheme, icon: 'error', title: 'Invalid reason', text: 'Rejection reason must be 500 characters or less.' });
                    else alert('Rejection reason must be 500 characters or less.');
                    return;
                }
                submitting = true;
                const title = approve ? 'Approve Student Application?' : 'Reject Student Application?';
                const message = approve
                    ? 'Confirm that the student ID has been verified. Membership category will become Student.'
                    : 'Are you sure you want to reject this student application?';
                const confirmed = window.Swal
                    ? (await Swal.fire({
                        ...popupTheme, icon: 'question', title, text: message,
                        showCancelButton: true, confirmButtonText: approve ? 'Yes, Approve' : 'Yes, Reject',
                        cancelButtonText: 'No, Cancel', allowOutsideClick: false
                    })).isConfirmed
                    : window.confirm(message);
                if (!confirmed) { submitting = false; return; }
                document.querySelectorAll('.verification-form button').forEach(button => button.disabled = true);
                HTMLFormElement.prototype.submit.call(form);
            });
        });
        window.addEventListener('pageshow', event => {
            if (event.persisted) {
                submitting = false;
                document.querySelectorAll('.verification-form button').forEach(button => button.disabled = false);
            }
        });
        const errorMessage = <?= json_encode($error, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        const successMessage = <?= json_encode($notice, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        if (errorMessage || successMessage) {
            if (window.Swal) Swal.fire({
                ...popupTheme, icon: errorMessage ? 'error' : 'success',
                title: errorMessage ? 'Unable to Complete' : 'Successful!', text: errorMessage || successMessage
            });
            else alert(errorMessage || successMessage);
        }
    </script>
</body>

</html>