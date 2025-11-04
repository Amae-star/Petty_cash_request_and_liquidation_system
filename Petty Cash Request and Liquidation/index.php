<?php
session_start();
if (isset($_SESSION['user_id'])) {
    header("Location: dashboard.php");
    exit();
}
$message = isset($_GET['msg']) ? $_GET['msg'] : '';
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    require 'database.php';
    $username = trim($_POST['username']);
    $password = $_POST['password'];
    
    $stmt = $pdo->prepare("SELECT id, password, role FROM users WHERE username = ?");
    $stmt->execute([$username]);
    $user = $stmt->fetch();
    
    if ($user && password_verify($password, $user['password'])) {
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['role'] = $user['role'];
        header("Location: dashboard.php");
        exit();
    } else {
        $message = "Invalid username or password.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Petty Cash System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        /* Replicating the exact style block from register.php for a unified look */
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

        .btn-action {
            background-color: var(--red-maroon);
            border-color: var(--red-maroon);
            color: white;
            transition: background-color 0.3s, transform 0.2s;
        }

        .btn-action:hover {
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
            <!-- Using the same responsive width as register.php for visual consistency -->
            <div class="col-sm-10 col-md-8 col-lg-6 col-xl-5">
                <div class="form-card bg-white">
                    <h3 class="text-center mb-4 fw-bold" style="color: var(--red-maroon);">User Login</h3>
                    <?php if ($message): ?>
                        <div class="alert alert-info" role="alert"><?php echo $message; ?></div>
                    <?php endif; ?>
                    <form method="POST">
                        <div class="mb-3">
                            <label for="username" class="form-label">Username</label>
                            <input type="text" id="username" name="username" class="form-control" required value="<?php echo isset($_POST['username']) ? htmlspecialchars($_POST['username']) : ''; ?>">
                        </div>
                        <div class="mb-4">
                            <label for="password" class="form-label">Password</label>
                            <input type="password" id="password" name="password" class="form-control" required>
                        </div>
                        <button type="submit" class="btn btn-action w-100 fw-bold py-2">
                            <i class="bi bi-box-arrow-in-right me-2"></i> Log In
                        </button>
                    </form>
                    <p class="mt-4 text-center text-muted">
                        Don't have an account? <a href="register.php" style="color: var(--red-maroon);">Register here</a>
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
