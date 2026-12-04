<?php
session_start();
include 'header.php';
include '../config/db.php';

// Protect page
if (!isset($_SESSION['user'])) {
    header("Location: ../auth/login.php");
    exit;
}

// Check if pet ID is provided
if (!isset($_GET['id'])) {
    echo "<p style='padding:20px'>Pet not found ❌</p>";
    include 'footer.php';
    exit;
}

$pet_id = (int) $_GET['id'];
$user_id = $_SESSION['user']['id'];

// Fetch pet to delete image
$query = "SELECT image FROM pets WHERE id = $pet_id AND user_id = $user_id";
$result = mysqli_query($conn, $query);

if (mysqli_num_rows($result) == 0) {
    echo "<p style='padding:20px'>Pet not found ❌</p>";
    include 'footer.php';
    exit;
}

$pet = mysqli_fetch_assoc($result);

// Delete image file if exists
if (!empty($pet['image']) && file_exists("../assets/images/".$pet['image'])) {
    unlink("../assets/images/".$pet['image']);
}

// Delete pet from database
$delete_query = "DELETE FROM pets WHERE id = $pet_id AND user_id = $user_id";
mysqli_query($conn, $delete_query);

// Redirect to pets page with success message
header("Location: pets.php?deleted=1");
exit;
?>