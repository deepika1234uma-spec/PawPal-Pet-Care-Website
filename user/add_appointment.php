<?php
session_start();
if (!isset($_SESSION['user'])) {
    header('Location: login.php');
    exit;
}

include 'header.php';
include '../config/dp.php';
require_once __DIR__ . '/../config/provider_availability.php';

$user_id = (int)$_SESSION['user']['id'];
$pet_query = mysqli_query($conn, "SELECT * FROM pets WHERE user_id = $user_id");

$services = ['Health Checkup', 'Emergency Video Call', 'Health Concern Consultation'];

$userNameCol = "username";
$nameCheck = $conn->query("SHOW COLUMNS FROM users LIKE 'name'");
if ($nameCheck && $nameCheck->num_rows > 0) {
    $userNameCol = "name";
}

$appointments_query = mysqli_query($conn, "
    SELECT a.appointment_date, a.appointment_time, a.service, a.user_id,
           p.name AS pet_name, u.{$userNameCol} AS booked_by
    FROM appointments a
    LEFT JOIN pets p ON a.pet_id = p.id
    LEFT JOIN users u ON a.user_id = u.id
");
$booked_events = [];
while ($row = mysqli_fetch_assoc($appointments_query)) {
    $bookedBy = trim((string)($row['booked_by'] ?? ''));
    if ($bookedBy === '') {
        $bookedBy = 'User #' . (int)($row['user_id'] ?? 0);
    }
    $petName = trim((string)($row['pet_name'] ?? 'Pet'));
    $booked_events[] = [
        'title' => 'Booked: ' . $petName . ' by ' . $bookedBy,
        'start' => $row['appointment_date'],
        'color' => '#e74c3c'
    ];
}

$busyRows = getProviderBusyDates($conn, "health");
$busyDates = [];
foreach ($busyRows as $b) {
    if (!empty($b["day_date"])) $busyDates[] = (string)$b["day_date"];
}

$errorMsg = "";
if (isset($_POST['add_appointment'])) {
    $pet_id = (int)($_POST['pet_id'] ?? 0);
    $service = trim($_POST['service'] ?? '');
    $appointment_date = trim($_POST['appointment_date'] ?? '');
    $appointment_time = trim($_POST['appointment_time'] ?? '');
    $notes = trim($_POST['notes'] ?? '');

    if ($pet_id > 0 && $service !== '' && $appointment_date !== '' && $appointment_time !== '') {
        if (isProviderBusyOnDate($conn, "health", $appointment_date)) {
            $errorMsg = "This date is marked busy. Please select another date.";
        } else {
        $stmt = $conn->prepare('INSERT INTO appointments (user_id, pet_id, service, appointment_date, appointment_time, notes) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->bind_param('iissss', $user_id, $pet_id, $service, $appointment_date, $appointment_time, $notes);
        $stmt->execute();

        if ($service === 'Emergency Video Call') {
            header('Location: doctor.php?emergency=1');
            exit;
        }

        header('Location: appointment.php');
        exit;
        }
    }
}
?>

<div class="dashboard-container" style="display:flex; gap:30px; flex-wrap:wrap;">
    <div class="appointment-form-container" style="flex:1; min-width:300px; max-width:500px;">
        <h2>Add Appointment</h2>
        <?php if ($errorMsg !== ""): ?>
            <p style="background:#fee2e2;color:#991b1b;padding:8px 10px;border-radius:8px;margin:10px 0;font-weight:700;"><?php echo htmlspecialchars($errorMsg); ?></p>
        <?php endif; ?>
        <form method="POST" class="add-appointment-form">
            <div class="form-group">
                <label>Select Pet:</label>
                <select name="pet_id" required>
                    <option value="">-- Choose Pet --</option>
                    <?php while ($pet = mysqli_fetch_assoc($pet_query)): ?>
                        <option value="<?= (int)$pet['id'] ?>"><?= htmlspecialchars($pet['name']) ?></option>
                    <?php endwhile; ?>
                </select>
            </div>

            <div class="form-group">
                <label>Service:</label>
                <select name="service" required>
                    <option value="">-- Choose Service --</option>
                    <?php foreach ($services as $s): ?>
                        <option value="<?= htmlspecialchars($s) ?>"><?= htmlspecialchars($s) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label>Date:</label>
                <input type="date" name="appointment_date" id="appointment_date" required>
            </div>

            <div class="form-group">
                <label>Time:</label>
                <input type="time" name="appointment_time" required>
            </div>

            <div class="form-group">
                <label>Notes:</label>
                <textarea name="notes" placeholder="Optional notes..."></textarea>
            </div>

            <button type="submit" name="add_appointment">Add Appointment</button>
            <a href="doctor.php?emergency=1" class="emergency-link">Need emergency call now?</a>
        </form>
    </div>

    <div class="calendar-container" style="flex:1; min-width:300px;">
        <h3>Availability Calendar</h3>
        <div id="calendar"></div>
    </div>
</div>

<link href='https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.css' rel='stylesheet' />
<script src='https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.js'></script>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var calendarEl = document.getElementById('calendar');

    var events = <?php echo json_encode($booked_events, JSON_UNESCAPED_UNICODE); ?>;
    var busyDates = <?php echo json_encode($busyDates, JSON_UNESCAPED_UNICODE); ?>;
    busyDates.forEach(d => {
        events.push({ title: 'Busy', start: d, color: '#64748b' });
    });

    const today = new Date();
    for (let i = 0; i < 10; i++) {
        const d = new Date(today.getFullYear(), today.getMonth(), today.getDate() + i);
        const dateStr = d.toISOString().split('T')[0];
        if (!events.find(e => e.start === dateStr) && !busyDates.includes(dateStr)) {
            events.push({ title: 'Available', start: dateStr, color: '#82e0aa' });
        }
    }

    var calendar = new FullCalendar.Calendar(calendarEl, {
        initialView: 'dayGridMonth',
        height: 500,
        events: events
    });

    calendar.render();
});
</script>

<style>
.add-appointment-form select,
.add-appointment-form input,
.add-appointment-form textarea {
    width: 90%;
    padding: 6px;
    margin-bottom: 10px;
    border-radius: 5px;
    border: 1px solid #ccc;
}

.add-appointment-form button {
    padding: 8px 16px;
    background-color: #2ecc71;
    color: white;
    border: none;
    border-radius: 5px;
    cursor: pointer;
}

.add-appointment-form button:hover { background-color: #27ae60; }
.form-group { margin-bottom: 12px; }
.form-group label{display:block;font-weight:700;margin-bottom:6px;color:#1f2937}
.calendar-container { border: 1px solid #ccc; padding: 10px; border-radius: 5px; background-color: #f9f9f9; }
.emergency-link{display:block;margin-top:10px;color:#dc2626;font-weight:700;text-decoration:none}
</style>

<?php include 'footer.php'; ?>
