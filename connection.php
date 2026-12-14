<?php
date_default_timezone_set('Asia/Kuala_Lumpur');
$host = "localhost";
$user = "root";
$pass = "";
$db = "gym_system";

$conn = mysqli_connect($host, $user, $pass, $db);

if(!$conn){
    die("Connection failed");
}

?>