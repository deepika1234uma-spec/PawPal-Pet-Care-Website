<?php
include "../config/dp.php";
require_once __DIR__ . "/../config/provider_availability.php";

if ($_SERVER['REQUEST_METHOD'] == "POST") {

$name = trim($_POST['name'] ?? '');
$service = trim($_POST['service'] ?? '');
$date = trim($_POST['date'] ?? '');
$time = trim($_POST['time'] ?? '');
$serviceMap = [
    'pet sitter' => 'home_sitting',
    'home_sitting' => 'home_sitting',
    'pet boarding' => 'boarding',
    'boarding' => 'boarding',
];

if ($name === '' || $service === '' || $date === '' || $time === '') {
    echo "Please fill all fields";
    exit();
}

$dbService = $serviceMap[$service] ?? '';
if ($dbService === '') {
    echo "Invalid service";
    exit();
}

$bookingDate = DateTime::createFromFormat('Y-m-d', $date);
$today = new DateTime('today');
if (!$bookingDate || $bookingDate < $today) {
    echo "Please choose today or a future date";
    exit();
}

$check = $conn->prepare("SELECT id FROM pet_services_bookings WHERE booking_date = ? AND booking_time = ? LIMIT 1");
$check->bind_param("ss", $date, $time);
$check->execute();
$result = $check->get_result();

if (isProviderBusyOnDate($conn, "petcare", $date)) {
    echo "busy";
    exit();
}

if ($result->num_rows > 0) {
    echo "already";
    exit();
}

$stmt = $conn->prepare("INSERT INTO pet_services_bookings (customer_name, service_type, booking_date, booking_time) VALUES (?, ?, ?, ?)");
$stmt->bind_param("ssss", $name, $dbService, $date, $time);
if (!$stmt->execute()) {
    echo "Booking could not be saved";
    exit();
}

echo "success";
}
?>
