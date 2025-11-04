<?php
session_start();
if (!isset($_SESSION['user_id']) || $_SESSION['role'] != 'user') {
    header("Location: index.php");
    exit();
}
require 'database.php';
$user_id = $_SESSION['user_id'];

// Get the request ID
$request_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if (!$request_id) {
    header("Location: user_dashboard.php?msg=Invalid request ID");
    exit();
}

// Check if the request exists, is pending, and belongs to the user
$stmt = $pdo->prepare("SELECT * FROM petty_cash_requests WHERE id = ? AND user_id = ? AND status = 'pending'");
$stmt->execute([$request_id, $user_id]);
$request = $stmt->fetch();

if (!$request) {
    header("Location: user_dashboard.php?msg=Request not found or cannot be cancelled");
    exit();
}

// Cancel the request (update status to 'cancelled')
$cancel_stmt = $pdo->prepare("UPDATE petty_cash_requests SET status = 'cancelled' WHERE id = ?");
if ($cancel_stmt->execute([$request_id])) {
    header("Location: user_dashboard.php?msg=Request cancelled successfully");
} else {
    header("Location: user_dashboard.php?msg=Failed to cancel request");
}
exit();
?>
