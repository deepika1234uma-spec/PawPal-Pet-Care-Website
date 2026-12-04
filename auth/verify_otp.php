<?php
session_start();
date_default_timezone_set('Asia/Kolkata');
include("../config/dp.php");

// Error message variable
$error ='';
// Ensure the user came from forgot password
if(!isset($_SESSION['reset_user_id'])){
    header("Location: forgot_password.php");
    exit;
}

// Handle OTP submission
if(isset($_POST['verify'])){
    $otp = trim($_POST['otp']);
    $user_id = $_SESSION['reset_user_id'];

    // Check OTP and expiry
    $query = mysqli_query($conn,"SELECT * FROM users WHERE id=$user_id AND otp='$otp' AND otp_expiry >= NOW()");

    if(mysqli_num_rows($query) > 0){
        // OTP is correct → redirect to set new password page
        header("Location: set_new_password.php");
        exit;
    } else {
        $error = "❌ Invalid or expired OTP";
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Verify OTP | PawPal</title>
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
            <h2>Enter OTP</h2>
            <input type="text" name="otp" placeholder="Enter OTP" required>
            <button name="verify">Verify OTP</button>
            <?php if($error != '') echo "<p style='color:red; margin-top:5px;'>$error</p>"; ?>
        </form>
    </div>
</div>

</body>
</html>
