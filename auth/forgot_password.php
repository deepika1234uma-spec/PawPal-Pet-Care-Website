<?php
session_start();
date_default_timezone_set('Asia/Kolkata');
include("../config/dp.php");

require '../phpmailer/PHPMailer-master/src/PHPMailer.php';
require '../phpmailer/PHPMailer-master/src/SMTP.php';
require '../phpmailer/PHPMailer-master/src/Exception.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

$error = '';

if(isset($_POST['reset'])){
    $email = mysqli_real_escape_string($conn, $_POST['email']);

    // Check if user exists
    $query = mysqli_query($conn,"SELECT * FROM users WHERE email='$email'");
    if(mysqli_num_rows($query) == 0){
        $error = "❌ No user found with this email!";
    } else {
        $user = mysqli_fetch_assoc($query);

        // Generate OTP and expiry
        $otp = rand(100000,999999);
        $expiry = date("Y-m-d H:i:s", strtotime("+30 minutes"));

        // Save OTP in database
        mysqli_query($conn,"UPDATE users SET otp='$otp', otp_expiry='$expiry' WHERE id={$user['id']}");
         
        // Save user ID in session
        $_SESSION['reset_user_id'] = $user['id'];

        // Send OTP via email
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = 'smtp.gmail.com';
            $mail->SMTPAuth   = true;
           $mailConfig = require __DIR__ . '/../config/mail_config.php';
          $mail->Username = $mailConfig['username'];
          $mail->Password = $mailConfig['password'];
            $mail->SMTPSecure = 'tls';
            $mail->Port       = 587;

            $mail->setFrom('umakhanna15678email.com@gmail.com', 'PawPal');
            $mail->addAddress($user['email']);

            $mail->isHTML(true);
            $mail->Subject = 'Your OTP for PawPal';
            $mail->Body    = "Hello {$user['name']},<br>Your OTP is <b>$otp</b>. It is valid for 10 minutes.";

            $mail->send();

            $sucess="OTP SENT! CHECK YOUR EMAIL.";
            header("Location: verify_otp.php");
            exit;

        } catch (Exception $e) {
            $error = "❌ Could not send OTP: {$mail->ErrorInfo}";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Forgot Password | PawPal</title>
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
            <h2>Forgot Password</h2>
            <input type="email" name="email" placeholder="Enter your registered email" required>
            <button name="reset">Send OTP</button>
            <?php if($error != '') echo "<p style='color:red; margin-top:5px;'>$error</p>"; ?>
        </form>
    </div>
</div>

</body>
</html>
