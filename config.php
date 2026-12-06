<?php
// Konfigurasi koneksi database
$host = 'localhost';
$db   = 'umkm_market';
$user = 'root';
$pass = '';

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$db;charset=utf8mb4",
        $user,
        $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
         PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (PDOException $e) {
    die("Koneksi database gagal. Pastikan database umkm_market sudah diimpor melalui phpMyAdmin.");
}
if (session_status() === PHP_SESSION_NONE) session_start();
