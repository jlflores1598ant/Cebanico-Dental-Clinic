<?php
// InfinityFree Database Connection (cebanicodentalclinic.infinityfree.me)
$host     = "sql109.infinityfree.com"; // <-- REPLACE WITH YOUR NEW MYSQL HOSTNAME FROM MYQL DATABASES PAGE
$user     = "if0_43617099";            // Your New InfinityFree Database Username
$password = "cebanicodc0910";          // Your New InfinityFree Account/Panel Password
$dbname   = "if0_43617099_CebanicoDentalClinic"; // Your New Database Name

// Create connection using MySQLi
$conn = new mysqli($host, $user, $password, $dbname);

// Check connection
if ($conn->connect_error) {
    die("Database Connection Failed: " . $conn->connect_error);
}

$conn->set_charset("utf8mb4");
?>