<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

const PROVIDER_EMAIL = 'deepika567890email.com@gmail.com';

if (!isset($_SESSION['user'])) {
    header("Location: ../auth/login.php");
    exit;
}

$emailLower = strtolower(trim((string)($_SESSION['user']['email'] ?? '')));
$isProvider = ((int)($_SESSION['user']['is_provider'] ?? 0) === 1) || ($emailLower === strtolower(PROVIDER_EMAIL));

if (!$isProvider) {
    http_response_code(403);
    echo "<h3 style='font-family:Arial;padding:20px'>Access denied. Provider only.</h3>";
    exit;
}

