<?php
$host = "localhost";
$user = "root";
$pass = "";
$db   = "marketplace"; // Pastikan nama database kamu benar "marketplace"

$koneksi = mysqli_connect($host, $user, $pass, $db);
if (!$koneksi) {
    die("Koneksi gagal: " . mysqli_connect_error());
}
?>