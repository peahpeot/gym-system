<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (!in_array(strtolower(trim($_SESSION['role'] ?? '')), ['admin', 'owner'], true)) {
    http_response_code(403);
    exit('Access denied.');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
include('connection.php');
require_once __DIR__ . '/components/admin_pagination.php';
$_SESSION['equipment_csrf'] ??= bin2hex(random_bytes(32));
$upload_dir = 'gym_photo/equipment/';
$edit_data = null;
$notice = $_SESSION['equipment_notice'] ?? null;
unset($_SESSION['equipment_notice']);
function eh($v)
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}
function eqdate($v)
{
    if ($v === '')
        return null;
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v)
        throw new DomainException('Invalid maintenance date.');
    return $v;
}
// Next equipment code, same logic and format as generateExerciseCode() in exercise.php:
// highest existing EQ<number> + 1, padded to 3 digits (EQ001, EQ002, ...).
// $lock = true inside the add transaction: FOR UPDATE makes a concurrent add wait, so two adds cannot get the same code.
function generateEquipmentCode(mysqli $conn, bool $lock = false): string
{
    $result = $conn->query(
        "SELECT equipment_code FROM equipment
         WHERE equipment_code REGEXP '^EQ[0-9]+$'
         ORDER BY CAST(SUBSTRING(equipment_code, 3) AS UNSIGNED) DESC
         LIMIT 1" . ($lock ? ' FOR UPDATE' : '')
    );
    $number = 1;
    if ($result && ($row = $result->fetch_assoc())) {
        $number = (int) substr($row['equipment_code'], 2) + 1;
    }
    return 'EQ' . str_pad((string) $number, 3, '0', STR_PAD_LEFT);
}
function eqremove($dir, $name)
{
    if ($name && basename($name) === $name && is_file($dir . $name)) {
        if (!@unlink($dir . $name))
            error_log('Equipment image cleanup failed');
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['eq_action'] ?? '');
    $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
    $target = 'equipment.php' . ($action === 'report' ? '#damage-reports' : '');
    $new_image = null;
    $old_image = null;
    $transaction = false;
    try {
        if (!hash_equals($_SESSION['equipment_csrf'], (string) ($_POST['csrf'] ?? '')))
            throw new DomainException('Invalid or expired request. Refresh and try again.');
        if (!in_array($action, ['add', 'update', 'delete', 'report'], true))
            throw new DomainException('Invalid action.');
        mysqli_begin_transaction($conn);
        $transaction = true;
        if ($action === 'report') {
            $rid = filter_var($_POST['report_id'] ?? 0, FILTER_VALIDATE_INT);
            $status = (string) ($_POST['report_status'] ?? '');
            if ($rid <= 0 || !in_array($status, ['Pending', 'In Progress', 'Resolved'], true))
                throw new DomainException('Invalid report or status.');
            $stmt = $conn->prepare('UPDATE equipment_reports SET status=? WHERE id=?');
            $stmt->bind_param('si', $status, $rid);
            $stmt->execute();
            if (!$stmt->affected_rows)
                throw new DomainException('Report not found or status unchanged.');
            $message = 'Report status updated successfully.';
        } else {
            if ($action !== 'add') {
                if ($id <= 0)
                    throw new DomainException('Invalid equipment ID.');
                $stmt = $conn->prepare('SELECT image FROM equipment WHERE id=? FOR UPDATE');
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $old = $stmt->get_result()->fetch_assoc();
                if (!$old)
                    throw new DomainException('Equipment not found.');
                $old_image = $old['image'];
            }
            if ($action === 'delete') {
                $stmt = $conn->prepare('SELECT id FROM equipment_reports WHERE equipment_id=? LIMIT 1');
                $stmt->bind_param('i', $id);
                $stmt->execute();
                if ($stmt->get_result()->fetch_assoc())
                    throw new DomainException('Equipment has damage report history and cannot be deleted.');
                $stmt = $conn->prepare('DELETE FROM equipment WHERE id=?');
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $message = 'Equipment deleted successfully.';
            } else {
                // The code is never taken from the form: generated on add, kept unchanged on update.
                $name = trim((string) ($_POST['equipment_name'] ?? ''));
                $location = trim((string) ($_POST['location'] ?? ''));
                $category = (string) ($_POST['category'] ?? '');
                $status = (string) ($_POST['status'] ?? '');
                $description = trim((string) ($_POST['description'] ?? ''));
                if ($name === '' || $location === '')
                    throw new DomainException('Equipment name and location are required.');
                if (!in_array($category, ['Cardio', 'Strength', 'Free Weight', 'Flexibility', 'Other'], true) || !in_array($status, ['Available', 'Under Maintenance', 'Damaged'], true))
                    throw new DomainException('Invalid category or status.');
                $last = eqdate((string) ($_POST['last_maintenance'] ?? ''));
                $next = eqdate((string) ($_POST['next_maintenance'] ?? ''));
                if ($last && $next && $next < $last)
                    throw new DomainException('Next maintenance cannot be before last maintenance.');
                if ($action === 'add') {
                    $code = generateEquipmentCode($conn, true);
                    // Defensive: the UNIQUE index on equipment_code also rejects a duplicate.
                    $stmt = $conn->prepare('SELECT id FROM equipment WHERE equipment_code=? LIMIT 1');
                    $stmt->bind_param('s', $code);
                    $stmt->execute();
                    if ($stmt->get_result()->fetch_assoc())
                        throw new DomainException('Unable to generate a unique equipment code. Please try again.');
                }
                $image = $old_image;
                if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
                    $f = $_FILES['image'];
                    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 5 * 1024 * 1024)
                        throw new DomainException('Image upload failed or exceeds 5 MB.');
                    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
                    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
                    $info = @getimagesize($f['tmp_name']);
                    if (!isset($types[$ext]) || !$info || $info['mime'] !== $types[$ext] || (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) !== $types[$ext])
                        throw new DomainException('Upload a valid JPG, JPEG, PNG or WEBP image.');
                    if (!is_dir($upload_dir) && !mkdir($upload_dir, 0755, true))
                        throw new DomainException('Unable to create image folder.');
                    $image = bin2hex(random_bytes(16)) . '.' . $ext;
                    if (!move_uploaded_file($f['tmp_name'], $upload_dir . $image))
                        throw new DomainException('Unable to save image.');
                    $new_image = $image;
                }
                if ($action === 'add') {
                    $stmt = $conn->prepare('INSERT INTO equipment (equipment_code,equipment_name,category,location,status,image,description,last_maintenance,next_maintenance) VALUES (?,?,?,?,?,?,?,?,?)');
                    $stmt->bind_param('sssssssss', $code, $name, $category, $location, $status, $image, $description, $last, $next);
                    $message = 'Equipment added successfully with code ' . $code . '.';
                } else {
                    $stmt = $conn->prepare('UPDATE equipment SET equipment_name=?,category=?,location=?,status=?,image=?,description=?,last_maintenance=?,next_maintenance=? WHERE id=?');
                    $stmt->bind_param('ssssssssi', $name, $category, $location, $status, $image, $description, $last, $next, $id);
                    $message = 'Equipment updated successfully.';
                }
                $stmt->execute();
            }
        }
        mysqli_commit($conn);
        $transaction = false;
        if ($action === 'delete' || ($action === 'update' && $new_image))
            eqremove($upload_dir, $old_image);
        $_SESSION['equipment_csrf'] = bin2hex(random_bytes(32));
        $_SESSION['equipment_notice'] = ['success', $message];
    } catch (Throwable $e) {
        if ($transaction)
            mysqli_rollback($conn);
        if ($new_image)
            eqremove($upload_dir, $new_image);
        error_log('Equipment: ' . $e->getMessage());
        $_SESSION['equipment_notice'] = ['error', $e instanceof DomainException ? $e->getMessage() : 'Unable to save changes. Check database or upload settings.'];
        if ($action === 'update' && $id > 0)
            $target = 'equipment.php?edit=' . $id;
    }
    header('Location: ' . $target);
    exit;
}
if (isset($_GET['edit'])) {
    $id = filter_var($_GET['edit'], FILTER_VALIDATE_INT);
    if ($id > 0) {
        $stmt = $conn->prepare('SELECT * FROM equipment WHERE id=?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $edit_data = $stmt->get_result()->fetch_assoc();
    }
}
// Equipment list: 10 per page.
$equipment_pagination = adminPagination(
    (int) mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total FROM equipment"))['total'],
    'eq_page'
);
$report_pagination = adminPagination(0, 'report_page');
try {
    // Damage reports: 10 per page (id breaks ties so pages never overlap).
    $report_pagination = adminPagination(
        (int) mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total FROM equipment_reports"))['total'],
        'report_page'
    );
    $damage_reports = mysqli_query($conn, "
    SELECT er.id, er.issue_type, er.description, er.status, er.reported_at,
           e.equipment_name, e.equipment_code,
           m.fullname AS member_name
    FROM equipment_reports er
    LEFT JOIN equipment e ON e.id = er.equipment_id
    LEFT JOIN members m ON m.id = er.member_id
    ORDER BY FIELD(er.status, 'Pending', 'In Progress', 'Resolved', 'Rejected'), er.reported_at DESC, er.id DESC
    LIMIT {$report_pagination['per_page']} OFFSET {$report_pagination['offset']}
");
    $damage_report_error = $damage_reports ? '' : 'Unable to load damage reports. Check the equipment_reports table structure.';

} catch (Throwable $e) {
    $damage_reports = false;
    $damage_report_error = "Unable to load damage reports.";
    error_log($e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="ms">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Uniques Plus Gym - Equipment</title>



    <link rel="stylesheet" href="assets/css/admin.css">

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>


<body class="admin-equipment-page">

<!-- =====================================================
     MAIN
     ===================================================== -->

    <?php require_once __DIR__ . '/components/admin_sidebar.php'; ?>
    <main class="main">
        <?php $pageTitle = 'Equipment Management'; require_once __DIR__ . '/components/admin_header.php'; ?>
        <?php if ($notice): ?>
            <div id="eqNotice" class="report-notice <?= $notice[0] === 'error' ? 'error' : '' ?>"
                data-type="<?= eh($notice[0]) ?>"><?= eh($notice[1]) ?></div><?php endif; ?>

<!-- =================================================
         ADD / EDIT EQUIPMENT
         ================================================= -->

        <div class="card">

            <h3>

                <?php

                if ($edit_data) {

                    echo "Edit Equipment";

                } else {

                    echo "Add Equipment";

                }

                ?>

            </h3>


            <form method="POST" enctype="multipart/form-data" id="equipmentForm" class="eq-confirm">
                <input type="hidden" name="csrf" value="<?= eh($_SESSION['equipment_csrf']) ?>">
                <input type="hidden" name="eq_action" value="<?= $edit_data ? 'update' : 'add' ?>">


                <?php

                if ($edit_data) {

                    echo '<input type="hidden"
                             name="id"
                             value="' . $edit_data['id'] . '">';

                }

                ?>


                <div class="form-grid">


                    <!-- EQUIPMENT CODE -->

                    <div class="form-group">

                        <label for="equipment_code_display">
                            Equipment Code
                        </label>

                        <!-- Display only (no name attribute, never submitted): the code is generated by the server on add
                             and cannot be changed on edit. -->
                        <input type="text" id="equipment_code_display" value="<?= eh($edit_data ? $edit_data['equipment_code'] : generateEquipmentCode($conn)) ?>"
                            readonly aria-describedby="equipment_code_hint">
                        <small id="equipment_code_hint" class="eq-code-hint"><?= $edit_data ? 'Equipment codes cannot be changed.' : 'Generated automatically when you save.' ?></small>

                    </div>


                    <!-- EQUIPMENT NAME -->

                    <div class="form-group">

                        <label>
                            Equipment Name
                        </label>

                        <input type="text" name="equipment_name" placeholder="Example: Treadmill" value="<?php
                        echo $edit_data
                            ? htmlspecialchars(
                                $edit_data['equipment_name']
                            )
                            : '';
                        ?>" required>

                    </div>


                    <!-- CATEGORY -->

                    <div class="form-group">

                        <label>
                            Category
                        </label>

                        <select name="category" required>

                            <option value="">
                                Select Category
                            </option>

                            <option value="Cardio" <?php
                            if (
                                $edit_data &&
                                $edit_data['category'] == "Cardio"
                            )
                                echo "selected";
                            ?>>
                                Cardio
                            </option>

                            <option value="Strength" <?php
                            if (
                                $edit_data &&
                                $edit_data['category'] == "Strength"
                            )
                                echo "selected";
                            ?>>
    Strength
                            </option>

                            <option value="Free Weight" <?php
                            if (
                                $edit_data &&
                                $edit_data['category'] == "Free Weight"
                            )
                                echo "selected";
                            ?>>
    Free Weight
                            </option>

                            <option value="Flexibility" <?php
                            if (
                                $edit_data &&
                                $edit_data['category'] == "Flexibility"
                            )
                                echo "selected";
                            ?>>
    Flexibility
                            </option>

                            <option value="Other" <?php
                            if (
                                $edit_data &&
                                $edit_data['category'] == "Other"
                            )
                                echo "selected";
                            ?>>
    Other
                            </option>

                        </select>

                    </div>


                    <!-- LOCATION -->

                    <div class="form-group">

                        <label>
                            Location
                        </label>

                        <input type="text" name="location" placeholder="Example: Cardio Area" value="<?php
                        echo $edit_data
                            ? htmlspecialchars(
                                $edit_data['location']
                            )
                            : '';
                        ?>" required>

                    </div>


                    <!-- STATUS -->

                    <div class="form-group">

                        <label>
                            Status
                        </label>

                        <select name="status" required>

                            <option value="Available" <?php
                            if (
                                !$edit_data ||
                                $edit_data['status'] == "Available"
                            )
                                echo "selected";
                            ?>>
    Available
                            </option>

                            <option value="Under Maintenance" <?php
                            if (
                                $edit_data &&
                                $edit_data['status'] == "Under Maintenance"
                            )
                                echo "selected";
                            ?>>
                                Under Maintenance
                            </option>

                            <option value="Damaged" <?php
                            if (
                                $edit_data &&
                                $edit_data['status'] == "Damaged"
                            )
                                echo "selected";
                            ?>>
      Damaged
                            </option>

                        </select>

                    </div>


                    <!-- IMAGE -->

                    <div class="form-group">

                        <label>
                            Equipment Image
                        </label>

                        <input type="file" name="image" accept=".jpg,.jpeg,.png,.webp">

                    </div>


                    <!-- LAST MAINTENANCE -->

                    <div class="form-group">

                        <label>
                            Last Maintenance
                        </label>

                        <input type="date" name="last_maintenance" value="<?php
                        echo $edit_data
                            ? $edit_data['last_maintenance']
                            : '';
                        ?>">

                    </div>


                    <!-- NEXT MAINTENANCE -->

                    <div class="form-group">

                        <label>
                            Next Maintenance
                        </label>

                        <input type="date" name="next_maintenance" value="<?php
                        echo $edit_data
                            ? $edit_data['next_maintenance']
                            : '';
                        ?>">

                    </div>


                    <!-- DESCRIPTION -->

                    <div class="form-group full">

                        <label>
                            Description
                        </label>

                        <textarea name="description" placeholder="Enter equipment description..."><?php
                        echo $edit_data
                            ? htmlspecialchars(
                                $edit_data['description']
                            )
                            : '';
                        ?></textarea>

                    </div>


                </div>


                <!-- BUTTON -->

                <div class="button-area">

                    <?php if ($edit_data) { ?>

                        <button type="submit" name="update" class="btn-submit">

                            Update

                        </button>

                        <a href="equipment.php" class="btn-cancel">

                            Cancel

                        </a>

                    <?php } else { ?>

                        <button type="submit" name="add" class="btn-submit">

                            Add Equipment

                        </button>

                    <?php } ?>

                </div>


            </form>

        </div>



        <!-- =================================================
         EQUIPMENT LIST
         ================================================= -->

        <div class="card" id="equipment-list">

            <h3>
                Equipment List
            </h3>


            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>

                            <th>
                                Image
                            </th>

                            <th>
                                Code
                            </th>

                            <th>
                                Equipment
                            </th>

                            <th>
                                Category
                            </th>

                            <th>
                                Location
                            </th>

                            <th>
                                Status
                            </th>

                            <th>
                                Maintenance
                            </th>

                            <th>
                                Action
                            </th>

                        </tr>

                    </thead>


                    <tbody>


                        <?php

                        $result = mysqli_query(
                            $conn,
                            "SELECT * FROM equipment
                     ORDER BY id DESC
                     LIMIT {$equipment_pagination['per_page']} OFFSET {$equipment_pagination['offset']}"
                        );


                        if (mysqli_num_rows($result) > 0) {

                            while (
                                $row =
                                mysqli_fetch_assoc($result)
                            ) {

                                ?>

                                <tr>


                                    <!-- IMAGE -->

                                    <td>

                                        <?php

                                        if (!empty($row['image'])) {

                                            ?>

                                            <img src="<?php
                                            echo $upload_dir .
                                                htmlspecialchars(
                                                    $row['image']
                                                );
                                            ?>" class="equipment-image" alt="Equipment">

                                            <?php

                                        } else {

                                            ?>

                                            <div class="no-image">
                                                No Image
                                            </div>

                                            <?php

                                        }

                                        ?>

                                    </td>


                                    <!-- CODE -->

                                    <td>

                                        <?php
                                        echo htmlspecialchars(
                                            $row['equipment_code']
                                        );
                                        ?>

                                    </td>


                                    <!-- NAME -->

                                    <td>

                                        <strong>

                                            <?php
                                            echo htmlspecialchars(
                                                $row['equipment_name']
                                            );
                                            ?>

                                        </strong>

                                        <?php if (!empty($row['description'])) { ?>

                                            <br>

                                            <small>

                                                <?php
                                                echo htmlspecialchars(
                                                    $row['description']
                                                );
                                                ?>

                                            </small>

                                        <?php } ?>

                                    </td>


                                    <!-- CATEGORY -->

                                    <td>

                                        <?php
                                        echo htmlspecialchars(
                                            $row['category']
                                        );
                                        ?>

                                    </td>


                                    <!-- LOCATION -->

                                    <td>

                                        <?php
                                        echo htmlspecialchars(
                                            $row['location']
                                        );
                                        ?>

                                    </td>


                                    <!-- STATUS -->

                                    <td>

                                        <?php

                                        if ($row['status'] == "Available") {

                                            echo
                                                "<span class='status-badge available'>
                                    Available
                                </span>";

                                        } elseif (
                                            $row['status'] == "Under Maintenance"
                                        ) {

                                            echo
                                                "<span class='status-badge maintenance'>
                                    Under Maintenance
                                </span>";

                                        } else {

                                            echo
                                                "<span class='status-badge damaged'>
                                    Damaged
                                </span>";

                                        }

                                        ?>

                                    </td>


                                    <!-- MAINTENANCE -->

                                    <td>

                                        <div class="maintenance-date">

                                            <strong>
                                                Last:
                                            </strong>

                                            <?php

                                            echo !empty(
                                                $row['last_maintenance']
                                            )
                                                ? date(
                                                    "d/m/Y",
                                                    strtotime(
                                                        $row['last_maintenance']
                                                    )
                                                )
                                                : "-";

                                            ?>


                                            <strong style="margin-top:5px;">
                                                Next:
                                            </strong>

                                            <?php

                                            echo !empty(
                                                $row['next_maintenance']
                                            )
                                                ? date(
                                                    "d/m/Y",
                                                    strtotime(
                                                        $row['next_maintenance']
                                                    )
                                                )
                                                : "-";

                                            ?>

                                        </div>

                                    </td>


                                    <!-- ACTION -->

                                    <td>

                                        <div class="action-buttons">


                                            <a href="equipment.php?edit=<?php
                                            echo $row['id'];
                                            ?>" class="edit-btn">

                                                Edit

                                            </a>


                                            <form method="POST" class="eq-confirm" style="margin:0">
                                                <input type="hidden" name="csrf" value="<?= eh($_SESSION['equipment_csrf']) ?>">
                                                <input type="hidden" name="eq_action" value="delete">
                                                <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                                                <button type="submit" class="delete-btn"
                                                    style="border:0;cursor:pointer;font-family:inherit">Delete</button>
                                            </form>


                                        </div>

                                    </td>


                                </tr>


                                <?php

                            }

                        } else {

                            ?>

                            <tr>

                                <td colspan="8" style="
                                text-align:center;
                                padding:30px;
                                color:#777;
                            ">

                                    No equipment records found.

                                </td>

                            </tr>

                            <?php

                        }

                        ?>


                    </tbody>

                </table>

            </div>

            <?= adminPaginationLinks($equipment_pagination, 'equipment-list', 'Equipment list pages') ?>

        </div>


        <!-- =================================================
         MEMBER EQUIPMENT DAMAGE REPORTS
         ================================================= -->
        <div class="card" id="damage-reports">
            <h3>Equipment Damage Reports</h3>
            <p class="report-summary">Review equipment problems reported by gym members and update each report's
                progress.</p>

            <?php if (!empty($_SESSION['equipment_report_success'])): ?>
                <div class="report-notice">
                    <?php echo htmlspecialchars($_SESSION['equipment_report_success']);
                    unset($_SESSION['equipment_report_success']); ?>
                </div>
            <?php endif; ?>
            <?php if (!empty($_SESSION['equipment_report_error'])): ?>
                <div class="report-notice error">
                    <?php echo htmlspecialchars($_SESSION['equipment_report_error']);
                    unset($_SESSION['equipment_report_error']); ?>
                </div>
            <?php endif; ?>
            <?php if ($damage_report_error): ?>
                <div class="report-notice error"><?php echo htmlspecialchars($damage_report_error); ?></div>
            <?php else: ?>
                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th>Date Reported</th>
                                <th>Equipment</th>
                                <th>Reported By</th>
                                <th>Damage Type</th>
                                <th>Description</th>
                                <th>Status</th>
                                <th>Update Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (mysqli_num_rows($damage_reports) > 0): ?>
                                <?php while ($report = mysqli_fetch_assoc($damage_reports)): ?>
                                    <?php
                                    $status_class = strtolower(str_replace(' ', '-', $report['status']));
                                    ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars(date('d/m/Y h:i A', strtotime($report['reported_at']))); ?>
                                        </td>
                                        <td>
                                            <strong><?php echo htmlspecialchars($report['equipment_name'] ?? 'Equipment unavailable'); ?></strong>
                                            <br><small><?php echo htmlspecialchars($report['equipment_code'] ?? '-'); ?></small>
                                        </td>
                                        <td><?php echo htmlspecialchars($report['member_name'] ?? 'Member unavailable'); ?></td>
                                        <td><?php echo htmlspecialchars($report['issue_type']); ?></td>
                                        <td>
                                            <div class="report-description"><?php echo htmlspecialchars($report['description']); ?>
                                            </div>
                                        </td>
                                        <td><span
                                                class="report-status <?php echo htmlspecialchars($status_class); ?>"><?php echo htmlspecialchars($report['status']); ?></span>
                                        </td>
                                        <td>
                                            <form class="report-update-form eq-confirm" method="POST"
                                                action="equipment.php#damage-reports">
                                                <input type="hidden" name="csrf"
                                                    value="<?= eh($_SESSION['equipment_csrf']) ?>"><input type="hidden"
                                                    name="eq_action" value="report"><input type="hidden" name="report_id"
                                                    value="<?php echo (int) $report['id']; ?>">
                                                <select name="report_status" aria-label="Report status" required>
                                                    <?php foreach (['Pending', 'In Progress', 'Resolved'] as $option): ?>
                                                        <option value="<?php echo $option; ?>" <?php echo $report['status'] === $option ? 'selected' : ''; ?>><?php echo $option; ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <button type="submit" name="update_report_status" value="1">Update</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="7" style="text-align:center; padding:30px; color:#777;">No damage reports
                                        submitted yet.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?= adminPaginationLinks($report_pagination, 'damage-reports', 'Damage report pages') ?>
            <?php endif; ?>
        </div>

    </main>

    <script>
        const theme = { background: '#1e1e1e', color: '#fff', confirmButtonColor: '#b8860b', cancelButtonColor: '#555' };
        async function ask(title, text, yes) {
            if (!window.Swal) return window.confirm(title + '\n' + text);
            return (await Swal.fire({ ...theme, title, text, icon: 'question', showCancelButton: true, confirmButtonText: yes, cancelButtonText: 'No, Cancel', allowOutsideClick: false })).isConfirmed;
        }
        function warn(text) { if (window.Swal) Swal.fire({ ...theme, title: 'Invalid input', text, icon: 'error' }); else alert(text); }
        let busy = false;
        document.querySelectorAll('.eq-confirm').forEach(form => form.addEventListener('submit', async e => {
            e.preventDefault(); if (busy) return;
            const a = form.elements.eq_action.value;
            if (a === 'add' || a === 'update') {
                for (const key of ['equipment_name', 'location']) if (!form.elements[key].value.trim()) { warn('Please complete all required fields.'); return; }
                const f = form.elements.image.files[0]; if (f && (f.size > 5 * 1024 * 1024 || !/\.(jpg|jpeg|png|webp)$/i.test(f.name))) { warn('Select a JPG, JPEG, PNG or WEBP image up to 5 MB.'); return; }
                const l = form.elements.last_maintenance.value, n = form.elements.next_maintenance.value; if (l && n && n < l) { warn('Next maintenance cannot be before last maintenance.'); return; }
            }
            const labels = { add: ['Add Equipment?', 'Save this new equipment? Its code will be generated automatically.', 'Yes, Add'], update: ['Update?', 'Save these changes?', 'Yes, Update'], delete: ['Delete Equipment?', 'This will permanently delete the equipment if it has no damage report history.', 'Yes, Delete'], report: ['Update Status?', 'Change report status to ' + (form.elements.report_status?.value || '') + '?', 'Yes, Update'] };
            busy = true; try { if (await ask(...labels[a])) { document.querySelectorAll('.eq-confirm button').forEach(b => b.disabled = true); HTMLFormElement.prototype.submit.call(form); return; } } finally { busy = false; }
        }));
        const cancel = document.querySelector('.btn-cancel'); if (cancel) cancel.addEventListener('click', async e => { e.preventDefault(); if (await ask('Cancel?', 'Unsaved changes will be lost.', 'Yes, Cancel')) location.href = cancel.href; });
        const notice = document.getElementById('eqNotice'); if (notice && window.Swal) Swal.fire({ ...theme, title: notice.dataset.type === 'success' ? 'Successful!' : 'Error', text: notice.textContent, icon: notice.dataset.type });
    </script>
</body>

</html>