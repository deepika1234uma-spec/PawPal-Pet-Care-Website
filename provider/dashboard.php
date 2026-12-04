<?php
include __DIR__ . "/header.php";
include "../config/dp.php";

function scalarInt(mysqli $conn, string $sql): int {
    $res = $conn->query($sql);
    if (!$res) return 0;
    $row = $res->fetch_row();
    return (int)($row[0] ?? 0);
}

$todayAppointments = scalarInt($conn, "SELECT COUNT(*) FROM appointments WHERE DATE(appointment_date) = CURDATE()");
$todayGrooming = scalarInt($conn, "SELECT COUNT(*) FROM bookings WHERE DATE(booking_date) = CURDATE() AND status != 'Cancelled'");
$todayPetCare = scalarInt($conn, "SELECT COUNT(*) FROM pet_services_bookings WHERE DATE(booking_date) = CURDATE()");
?>

<div class="wrap">
    <div class="top">
        <h2>Provider Dashboard</h2>
        <div class="links">
            <a href="health.php">Health Appointments</a>
            <a href="grooming.php">Grooming Bookings</a>
            <a href="petcare.php">Pet Care Bookings</a>
            <a href="availability.php">Availability</a>
        </div>
    </div>

    <div class="grid">
        <div class="card"><div class="k">Today's Health Appointments</div><div class="v"><?php echo $todayAppointments; ?></div></div>
        <div class="card"><div class="k">Today's Grooming Bookings</div><div class="v"><?php echo $todayGrooming; ?></div></div>
        <div class="card"><div class="k">Today's Pet Care (Away)</div><div class="v"><?php echo $todayPetCare; ?></div></div>
    </div>

    <p class="note">Login used for provider: <strong><?php echo htmlspecialchars((string)($_SESSION['user']['email'] ?? '')); ?></strong></p>
</div>

<style>
.wrap{max-width:1200px;margin:20px auto;padding:0 14px}
.top{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
.links{display:flex;gap:8px;flex-wrap:wrap}
.links a{background:#2563eb;color:#fff;text-decoration:none;padding:8px 10px;border-radius:8px;font-size:13px;font-weight:800}
.grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin:14px 0 18px}
.card{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:12px}
.k{font-size:13px;color:#475569}
.v{font-size:28px;font-weight:900;margin-top:3px}
.note{color:#475569;font-weight:700}
@media (max-width:980px){.grid{grid-template-columns:1fr}}
</style>

<?php include __DIR__ . "/footer.php"; ?>
