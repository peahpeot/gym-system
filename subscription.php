<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

if (strtolower(trim($_SESSION['role'] ?? '')) !== 'admin') {
    http_response_code(403);
    exit('Access denied.');
}
include("connection.php");
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Use Malaysia local date for newly created subscriptions.
date_default_timezone_set("Asia/Kuala_Lumpur");

// Centralized subscription lifecycle (outside any existing transaction).
require_once __DIR__ . '/subscription_status.php';
require_once __DIR__ . '/components/admin_pagination.php';
refreshSubscriptionStatuses($conn);

// Subscription plans are managed in subscription_plans.
// Existing subscriptions retain their saved amount and plan name as historical records.
function subscriptionEndDate(string $start, int $months): string
{
    if ($months < 1 || $months > 120) {
        throw new InvalidArgumentException('Plan duration must be between 1 and 120 months.');
    }
    $date = new DateTimeImmutable($start);
    $target = $date->modify('first day of this month')->modify("+{$months} months");
    return $target->setDate(
        (int)$target->format('Y'),
        (int)$target->format('m'),
        min((int)$date->format('j'), (int)$target->format('t'))
    )->format('Y-m-d');
}

function getSubscriptionPlan(mysqli $conn, int $planId, bool $activeOnly = true): ?array
{
    $sql = 'SELECT id, plan_name, duration_months, general_price, student_price, is_active
            FROM subscription_plans WHERE id = ?' . ($activeOnly ? ' AND is_active = 1' : '') . ' LIMIT 1';
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $planId);
    $stmt->execute();
    $plan = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $plan ?: null;
}

function memberPriceForPlan(mysqli $conn, int $memberId, array $plan): float
{
    $stmt = $conn->prepare('SELECT membership_category FROM members WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $memberId);
    $stmt->execute();
    $member = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$member) {
        throw new RuntimeException('Member not found.');
    }
    return (float)(($member['membership_category'] ?? 'General') === 'Student'
        ? $plan['student_price'] : $plan['general_price']);
}

if (empty($_SESSION['subscription_csrf'])) {
    $_SESSION['subscription_csrf'] = bin2hex(random_bytes(32));
}
$error_message = '';
$success_message = $_SESSION['subscription_success'] ?? '';
unset($_SESSION['subscription_success']);

// Add, edit, activate and deactivate subscription plans.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['plan_action'])) {
    if (!hash_equals($_SESSION['subscription_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error_message = 'Invalid request. Please refresh and try again.';
    } else {
        $planAction = (string)$_POST['plan_action'];
        try {
            if ($planAction === 'save') {
                $planId = filter_var($_POST['plan_id'] ?? 0, FILTER_VALIDATE_INT);
                $planName = trim((string)($_POST['plan_name'] ?? ''));
                $duration = filter_var($_POST['duration_months'] ?? null, FILTER_VALIDATE_INT);
                $generalPrice = filter_var($_POST['general_price'] ?? null, FILTER_VALIDATE_FLOAT);
                $studentPrice = filter_var($_POST['student_price'] ?? null, FILTER_VALIDATE_FLOAT);

                if ($planName === '' || strlen($planName) > 30) {
                    throw new InvalidArgumentException('Plan name is required (maximum 30 characters, to remain compatible with payment records).');
                }
                if (!$duration || $duration < 1 || $duration > 120) {
                    throw new InvalidArgumentException('Duration must be between 1 and 120 months.');
                }
                if ($generalPrice === false || $studentPrice === false ||
                    $generalPrice <= 0 || $studentPrice <= 0 ||
                    $generalPrice > 99999999.99 || $studentPrice > 99999999.99) {
                    throw new InvalidArgumentException('Enter valid General and Student prices greater than RM0.');
                }

                $stmt = $conn->prepare('SELECT id FROM subscription_plans WHERE LOWER(plan_name)=LOWER(?) AND id<>? LIMIT 1');
                $stmt->bind_param('si', $planName, $planId);
                $stmt->execute();
                $duplicate = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($duplicate) {
                    throw new InvalidArgumentException('A subscription plan with this name already exists.');
                }

                if ($planId > 0) {
                    $stmt = $conn->prepare('UPDATE subscription_plans SET plan_name=?, duration_months=?, general_price=?, student_price=?, updated_at=NOW() WHERE id=?');
                    $stmt->bind_param('siddi', $planName, $duration, $generalPrice, $studentPrice, $planId);
                    $stmt->execute();
                    if ($stmt->affected_rows < 0) {
                        throw new RuntimeException('Unable to update subscription plan.');
                    }
                    $stmt->close();
                    $_SESSION['subscription_success'] = 'Subscription plan updated successfully. Existing subscription records and payments keep their saved amounts.';
                } else {
                    $stmt = $conn->prepare('INSERT INTO subscription_plans (plan_name, duration_months, general_price, student_price, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 1, NOW(), NOW())');
                    $stmt->bind_param('sidd', $planName, $duration, $generalPrice, $studentPrice);
                    $stmt->execute();
                    $stmt->close();
                    $_SESSION['subscription_success'] = 'New subscription plan added successfully.';
                }
                header('Location: subscription.php');
                exit();
            } elseif ($planAction === 'toggle') {
                $planId = filter_var($_POST['plan_id'] ?? null, FILTER_VALIDATE_INT);
                $newStatus = filter_var($_POST['new_status'] ?? null, FILTER_VALIDATE_INT);
                if (!$planId || !in_array($newStatus, [0, 1], true)) {
                    throw new InvalidArgumentException('Invalid subscription plan action.');
                }
                $stmt = $conn->prepare('UPDATE subscription_plans SET is_active=?, updated_at=NOW() WHERE id=?');
                $stmt->bind_param('ii', $newStatus, $planId);
                $stmt->execute();
                if ($stmt->affected_rows === 0) {
                    $check = getSubscriptionPlan($conn, $planId, false);
                    if (!$check) {
                        $stmt->close();
                        throw new RuntimeException('Subscription plan not found.');
                    }
                }
                $stmt->close();
                $_SESSION['subscription_success'] = $newStatus === 1
                    ? 'Subscription plan activated successfully.'
                    : 'Subscription plan deactivated. Existing memberships and payment history are unchanged.';
                header('Location: subscription.php');
                exit();
            } else {
                throw new InvalidArgumentException('Invalid subscription plan action.');
            }
        } catch (Throwable $e) {
            error_log('Subscription plan management: ' . $e->getMessage());
            $error_message = $e instanceof mysqli_sql_exception
                ? 'Unable to save subscription plan. Please check the database and try again.'
                : $e->getMessage();
        }
    }
}

// Approve / reject by POST only, to avoid accidental changes via links.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_action'])) {
    if (!hash_equals($_SESSION['subscription_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $error_message = 'Invalid request. Please refresh and try again.';
    } else {
        $requestId = filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT);
        $action = (string) ($_POST['request_action'] ?? '');
        if (!$requestId || $requestId < 1 || !in_array($action, ['approve', 'reject'], true)) {
            $error_message = 'Invalid request.';
        } else {
            try {
                $conn->begin_transaction();
                $stmt = $conn->prepare('SELECT * FROM subscription_requests WHERE id = ? FOR UPDATE');
                $stmt->bind_param('i', $requestId);
                $stmt->execute();
                $req = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$req || $req['status'] !== 'Pending')
                    throw new RuntimeException('Request already processed or not found.');

                if ($action === 'approve') {
                    $memberId = (int) $req['member_id'];
                    $planId = (int)($req['plan_id'] ?? 0);
                    $planRow = $planId > 0 ? getSubscriptionPlan($conn, $planId, false) : null;
                    if (!$planRow) {
                        $legacyName = (string)$req['requested_plan'];
                        $stmt = $conn->prepare('SELECT id, plan_name, duration_months, general_price, student_price, is_active FROM subscription_plans WHERE plan_name=? LIMIT 1');
                        $stmt->bind_param('s', $legacyName);
                        $stmt->execute();
                        $planRow = $stmt->get_result()->fetch_assoc() ?: null;
                        $stmt->close();
                    }
                    if (!$planRow) {
                        throw new RuntimeException('The requested plan is no longer available in Plan Management.');
                    }
                    $planId = (int)$planRow['id'];
                    $amount = memberPriceForPlan($conn, $memberId, $planRow);
                    $adminId = (int) $_SESSION['user_id'];
                    // Approval authorizes payment only; no subscription or payment is created.
                    $stmt = $conn->prepare("UPDATE subscription_requests SET plan_id=?, requested_plan=?, status='Awaiting Payment', amount=?, approved_at=NOW(), approved_by=? WHERE id=? AND status='Pending'");
                    $stmt->bind_param('isdii', $planId, $planRow['plan_name'], $amount, $adminId, $requestId);
                } else {
                    $stmt = $conn->prepare("UPDATE subscription_requests SET status='Rejected' WHERE id=? AND status='Pending'");
                    $stmt->bind_param('i', $requestId);
                }
                $stmt->execute();
                $stmt->close();
                $conn->commit();
                $_SESSION['subscription_success'] = $action === 'approve' ? 'Plan change request approved. Awaiting member payment.' : 'Plan change request rejected successfully.';
                header('Location: subscription.php');
                exit();
            } catch (Throwable $e) {
                $conn->rollback();
                error_log('Subscription request: ' . $e->getMessage());
                $error_message = $e instanceof mysqli_sql_exception ? 'Unable to process request. Please try again.' : $e->getMessage();
            }
        }
    }
}

// Add subscription with price calculated from verified member category.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add'])) {
    if (!hash_equals($_SESSION['subscription_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $error_message = 'Invalid request. Please refresh and try again.';
    } else {
        try {
            $memberId = filter_var($_POST['member_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$memberId || $memberId < 1)
                throw new InvalidArgumentException('Please select a member.');
            $planId = filter_var($_POST['plan_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$planId || $planId < 1) {
                throw new InvalidArgumentException('Please select an active subscription plan.');
            }
            $conn->begin_transaction();
            $planLock = $conn->prepare('SELECT id, plan_name, duration_months, general_price, student_price, is_active FROM subscription_plans WHERE id=? FOR UPDATE');
            $planLock->bind_param('i', $planId);
            $planLock->execute();
            $planRow = $planLock->get_result()->fetch_assoc();
            $planLock->close();
            if (!$planRow || (int)$planRow['is_active'] !== 1) {
                throw new InvalidArgumentException('This subscription plan is unavailable or inactive.');
            }
            $plan = (string)$planRow['plan_name'];
            $stmt = $conn->prepare('SELECT id FROM members WHERE id=? FOR UPDATE');
            $stmt->bind_param('i', $memberId);
            $stmt->execute();
            $lockedMember = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$lockedMember) throw new RuntimeException('Member not found.');
            $today = date('Y-m-d');
            $checks = [
                ["SELECT id FROM subscriptions WHERE member_id=? AND (end_date >= ? OR start_date > ? OR end_date IS NULL OR start_date IS NULL) LIMIT 1 FOR UPDATE", 'Member already has an active or upcoming subscription, or a record requiring review.'],
                ["SELECT id FROM subscription_requests WHERE member_id=? AND status IN ('Pending','Awaiting Payment','Payment Pending','Scheduled') LIMIT 1 FOR UPDATE", 'Member has an unfinished plan change request.'],
                ["SELECT id FROM payment_requests WHERE member_id=? AND status='Pending' LIMIT 1 FOR UPDATE", 'Member has a pending manual payment.'],
                ["SELECT id FROM stripe_payments WHERE member_id=? AND status='Pending' LIMIT 1 FOR UPDATE", 'Member has a pending Stripe payment. Please reconcile it first.']
            ];
            foreach ($checks as $index => [$sql, $message]) {
                $stmt = $conn->prepare($sql);
                if ($index === 0) $stmt->bind_param('iss', $memberId, $today, $today);
                else $stmt->bind_param('i', $memberId);
                $stmt->execute();
                $conflict = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($conflict) throw new RuntimeException($message);
            }
            $amount = memberPriceForPlan($conn, $memberId, $planRow);
            $start = date('Y-m-d');
            $end = subscriptionEndDate($start, (int)$planRow['duration_months']);
            $stmt = $conn->prepare("INSERT INTO subscriptions (member_id,plan_id,plan_type,amount,start_date,end_date,status) VALUES (?,?,?,?,?,?, 'Active')");
            $stmt->bind_param('iisdss', $memberId, $planId, $plan, $amount, $start, $end);
            $stmt->execute();
            $stmt->close();
            $conn->commit();
            $_SESSION['subscription_success'] = 'Subscription added successfully.';
            header('Location: subscription.php');
            exit();
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('Add subscription: ' . $e->getMessage());
            $error_message = $e instanceof mysqli_sql_exception ? 'Unable to add subscription. Please try again.' : $e->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="ms">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Uniques Plus Gym - Subscriptions</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/admin.css">

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>

<body class="admin-subscription-page">

    <?php require_once __DIR__ . '/components/admin_sidebar.php'; ?>

    <main class="main">
        <?php if ($error_message !== ''): ?>
            <div class="card" style="background:#ffe0e0;color:#8b1515;"><?= htmlspecialchars($error_message) ?></div>
        <?php endif; ?>
        <?php $pageTitle = 'Subscription Management'; require_once __DIR__ . '/components/admin_header.php'; ?>

        <div class="card" id="subscription-plans">
            <h3>Subscription Plan Management</h3>
            <div class="plan-management-grid">
                <div class="plan-form-card">
                    <h4 id="planFormTitle">Add New Plan</h4>
                    <form method="POST" id="planManagementForm">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['subscription_csrf']) ?>">
                        <input type="hidden" name="plan_action" value="save">
                        <input type="hidden" name="plan_id" id="managedPlanId" value="0">
                        <div class="form-group">
                            <label for="managedPlanName">Plan Name</label>
                            <input type="text" name="plan_name" id="managedPlanName" maxlength="30" placeholder="e.g. 6 Months" required>
                        </div>
                        <div class="form-group">
                            <label for="managedDuration">Duration (Months)</label>
                            <input type="number" name="duration_months" id="managedDuration" min="1" max="120" step="1" placeholder="e.g. 6" required>
                        </div>
                        <div class="form-group">
                            <label for="managedGeneralPrice">General Price (RM)</label>
                            <input type="number" name="general_price" id="managedGeneralPrice" min="0.01" max="99999999.99" step="0.01" placeholder="0.00" required>
                        </div>
                        <div class="form-group">
                            <label for="managedStudentPrice">Student Price (RM)</label>
                            <input type="number" name="student_price" id="managedStudentPrice" min="0.01" max="99999999.99" step="0.01" placeholder="0.00" required>
                        </div>
                        <button type="submit" class="btn-submit" id="savePlanButton">Add Plan</button>
                        <button type="button" class="btn-action" id="cancelPlanEdit" style="display:none;background:#777;color:#fff;" onclick="resetPlanForm()">Cancel Edit</button>
                    </form>
                    <p class="plan-note">Plans that have been used cannot be deleted. Deactivate them instead. Existing memberships and payment records keep their original saved amounts.</p>
                </div>
                <div>
                    <table>
                        <thead>
                            <tr>
                                <th>Plan</th><th>Duration</th><th>General</th><th>Student</th><th>Status</th><th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php
                        $planPagination = adminPagination(
                            (int) $conn->query('SELECT COUNT(*) AS total FROM subscription_plans')->fetch_assoc()['total'],
                            'plan_page'
                        );
                        $planResult = $conn->query('SELECT p.*,
                            EXISTS(SELECT 1 FROM subscriptions s WHERE s.plan_id=p.id) AS has_subscriptions,
                            EXISTS(SELECT 1 FROM subscription_requests r WHERE r.plan_id=p.id) AS has_requests
                            FROM subscription_plans p ORDER BY p.id ASC
                            LIMIT ' . $planPagination['per_page'] . ' OFFSET ' . $planPagination['offset']);
                        if ($planResult->num_rows === 0):
                        ?>
                            <tr><td colspan="6" style="text-align:center;color:#666;">No subscription plans found.</td></tr>
                        <?php else: while ($planRow = $planResult->fetch_assoc()): ?>
                            <tr>
                                <td><?= htmlspecialchars($planRow['plan_name']) ?></td>
                                <td><?= (int)$planRow['duration_months'] ?> month(s)</td>
                                <td>RM <?= number_format((float)$planRow['general_price'], 2) ?></td>
                                <td>RM <?= number_format((float)$planRow['student_price'], 2) ?></td>
                                <td><span class="<?= (int)$planRow['is_active'] === 1 ? 'plan-active' : 'plan-inactive' ?>"><?= (int)$planRow['is_active'] === 1 ? 'Active' : 'Inactive' ?></span></td>
                                <td>
                                    <div class="plan-actions">
                                        <button type="button" class="btn-edit-plan"
                                            data-id="<?= (int)$planRow['id'] ?>"
                                            data-name="<?= htmlspecialchars($planRow['plan_name'], ENT_QUOTES) ?>"
                                            data-duration="<?= (int)$planRow['duration_months'] ?>"
                                            data-general="<?= htmlspecialchars((string)$planRow['general_price'], ENT_QUOTES) ?>"
                                            data-student="<?= htmlspecialchars((string)$planRow['student_price'], ENT_QUOTES) ?>"
                                            onclick="editPlan(this)">Edit</button>
                                        <form method="POST" class="toggle-plan-form">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['subscription_csrf']) ?>">
                                            <input type="hidden" name="plan_action" value="toggle">
                                            <input type="hidden" name="plan_id" value="<?= (int)$planRow['id'] ?>">
                                            <input type="hidden" name="new_status" value="<?= (int)$planRow['is_active'] === 1 ? 0 : 1 ?>">
                                            <button type="submit" class="btn-toggle-plan"><?= (int)$planRow['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endwhile; endif; ?>
                        </tbody>
                    </table>
                    <?= adminPaginationLinks($planPagination, 'subscription-plans', 'Subscription plan pages') ?>
                </div>
            </div>
        </div>

        <div class="card" id="plan-change-requests">
            <h3>Plan Change Requests</h3>
            <table>
                <thead>
                    <tr>
                        <th>Member ID</th>
                        <th>Member Name</th>
                        <th>Requested Plan</th>
                        <th>Amount</th>
                        <th>Request Date</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $req_from = "FROM subscription_requests r
                        JOIN members m ON r.member_id = m.id
                        WHERE r.status IN ('Pending','Awaiting Payment','Payment Pending','Scheduled','Completed','Rejected','Approved')";
                    $reqPagination = adminPagination(
                        (int) mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total $req_from"))['total'],
                        'request_page'
                    );
                    $req_sql = "SELECT r.*, m.fullname, m.member_code
                        $req_from
                        ORDER BY r.id DESC
                        LIMIT {$reqPagination['per_page']} OFFSET {$reqPagination['offset']}";
                    $req_res = mysqli_query($conn, $req_sql);

                    if (mysqli_num_rows($req_res) == 0) {
                        echo "<tr><td colspan='7' style='text-align:center; color:#666;'>No plan change requests.</td></tr>";
                    }

                    while ($req_row = mysqli_fetch_assoc($req_res)) {
                        ?>
                        <tr>
                            <td><?php echo htmlspecialchars($req_row['member_code']); ?></td>
                            <td><?php echo htmlspecialchars($req_row['fullname']); ?></td>
                            <td><strong><?php echo htmlspecialchars($req_row['requested_plan']); ?></strong></td>
                            <td>RM <?php
                            if ($req_row['status'] !== 'Pending') {
                                echo number_format((float)$req_row['amount'], 2);
                            } else {
                                $requestPlanRow = !empty($req_row['plan_id'])
                                    ? getSubscriptionPlan($conn, (int)$req_row['plan_id'], false) : null;
                                if (!$requestPlanRow) {
                                    $legacyName = (string)$req_row['requested_plan'];
                                    $legacyStmt = $conn->prepare('SELECT id, plan_name, duration_months, general_price, student_price, is_active FROM subscription_plans WHERE plan_name=? LIMIT 1');
                                    $legacyStmt->bind_param('s', $legacyName);
                                    $legacyStmt->execute();
                                    $requestPlanRow = $legacyStmt->get_result()->fetch_assoc() ?: null;
                                    $legacyStmt->close();
                                }
                                if ($requestPlanRow) {
                                    echo number_format(memberPriceForPlan($conn, (int)$req_row['member_id'], $requestPlanRow), 2);
                                } else {
                                    echo 'Legacy plan - not available';
                                }
                            }
                            ?></td>
                            <td><?php echo date('d-m-Y', strtotime($req_row['request_date'])); ?></td>
                            <td><span class="status-badge pending"><?= htmlspecialchars($req_row['status']) ?></span></td>
                            <td>
                                <?php if ($req_row['status'] === 'Pending'): ?>
                                    <form method="POST" class="request-confirm-form"
                                        style="display:inline-flex;flex-direction:row;gap:6px;align-items:center;">
                                        <input type="hidden" name="csrf"
                                            value="<?= htmlspecialchars($_SESSION['subscription_csrf']) ?>">
                                        <input type="hidden" name="request_id" value="<?= (int) $req_row['id'] ?>">
                                        <button type="submit" name="request_action" value="approve"
                                            class="btn-action btn-approve">Approve</button>
                                        <button type="submit" name="request_action" value="reject"
                                            class="btn-action btn-reject">Reject</button>
                                    </form>
                                <?php else: ?> &mdash; <?php endif; ?>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
            <?= adminPaginationLinks($reqPagination, 'plan-change-requests', 'Plan change request pages') ?>
        </div>

        <div class="card">
            <h3>Add Subscription</h3>
            <form method="POST" id="addSubscriptionForm">
                <input type="hidden" name="add" value="1">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['subscription_csrf']) ?>">
                <div class="form-group">
                    <select name="member_id" id="memberSelect" onchange="calculateSubscription()" required>
                        <option value="">Select Member</option>
                        <?php
                        $m = mysqli_query($conn, "SELECT * FROM members");
                        while ($row = mysqli_fetch_assoc($m)) {
                            ?>
                            <option value="<?php echo (int) $row['id']; ?>"
                                data-category="<?php echo htmlspecialchars(($row['membership_category'] ?? 'General') === 'Student' ? 'Student' : 'General'); ?>">
                                <?php echo htmlspecialchars($row['fullname']); ?>
                                (<?php echo htmlspecialchars(($row['membership_category'] ?? 'General') === 'Student' ? 'Student' : 'General'); ?>)
                            </option>
                        <?php } ?>
                    </select>
                </div>

                <div class="form-group">
                    <select name="plan_id" id="planType" onchange="calculateSubscription()" required>
                        <option value="">Select Plan</option>
                        <?php
                        $activePlanOptions = $conn->query('SELECT id, plan_name, duration_months, general_price, student_price FROM subscription_plans WHERE is_active=1 ORDER BY duration_months ASC, id ASC');
                        while ($activePlan = $activePlanOptions->fetch_assoc()):
                        ?>
                            <option value="<?= (int)$activePlan['id'] ?>"
                                data-name="<?= htmlspecialchars($activePlan['plan_name'], ENT_QUOTES) ?>"
                                data-months="<?= (int)$activePlan['duration_months'] ?>"
                                data-general="<?= htmlspecialchars((string)$activePlan['general_price'], ENT_QUOTES) ?>"
                                data-student="<?= htmlspecialchars((string)$activePlan['student_price'], ENT_QUOTES) ?>">
                                <?= htmlspecialchars($activePlan['plan_name']) ?> (<?= (int)$activePlan['duration_months'] ?> month(s))
                            </option>
                        <?php endwhile; ?>
                    </select>
                </div>

                <div class="form-group">
                    <input type="number" id="amountField" placeholder="Amount (RM)" step="0.01" readonly required>
                </div>

                <div class="form-group">
                    <label>Start Date</label>
                    <input type="date" name="start_date" id="startDate" value="<?php echo date('Y-m-d'); ?>" readonly
                        required>
                </div>

                <div class="form-group">
                    <label>End Date </label>
                    <input type="date" name="end_date" id="endDate" readonly required>
                </div>

                <button type="submit" class="btn-submit">
                    Add Subscription
                </button>
            </form>
        </div>

        <div class="card">
            <h3>Membership Tracking</h3>
            <?php
            $active = mysqli_query($conn, "SELECT * FROM subscriptions WHERE status='Active'");
            $total_active = mysqli_num_rows($active);

            // Count only expired subscriptions that have not been replaced by
            // a newer Active or Scheduled subscription for the same member.
            $expired = mysqli_query($conn, "
                SELECT s.id
                FROM subscriptions s
                WHERE s.status = 'Expired'
                  AND NOT EXISTS (
                      SELECT 1
                      FROM subscriptions newer
                      WHERE newer.member_id = s.member_id
                        AND newer.id > s.id
                        AND newer.status IN ('Active', 'Scheduled')
                  )
            ");
            $total_expired = mysqli_num_rows($expired);
            $scheduled = mysqli_query($conn, "SELECT id FROM subscriptions WHERE status='Scheduled'");
            $total_scheduled = mysqli_num_rows($scheduled);
            ?>

            <div class="tracking-container">
                <div class="tracking-box active-box">
                    <h2><?php echo $total_active; ?></h2>
                    <p>Active Membership</p>
                </div>

                <div class="tracking-box expired-box">
                    <h2><?php echo $total_expired; ?></h2>
                    <p>Expired Membership</p>
                </div>
                <div class="tracking-box" style="background:#fff3cd;color:#856404;">
                    <h2><?= $total_scheduled ?></h2>
                    <p>Scheduled Membership</p>
                </div>
            </div>

            <div class="alert-box">
                ⚠ Some memberships are nearing expiry date.
            </div>
        </div>

        <div class="card">
            <div class="list-header-wrapper">
                <h3>Subscription List</h3>
                <div class="search-wrapper">
                    <input type="text" id="subSearchInput" class="search-input-field"
                        placeholder="Search subscriptions..." onkeyup="liveSearchSubscriptions()">
                </div>
            </div>

            <table id="subscriptionTable" data-admin-paginate data-pagination-label="Subscription list pages">
                <thead>
                    <tr>
                        <th>Member ID</th>
                        <th>Member</th>
                        <th>Plan</th>
                        <th>Amount (RM)</th>
                        <th>Start Date</th>
                        <th>End Date</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    // Keep historical rows in the database, but do not show an
                    // old Expired row when the member has since renewed into a
                    // newer Active or Scheduled subscription.
                    $sql = "SELECT s.*, m.fullname, m.member_code, m.membership_category
                    FROM subscriptions s
                    JOIN members m ON s.member_id = m.id
                    WHERE NOT (
                        s.status = 'Expired'
                        AND EXISTS (
                            SELECT 1
                            FROM subscriptions newer
                            WHERE newer.member_id = s.member_id
                              AND newer.id > s.id
                              AND newer.status IN ('Active', 'Scheduled')
                        )
                    )
                    ORDER BY m.id ASC, s.id DESC";

                    $result = mysqli_query($conn, $sql);

                    while ($row = mysqli_fetch_assoc($result)) {
                        ?>
                        <tr>
                            <td><?php echo htmlspecialchars($row['member_code'] ?? ''); ?></td>
                            <td><?php echo htmlspecialchars($row['fullname']); ?>
                                (<?php echo htmlspecialchars(($row['membership_category'] ?? 'General') === 'Student' ? 'Student' : 'General'); ?>)
                            </td>
                            <td><?php echo htmlspecialchars($row['plan_type'] ?? ''); ?></td>
                            <td>RM <?php echo number_format($row['amount'], 2); ?></td>
                            <td><?php echo $row['start_date']; ?></td>
                            <td><?php echo $row['end_date']; ?></td>
                            <td>
                                <?php
                                if ($row['status'] == "Active") {
                                    echo "<span class='status-badge active'>Active</span>";
                                } elseif ($row['status'] === 'Scheduled') {
                                    echo "<span class='status-badge pending'>Scheduled</span>";
                                } else {
                                    echo "<span class='status-badge expired'>" . htmlspecialchars($row['status'] ?? 'Unknown') . "</span>";
                                }
                                ?>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>

    </main>

    <script src="assets/js/admin-pagination.js"></script>
    <script>
        // Plan prices and durations are loaded from subscription_plans.
        function calculateSubscription() {
            const member = document.getElementById('memberSelect');
            const planSelect = document.getElementById('planType');
            const selectedPlan = planSelect.options[planSelect.selectedIndex];
            const amount = document.getElementById('amountField');
            const endInput = document.getElementById('endDate');
            const selectedMember = member.options[member.selectedIndex];
            const category = selectedMember?.dataset.category === 'Student' ? 'Student' : 'General';
            const price = category === 'Student' ? Number(selectedPlan?.dataset.student) : Number(selectedPlan?.dataset.general);
            amount.value = member.value && planSelect.value && Number.isFinite(price) ? price.toFixed(2) : '';
            endInput.value = '';
            const start = document.getElementById('startDate').value;
            const months = Number(selectedPlan?.dataset.months || 0);
            if (!start || !months || !Number.isInteger(months)) return;
            // Match PHP month-end clamping.
            const [y, m, d] = start.split('-').map(Number);
            const lastDay = new Date(y, m + months, 0).getDate();
            const date = new Date(y, m - 1 + months, Math.min(d, lastDay));
            const yy = date.getFullYear();
            const mm = String(date.getMonth() + 1).padStart(2, '0');
            const dd = String(date.getDate()).padStart(2, '0');
            endInput.value = `${yy}-${mm}-${dd}`;
        }

        // Live-filter untuk subscription table rows
        function liveSearchSubscriptions() {
            const input = document.getElementById('subSearchInput');
            const filter = input.value.toLowerCase();
            const table = document.getElementById('subscriptionTable');
            const tr = table.getElementsByTagName('tr');

            for (let i = 1; i < tr.length; i++) {
                let matchFound = false;
                const tds = tr[i].getElementsByTagName('td');

                for (let j = 0; j < tds.length; j++) {
                    if (tds[j]) {
                        const textValue = tds[j].textContent || tds[j].innerText;
                        if (textValue.toLowerCase().indexOf(filter) > -1) {
                            matchFound = true;
                            break;
                        }
                    }
                }

                // Mark the match; pagination then shows 10 matching rows per page.
                tr[i].dataset.match = matchFound ? '1' : '0';
            }
            window.AdminPagination?.refresh('#subscriptionTable', { reset: true });
        }

        // Confirmation and notification (native fallback if CDN is unavailable).
        const popupTheme = { background: '#1e1e1e', color: '#ffffff', confirmButtonColor: '#b8860b', cancelButtonColor: '#555555' };
        async function confirmAction(title, text, yes, color = '#b8860b') {
            if (typeof Swal === 'undefined') return window.confirm(title + '\n' + text);
            const result = await Swal.fire({
                ...popupTheme, title, text, icon: 'question',
                showCancelButton: true, confirmButtonText: yes, cancelButtonText: 'No, Cancel',
                confirmButtonColor: color, reverseButtons: true, allowOutsideClick: false
            });
            return result.isConfirmed;
        }
        function bindConfirmation(form, details) {
            let busy = false;
            form.addEventListener('submit', async function (e) {
                e.preventDefault();
                if (busy) return;
                const info = details(e.submitter);
                if (!info) return;
                busy = true;
                try {
                    if (!await confirmAction(...info.args)) return;
                    if (info.action) {
                        const hidden = document.createElement('input');
                        hidden.type = 'hidden'; hidden.name = 'request_action'; hidden.value = info.action;
                        form.appendChild(hidden);
                    }
                    form.querySelectorAll('button[type="submit"]').forEach(b => b.disabled = true);
                    HTMLFormElement.prototype.submit.call(form);
                } finally { busy = false; }
            });
        }
        bindConfirmation(document.getElementById('addSubscriptionForm'), () => {
            calculateSubscription();
            const member = document.getElementById('memberSelect');
            const plan = document.getElementById('planType');
            const amount = document.getElementById('amountField').value;
            if (!member.value || !plan.value || !amount) return null;
            return { args: ['Add Subscription?', member.options[member.selectedIndex].text.trim() + ' — ' + plan.options[plan.selectedIndex].text + ' (RM ' + amount + '). Continue?', 'Yes, Add Subscription'] };
        });
        document.querySelectorAll('.request-confirm-form').forEach(form => {
            bindConfirmation(form, button => {
                const action = button?.value;
                if (action === 'approve') return { action, args: ['Approve Request?', 'Approve this plan change request? The member must complete payment before the new plan can be scheduled.', 'Yes, Approve', '#28a745'] };
                if (action === 'reject') return { action, args: ['Reject Request?', 'Are you sure you want to reject this plan change request?', 'Yes, Reject', '#dc3545'] };
                return null;
            });
        });
        function editPlan(button) {
            document.getElementById('planFormTitle').textContent = 'Edit Subscription Plan';
            document.getElementById('managedPlanId').value = button.dataset.id;
            document.getElementById('managedPlanName').value = button.dataset.name;
            document.getElementById('managedDuration').value = button.dataset.duration;
            document.getElementById('managedGeneralPrice').value = button.dataset.general;
            document.getElementById('managedStudentPrice').value = button.dataset.student;
            document.getElementById('savePlanButton').textContent = 'Save Changes';
            document.getElementById('cancelPlanEdit').style.display = 'inline-block';
            document.getElementById('planManagementForm').scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        function resetPlanForm() {
            document.getElementById('planManagementForm').reset();
            document.getElementById('managedPlanId').value = '0';
            document.getElementById('planFormTitle').textContent = 'Add New Plan';
            document.getElementById('savePlanButton').textContent = 'Add Plan';
            document.getElementById('cancelPlanEdit').style.display = 'none';
        }
        document.getElementById('planManagementForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            const isEdit = Number(document.getElementById('managedPlanId').value) > 0;
            if (!await confirmAction(isEdit ? 'Update Subscription Plan?' : 'Add Subscription Plan?',
                'Continue with this subscription plan information?', isEdit ? 'Yes, Update' : 'Yes, Add Plan')) return;
            HTMLFormElement.prototype.submit.call(this);
        });
        document.querySelectorAll('.toggle-plan-form').forEach(form => {
            form.addEventListener('submit', async function(e) {
                e.preventDefault();
                const activate = this.querySelector('[name="new_status"]').value === '1';
                if (!await confirmAction(activate ? 'Activate Plan?' : 'Deactivate Plan?',
                    activate ? 'This plan will be available for new subscriptions.' : 'This plan will no longer be offered for new subscriptions. Existing memberships and payment history will remain unchanged.',
                    activate ? 'Yes, Activate' : 'Yes, Deactivate',
                    activate ? '#28a745' : '#dc3545')) return;
                HTMLFormElement.prototype.submit.call(this);
            });
        });

        const successMessage = <?= json_encode($success_message, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        const errorMessage = <?= json_encode($error_message, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        if (errorMessage || successMessage) {
            const message = errorMessage || successMessage;
            if (typeof Swal !== 'undefined') Swal.fire({ ...popupTheme, icon: errorMessage ? 'error' : 'success', title: errorMessage ? 'Oops!' : 'Successful!', text: message });
            else window.alert(message);
        }
    </script>

</body>

</html>