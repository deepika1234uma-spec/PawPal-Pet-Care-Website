<?php
session_start();
if (!isset($_SESSION['user'])) {
    header("Location: ../index.php");
    exit;
}

// Cart removed: wishlist acts as cart
header("Location: wishlist.php");
exit;
