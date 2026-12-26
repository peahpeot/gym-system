<?php
include("connection.php");

$error = '';

if (isset($_POST['signup'])) {

    $fullname = trim($_POST['fullname'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $nric = trim($_POST['nric'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    // 1. Validate input
    if (
        $fullname === '' ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        !preg_match('/^[0-9]{12}$/', $nric)
    ) {
        $error = "Please enter valid registration details.";

    } elseif (strlen($password) < 8) {
        $error = "Password must contain at least 8 characters.";

    } elseif ($password !== $confirm_password) {
        $error = "Passwords do not match.";

    } else {

        // 2. Check whether email or NRIC already exists
        $check = $conn->prepare(
            "SELECT 1 FROM users
             WHERE email = ? OR nric = ?
             LIMIT 1"
        );

        $check->bind_param("ss", $email, $nric);
        $check->execute();
        $existingUser = $check->get_result()->fetch_assoc();
        $check->close();

        $checkMember = $conn->prepare(
            "SELECT 1 FROM members
             WHERE email = ? OR nric = ?
             LIMIT 1"
        );

        $checkMember->bind_param("ss", $email, $nric);
        $checkMember->execute();
        $existingMember = $checkMember->get_result()->fetch_assoc();
        $checkMember->close();

        if ($existingUser || $existingMember) {
            $error = "Email or NRIC is already registered.";

        } else {

            // 3. Hash password
            $hashedPassword = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            try {

                // 4. Start transaction
                $conn->begin_transaction();

                // 5. Create login account
                $role = 'member';

                $stmt = $conn->prepare(
                    "INSERT INTO users
                     (fullname, email, nric, password, role)
                     VALUES (?, ?, ?, ?, ?)"
                );

                $stmt->bind_param(
                    "sssss",
                    $fullname,
                    $email,
                    $nric,
                    $hashedPassword,
                    $role
                );

                $stmt->execute();

                $userId = $conn->insert_id;
                $stmt->close();

                // 6. Create member profile
                $status = 'Active';
                $category = 'General';

                $stmt = $conn->prepare(
                    "INSERT INTO members
                     (user_id, fullname, nric, email,
                      status, membership_category)
                     VALUES (?, ?, ?, ?, ?, ?)"
                );

                $stmt->bind_param(
                    "isssss",
                    $userId,
                    $fullname,
                    $nric,
                    $email,
                    $status,
                    $category
                );

                $stmt->execute();

                $memberId = $conn->insert_id;
                $stmt->close();

                // 7. Generate member code
                $memberCode = 'UPG' . str_pad(
                    (string) $memberId,
                    3,
                    '0',
                    STR_PAD_LEFT
                );

                $stmt = $conn->prepare(
                    "UPDATE members
                     SET member_code = ?
                     WHERE id = ?"
                );

                $stmt->bind_param(
                    "si",
                    $memberCode,
                    $memberId
                );

                $stmt->execute();
                $stmt->close();

                // 8. Save both records
                $conn->commit();

                header("Location: login.php?status=success");
                exit();

            } catch (Throwable $e) {

                $conn->rollback();

                error_log(
                    "Signup error: " . $e->getMessage()
                );

                $error = "Registration failed. Please try again.";
            }
        }
    }
}
?>


<!DOCTYPE html>
<html lang="ms">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Uniques Plus Gym - Sign Up</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;600;700&display=swap" rel="stylesheet">

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: 'Urbanist', sans-serif;
            height: 100vh;
            display: flex;
            justify-content: center;
            /* Memosisikan kad di tengah-tengah skrin */
            align-items: center;
            /* Latar belakang imej gim yang sama seperti login page menggunakan folder gym_photo */
            background: linear-gradient(rgba(0, 0, 0, 0.75), rgba(0, 0, 0, 0.65)),
                url('gym_photo/bg-gym.jpg') no-repeat center center;
            background-size: cover;
        }

        /* KAD PENDAFTARAN MELINTANG (Sama seperti Figma Desktop-2) */
        .signup-container {
            width: 850px;
            background: rgba(17, 17, 17, 0.95);
            /* Hitam pekat legap */
            padding: 50px;
            border-radius: 24px;
            box-shadow: 0px 20px 50px rgba(0, 0, 0, 0.6);
            border: 1px solid rgba(255, 255, 255, 0.05);
            display: flex;
            /* Membahagikan kad kepada form (kiri) dan logo/action (kanan) */
            gap: 40px;
        }

        /* BAHAGIAN KIRI (FORM INPUT) */
        .form-section {
            flex: 1.2;
        }

        .form-section h2 {
            color: #ffffff;
            font-size: 32px;
            font-weight: 700;
            margin: 0 0 5px 0;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .form-section h2 span {
            color: #b8860b;
            /* Warna Emas/Coklat Uniques Plus */
        }

        .form-section p.subtitle {
            color: #888888;
            font-size: 14px;
            margin: 0 0 30px 0;
        }

        .input-group {
            margin-bottom: 15px;
        }

        input {
            width: 100%;
            padding: 16px 20px;
            background: #e9eff6;
            /* Warna kelabu lembut input mengikut reka bentuk anda */
            border: none;
            border-radius: 8px;
            font-size: 15px;
            font-family: 'Urbanist', sans-serif;
            color: #111111;
            font-weight: 600;
            outline: none;
            transition: background 0.2s;
        }

        input::placeholder {
            color: #7a869a;
        }

        input:focus {
            background: #dbe2ec;
        }

        /* BAHAGIAN KANAN (LOGO & ACTION) */
        .action-section {
            flex: 0.8;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            border-left: 1px solid rgba(255, 255, 255, 0.05);
            /* Garisan pembahagi halus */
            padding-left: 40px;
        }

        /* LOGO TUKAR SAIZ DI SINI (Ikut saiz kegemaran anda) */
        .logo-area {
            margin-bottom: 35px;
            text-align: center;
        }

        .logo-area img {
            width: 180px;
            /* Saiz sepadan 180px yang kita tetapkan sebelum ini */
            height: auto;
        }

        /* BUTANG SIGN UP EMAS */
        button {
            width: 100%;
            padding: 16px;
            border: none;
            background: #b8860b;
            /* Warna Emas Uniques Plus */
            color: #111111;
            border-radius: 8px;
            cursor: pointer;
            font-size: 16px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1px;
            transition: background 0.2s;
            margin-bottom: 20px;
        }

        button:hover {
            background: #966d09;
        }

        /* PAUTAN LOGIN (Already have an account?) */
        .login-link {
            font-size: 13px;
            color: #888888;
            text-align: center;
        }

        .login-link a {
            color: #3b82f6;
            /* Warna biru pautan sepadan Figma anda */
            text-decoration: none;
            font-weight: 600;
        }

        .login-link a:hover {
            text-decoration: underline;
        }

        /* PAPARAN RALAT */
        .error {
            color: #ff4d4d;
            background: rgba(255, 77, 77, 0.1);
            padding: 12px;
            border-radius: 8px;
            font-size: 14px;
            margin-top: 15px;
            border: 1px solid rgba(255, 77, 77, 0.2);
            text-align: center;
        }
    

        /* Dashboard V3 visual theme - signup page */
        :root {
            --gold: #c99a24;
            --gold-soft: #e0b84f;
            --gold-hover: #a87908;
            --surface: #d8d5ce;
            --surface-light: #f5f3ee;
        }

        body {
            min-height: 100vh;
            height: auto;
            padding: 36px 20px;
            background:
                radial-gradient(circle at 18% 15%, rgba(201,154,36,.13), transparent 34%),
                linear-gradient(rgba(8,8,8,.78), rgba(8,8,8,.88)),
                url('gym_photo/bg-gym.jpg') no-repeat center center;
            background-size: cover;
            background-attachment: fixed;
        }

        .signup-container {
            width: min(920px, 100%);
            padding: 48px;
            gap: 42px;
            background: linear-gradient(145deg, rgba(29,27,23,.98), rgba(15,15,15,.98));
            border: 1px solid rgba(201,154,36,.28);
            border-radius: 20px;
            box-shadow: 0 24px 60px rgba(0,0,0,.52), 0 0 34px rgba(201,154,36,.07);
            position: relative;
            overflow: hidden;
        }

        .signup-container::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 4px;
            background: linear-gradient(90deg, #a87908, #e0b84f, #c99a24);
        }

        .form-section h2 {
            font-size: 34px;
            letter-spacing: .7px;
        }

        .form-section h2 span { color: var(--gold-soft); }

        .form-section p.subtitle {
            color: #aaa69d;
            line-height: 1.6;
            margin-bottom: 28px;
        }

        .input-group { margin-bottom: 14px; }

        input {
            padding: 15px 18px;
            background: linear-gradient(180deg, var(--surface-light), var(--surface));
            border: 1px solid rgba(17,17,17,.10);
            border-radius: 10px;
            color: #171717;
            box-shadow: inset 0 1px 2px rgba(0,0,0,.04);
        }

        input::placeholder { color: #77736b; }

        input:focus {
            background: #fff;
            border-color: var(--gold);
            box-shadow: 0 0 0 3px rgba(201,154,36,.18);
        }

        .action-section {
            border-left: 1px solid rgba(201,154,36,.22);
            padding-left: 42px;
        }

        .logo-area { margin-bottom: 38px; }
        .logo-area img { max-width: 100%; filter: drop-shadow(0 8px 18px rgba(0,0,0,.28)); }

        button {
            padding: 16px 20px;
            color: #17130a;
            background: linear-gradient(135deg, var(--gold-soft), var(--gold), var(--gold-hover));
            border: 1px solid rgba(255,255,255,.16);
            border-radius: 10px;
            box-shadow: 0 8px 20px rgba(201,154,36,.20);
            font-weight: 800;
            transition: transform .2s ease, box-shadow .2s ease, filter .2s ease;
        }

        button:hover {
            background: linear-gradient(135deg, #ebc968, #d5a52e, #b98712);
            transform: translateY(-2px);
            box-shadow: 0 12px 25px rgba(201,154,36,.27);
        }

        button:focus-visible, .login-link a:focus-visible {
            outline: 3px solid rgba(224,184,79,.55);
            outline-offset: 3px;
        }

        .login-link { color: #aaa69d; line-height: 1.7; }
        .login-link a { color: var(--gold-soft); font-weight: 700; }
        .login-link a:hover { color: #f0cf75; }

        .error {
            color: #8f2424;
            background: #fff0f0;
            border: 1px solid rgba(192,57,43,.22);
            border-left: 4px solid #c0392b;
            border-radius: 9px;
            text-align: left;
            font-weight: 600;
        }

        @media (max-width: 760px) {
            body { padding: 22px 14px; }
            .signup-container {
                width: min(520px, 100%);
                padding: 34px 25px;
                flex-direction: column;
                gap: 26px;
            }
            .form-section h2 { font-size: 29px; }
            .action-section {
                border-left: 0;
                border-top: 1px solid rgba(201,154,36,.22);
                padding: 28px 0 0;
                width: 100%;
            }
            .logo-area { margin-bottom: 24px; }
            .logo-area img { width: 190px !important; }
        }

        @media (max-width: 420px) {
            .signup-container { padding: 28px 19px; border-radius: 16px; }
            .form-section h2 { font-size: 25px; }
            input { padding: 14px 15px; font-size: 14px; }
        }

    </style>
</head>

<body>

    <div class="signup-container">

        <div class="form-section">
            <h2>Create Your <span>Account</span></h2>
            <p class="subtitle">Join the Uniques Plus Gym family today!</p>

            <form method="POST" autocomplete="off">
                <div class="input-group">
                    <input type="text" name="fullname" placeholder="Full Name" required>
                </div>

                <div class="input-group">
                    <input type="email" name="email" placeholder="Email Address" autocomplete="new-password" required>
                </div>


                <div class="input-group">
                    <input type="text" name="nric" placeholder="NRIC (12 digits)" maxlength="12" pattern="[0-9]{12}"
                        title="Please enter 12 digits without dashes" required>
                </div>


                <div class="input-group">
                    <input type="password" name="password" placeholder="Password" autocomplete="new-password" required>
                </div>

                <div class="input-group">
                    <input type="password" name="confirm_password" placeholder="Confirm Password"
                        autocomplete="new-password" required>
                </div>

                <?php
                // Only show the box when there is an actual error ($error is always set, empty by default).
                if ($error !== '') {
                    echo "<div class='error' role='alert'>" . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . "</div>";
                }
                ?>
        </div>

        <div class="action-section">
            <div class="logo-area">
                <img src="gym_photo/logo.png" alt="Uniques Plus Gym Logo" style="width: 240px; height: auto;">
            </div>

            <button type="submit" name="signup">Sign Up</button>
            </form>

            <div class="login-link">
                Already have an account? <a href="login.php">Log in</a>
            </div>
        </div>

    </div>

</body>

</html>