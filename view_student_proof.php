<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    exit('Access denied. Please login first.');
}
require_once __DIR__ . '/connection.php';
$user_id = (int) $_SESSION['user_id'];
$role = strtolower(trim((string) ($_SESSION['role'] ?? '')));
if ($role === '') {
    $stmt = mysqli_prepare($conn, 'SELECT role FROM users WHERE id = ? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    $role = strtolower(trim((string) ($user['role'] ?? '')));
}
if (!in_array($role, ['admin', 'owner'], true)) {
    http_response_code(403);
    exit('Access denied. Admin only.');
}
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) {
    http_response_code(400);
    exit('Invalid application ID.');
}
$stmt = mysqli_prepare($conn, 'SELECT proof_filename FROM student_verifications WHERE id = ? LIMIT 1');
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$proof = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);
if (!$proof) {
    http_response_code(404);
    exit('Application not found.');
}
$filename = (string) $proof['proof_filename'];
if ($filename === '' || basename($filename) !== $filename || str_contains($filename, '..') || str_contains($filename, '\\') || str_contains($filename, '/')) {
    http_response_code(400);
    exit('Invalid proof file.');
}
// Docker sets PRIVATE_UPLOADS_DIR to the mounted volume; XAMPP uses C:\xampp\private_uploads.
$base = getenv('PRIVATE_UPLOADS_DIR') ?: dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'private_uploads';
$directory = $base . DIRECTORY_SEPARATOR . 'student_ids';
$root = realpath($directory);
$file = realpath($directory . DIRECTORY_SEPARATOR . $filename);
if ($root === false || $file === false || dirname($file) !== $root || !is_file($file) || !is_readable($file)) {
    http_response_code(404);
    exit('Student proof file not found.');
}
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($file);
$extensions = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp', 'application/pdf'=>'pdf'];
if (!isset($extensions[$mime])) {
    http_response_code(415);
    exit('Unsupported file format.');
}
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: no-referrer');
// The same protected endpoint serves the actual document only in raw mode.
if (($_GET['raw'] ?? '') === '1') {
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="student-proof.' . $extensions[$mime] . '"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}
header('Content-Type: text/html; charset=UTF-8');
$preview_url = 'view_student_proof.php?id=' . $id . '&raw=1';
$preview_url = htmlspecialchars($preview_url, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Student ID Preview - Unique Plus Gym</title>
<link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
        :root {
            --gold: #c99a24;
            --gold-soft: #e0b84f;
            --gold-hover: #a87908;
            --surface: #d8d5ce;
            --surface-light: #f5f3ee;
            --line: rgba(17, 17, 17, .12);
            --shadow: 0 12px 28px rgba(0, 0, 0, .22);
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            font-family: 'Urbanist', Arial, sans-serif;
            color: #fff;
            background: radial-gradient(circle at 78% 12%, rgba(201,154,36,.10), transparent 30%), #0e0e0e;
        }
        header {
            display: flex; align-items: center; justify-content: space-between; gap: 16px;
            padding: 20px 5%;
            background: linear-gradient(135deg, rgba(201,154,36,.13), rgba(17,17,17,.98) 45%);
            border-bottom: 1px solid rgba(201,154,36,.25);
            box-shadow: 0 8px 24px rgba(0,0,0,.22);
        }
        .back {
            display: inline-flex; align-items: center; justify-content: center;
            text-decoration: none; font-weight: 800; border-radius: 10px;
            transition: .2s ease;
        }
        .back {
            padding: 12px 20px; color: #17130a;
            background: linear-gradient(135deg, var(--gold-soft), var(--gold));
            border: 1px solid rgba(255,255,255,.18);
            box-shadow: 0 5px 14px rgba(201,154,36,.18);
        }
        .back:hover { background: linear-gradient(135deg, #ebc96d, var(--gold-hover)); transform: translateY(-2px); }
        main { max-width: 1180px; margin: auto; padding: 42px 24px 56px; text-align: center; }
        h1 {
            display: inline-block; position: relative; margin: 0 0 10px;
            font-size: clamp(26px, 4vw, 36px); font-weight: 800; letter-spacing: .3px;
            text-shadow: 0 2px 14px rgba(201,154,36,.15);
        }
        h1::after {
            content: ''; display: block; width: 76px; height: 3px; margin: 12px auto 0;
            border-radius: 5px; background: linear-gradient(90deg, var(--gold-hover), var(--gold-soft));
        }
        p { color: #aaa69d; line-height: 1.6; }
        .preview {
            position: relative; margin: 28px auto 22px; padding: 22px;
            min-height: 260px; display: flex; align-items: center; justify-content: center;
            overflow: hidden; border-radius: 16px;
            background: linear-gradient(145deg, var(--surface-light), var(--surface));
            border: 1px solid rgba(201,154,36,.55);
            box-shadow: var(--shadow), inset 0 1px 0 rgba(255,255,255,.7);
        }
        .preview::before {
            content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px;
            background: linear-gradient(90deg, var(--gold-hover), var(--gold-soft), var(--gold));
        }
        .preview img {
            position: relative; display: block; max-width: 100%; max-height: 72vh;
            object-fit: contain; border-radius: 6px; box-shadow: 0 8px 22px rgba(0,0,0,.16);
        }
        .preview iframe {
            position: relative; width: 100%; height: 72vh; min-height: 420px;
            border: 0; border-radius: 8px; background: #fff;
        }
        .note {
            display: inline-block; margin-top: 12px; padding: 10px 16px;
            color: #c9c5bc; font-size: 13px; border-radius: 30px;
            background: rgba(201,154,36,.09); border: 1px solid rgba(201,154,36,.22);
        }
        .note span { color: var(--gold-soft); }
        .open { color: var(--gold-soft); font-weight: 700; text-decoration: none; }
        .open:hover { color: #f1d17c; text-decoration: underline; }
        a:focus-visible { outline: 3px solid #fff; outline-offset: 3px; }
        @media (max-width: 600px) {
            header { padding: 14px; }
            .back { padding: 11px 13px; font-size: 13px; }
            main { padding: 30px 12px 40px; }
            .preview { padding: 12px; min-height: 200px; }
            .preview iframe { height: 68vh; min-height: 360px; }
        }
</style>
</head>
<body>
<header>
<a class="back" href="student_verification.php">&larr; Back</a>
</header>
<main>
<h1>Student ID Preview</h1>
<p>Review the submitted student identification document.</p>
<div class="preview">
<?php if ($mime === 'application/pdf'): ?>
<iframe src="<?= $preview_url ?>" title="Student ID PDF"></iframe>
<?php else: ?>
<img src="<?= $preview_url ?>" alt="Submitted Student ID">
<?php endif; ?>
</div>
<?php if ($mime === 'application/pdf'): ?>
<p><a class="open" href="<?= $preview_url ?>" target="_blank" rel="noopener noreferrer">Open PDF in a new tab</a> if the preview is unavailable.</p>
<?php endif; ?>
<p class="note"><span>&#128274;</span> Confidential &mdash; For verification purposes only</p>
</main>

</body>
</html>
