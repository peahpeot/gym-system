<?php
session_start();

include("connection.php");

$error_message = "";
// signup.php redirects here with ?status=success after the account is created.
$registration_success = ($_GET['status'] ?? '') === 'success';

if (isset($_POST['login'])) {
    $email = mysqli_real_escape_string($conn, $_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if (!empty($email) && !empty($password)) {
        $query = "SELECT * FROM users WHERE email = '$email' LIMIT 1";
        $result = mysqli_query($conn, $query);

        if ($result && mysqli_num_rows($result) > 0) {
            $user_data = mysqli_fetch_assoc($result);
            $stored_password = $user_data['password'];
            $is_hashed = password_get_info($stored_password)['algo'] !== null;
            $password_valid = $is_hashed
                ? password_verify($password, $stored_password)
                : hash_equals($stored_password, $password);

            if ($password_valid) {
                session_regenerate_id(true);
                $_SESSION['user_id'] = $user_data['id'];
                $_SESSION['role'] = $user_data['role'];
                $_SESSION['fullname'] = $user_data['fullname'];

                if (strtolower(trim($user_data['role'])) === 'admin') {
                    header("Location: dashboard.php");
                    exit();
                } elseif (strtolower(trim($user_data['role'])) === 'member') {
                    header("Location: member_subscription.php");
                    exit();
                } else {
                    $error_message = "Your account role is not configured. Please contact the administrator.";
                }
            } else {
                $error_message = "Email or password is incorrect!";
            }
        } else {
            $error_message = "Account does not exist!";
        }
    } else {
        $error_message = "Please fill in all fields!";
    }
}
?>
<!DOCTYPE html>
<html lang="ms">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Unique Plus Gym - Login</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --gold: #c99a24;
            --gold-light: #e0b84f;
            --gold-hover: #a87908;
            --dark: #0e0e0e;
            --panel: rgba(21, 21, 21, .94);
            --muted: #aaa49a;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            min-height: 100vh;
            min-height: 100svh;
            display: flex;
            align-items: center;
            justify-content: flex-end;
            padding: 40px 10%;
            font-family: 'Urbanist', sans-serif;
            color: #fff;
            background:
                linear-gradient(90deg, rgba(8,8,8,.30), rgba(8,8,8,.58)),
                url('gym_photo/bg-gym.jpg') no-repeat center center;
            background-size: cover;
            position: relative;
        }

        body::before {
            content: "";
            position: fixed;
            inset: 0;
            pointer-events: none;
            background: radial-gradient(ellipse at 78% 48%, rgba(201,154,36,.13), transparent 38%);
        }

        .login-card {
            position: relative;
            z-index: 1;
            width: min(450px, 100%);
            padding: 42px 40px;
            text-align: center;
            border-radius: 20px;
            background: linear-gradient(145deg, rgba(29,29,29,.97), rgba(13,13,13,.97));
            border: 1px solid rgba(201,154,36,.30);
            border-top: 3px solid var(--gold);
            box-shadow: 0 22px 55px rgba(0,0,0,.48), 0 0 28px rgba(201,154,36,.08), inset 0 1px 0 rgba(255,255,255,.06);
            backdrop-filter: blur(10px);
        }

        .logo-area { margin-bottom: 25px; }
        .logo-area img {
            width: 145px;
            max-width: 60%;
            height: auto;
            filter: drop-shadow(0 5px 12px rgba(0,0,0,.25));
        }

        .welcome-text {
            color: #fff;
            font-size: 30px;
            font-weight: 800;
            letter-spacing: -.7px;
            margin-bottom: 8px;
        }
        .welcome-text span {
            color: var(--gold-light);
            text-shadow: 0 2px 16px rgba(201,154,36,.18);
        }
        .sub-text {
            color: var(--muted);
            font-size: 14px;
            font-weight: 500;
            margin-bottom: 30px;
        }

        .error-box {
            background: rgba(220,53,69,.11);
            border: 1px solid rgba(220,90,100,.55);
            color: #f0a0a7;
            padding: 12px 14px;
            border-radius: 10px;
            font-size: 14px;
            line-height: 1.5;
            margin-bottom: 20px;
            font-weight: 600;
            text-align: left;
        }

        /* Same shape as .error-box, for the registration confirmation. */
        .success-box {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            background: rgba(40,167,69,.12);
            border: 1px solid rgba(92,190,120,.55);
            color: #a6e3b6;
            padding: 12px 14px;
            border-radius: 10px;
            font-size: 14px;
            line-height: 1.5;
            margin-bottom: 20px;
            font-weight: 600;
            text-align: left;
        }
        .success-box i { margin-top: 3px; color: #6fd08c; }

        .input-group { margin-bottom: 18px; position: relative; }
        .input-group input {
            width: 100%;
            padding: 16px 50px 16px 18px;
            background: linear-gradient(145deg, #f5f3ee, #dedbd3);
            border: 1px solid rgba(201,154,36,.16);
            border-radius: 10px;
            font-size: 15px;
            font-weight: 600;
            color: #171717;
            outline: none;
            font-family: 'Urbanist', sans-serif;
            transition: border-color .2s ease, box-shadow .2s ease, background .2s ease;
        }
        .input-group input::placeholder { color: #77736b; font-weight: 500; }
        .input-group input:focus {
            border-color: var(--gold);
            box-shadow: 0 0 0 3px rgba(201,154,36,.16);
            background: #fff;
        }

        .toggle-password {
            position: absolute;
            right: 18px;
            top: 50%;
            transform: translateY(-50%);
            cursor: pointer;
            color: #77736b;
            font-size: 16px;
            transition: color .2s ease;
            z-index: 2;
        }
        .toggle-password:hover { color: var(--gold-hover); }

        .btn-login {
            width: 100%;
            padding: 16px;
            margin-top: 10px;
            background: linear-gradient(115deg, #e0b84f 0%, #c99a24 58%, #a87908 100%);
            color: #17130a;
            border: 1px solid rgba(255,226,153,.35);
            border-radius: 10px;
            font-size: 15px;
            font-weight: 800;
            cursor: pointer;
            text-transform: uppercase;
            letter-spacing: .8px;
            font-family: 'Urbanist', sans-serif;
            box-shadow: inset 0 1px 0 rgba(255,255,255,.25), 0 7px 17px rgba(0,0,0,.25);
            transition: transform .2s ease, box-shadow .2s ease, filter .2s ease;
        }
        .btn-login:hover {
            filter: brightness(1.08);
            transform: translateY(-2px);
            box-shadow: 0 10px 22px rgba(201,154,36,.22), inset 0 1px 0 rgba(255,255,255,.28);
        }
        .btn-login:active { transform: translateY(0) scale(.99); }
        .btn-login:focus-visible, .toggle-password:focus-visible {
            outline: 2px solid var(--gold-light);
            outline-offset: 4px;
        }

        .footer-links {
            margin-top: 27px;
            font-size: 13px;
            color: #aaa49a;
            font-weight: 500;
        }
        .footer-links a {
            color: var(--gold-light);
            text-decoration: none;
            font-weight: 800;
            margin-left: 4px;
            transition: color .2s ease;
        }
        .footer-links a:hover { color: #f0d17c; text-decoration: underline; }

        @media (max-width: 700px) {
            body {
                justify-content: center;
                padding: 24px 16px;
                background-position: center;
            }
            .login-card { padding: 34px 25px; border-radius: 17px; }
            .welcome-text { font-size: 27px; }
        }
        @media (max-width: 380px) {
            .login-card { padding: 30px 20px; }
            .logo-area img { width: 125px; }
        }
    </style>
</head>
<body>
    <div class="login-card">
        <div class="logo-area">
            <img src="gym_photo/logo.png" alt="Unique Plus Gym Logo">
        </div>

        <div class="welcome-text">Welcome <span>Back</span></div>
        <div class="sub-text">Log in to your account</div>

        <?php if (!empty($error_message)): ?>
            <div class="error-box" role="alert"><?php echo htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php elseif ($registration_success): ?>
            <div class="success-box" role="status">
                <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                <span>Registration successful! Your account has been created. Please log in to continue.</span>
            </div>
        <?php endif; ?>

        <form action="login.php" method="POST" autocomplete="off">
            <div class="input-group">
                <input type="email" name="email" placeholder="Enter your email" autocomplete="off" required>
            </div>

            <div class="input-group">
                <input type="password" id="password" name="password" placeholder="Enter your password" autocomplete="off" required>
                <i class="fa-solid fa-eye toggle-password" id="togglePassword" role="button" tabindex="0" aria-label="Show password"></i>
            </div>

            <button type="submit" name="login" class="btn-login">Log In</button>
        </form>

        <div class="footer-links">
            Don't have an account?
            <a href="signup.php">Sign up</a>
        </div>
    </div>

    <script>
        const togglePassword = document.querySelector('#togglePassword');
        const password = document.querySelector('#password');

        function changePasswordVisibility() {
            const isPassword = password.getAttribute('type') === 'password';
            password.setAttribute('type', isPassword ? 'text' : 'password');
            togglePassword.classList.toggle('fa-eye-slash', isPassword);
            togglePassword.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
        }

        togglePassword.addEventListener('click', changePasswordVisibility);
        togglePassword.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                changePasswordVisibility();
            }
        });

        // Show the registration message once: drop ?status=success so a reload does not repeat it.
        if (document.querySelector('.success-box') && window.history.replaceState) {
            window.history.replaceState(null, '', 'login.php');
        }
    </script>
</body>
</html>
