<?php
date_default_timezone_set('Asia/Kuala_Lumpur');
// Docker supplies DB_* environment variables; XAMPP falls back to the local defaults.
$host = getenv('DB_HOST') ?: "localhost";
$user = getenv('DB_USERNAME') ?: "root";
$pass = getenv('DB_PASSWORD') ?: "";
$db = getenv('DB_DATABASE') ?: "gym_system";

$conn = mysqli_connect($host, $user, $pass, $db);

if(!$conn){
    die("Connection failed");
}

?>