<?php
session_start();
include("../config/dp.php");

// Ensure the user came from verify OTP
if(!isset($_SESSION['reset_user_id'])){
    header("Location: forgot_password.php");
    exit;
}

// Success and error messages
$success = '';
$error = '';

// Handle new password submission
if(isset($_POST['set_password'])){
    $password = trim($_POST['password']);
    
    if(strlen($password) < 6){
        $error = "❌ Password must be at least 6 characters long.";
    } else {
        $hashed_password = password_hash($password, PASSWORD_DEFAULT);
        $user_id = $_SESSION['reset_user_id'];

        // Update password and clear OTP
        $update = mysqli_query($conn,"UPDATE users SET password='$hashed_password', otp=NULL, otp_expiry=NULL WHERE id=$user_id");

        if($update){
            // Clear session and redirect to login
            session_destroy();
            $success = "✅ Password reset successfully! <a href='login.php'>Login here</a>.";
        } else {
            $error = "❌ Something went wrong. Please try again.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Set New Password | PawPal</title>
    <link rel="stylesheet" href="../assets/css/style_v2.css">
</head>
<body>

<!-- NAVBAR -->
<div class="navbar">
    <a class="logo" href="../index.php" aria-label="PawPal home">
        <span class="logo-mark">🐾</span>
        <span class="logo-text">PawPal</span>
    </a>
</div>

<div class="main-container">
    <div class="login-container">
        <form method="POST">
            <h2>Set New Password</h2>
            <input type="password" name="password" placeholder="Enter new password" required>
            <button name="set_password">Set Password</button>

            <?php 
            if($error != '') echo "<p style='color:red; margin-top:5px;'>$error</p>"; 
            if($success != '') echo "<p style='color:green; margin-top:5px;'>$success</p>"; 
            ?>
        </form>
    </div>
</div>

</body>
</html>
