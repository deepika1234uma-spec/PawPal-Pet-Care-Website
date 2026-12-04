<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$emailLower = strtolower(trim((string)($_SESSION['user']['email'] ?? '')));
$isProvider = ((int)($_SESSION['user']['is_provider'] ?? 0) === 1) || ($emailLower === 'deepika567890email.com@gmail.com');
if ($isProvider) {
    header("Location: ../provider/dashboard.php");
    exit;
}
$displayName = $_SESSION['user']['name'] ?? 'Guest';
$profileImage = $_SESSION['user']['profile_image'] ?? '';
if (!$profileImage) {
    $profileImage = '../assets/images/profiles/default-avatar.svg';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>PawPal</title>
    <link rel="stylesheet" href="../assets/css/style_v2.css?v=3">
</head>
<body>

<!-- NAVBAR -->
<div class="navbar">
    <a class="logo" href="../index.php" aria-label="PawPal home">
        <span class="logo-mark">🐾</span>
        <span class="logo-text">PawPal</span>
    </a>
    <div class="user-area">
        <a href="user_profile.php" class="user-pill" title="My Profile">
            <img src="<?php echo htmlspecialchars($profileImage); ?>" onerror="this.onerror=null;this.src='../assets/images/profiles/default-avatar.svg';" alt="<?php echo htmlspecialchars($displayName); ?>" class="user-avatar" width="32" height="32" style="border-radius:999px;clip-path:circle(50% at 50% 50%);">
        </a>
        <span class="user-name" title="<?php echo htmlspecialchars($displayName); ?>"><?php echo htmlspecialchars($displayName); ?></span>
    </div>
</div>

<!-- MAIN CONTENT WRAPPER (IMPORTANT) -->
<div class="main-container">
