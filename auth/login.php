<?php
session_start();
$loginError = $_SESSION['login_error'] ?? '';
$loginEmail = $_SESSION['login_email'] ?? '';
unset($_SESSION['login_error'], $_SESSION['login_email']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Login | PawPal</title>
    <link rel="stylesheet" href="../assets/css/style_v2.css?v=2">
    <style>
        .login-links{
            margin-top:20px;
            padding-top:12px;
            border-top:1px solid #e5e7eb;
            display:grid;
            gap:12px;
            text-align:center;
        }
        .login-links p{margin:0}
        .login-links a{
            color:#0f766e;
            font-weight:700;
            text-decoration:none;
        }
        .login-links a:hover{text-decoration:underline}
    </style>
</head>
<body>

<div class="login-page">
    <div class="login-box">
        <h2>🐾 PawPal Login</h2>

        <form method="POST" action="login_process.php">
            <input type="email" name="email" placeholder="Email" required value="<?php echo htmlspecialchars((string)$loginEmail); ?>">
            <input type="password" name="password" placeholder="Password" required>
            <button type="submit">Login</button>
        </form>

        <div class="login-links">
            <p>
                New user? <a href="register.php">Register here</a>
            </p>
            <p>
                <a href="forgot_password.php">Forgot Password?</a>
            </p>
        </div>
    </div>
</div>

<?php if ($loginError !== ''): ?>
<script>
alert(<?php echo json_encode($loginError); ?>);
</script>
<?php endif; ?>

</body>
</html>
