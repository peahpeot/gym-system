<?php
session_start();
require_once "connection.php";

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

if (!in_array(strtolower(trim($_SESSION['role'] ?? '')), ['admin', 'owner'], true)) {
    http_response_code(403);
    exit('Access denied.');
}
if (empty($_SESSION['exercise_csrf']))
    $_SESSION['exercise_csrf'] = bin2hex(random_bytes(32));
$notice = $_SESSION['exercise_notice'] ?? '';
unset($_SESSION['exercise_notice']);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($_SESSION['exercise_csrf'], (string) ($_POST['csrf'] ?? ''))) {
    http_response_code(403);
    exit('Invalid request. Refresh the page and try again.');
}
$upload_dir = "exercise_images/";
$upload_fs = __DIR__ . DIRECTORY_SEPARATOR . "exercise_images" . DIRECTORY_SEPARATOR;

if (!is_dir($upload_fs)) {
    mkdir($upload_fs, 0775, true);
}

$error = "";

function e($value)
{
    return htmlspecialchars((string) ($value ?? ""), ENT_QUOTES, "UTF-8");
}

function redirectExercise()
{
    header("Location: exercise.php");
    exit();
}

function removeExerciseImage($image)
{
    if (empty($image))
        return;

    $image = str_replace("\\", "/", $image);

    if (strpos($image, "exercise_images/") !== 0 || substr($image, strlen("exercise_images/")) !== basename($image))
        return;

    $path = __DIR__ . DIRECTORY_SEPARATOR .
        str_replace("/", DIRECTORY_SEPARATOR, $image);

    if (is_file($path))
        unlink($path);
}

function uploadExerciseImage($field, $upload_dir, $upload_fs, &$error)
{
    if (
        !isset($_FILES[$field]) ||
        $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE
    ) {
        return null;
    }

    if ($_FILES[$field]['error'] !== UPLOAD_ERR_OK) {
        $error = "The image upload failed. Please try again.";
        return false;
    }

    if ($_FILES[$field]['size'] > 5 * 1024 * 1024) {
        $error = "Image size must not exceed 5 MB.";
        return false;
    }

    $tmp = $_FILES[$field]['tmp_name'];
    $extension = strtolower(pathinfo($_FILES[$field]['name'], PATHINFO_EXTENSION));
    $allowed = ["jpg", "jpeg", "png", "webp"];

    $info = @getimagesize($tmp);
    $mime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    if (!in_array($extension, $allowed, true) || !$info || ($info['mime'] ?? '') !== $mime[$extension]) {
        $error = "Please upload a valid JPG, JPEG, PNG or WEBP image.";
        return false;
    }

    $filename = "EX_" . date("YmdHis") . "_" .
        bin2hex(random_bytes(4)) . "." . $extension;

    if (!move_uploaded_file($tmp, $upload_fs . $filename)) {
        $error = "Unable to save the uploaded image.";
        return false;
    }

    return $upload_dir . $filename;
}

function generateExerciseCode($conn)
{
    $result = mysqli_query(
        $conn,
        "SELECT exercise_code FROM exercises
         WHERE exercise_code REGEXP '^EX[0-9]+$'
         ORDER BY CAST(SUBSTRING(exercise_code, 3) AS UNSIGNED) DESC
         LIMIT 1"
    );

    $number = 1;

    if ($result && mysqli_num_rows($result) > 0) {
        $row = mysqli_fetch_assoc($result);
        $number = (int) substr($row['exercise_code'], 2) + 1;
    }

    return "EX" . str_pad((string) $number, 3, "0", STR_PAD_LEFT);
}

function validExerciseChoices($conn, $area, $category, $difficulty, $id)
{
    $areas = ["Full Body", "Chest", "Back", "Shoulders", "Arms", "Biceps", "Triceps", "Abs / Core", "Waist", "Legs", "Cardio"];
    $categories = ["Strength", "Cardio", "Flexibility", "Balance", "Endurance"];
    if ($id > 0) {
        $stmt = mysqli_prepare($conn, "SELECT target_area, category FROM exercises WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $id);
        mysqli_stmt_execute($stmt);
        $old = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        if ($old) {
            $areas[] = $old['target_area'];
            $categories[] = $old['category'];
        }
    }
    return in_array($area, $areas, true) && in_array($category, $categories, true) && in_array($difficulty, ["Beginner", "Intermediate", "Advanced"], true);
}

/* DELETE EXERCISE */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete'])) {
    $id = (int) ($_POST['id'] ?? 0);

    $stmt = mysqli_prepare($conn, "SELECT image FROM exercises WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    $record = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if ($record) {
        $delete_stmt = mysqli_prepare($conn, "DELETE FROM exercises WHERE id = ?");
        mysqli_stmt_bind_param($delete_stmt, "i", $id);

        if (mysqli_stmt_execute($delete_stmt)) {
            removeExerciseImage($record['image']);
            $_SESSION['exercise_notice'] = 'Exercise deleted successfully.';
            redirectExercise();
        } else {
            $error = "Unable to delete the exercise.";
        }
    } else {
        $error = "Exercise not found.";
    }
}

/* LOAD EDIT DATA */
$edit_data = null;

if (isset($_GET['edit'])) {
    $id = (int) $_GET['edit'];

    $stmt = mysqli_prepare($conn, "SELECT * FROM exercises WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    $edit_data = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if (!$edit_data) {
        $error = "Exercise not found.";
    }
}

/* ADD EXERCISE */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add'])) {
    $exercise_name = trim($_POST['exercise_name'] ?? "");
    $target_area = trim($_POST['target_area'] ?? "");
    $category = trim($_POST['category'] ?? "");
    $difficulty = trim($_POST['difficulty'] ?? "");
    $description = trim($_POST['description'] ?? "");
    $video_url = trim($_POST['video_url'] ?? "");

    if (
        $exercise_name === "" || $target_area === "" ||
        $category === "" || $difficulty === ""
    ) {
        $error = "Please fill in all required fields.";
    } elseif (!validExerciseChoices($conn, $target_area, $category, $difficulty, 0)) {
        $error = "Please select a valid target area, category and difficulty.";
    } elseif (
        $video_url !== "" &&
        (!filter_var($video_url, FILTER_VALIDATE_URL) ||
            !in_array(
                strtolower(parse_url($video_url, PHP_URL_SCHEME) ?? ""),
                ["http", "https"],
                true
            ))
    ) {
        $error = "Please enter a valid video URL beginning with http:// or https://.";
    } else {
        $image_path = uploadExerciseImage("image", $upload_dir, $upload_fs, $error);

        if ($image_path !== false && $error === "") {
            $exercise_code = generateExerciseCode($conn);

            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO exercises
                (exercise_code, exercise_name, target_area, category,
                 difficulty, description, image, video_url)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );

            mysqli_stmt_bind_param(
                $stmt,
                "ssssssss",
                $exercise_code,
                $exercise_name,
                $target_area,
                $category,
                $difficulty,
                $description,
                $image_path,
                $video_url
            );

            if (mysqli_stmt_execute($stmt)) {
                $_SESSION['exercise_notice'] = 'Exercise added successfully.';
                redirectExercise();
            } else {
                if ($image_path)
                    removeExerciseImage($image_path);
                $error = "Failed to add exercise. Please check the database.";
            }
        }
    }
}

/* UPDATE EXERCISE */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update'])) {
    $id = (int) ($_POST['id'] ?? 0);
    $exercise_name = trim($_POST['exercise_name'] ?? "");
    $target_area = trim($_POST['target_area'] ?? "");
    $category = trim($_POST['category'] ?? "");
    $difficulty = trim($_POST['difficulty'] ?? "");
    $description = trim($_POST['description'] ?? "");
    $video_url = trim($_POST['video_url'] ?? "");

    if (
        $exercise_name === "" || $target_area === "" ||
        $category === "" || $difficulty === ""
    ) {
        $error = "Please fill in all required fields.";
    } elseif (!validExerciseChoices($conn, $target_area, $category, $difficulty, $id)) {
        $error = "Please select a valid target area, category and difficulty.";
    } elseif (
        $video_url !== "" &&
        (!filter_var($video_url, FILTER_VALIDATE_URL) ||
            !in_array(
                strtolower(parse_url($video_url, PHP_URL_SCHEME) ?? ""),
                ["http", "https"],
                true
            ))
    ) {
        $error = "Please enter a valid video URL beginning with http:// or https://.";
    } else {
        $old_stmt = mysqli_prepare($conn, "SELECT image FROM exercises WHERE id = ? LIMIT 1");
        mysqli_stmt_bind_param($old_stmt, "i", $id);
        mysqli_stmt_execute($old_stmt);
        $old_record = mysqli_fetch_assoc(mysqli_stmt_get_result($old_stmt));

        if (!$old_record) {
            $error = "Exercise not found.";
        } else {
            $old_image = $old_record['image'];
            $new_image = uploadExerciseImage("image", $upload_dir, $upload_fs, $error);

            if ($new_image !== false && $error === "") {
                $image_path = $new_image !== null ? $new_image : $old_image;

                $stmt = mysqli_prepare(
                    $conn,
                    "UPDATE exercises SET
                        exercise_name = ?, target_area = ?, category = ?,
                        difficulty = ?, description = ?, image = ?, video_url = ?
                     WHERE id = ?"
                );

                mysqli_stmt_bind_param(
                    $stmt,
                    "sssssssi",
                    $exercise_name,
                    $target_area,
                    $category,
                    $difficulty,
                    $description,
                    $image_path,
                    $video_url,
                    $id
                );

                if (mysqli_stmt_execute($stmt)) {
                    if ($new_image !== null && !empty($old_image)) {
                        removeExerciseImage($old_image);
                    }
                    $_SESSION['exercise_notice'] = 'Exercise updated successfully.';
                    redirectExercise();
                } else {
                    if ($new_image !== null)
                        removeExerciseImage($new_image);
                    $error = "Failed to update exercise.";
                }
            }
        }
    }

    $edit_data = [
        "id" => $id,
        "exercise_code" => $_POST['exercise_code'] ?? "",
        "exercise_name" => $exercise_name,
        "target_area" => $target_area,
        "category" => $category,
        "difficulty" => $difficulty,
        "description" => $description,
        "image" => $_POST['existing_image'] ?? "",
        "video_url" => $video_url
    ];
}

/* GET EXERCISES */
$result = mysqli_query($conn, "SELECT * FROM exercises ORDER BY id DESC");

if (!$result) {
    die("Unable to retrieve exercises: " . mysqli_error($conn));
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Unique Plus Gym - Exercise Management</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link rel="stylesheet" href="assets/css/admin.css">
</head>


<body class="admin-exercise-page">
    <?php require_once __DIR__ . '/components/admin_sidebar.php'; ?>

    <main class="main">
        <?php $pageTitle = 'Exercise Management'; require_once __DIR__ . '/components/admin_header.php'; ?>
<?php if ($notice !== ""): ?>
            <div class="notice" style="background:#d9f2df;color:#155b2b"><?= e($notice) ?></div><?php endif; ?>
        <?php if ($error !== ""): ?>
            <div class="notice error"><?php echo e($error); ?></div>
        <?php endif; ?>

        <section class="card" id="exercise-form">
            <h3><?php echo $edit_data ? 'Edit Exercise' : 'Add New Exercise'; ?></h3>

            <form method="POST" enctype="multipart/form-data" data-confirm="<?= $edit_data ? 'update' : 'add' ?>">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['exercise_csrf']) ?>">
                <input type="hidden" name="<?= $edit_data ? 'update' : 'add' ?>" value="1">

                <?php if ($edit_data): ?>
                    <input type="hidden" name="id" value="<?php echo (int) $edit_data['id']; ?>">
                    <input type="hidden" name="exercise_code" value="<?php echo e($edit_data['exercise_code']); ?>">
                    <input type="hidden" name="existing_image" value="<?php echo e($edit_data['image'] ?? ''); ?>">
                <?php endif; ?>

                <div class="form-grid">

                    <div class="field">
                        <label for="exercise_code_display">Exercise Code</label>
                        <input type="text" id="exercise_code_display"
                            value="<?php echo e($edit_data['exercise_code'] ?? 'Generated automatically'); ?>" readonly>
                    </div>

                    <div class="field">
                        <label for="exercise_name">Exercise Name *</label>
                        <input type="text" id="exercise_name" name="exercise_name"
                            value="<?php echo e($edit_data['exercise_name'] ?? ''); ?>" placeholder="e.g. Plank"
                            required>
                    </div>

                    <div class="field">
                        <label for="target_area">Target Area *</label>
                        <select id="target_area" name="target_area" required>
                            <option value="">Select Target Area</option>
                            <?php
                            $target_areas = [
                                "Full Body",
                                "Chest",
                                "Back",
                                "Shoulders",
                                "Arms",
                                "Biceps",
                                "Triceps",
                                "Abs / Core",
                                "Waist",
                                "Legs",
                                "Cardio"
                            ];

                            foreach ($target_areas as $area):
                                ?>
                                <option value="<?php echo e($area); ?>" <?php echo (($edit_data['target_area'] ?? '') === $area) ? 'selected' : ''; ?>>
                                    <?php echo e($area); ?>
                                </option>
                            <?php endforeach; ?>

                            <?php
                            $current_area = $edit_data['target_area'] ?? '';
                            if (
                                $current_area !== '' &&
                                !in_array($current_area, $target_areas, true)
                            ):
                                ?>
                                <option value="<?php echo e($current_area); ?>" selected>
                                    <?php echo e($current_area); ?>
                                </option>
                            <?php endif; ?>
                        </select>
                    </div>

                    <div class="field">
                        <label for="category">Category *</label>
                        <select id="category" name="category" required>
                            <option value="">Select Category</option>
                            <?php
                            $categories = ["Strength", "Cardio", "Flexibility", "Balance", "Endurance"];
                            foreach ($categories as $option):
                                ?>
                                <option value="<?php echo e($option); ?>" <?php echo (($edit_data['category'] ?? '') === $option) ? 'selected' : ''; ?>>
                                    <?php echo e($option); ?>
                                </option>
                            <?php endforeach; ?>

                            <?php
                            if (
                                !empty($edit_data['category']) &&
                                !in_array($edit_data['category'], $categories, true)
                            ):
                                ?>
                                <option value="<?php echo e($edit_data['category']); ?>" selected>
                                    <?php echo e($edit_data['category']); ?>
                                </option>
                            <?php endif; ?>
                        </select>
                    </div>

                    <div class="field">
                        <label for="difficulty">Difficulty *</label>
                        <select id="difficulty" name="difficulty" required>
                            <option value="">Select Difficulty</option>
                            <?php foreach (["Beginner", "Intermediate", "Advanced"] as $level): ?>
                                <option value="<?php echo e($level); ?>" <?php echo (($edit_data['difficulty'] ?? '') === $level) ? 'selected' : ''; ?>>
                                    <?php echo e($level); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field">
                        <label for="image">Exercise Image (JPG, PNG, WEBP)</label>
                        <input id="image" type="file" name="image" accept=".jpg,.jpeg,.png,.webp">

                        <?php if ($edit_data && !empty($edit_data['image'])): ?>
                            <small>
                                Current image: <?php echo e(basename($edit_data['image'])); ?>.
                                Leave empty to keep it.
                            </small>
                        <?php endif; ?>
                    </div>

                    <div class="field full">
                        <label for="description">Description</label>
                        <textarea id="description" name="description"
                            placeholder="Describe how this exercise helps..."><?php echo e($edit_data['description'] ?? ''); ?></textarea>
                    </div>

                    <div class="field full">
                        <label for="video_url">Video URL</label>
                        <input id="video_url" type="url" name="video_url"
                            value="<?php echo e($edit_data['video_url'] ?? ''); ?>"
                            placeholder="https://www.youtube.com/watch?v=...">
                    </div>

                </div>

                <div class="form-actions">
                    <?php if ($edit_data): ?>
                        <button class="btn" type="submit">Save Changes</button>
                        <a class="btn cancel" href="exercise.php">Cancel</a>
                    <?php else: ?>
                        <button class="btn" type="submit">Add Exercise</button>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <section class="card">
            <div class="list-header-wrapper">
                <h3>Exercise List</h3>

                <div class="search">
                    <input type="text" id="searchExercise" placeholder="Search exercise name, code, target area..."
                        oninput="filterExerciseRows()">
                </div>
            </div>

            <div class="table-wrap">
                <table id="exerciseListTable" data-admin-paginate data-pagination-label="Exercise list pages">
                    <thead>
                        <tr>
                            <th>Image</th>
                            <th>Exercise Code</th>
                            <th>Exercise Name</th>
                            <th>Target Area</th>
                            <th>Category</th>
                            <th>Difficulty</th>
                            <th>Actions</th>
                        </tr>
                    </thead>

                    <tbody id="exerciseTable">
                        <?php if (mysqli_num_rows($result) > 0): ?>
                            <?php while ($row = mysqli_fetch_assoc($result)): ?>
                                <tr>
                                    <td>
                                        <?php
                                        $image = $row['image'] ?? '';
                                        $image_url = '';

                                        if ($image !== '') {
                                            $image = str_replace("\\", "/", $image);

                                            if (strpos($image, "exercise_images/") === 0) {
                                                $image_url = $image;
                                            } elseif (strpos($image, "/") === false) {
                                                $image_url = "exercise_images/" . $image;
                                            }
                                        }
                                        ?>

                                        <?php if ($image_url !== ''): ?>
                                            <img src="<?php echo e($image_url); ?>" alt="Exercise image"
                                                onerror="this.style.display='none';this.nextElementSibling.style.display='inline';">
                                            <span class="no-image" style="display:none;">Image unavailable</span>
                                        <?php else: ?>
                                            <span class="no-image">No image</span>
                                        <?php endif; ?>
                                    </td>

                                    <td><?php echo e($row['exercise_code']); ?></td>
                                    <td><?php echo e($row['exercise_name']); ?></td>
                                    <td><?php echo e($row['target_area']); ?></td>
                                    <td><?php echo e($row['category']); ?></td>
                                    <td><?php echo e($row['difficulty']); ?></td>

                                    <td>
                                        <div class="actions">
                                            <a class="btn edit"
                                                href="exercise.php?edit=<?php echo (int) $row['id']; ?>#exercise-form">
                                                Edit
                                            </a>

                                            <form method="POST" data-confirm="delete">
                                                <input type="hidden" name="csrf" value="<?= e($_SESSION['exercise_csrf']) ?>">
                                                <input type="hidden" name="delete" value="1">
                                                <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
                                                <button class="btn delete" type="submit">
                                                    Delete
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="7" class="empty">
                                    No exercises have been added yet.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

    </main>

    <script src="assets/js/admin-pagination.js"></script>
    <script>
        function filterExerciseRows() {
            const keyword = document.getElementById('searchExercise').value.toLowerCase();
            const rows = document.querySelectorAll('#exerciseTable tr');

            // Mark the match (textContent also covers rows on other pages); pagination
            // then shows 10 matching rows per page.
            rows.forEach(function (row) {
                row.dataset.match = row.textContent.toLowerCase().includes(keyword) ? '1' : '0';
            });
            window.AdminPagination?.refresh('#exerciseListTable', { reset: true });
        }

        const theme = { background: '#1e1e1e', color: '#ffffff', confirmButtonColor: '#b8860b', cancelButtonColor: '#555555' };
        async function ask(title, text, verb) {
            if (!window.Swal) return window.confirm(title + '\n' + text);
            return (await Swal.fire({ ...theme, title, text, icon: 'question', showCancelButton: true, confirmButtonText: 'Yes, ' + verb, cancelButtonText: 'No, Cancel', allowOutsideClick: false })).isConfirmed;
        }
        function notify(title, text, icon) {
            if (window.Swal) return Swal.fire({ ...theme, title, text, icon });
            window.alert(text);
        }
        let busy = false;
        document.querySelectorAll('form[data-confirm]').forEach(form => {
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (busy || !form.reportValidity()) return;
                const action = form.dataset.confirm;
                const name = form.querySelector('[name="exercise_name"]');
                const file = form.querySelector('[name="image"]')?.files[0];
                const url = form.querySelector('[name="video_url"]');
                if (name && !name.value.trim()) { notify('Invalid input', 'Exercise name is required.', 'error'); return; }
                if (file && (file.size > 5 * 1024 * 1024 || !/\.(jpe?g|png|webp)$/i.test(file.name))) { notify('Invalid image', 'Use JPG, JPEG, PNG or WEBP, maximum 5 MB.', 'error'); return; }
                if (url && url.value.trim() && !/^https?:\/\//i.test(url.value.trim())) { notify('Invalid URL', 'Use an HTTP or HTTPS URL.', 'error'); return; }
                const options = { add: ['Add Exercise?', 'Save this new exercise?', 'Add'], update: ['Save Changes?', 'Update this exercise?', 'Update'], delete: ['Delete Exercise?', 'This exercise will be permanently deleted.', 'Delete'] };
                busy = true;
                try {
                    if (await ask(...options[action])) {
                        document.querySelectorAll('form[data-confirm] button[type="submit"]').forEach(b => b.disabled = true);
                        HTMLFormElement.prototype.submit.call(form);
                        return;
                    }
                } catch (err) { console.error(err); }
                busy = false;
            });
        });
        document.querySelector('.btn.cancel')?.addEventListener('click', async event => {
            event.preventDefault();
            if (busy) return;
            busy = true;
            try { if (await ask('Cancel Editing?', 'Unsaved changes will be lost.', 'Discard')) { location.href = 'exercise.php'; return; } } finally { busy = false; }
        });
        const errorMessage = <?= json_encode($error, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        const successMessage = <?= json_encode($notice, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        if (errorMessage) notify('Error', errorMessage, 'error');
        else if (successMessage) notify('Successful!', successMessage, 'success');
    </script>

</body>

</html>