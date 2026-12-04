<?php
require_once __DIR__ . "/_guard.php";
$displayName = (string)($_SESSION['user']['name'] ?? 'Provider');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>PawPal Provider</title>
    <link rel="stylesheet" href="../assets/css/style_v2.css">
    <style>
        body{background:#eef2ff}
        .navbar{background:linear-gradient(135deg,#4f46e5,#7c3aed)}
.provider-nav{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-left:auto}
        .provider-nav a{color:#fff;text-decoration:none;font-weight:800;opacity:.95}
        .provider-nav a:hover{opacity:1;text-decoration:underline}
    </style>
</head>
<body>

<div class="navbar">
    <a class="logo" href="dashboard.php" aria-label="Provider dashboard">
        <span class="logo-mark">🐾</span>
        <span class="logo-text">PawPal Provider</span>
    </a>
    <div class="provider-nav">
        <span style="color:#fff;font-weight:800;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?php echo htmlspecialchars($displayName); ?></span>
        <a href="dashboard.php">Dashboard</a>
        <a href="availability.php">Availability</a>
        <a href="../auth/logout.php">Logout</a>
    </div>
</div>

<div class="main-container">

