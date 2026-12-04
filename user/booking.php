<?php
include "../config/dp.php";
require_once __DIR__ . "/../config/provider_availability.php";

session_start();
if (!isset($_SESSION['user'])) {
    echo "login_required";
    exit;
}
if($_SERVER["REQUEST_METHOD"] == "POST"){

    $user_id = (int)$_SESSION['user']['id'];
    $service = trim($_POST["service"] ?? '');
    $date = trim($_POST["date"] ?? '');

    if ($service === '' || $date === '') {
        echo "invalid";
        exit;
    }

    // Prevent past dates
    $today = date('Y-m-d');
    if ($date < $today) {
        echo "past";
        exit;
    }

    if (isProviderBusyOnDate($conn, "grooming", $date)) {
        echo "busy";
        exit;
    }


    // Global slot check - no double booking same service/date
    $global_check = $conn->prepare("SELECT COUNT(*) FROM bookings WHERE service_type = ? AND booking_date = ? AND status != 'Cancelled'");
    $global_check->bind_param("ss", $service, $date);
    $global_check->execute();
    $global_count = $global_check->get_result()->fetch_row()[0];
    if ($global_count > 0) {
        echo "taken";
        exit;
    }

    // Check own duplicate
    $check = $conn->prepare("SELECT id FROM bookings WHERE user_id = ? AND service_type = ? AND booking_date = ?");

    $check->bind_param("iss", $user_id, $service, $date);
    $check->execute();
    $check_res = $check->get_result();
    if ($check_res->num_rows > 0) {
        echo "already";
        exit;
    }

    // Insert
    $stmt = $conn->prepare("INSERT INTO bookings (user_id, customer_name, service_type, booking_date, status) VALUES (?, ?, ?, ?, 'Scheduled')");
    $name = trim($_POST["name"] ?? $_SESSION['user']['username']);
    $stmt->bind_param("isss", $user_id, $name, $service, $date);
    if ($stmt->execute()) {
        echo "success";
    } else {
        echo "error";
    }
}
?>

