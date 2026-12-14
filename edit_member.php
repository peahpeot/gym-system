
<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit();
}

if (strtolower(trim($_SESSION['role'] ?? '')) !== 'admin') {
    http_response_code(403);
    exit('Access denied.');
}

include('connection.php');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if (!$id) {
    header('Location: members.php');
    exit();
}

$stmt = $conn->prepare('SELECT * FROM members WHERE id = ?');
$stmt->bind_param('i', $id);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$row) {
    header('Location: members.php');
    exit();
}

$_SESSION['edit_member_csrf'] ??= bin2hex(random_bytes(32));

$error = '';
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update'])) {
    $name = trim($_POST['fullname'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $gender = $_POST['gender'] ?? '';

    $row['fullname'] = $name;
    $row['phone'] = $phone;
    $row['gender'] = $gender;

    if (!hash_equals($_SESSION['edit_member_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Invalid request. Please refresh the page.';
    } elseif ($name === '' || mb_strlen($name) > 100) {
        $error = 'Please enter a valid full name (maximum 100 characters).';
    } elseif (!preg_match('/^(?:01[0-9]{8,9}|\+601[0-9]{8,9})$/D', $phone)) {
        $error = 'Please enter a valid Malaysian mobile number without spaces or dashes.';
    } elseif (!in_array($gender, ['Male', 'Female'], true)) {
        $error = 'Please select a valid gender.';
    } else {
        try {
            $conn->begin_transaction();

            $stmt = $conn->prepare('UPDATE members SET fullname=?, phone=?, gender=? WHERE id=?');
            $stmt->bind_param('sssi', $name, $phone, $gender, $id);
            $stmt->execute();
            $stmt->close();

            if (!empty($row['user_id'])) {
                $uid = (int) $row['user_id'];
                $stmt = $conn->prepare("UPDATE users SET fullname=?, phone=?, gender=? WHERE id=? AND role='member'");
                $stmt->bind_param('sssi', $name, $phone, $gender, $uid);
                $stmt->execute();
                $stmt->close();
            }

            $conn->commit();

            $_SESSION['edit_member_success'] = $id;
            header('Location: edit_member.php?id=' . $id);
            exit();

        } catch (Throwable $e) {
            $conn->rollback();
            error_log('Edit member: ' . $e->getMessage());
            $error = 'Unable to update member. Please try again.';
        }
    }
}

if (($_SESSION['edit_member_success'] ?? null) === $id) {
    $success = true;
    unset($_SESSION['edit_member_success']);
}

function h($v)
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
}
?>

<!DOCTYPE html>
<html lang="ms">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Unique Plus Gym - Edit Member</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        :root {
            --gold: #b8860b;
            --gold-light: #d6a72c;
            --gold-dark: #966d09;
            --bg: #111111;
            --card: #1a1a1a;
            --text: #ffffff;
            --muted: #a5a5a5;
        }

        body {
            font-family: 'Urbanist', sans-serif;
            background:
                radial-gradient(circle at 15% 15%, rgba(184, 134, 11, 0.12), transparent 35%),
                radial-gradient(circle at 85% 85%, rgba(184, 134, 11, 0.08), transparent 35%),
                linear-gradient(135deg, #101010, #181818 55%, #101010);
            color: var(--text);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 25px;
            position: relative;
            overflow-x: hidden;
        }

        body::before {
            content: '';
            position: fixed;
            width: 350px;
            height: 350px;
            background: rgba(184, 134, 11, 0.07);
            filter: blur(100px);
            top: -120px;
            right: -100px;
            pointer-events: none;
        }

        .edit-container {
            width: 100%;
            max-width: 520px;
            background: linear-gradient(145deg, #202020, #171717);
            border-radius: 22px;
            padding: 42px;
            border: 1px solid rgba(184, 134, 11, 0.25);
            box-shadow:
                0 20px 50px rgba(0, 0, 0, 0.55),
                0 0 25px rgba(184, 134, 11, 0.04);
            position: relative;
            transition: transform 0.35s ease, box-shadow 0.35s ease, border-color 0.35s ease;
            animation: fadeUp 0.6s ease;
        }

        .edit-container:hover {
            transform: translateY(-6px);
            border-color: rgba(214, 167, 44, 0.55);
            box-shadow:
                0 28px 60px rgba(0, 0, 0, 0.65),
                0 0 30px rgba(184, 134, 11, 0.09);
        }

        @keyframes fadeUp {
            from {
                opacity: 0;
                transform: translateY(15px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .top-accent {
            width: 55px;
            height: 4px;
            background: linear-gradient(90deg, var(--gold), var(--gold-light));
            border-radius: 10px;
            margin-bottom: 22px;
        }

        h2 {
            font-size: 30px;
            font-weight: 800;
            margin-bottom: 7px;
            color: #ffffff;
            letter-spacing: -0.5px;
        }

        .sub-title {
            font-size: 12px;
            color: var(--gold-light);
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1.8px;
            margin-bottom: 32px;
        }

        .form-group {
            margin-bottom: 23px;
            text-align: left;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: 700;
            color: #c5c5c5;
            margin-bottom: 9px;
            letter-spacing: 0.3px;
        }

        .form-group input,
        .form-group select {
            width: 100%;
            padding: 15px 17px;
            background: #292929;
            border: 1px solid #414141;
            border-radius: 11px;
            font-size: 15px;
            font-weight: 600;
            color: #ffffff;
            outline: none;
            font-family: 'Urbanist', sans-serif;
            transition: all 0.25s ease;
        }

        .form-group input:hover,
        .form-group select:hover {
            border-color: rgba(184, 134, 11, 0.6);
            background: #303030;
        }

        .form-group input:focus,
        .form-group select:focus {
            border-color: var(--gold-light);
            background: #303030;
            box-shadow: 0 0 0 3px rgba(184, 134, 11, 0.13);
        }

        .form-group select option {
            background: #222222;
            color: #ffffff;
        }

        .action-buttons {
            display: flex;
            gap: 13px;
            margin-top: 32px;
        }

        .btn {
            flex: 1;
            padding: 14px;
            border-radius: 11px;
            font-size: 14px;
            font-weight: 800;
            cursor: pointer;
            text-transform: uppercase;
            letter-spacing: 0.7px;
            transition: all 0.25s ease;
            font-family: 'Urbanist', sans-serif;
            text-decoration: none;
            text-align: center;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        .btn-update {
            background: linear-gradient(135deg, #b8860b, #d6a72c);
            color: #111111;
            border: 1px solid transparent;
            box-shadow: 0 5px 15px rgba(184, 134, 11, 0.18);
        }

        .btn-update:hover {
            background: linear-gradient(135deg, #d6a72c, #e5bd54);
            transform: translateY(-3px);
            box-shadow: 0 9px 22px rgba(184, 134, 11, 0.3);
        }

        .btn-cancel {
            background: #252525;
            color: #dddddd;
            border: 1px solid #454545;
        }

        .btn-cancel:hover {
            background: #333333;
            color: #ffffff;
            border-color: #777777;
            transform: translateY(-3px);
            box-shadow: 0 8px 18px rgba(0, 0, 0, 0.3);
        }

        .btn:active {
            transform: translateY(-1px);
        }

        @media (max-width: 550px) {
            body {
                padding: 16px;
            }

            .edit-container {
                padding: 28px 23px;
            }

            h2 {
                font-size: 26px;
            }

            .action-buttons {
                flex-direction: column-reverse;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                animation-duration: 0.01ms !important;
                transition-duration: 0.01ms !important;
            }
        }
    </style>
</head>

<body>

    <div class="edit-container">

        <div class="top-accent"></div>

        <h2>Edit Member</h2>
        <div class="sub-title">Unique Plus Gym Management</div>

        <form method="POST" id="editMemberForm">

            <input type="hidden" name="update" value="1">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['edit_member_csrf']) ?>">

            <div class="form-group">
                <label for="fullname">Full Name</label>
                <input
                    type="text"
                    id="fullname"
                    name="fullname"
                    value="<?= h($row['fullname']) ?>"
                    maxlength="100"
                    required>
            </div>

            <div class="form-group">
                <label for="phone">Phone Number</label>
                <input
                    type="tel"
                    id="phone"
                    name="phone"
                    value="<?= h($row['phone']) ?>"
                    pattern="(01[0-9]{8,9}|\+601[0-9]{8,9})"
                    title="Enter a Malaysian mobile number without spaces or dashes"
                    maxlength="13"
                    required>
            </div>

            <div class="form-group">
                <label for="gender">Gender</label>
                <select id="gender" name="gender" required>
                    <option value="" <?= !in_array($row['gender'], ['Male', 'Female'], true) ? 'selected' : '' ?>>
                        Select Gender
                    </option>
                    <option value="Male" <?= $row['gender'] === 'Male' ? 'selected' : '' ?>>Male</option>
                    <option value="Female" <?= $row['gender'] === 'Female' ? 'selected' : '' ?>>Female</option>
                </select>
            </div>

            <div class="action-buttons">
                <a href="members.php" id="cancelEdit" class="btn btn-cancel">Cancel</a>
                <button type="submit" class="btn btn-update">Update</button>
            </div>

        </form>
    </div>

    <script>
        const form = document.getElementById('editMemberForm');

        const theme = {
            background: '#1e1e1e',
            color: '#ffffff',
            confirmButtonColor: '#b8860b',
            cancelButtonColor: '#555555',
            reverseButtons: true,
            allowOutsideClick: false
        };

        const snapshot = () => JSON.stringify(
            ['fullname', 'phone', 'gender'].map(n => form.elements[n].value)
        );

        const original = snapshot();

        async function ask(title, text, yes) {
            if (!window.Swal) return window.confirm(title + '\n' + text);

            const result = await Swal.fire({
                ...theme,
                title,
                text,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: yes,
                cancelButtonText: 'No, Cancel'
            });

            return result.isConfirmed;
        }

        async function notify(title, text, icon) {
            if (!window.Swal) {
                window.alert(title + '\n' + text);
                return;
            }

            await Swal.fire({
                ...theme,
                title,
                text,
                icon,
                confirmButtonText: 'OK'
            });
        }

        let submitting = false;

        form.addEventListener('submit', async e => {
            e.preventDefault();

            if (submitting) return;

            if (!form.elements.fullname.value.trim()) {
                await notify('Invalid Name', 'Please enter your full name.', 'error');
                return;
            }

            submitting = true;

            if (await ask(
                'Update Member?',
                'Are you sure you want to save these changes?',
                'Yes, Update'
            )) {
                if (form.reportValidity()) {
                    HTMLFormElement.prototype.submit.call(form);
                    return;
                }
            }

            submitting = false;
        });

        document.getElementById('cancelEdit').addEventListener('click', async e => {
            if (snapshot() === original) return;

            e.preventDefault();

            if (await ask(
                'Discard Changes?',
                'Your unsaved changes will be lost.',
                'Yes, Discard'
            )) {
                window.location.href = 'members.php';
            }
        });

        <?php if ($error !== ''): ?>
            notify(
                'Update Failed',
                <?= json_encode($error, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                'error'
            );
        <?php elseif ($success): ?>
            notify(
                'Successful!',
                'Member information updated successfully.',
                'success'
            ).then(() => window.location.href = 'members.php');
        <?php endif; ?>
    </script>

</body>
</html>
