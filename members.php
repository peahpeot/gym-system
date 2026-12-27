<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

include("connection.php");

// Admin authorization and CSRF protection
if (strtolower(trim($_SESSION['role'] ?? '')) !== 'admin') {
    http_response_code(403);
    exit('Access denied.');
}
require_once __DIR__ . '/subscription_status.php';
refreshSubscriptionStatuses($conn);
$today = date('Y-m-d');

$_SESSION['members_csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['members_csrf'];

// DELETE MEMBER (POST only)
// A member can be deleted only when nothing else refers to them. Their own login account
// (role 'member', not shared with another member) is deleted together with them.
if (isset($_POST['delete_member'])) {
    $inTransaction = false;
    try {
        if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Invalid request. Please refresh the page.');
        }
        $id = filter_var($_POST['delete_member'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id)
            throw new RuntimeException('Invalid member ID.');
        $conn->begin_transaction();
        $inTransaction = true;
        $stmt = $conn->prepare('SELECT user_id FROM members WHERE id = ? FOR UPDATE');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $member = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$member)
            throw new RuntimeException('Member not found.');
        // Keep historical records: any related row blocks the deletion.
        foreach (['subscriptions', 'payments', 'attendance', 'payment_requests', 'stripe_payments', 'stripe_payment_reviews', 'subscription_requests', 'reminders', 'student_verifications', 'equipment_reports'] as $table) {
            $stmt = $conn->prepare("SELECT 1 FROM `$table` WHERE member_id = ? LIMIT 1");
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->store_result();
            $exists = $stmt->num_rows > 0;
            $stmt->close();
            if ($exists)
                throw new RuntimeException('This member has subscriptions, payments or other related records and cannot be deleted.');
        }
        $userId = (int) ($member['user_id'] ?? 0);
        if ($userId > 0) {
            // Only a member's own account may go: never an admin/owner account or one shared by another member row.
            $stmt = $conn->prepare("SELECT role, (SELECT COUNT(*) FROM members WHERE user_id = ? AND id <> ?) AS other_members FROM users WHERE id = ? FOR UPDATE");
            $stmt->bind_param('iii', $userId, $id, $userId);
            $stmt->execute();
            $account = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($account && (strtolower(trim((string) $account['role'])) !== 'member' || (int) $account['other_members'] > 0))
                throw new RuntimeException('This member is linked to a login account that cannot be deleted here.');
        }
        $stmt = $conn->prepare('DELETE FROM members WHERE id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        if ($stmt->affected_rows !== 1)
            throw new RuntimeException('Member could not be deleted.');
        $stmt->close();
        $deletedAccount = false;
        if ($userId > 0) {
            $stmt = $conn->prepare("DELETE FROM users WHERE id = ? AND role = 'member'");
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $deletedAccount = $stmt->affected_rows === 1;
            $stmt->close();
        }
        $conn->commit();
        $inTransaction = false;
        $_SESSION['member_delete_success'] = $deletedAccount
            ? 'Member and their login account deleted successfully.'
            : 'Member deleted successfully.';
    } catch (Throwable $e) {
        if ($inTransaction)
            $conn->rollback();
        error_log('Delete member: ' . $e->getMessage());
        $_SESSION['member_delete_error'] = get_class($e) === RuntimeException::class ? $e->getMessage() : 'Unable to delete member. Please try again.';
    }
    header('Location: members.php');
    exit();
}
$deleteError = $_SESSION['member_delete_error'] ?? '';
$deleteSuccess = $_SESSION['member_delete_success'] ?? '';
unset($_SESSION['member_delete_error'], $_SESSION['member_delete_success']);

// ADD MEMBER
// New members log in with their email and this password, then change it in My Profile.
const DEFAULT_MEMBER_PASSWORD = 'abc123';
$error = '';
$success = $_SESSION['member_add_success'] ?? '';
unset($_SESSION['member_add_success']);
$name = $nric = $gender = $phone = $email = '';

if (isset($_POST['add'])) {
    $name = trim($_POST['fullname'] ?? '');
    $nric = trim($_POST['nric'] ?? '');
    $gender = trim($_POST['gender'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));

    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $error = 'Invalid request. Please refresh the page.';
    } elseif ($name === '' || strlen($name) > 100) {
        $error = 'Please enter a valid full name (maximum 100 bytes).';
    } elseif (!preg_match('/^[0-9]{12}$/D', $nric)) {
        $error = 'NRIC must contain exactly 12 digits.';
    } elseif (!in_array($gender, ['Male', 'Female'], true)) {
        $error = 'Please select a valid gender.';
    } elseif (!preg_match('/^(?:01[0-9]{8,9}|\+601[0-9]{8,9})$/D', $phone)) {
        $error = 'Please enter a valid Malaysian mobile number without spaces or dashes.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
        $error = 'Please enter a valid email address.';
    } else {
        $inTransaction = false;
        try {
            $conn->begin_transaction();
            $inTransaction = true;
            foreach (['members', 'users'] as $table) {
                $stmt = $conn->prepare("SELECT id FROM $table WHERE email = ? OR nric = ? LIMIT 1");
                $stmt->bind_param('ss', $email, $nric);
                $stmt->execute();
                $stmt->store_result();
                $duplicate = $stmt->num_rows > 0;
                $stmt->close();
                if ($duplicate) {
                    $error = 'Email or NRIC is already registered.';
                    break;
                }
            }
            if ($error === '') {
                // Create the member's login account (same as signup.php) with the default password, stored hashed.
                $defaultPasswordHash = password_hash(DEFAULT_MEMBER_PASSWORD, PASSWORD_DEFAULT);
                $stmt = $conn->prepare("INSERT INTO users (fullname, email, nric, phone, gender, password, role) VALUES (?, ?, ?, ?, ?, ?, 'member')");
                $stmt->bind_param('ssssss', $name, $email, $nric, $phone, $gender, $defaultPasswordHash);
                $stmt->execute();
                $userId = $conn->insert_id;
                $stmt->close();

                $stmt = $conn->prepare("INSERT INTO members (user_id, fullname, nric, gender, phone, email, membership_category) VALUES (?, ?, ?, ?, ?, ?, 'General')");
                $stmt->bind_param('isssss', $userId, $name, $nric, $gender, $phone, $email);
                $stmt->execute();
                $memberId = $conn->insert_id;
                $stmt->close();
                $memberCode = 'UPG' . str_pad((string) $memberId, 3, '0', STR_PAD_LEFT);
                $stmt = $conn->prepare('UPDATE members SET member_code = ? WHERE id = ?');
                $stmt->bind_param('si', $memberCode, $memberId);
                $stmt->execute();
                $stmt->close();
                $conn->commit();
                $inTransaction = false;
                $_SESSION['member_add_success'] = 'Member added successfully. A login account was created with the default password ' . DEFAULT_MEMBER_PASSWORD . '.';
                header('Location: members.php');
                exit();
            }
            $conn->rollback();
            $inTransaction = false;
        } catch (Throwable $e) {
            if ($inTransaction)
                $conn->rollback();
            error_log('Add member: ' . $e->getMessage());
            $error = 'Unable to add member. Please try again.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Unique Plus Gym - Member Management</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">

    <link rel="stylesheet" href="assets/css/admin.css">
</head>

<body class="admin-members-page">

    <?php require_once __DIR__ . '/components/admin_sidebar.php'; ?>

    <main class="main">
        <?php $pageTitle = 'Member Management'; require_once __DIR__ . '/components/admin_header.php'; ?>
<?php if (!empty($error)): ?>
            <div class="notice"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>
        <?php if ($deleteError !== ''): ?>
            <!-- Fallback only: shown by the script below when the SweetAlert popup is unavailable. -->
            <div class="notice" id="memberDeleteErrorNotice" role="alert" hidden><?php echo htmlspecialchars($deleteError, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>
        <?php $successNotice = $deleteError === '' && $error === '' ? ($deleteSuccess ?: $success) : ''; ?>
        <?php if ($successNotice !== ''): ?>
            <!-- Fallback only: shown by the script below when the SweetAlert popup is unavailable. -->
            <div class="notice notice-success" id="memberSuccessNotice" role="status" hidden><?php echo htmlspecialchars($successNotice, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <section class="card">
            <h3>Add Member</h3>
            <p style="margin-top:-8px; color:#555; font-size:14px;">New members are registered as General. Student
                pricing is available only after admin verification and approval. A login account is created automatically:
                the member signs in with their email and the default password <strong>abc123</strong>, then changes it in My Profile.</p>

            <form method="POST" class="member-form" id="addMemberForm">
                <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($csrf); ?>">
                <input type="hidden" name="add" value="1">
                <input type="text" name="fullname" placeholder="Full Name" maxlength="100"
                    value="<?php echo htmlspecialchars($name, ENT_QUOTES); ?>" required>
                <input type="text" name="nric" placeholder="NRIC (12 digits)" inputmode="numeric" maxlength="12"
                    pattern="[0-9]{12}" title="Enter exactly 12 digits"
                    value="<?php echo htmlspecialchars($nric, ENT_QUOTES); ?>" required>

                <select name="gender" required>
                    <option value="">Select Gender</option>
                    <option value="Male" <?php echo $gender === 'Male' ? 'selected' : ''; ?>>Male</option>
                    <option value="Female" <?php echo $gender === 'Female' ? 'selected' : ''; ?>>Female</option>
                </select>

                <input type="text" name="phone" placeholder="Phone Number (e.g., 0123456789)" inputmode="tel"
                    maxlength="13" pattern="(01[0-9]{8,9}|[+]601[0-9]{8,9})"
                    title="Enter a Malaysian mobile number without spaces or dashes"
                    value="<?php echo htmlspecialchars($phone, ENT_QUOTES); ?>" required>
                <input type="email" name="email" placeholder="Email Address" maxlength="100"
                    value="<?php echo htmlspecialchars($email, ENT_QUOTES); ?>" required>

                <div class="btn-container">
                    <button type="submit" class="btn-submit">Add Member</button>
                </div>
            </form>
        </section>

        <section class="card">
            <div class="list-header-wrapper">
                <h3>Member List</h3>

                <div class="search-wrapper">
                    <input type="text" id="memberSearchInput" class="search-input-field" placeholder="Search members..."
                        oninput="liveSearchMembers()">
                </div>
            </div>

            <div class="table-wrap">
                <table id="memberTable" data-admin-paginate data-pagination-label="Member list pages">
                    <thead>
                        <tr>
                            <th>Member Code</th>
                            <th>Name</th>
                            <th>NRIC</th>
                            <th>Gender</th>
                            <th>Phone</th>
                            <th>Email</th>
                            <th>Membership Category</th>
                            <th>Current Plan</th>
                            <th>Membership Status</th>
                            <th>Expiry Date</th>
                            <th>Upcoming Subscription</th>
                            <th style="text-align:center;">Action</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php
                        $listStmt = $conn->prepare("SELECT m.*, s.plan_type AS current_plan, s.status AS current_status,
                            s.end_date AS current_end, u.plan_type AS upcoming_plan, u.start_date AS upcoming_start,
                            EXISTS (SELECT 1 FROM subscription_requests r JOIN payments p ON p.id = r.payment_id
                                AND p.member_id = m.id AND p.subscription_id = u.id
                                AND p.plan_type = u.plan_type AND p.amount = r.amount AND p.payment_type = 'Member'
                                WHERE r.member_id = m.id AND r.new_subscription_id = u.id
                                AND r.requested_plan = u.plan_type AND r.status = 'Scheduled') AS upcoming_paid,
                            EXISTS (SELECT 1 FROM subscriptions pp WHERE pp.member_id = m.id
                                AND pp.status = 'Pending Payment') AS has_pending_payment
                            FROM members m
                            LEFT JOIN subscriptions s ON s.id = (SELECT x.id FROM subscriptions x
                                WHERE x.member_id = m.id AND x.start_date <= ? AND x.end_date >= x.start_date
                                AND x.status IN ('Active','Expired')
                                ORDER BY CASE WHEN x.end_date >= ? THEN 0 ELSE 1 END, x.end_date DESC, x.id DESC LIMIT 1)
                            LEFT JOIN subscriptions u ON u.id = (SELECT y.id FROM subscriptions y
                                WHERE y.member_id = m.id AND y.start_date > ? AND y.end_date >= y.start_date
                                AND y.status = 'Scheduled' ORDER BY y.start_date, y.id LIMIT 1)
                            ORDER BY m.id DESC");
                        $listStmt->bind_param('sss', $today, $today, $today);
                        $listStmt->execute();
                        $result = $listStmt->get_result();

                        while ($row = mysqli_fetch_assoc($result)):
                            ?>
                            <tr>
                                <td><?php echo htmlspecialchars($row['member_code'] ?? ''); ?></td>
                                <td><?php echo htmlspecialchars($row['fullname'] ?? ''); ?></td>
                                <td><?php echo htmlspecialchars($row['nric'] ?? ''); ?></td>
                                <td><?php echo htmlspecialchars($row['gender'] ?? ''); ?></td>
                                <td><?php echo htmlspecialchars($row['phone'] ?? ''); ?></td>
                                <td><?php echo htmlspecialchars($row['email'] ?? ''); ?></td>
                                <td><span
                                        class="category-badge <?php echo ($row['membership_category'] ?? 'General') === 'Student' ? 'category-student' : 'category-general'; ?>"><?php echo htmlspecialchars($row['membership_category'] ?? 'General'); ?></span>
                                </td>
                                <td><?= htmlspecialchars($row['current_plan'] ?? 'No Plan') ?></td>
                                <td><span class="category-badge" style="<?= ($row['current_status'] ?? '') === 'Active' ? 'background:#e3f5e8;color:#26834b' : (($row['current_status'] ?? '') === 'Expired' ? 'background:#ffdede;color:#b02a20' : (!$row['current_status'] && !$row['upcoming_plan'] && $row['has_pending_payment'] ? 'background:#fdf0d2;color:#8a5a00' : 'background:#eee;color:#555')) ?>"><?= htmlspecialchars($row['current_status'] ?? ($row['upcoming_plan'] ? ($row['upcoming_paid'] ? 'Scheduled' : 'Requires review') : ($row['has_pending_payment'] ? 'Pending Payment' : 'No Subscription'))) ?></span></td>
                                <td><?= $row['current_end'] ? htmlspecialchars(date('d M Y', strtotime($row['current_end']))) : '—' ?></td>
                                <td><?php if ($row['upcoming_plan']): ?>
                                    <?= htmlspecialchars($row['upcoming_plan']) ?><br>
                                    <small><?= htmlspecialchars(date('d M Y', strtotime($row['upcoming_start']))) ?> · <?= $row['upcoming_paid'] ? 'Paid' : 'Requires review' ?></small>
                                    <?php else: ?>—<?php endif; ?></td>
                                <td style="text-align:center;">
                                    <a class="action-btn edit" href="edit_member.php?id=<?php echo (int) $row['id']; ?>">
                                        Edit
                                    </a>

                                    <form method="POST" class="delete-member-form" style="display:inline;">
                                        <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($csrf); ?>">
                                        <input type="hidden" name="delete_member" value="<?php echo (int) $row['id']; ?>">
                                        <button type="submit" class="action-btn delete"
                                            style="border:0;cursor:pointer;font-family:inherit;">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endwhile; $listStmt->close(); ?>
                    </tbody>
                </table>
            </div>
        </section>

    </main>
    <script>
        window.memberPageMessages = {
            deleteError: <?php echo json_encode($deleteError, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            deleteSuccess: <?php echo json_encode($deleteSuccess, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            addError: <?php echo json_encode($error, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            addSuccess: <?php echo json_encode($success, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
        };
    </script>
    <script src="assets/js/admin-pagination.js"></script>
    <script>
        // Live search across every member (all pages); pagination then shows 10 matches per page.
        function liveSearchMembers() {
            const keyword = document.getElementById('memberSearchInput').value.trim().toLowerCase();
            document.querySelectorAll('#memberTable tbody tr').forEach(row => {
                row.dataset.match = row.textContent.toLowerCase().includes(keyword) ? '1' : '0';
            });
            window.AdminPagination?.refresh('#memberTable', { reset: true });
        }
    </script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        // SweetAlert popups for Add/Delete Member (same theme as the other admin pages).
        (function () {
            const theme = { background: '#1e1e1e', color: '#fff', confirmButtonColor: '#b8860b', cancelButtonColor: '#555' };
            async function ask(title, text, yes) {
                if (!window.Swal) return window.confirm(title + '\n' + text);
                return (await Swal.fire({ ...theme, title, text, icon: 'question', showCancelButton: true, confirmButtonText: yes, cancelButtonText: 'No, Cancel', allowOutsideClick: false })).isConfirmed;
            }

            // Confirm before deleting; delegated so it works for rows on every pagination page.
            let busy = false;
            document.addEventListener('submit', async e => {
                const form = e.target.closest('.delete-member-form');
                if (!form) return;
                e.preventDefault();
                if (busy) return;
                const cells = form.closest('tr')?.cells;
                const code = cells?.[0]?.textContent.trim() || '';
                const name = cells?.[1]?.textContent.trim() || '';
                const who = [code, name].filter(Boolean).join(' - ') || 'this member';
                busy = true;
                try {
                    if (await ask('Delete Member?', 'Are you sure you want to delete ' + who + ' and their login account? This action cannot be undone.', 'Yes, Delete')) {
                        document.querySelectorAll('.delete-member-form button').forEach(b => b.disabled = true);
                        HTMLFormElement.prototype.submit.call(form);
                    }
                } finally {
                    busy = false;
                }
            });

            // Result popups for the messages set by the server after Add/Delete.
            const m = window.memberPageMessages || {};
            const error = m.deleteError || m.addError;
            const success = m.deleteSuccess || m.addSuccess;
            if (window.Swal && (error || success)) {
                Swal.fire({ ...theme, title: error ? 'Error' : 'Successful!', text: error || success, icon: error ? 'error' : 'success' });
            } else if (error || success) {
                // SweetAlert (CDN) did not load: show the matching notice instead.
                // (Add Member errors already have a visible red notice.)
                const notice = document.getElementById(m.deleteError ? 'memberDeleteErrorNotice' : (!error ? 'memberSuccessNotice' : ''));
                if (notice) notice.hidden = false;
            }
        })();
    </script>

</body>

</html>