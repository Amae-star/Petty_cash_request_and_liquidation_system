<?php
session_start();
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if (!isset($_SESSION['user_id']) || $_SESSION['role'] != 'admin') {
    header("Location: index.php");
    exit();
}
require 'database.php';

$admin_user_id = $_SESSION['user_id'];
$user_stmt = $pdo->prepare("SELECT username FROM users WHERE id = ?");
$user_stmt->execute([$admin_user_id]);
$admin_user = $user_stmt->fetch();
$admin_username = $admin_user ? $admin_user['username'] : 'Admin';

$message = '';
$current_tab = isset($_GET['tab']) ? $_GET['tab'] : 'dashboard';

function format_peso($amount) {
    return '₱' . number_format($amount, 2);
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && isset($_POST['csrf_token'])) {
    
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $message = "<div class='alert alert-danger'>Security error: Invalid CSRF token.</div>";
    } else {
        $action = $_POST['action'];
        
        if ($action == 'approve' || $action == 'deny') {
            $id = $_POST['id'];
            $notes = $_POST['admin_notes'] ?? null;
            $status = $action == 'approve' ? 'approved' : 'denied';
            
            if ($action == 'deny' && empty($notes)) {
                $message = "<div class='alert alert-danger'>Admin notes are required to deny a request.</div>";
            } else {
                try {
                    $stmt = $pdo->prepare("UPDATE petty_cash_requests SET status = ?, approved_at = NOW(), admin_notes = ? WHERE id = ?");
                    $stmt->execute([$status, $notes, $id]);
                    $message = "<div class='alert alert-success'>Petty Cash Request ID $id has been **$status**.</div>";
                } catch (PDOException $e) {
                    $message = "<div class='alert alert-danger'>Database Error: Could not update request.</div>";
                }
            }
        }
        
        elseif ($action == 'approve_liquidation' || $action == 'deny_liquidation') {
            $id = $_POST['id'];
            $status = $action == 'approve_liquidation' ? 'approved' : 'denied';
            try {
                $stmt = $pdo->prepare("UPDATE liquidations SET status = ?, approved_at = NOW() WHERE id = ?");
                $stmt->execute([$status, $id]);
                $message = "<div class='alert alert-success'>Liquidation ID $id has been **$status**.</div>";
            } catch (PDOException $e) {
                $message = "<div class='alert alert-danger'>Database Error: Could not update liquidation.</div>";
            }
        }
        
        elseif ($action == 'bulk_approve_requests' || $action == 'bulk_deny_requests') {
            if (isset($_POST['selected_ids']) && is_array($_POST['selected_ids'])) {
                $ids = $_POST['selected_ids'];
                $status = $action == 'bulk_approve_requests' ? 'approved' : 'denied';
                $placeholders = str_repeat('?,', count($ids) - 1) . '?';
                try {
                    $stmt = $pdo->prepare("UPDATE petty_cash_requests SET status = ?, approved_at = NOW() WHERE id IN ($placeholders)");
                    array_unshift($ids, $status);
                    $stmt->execute($ids);
                    $message = "<div class='alert alert-success'>Selected requests have been **$status**.</div>";
                } catch (PDOException $e) {
                    $message = "<div class='alert alert-danger'>Database Error: Could not update requests.</div>";
                }
            } else {
                $message = "<div class='alert alert-warning'>No requests selected for bulk action.</div>";
            }
        }
        
        elseif ($action == 'bulk_approve_liquidations' || $action == 'bulk_deny_liquidations') {
            if (isset($_POST['selected_ids']) && is_array($_POST['selected_ids'])) {
                $ids = $_POST['selected_ids'];
                $status = $action == 'bulk_approve_liquidations' ? 'approved' : 'denied';
                $placeholders = str_repeat('?,', count($ids) - 1) . '?';
                try {
                    $stmt = $pdo->prepare("UPDATE liquidations SET status = ?, approved_at = NOW() WHERE id IN ($placeholders)");
                    array_unshift($ids, $status);
                    $stmt->execute($ids);
                    $message = "<div class='alert alert-success'>Selected liquidations have been **$status**.</div>";
                } catch (PDOException $e) {
                    $message = "<div class='alert alert-danger'>Database Error: Could not update liquidations.</div>";
                }
            } else {
                $message = "<div class='alert alert-warning'>No liquidations selected for bulk action.</div>";
            }
        }
        
        elseif ($action == 'set_role' && isset($_POST['user_id']) && isset($_POST['new_role'])) {
            $user_id_to_change = $_POST['user_id'];
            $new_role = $_POST['new_role'];
            $allowed_roles = ['user', 'admin'];

            if (in_array($new_role, $allowed_roles) && $user_id_to_change != $_SESSION['user_id']) {
                try {
                    $stmt = $pdo->prepare("UPDATE users SET role = ? WHERE id = ?");
                    $stmt->execute([$new_role, $user_id_to_change]);
                    $message = "<div class='alert alert-success'>User ID $user_id_to_change role updated to **$new_role**.</div>";
                    $current_tab = 'users';
                } catch (PDOException $e) {
                    $message = "<div class='alert alert-danger'>Database Error: Could not update user role.</div>";
                }
            } elseif ($user_id_to_change == $_SESSION['user_id']) {
                $message = "<div class='alert alert-danger'>You cannot change your own role.</div>";
            }
        }
        
        elseif ($action == 'set_department' && isset($_POST['user_id']) && isset($_POST['new_department_id'])) {
            $user_id_to_change = $_POST['user_id'];
            $new_department_id = $_POST['new_department_id'];

            $dept_id = ($new_department_id === "" || $new_department_id === null) ? null : (int)$new_department_id;
            
            if ($dept_id === null || filter_var($dept_id, FILTER_VALIDATE_INT) !== false) {
                try {
                    $stmt = $pdo->prepare("UPDATE users SET department_id = ? WHERE id = ?");
                    $stmt->execute([$dept_id, $user_id_to_change]);
                    $message = "<div class='alert alert-success'>User ID $user_id_to_change department updated.</div>";
                    $current_tab = 'users';
                } catch (PDOException $e) {
                    $message = "<div class='alert alert-danger'>Database Error: Could not update user department.</div>";
                }
            } else {
                $message = "<div class='alert alert-danger'>Invalid department ID provided.</div>";
            }
        }
        
        elseif ($action == 'add_user') {
            $username = trim($_POST['username']);
            $email = trim($_POST['email']);
            $first_name = trim($_POST['first_name']);
            $last_name = trim($_POST['last_name']);
            $position = trim($_POST['position']);
            $department_id = $_POST['department_id'] ?: null;
            $role = $_POST['role'];
            
            if ($username && $email && $first_name && $last_name) {
                try {
                    $stmt = $pdo->prepare("INSERT INTO users (username, email, first_name, last_name, position, department_id, role, password) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$username, $email, $first_name, $last_name, $position, $department_id, $role, password_hash('defaultpass', PASSWORD_DEFAULT)]);
                    $message = "<div class='alert alert-success'>New user added successfully. Default password: defaultpass</div>";
                    $current_tab = 'users';
                } catch (PDOException $e) {
                    $message = "<div class='alert alert-danger'>Database Error: Could not add user.</div>";
                }
            } else {
                $message = "<div class='alert alert-danger'>All fields are required.</div>";
            }
        }
        
        elseif ($action == 'delete_user' && isset($_POST['user_id'])) {
            $user_id = $_POST['user_id'];

            if ($user_id != $_SESSION['user_id']) {
                try {
                    $pdo->beginTransaction();
                    $stmt2 = $pdo->prepare("DELETE FROM liquidations WHERE user_id = ?");
                    $stmt2->execute([$user_id]);
                    $stmt1 = $pdo->prepare("DELETE FROM petty_cash_requests WHERE user_id = ?");
                    $stmt1->execute([$user_id]);
                    $stmt3 = $pdo->prepare("DELETE FROM users WHERE id = ?");
                    $stmt3->execute([$user_id]);
                    $pdo->commit();
                    $message = "<div class='alert alert-success'>User and related records deleted successfully.</div>";
                    $current_tab = 'users';
                } catch (PDOException $e) {
                    $pdo->rollBack();
                    $message = "<div class='alert alert-danger'>Database Error: Could not delete user.</div>";
                }
            } else {
                $message = "<div class='alert alert-danger'>You cannot delete your own account.</div>";
            }
        }

        
        elseif ($action == 'add_department') {
            $dept_name = trim($_POST['dept_name']);
            if ($dept_name) {
                try {
                    $stmt = $pdo->prepare("INSERT INTO departments (name) VALUES (?)");
                    $stmt->execute([$dept_name]);
                    $message = "<div class='alert alert-success'>New department added successfully.</div>";
                    $current_tab = 'departments';
                } catch (PDOException $e) {
                    $message = "<div class='alert alert-danger'>Database Error: Could not add department.</div>";
                }
            } else {
                $message = "<div class='alert alert-danger'>Department name is required.</div>";
            }
        }
        
        elseif ($action == 'edit_department') {
            $dept_id = $_POST['dept_id'];
            $dept_name = trim($_POST['dept_name']);
            if ($dept_name) {
                try {
                    $stmt = $pdo->prepare("UPDATE departments SET name = ? WHERE id = ?");
                    $stmt->execute([$dept_name, $dept_id]);
                    $message = "<div class='alert alert-success'>Department updated.</div>";
                    $current_tab = 'departments';
                } catch (PDOException $e) {
                    $message = "<div class='alert alert-danger'>Database Error: Could not update department.</div>";
                }
            } else {
                $message = "<div class='alert alert-danger'>Department name is required.</div>";
            }
        }
        
        elseif ($action == 'delete_department') {
            $dept_id = $_POST['dept_id'];
            try {
                $stmt = $pdo->prepare("DELETE FROM departments WHERE id = ?");
                $stmt->execute([$dept_id]);
                $message = "<div class='alert alert-success'>Department deleted successfully.</div>";
                $current_tab = 'departments';
            } catch (PDOException $e) {
                $message = "<div class='alert alert-danger'>Database Error: Could not delete department.</div>";
            }
        }
    }
}

$departments = $pdo->query("SELECT * FROM departments ORDER BY name ASC")->fetchAll();
$all_users = $pdo->query("SELECT id, username FROM users ORDER BY username ASC")->fetchAll();

$pending_requests = $pdo->query("SELECT COUNT(*) FROM petty_cash_requests WHERE status = 'pending'")->fetchColumn();
$pending_liquidations = $pdo->query("SELECT COUNT(*) FROM liquidations WHERE status = 'pending'")->fetchColumn();
$total_users = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
$total_departments = count($departments);

$search_term_requests = $_GET['s_requests'] ?? '';
$status_filter = $_GET['status_filter'] ?? 'all';
$dept_filter_req = $_GET['dept_filter_req'] ?? 'all';
$date_from_req = $_GET['date_from_req'] ?? '';
$date_to_req = $_GET['date_to_req'] ?? '';

$search_term_liquidations = $_GET['s_liquidations'] ?? '';
$user_filter_liq = $_GET['user_filter_liq'] ?? 'all';
$status_filter_liq = $_GET['status_filter_liq'] ?? 'all';
$date_from_liq = $_GET['date_from_liq'] ?? '';
$date_to_liq = $_GET['date_to_liq'] ?? '';

$search_term_users = $_GET['s_users'] ?? '';
$role_filter = $_GET['role_filter'] ?? 'all';
$dept_filter_user = $_GET['dept_filter_user'] ?? 'all';

$page_requests = isset($_GET['page_requests']) ? (int)$_GET['page_requests'] : 1;
$page_liquidations = isset($_GET['page_liquidations']) ? (int)$_GET['page_liquidations'] : 1;
$page_users = isset($_GET['page_users']) ? (int)$_GET['page_users'] : 1;
$limit = 10;
$offset_requests = ($page_requests - 1) * $limit;
$offset_liquidations = ($page_liquidations - 1) * $limit;
$offset_users = ($page_users - 1) * $limit;


$sql_requests = "
    SELECT r.*, u.username, d.name AS department 
    FROM petty_cash_requests r 
    JOIN users u ON r.user_id = u.id 
    LEFT JOIN departments d ON u.department_id = d.id 
";
$params_requests = [];
$where_clauses_requests = [];

if ($search_term_requests) {
    $where_clauses_requests[] = "(r.description LIKE ? OR u.username LIKE ?)";
    $params_requests[] = "%$search_term_requests%";
    $params_requests[] = "%$search_term_requests%";
}
if ($status_filter && $status_filter != 'all') {
    $where_clauses_requests[] = "r.status = ?";
    $params_requests[] = $status_filter;
}
if ($dept_filter_req && $dept_filter_req != 'all') {
    if ($dept_filter_req === 'unassigned') {
        $where_clauses_requests[] = "u.department_id IS NULL";
    } else {
        $where_clauses_requests[] = "u.department_id = ?";
        $params_requests[] = $dept_filter_req;
    }
}
if ($date_from_req) {
    $where_clauses_requests[] = "r.requested_at >= ?";
    $params_requests[] = $date_from_req . ' 00:00:00';
}
if ($date_to_req) {
    $where_clauses_requests[] = "r.requested_at <= ?";
    $params_requests[] = $date_to_req . ' 23:59:59';
}

if (!empty($where_clauses_requests)) {
    $sql_requests .= " WHERE " . implode(" AND ", $where_clauses_requests);
}
$sql_requests .= " ORDER BY r.requested_at DESC LIMIT $limit OFFSET $offset_requests";

$stmt_requests = $pdo->prepare($sql_requests);
$stmt_requests->execute($params_requests);
$requests = $stmt_requests->fetchAll();

$sql_count_requests = "SELECT COUNT(*) FROM petty_cash_requests r JOIN users u ON r.user_id = u.id LEFT JOIN departments d ON u.department_id = d.id";
if (!empty($where_clauses_requests)) {
    $sql_count_requests .= " WHERE " . implode(" AND ", $where_clauses_requests);
}
$stmt_count_requests = $pdo->prepare($sql_count_requests);
$stmt_count_requests->execute($params_requests);
$total_requests = $stmt_count_requests->fetchColumn();
$total_pages_requests = ceil($total_requests / $limit);

$sql_liquidations = "
    SELECT 
        l.id, 
        l.request_id, 
        l.user_id, 
        l.total_amount_used,
        l.overage_amount,
        l.status AS liq_status, 
        l.submitted_at, 
        r.amount AS request_amount, 
        r.description AS request_description, 
        u.username
    FROM liquidations l 
    JOIN petty_cash_requests r ON l.request_id = r.id
    JOIN users u ON l.user_id = u.id
";
$params_liquidations = [];
$where_clauses_liquidations = [];

if ($search_term_liquidations) {
    $where_clauses_liquidations[] = "(r.description LIKE ? OR u.username LIKE ?)";
    $params_liquidations[] = "%$search_term_liquidations%";
    $params_liquidations[] = "%$search_term_liquidations%";
}
if ($user_filter_liq && $user_filter_liq != 'all') {
    $where_clauses_liquidations[] = "l.user_id = ?";
    $params_liquidations[] = $user_filter_liq;
}
if ($status_filter_liq && $status_filter_liq != 'all') {
    $where_clauses_liquidations[] = "l.status = ?";
    $params_liquidations[] = $status_filter_liq;
}
if ($date_from_liq) {
    $where_clauses_liquidations[] = "l.submitted_at >= ?";
    $params_liquidations[] = $date_from_liq . ' 00:00:00';
}
if ($date_to_liq) {
    $where_clauses_liquidations[] = "l.submitted_at <= ?";
    $params_liquidations[] = $date_to_liq . ' 23:59:59';
}

if (!empty($where_clauses_liquidations)) {
    $sql_liquidations .= " WHERE " . implode(" AND ", $where_clauses_liquidations);
}
$sql_liquidations .= " ORDER BY l.submitted_at DESC LIMIT $limit OFFSET $offset_liquidations";

$stmt_liquidations = $pdo->prepare($sql_liquidations);
$stmt_liquidations->execute($params_liquidations);
$liquidations = $stmt_liquidations->fetchAll();

$sql_count_liquidations = "SELECT COUNT(*) FROM liquidations l JOIN petty_cash_requests r ON l.request_id = r.id JOIN users u ON l.user_id = u.id";
if (!empty($where_clauses_liquidations)) {
    $sql_count_liquidations .= " WHERE " . implode(" AND ", $where_clauses_liquidations);
}
$stmt_count_liquidations = $pdo->prepare($sql_count_liquidations);
$stmt_count_liquidations->execute($params_liquidations);
$total_liquidations = $stmt_count_liquidations->fetchColumn();
$total_pages_liquidations = ceil($total_liquidations / $limit);

$sql_users = "
    SELECT 
        u.id, 
        u.username, 
        u.email, 
        u.role, 
        u.first_name, 
        u.last_name, 
        u.position, 
        d.name AS department, 
        d.id AS department_id
    FROM users u
    LEFT JOIN departments d ON u.department_id = d.id
";
$params_users = [];
$where_clauses_users = [];

if ($search_term_users) {
    $where_clauses_users[] = "(u.username LIKE ? OR u.email LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ?)";
    $params_users[] = "%$search_term_users%";
    $params_users[] = "%$search_term_users%";
    $params_users[] = "%$search_term_users%";
    $params_users[] = "%$search_term_users%";
}
if ($role_filter && $role_filter != 'all') {
    $where_clauses_users[] = "u.role = ?";
    $params_users[] = $role_filter;
}
if ($dept_filter_user && $dept_filter_user != 'all') {
    if ($dept_filter_user === 'unassigned') {
        $where_clauses_users[] = "u.department_id IS NULL";
    } else {
        $where_clauses_users[] = "u.department_id = ?";
        $params_users[] = $dept_filter_user;
    }
}

if (!empty($where_clauses_users)) {
    $sql_users .= " WHERE " . implode(" AND ", $where_clauses_users);
}
$sql_users .= " ORDER BY u.id ASC LIMIT $limit OFFSET $offset_users";

$stmt_users = $pdo->prepare($sql_users);
$stmt_users->execute($params_users);
$users = $stmt_users->fetchAll();

$sql_count_users = "SELECT COUNT(*) FROM users u LEFT JOIN departments d ON u.department_id = d.id";
if (!empty($where_clauses_users)) {
    $sql_count_users .= " WHERE " . implode(" AND ", $where_clauses_users);
}
$stmt_count_users = $pdo->prepare($sql_count_users);
$stmt_count_users->execute($params_users);
$total_users_filtered = $stmt_count_users->fetchColumn();
$total_pages_users = ceil($total_users_filtered / $limit);

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Admin Dashboard - Petty Cash System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="style.css">
    <style>
        .modal-receipt-image {
            max-width: 100px;
            height: auto;
            border: 1px solid #ddd;
            border-radius: 4px;
        }

        @media print {
            body * {
                visibility: hidden;
            }
            .printable-area, .printable-area * {
                visibility: visible;
            }
            .printable-area {
                position: absolute;
                left: 0;
                top: 0;
                width: 100%;
            }
            .no-print, .no-print * {
                display: none !important;
            }
            .no-print-in-table {
                display: none !important;
            }
            table {
                border-collapse: collapse;
                width: 100%;
                font-size: 10pt;
            }
            th, td {
                border: 1px solid #666;
                padding: 8px;
                text-align: left;
            }
            thead {
                background-color: #eee;
            }
            .badge {
                -webkit-print-color-adjust: exact;
                color-adjust: exact;
                border: 1px solid #ccc;
                background-color: inherit;
            }
            a {
                text-decoration: none;
                color: #000;
            }
        }
    </style>
</head>

<body>
    <nav class="navbar navbar-expand-lg navbar-dark bg-danger no-print">
        <div class="container">
            <a class="navbar-brand" href="#"><i class="bi bi-cash-stack"></i> Admin Dashboard</a>
            <div class="navbar-nav ms-auto d-flex align-items-center">
                <span class="navbar-text me-3 text-white">
                    Hello, <strong><?php echo htmlspecialchars($admin_username); ?></strong>
                </span>
                <a class="btn btn-outline-light" href="logout.php">
                    <i class="bi bi-box-arrow-right"></i> Logout
                </a>
            </div>
        </div>
    </nav>
    <div class="container mt-4">
        <h1 class="mb-4 no-print"><i class="bi bi-gear"></i> System Administration Panel</h1>
        
        <div class="no-print"><?php echo $message; ?></div>

        <ul class="nav nav-tabs no-print" id="adminTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <a class="nav-link <?php echo $current_tab == 'dashboard' ? 'active' : ''; ?>" id="dashboard-tab"
                    data-bs-toggle="tab" href="#dashboard" role="tab"><i class="bi bi-house"></i> Dashboard</a>
            </li>
            <li class="nav-item" role="presentation">
                <a class="nav-link <?php echo $current_tab == 'requests' ? 'active' : ''; ?>" id="requests-tab"
                    data-bs-toggle="tab" href="#requests" role="tab"><i class="bi bi-file-earmark-text"></i> Petty Cash
                    Requests</a>
            </li>
            <li class="nav-item" role="presentation">
                <a class="nav-link <?php echo $current_tab == 'liquidations' ? 'active' : ''; ?>" id="liquidations-tab"
                    data-bs-toggle="tab" href="#liquidations" role="tab"><i class="bi bi-receipt"></i> Liquidations</a>
            </li>
            <li class="nav-item" role="presentation">
                <a class="nav-link <?php echo $current_tab == 'users' ? 'active' : ''; ?>" id="users-tab"
                    data-bs-toggle="tab" href="#users" role="tab"><i class="bi bi-people"></i> User Management</a>
            </li>
            <li class="nav-item" role="presentation">
                <a class="nav-link <?php echo $current_tab == 'departments' ? 'active' : ''; ?>" id="departments-tab"
                    data-bs-toggle="tab" href="#departments" role="tab"><i class="bi bi-building"></i> Departments</a>
            </li>
        </ul>

        <div class="tab-content pt-3" id="adminTabsContent">

            <div class="tab-pane fade <?php echo $current_tab == 'dashboard' ? 'show active' : ''; ?>" id="dashboard"
                role="tabpanel">
                <h2 class="no-print"><i class="bi bi-bar-chart"></i> Overview Dashboard</h2>
                <div class="row no-print">
                    <div class="col-md-3">
                        <div class="card text-white bg-primary mb-3">
                            <div class="card-body">
                                <h5 class="card-title"><i class="bi bi-clock"></i> Pending Requests</h5>
                                <p class="card-text display-4"><?php echo $pending_requests; ?></p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card text-white bg-warning mb-3">
                            <div class="card-body">
                                <h5 class="card-title"><i class="bi bi-receipt"></i> Pending Liquidations</h5>
                                <p class="card-text display-4"><?php echo $pending_liquidations; ?></p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card text-white bg-success mb-3">
                            <div class="card-body">
                                <h5 class="card-title"><i class="bi bi-people"></i> Total Users</h5>
                                <p class="card-text display-4"><?php echo $total_users; ?></p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card text-white bg-info mb-3">
                            <div class="card-body">
                                <h5 class="card-title"><i class="bi bi-building"></i> Departments</h5>
                                <p class="card-text display-4"><?php echo $total_departments; ?></p>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="row no-print">
                    <div class="col-md-6">
                        <div class="card">
                            <div class="card-header">Recent Requests</div>
                            <div class="card-body">
                                <ul class="list-group list-group-flush">
                                    <?php
                                    $recent_requests = $pdo->query("SELECT r.id, u.username, r.amount, r.status FROM petty_cash_requests r JOIN users u ON r.user_id = u.id ORDER BY r.requested_at DESC LIMIT 5")->fetchAll();
                                    foreach ($recent_requests as $req) {
                                        echo "<li class='list-group-item'>ID {$req['id']} - {$req['username']} - " . format_peso($req['amount']) . " - <span class='badge " . ($req['status'] == 'approved' ? 'bg-success' : ($req['status'] == 'denied' ? 'bg-danger' : 'bg-warning')) . "'>{$req['status']}</span></li>";
                                    }
                                    ?>
                                </ul>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="card">
                            <div class="card-header">Recent Liquidations</div>
                            <div class="card-body">
                                <ul class="list-group list-group-flush">
                                    <?php
                                    $recent_liquidations = $pdo->query("SELECT l.id, u.username, l.total_amount_used FROM liquidations l JOIN users u ON l.user_id = u.id ORDER BY l.submitted_at DESC LIMIT 5")->fetchAll();
                                    foreach ($recent_liquidations as $liq) {
                                        echo "<li class='list-group-item'>ID {$liq['id']} - {$liq['username']} - " . format_peso($liq['total_amount_used']) . "</li>";
                                    }
                                    ?>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="tab-pane fade <?php echo $current_tab == 'requests' ? 'show active' : ''; ?>" id="requests"
                role="tabpanel">
                <h2 class="no-print"><i class="bi bi-file-earmark-text"></i> Petty Cash Requests Management</h2>

                <form method="GET" class="row g-3 align-items-end mb-3 no-print">
                    <input type="hidden" name="tab" value="requests">
                    <div class="col-md-3">
                        <label for="s_requests" class="form-label">Search (User/Description)</label>
                        <input type="text" name="s_requests" id="s_requests" class="form-control"
                            value="<?php echo htmlspecialchars($search_term_requests); ?>"
                            placeholder="Search requests...">
                    </div>
                    <div class="col-md-2">
                        <label for="status_filter" class="form-label">Status</label>
                        <select name="status_filter" id="status_filter" class="form-select">
                            <option value="all" <?php echo $status_filter == 'all' ? 'selected' : ''; ?>>All Statuses
                            </option>
                            <option value="pending" <?php echo $status_filter == 'pending' ? 'selected' : ''; ?>>Pending
                            </option>
                            <option value="approved" <?php echo $status_filter == 'approved' ? 'selected' : ''; ?>>
                                Approved</option>
                            <option value="denied" <?php echo $status_filter == 'denied' ? 'selected' : ''; ?>>Denied
                            </option>
                            <option value="liquidated" <?php echo $status_filter == 'liquidated' ? 'selected' : ''; ?>>Liquidated
                            </option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label for="dept_filter_req" class="form-label">Department</label>
                        <select name="dept_filter_req" id="dept_filter_req" class="form-select">
                            <option value="all" <?php echo $dept_filter_req == 'all' ? 'selected' : ''; ?>>All
                                Departments</option>
                            <option value="unassigned"
                                <?php echo $dept_filter_req == 'unassigned' ? 'selected' : ''; ?>>Unassigned</option>
                            <?php foreach ($departments as $dept): ?>
                            <option value="<?php echo $dept['id']; ?>"
                                <?php echo $dept_filter_req == $dept['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($dept['name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label for="date_from_req" class="form-label">Date From</label>
                        <input type="date" name="date_from_req" id="date_from_req" class="form-control"
                            value="<?php echo htmlspecialchars($date_from_req); ?>">
                    </div>
                    <div class="col-md-2">
                        <label for="date_to_req" class="form-label">Date To</label>
                        <input type="date" name="date_to_req" id="date_to_req" class="form-control"
                            value="<?php echo htmlspecialchars($date_to_req); ?>">
                    </div>
                    <div class="col-md-1 d-flex">
                        <button type="submit" class="btn btn-primary w-100 me-2"><i class="bi bi-funnel"></i></button>
                        <a href="?tab=requests" class="btn btn-secondary" title="Reset Filters"><i
                                class="bi bi-arrow-clockwise"></i></a>
                    </div>
                </form>

                <button type="button" class="btn btn-secondary mb-3 no-print" onclick="window.print()">
                    <i class="bi bi-printer"></i> Print Current View
                </button>
                
                <form method="POST" id="bulk_form_requests" class="no-print">
                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                    <input type="hidden" name="tab" value="requests">
                    <div class="d-flex justify-content-between mb-3">
                        <div>
                            <button type="submit" name="action" value="bulk_approve_requests"
                                class="btn btn-success btn-sm" onclick="return confirm('Approve selected requests?')"><i
                                    class="bi bi-check-lg"></i> Bulk Approve</button>
                            <button type="submit" name="action" value="bulk_deny_requests" class="btn btn-danger btn-sm"
                                onclick="return confirm('Deny selected requests? This action cannot add individual notes.')"><i class="bi bi-x-lg"></i> Bulk
                                Deny</button>
                        </div>
                        <div>
                            <input type="checkbox" id="select_all_requests" class="form-check-input"> <label
                                for="select_all_requests" class="form-check-label">Select All</label>
                        </div>
                    </div>
                </form>

                <div class="printable-area">
                    <div class="table-responsive">
                        <table class="table table-striped table-hover">
                            <thead>
                                <tr>
                                    <th class="no-print-in-table"><input type="checkbox" id="select_all_requests_header"></th>
                                    <th>ID</th>
                                    <th>User</th>
                                    <th>Department</th>
                                    <th>Amount</th>
                                    <th>Description</th>
                                    <th>Status</th>
                                    <th>Request Date</th>
                                    <th class="no-print-in-table">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($requests)): ?>
                                <tr>
                                    <td colspan="9" class="text-center text-muted">No petty cash requests found matching
                                        the filter criteria.</td>
                                </tr>
                                <?php endif; ?>
                                <?php foreach ($requests as $row): 
                                $badge_class = match ($row['status']) {
                                    'approved' => 'bg-success',
                                    'denied' => 'bg-danger',
                                    'liquidated' => 'bg-primary',
                                    default => 'bg-warning text-dark',
                                };
                            ?>
                                <tr>
                                    <td class="no-print-in-table"><input type="checkbox" name="selected_ids[]" value="<?php echo $row['id']; ?>"
                                            class="form-check-input select_request"></td>
                                    <td><?php echo $row['id']; ?></td>
                                    <td><?php echo htmlspecialchars($row['username']); ?></td>
                                    <td><?php echo htmlspecialchars($row['department'] ?? 'N/A'); ?></td>
                                    <td><?php echo format_peso($row['amount']); ?></td>
                                    <td><?php echo htmlspecialchars(substr($row['description'], 0, 50)) . (strlen($row['description']) > 50 ? '...' : ''); ?>
                                    </td>
                                    <td><span
                                            class="badge <?php echo $badge_class; ?>"><?php echo ucfirst(htmlspecialchars($row['status'])); ?></span>
                                    </td>
                                    <td><?php echo date('Y-m-d H:i', strtotime($row['requested_at'])); ?></td>
                                    <td class="no-print-in-table">
                                        <button type="button" class="btn btn-info btn-sm" 
                                            data-bs-toggle="modal" 
                                            data-bs-target="#requestDetailsModal"
                                            data-id="<?php echo $row['id']; ?>"
                                            data-username="<?php echo htmlspecialchars($row['username']); ?>"
                                            data-amount="<?php echo format_peso($row['amount']); ?>"
                                            data-description="<?php echo htmlspecialchars($row['description']); ?>"
                                            data-status="<?php echo htmlspecialchars($row['status']); ?>">
                                            <i class="bi bi-eye"></i> View
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <nav aria-label="Requests pagination" class="no-print">
                    <ul class="pagination justify-content-center">
                        <?php for ($i = 1; $i <= $total_pages_requests; $i++): ?>
                        <li class="page-item <?php echo $i == $page_requests ? 'active' : ''; ?>">
                            <a class="page-link"
                                href="?tab=requests&page_requests=<?php echo $i; ?>&<?php echo http_build_query(array_diff_key($_GET, ['page_requests' => ''])); ?>"><?php echo $i; ?></a>
                        </li>
                        <?php endfor; ?>
                    </ul>
                </nav>
            </div>

            <div class="tab-pane fade <?php echo $current_tab == 'liquidations' ? 'show active' : ''; ?>"
                id="liquidations" role="tabpanel">
                <h2 class="no-print"><i class="bi bi-receipt"></i> Liquidations Management</h2>

                <form method="GET" class="row g-3 align-items-end mb-3 no-print">
                    <input type="hidden" name="tab" value="liquidations">
                    <div class="col-md-3">
                        <label for="s_liquidations" class="form-label">Search (User/Description)</label>
                        <input type="text" name="s_liquidations" id="s_liquidations" class="form-control"
                            value="<?php echo htmlspecialchars($search_term_liquidations); ?>"
                            placeholder="Search liquidations...">
                    </div>
                    <div class="col-md-2">
                        <label for="user_filter_liq" class="form-label">User</label>
                        <select name="user_filter_liq" id="user_filter_liq" class="form-select">
                            <option value="all" <?php echo $user_filter_liq == 'all' ? 'selected' : ''; ?>>All Users
                            </option>
                            <?php foreach ($all_users as $user): ?>
                            <option value="<?php echo $user['id']; ?>"
                                <?php echo $user_filter_liq == $user['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($user['username']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label for="status_filter_liq" class="form-label">Status</label>
                        <select name="status_filter_liq" id="status_filter_liq" class="form-select">
                            <option value="all" <?php echo $status_filter_liq == 'all' ? 'selected' : ''; ?>>All
                                Statuses</option>
                            <option value="pending" <?php echo $status_filter_liq == 'pending' ? 'selected' : ''; ?>>
                                Pending</option>
                            <option value="approved" <?php echo $status_filter_liq == 'approved' ? 'selected' : ''; ?>>
                                Approved</option>
                            <option value="denied" <?php echo $status_filter_liq == 'denied' ? 'selected' : ''; ?>>
                                Denied</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label for="date_from_liq" class="form-label">Date From</label>
                        <input type="date" name="date_from_liq" id="date_from_liq" class="form-control"
                            value="<?php echo htmlspecialchars($date_from_liq); ?>">
                    </div>
                    <div class="col-md-2">
                        <label for="date_to_liq" class="form-label">Date To</label>
                        <input type="date" name="date_to_liq" id="date_to_liq" class="form-control"
                            value="<?php echo htmlspecialchars($date_to_liq); ?>">
                    </div>
                    <div class="col-md-1 d-flex">
                        <button type="submit" class="btn btn-primary w-100 me-2"><i class="bi bi-funnel"></i></button>
                        <a href="?tab=liquidations" class="btn btn-secondary" title="Reset Filters"><i
                                class="bi bi-arrow-clockwise"></i></a>
                    </div>
                </form>

                <button type="button" class="btn btn-secondary mb-3 no-print" onclick="window.print()">
                    <i class="bi bi-printer"></i> Print Current View
                </button>

                <form method="POST" id="bulk_form_liquidations" class="no-print">
                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                    <input type="hidden" name="tab" value="liquidations">
                    <div class="d-flex justify-content-between mb-3">
                        <div>
                            <button type="submit" name="action" value="bulk_approve_liquidations"
                                class="btn btn-success btn-sm"
                                onclick="return confirm('Approve selected liquidations?')"><i
                                    class="bi bi-check-lg"></i> Bulk Approve</button>
                            <button type="submit" name="action" value="bulk_deny_liquidations"
                                class="btn btn-danger btn-sm" onclick="return confirm('Deny selected liquidations?')"><i
                                    class="bi bi-x-lg"></i> Bulk Deny</button>
                        </div>
                        <div>
                            <input type="checkbox" id="select_all_liquidations" class="form-check-input"> <label
                                for="select_all_liquidations" class="form-check-label">Select All</label>
                        </div>
                    </div>
                </form>

                <div class="printable-area">
                    <div class="table-responsive">
                        <table class="table table-striped table-hover">
                            <thead>
                                <tr>
                                    <th class="no-print-in-table"><input type="checkbox" id="select_all_liquidations_header"></th>
                                    <th>ID</th>
                                    <th>User</th>
                                    <th>Request Amount</th>
                                    <th>Amount Used</th>
                                    <th>Overage</th>
                                    <th>Status</th>
                                    <th>Date Submitted</th>
                                    <th class="no-print-in-table">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($liquidations)): ?>
                                <tr>
                                    <td colspan="9" class="text-center text-muted">No liquidations found matching the
                                        filter criteria.</td>
                                </tr>
                                <?php endif; ?>
                                <?php foreach ($liquidations as $row): 
                                $badge_class = match ($row['liq_status']) {
                                    'approved' => 'bg-success',
                                    'denied' => 'bg-danger',
                                    default => 'bg-warning text-dark',
                                };
                            ?>
                                <tr>
                                    <td class="no-print-in-table"><input type="checkbox" name="selected_ids[]" value="<?php echo $row['id']; ?>"
                                            class="form-check-input select_liquidation"></td>
                                    <td><?php echo $row['id']; ?></td>
                                    <td><?php echo htmlspecialchars($row['username']); ?></td>
                                    <td><?php echo format_peso($row['request_amount']); ?></td>
                                    <td><?php echo format_peso($row['total_amount_used']); ?></td>
                                    <td><span class="badge bg-<?php echo $row['overage_amount'] > 0 ? 'danger' : 'secondary'; ?>"><?php echo format_peso($row['overage_amount']); ?></span></td>
                                    <td><span
                                            class="badge <?php echo $badge_class; ?>"><?php echo ucfirst(htmlspecialchars($row['liq_status'] ?? 'pending')); ?></span>
                                    </td>
                                    <td><?php echo date('Y-m-d H:i', strtotime($row['submitted_at'])); ?></td>
                                    <td class="no-print-in-table">
                                        <button type="button" class="btn btn-info btn-sm"
                                            data-bs-toggle="modal"
                                            data-bs-target="#liquidationDetailsModal"
                                            data-id="<?php echo $row['id']; ?>">
                                            <i class="bi bi-eye"></i> View Items
                                        </button>
                                        
                                        <?php if (($row['liq_status'] ?? 'pending') == 'pending'): ?>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="id" value="<?php echo $row['id']; ?>">
                                            <input type="hidden" name="csrf_token"
                                                value="<?php echo $_SESSION['csrf_token']; ?>">
                                            <input type="hidden" name="tab" value="liquidations">
                                            <button type="submit" name="action" value="approve_liquidation"
                                                class="btn btn-success btn-sm" title="Approve"><i
                                                    class="bi bi-check-lg"></i></button>
                                        </form>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="id" value="<?php echo $row['id']; ?>">
                                            <input type="hidden" name="csrf_token"
                                                value="<?php echo $_SESSION['csrf_token']; ?>">
                                            <input type="hidden" name="tab" value="liquidations">
                                            <button type="submit" name="action" value="deny_liquidation"
                                                class="btn btn-danger btn-sm" title="Deny"><i
                                                    class="bi bi-x-lg"></i></button>
                                        </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <nav aria-label="Liquidations pagination" class="no-print">
                    <ul class="pagination justify-content-center">
                        <?php for ($i = 1; $i <= $total_pages_liquidations; $i++): ?>
                        <li class="page-item <?php echo $i == $page_liquidations ? 'active' : ''; ?>">
                            <a class="page-link"
                                href="?tab=liquidations&page_liquidations=<?php echo $i; ?>&<?php echo http_build_query(array_diff_key($_GET, ['page_liquidations' => ''])); ?>"><?php echo $i; ?></a>
                        </li>
                        <?php endfor; ?>
                    </ul>
                </nav>
            </div>

            <div class="tab-pane fade <?php echo $current_tab == 'users' ? 'show active' : ''; ?>" id="users"
                role="tabpanel">
                <h2 class="no-print"><i class="bi bi-people"></i> User Management</h2>

                <button class="btn btn-primary mb-3 no-print" data-bs-toggle="modal" data-bs-target="#addUserModal"><i
                        class="bi bi-person-plus"></i> Add New User</button>

                <form method="GET" class="row g-3 align-items-end mb-3 no-print">
                    <input type="hidden" name="tab" value="users">
                    <div class="col-md-4">
                        <label for="s_users" class="form-label">Search (User/Name/Email)</label>
                        <input type="text" name="s_users" id="s_users" class="form-control"
                            value="<?php echo htmlspecialchars($search_term_users); ?>" placeholder="Search users...">
                    </div>
                    <div class="col-md-3">
                        <label for="role_filter" class="form-label">Role</label>
                        <select name="role_filter" id="role_filter" class="form-select">
                            <option value="all" <?php echo $role_filter == 'all' ? 'selected' : ''; ?>>All Roles
                            </option>
                            <option value="admin" <?php echo $role_filter == 'admin' ? 'selected' : ''; ?>>Admin
                            </option>
                            <option value="user" <?php echo $role_filter == 'user' ? 'selected' : ''; ?>>User</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label for="dept_filter_user" class="form-label">Department</label>
                        <select name="dept_filter_user" id="dept_filter_user" class="form-select">
                            <option value="all" <?php echo $dept_filter_user == 'all' ? 'selected' : ''; ?>>All
                                Departments</option>
                            <option value="unassigned"
                                <?php echo $dept_filter_user == 'unassigned' ? 'selected' : ''; ?>>Unassigned</option>
                            <?php foreach ($departments as $dept): ?>
                            <option value="<?php echo $dept['id']; ?>"
                                <?php echo $dept_filter_user == $dept['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($dept['name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2 d-flex">
                        <button type="submit" class="btn btn-primary w-100 me-2"><i class="bi bi-funnel"></i></button>
                        <a href="?tab=users" class="btn btn-secondary" title="Reset Filters"><i
                                class="bi bi-arrow-clockwise"></i></a>
                    </div>
                </form>

                <button type="button" class="btn btn-secondary mb-3 no-print" onclick="window.print()">
                    <i class="bi bi-printer"></i> Print Current View
                </button>
                
                <div class="printable-area">
                    <div class="table-responsive">
                        <table class="table table-striped table-hover align-middle">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Name</th>
                                    <th>Position</th>
                                    <th>Username</th>
                                    <th>Email</th>
                                    <th>Department</th>
                                    <th>Role</th>
                                    <th class="no-print-in-table">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($users)): ?>
                                <tr>
                                    <td colspan="8" class="text-center text-muted">No users found matching the filter
                                        criteria.</td>
                                </tr>
                                <?php endif; ?>
                                <?php foreach ($users as $row): ?>
                                <tr>
                                    <td><?php echo $row['id']; ?></td>
                                    <td><?php echo htmlspecialchars($row['first_name'] . ' ' . $row['last_name']); ?></td>
                                    <td><?php echo htmlspecialchars($row['position']); ?></td>
                                    <td><?php echo htmlspecialchars($row['username']); ?></td>
                                    <td><?php echo htmlspecialchars($row['email']); ?></td>
                                    <td class="no-print-in-table">
                                        <form method="POST" style="display:flex; align-items:center;">
                                            <input type="hidden" name="user_id" value="<?php echo $row['id']; ?>">
                                            <input type="hidden" name="csrf_token"
                                                value="<?php echo $_SESSION['csrf_token']; ?>">
                                            <input type="hidden" name="action" value="set_department">
                                            <input type="hidden" name="tab" value="users">
                                            <select name="new_department_id" class="form-select form-select-sm"
                                                onchange="this.form.submit()">
                                                <option value=""
                                                    <?php echo $row['department_id'] === null ? 'selected' : 'disabled'; ?>>
                                                    --- Assign Dept ---</option>
                                                <?php foreach ($departments as $dept): ?>
                                                <option value="<?php echo $dept['id']; ?>"
                                                    <?php echo $row['department_id'] == $dept['id'] ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($dept['name']); ?>
                                                </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </form>
                                    </td>
                                    <td class="d-print-none"><?php echo htmlspecialchars($row['department'] ?? 'N/A'); ?></td>
                                    <td><span
                                            class="badge <?php echo $row['role'] == 'admin' ? 'bg-danger' : 'bg-primary'; ?>"><?php echo ucfirst($row['role']); ?></span>
                                    </td>
                                    <td class="no-print-in-table">
                                        <?php if ($row['id'] != $_SESSION['user_id']): ?>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="user_id" value="<?php echo $row['id']; ?>">
                                            <input type="hidden" name="csrf_token"
                                                value="<?php echo $_SESSION['csrf_token']; ?>">
                                            <input type="hidden" name="action" value="set_role">
                                            <input type="hidden" name="tab" value="users">
                                            <?php if ($row['role'] == 'admin'): ?>
                                            <input type="hidden" name="new_role" value="user">
                                            <button type="submit" class="btn btn-warning btn-sm" title="Demote to User">
                                                <i class="bi bi-arrow-down-circle"></i> Demote
                                            </button>
                                            <?php else: ?>
                                            <input type="hidden" name="new_role" value="admin">
                                            <button type="submit" class="btn btn-danger btn-sm" title="Promote to Admin">
                                                <i class="bi bi-arrow-up-circle"></i> Promote
                                            </button>
                                            <?php endif; ?>
                                        </form>
                                        <form method="POST" style="display:inline; margin-left:5px;">
                                            <input type="hidden" name="user_id" value="<?php echo $row['id']; ?>">
                                            <input type="hidden" name="csrf_token"
                                                value="<?php echo $_SESSION['csrf_token']; ?>">
                                            <input type="hidden" name="action" value="delete_user">
                                            <input type="hidden" name="tab" value="users">
                                            <button type="submit" class="btn btn-danger btn-sm" title="Delete User"
                                                onclick="return confirm('Are you sure you want to delete this user?')">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                        <?php else: ?>
                                        <span class="text-muted">Current Admin</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <nav aria-label="Users pagination" class="no-print">
                    <ul class="pagination justify-content-center">
                        <?php for ($i = 1; $i <= $total_pages_users; $i++): ?>
                        <li class="page-item <?php echo $i == $page_users ? 'active' : ''; ?>">
                            <a class="page-link"
                                href="?tab=users&page_users=<?php echo $i; ?>&<?php echo http_build_query(array_diff_key($_GET, ['page_users' => ''])); ?>"><?php echo $i; ?></a>
                        </li>
                        <?php endfor; ?>
                    </ul>
                </nav>
            </div>

            <div class="tab-pane fade <?php echo $current_tab == 'departments' ? 'show active' : ''; ?>"
                id="departments" role="tabpanel">
                <h2 class="no-print"><i class="bi bi-building"></i> Departments Management</h2>

                <button class="btn btn-primary mb-3 no-print" data-bs-toggle="modal" data-bs-target="#addDepartmentModal"><i
                        class="bi bi-plus-circle"></i> Add New Department</button>
                        
                <button type="button" class="btn btn-secondary mb-3 no-print" onclick="window.print()">
                    <i class="bi bi-printer"></i> Print Current View
                </button>

                <div class="printable-area">
                    <div class="table-responsive">
                        <table class="table table-striped table-hover">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Name</th>
                                    <th class="no-print-in-table">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($departments)): ?>
                                <li class="list-group-item text-muted">No departments defined in the database.</li>
                                <?php endif; ?>
                                <?php foreach ($departments as $dept): ?>
                                <tr>
                                    <td><?php echo $dept['id']; ?></td>
                                    <td><?php echo htmlspecialchars($dept['name']); ?></td>
                                    <td class="no-print-in-table">
                                        <button class="btn btn-warning btn-sm" data-bs-toggle="modal"
                                            data-bs-target="#editDepartmentModal" data-id="<?php echo $dept['id']; ?>"
                                            data-name="<?php echo htmlspecialchars($dept['name']); ?>"><i
                                                class="bi bi-pencil"></i> Edit</button>
                                        <form method="POST" style="display:inline; margin-left:5px;">
                                            <input type="hidden" name="dept_id" value="<?php echo $dept['id']; ?>">
                                            <input type="hidden" name="csrf_token"
                                                value="<?php echo $_SESSION['csrf_token']; ?>">
                                            <input type="hidden" name="action" value="delete_department">
                                            <button type="submit" class="btn btn-danger btn-sm" title="Delete Department"
                                                onclick="return confirm('Are you sure you want to delete this department?')">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div>
    </div>

    <div class="modal fade no-print" id="addUserModal" tabindex="-1" aria-labelledby="addUserModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title" id="addUserModalLabel">Add New User</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                        <input type="hidden" name="action" value="add_user">
                        <input type="hidden" name="tab" value="users">
                        <div class="mb-3">
                            <label for="username" class="form-label">Username</label>
                            <input type="text" name="username" id="username" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label for="email" class="form-label">Email</label>
                            <input type="email" name="email" id="email" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label for="first_name" class="form-label">First Name</label>
                            <input type="text" name="first_name" id="first_name" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label for="last_name" class="form-label">Last Name</label>
                            <input type="text" name="last_name" id="last_name" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label for="position" class="form-label">Position</label>
                            <input type="text" name="position" id="position" class="form-control">
                        </div>
                        <div class="mb-3">
                            <label for="department_id" class="form-label">Department</label>
                            <select name="department_id" id="department_id" class="form-select">
                                <option value="">--- Select Department ---</option>
                                <?php foreach ($departments as $dept): ?>
                                <option value="<?php echo $dept['id']; ?>">
                                    <?php echo htmlspecialchars($dept['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label for="role" class="form-label">Role</label>
                            <select name="role" id="role" class="form-select" required>
                                <option value="user">User</option>
                                <option value="admin">Admin</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-primary">Add User</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade no-print" id="addDepartmentModal" tabindex="-1" aria-labelledby="addDepartmentModalLabel"
        aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title" id="addDepartmentModalLabel">Add New Department</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                        <input type="hidden" name="action" value="add_department">
                        <input type="hidden" name="tab" value="departments">
                        <div class="mb-3">
                            <label for="dept_name" class="form-label">Department Name</label>
                            <input type="text" name="dept_name" id="dept_name" class="form-control" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-primary">Add Department</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade no-print" id="editDepartmentModal" tabindex="-1" aria-labelledby="editDepartmentModalLabel"
        aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title" id="editDepartmentModalLabel">Edit Department</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                        <input type="hidden" name="action" value="edit_department">
                        <input type="hidden" name="dept_id" id="edit_dept_id">
                        <input type="hidden" name="tab" value="departments">
                        <div class="mb-3">
                            <label for="edit_dept_name" class="form-label">Department Name</label>
                            <input type="text" name="dept_name" id="edit_dept_name" class="form-control" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-primary">Update Department</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade no-print" id="requestDetailsModal" tabindex="-1" aria-labelledby="requestDetailsModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title" id="requestDetailsModalLabel">Request Details</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                        <input type="hidden" name="id" id="modal-req-id">
                        <input type="hidden" name="tab" value="requests">
                        
                        <p><strong>Request ID:</strong> <span id="modal-req-id-display"></span></p>
                        <p><strong>User:</strong> <span id="modal-req-username"></span></p>
                        <p><strong>Amount:</strong> <span id="modal-req-amount"></span></p>
                        <p><strong>Status:</strong> <span id="modal-req-status"></span></p>
                        <p><strong>Description:</strong></p>
                        <p class="bg-light p-2 border rounded" id="modal-req-description" style="white-space: pre-wrap; min-height: 100px;"></p>
                        
                        <div id="admin-notes-section">
                            <hr>
                            <div class="mb-3">
                                <label for="modal-admin-notes" class="form-label"><strong>Admin Notes (Required for Denial)</strong></label>
                                <textarea name="admin_notes" id="modal-admin-notes" class="form-control" rows="3" placeholder="Provide a reason for approval or denial..."></textarea>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer" id="modal-req-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="submit" name="action" value="deny" class="btn btn-danger">Deny</button>
                        <button type="submit" name="action" value="approve" class="btn btn-success">Approve</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade no-print" id="liquidationDetailsModal" tabindex="-1" aria-labelledby="liquidationDetailsModalLabel" aria-hidden="true">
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

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    var currentTabId = '<?php echo $current_tab; ?>';
    var activeTab = document.getElementById(currentTabId + '-tab');
    if (activeTab) {
        var tab = new bootstrap.Tab(activeTab);
        tab.show();
    }

    var triggerTabList = document.querySelectorAll('#adminTabs a');
    triggerTabList.forEach(triggerEl => {
        triggerEl.addEventListener('click', event => {
            event.preventDefault();
            const newTabName = triggerEl.getAttribute('href').substring(1);
            const url = new URL(window.location.href);
            url.searchParams.set('tab', newTabName);
            history.pushState(null, null, url.toString());
            new bootstrap.Tab(triggerEl).show();
        });
    });

    document.getElementById('select_all_requests_header').addEventListener('change', function() {
        const checkboxes = document.querySelectorAll('.select_request');
        checkboxes.forEach(cb => cb.checked = this.checked);
    });
    document.getElementById('select_all_requests').addEventListener('change', function() {
        const checkboxes = document.querySelectorAll('.select_request');
        checkboxes.forEach(cb => cb.checked = this.checked);
    });

    document.getElementById('select_all_liquidations_header').addEventListener('change', function() {
        const checkboxes = document.querySelectorAll('.select_liquidation');
        checkboxes.forEach(cb => cb.checked = this.checked);
    });
    document.getElementById('select_all_liquidations').addEventListener('change', function() {
        const checkboxes = document.querySelectorAll('.select_liquidation');
        checkboxes.forEach(cb => cb.checked = this.checked);
    });

    var editDepartmentModal = document.getElementById('editDepartmentModal');
    editDepartmentModal.addEventListener('show.bs.modal', function(event) {
        var button = event.relatedTarget;
        var deptId = button.getAttribute('data-id');
        var deptName = button.getAttribute('data-name');
        var modal = this;
        modal.querySelector('#edit_dept_id').value = deptId;
        modal.querySelector('#edit_dept_name').value = deptName;
    });

    var requestModal = document.getElementById('requestDetailsModal');
    requestModal.addEventListener('show.bs.modal', function (event) {
        var button = event.relatedTarget;
        var id = button.getAttribute('data-id');
        var username = button.getAttribute('data-username');
        var amount = button.getAttribute('data-amount');
        var description = button.getAttribute('data-description');
        var status = button.getAttribute('data-status');
        
        var modal = this;
        modal.querySelector('#modal-req-id').value = id;
        modal.querySelector('#modal-req-id-display').textContent = id;
        modal.querySelector('#modal-req-username').textContent = username;
        modal.querySelector('#modal-req-amount').textContent = amount;
        modal.querySelector('#modal-req-description').textContent = description;
        modal.querySelector('#modal-req-status').textContent = status;
        
        var footer = modal.querySelector('#modal-req-footer');
        var notesSection = modal.querySelector('#admin-notes-section');
        if (status === 'pending') {
            footer.style.display = 'flex';
            notesSection.style.display = 'block';
        } else {
            footer.style.display = 'none';
            notesSection.style.display = 'none';
        }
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
    
    function formatPesoJS(amount) {
        return '₱' + parseFloat(amount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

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
    </script>
</body>
</html>

