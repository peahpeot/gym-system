<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

if (!in_array(strtolower(trim($_SESSION['role'] ?? '')), ['admin', 'owner'], true)) {
    http_response_code(403);
    exit('Access denied. Admin or Owner only.');
}
include("connection.php");

// Walk-in prices effective 1 February 2026.
date_default_timezone_set('Asia/Kuala_Lumpur');
$walkin_prices = ['General' => 12.00, 'Student' => 6.00];
$walkin_error = '';
$walkin_success = $_SESSION['walkin_success'] ?? '';
unset($_SESSION['walkin_success']);
if (empty($_SESSION['walkin_token'])) {
    $_SESSION['walkin_token'] = bin2hex(random_bytes(32));
}
$name = '';
$phone = '';
$category = 'General';
$payment_method = 'Cash';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_walkin'])) {
    $name = trim((string) ($_POST['customer_name'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $category = (string) ($_POST['customer_category'] ?? '');
    $payment_method = (string) ($_POST['payment_method'] ?? '');
    $allowed_methods = ['Cash', 'Card', 'Online Transfer'];

    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['walkin_token'], $_POST['csrf'])) {
        $walkin_error = 'Invalid or already submitted form. Please try again.';
    } elseif ($phone !== '' && !preg_match('/^(?:01[0-9]{8,9}|\+601[0-9]{8,9})$/D', $phone)) {
        $walkin_error = 'Enter a valid Malaysian mobile number without spaces or dashes.';
    } elseif (
        $name === '' || mb_strlen($name) > 255 || mb_strlen($phone) > 30 ||
        !array_key_exists($category, $walkin_prices) ||
        !in_array($payment_method, $allowed_methods, true)
    ) {
        $walkin_error = 'Please enter valid customer details, category and payment method.';
    } else {
        $amount = $walkin_prices[$category]; // Never trust a browser-submitted amount.
        $current_date = date('Y-m-d');
        try {
            mysqli_begin_transaction($conn);

            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO walk_ins (customer_name, phone, amount, customer_category) VALUES (?, ?, ?, ?)"
            );
            if (!$stmt)
                throw new Exception(mysqli_error($conn));
            mysqli_stmt_bind_param($stmt, 'ssds', $name, $phone, $amount, $category);
            if (!mysqli_stmt_execute($stmt))
                throw new Exception(mysqli_stmt_error($stmt));
            mysqli_stmt_close($stmt);

            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO payments (member_id, subscription_id, amount, payment_date, payment_method, payment_type, non_member_name)
                 VALUES (NULL, NULL, ?, ?, ?, 'Walk-in', ?)"
            );
            if (!$stmt)
                throw new Exception(mysqli_error($conn));
            mysqli_stmt_bind_param($stmt, 'dsss', $amount, $current_date, $payment_method, $name);
            if (!mysqli_stmt_execute($stmt))
                throw new Exception(mysqli_stmt_error($stmt));
            mysqli_stmt_close($stmt);

            mysqli_commit($conn);
            unset($_SESSION['walkin_token']);
            $_SESSION['walkin_success'] = 'Walk-in entry and payment recorded successfully.';
            header('Location: walk_ins.php');
            exit();
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            error_log('Walk-in save error: ' . $e->getMessage());
            $walkin_error = 'Unable to save walk-in. Please check the database setup and try again.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Uniques Plus Gym - Walk-ins</title>
    <link rel="stylesheet" href="assets/css/admin.css">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;600;700&display=swap" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>

<body class="admin-walkins-page">
<?php require_once __DIR__ . '/components/admin_sidebar.php'; ?>
<main class="main">


<?php $pageTitle = 'Walk-in / Non-Member'; require_once __DIR__ . '/components/admin_header.php'; ?>

        <div class="card">
            <h3>Record Walk-in Entry</h3>
            <?php if ($walkin_error !== ''): ?>
                <p class="walkin-feedback error">
                    <?= htmlspecialchars($walkin_error) ?>
                </p>
            <?php elseif ($walkin_success !== ''): ?>
                <p class="walkin-feedback success">
                    Walk-in entry and payment recorded successfully.
                </p>
            <?php endif; ?>
            <form method="POST" id="walkinForm">
                <input type="hidden" name="csrf"
                    value="<?= htmlspecialchars($_SESSION['walkin_token'], ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="add_walkin" value="1">
                <input type="text" name="customer_name" placeholder="Customer Name" maxlength="255"
                    value="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>" required>
                <input type="text" name="phone" placeholder="Phone Number (Optional)" inputmode="tel" maxlength="13"
                    pattern="(?:01[0-9]{8,9}|\+601[0-9]{8,9})" title="Malaysian mobile number without spaces or dashes"
                    value="<?= htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') ?>">
                <select name="customer_category" id="customerCategory" onchange="updateWalkinPrice()" required>
                    <option value="General" <?= $category === 'General' ? 'selected' : '' ?>>General</option>
                    <option value="Student" <?= $category === 'Student' ? 'selected' : '' ?>>Student</option>
                </select>
                <input type="number" id="walkinAmount" value="12.00" step="0.01" placeholder="Amount Paid (RM)" readonly
                    required>
                <select name="payment_method" required>
                    <option value="Cash" <?= $payment_method === 'Cash' ? 'selected' : '' ?>>Cash</option>
                    <option value="Card" <?= $payment_method === 'Card' ? 'selected' : '' ?>>Card</option>
                    <option value="Online Transfer" <?= $payment_method === 'Online Transfer' ? 'selected' : '' ?>>Online
                        Transfer</option>
                </select>
                <button type="submit" class="btn-submit">Record Entry &amp; Payment</button>
            </form>
        </div>

        <div class="card">
            <div class="list-header-wrapper">
                <h3>Walk-in / Non-Member List</h3>
                <div class="search-wrapper">
                    <input type="text" id="walkinSearchInput" class="search-input-field"
                        placeholder="Search non-members..." onkeyup="liveSearchWalkins()">
                </div>
            </div>

            <div class="walkin-table-wrap">
                <table id="walkinTable" data-admin-paginate data-pagination-label="Walk-in list pages">
                    <thead>
                    <tr>
                        <th>No.</th>
                        <th>Name</th>
                        <th>Phone</th>
                        <th>Category</th>
                        <th>Amount Paid</th>
                        <th>Visit Date & Time</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $result = mysqli_query($conn, "SELECT * FROM walk_ins ORDER BY visit_date DESC");
                    $counter = 1;
                    while ($row = mysqli_fetch_assoc($result)) {
                        ?>
                        <tr>
                            <td><?php echo $counter++; ?></td>
                            <td><?php echo htmlspecialchars($row['customer_name']); ?></td>
                            <td><?php echo !empty($row['phone']) ? htmlspecialchars($row['phone']) : '-'; ?></td>
                            <td><?php echo htmlspecialchars($row['customer_category'] ?? 'Not recorded'); ?></td>
                            <td>RM <?php echo number_format($row['amount'], 2); ?></td>
                            <td><?php echo date('d-m-Y h:i A', strtotime($row['visit_date'])); ?></td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>

    </main>

    <script src="assets/js/admin-pagination.js"></script>
    <script>
        const walkinForm = document.getElementById('walkinForm');
        let submitting = false;
        walkinForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (submitting) return;
            const name = this.elements.customer_name;
            name.value = name.value.trim();
            if (!this.reportValidity()) return;
            submitting = true;
            const button = this.querySelector('button[type="submit"]');
            button.disabled = true;
            const message = 'Confirm that RM ' + document.getElementById('walkinAmount').value + ' has been received before recording this entry.';
            try {
                const confirmed = typeof Swal !== 'undefined'
                    ? (await Swal.fire({ title: 'Record Entry & Payment?', text: message, icon: 'question', showCancelButton: true, confirmButtonText: 'Yes, Record', cancelButtonText: 'No, Cancel', background: '#1e1e1e', color: '#ffffff', confirmButtonColor: '#b8860b', cancelButtonColor: '#555555', reverseButtons: true })).isConfirmed
                    : window.confirm(message);
                if (confirmed) {
                    HTMLFormElement.prototype.submit.call(this);
                    return;
                }
            } catch (error) {
                console.error(error);
            }
            submitting = false;
            button.disabled = false;
        });
        const walkinError = <?= json_encode($walkin_error, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        const walkinSuccess = <?= json_encode($walkin_success, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        if (walkinError || walkinSuccess) {
            if (typeof Swal !== 'undefined') {
                Swal.fire({ title: walkinError ? 'Unable to Save' : 'Successful!', text: walkinError || walkinSuccess, icon: walkinError ? 'error' : 'success', background: '#1e1e1e', color: '#ffffff', confirmButtonColor: '#b8860b' });
            } else {
                alert(walkinError || walkinSuccess);
            }
        }
        function updateWalkinPrice() {
            const category = document.getElementById('customerCategory').value;
            document.getElementById('walkinAmount').value = category === 'Student' ? '6.00' : '12.00';
        }
        updateWalkinPrice();
        // Live-filter for walk-in table rows
        function liveSearchWalkins() {
            const input = document.getElementById('walkinSearchInput');
            const filter = input.value.toLowerCase();
            const table = document.getElementById('walkinTable');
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
            window.AdminPagination?.refresh('#walkinTable', { reset: true });
        }
    </script>

</body>

</html>