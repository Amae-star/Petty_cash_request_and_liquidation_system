<?php
session_start();
if (!isset($_SESSION['user_id']) || $_SESSION['role'] != 'user') {
    header("Location: index.php");
    exit();
}
require 'database.php'; 
$user_id = $_SESSION['user_id'];
$message = '';
$error = '';

function format_peso($amount) {
    return '₱' . number_format($amount, 2);
}

$approved_requests_stmt = $pdo->prepare("
    SELECT id, amount, description 
    FROM petty_cash_requests 
    WHERE user_id = ? 
    AND status = 'approved' 
    AND id NOT IN (SELECT request_id FROM liquidations WHERE user_id = ?) 
    ORDER BY requested_at DESC
");
$approved_requests_stmt->execute([$user_id, $user_id]);
$approved_requests = $approved_requests_stmt->fetchAll();
$can_liquidate = count($approved_requests) > 0;

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $can_liquidate) {
    $request_id = $_POST['request_id'] ?? null;
    $amount_used = $_POST['amount_used'] ?? null;
    $description = $_POST['description'] ?? '';

    if (!$request_id || !$amount_used || empty($description)) {
        $error = "All fields (Request, Amount Used, Description) are required.";
    } elseif ($amount_used <= 0) {
        $error = "Amount Used must be a positive number.";
    } else {
        $request_info_stmt = $pdo->prepare("SELECT amount FROM petty_cash_requests WHERE id = ? AND user_id = ? AND status = 'approved'");
        $request_info_stmt->execute([$request_id, $user_id]);
        $request_info = $request_info_stmt->fetch();

        if (!$request_info) {
             $error = "Invalid request ID or request not approved.";
        } else {
             $original_amount = $request_info['amount'];
             
            if (isset($_FILES['receipt']) && $_FILES['receipt']['error'] === UPLOAD_ERR_OK) {
                $file_tmp_path = $_FILES['receipt']['tmp_name'];

                $file_name = uniqid('receipt_') . '_' . basename($_FILES['receipt']['name']);
                $upload_dir = 'uploads/receipts/'; 
                $dest_path = $upload_dir . $file_name;

                
                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0777, true);
                }

                if (move_uploaded_file($file_tmp_path, $dest_path)) {
                   
                    try {
                        $insert_stmt = $pdo->prepare("
                            INSERT INTO liquidations (request_id, user_id, amount_used, description, receipt_path, submitted_at) 
                            VALUES (?, ?, ?, ?, ?, NOW())
                        ");
                        $insert_stmt->execute([$request_id, $user_id, $amount_used, $description, $dest_path]);
                        
                       
                        header("Location: user_dashboard.php?msg=" . urlencode("Liquidation for Request #$request_id submitted successfully! Please wait for review."));
                        exit();

                    } catch (PDOException $e) {
                       
                        error_log("Liquidation submission error: " . $e->getMessage());
                        $error = "A database error occurred during submission. Please try again.";
                        
                        unlink($dest_path); 
                    }
                } else {
                    $error = "Failed to move the uploaded receipt file.";
                }
            } else {
                $error = "Receipt upload failed. Please ensure you select a valid image file.";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Submit Liquidation - Petty Cash System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
</head>
<body>
    <nav class="navbar navbar-expand-lg navbar-dark bg-primary">
        <div class="container">
            <a class="navbar-brand" href="user_dashboard.php">Petty Cash System</a>
            <div class="navbar-nav ms-auto">
                <a class="nav-link" href="user_dashboard.php">Dashboard</a>
                <a class="nav-link" href="logout.php">Logout</a>
            </div>
        </div>
    </nav>
    <div class="container mt-4">
        <h2 class="mb-4">💰 Submit Petty Cash Liquidation</h2>
        
        <?php if ($message) echo "<div class='alert alert-success'>$message</div>"; ?>
        <?php if ($error) echo "<div class='alert alert-danger'>$error</div>"; ?>

        <?php if (!$can_liquidate): ?>
            <div class="alert alert-info">
                <i class="bi bi-info-circle-fill"></i> **No Approved Requests to Liquidate.** Please submit a new request or wait for an admin to approve your existing one.
            </div>
        <?php else: ?>
            <div class="card card-body shadow-sm">
                <form action="submit_liquidation.php" method="POST" enctype="multipart/form-data">
                    <p class="text-muted">Fill out this form to account for the funds you received from an approved Petty Cash Request.</p>
                    
                    <div class="mb-3">
                        <label for="request_id" class="form-label">Select Approved Request</label>
                        <select name="request_id" id="request_id" class="form-control" required>
                            <option value="">-- Select One --</option>
                            <?php foreach ($approved_requests as $row): ?>
                                <option value="<?php echo $row['id']; ?>">
                                    Request #<?php echo $row['id']; ?> | <?php echo format_peso($row['amount']); ?> - <?php echo htmlspecialchars($row['description']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="amount_used" class="form-label">Amount Used (**₱**)</label>
                        <input type="number" step="0.01" name="amount_used" id="amount_used" class="form-control" required placeholder="e.g., 985.50">
                        <div class="form-text">Enter the exact amount you spent (in Pesos).</div>
                    </div>

                    <div class="mb-3">
                        <label for="description" class="form-label">Liquidation Details / Remarks</label>
                        <textarea name="description" id="description" class="form-control" rows="3" required placeholder="Details on items bought, vendors, etc."></textarea>
                    </div>

                    <div class="mb-4">
                        <label for="receipt" class="form-label">Upload Receipt (Image file)</label>
                        <input type="file" name="receipt" id="receipt" class="form-control" accept="image/*" required>
                        <div class="form-text">A photo or scan of the official receipt is required.</div>
                    </div>

                    <button type="submit" class="btn btn-success w-100"><i class="bi bi-check-circle-fill"></i> Submit Liquidation Report</button>
                </form>
            </div>
        <?php endif; ?>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>