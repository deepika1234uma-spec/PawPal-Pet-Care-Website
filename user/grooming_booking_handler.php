<?php
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['user'])) {
    echo json_encode(['success' => false, 'message' => 'login_required']);
    exit;
}

include "../config/dp.php";
$user_id = (int)$_SESSION['user']['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid method']);
    exit;
}

$action = trim($_POST['action'] ?? '');
$booking_id = (int)($_POST['booking_id'] ?? 0);

if ($booking_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid booking ID']);
    exit;
}

if ($action === 'cancel') {
    $stmt = $conn->prepare("UPDATE bookings SET status = 'Cancelled' WHERE id = ? AND user_id = ?");
    $stmt->bind_param('ii', $booking_id, $user_id);
    $success = $stmt->execute() && $stmt->affected_rows > 0;
    echo json_encode(['success' => $success, 'message' => $success ? 'Booking cancelled' : 'Booking not found or already cancelled']);
} elseif ($action === 'delay') {
    $new_date = trim($_POST['new_date'] ?? '');
    if (empty($new_date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $new_date)) {
        echo json_encode(['success' => false, 'message' => 'Invalid date format']);
        exit;
    }
    $stmt = $conn->prepare("UPDATE bookings SET booking_date = ?, status = 'Scheduled' WHERE id = ? AND user_id = ?");
    $stmt->bind_param('sii', $new_date, $booking_id, $user_id);
    $success = $stmt->execute() && $stmt->affected_rows > 0;
    echo json_encode(['success' => $success, 'message' => $success ? 'Booking delayed' : 'Booking not found']);
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid action']);
}
?>

