<?php
session_start();
require 'database.php';

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['error' => 'Authentication required.']);
    exit();
}

$liquidation_id = $_GET['id'] ?? 0;
$user_id = $_SESSION['user_id'];
$role = $_SESSION['role'];

if (empty($liquidation_id)) {
    echo json_encode(['error' => 'Invalid Liquidation ID.']);
    exit();
}

try {
    
    if ($role == 'admin') {
        $stmt = $pdo->prepare("
            SELECT li.item_description, li.item_price, li.receipt_path
            FROM liquidation_items li
            WHERE li.liquidation_id = ?
            ORDER BY li.id ASC
        ");
        $stmt->execute([$liquidation_id]);
    } else {
        $stmt = $pdo->prepare("
            SELECT li.item_description, li.item_price, li.receipt_path
            FROM liquidation_items li
            JOIN liquidations l ON li.liquidation_id = l.id
            WHERE li.liquidation_id = ? AND l.user_id = ?
            ORDER BY li.id ASC
        ");
        $stmt->execute([$liquidation_id, $user_id]);
    }

    $items = $stmt->fetchAll();

    if (empty($items)) {
         echo json_encode(['error' => 'No items found or you do not have permission to view this.']);
         exit();
    }

    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'items' => $items]);

} catch (PDOException $e) {
    echo json_encode(['error' => 'Database error.']);
}
?>
