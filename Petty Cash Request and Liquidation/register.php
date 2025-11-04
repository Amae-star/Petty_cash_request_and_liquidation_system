<?php
session_start();
if (isset($_SESSION['user_id'])) {
    header("Location: dashboard.php");
    exit();
}
require 'database.php';
$message = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $first_name = trim($_POST['first_name']);
    $last_name = trim($_POST['last_name']);
    $position = trim($_POST['position']);
    $username = trim($_POST['username']);
    $password = password_hash($_POST['password'], PASSWORD_DEFAULT);
    $email = trim($_POST['email']);
    $department_id = $_POST['department_id'];
    
    
    if (empty($first_name) || empty($last_name) || empty($position) || empty($username) || empty($_POST['password']) || empty($email) || empty($department_id)) {
        // NOTE: We check $_POST['password'] here, as $password is the hashed version and is never empty.
        $message = "All fields are required.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = "Invalid email format.";
    } else {
        // --- START OF FIX: Check for existing username or email ---
        $check_stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ? OR email = ?");
        $check_stmt->execute([$username, $email]);
        $count = $check_stmt->fetchColumn();

        if ($count > 0) {
            $message = "Registration failed. The username or email address is already in use.";
        } else {
            // --- END OF FIX: Proceed with insertion only if unique ---
            
            // Original SQL to insert new user
            $stmt = $pdo->prepare("INSERT INTO users (first_name, last_name, position, username, password, email, department_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
            
            // Line 26: This is where your fatal error occurred previously.
            if ($stmt->execute([$first_name, $last_name, $position, $username, $password, $email, $department_id])) {
                $message = "Registration successful! Please log in.";
                header("Location: index.php?msg=" . urlencode($message));
                exit();
            } else {
                // This catch-all error might still happen for other, rarer database issues.
                $message = "Registration failed due to an unexpected database error.";
            }
        }
    }
}

$departments = $pdo->query("SELECT * FROM departments")->fetchAll();
// ... rest of your HTML code remains the same
?>


<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register - Petty Cash System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        :root {
            /* Custom Red/Maroon Palette */
            --red-maroon: #A52A2A; 
            --red-maroon-hover: #8B0000;
            --navbar-bg: #8B0000;
            --main-bg: #f4f7f6; /* Light gray background for contrast */
        }

        body {
            background-color: var(--main-bg);
            font-family: 'Inter', sans-serif;
        }

        .navbar {
            background-color: var(--navbar-bg) !important;
        }

        .form-card {
            border: none;
            border-radius: 12px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.1);
            padding: 30px;
        }

        .btn-register {
            background-color: var(--red-maroon);
            border-color: var(--red-maroon);
            color: white;
            transition: background-color 0.3s, transform 0.2s;
        }

        .btn-register:hover {
            background-color: var(--red-maroon-hover);
            border-color: var(--red-maroon-hover);
            transform: translateY(-1px);
            color: white;
        }

        .form-control:focus, .form-select:focus {
            border-color: var(--red-maroon);
            box-shadow: 0 0 0 0.25rem rgba(165, 42, 42, 0.25); 
        }
    </style>
</head>
<body class="d-flex flex-column min-vh-100">
    <nav class="navbar navbar-expand-lg navbar-dark shadow-sm">
       
    </nav>
    <div class="container my-auto py-5">
        <div class="row justify-content-center">
            <div class="col-sm-10 col-md-8 col-lg-6 col-xl-5">
                <div class="form-card bg-white">
                    <h3 class="text-center mb-4 fw-bold" style="color: var(--red-maroon);">Create Account</h3>
                    <?php if ($message): ?>
                        <div class="alert alert-info" role="alert"><?php echo $message; ?></div>
                    <?php endif; ?>
                    <form method="POST">
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="first_name" class="form-label">First Name</label>
                                <input type="text" id="first_name" name="first_name" class="form-control" required value="<?php echo isset($_POST['first_name']) ? htmlspecialchars($_POST['first_name']) : ''; ?>">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="last_name" class="form-label">Last Name</label>
                                <input type="text" id="last_name" name="last_name" class="form-control" required value="<?php echo isset($_POST['last_name']) ? htmlspecialchars($_POST['last_name']) : ''; ?>">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="position" class="form-label">Position/Title</label>
                            <input type="text" id="position" name="position" class="form-control" required value="<?php echo isset($_POST['position']) ? htmlspecialchars($_POST['position']) : ''; ?>">
                        </div>
                        
                        <div class="mb-3">
                            <label for="username" class="form-label">Username</label>
                            <input type="text" id="username" name="username" class="form-control" required value="<?php echo isset($_POST['username']) ? htmlspecialchars($_POST['username']) : ''; ?>">
                        </div>
                        <div class="mb-3">
                            <label for="email" class="form-label">Email Address</label>
                            <input type="email" id="email" name="email" class="form-control" required value="<?php echo isset($_POST['email']) ? htmlspecialchars($_POST['email']) : ''; ?>">
                        </div>
                        <div class="mb-3">
                            <label for="password" class="form-label">Password</label>
                            <input type="password" id="password" name="password" class="form-control" required>
                        </div>
                        <div class="mb-4">
                            <label for="department_id" class="form-label">Department</label>
                            <select id="department_id" name="department_id" class="form-select" required>
                                <option value="" disabled selected>Select your Department</option>
                                <?php foreach ($departments as $dept): ?>
                                    <option value="<?php echo $dept['id']; ?>" <?php echo (isset($_POST['department_id']) && $_POST['department_id'] == $dept['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($dept['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-register w-100 fw-bold py-2">
                            <i class="bi bi-person-plus-fill me-2"></i> Register New User
                        </button>
                    </form>
                    <p class="mt-4 text-center text-muted">
                        Already have an account? <a href="index.php" style="color: var(--red-maroon);">Log in here</a>
                    </p>
                </div>
            </div>
        </div>
    </div>
    
    <footer class="mt-auto py-3 text-center text-muted small">
        <div class="container">
            &copy; <?php echo date('Y'); ?> Petty Cash System.
        </div>
    </footer>
</body>
</html>
