<?php
session_start();
if (!isset($_SESSION['user_id']) || $_SESSION['role'] != 'user') {
    header("Location: index.php");
    exit();
}
require 'database.php';
$user_id = $_SESSION['user_id'];
$message = isset($_GET['msg']) ? $_GET['msg'] : '';
$error = '';

$user_stmt = $pdo->prepare("SELECT username FROM users WHERE id = ?");
$user_stmt->execute([$user_id]);
$user = $user_stmt->fetch();
$username = $user ? $user['username'] : 'User';

function format_peso($amount) {
    return '₱' . number_format($amount, 2);
}

$stmt = $pdo->prepare("SELECT d.name AS department FROM users u LEFT JOIN departments d ON u.department_id = d.id WHERE u.id = ?");
$stmt->execute([$user_id]);
$user_dept_result = $stmt->fetch();
$user_dept = $user_dept_result ? $user_dept_result['department'] : 'N/A';

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit_liquidation'])) {
    $request_id = $_POST['request_id'] ?? null;
    $item_descriptions = $_POST['item_description'] ?? [];
    $item_prices = $_POST['item_price'] ?? [];

    if (!$request_id || empty($item_prices)) {
        $error = "Please select a Request and add at least one item.";
    } else {
        $request_info_stmt = $pdo->prepare("SELECT amount FROM petty_cash_requests WHERE id = ? AND user_id = ? AND status = 'approved'");
        $request_info_stmt->execute([$request_id, $user_id]);
        $request_info = $request_info_stmt->fetch();
        $approved_amount = $request_info['amount'] ?? 0;

        if (!$request_info) {
            $error = "Invalid request ID or request not approved.";
        } else {
            $total_amount_used = 0;
            $items_data = [];
            $valid_submission = true;

            foreach ($item_prices as $index => $price) {
                $price = (float)$price;
                $description = trim($item_descriptions[$index] ?? '');
                
                if ($price <= 0 || empty($description)) {
                    $error = "All item prices must be positive and descriptions must not be empty.";
                    $valid_submission = false;
                    break;
                }
                
                if (!isset($_FILES['receipts']['name'][$index]) || $_FILES['receipts']['error'][$index] !== UPLOAD_ERR_OK) {
                    $error = "A receipt image is required for every item.";
                    $valid_submission = false;
                    break;
                }
                
                $total_amount_used += $price;
                $items_data[] = [
                    'description' => $description,
                    'price' => $price,
                    'file_index' => $index
                ];
            }

            if ($valid_submission) {
                $overage_amount = max(0, $total_amount_used - $approved_amount);
                
                $pdo->beginTransaction();
                try {
                    $insert_liquidation_stmt = $pdo->prepare("
                        INSERT INTO liquidations (request_id, user_id, total_amount_used, overage_amount, submitted_at, status) 
                        VALUES (?, ?, ?, ?, NOW(), 'pending') 
                    ");
                    $insert_liquidation_stmt->execute([$request_id, $user_id, $total_amount_used, $overage_amount]);
                    $liquidation_id = $pdo->lastInsertId();
                    
                    $upload_dir = 'uploads/receipts/'; 
                    if (!is_dir($upload_dir)) {
                        mkdir($upload_dir, 0777, true);
                    }

                    $insert_item_stmt = $pdo->prepare("
                        INSERT INTO liquidation_items (liquidation_id, item_description, item_price, receipt_path) 
                        VALUES (?, ?, ?, ?)
                    ");

                    foreach ($items_data as $item) {
                        $file_index = $item['file_index'];
                        $file_tmp_path = $_FILES['receipts']['tmp_name'][$file_index];
                        $file_info = pathinfo($_FILES['receipts']['name'][$file_index]);
                        $file_ext = $file_info['extension'];
                        $file_name = uniqid('receipt_') . '_' . $user_id . '.' . $file_ext;
                        $dest_path = $upload_dir . $file_name;

                        $allowed_types = ['image/jpeg', 'image/png', 'image/gif'];
                        $finfo = finfo_open(FILEINFO_MIME_TYPE);
                        $mime_type = finfo_file($finfo, $file_tmp_path);
                        finfo_close($finfo);

                        if (!in_array($mime_type, $allowed_types) || $_FILES['receipts']['size'][$file_index] > 5 * 1024 * 1024) { // 5MB limit
                            throw new Exception("File for item '{$item['description']}' is invalid (type/size). Allowed: JPG, PNG, GIF up to 5MB.");
                        }
                        
                        if (move_uploaded_file($file_tmp_path, $dest_path)) {
                            $insert_item_stmt->execute([$liquidation_id, $item['description'], $item['price'], $dest_path]);
                        } else {
                            throw new Exception("Failed to move the uploaded receipt file for item '{$item['description']}'.");
                        }
                    }

                    $update_request_stmt = $pdo->prepare("UPDATE petty_cash_requests SET status = 'liquidated' WHERE id = ?");
                    $update_request_stmt->execute([$request_id]);

                    $pdo->commit();
                    $message = "Liquidation for Request #$request_id submitted successfully! Over-Expenditure (User Paid): " . format_peso($overage_amount);

                } catch (Exception $e) {
                    $pdo->rollBack();
                    error_log("Liquidation submission error: " . $e->getMessage());
                    $error = "An error occurred during submission. All changes were reverted. Error: " . $e->getMessage();
                }
            }
        }
    }
}

$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 10;
$offset = ($page - 1) * $limit;

$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$search_condition = $search ? " AND (description LIKE ? OR status LIKE ?)" : '';
$search_params = $search ? ["%$search%", "%$search%"] : [];

$all_requests_stmt = $pdo->prepare("SELECT id, amount, description, status, requested_at FROM petty_cash_requests WHERE user_id = ? $search_condition ORDER BY requested_at DESC LIMIT ? OFFSET ?");
$all_requests_stmt->bindParam(1, $user_id, PDO::PARAM_INT);
$index = 2;
if ($search) {
    $all_requests_stmt->bindParam($index++, $search_params[0], PDO::PARAM_STR);
    $all_requests_stmt->bindParam($index++, $search_params[1], PDO::PARAM_STR);
}
$all_requests_stmt->bindParam($index++, $limit, PDO::PARAM_INT);
$all_requests_stmt->bindParam($index++, $offset, PDO::PARAM_INT);
$all_requests_stmt->execute();
$all_requests = $all_requests_stmt->fetchAll();

$total_stmt = $pdo->prepare("SELECT COUNT(*) FROM petty_cash_requests WHERE user_id = ? $search_condition");
$total_stmt->bindParam(1, $user_id, PDO::PARAM_INT);
$index_total = 2;
if ($search) {
    $total_stmt->bindParam($index_total++, $search_params[0], PDO::PARAM_STR);
    $total_stmt->bindParam($index_total++, $search_params[1], PDO::PARAM_STR);
}
$total_stmt->execute();
$total_requests = $total_stmt->fetchColumn();
$total_pages = ceil($total_requests / $limit);

$approved_requests_stmt = $pdo->prepare("SELECT id, amount, description FROM petty_cash_requests WHERE user_id = ? AND status = 'approved' ORDER BY requested_at DESC");
$approved_requests_stmt->execute([$user_id]);
$approved_requests = $approved_requests_stmt->fetchAll();
$can_liquidate = count($approved_requests) > 0;

$approved_amounts = [];
foreach ($approved_requests as $req) {
    $approved_amounts[$req['id']] = $req['amount'];
}

$liquidations_stmt = $pdo->prepare("
    SELECT 
        l.*, 
        r.amount AS request_amount, 
        r.status AS request_status, 
        r.requested_at 
    FROM liquidations l 
    JOIN petty_cash_requests r ON l.request_id = r.id 
    WHERE l.user_id = ? 
    ORDER BY l.submitted_at DESC
");
$liquidations_stmt->execute([$user_id]);
$all_liquidations = $liquidations_stmt->fetchAll();

$current_month = date('Y-m');
$total_requested_this_month_stmt = $pdo->prepare("SELECT SUM(amount) AS total FROM petty_cash_requests WHERE user_id = ? AND DATE_FORMAT(requested_at, '%Y-%m') = ? AND status IN ('pending', 'approved', 'liquidated')");
$total_requested_this_month_stmt->execute([$user_id, $current_month]);
$total_requested_this_month = $total_requested_this_month_stmt->fetch()['total'] ?? 0;

$max_per_request = 5000;
$max_per_month = 20000;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>User Dashboard - Petty Cash System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="style.css"> 
    
    <style>
        .wmsu-red-bg {
            background-color: #990000 !important;
        }
        .pagination {
            justify-content: center;
        }
        .modal-receipt-image {
            max-width: 100px;
            height: auto;
            border: 1px solid #ddd;
            border-radius: 4px;
        }
    </style>
</head>
<body>
    <nav class="navbar navbar-expand-lg navbar-dark wmsu-red-bg">
        <div class="container">
            <a class="navbar-brand" href="#">
                Petty Cash System
            </a>
            
            <div class="navbar-nav ms-auto align-items-center">
                <span class="navbar-text me-3 text-white">Department: <?php echo htmlspecialchars($user_dept); ?></span>
                <a class="btn btn-outline-light" href="logout.php">
                    <i class="bi bi-box-arrow-right"></i> Logout
                </a>
            </div>
        </div>
    </nav>
    <div class="container mt-4">
        <h2>Welcome, <?php echo htmlspecialchars($username); ?>!</h2>
        
        <?php if ($message) echo "<div class='alert alert-success'>".htmlspecialchars($message)."</div>"; ?>
        <?php if ($error) echo "<div class='alert alert-danger'>".htmlspecialchars($error)."</div>"; ?>

        <div class="row mb-4">
            <div class="col-md-12">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title">Monthly Summary</h5>
                        <p class="card-text">
                            Total Requested This Month: <strong><?php echo format_peso($total_requested_this_month); ?></strong><br>
                            Remaining Monthly Limit: <strong><?php echo format_peso(max(0, $max_per_month - $total_requested_this_month)); ?></strong>
                        </p>
                        <small class="text-muted">Limits: Max ₱<?php echo number_format($max_per_request); ?> per request, ₱<?php echo number_format($max_per_month); ?> per month.</small>
                    </div>
                </div>
            </div>
        </div>

        <div class="row mb-5">
            <div class="col-md-6">
                <div class="card card-body h-100">
                    <h4 class="card-title">Submit New Petty Cash Request</h4>
                    <form action="request_petty_cash.php" method="POST" id="requestForm">
                        <div class="mb-3">
                            <label>Amount (₱)</label>
                            <input type="number" step="0.01" name="amount" class="form-control" max="<?php echo $max_per_request; ?>" required>
                            <small class="form-text text-muted">Maximum: ₱<?php echo number_format($max_per_request); ?> per request.</small>
                        </div>
                        <div class="mb-3">
                            <label>Description</label>
                            <textarea name="description" class="form-control" required></textarea>
                        </div>
                        <button type="submit" class="btn btn-primary w-100">Submit Request</button>
                    </form>
                </div>
            </div>

            <div class="col-md-6">
                <div class="card card-body h-100">
                    <h4 class="card-title">Submit Liquidation (Multi-Item)</h4>
                    <?php if (!$can_liquidate): ?>
                        <div class="alert alert-info">
                            <i class="bi bi-info-circle-fill"></i> **No Approved Requests to Liquidate.** Please wait for an admin to approve your request.
                        </div>
                    <?php else: ?>
                        <form action="user_dashboard.php" method="POST" enctype="multipart/form-data" id="liquidationForm">
                            <div class="mb-3">
                                <label>Select Approved Request</label>
                                <select name="request_id" id="request_id" class="form-control" required onchange="updateLiquidationSummary()">
                                    <option value="">-- Select One --</option>
                                    <?php foreach ($approved_requests as $row): ?>
                                        <option value="<?php echo $row['id']; ?>" data-amount="<?php echo $row['amount']; ?>">
                                            ID #<?php echo $row['id']; ?> | <?php echo format_peso($row['amount']); ?> - <?php echo htmlspecialchars($row['description']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <small id="approvedAmountText" class="form-text text-muted">Approved Amount: ₱0.00</small>
                            </div>
                            
                            <hr>
                            <label>Add Items for Liquidation</label>
                            <div id="item-list-container">
                            </div>
                            
                            <button type="button" class="btn btn-sm btn-outline-secondary mb-3 w-100" onclick="addItemField()">
                                <i class="bi bi-plus-circle"></i> Add Another Item
                            </button>

                            <div class="alert alert-light border p-2" id="liquidationSummary">
                                **Summary:**<br>
                                Total Spent: <strong id="totalSpent">₱0.00</strong><br>
                                Approved Limit: <strong id="approvedLimit">₱0.00</strong><br>
                                **Overage (To be deducted from user):** <strong id="overageAmount" class="text-danger">₱0.00</strong>
                            </div>

                            <button type="button" class="btn btn-success w-100" data-bs-toggle="modal" data-bs-target="#confirmModal"><i class="bi bi-check-circle-fill"></i> Submit Liquidation</button>
                            <input type="hidden" name="submit_liquidation" value="1">
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        
        <h3 class="mb-3">Request History</h3>
        
        <div class="row mb-3">
            <div class="col-md-12">
                <form method="GET" class="d-flex">
                    <input type="text" name="search" class="form-control me-2" placeholder="Search by description or status..." value="<?php echo htmlspecialchars($search); ?>">
                    <button type="submit" class="btn btn-secondary">Search</button>
                    <?php if ($search): ?>
                        <a href="user_dashboard.php" class="btn btn-outline-secondary ms-2">Clear</a>
                    <?php endif; ?>
                </form>
            </div>
        </div>
        
        <div class="row">
            <div class="col-md-7">
                <h4>Petty Cash Request History</h4>
                <div class="table-responsive">
                    <table class="table table-striped table-hover">
                        <thead>
                            <tr><th>Amount</th><th>Description</th><th>Status</th><th>Request Date</th><th>Actions</th></tr>
                        </thead>
                        <tbody>
                            <?php 
                            foreach ($all_requests as $row): 
                                $badge_class = match ($row['status']) {
                                    'approved' => 'bg-success',
                                    'denied' => 'bg-danger',
                                    'liquidated' => 'bg-primary',
                                    default => 'bg-warning text-dark',
                                };
                            ?>
                                <tr>
                                    <td><?php echo format_peso($row['amount']); ?></td>
                                    <td><?php echo htmlspecialchars(substr($row['description'], 0, 40)) . (strlen($row['description']) > 40 ? '...' : ''); ?></td>
                                    <td><span class="badge <?php echo $badge_class; ?>"><?php echo ucfirst(htmlspecialchars($row['status'])); ?></span></td>
                                    <td><?php echo date('Y-m-d H:i', strtotime($row['requested_at'])); ?></td>
                                    <td>
                                        <?php if ($row['status'] == 'pending'): ?>
                                            <a href="edit_request.php?id=<?php echo $row['id']; ?>" class="btn btn-warning btn-sm"><i class="bi bi-pencil"></i> Edit</a>
                                            <a href="cancel_request.php?id=<?php echo $row['id']; ?>" class="btn btn-danger btn-sm" onclick="return confirm('Are you sure you want to cancel this request?');"><i class="bi bi-x-circle"></i> Cancel</a>
                                        
                                        <?php elseif ($row['status'] == 'denied' || $row['status'] == 'approved' || $row['status'] == 'liquidated'): ?>
                                            <button type="button" class="btn btn-info btn-sm" 
                                                data-bs-toggle="modal" 
                                                data-bs-target="#requestDetailsModal"
                                                data-id="<?php echo $row['id']; ?>"
                                                data-amount="<?php echo format_peso($row['amount']); ?>"
                                                data-description="<?php echo htmlspecialchars($row['description']); ?>"
                                                data-status="<?php echo ucfirst(htmlspecialchars($row['status'])); ?>">
                                                <i class="bi bi-eye"></i> View
                                            </button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($total_pages > 1): ?>
                    <nav>
                        <ul class="pagination">
                            <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                                <li class="page-item <?php echo $i == $page ? 'active' : ''; ?>">
                                    <a class="page-link" href="?page=<?php echo $i; ?>&search=<?php echo urlencode($search); ?>"><?php echo $i; ?></a>
                                </li>
                            <?php endfor; ?>
                        </ul>
                    </nav>
                <?php endif; ?>
            </div>

            <div class="col-md-5">
                <h4>Liquidation History</h4>
                <div class="table-responsive">
                    <table class="table table-striped table-hover">
                        <thead>
                            <tr>
                                <th>Req. ID</th>
                                <th>Used Amt.</th>
                                <th>Overage</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            foreach ($all_liquidations as $row): 
                                $liquidation_badge_class = match ($row['status']) {
                                    'approved' => 'bg-success',
                                    'denied' => 'bg-danger',
                                    default => 'bg-info',
                                };
                            ?>
                                <tr>
                                    <td>#<?php echo $row['request_id']; ?></td>
                                    <td>**<?php echo format_peso($row['total_amount_used']); ?>**</td>
                                    <td><span class="badge bg-<?php echo $row['overage_amount'] > 0 ? 'danger' : 'secondary'; ?>"><?php echo format_peso($row['overage_amount']); ?></span></td>
                                    <td><span class="badge <?php echo $liquidation_badge_class; ?>"><?php echo ucfirst(htmlspecialchars($row['status'])); ?></span></td>
                                    <td>
                                        <button type="button" class="btn btn-info btn-sm"
                                            data-bs-toggle="modal"
                                            data-bs-target="#liquidationDetailsModal"
                                            data-id="<?php echo $row['id']; ?>">
                                            <i class="bi bi-eye"></i> View
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="requestDetailsModal" tabindex="-1" aria-labelledby="requestDetailsModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="requestDetailsModalLabel">Request Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p><strong>Request ID:</strong> <span id="modal-req-id"></span></p>
                    <p><strong>Amount:</strong> <span id="modal-req-amount"></span></p>
                    <p><strong>Status:</strong> <span id="modal-req-status"></span></p>
                    <p><strong>Description:</strong></p>
                    <p class="bg-light p-2 border rounded" id="modal-req-description" style="white-space: pre-wrap;"></p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="liquidationDetailsModal" tabindex="-1" aria-labelledby="liquidationDetailsModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="liquidationDetailsModalLabel">Liquidation Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p><strong>Itemized Expenses:</strong></p>
                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Description</th>
                                    <th>Price</th>
                                    <th>Receipt</th>
                                </tr>
                            </thead>
                            <tbody id="liquidation-item-list">
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="confirmModal" tabindex="-1" aria-labelledby="confirmModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="confirmModalLabel">Confirm Submission</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    Are you sure you want to submit this multi-item liquidation? Please review all details and **Overage Amount** before proceeding.
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-success" onclick="document.getElementById('liquidationForm').submit();">Confirm Submit</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const approvedAmounts = <?php echo json_encode($approved_amounts); ?>;
        let itemCounter = 0;

        function formatPesoJS(amount) {
            return '₱' + parseFloat(amount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        function getApprovedAmount() {
            const select = document.getElementById('request_id');
            const selectedId = select.value;
            return approvedAmounts[selectedId] || 0;
        }

        function calculateTotalSpent() {
            let total = 0;
            document.querySelectorAll('input[name="item_price[]"]').forEach(input => {
                total += parseFloat(input.value) || 0;
            });
            return total;
        }

        function updateLiquidationSummary() {
            const approvedAmount = getApprovedAmount();
            const totalSpent = calculateTotalSpent();
            const overage = Math.max(0, totalSpent - approvedAmount);
            
            document.getElementById('approvedAmountText').textContent = 'Approved Amount: ' + formatPesoJS(approvedAmount);
            document.getElementById('approvedLimit').textContent = formatPesoJS(approvedAmount);
            document.getElementById('totalSpent').textContent = formatPesoJS(totalSpent);
            document.getElementById('overageAmount').textContent = formatPesoJS(overage);
            
            const overageElement = document.getElementById('overageAmount');
            if (overage > 0) {
                overageElement.classList.add('text-danger');
                overageElement.classList.remove('text-success', 'text-secondary');
            } else {
                overageElement.classList.add('text-success');
                overageElement.classList.remove('text-danger', 'text-secondary');
            }

            if (approvedAmount > 0 && document.querySelectorAll('.item-row').length === 0) {
                addItemField();
            }
        }

        function removeItemField(button) {
            button.closest('.item-row').remove();
            updateLiquidationSummary();
        }

        function validateFile(input) {
            const file = input.files[0];
            if (!file) return;

            const allowedTypes = ['image/jpeg', 'image/png', 'image/gif'];
            const maxSize = 5 * 1024 * 1024;

            if (!allowedTypes.includes(file.type)) {
                alert('Invalid file type. Only JPG, PNG, and GIF are allowed.');
                input.value = '';
                return;
            }

            if (file.size > maxSize) {
                alert('File is too large. Maximum size is 5MB.');
                input.value = '';
                return;
            }
        }

        function addItemField() {
            itemCounter++;
            const container = document.getElementById('item-list-container');
            const approvedAmount = getApprovedAmount();
            
            if (approvedAmount === 0) {
                alert("Please select an Approved Request first.");
                return;
            }

            const itemDiv = document.createElement('div');
            itemDiv.className = 'item-row mb-3 p-2 border rounded';
            itemDiv.id = 'item-row-' + itemCounter;
            
            itemDiv.innerHTML = `
                <div class="row g-2">
                    <div class="col-md-12 d-flex justify-content-between align-items-center">
                        <small class="fw-bold">Item #${itemCounter}</small>
                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeItemField(this)"><i class="bi bi-x"></i> Remove</button>
                    </div>
                    <div class="col-md-6">
                        <input type="text" name="item_description[]" class="form-control form-control-sm" placeholder="Description (e.g., Bond Paper)" required>
                    </div>
                    <div class="col-md-6">
                        <input type="number" step="0.01" name="item_price[]" class="form-control form-control-sm item-price-input" placeholder="Price (₱)" oninput="updateLiquidationSummary()" required>
                    </div>
                    <div class="col-md-12">
                        <label for="receipt_${itemCounter}" class="form-label form-label-sm">Receipt Image</label>
                        <input type="file" name="receipts[]" id="receipt_${itemCounter}" class="form-control form-control-sm" accept="image/jpeg,image/png,image/gif" onchange="validateFile(this)" required>
                        <small class="form-text text-muted">A receipt for this item is required. (JPG, PNG, GIF, Max 5MB)</small>
                    </div>
                </div>
            `;
            container.appendChild(itemDiv);
        }

        document.addEventListener('DOMContentLoaded', () => {
            if (getApprovedAmount() > 0) {
            }
            updateLiquidationSummary(); 
        });

        var requestModal = document.getElementById('requestDetailsModal');
        requestModal.addEventListener('show.bs.modal', function (event) {
            var button = event.relatedTarget;
            document.getElementById('modal-req-id').textContent = button.getAttribute('data-id');
            document.getElementById('modal-req-amount').textContent = button.getAttribute('data-amount');
            document.getElementById('modal-req-status').textContent = button.getAttribute('data-status');
            document.getElementById('modal-req-description').textContent = button.getAttribute('data-description');
        });

        var liquidationModal = document.getElementById('liquidationDetailsModal');
        liquidationModal.addEventListener('show.bs.modal', function (event) {
            var button = event.relatedTarget;
            var liquidationId = button.getAttribute('data-id');
            var itemListBody = document.getElementById('liquidation-item-list');
            
            itemListBody.innerHTML = '<tr><td colspan="3" class="text-center"><div class="spinner-border spinner-border-sm" role="status"><span class="visually-hidden">Loading...</span></div> Loading items...</td></tr>';

            fetch('get_liquidation_details.php?id=' + liquidationId)
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.items.length > 0) {
                        itemListBody.innerHTML = '';
                        data.items.forEach(item => {
                            var row = `
                                <tr>
                                    <td>${escapeHTML(item.item_description)}</td>
                                    <td>${formatPesoJS(item.item_price)}</td>
                                    <td>
                                        <a href="${escapeHTML(item.receipt_path)}" target="_blank">
                                            <img src="${escapeHTML(item.receipt_path)}" class="modal-receipt-image" alt="Receipt">
                                        </a>
                                    </td>
                                </tr>
                            `;
                            itemListBody.innerHTML += row;
                        });
                    } else {
                        itemListBody.innerHTML = `<tr><td colspan="3" class="text-center text-danger">${data.error || 'No items found.'}</td></tr>`;
                    }
                })
                .catch(error => {
                    console.error('Error fetching liquidation details:', error);
                    itemListBody.innerHTML = '<tr><td colspan="3" class="text-center text-danger">Failed to load details.</td></tr>';
                });
        });

        function escapeHTML(str) {
            if (typeof str !== 'string') return '';
            return str.replace(/[&<>"']/g, function(m) {
                return {
                    '&': '&amp;',
                    '<': '&lt;',
                    '>': '&gt;',
                    '"': '&quot;',
                    "'": '&#39;'
                }[m];
            });
        }

        document.getElementById('liquidationForm').addEventListener('submit', function(e) {
            const totalSpent = calculateTotalSpent();
            const approvedAmount = getApprovedAmount();
            
            if (totalSpent > approvedAmount) {
                const overage = totalSpent - approvedAmount;
                if (!confirm('WARNING: Your total expenditure of ' + formatPesoJS(totalSpent) + ' exceeds the approved amount of ' + formatPesoJS(approvedAmount) + ' by ' + formatPesoJS(overage) + '. This overage will be recorded as a deduction from your own money. Do you wish to proceed?')) {
                    e.preventDefault();
                    var confirmModalEl = document.getElementById('confirmModal');
                    var modal = bootstrap.Modal.getInstance(confirmModalEl);
                    if(modal) { modal.hide(); }
                    return;
                }
            }
            
            if (totalSpent <= 0) {
                 alert('Total spent amount must be greater than zero.');
                 e.preventDefault();
                 return;
            }

            if (document.querySelectorAll('.item-row').length === 0) {
                 alert('You must add at least one item to liquidate.');
                 e.preventDefault();
                 return;
            }
        });

        document.getElementById('requestForm').addEventListener('submit', function(e) {
            const amount = parseFloat(document.querySelector('input[name="amount"]').value);
            const maxPerRequest = <?php echo $max_per_request; ?>;
            const totalThisMonth = <?php echo $total_requested_this_month; ?>;
            const maxPerMonth = <?php echo $max_per_month; ?>;
            
            if (amount > maxPerRequest) {
                alert('Amount exceeds the maximum per request limit of ₱' + maxPerRequest.toLocaleString());
                e.preventDefault();
                return;
            }
            if (totalThisMonth + amount > maxPerMonth) {
                alert('This request would exceed your monthly limit. Remaining: ₱' + (maxPerMonth - totalThisMonth).toLocaleString());
                e.preventDefault();
                return;
            }
        });
    </script>
</body>
</html>