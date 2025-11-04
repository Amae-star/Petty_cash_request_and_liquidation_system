<?php
session_start();
if (!isset($_SESSION['user_id']) || $_SESSION['role'] != 'user') {
    header("Location: index.php");
    exit();
}
require 'database.php';
$user_id = $_SESSION['user_id'];
$message = '';

// Fetch the request to edit
$request_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if (!$request_id) {
    header("Location: user_dashboard.php?msg=Invalid request ID");
    exit();
}

$stmt = $pdo->prepare("SELECT * FROM petty_cash_requests WHERE id = ? AND user_id = ? AND status = 'pending'");
$stmt->execute([$request_id, $user_id]);
$request = $stmt->fetch();

if (!$request) {
    header("Location: user_dashboard.php?msg=Request not found or not editable");
    exit();
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $amount = (float)$_POST['amount'];
    $description = trim($_POST['description']);
    
    // Define limits (same as dashboard)
    $max_per_request = 5000;
    $max_per_month = 20000;
    
    // Check per-request limit
    if ($amount > $max_per_request) {
        $message = "Amount exceeds the maximum per request limit of ₱" . number_format($max_per_request);
    } else {
        // Check monthly limit (excluding current request's amount)
        $current_month = date('Y-m');
        $total_requested_this_month_stmt = $pdo->prepare("SELECT SUM(amount) AS total FROM petty_cash_requests WHERE user_id = ? AND DATE_FORMAT(requested_at, '%Y-%m') = ? AND status IN ('pending', 'approved') AND id != ?");
        $total_requested_this_month_stmt->execute([$user_id, $current_month, $request_id]);
        $total_requested_this_month = $total_requested_this_month_stmt->fetch()['total'] ?? 0;
        
        if ($total_requested_this_month + $amount > $max_per_month) {
            $message = "This update would exceed your monthly limit. Remaining: ₱" . number_format($max_per_month - $total_requested_this_month);
        } else {
            // Update the request
            $update_stmt = $pdo->prepare("UPDATE petty_cash_requests SET amount = ?, description = ? WHERE id = ? AND user_id = ? AND status = 'pending'");
            if ($update_stmt->execute([$amount, $description, $request_id, $user_id])) {
                header("Location: user_dashboard.php?msg=Request updated successfully");
                exit();
            } else {
                $message = "Failed to update request. Please try again.";
            }
        }
    }
}

function format_peso($amount) {
    return '₱' . number_format($amount, 2);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Edit Petty Cash Request</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="style.css">
    <style>
        .wmsu-red-bg {
            background-color: #990000 !important;
        }
    </style>
</head>
<body>
    <nav class="navbar navbar-expand-lg navbar-dark wmsu-red-bg">
        <div class="container">
            <a class="navbar-brand" href="#">
                Petty Cash System
            </a>
            <div class="navbar-nav ms-auto">
                <a class="btn btn-outline-light" href="user_dashboard.php">
                    <i class="bi bi-arrow-left"></i> Back to Dashboard
                </a>
            </div>
        </div>
    </nav>
    <div class="container mt-4">
        <h2>Edit Petty Cash Request</h2>
        <?php if ($message) echo "<div class='alert alert-danger'>".htmlspecialchars($message)."</div>"; ?>
        
        <div class="row justify-content-center">
            <div class="col-md-6">
                <div class="card">
                    <div class="card-body">
                        <form action="edit_request.php?id=<?php echo $request_id; ?>" method="POST">
                            <div class="mb-3">
                                <label>Amount (₱)</label>
                                <input type="number" step="0.01" name="amount" class="form-control" value="<?php echo htmlspecialchars($request['amount']); ?>" max="5000" required>
                                <small class="form-text text-muted">Maximum: ₱5,000 per request.</small>
                            </div>
                            <div class="mb-3">
                                <label>Description</label>
                                <textarea name="description" class="form-control" required><?php echo htmlspecialchars($request['description']); ?></textarea>
                            </div>
                            <button type="submit" class="btn btn-primary w-100">Update Request</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
