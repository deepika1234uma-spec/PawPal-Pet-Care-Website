<?php
session_start();
if (!isset($_SESSION['user'])) {
    header('Location: login.php');
    exit;
}

include 'header.php';
include '../config/dp.php';

$user_id = (int)$_SESSION['user']['id'];

// Handle actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        $appt_id = (int)($_POST['appt_id'] ?? 0);
        if ($appt_id > 0 && $user_id > 0) {
            switch ($_POST['action']) {
                case 'cancel':
                    $stmt = $conn->prepare("UPDATE appointments SET status = 'Cancelled' WHERE id = ? AND user_id = ?");
                    $stmt->bind_param("ii", $appt_id, $user_id);
                    $stmt->execute();
                    break;
                case 'reschedule':
                    $new_date = trim($_POST['new_date'] ?? '');
                    $new_time = trim($_POST['new_time'] ?? '');
                    if ($new_date !== '' && $new_time !== '') {
                        $stmt = $conn->prepare("UPDATE appointments SET appointment_date = ?, appointment_time = ?, status = 'Rescheduled' WHERE id = ? AND user_id = ?");
                        $stmt->bind_param("ssii", $new_date, $new_time, $appt_id, $user_id);
                        $stmt->execute();
                    }
                    break;
            }
            header('Location: ' . $_SERVER['REQUEST_URI']);
            exit;
        }
    }
}

// Fetch user's appointments (filter by user_id)
$stmt = $conn->prepare("
    SELECT a.*, p.name AS pet_name
    FROM appointments a
    JOIN pets p ON a.pet_id = p.id
    WHERE a.user_id = ?
    ORDER BY a.appointment_date DESC, a.appointment_time DESC
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();

$events = [];
$appointments = [];
while ($row = $result->fetch_assoc()) {
    $row['status'] = $row['status'] ?? 'Scheduled'; // Fallback
    $events[] = [
        'id' => (int)$row['id'],
        'title' => htmlspecialchars($row['service'] . ' - ' . $row['pet_name']),
        'start' => $row['appointment_date'] . 'T' . $row['appointment_time'],
        'color' => $row['status'] === 'Cancelled' ? '#dc2626' : ($row['service'] === 'Emergency Video Call' ? '#dc2626' : '#e74c3c'),
        'status' => $row['status'],
    ];
    $appointments[] = $row;
}
?>



<div class="dashboard-container">
    <h2>My Appointments</h2>
    <div style="display:flex; gap:10px; flex-wrap:wrap; justify-content:center;">
        <a href="add_appointment.php" class="add-pet-btn">Add Appointment</a>
        <a href="doctor.php?emergency=1" class="emergency-call-btn">Emergency Video Call</a>
    </div>

    <div id="calendar" style="margin-top:30px;"></div>
    
    <div style="margin-top: 30px;">
        <h3>My Appointment List</h3>
        <?php if (empty($appointments)): ?>
            <p>No appointments found.</p>
        <?php else: ?>
            <table style="width:100%; border-collapse: collapse; margin-top:10px;">
                <thead>
                    <tr style="background: #f1f5f9;">
                        <th style="padding:10px; border:1px solid #ddd;">ID</th>
                        <th style="padding:10px; border:1px solid #ddd;">Pet</th>
                        <th style="padding:10px; border:1px solid #ddd;">Service</th>
                        <th style="padding:10px; border:1px solid #ddd;">Date & Time</th>
                        <th style="padding:10px; border:1px solid #ddd;">Status</th>
                        <th style="padding:10px; border:1px solid #ddd;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($appointments as $appt): ?>
                        <?php if (in_array($appt['status'], ['Scheduled', 'Rescheduled'])): ?>
                        <tr>
                            <td style="padding:10px; border:1px solid #ddd;"><?php echo (int)$appt['id']; ?></td>
                            <td style="padding:10px; border:1px solid #ddd;"><?php echo htmlspecialchars($appt['pet_name']); ?></td>
                            <td style="padding:10px; border:1px solid #ddd;"><?php echo htmlspecialchars($appt['service']); ?></td>
                            <td style="padding:10px; border:1px solid #ddd;"><?php echo htmlspecialchars($appt['appointment_date'] . ' ' . $appt['appointment_time']); ?></td>
                            <td style="padding:10px; border:1px solid #ddd;"><?php echo htmlspecialchars($appt['status']); ?></td>
                            <td style="padding:10px; border:1px solid #ddd;">
                                <form method="POST" style="display:inline;" onsubmit="return confirm('Cancel this appointment?');">
                                    <input type="hidden" name="action" value="cancel">
                                    <input type="hidden" name="appt_id" value="<?php echo (int)$appt['id']; ?>">
                                    <button type="submit" style="background:#dc2626; color:white; border:none; padding:5px 10px; border-radius:4px; cursor:pointer;">Cancel</button>
                                </form>
                                <button onclick='showReschedule(<?php echo (int)$appt['id']; ?>, <?php echo json_encode($appt["appointment_date"]); ?>, <?php echo json_encode($appt["appointment_time"]); ?>)' style="background:#3498db; color:white; border:none; padding:5px 10px; border-radius:4px; cursor:pointer; margin-left:5px;">Delay</button>
                            </td>
                        </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <!-- Reschedule Modal -->
    <div id="rescheduleModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:1000;">
        <div style="background:white; margin:10% auto; padding:20px; width:90%; max-width:400px; border-radius:10px;">
            <h3>Reschedule Appointment</h3>
            <form method="POST">
                <input type="hidden" name="action" value="reschedule">
                <input type="hidden" name="appt_id" id="resched_id" value="">
                <label>Date: <input type="date" name="new_date" id="resched_date" required style="width:100%; padding:8px; margin:5px 0;"></label>
                <label>Time: <input type="time" name="new_time" id="resched_time" required style="width:100%; padding:8px; margin:5px 0;"></label>
                <div style="margin-top:15px;">
                    <button type="submit" style="background:#27ae60; color:white; border:none; padding:10px 20px; border-radius:5px; cursor:pointer;">Save Changes</button>
                    <button type="button" onclick="closeReschedule()" style="background:#95a5a6; color:white; border:none; padding:10px 20px; border-radius:5px; cursor:pointer; margin-left:10px;">Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>


<link href='https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/main.min.css' rel='stylesheet' />
<script src='https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/main.min.js'></script>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var calendarEl = document.getElementById('calendar');

    var calendar = new FullCalendar.Calendar(calendarEl, {
        initialView: 'dayGridMonth',
        selectable: true,
        editable: false,
        height: 'auto',
        events: <?php echo json_encode($events); ?>,

        select: function(selectionInfo) {
            let date = selectionInfo.startStr;
            window.location.href = 'add_appointment.php?date=' + date;
        },

        eventDidMount: function(info) {
            info.el.title = info.event.title + '\nBooked on: ' + info.event.start.toLocaleString();
        },

        dayCellClassNames: function(arg) {
            let dateStr = arg.date.toISOString().split('T')[0];
            let eventsOnDay = calendar.getEvents().filter(e => e.startStr.startsWith(dateStr));
            if (eventsOnDay.length > 0) return ['booked-day'];
            return ['available-day'];
        }
    });

    calendar.render();
});

function showReschedule(appointmentId, appointmentDate, appointmentTime) {
    var modal = document.getElementById('rescheduleModal');
    var idInput = document.getElementById('resched_id');
    var dateInput = document.getElementById('resched_date');
    var timeInput = document.getElementById('resched_time');

    if (!modal || !idInput || !dateInput || !timeInput) return;

    idInput.value = String(appointmentId ?? '');
    dateInput.value = appointmentDate ?? '';
    timeInput.value = appointmentTime ?? '';
    modal.style.display = 'block';
}

function closeReschedule() {
    var modal = document.getElementById('rescheduleModal');
    if (!modal) return;
    modal.style.display = 'none';
}

window.addEventListener('click', function(e) {
    var modal = document.getElementById('rescheduleModal');
    if (modal && e.target === modal) closeReschedule();
});

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closeReschedule();
});
</script>

<style>
.emergency-call-btn{
    display:inline-block;
    margin-bottom:20px;
    padding:12px 22px;
    background:#dc2626;
    color:#fff;
    border-radius:8px;
    text-decoration:none;
    font-weight:700;
}
.emergency-call-btn:hover{background:#b91c1c;}
.booked-day { background-color: #f1948a !important; border-radius: 4px; }
.available-day { background-color: #82e0aa !important; border-radius: 4px; }
</style>

<?php include 'footer.php'; ?>
