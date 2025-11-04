<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}
require 'database.php';
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $user_id = $_SESSION['user_id'];
    $amount = $_POST['amount'];
    $description = $_POST['description'];
    
    $stmt = $pdo->prepare("INSERT INTO petty_cash_requests (user_id, amount, description) VALUES (?, ?, ?)");
    $stmt->execute([$user_id, $amount, $description]);
    header("Location: user_dashboard.php");
}
?>