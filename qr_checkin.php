<?php
session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

include("connection.php");
require_once __DIR__ . '/components/admin_pagination.php';

/** Today's attendance count, used by both the page and the live refresh (10 records per page). */
function todayAttendancePagination(mysqli $conn, string $today): array
{
    $countStmt = $conn->prepare(
        "SELECT COUNT(*) AS total FROM attendance a INNER JOIN members m ON m.id = a.member_id WHERE a.check_date = ?"
    );
    $countStmt->bind_param('s', $today);
    $countStmt->execute();
    $total = (int) $countStmt->get_result()->fetch_assoc()['total'];
    $countStmt->close();
    return adminPagination($total, 'att_page');
}

// Live attendance data for the Admin page (polled by the browser).
if (isset($_GET['ajax']) && $_GET['ajax'] === 'attendance') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    if (!in_array(strtolower(trim($_SESSION['role'] ?? '')), ['admin', 'owner'], true)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Access denied.']);
        exit;
    }

    $today = date('Y-m-d');
    $latest = null;
    $latestResult = $conn->prepare(
        "SELECT a.id, a.member_id, a.check_date, a.check_time, m.fullname, m.member_code
         FROM attendance a
         INNER JOIN members m ON m.id = a.member_id
         WHERE a.check_date = ?
         ORDER BY a.id DESC
         LIMIT 1"
    );
    $latestResult->bind_param('s', $today);
    $latestResult->execute();
    $latest = $latestResult->get_result()->fetch_assoc();
    $latestResult->close();

    $latestMemberStatus = '-';
    if ($latest) {
        $statusStmt = $conn->prepare(
            "SELECT status FROM subscriptions
             WHERE member_id = ? AND start_date <= ? AND end_date >= ?
             ORDER BY end_date DESC, id DESC LIMIT 1"
        );
        $statusStmt->bind_param('iss', $latest['member_id'], $today, $today);
        $statusStmt->execute();
        $activeSubscription = $statusStmt->get_result()->fetch_assoc();
        $statusStmt->close();

        if ($activeSubscription && strtolower(trim($activeSubscription['status'])) === 'active') {
            $latestMemberStatus = 'Active';
        } else {
            $fallbackStmt = $conn->prepare(
                "SELECT status FROM subscriptions WHERE member_id = ? ORDER BY end_date DESC, id DESC LIMIT 1"
            );
            $fallbackStmt->bind_param('i', $latest['member_id']);
            $fallbackStmt->execute();
            $fallback = $fallbackStmt->get_result()->fetch_assoc();
            $fallbackStmt->close();
            $latestMemberStatus = $fallback ? ucfirst(strtolower(trim($fallback['status']))) : 'No Subscription';
        }
    }

    $records = [];
    $attendancePagination = todayAttendancePagination($conn, $today);
    $recordsStmt = $conn->prepare(
        "SELECT a.id, a.check_date, a.check_time, a.status, m.fullname, m.member_code
         FROM attendance a
         INNER JOIN members m ON m.id = a.member_id
         WHERE a.check_date = ?
         ORDER BY a.id DESC
         LIMIT ? OFFSET ?"
    );
    $recordsStmt->bind_param('sii', $today, $attendancePagination['per_page'], $attendancePagination['offset']);
    $recordsStmt->execute();
    $recordsResult = $recordsStmt->get_result();
    while ($record = $recordsResult->fetch_assoc()) {
        $records[] = [
            'id' => (int) $record['id'],
            'member_code' => $record['member_code'],
            'fullname' => $record['fullname'],
            'date' => date('d/m/Y', strtotime($record['check_date'])),
            'time' => date('g:i A', strtotime($record['check_time'])),
            'status' => $record['status'] ?: 'Present'
        ];
    }
    $recordsStmt->close();

    echo json_encode([
        'success' => true,
        'latest' => $latest ? [
            'fullname' => $latest['fullname'],
            'status' => $latestMemberStatus
        ] : null,
        'newest_id' => $latest ? (int) $latest['id'] : null,
        'records' => $records,
        'pagination' => [
            'page' => $attendancePagination['page'],
            'pages' => $attendancePagination['pages'],
            'total' => $attendancePagination['total'],
            'per_page' => $attendancePagination['per_page']
        ]
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Logik Pemprosesan Check-in
$member_name = "-";
$member_status = "-";
$checkin_success = false;
$checkin_time = "";
$error_msg = "";

if (isset($_POST['scan_code']) && !empty($_POST['member_code'])) {
    $scanned_code = mysqli_real_escape_string($conn, $_POST['member_code']);

    // 1. Semak sama ada ahli wujud dan ambil status langganan terkini
    $query = "SELECT m.id, m.fullname, s.status AS sub_status 
              FROM members m 
              LEFT JOIN subscriptions s ON m.id = s.member_id 
              WHERE m.member_code = '$scanned_code'
              ORDER BY s.id DESC LIMIT 1";

    $result = mysqli_query($conn, $query);

    if (mysqli_num_rows($result) > 0) {
        $member = mysqli_fetch_assoc($result);
        $member_name = $member['fullname'];
        $member_status = !empty($member['sub_status']) ? ucfirst($member['sub_status']) : 'No Subscription';

        // 2. Hanya benarkan check-in jika status keahlian aktif
        if (strtolower($member_status) == 'active') {
            $member_id = $member['id'];
            $current_date = date('Y-m-d');
            $current_time = date('H:i:s');
            $checkin_time = date('g:i A');

            // 3. Masukkan rekod ke dalam jadual kehadiran (attendance)
            // *Pastikan anda mempunyai jadual 'attendance' dengan ruangan: id, member_id, date, time, status
            $insert = mysqli_query($conn, "INSERT INTO attendance (member_id, check_date, check_time, status) 
                                           VALUES ('$member_id', '$current_date', '$current_time', 'Present')");
            if ($insert) {
                $checkin_success = true;
            } else {
                $error_msg = "❌ Database error during check-in.";
            }
        } else {
            $error_msg = "⚠️ Access Denied! Membership status is inactive or expired.";
        }
    } else {
        $error_msg = "❌ Invalid Member Code. Record not found.";
    }
}
?>

<!DOCTYPE html>
<html lang="ms">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Uniques Plus Gym - QR Check-in</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/admin.css">
</head>

<body class="admin-qr-checkin-page">

    <?php require_once __DIR__ . '/components/admin_sidebar.php'; ?>

    <div class="main">

        <?php $pageTitle = 'QR Code Check-in'; require_once __DIR__ . '/components/admin_header.php'; ?>

        <div class="card">
            <h3>Member QR Check-in</h3>

            <form method="POST" class="scan-form">
                <input type="text" name="member_code" placeholder="Scan QR Code or Type Member Code (e.g., UPG001)"
                    required autofocus>
                <button type="submit" name="scan_code" class="btn-submit">Check In</button>
            </form>

            <div class="qr-flex-container">
                <div class="qr-box">
                    <?php
                    $qr_data = "UNIQUEPLUSGYM_CHECKIN";
                    ?>
                    <img src="https://api.qrserver.com/v1/create-qr-code/?size=160x160&data=<?php echo urlencode($qr_data); ?>"
                        alt="Gym Check-in QR Code">
                </div>

                <div class="member-info">
                    <p><strong>Member Name:</strong> <span id="latestMemberName"><?php echo htmlspecialchars($member_name, ENT_QUOTES, 'UTF-8'); ?></span></p>
                    <p><strong>Membership Status:</strong>
                        <span id="latestMemberStatus" class="<?php echo $member_status === 'Active' ? 'status-badge active-badge' : ($member_status === '-' ? '' : 'status-badge inactive-badge'); ?>"><?php echo htmlspecialchars($member_status, ENT_QUOTES, 'UTF-8'); ?></span>
                    </p>
                </div>
            </div>

            <?php if ($checkin_success) { ?>
                <div class="success-box">
                    ✅ Check-in Successful!<br><br>
                    <span style="font-size: 14px; font-weight: 600;">Time: <?php echo $checkin_time; ?></span>
                </div>
            <?php } elseif (!empty($error_msg)) { ?>
                <div class="error-box">
                    <?php echo $error_msg; ?>
                </div>
            <?php } ?>
        </div>

        <div class="card" id="attendance-today">
            <h3>Attendance Record (Today)</h3>

            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>Member Code</th>
                            <th>Member Name</th>
                            <th>Date</th>
                            <th>Time</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody id="attendanceTableBody">
                        <?php
                        // Tarik data kehadiran hari ini daripada database (10 rekod setiap halaman)
                        $today_date = date('Y-m-d');
                        $attendancePagination = todayAttendancePagination($conn, $today_date);
                        $attendanceStmt = $conn->prepare("SELECT a.*, m.fullname, m.member_code
                                         FROM attendance a
                                         JOIN members m ON a.member_id = m.id
                                         WHERE a.check_date = ?
                                         ORDER BY a.id DESC
                                         LIMIT ? OFFSET ?");
                        $attendanceStmt->bind_param('sii', $today_date, $attendancePagination['per_page'], $attendancePagination['offset']);
                        $attendanceStmt->execute();
                        $attendance_result = $attendanceStmt->get_result();

                        if (mysqli_num_rows($attendance_result) > 0) {
                            while ($row = mysqli_fetch_assoc($attendance_result)) {
                                // Tukar format masa display
                                $display_time = date("g:i A", strtotime($row['check_time']));
                                $display_date = date("d/m/Y", strtotime($row['check_date']));
                                ?>
                                <tr>
                                    <td><?php echo htmlspecialchars((string) $row['member_code'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars((string) $row['fullname'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo $display_date; ?></td>
                                    <td><?php echo $display_time; ?></td>
                                    <td style="color: green; font-weight: 700;">Present</td>
                                </tr>
                                <?php
                            }
                        } else {
                            echo "<tr><td colspan='5' style='text-align:center; color:#555;'>No attendance recorded for today yet.</td></tr>";
                        }
                        $attendanceStmt->close();
                        ?>
                    </tbody>
                </table>
            </div>
            <div id="attendancePagination"><?= adminPaginationLinks($attendancePagination, 'attendance-today', 'Attendance pages') ?></div>
        </div>

    </div>

    <script src="assets/js/admin-pagination.js"></script>
    <script>
        // Refresh the latest scanned member and today's attendance without reloading the page.
        const latestMemberName = document.getElementById('latestMemberName');
        const latestMemberStatus = document.getElementById('latestMemberStatus');
        const attendanceTableBody = document.getElementById('attendanceTableBody');
        const attendancePagination = document.getElementById('attendancePagination');
        let lastDisplayedAttendanceId = null;
        // The live refresh keeps the page the admin is viewing (10 records per page).
        let attendancePage = <?= (int) $attendancePagination['page'] ?>;

        function renderAttendancePagination(state) {
            if (!window.AdminPagination) return;
            const nav = document.createElement('nav');
            nav.setAttribute('aria-label', 'Attendance pages');
            attendancePagination.replaceChildren(nav);
            AdminPagination.render(nav, {
                page: state.page, pages: state.pages, total: state.total, perPage: state.per_page
            }, page => {
                attendancePage = page;
                refreshAttendance();
            });
        }

        function addCell(row, value) {
            const cell = document.createElement('td');
            cell.textContent = value ?? '';
            row.appendChild(cell);
            return cell;
        }

        async function refreshAttendance() {
            try {
                const response = await fetch('qr_checkin.php?ajax=attendance&att_page=' + attendancePage + '&_=' + Date.now(), {
                    method: 'GET',
                    cache: 'no-store',
                    headers: { 'Accept': 'application/json' }
                });
                if (!response.ok) return;
                const data = await response.json();
                if (!data.success) return;

                if (data.latest) {
                    latestMemberName.textContent = data.latest.fullname || '-';
                    latestMemberStatus.textContent = data.latest.status || '-';
                    latestMemberStatus.className = data.latest.status === 'Active'
                        ? 'status-badge active-badge'
                        : (data.latest.status === '-' ? '' : 'status-badge inactive-badge');
                } else {
                    latestMemberName.textContent = '-';
                    latestMemberStatus.textContent = '-';
                    latestMemberStatus.className = '';
                }

                if (Array.isArray(data.records)) {
                    attendanceTableBody.replaceChildren();
                    if (data.records.length === 0) {
                        const row = document.createElement('tr');
                        const cell = addCell(row, 'No attendance recorded for today yet.');
                        cell.colSpan = 5;
                        cell.style.textAlign = 'center';
                        cell.style.color = '#555';
                        attendanceTableBody.appendChild(row);
                    } else {
                        data.records.forEach(record => {
                            const row = document.createElement('tr');
                            addCell(row, record.member_code);
                            addCell(row, record.fullname);
                            addCell(row, record.date);
                            addCell(row, record.time);
                            const statusCell = addCell(row, record.status || 'Present');
                            statusCell.style.color = 'green';
                            statusCell.style.fontWeight = '700';
                            attendanceTableBody.appendChild(row);
                        });
                        // records[0] is only the newest on page 1, so use the server's newest ID.
                        const newestId = data.newest_id ?? data.records[0].id;
                        if (lastDisplayedAttendanceId !== null && newestId > lastDisplayedAttendanceId) {
                            // A new check-in has arrived since the previous refresh.
                            latestMemberName.style.transition = 'color .2s ease';
                            latestMemberName.style.color = '#16803c';
                            setTimeout(() => { latestMemberName.style.color = ''; }, 1200);
                        }
                        lastDisplayedAttendanceId = newestId;
                    }
                }
                if (data.pagination) {
                    attendancePage = data.pagination.page;
                    renderAttendancePagination(data.pagination);
                }
            } catch (error) {
                // Keep the page usable if a brief network interruption occurs.
            }
        }

        refreshAttendance();
        setInterval(refreshAttendance, 3000);
    </script>
</body>

</html>