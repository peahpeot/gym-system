<?php
session_start();

if(!isset($_SESSION['user_id'])){
    header("Location: login.php");
    exit();
}

if (!in_array(strtolower($_SESSION['role'] ?? ''), ['admin', 'owner'], true)) {
    http_response_code(403);
    exit('Access denied.');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/subscription_status.php';

// Dashboard figures are read from actual MySQL records.
date_default_timezone_set('Asia/Kuala_Lumpur');
refreshSubscriptionStatuses($conn);
$today = date('Y-m-d');
$member_count = (int) mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS n FROM members"))['n'];

// Total Customers: unique registered members + distinct walk-in customers.
// Prefer a normalized phone number; use a normalized name when phone is missing.
// Match walk-ins against registered members to avoid double-counting the same person.
$normalizePhone = static function ($value) {
    $phone = preg_replace('/[^0-9]/', '', (string)$value);
    if (substr($phone, 0, 2) === '60') $phone = '0' . substr($phone, 2);
    return $phone;
};
$normalizeName = static function ($value) {
    return preg_replace('/\s+/u', ' ', strtolower(trim((string)$value)));
};
$knownPhones = [];
$knownNames = [];
$walkinCustomers = [];
$membersResult = mysqli_query($conn, "SELECT fullname, phone FROM members");
while ($person = mysqli_fetch_assoc($membersResult)) {
    $phone = $normalizePhone($person['phone']);
    $name = $normalizeName($person['fullname']);
    if ($phone !== '') $knownPhones[$phone] = true;
    if ($name !== '') $knownNames[$name] = true;
}
$walkinsResult = mysqli_query($conn, "SELECT customer_name, phone FROM walk_ins ORDER BY visit_date DESC");
while ($person = mysqli_fetch_assoc($walkinsResult)) {
    $phone = $normalizePhone($person['phone']);
    $name = $normalizeName($person['customer_name']);
    if (($phone !== '' && isset($knownPhones[$phone])) ||
        ($name !== '' && isset($knownNames[$name]))) continue;
    $key = $phone !== '' ? 'phone:' . $phone : 'name:' . $name;
    if ($key === 'name:') continue;
    $walkinCustomers[$key] = true;
}
$total_customers = $member_count + count($walkinCustomers);
$active_count = (int) mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(DISTINCT member_id) AS n FROM subscriptions WHERE status='Active' AND start_date <= '$today' AND end_date >= '$today'"))['n'];
$scheduled_count = (int) mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(DISTINCT member_id) AS n FROM subscriptions WHERE status='Scheduled' AND start_date > '$today' AND end_date >= start_date"))['n'];

// Include only current membership plans and walk-in payments in dashboard income.
// Legacy Weekly transactions remain untouched in payments history.
$income = mysqli_fetch_assoc(mysqli_query($conn, "
    SELECT
        COALESCE(SUM(CASE WHEN p.payment_type='Walk-in' OR
            (p.payment_type='Member' AND LOWER(COALESCE(NULLIF(p.plan_type,''),s.plan_type)) IN ('monthly','3 months','yearly'))
            THEN p.amount ELSE 0 END),0) AS total,
        COALESCE(SUM(CASE WHEN p.payment_type='Member' AND
            LOWER(COALESCE(NULLIF(p.plan_type,''),s.plan_type)) IN ('monthly','3 months','yearly')
            THEN p.amount ELSE 0 END),0) AS member_total,
        COALESCE(SUM(CASE WHEN p.payment_type='Walk-in' THEN p.amount ELSE 0 END),0) AS walkin_total
    FROM payments p
    LEFT JOIN subscriptions s ON s.id=p.subscription_id
"));
$total_income = (float)$income['total'];
$member_income = (float)$income['member_total'];
$walkin_income = (float)$income['walkin_total'];
// This counts recorded payments. Only enter payments after receipt/confirmation.
$analytics = [];
$r = mysqli_query($conn, "SELECT DATE(s.start_date) AS subscription_date, LOWER(s.plan_type) AS plan_type, CASE WHEN m.membership_category='Student' THEN 'Student' ELSE 'General' END AS category, COUNT(*) AS total FROM subscriptions s JOIN members m ON m.id=s.member_id WHERE s.start_date <= '$today' AND s.end_date >= s.start_date AND s.status IN ('Active','Expired') AND s.plan_type IN ('Monthly','3 Months','Yearly') GROUP BY DATE(s.start_date), LOWER(s.plan_type), category");
while ($record = mysqli_fetch_assoc($r)) {
    $analytics[] = ['date'=>$record['subscription_date'], 'plan'=>$record['plan_type'], 'category'=>$record['category'], 'count'=>(int)$record['total']];
}
// Revenue records by payment date, including current member plans and walk-in payments.
// Historical Weekly member payments remain excluded from the current-plan revenue breakdown.
$revenueRecords = [];
$r = mysqli_query($conn, "SELECT DATE(p.payment_date) AS payment_day,
    CASE
        WHEN p.payment_type='Walk-in' THEN 'walk-in'
        WHEN p.payment_type='Member' THEN LOWER(COALESCE(NULLIF(p.plan_type,''),s.plan_type))
        ELSE 'other'
    END AS revenue_category,
    SUM(p.amount) AS revenue
    FROM payments p
    LEFT JOIN subscriptions s ON s.id=p.subscription_id
    WHERE (p.payment_type='Walk-in' OR (p.payment_type='Member' AND LOWER(COALESCE(NULLIF(p.plan_type,''),s.plan_type)) IN ('monthly','3 months','yearly')))
    GROUP BY DATE(p.payment_date), revenue_category");
while ($record = mysqli_fetch_assoc($r)) {
    if ($record['payment_day']) $revenueRecords[] = ['date'=>$record['payment_day'], 'plan'=>$record['revenue_category'], 'amount'=>(float)$record['revenue']];
}
$years = [(int)date('Y')];
$yearRows = mysqli_query($conn, "SELECT DISTINCT YEAR(created_at) AS y FROM members WHERE created_at IS NOT NULL UNION SELECT DISTINCT YEAR(visit_date) AS y FROM walk_ins WHERE visit_date IS NOT NULL");
while ($yearRow = mysqli_fetch_assoc($yearRows)) { if ((int)$yearRow['y'] > 0) $years[] = (int)$yearRow['y']; }
foreach ($analytics as $record) $years[] = (int)substr($record['date'],0,4);
foreach ($revenueRecords as $record) $years[] = (int)substr($record['date'],0,4);
$years = array_values(array_unique($years));
rsort($years);

// Real customers: latest subscription per member, plus walk-in visits.
$recent_customers = [];
$r = mysqli_query($conn, "SELECT m.member_code, m.fullname, m.created_at, s.plan_type, s.start_date, s.end_date FROM members m LEFT JOIN subscriptions s ON s.id=(SELECT s2.id FROM subscriptions s2 WHERE s2.member_id=m.id AND s2.start_date <= '$today' AND s2.end_date >= s2.start_date AND s2.status IN ('Active','Expired') ORDER BY CASE WHEN s2.end_date >= '$today' THEN 0 ELSE 1 END, s2.end_date DESC, s2.id DESC LIMIT 1) ORDER BY m.id DESC");
while ($row = mysqli_fetch_assoc($r)) {
    $joined = !empty($row['created_at']) ? $row['created_at'] : ($row['start_date'] ?? null);
    $active = !empty($row['start_date']) && !empty($row['end_date']) && substr($row['start_date'],0,10) <= date('Y-m-d') && substr($row['end_date'],0,10) >= date('Y-m-d');
    $recent_customers[] = ['id'=>$row['member_code'], 'name'=>$row['fullname'], 'plan'=>$row['plan_type'] ?: 'No Plan', 'status'=>$active?'Active':(empty($row['plan_type'])?'No Plan':'Expired'), 'date'=>$joined, 'sort'=>$joined ?: ''];
}
$r = mysqli_query($conn, "SELECT customer_name, visit_date FROM walk_ins ORDER BY visit_date DESC");
while ($row = mysqli_fetch_assoc($r)) {
    $recent_customers[] = ['id'=>'Walk-in', 'name'=>$row['customer_name'], 'plan'=>'Daily Entry', 'status'=>'Paid', 'date'=>$row['visit_date'], 'sort'=>$row['visit_date']];
}
usort($recent_customers, fn($a,$b)=>strcmp($b['sort'],$a['sort']));
$recent_customers = array_slice($recent_customers,0,20);

?>

<!DOCTYPE html>
<html lang="ms">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Uniques Plus Gym - Dashboard</title>
    
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;600;700&display=swap" rel="stylesheet">
    
    <link rel="stylesheet" href="assets/css/admin.css">
</head>
<body>

<?php require_once __DIR__ . '/components/admin_sidebar.php'; ?>

<div class="main">

    <?php $pageTitle = 'Dashboard'; require __DIR__ . '/components/admin_header.php'; ?>

    <div class="cards">
        <div class="card">
            <h3>Total Customers</h3>
            <p><?php echo $total_customers; ?></p>
        </div>

        <div class="card">
            <h3>Active Membership</h3>
            <p><?php echo $active_count; ?></p>
        </div>

        <div class="card">
            <h3>Scheduled Membership</h3>
            <p><?php echo $scheduled_count; ?></p>
        </div>
        <div class="card">
            <h3>Total Recorded Income</h3>
            <p>RM <?php echo number_format($total_income, 2); ?></p>
        </div>
    </div>

    <section class="analytics-panel">
        <div class="analytics-controls" style="justify-content:space-between;align-items:center">
            <div>
                <h2>Revenue Overview</h2>
                <p class="analytics-hint" style="margin:7px 0 0">View recorded revenue by year. Includes current membership plans and Walk-in payments; historical Weekly payments are excluded.</p>
            </div>
            <label style="max-width:180px">Year
                <select id="revenueYear" onchange="renderRevenue()">
                    <?php foreach($years as $year): ?><option value="<?php echo (int)$year; ?>" <?php echo (int)$year === (int)date('Y') ? 'selected' : ''; ?>><?php echo (int)$year; ?></option><?php endforeach; ?>
                </select>
            </label>
        </div>
        <div class="analytics-totals" id="revenueTotals"></div>
        <p class="analytics-summary" id="revenueSummary" aria-live="polite"></p>
        <p id="revenueNotice" class="analytics-notice" hidden></p>
    </section>

    <section class="analytics-panel">
        <h2>Subscription Analytics</h2>
        <p class="analytics-hint">Compare Student and General subscriptions by start date across 1 Month, 3 Months and 1 Year. Includes started subscriptions (active and expired); excludes future scheduled plans.</p>
        <div class="period-tabs" role="group" aria-label="Analytics period">
            <button type="button" class="period-tab active" data-period="yearly" onclick="setPeriod('yearly')">Yearly</button>
            <button type="button" class="period-tab" data-period="monthly" onclick="setPeriod('monthly')">Monthly</button>

        </div>
        <input type="hidden" id="periodType" value="yearly">
        <div class="analytics-controls">
            <label>Year <select id="analyticsYear" onchange="renderAnalytics()">
            <?php foreach($years as $year): ?><option value="<?php echo $year; ?>"><?php echo $year; ?></option><?php endforeach; ?>
            </select></label>
            <label id="monthControl" hidden>Month <select id="analyticsMonth" onchange="renderAnalytics()"></select></label>

        </div>
        <div id="analyticsChartTitle" class="analytics-chart-title">Subscription count by plan</div>
        <div class="analytics-graph"><canvas id="subscriptionChart"></canvas></div>
        <p id="analyticsSummary" class="analytics-summary" aria-live="polite"></p>
    </section>

    <div class="recent-members-container">
        <h2>Recent Customers <small style="font-size:13px;color:#777">(Latest 20 records from MySQL)</small></h2>
        
        <div class="search-filter-wrapper">
            <div class="search-box-area">
                <input type="text" id="searchInput" class="search-input" placeholder="Enter keyword to search...">
                <button class="btn-search" onclick="filterTable()">Search</button>
            </div>
            
            <div class="filter-box-area">
                <select id="planFilter" class="filter-select" onchange="filterTable()">
                    <option value="all">All Plans</option>
                    <option value="daily entry">Daily Entry</option>

                    <option value="monthly">Monthly</option>
                    <option value="3 months">3 Months</option>
                    <option value="yearly">Yearly</option>
                </select>

                <select id="yearFilter" class="filter-select" onchange="filterTable()">
                    <option value="all">All Years</option>
                    <?php foreach($years as $year): ?><option value="<?php echo (int)$year; ?>"><?php echo (int)$year; ?></option><?php endforeach; ?>
                </select>
            </div>
        </div>

        <table class="members-table" id="membersTable" data-admin-paginate data-pagination-label="Recent customer pages">
            <thead>
                <tr>
                    <th>ID / Type</th>
                    <th>Name</th>
                    <th>Plan / Entry</th>
                    <th>Status</th>
                    <th>Date Joined</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach($recent_customers as $customer):
                    $dateText = !empty($customer['date']) ? date('d M Y',strtotime($customer['date'])) : '-';
                    $yearText = !empty($customer['date']) ? date('Y',strtotime($customer['date'])) : '';
                    $planText = strtolower($customer['plan']);
                    $statusClass = $customer['status']==='Paid' ? 'walkin' : ($customer['status']==='Active' ? 'active' : ($customer['status']==='No Plan' ? 'no-plan' : 'expired'));
                ?>
                <tr data-id="<?php echo htmlspecialchars(strtolower($customer['id']),ENT_QUOTES); ?>" data-plan="<?php echo htmlspecialchars($planText,ENT_QUOTES); ?>" data-year="<?php echo htmlspecialchars($yearText,ENT_QUOTES); ?>">
                    <td><?php echo htmlspecialchars($customer['id']); ?></td>
                    <td class="member-name"><?php echo htmlspecialchars($customer['name']); ?></td>
                    <td><?php echo htmlspecialchars($customer['plan']); ?></td>
                    <td><span class="status-badge <?php echo $statusClass; ?>"><?php echo htmlspecialchars($customer['status']); ?></span></td>
                    <td><?php echo $dateText; ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (!$recent_customers): ?><tr><td colspan="5">No customers found.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>

</div>

<script>
window.adminDashboardData = {
    subscriptionRecords: <?php echo json_encode($analytics, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    revenueRecords: <?php echo json_encode($revenueRecords, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    revenueNotice: '',
    currentMonth: <?php echo (int)date('n'); ?>
};
</script>
<script src="assets/js/admin-pagination.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script src="assets/js/admin.js"></script>

</body>
</html>