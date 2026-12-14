<?php
session_start();
require_once "connection.php";

/* =========================================
   SECURITY CHECK
========================================= */
if (
    !isset($_SESSION['user_id']) ||
    !isset($_SESSION['role']) ||
    strtolower($_SESSION['role']) !== 'member'
) {
    header("Location: login.php");
    exit();
}

/* =========================================
   GET MEMBER INFORMATION
========================================= */
$user_id = (int) $_SESSION['user_id'];

$member_stmt = mysqli_prepare(
    $conn,
    "SELECT fullname FROM members WHERE user_id = ? LIMIT 1"
);

mysqli_stmt_bind_param($member_stmt, "i", $user_id);
mysqli_stmt_execute($member_stmt);

$member_result = mysqli_stmt_get_result($member_stmt);
$member = mysqli_fetch_assoc($member_result);

if (!$member) {
    die("Member profile not found. Please contact the gym administrator.");
}

$member_name = $member['fullname'];
$membership_category = 'General'; // Exercise Finder does not require membership category data.
$current_page = basename($_SERVER['PHP_SELF']);

/* =========================================
   GET EXERCISES FROM DATABASE
========================================= */
$exercise_query = mysqli_query(
    $conn,
    "SELECT id, exercise_code, exercise_name, target_area,
            category, difficulty, description, image, video_url
     FROM exercises
     ORDER BY id DESC"
);

if (!$exercise_query) {
    die("Unable to retrieve exercises: " . mysqli_error($conn));
}

$exercises = [];
$target_areas = [];

while ($row = mysqli_fetch_assoc($exercise_query)) {
    $exercises[] = $row;

    if (!empty($row['target_area'])) {
        $target_areas[] = trim($row['target_area']);
    }
}

$target_areas = array_values(array_unique($target_areas));
sort($target_areas);

function escapeHTML($value)
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/*
  Database image examples:
  exercise_images/EX001_123456.webp

  The image path is saved by the admin page.
*/
function getExerciseImage($image)
{
    $image = trim((string) $image);

    if ($image === '') {
        return '';
    }

    // Prevent an uploaded path from pointing outside the project.
    $image = str_replace('\\', '/', $image);
    $image = ltrim($image, '/');

    if (strpos($image, '..') !== false) {
        return '';
    }

    // Support database records that contain only the filename.
    if (strpos($image, '/') === false) {
        $image = 'exercise_images/' . $image;
    }

    return $image;
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Exercise Finder - Unique Plus Gym</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        :root {
            --black: #111111;
            --panel: #181818;
            --gold: #b8860b;
            --gold-light: #d6a52a;
            --white: #ffffff;
            --grey: #aaaaaa;
            --page: #f3f3f3;
        }

        body {
            font-family: 'Urbanist', sans-serif;
            background: var(--page);
            color: #222;
        }

        /* TOP HEADER - consistent with Member Payment */
        .top-header {
            height: 90px;
            background: #111111;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 35px;
            color: white;
        }

        .menu-btn {
            background: transparent;
            border: 0;
            font-size: 28px;
            cursor: pointer;
            color: white;
        }

        .logo-title {
            font-size: 22px;
            font-weight: 800;
        }

        .logo-title span { color: #b8860b; }

        .header-actions {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .reminder-btn {
            width: 48px;
            height: 48px;
            border: 2px solid #b8860b;
            border-radius: 50%;
            background: transparent;
            color: #b8860b;

            display: flex;
            align-items: center;
            justify-content: center;

            font-size: 21px;
            cursor: pointer;
            transition: 0.2s;
        }

        .reminder-btn:hover {
            background: #b8860b;
            color: #111111;
            transform: scale(1.05);
        }

        .profile-btn {
            width: 48px;
            height: 48px;
            border: none;
            border-radius: 50%;
            background: #b8860b;
            color: #111111;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 22px;
            cursor: pointer;
            transition: 0.2s;
        }

        .profile-btn:hover {
            background: #d3a31a;
            transform: scale(1.05);
        }

        @media (max-width: 768px) {
            .top-header { height: 75px; padding: 0 22px; }
            .logo-title { font-size: 18px; }
            .reminder-btn, .profile-btn { width: 42px; height: 42px; font-size: 19px; }
            .header-actions { gap: 8px; }
        }

        @media (max-width: 420px) {
            .top-header { padding: 0 12px; }
            .logo-title { font-size: 15px; letter-spacing: 0; }
            .menu-btn { font-size: 24px; }
            .reminder-btn, .profile-btn { width: 36px; height: 36px; font-size: 17px; }
            .header-actions { gap: 6px; }
        }

        /* SIDEBAR */
        .sidebar {
            position: fixed;
            top: 0;
            left: -330px;
            width: 310px;
            height: 100vh;
            padding: 25px 20px;
            background: #151515;
            color: white;
            z-index: 2000;
            transition: left .3s ease;
            overflow-y: auto;
            box-shadow: 5px 0 20px rgba(0, 0, 0, .3);
        }

        .sidebar.active {
            left: 0;
        }

        .sidebar-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 30px;
        }

        .sidebar-header h2 {
            font-size: 25px;
            font-weight: 800;
        }

        .sidebar-header h2 span {
            color: var(--gold);
        }

        .close-btn {
            background: transparent;
            border: none;
            color: white;
            font-size: 27px;
            cursor: pointer;
        }

        .member-profile {
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 16px;
            margin-bottom: 28px;
            border-radius: 14px;
            background: #252525;
        }

        .member-avatar {
            width: 48px;
            height: 48px;
            flex-shrink: 0;
            border-radius: 50%;
            background: var(--gold);
            color: var(--black);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 21px;
        }

        .member-details {
            min-width: 0;
        }

        .member-details h3 {
            font-size: 16px;
            margin-bottom: 4px;
            overflow-wrap: anywhere;
        }

        .member-details p {
            font-size: 13px;
            color: var(--grey);
        }

        .menu-list {
            display: flex;
            flex-direction: column;
            gap: 9px;
        }

        .menu-item {
            display: flex;
            align-items: center;
            gap: 16px;
            padding: 15px 17px;
            color: #e8e8e8;
            border-radius: 11px;
            text-decoration: none;
            font-size: 16px;
            font-weight: 600;
            transition: .2s;
        }

        .menu-item i {
            width: 22px;
            text-align: center;
        }

        .menu-item:hover {
            background: #252525;
        }

        .menu-item.active {
            background: var(--gold);
            color: var(--black);
            font-weight: 800;
        }

        .overlay {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, .55);
            z-index: 1500;
            display: none;
        }

        .overlay.active {
            display: block;
        }

        /* MAIN */
        .main-container {
            width: 100%;
            max-width: 1100px;
            margin: 0 auto;
            padding: 35px 30px 100px;
        }

        .page-header {
            margin-bottom: 28px;
        }

        .page-header h1 {
            font-size: 34px;
            font-weight: 800;
            margin-bottom: 8px;
        }

        .page-header h1 span {
            color: var(--gold);
        }

        .page-header p {
            color: #777;
            font-size: 16px;
            line-height: 1.6;
        }

        /* SEARCH */
        .search-section {
            background: white;
            padding: 20px;
            border-radius: 16px;
            box-shadow: 0 8px 25px rgba(0, 0, 0, .05);
            margin-bottom: 28px;
        }

        .search-box {
            position: relative;
        }

        .search-box i {
            position: absolute;
            left: 17px;
            top: 50%;
            transform: translateY(-50%);
            color: #888;
        }

        .search-box input {
            width: 100%;
            padding: 15px 18px 15px 46px;
            border: 1px solid #ddd;
            border-radius: 11px;
            outline: none;
            font-family: inherit;
            font-size: 15px;
        }

        .search-box input:focus {
            border-color: var(--gold);
            box-shadow: 0 0 0 3px rgba(184, 134, 11, .1);
        }

        /* FILTERS */
        .filter-section {
            margin-bottom: 30px;
        }

        .section-title {
            font-size: 22px;
            font-weight: 800;
            margin-bottom: 15px;
        }

        .filter-buttons {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }

        .filter-btn {
            padding: 10px 17px;
            border: 1px solid #ddd;
            border-radius: 25px;
            background: white;
            color: #333;
            font-family: inherit;
            font-size: 14px;
            font-weight: 700;
            cursor: pointer;
            transition: .2s;
        }

        .filter-btn:hover {
            border-color: var(--gold);
        }

        .filter-btn.active {
            background: var(--gold);
            border-color: var(--gold);
            color: #111;
        }

        /* RESULT COUNT */
        .results-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-bottom: 18px;
        }

        .results-heading h2 {
            font-size: 23px;
            font-weight: 800;
        }

        .results-count {
            font-size: 14px;
            color: #777;
        }

        /* EXERCISE GRID */
        .exercise-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 24px;
        }

        .exercise-card {
            background: white;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 8px 24px rgba(0, 0, 0, .06);
            transition: transform .2s, box-shadow .2s;
            min-width: 0;
        }

        .exercise-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 28px rgba(0, 0, 0, .1);
        }

        .exercise-image {
            width: 100%;
            height: 205px;
            background: #222;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .exercise-image img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }

        .image-placeholder {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 10px;
            color: #aaa;
            height: 100%;
            width: 100%;
        }

        .image-placeholder i {
            font-size: 42px;
            color: var(--gold);
        }

        .image-placeholder p {
            font-size: 13px;
        }

        .exercise-content {
            padding: 20px;
        }

        .exercise-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 7px;
            margin-bottom: 12px;
        }

        .meta-tag {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            background: #f1e8d0;
            color: #755400;
            font-size: 11px;
            font-weight: 800;
        }

        .difficulty {
            background: #eeeeee;
            color: #444;
        }

        .exercise-content h3 {
            font-size: 21px;
            font-weight: 800;
            margin-bottom: 9px;
            overflow-wrap: anywhere;
        }

        .exercise-code {
            font-size: 12px;
            color: #999;
            margin-bottom: 10px;
        }

        .exercise-description {
            color: #666;
            font-size: 14px;
            line-height: 1.7;
            min-height: 48px;
            overflow-wrap: anywhere;
        }

        .exercise-info {
            border-top: 1px solid #eee;
            margin-top: 15px;
            padding-top: 13px;
            font-size: 13px;
            color: #666;
        }

        .exercise-info i {
            color: var(--gold);
            margin-right: 6px;
        }

        .watch-btn {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 9px;
            width: 100%;
            margin-top: 18px;
            padding: 12px 15px;
            border-radius: 9px;
            background: var(--black);
            color: white;
            text-decoration: none;
            font-family: inherit;
            font-size: 14px;
            font-weight: 800;
            transition: .2s;
        }

        .watch-btn:hover {
            background: var(--gold);
            color: #111;
        }

        .watch-btn.disabled {
            background: #ddd;
            color: #777;
            pointer-events: none;
        }

        /* EMPTY STATE */
        .empty-state {
            display: none;
            background: white;
            border-radius: 16px;
            padding: 50px 20px;
            text-align: center;
            color: #777;
        }

        .empty-state i {
            font-size: 42px;
            color: var(--gold);
            margin-bottom: 15px;
        }

        .empty-state h3 {
            color: #222;
            font-size: 21px;
            margin-bottom: 8px;
        }

        /* FLOATING QR BUTTON - MATCH MEMBER EQUIPMENT */
        .qr-area {
            position: fixed;
            right: 30px;
            bottom: 25px;
            z-index: 50;
        }

        .qr-button {
            width: 58px;
            height: 58px;
            border: none;
            border-radius: 12px;
            background: #eeeeee;
            color: #222;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 24px;
            cursor: pointer;
            box-shadow: 0 5px 15px rgba(0, 0, 0, .15);
            transition: .2s;
        }

        .qr-button:hover {
            background: #b8860b;
            color: #111;
            transform: scale(1.05);
        }

        /* MATCH PAYMENT HEADER ON MOBILE */
        @media (max-width: 768px) {
            .top-header { height: 75px; padding: 0 22px; }
            .logo-title { font-size: 18px; }
            .profile-btn, .reminder-btn { width: 42px; height: 42px; font-size: 19px; }
        }

        /* RESPONSIVE */
        @media (max-width: 1050px) {
            .exercise-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 650px) {
            .main-container {
                width: 100%;
                padding: 25px 16px 100px;
            }

            .page-header h1 {
                font-size: 28px;
            }

            .exercise-grid {
                grid-template-columns: 1fr;
            }

            .exercise-image {
                height: 220px;
            }

            .sidebar {
                width: min(310px, 85vw);
                left: calc(-1 * min(330px, 90vw));
            }

            .sidebar.active {
                left: 0;
            }

            .results-heading h2 {
                font-size: 19px;
            }

            .qr-area {
                right: 20px;
                bottom: 20px;
            }

            .qr-button {
                width: 52px;
                height: 52px;
                font-size: 22px;
            }
        }
    
/* =========================================================
   DASHBOARD V3 SHARED MEMBER THEME
   Shared palette and component styling for Member pages.
========================================================= */
:root {
    --gold: #c99a24;
    --gold-soft: #e0b84f;
    --gold-hover: #a87908;
    --surface: #d8d5ce;
    --surface-light: #f5f3ee;
    --line: rgba(17,17,17,.12);
    --shadow: 0 12px 28px rgba(0,0,0,.22);
}
html { scroll-behavior: smooth; }
body {
    background: #0e0e0e;
    color: #171717;
}
.top-header, .top-bar {
    background: linear-gradient(115deg,#090909 0%,#19150d 58%,#30230c 100%);
    border-bottom: 1px solid rgba(201,154,36,.28);
    box-shadow: 0 8px 24px rgba(0,0,0,.24);
}
.logo-title span, .sidebar-header h2 span { color: var(--gold-soft); }
.menu-btn { color:#f5f3ee; }
.profile-btn {
    background: linear-gradient(135deg,var(--gold-soft),var(--gold-hover));
    color:#111;
    box-shadow:0 5px 14px rgba(201,154,36,.22);
}
.profile-btn:hover { background:linear-gradient(135deg,#f0ce72,var(--gold)); }
.reminder-btn {
    border-color:var(--gold);
    color:var(--gold-soft);
}
.reminder-btn:hover { background:var(--gold); color:#111; }
.sidebar {
    background:linear-gradient(180deg,#17140e 0%,#101010 48%,#090909 100%);
    border-right:1px solid rgba(201,154,36,.24);
    box-shadow:8px 0 30px rgba(0,0,0,.42);
}
.sidebar-header { border-bottom:1px solid rgba(201,154,36,.2); padding-bottom:16px; }
.member-profile, .profile-card, .member-card {
    background:linear-gradient(135deg,#29251b,#1d1d1d);
    border:1px solid rgba(201,154,36,.22);
    border-radius:14px;
}
.profile-icon, .member-avatar, .large-profile-icon, .profile-member-icon {
    background:linear-gradient(135deg,var(--gold-soft),var(--gold-hover));
    color:#111;
    box-shadow:0 0 0 4px rgba(201,154,36,.12);
}
.menu-item {
    border:1px solid transparent;
    border-radius:10px;
    transition:background .2s ease,border-color .2s ease,transform .2s ease;
}
.menu-item:hover {
    background:rgba(201,154,36,.12);
    border-color:rgba(201,154,36,.2);
    transform:translateX(2px);
}
.menu-item.active {
    background:linear-gradient(110deg,#d5aa3d 0%,#a9780b 100%);
    color:#111;
    border-color:rgba(255,225,145,.38);
    box-shadow:0 6px 16px rgba(0,0,0,.2);
}
.overlay { backdrop-filter:blur(2px); }
.page-header, .page-title { margin-bottom:26px; }
.page-header h1, .page-title h1, .page-title {
    color:#f5f3ee;
    letter-spacing:.2px;
    text-shadow:0 2px 14px rgba(201,154,36,.12);
}
.page-header h1::after, .page-title h1::after {
    content:"";
    display:block;
    width:58px;
    height:3px;
    margin-top:11px;
    border-radius:4px;
    background:linear-gradient(90deg,var(--gold-soft),transparent);
}
.page-header p, .page-title p { color:#bdb8ac; }
.main, .main-content, .main-container {
    background:radial-gradient(ellipse at 85% 0%,rgba(201,154,36,.075),transparent 34%),#111;
}
.info-card, .account-card, .payment-section, .payment-history-item,
.reminder-card, .summary-card, .history-card, .exercise-card,
.equipment-card, .latest-card, .latest-box, .history-title,
.info-box, .membership-info, .student-note {
    background:linear-gradient(145deg,var(--surface-light) 0%,var(--surface) 100%);
    color:#171717;
    border:1px solid rgba(201,154,36,.24);
    border-radius:14px;
    box-shadow:var(--shadow);
}
.info-card, .account-card, .payment-section, .reminder-card,
.summary-card, .history-card, .latest-card, .latest-box, .info-box {
    position:relative;
    overflow:hidden;
}
.info-card::before, .account-card::before, .payment-section::before,
.reminder-card::before, .summary-card::before, .history-card::before,
.latest-card::before, .latest-box::before, .info-box::before {
    content:"";
    position:absolute;
    left:0; top:0; bottom:0;
    width:4px;
    background:linear-gradient(180deg,var(--gold-soft),var(--gold-hover));
}
.card-title, .membership-title, .section-title, .history-header h2,
.history-title h2, .latest-header h2, .account-card h2 {
    color:#171717;
}
.info-item, .info-row, .payment-row { border-color:var(--line); }
.info-label, .info-item label, .payment-label { color:#665b43; }
.info-value, .payment-value { color:#171717; }
input, select, textarea, .info-input, .info-select, .search-box input {
    border:1px solid rgba(17,17,17,.18);
    border-radius:9px;
    background:#fff;
    color:#171717;
}
input:focus, select:focus, textarea:focus, .info-input:focus, .info-select:focus {
    outline:none;
    border-color:var(--gold);
    box-shadow:0 0 0 3px rgba(201,154,36,.16);
}
.button, .pay-btn, .watch-btn, .renew-btn, .report-btn,
.edit-button, .save-button, .request-btn, .logout-btn {
    background:linear-gradient(115deg,#d5aa3d 0%,#a9780b 100%);
    color:#111;
    border:1px solid rgba(255,225,145,.35);
    border-radius:9px;
    box-shadow:0 5px 14px rgba(0,0,0,.16);
    transition:transform .2s ease,filter .2s ease,box-shadow .2s ease;
}
.button:hover, .pay-btn:hover, .watch-btn:hover, .renew-btn:hover,
.report-btn:hover, .edit-button:hover, .save-button:hover,
.request-btn:hover, .logout-btn:hover {
    filter:brightness(1.08);
    transform:translateY(-1px);
}
.button:disabled, .pay-btn:disabled, .watch-btn.disabled {
    opacity:.55;
    cursor:not-allowed;
    transform:none;
}
.filter-btn {
    border:1px solid rgba(201,154,36,.45);
    color:#e5d7b5;
    background:#1d1b17;
}
.filter-btn.active, .filter-btn:hover {
    background:linear-gradient(115deg,#d5aa3d,#a9780b);
    color:#111;
}
.status-badge, .present-badge, .status-present {
    border:1px solid rgba(201,154,36,.25);
}
.qr-button {
    background:linear-gradient(135deg,var(--gold-soft),var(--gold-hover));
    color:#111;
    box-shadow:0 8px 22px rgba(0,0,0,.35),0 0 0 4px rgba(201,154,36,.12);
}
.qr-button:hover { filter:brightness(1.1); }
table { border-collapse:separate; border-spacing:0; }
table thead th { background:#17140e; color:#f5f3ee; }
table tbody td { background:#f5f3ee; color:#171717; border-bottom:1px solid var(--line); }
@media(max-width:768px) {
    .top-header,.top-bar { border-bottom-color:rgba(201,154,36,.24); }
    .main,.main-content,.main-container { background:radial-gradient(ellipse at 85% 0%,rgba(201,154,36,.06),transparent 38%),#111; }
    .page-header h1, .page-title h1, .page-title { font-size:27px; }
}

    </style>
    <link rel="stylesheet" href="assets/css/member.css">
</head>

<body>

    <!-- SHARED MEMBER SIDEBAR -->
    <?php require_once __DIR__ . '/components/member_sidebar.php'; ?>

    <!-- SHARED MEMBER HEADER -->
    <?php require_once __DIR__ . '/components/member_header.php'; ?>

    <!-- MAIN CONTENT -->
    <main class="main-container">

        <section class="page-header">
            <h1>Exercise <span>Finder</span></h1>
            <p>
                Discover exercises based on your target body area,
                fitness category and difficulty level.
            </p>
        </section>

        <!-- SEARCH -->
        <section class="search-section">
            <div class="search-box">
                <i class="fa-solid fa-magnifying-glass"></i>

                <input type="text" id="exerciseSearch"
                    placeholder="Search exercise, body area, category or difficulty..." autocomplete="off">
            </div>
        </section>

        <!-- TARGET AREA FILTERS -->
        <section class="filter-section">
            <h2 class="section-title">Find Your Target Area</h2>

            <div class="filter-buttons" id="filterButtons">

                <button type="button" class="filter-btn active" data-target="all">
                    All Exercises
                </button>

                <?php foreach ($target_areas as $area): ?>
                    <button type="button" class="filter-btn" data-target="<?php echo escapeHTML($area); ?>">
                        <?php echo escapeHTML($area); ?>
                    </button>
                <?php endforeach; ?>

            </div>
        </section>

        <!-- EXERCISE RESULTS -->
        <section>

            <div class="results-heading">
                <h2>Available Exercises</h2>

                <span class="results-count" id="resultsCount">
                    <?php echo count($exercises); ?>
                    exercise(s)
                </span>
            </div>

            <div class="exercise-grid" id="exerciseGrid">

                <?php foreach ($exercises as $exercise): ?>

                    <?php
                    $exercise_name = $exercise['exercise_name'] ?? '';
                    $target_area = $exercise['target_area'] ?? '';
                    $category = $exercise['category'] ?? '';
                    $difficulty = $exercise['difficulty'] ?? '';
                    $description = $exercise['description'] ?? '';
                    $exercise_code = $exercise['exercise_code'] ?? '';
                    $image_path = getExerciseImage($exercise['image'] ?? '');
                    $video_url = trim((string) ($exercise['video_url'] ?? ''));

                    $search_text = strtolower(
                        $exercise_name . ' ' .
                        $target_area . ' ' .
                        $category . ' ' .
                        $difficulty . ' ' .
                        $description . ' ' .
                        $exercise_code
                    );
                    ?>

                    <article class="exercise-card" data-search="<?php echo escapeHTML($search_text); ?>"
                        data-target="<?php echo escapeHTML($target_area); ?>">

                        <!-- EXERCISE IMAGE -->
                        <div class="exercise-image">

                            <?php if ($image_path !== ''): ?>

                                <img src="<?php echo escapeHTML($image_path); ?>"
                                    alt="<?php echo escapeHTML($exercise_name); ?>" loading="lazy"
                                    onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">

                                <div class="image-placeholder" style="display:none;">
                                    <i class="fa-solid fa-person-running"></i>
                                    <p>Image unavailable</p>
                                </div>

                            <?php else: ?>

                                <div class="image-placeholder">
                                    <i class="fa-solid fa-person-running"></i>
                                    <p>No exercise image</p>
                                </div>

                            <?php endif; ?>

                        </div>

                        <!-- EXERCISE DETAILS -->
                        <div class="exercise-content">

                            <div class="exercise-meta">

                                <?php if ($target_area !== ''): ?>
                                    <span class="meta-tag">
                                        <?php echo escapeHTML($target_area); ?>
                                    </span>
                                <?php endif; ?>

                                <?php if ($difficulty !== ''): ?>
                                    <span class="meta-tag difficulty">
                                        <?php echo escapeHTML($difficulty); ?>
                                    </span>
                                <?php endif; ?>

                            </div>

                            <h3><?php echo escapeHTML($exercise_name); ?></h3>

                            <?php if ($exercise_code !== ''): ?>
                                <p class="exercise-code">
                                    Code: <?php echo escapeHTML($exercise_code); ?>
                                </p>
                            <?php endif; ?>

                            <p class="exercise-description">
                                <?php
                                echo $description !== ''
                                    ? escapeHTML($description)
                                    : 'No description available for this exercise.';
                                ?>
                            </p>

                            <div class="exercise-info">
                                <i class="fa-solid fa-layer-group"></i>
                                Category:
                                <?php echo escapeHTML($category ?: 'Not specified'); ?>
                            </div>

                            <?php
                            $valid_video = (
                                $video_url !== '' &&
                                filter_var($video_url, FILTER_VALIDATE_URL) &&
                                in_array(
                                    strtolower((string) parse_url($video_url, PHP_URL_SCHEME)),
                                    ['http', 'https'],
                                    true
                                )
                            );
                            ?>

                            <?php if ($valid_video): ?>

                                <a class="watch-btn" href="<?php echo escapeHTML($video_url); ?>" target="_blank"
                                    rel="noopener noreferrer">
                                    <i class="fa-brands fa-youtube"></i>
                                    Watch Exercise Video
                                </a>

                            <?php else: ?>

                                <span class="watch-btn disabled">
                                    <i class="fa-solid fa-video-slash"></i>
                                    Video Not Available
                                </span>

                            <?php endif; ?>

                        </div>

                    </article>

                <?php endforeach; ?>

            </div>

            <!-- EMPTY STATE -->
            <div class="empty-state" id="emptyState">
                <i class="fa-solid fa-magnifying-glass"></i>
                <h3>No Exercise Found</h3>
                <p>Try another keyword or select a different target area.</p>
            </div>

        </section>

    </main>

    <!-- QR CHECK-IN BUTTON - MATCH MEMBER EQUIPMENT -->
    <div class="qr-area">
        <button class="qr-button" onclick="window.location.href='member_qr_scanner.php'" title="Scan QR Code">
            <i class="fa-solid fa-qrcode"></i>
        </button>
    </div>

    <script src="assets/js/member.js"></script>
    <script>
        /* EXERCISE SEARCH AND FILTER */
        const searchInput = document.getElementById('exerciseSearch');
        const filterButtons = document.querySelectorAll('.filter-btn');
        const exerciseCards = document.querySelectorAll('.exercise-card');
        const resultsCount = document.getElementById('resultsCount');
        const emptyState = document.getElementById('emptyState');
        const exerciseGrid = document.getElementById('exerciseGrid');

        let selectedTarget = 'all';

        function filterExercises() {
            const keyword = searchInput.value.trim().toLowerCase();
            let visibleCount = 0;

            exerciseCards.forEach(function (card) {
                const searchableText = card.dataset.search || '';
                const targetArea = card.dataset.target || '';

                const matchesSearch = searchableText.includes(keyword);

                const matchesTarget =
                    selectedTarget === 'all' ||
                    targetArea.toLowerCase() === selectedTarget.toLowerCase();

                if (matchesSearch && matchesTarget) {
                    card.style.display = '';
                    visibleCount++;
                } else {
                    card.style.display = 'none';
                }
            });

            resultsCount.textContent = visibleCount + ' exercise(s)';

            emptyState.style.display = visibleCount === 0 ? 'block' : 'none';
            exerciseGrid.style.display = visibleCount === 0 ? 'none' : 'grid';
        }

        searchInput.addEventListener('input', filterExercises);

        filterButtons.forEach(function (button) {
            button.addEventListener('click', function () {
                filterButtons.forEach(function (item) {
                    item.classList.remove('active');
                });

                button.classList.add('active');
                selectedTarget = button.dataset.target || 'all';

                filterExercises();
            });
        });

        filterExercises();
    </script>

</body>

</html>