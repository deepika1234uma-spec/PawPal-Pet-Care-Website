<?php include 'header.php'; ?>

<?php 
// Database connection (procedural)
include '../config/dp.php';   

$sql = "SELECT * FROM bookings";
$result = mysqli_query($conn, $sql);

$allBookings = [];
while($row = mysqli_fetch_assoc($result)){
    $allBookings[] = $row;
}

// Fetch user's grooming bookings
$userBookings = [];
if (isset($_SESSION['user']['id'])) {
    $user_id = (int)$_SESSION['user']['id'];
    $user_sql = "SELECT * FROM bookings WHERE user_id = ? AND service_type IN ('groom', 'spa') ORDER BY booking_date DESC";
    $user_stmt = $conn->prepare($user_sql);
    $user_stmt->bind_param("i", $user_id);
    $user_stmt->execute();
    $user_result = $user_stmt->get_result();
    while ($row = $user_result->fetch_assoc()) {
        $userBookings[] = $row;
    }
}
?>


<div class="feature-container">

    <h2 class="feature-title"> Grooming Services</h2>
    <p class="feature-subtitle">Premium care to keep your pets happy & stylish</p>

    <div class="feature-grid">

        <!-- FULL GROOMING -->
        <div class="feature-card">
            <img src="../assets/images/grooming.jpg">
            <div class="feature-card-content">
                <h3>Full Grooming</h3>
                <p>Complete bath, haircut, nail trimming & ear cleaning.</p>
                <button class="feature-btn big-btn" onclick="openBooking('groom')">
                    Book Grooming Slot
                </button>
            </div>
        </div>

        <!-- PET SPA -->
        <div class="feature-card">
            <img src="../assets/images/spa.webp">
            <div class="feature-card-content">
                <h3>Luxury Pet Spa</h3>
                <p>Relaxing spa treatments for stress-free pets.</p>
                <button class="feature-btn big-btn" onclick="openBooking('spa')">
                    Book Spa Slot
                </button>
            </div>
        </div>

        <!-- CALENDAR CARD -->
        <div class="feature-card">
            <div class="feature-card-content">
                <h3>Booking Calendar</h3>

                <div class="calendar-header">
                    <button onclick="changeMonth(-1)">&lt;</button>
                    <span id="monthYear"></span>
                    <button onclick="changeMonth(1)">&gt;</button>
                </div>

                <div class="calendar-grid" id="calendar"></div>
            </div>
        </div>

        <!-- MY BOOKINGS CARD -->
        <div class="feature-card">
            <div class="feature-card-content">
                <h3>My Grooming Bookings</h3>
                <?php if (empty($userBookings)): ?>
                    <p>No bookings yet. <button class="feature-btn" onclick="openBooking('groom')">Book Now</button></p>
                <?php else: ?>
                    <div class="bookings-list">
                        <?php foreach ($userBookings as $booking): ?>
                            <?php 
                            $service_name = $booking['service_type'] === 'groom' ? 'Grooming' : 'Spa';
                            $date = date('M d, Y', strtotime($booking['booking_date']));
                            ?>
                            <div class="booking-item">
                                <div class="booking-info">
                                    <strong><?php echo htmlspecialchars($service_name); ?></strong><br>
                                    <span>Date: <?php echo $date; ?></span><br>
                                    <span>Status: <span class="status <?php echo strtolower($booking['status']); ?>"><?php echo ucfirst($booking['status']); ?></span></span>
                                </div>
                                <div class="booking-actions">
                                    <?php if ($booking['status'] === 'Scheduled'): ?>
                                        <button class="action-btn cancel-btn" onclick="cancelBooking(<?php echo $booking['id']; ?>)">Cancel</button>
                                        <button class="action-btn delay-btn" onclick="delayBooking(<?php echo $booking['id']; ?>)">Delay</button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

    </div>

</div>


<!-- BOOKING MODAL -->
<div id="bookingModal" class="modal">
    <div class="modal-content">
        <span class="close" onclick="closeModal()">&times;</span>
        <h3 id="serviceTitle"></h3>

        <form onsubmit="submitBooking(event)">
            <label>Your Name</label>
            <input type="text" required>

        <label>Select Date</label>
        <input type="date" min="<?php echo date('Y-m-d'); ?>" required>


            <button type="submit" class="feature-btn big-btn">
                Confirm Booking
            </button>
        </form>
    </div>
</div>

<script>
// Convert database rows to calendar structure
let rawBookings = <?php echo json_encode($allBookings); ?>;
let bookings = {};

// Prepare booking data
rawBookings.forEach(row => {
    let dateObj = new Date(row.booking_date);
    let key = `${dateObj.getFullYear()}-${dateObj.getMonth()}-${dateObj.getDate()}`;

    if(!bookings[key]){
        bookings[key] = { groom:false, spa:false };
    }

    bookings[key][row.service_type] = true;
});

let currentDate = new Date();
let selectedService = "";

/* OPEN MODAL */
function openBooking(service){
    selectedService = service;
    document.getElementById("serviceTitle").innerText =
        service === "groom" ? "Grooming Booking" : "Spa Booking";
    document.getElementById("bookingModal").style.display = "flex";
}

/* CLOSE MODAL */
function closeModal(){
    document.getElementById("bookingModal").style.display = "none";
}

/* RENDER CALENDAR */
function renderCalendar(){
    const calendar = document.getElementById("calendar");
    const monthYear = document.getElementById("monthYear");
    calendar.innerHTML = "";

    let year = currentDate.getFullYear();
    let month = currentDate.getMonth();

    monthYear.innerText =
        currentDate.toLocaleString("default",{month:"long"}) + " " + year;

    let firstDay = new Date(year, month, 1).getDay();
    let daysInMonth = new Date(year, month+1, 0).getDate();

    for(let i=0;i<firstDay;i++){
        calendar.innerHTML += "<div></div>";
    }

    for(let day=1;day<=daysInMonth;day++){
        let dateKey = `${year}-${month}-${day}`;
        let div = document.createElement("div");
        div.classList.add("day");
        div.innerHTML = `<strong>${day}</strong>`;

        if(bookings[dateKey]){
            let services = bookings[dateKey];

            if(services.groom && services.spa){
                div.classList.add("full");
            }
            else if(services.groom){
                div.classList.add("groom");
            }
            else if(services.spa){
                div.classList.add("spa");
            }

            div.innerHTML += `<br>${services.groom ? "Groom " : ""}${services.spa ? "Spa" : ""}`;
        }

        calendar.appendChild(div);
    }
}

/* CHANGE MONTH */
function changeMonth(direction){
    currentDate.setMonth(currentDate.getMonth() + direction);
    renderCalendar();
}

/* BOOKING LOGIC */
function submitBooking(e){
    e.preventDefault();

    let name = e.target.querySelector("input[type='text']").value;
    let date = e.target.querySelector("input[type='date']").value;

    fetch("booking.php", {
        method: "POST",
        headers: { "Content-Type": "application/x-www-form-urlencoded" },
        body: `name=${name}&service=${selectedService}&date=${date}`
    })
    .then(res => res.text())
    .then(data => {
        data = data.trim();
        if(data === "past"){
            alert("Cannot book appointments for past dates.");
        }
        if(data === "taken"){
            alert("Slot already taken by another customer. Please choose another date.");
        }

        else if(data === "already"){
            alert("You already have this service booked on this date.");
        }
        else if(data === "success"){
            alert("Successfully booked!");
            location.reload();
        }
        else if(data === "busy"){
            alert("Provider is busy on this date. Please choose another date.");
        }
        else{
            alert("Error: " + data);
        }
    });

}

/* CANCEL BOOKING */
function cancelBooking(bookingId) {
    if (!confirm('Are you sure you want to cancel this booking?')) return;
    
    fetch('grooming_booking_handler.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: `action=cancel&booking_id=${bookingId}`
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            alert(data.message);
            location.reload();
        } else {
            alert(data.message);
        }
    });
}

/* DELAY BOOKING */
function delayBooking(bookingId) {
    let newDate = prompt('Enter new date (YYYY-MM-DD):');
    if (!newDate) return;
    
    fetch('grooming_booking_handler.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: `action=delay&booking_id=${bookingId}&new_date=${newDate}`
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            alert(data.message);
            location.reload();
        } else {
            alert(data.message);
        }
    });
}

// Initial render
renderCalendar();

</script>

<style>
/* SAME DESIGN AS BEFORE */
.feature-container{
    background:linear-gradient(135deg,#fff6ec,#ffe3d2);
    padding:60px 40px;
    min-height:100vh;
}

.feature-title{
    text-align:center;
    font-size:32px;
    margin-bottom:10px;
}

.feature-subtitle{
    text-align:center;
    margin-bottom:40px;
    font-size:18px;
    color:#555;
}

.feature-grid{
    display:flex;
    justify-content:center;
    gap:50px;
    flex-wrap:wrap;
}

.feature-card{
    background:white;
    border-radius:20px;
    overflow:hidden;
    width:350px;
    box-shadow:0 12px 25px rgba(0,0,0,0.15);
    transition:0.3s;
}

.feature-card:hover{
    transform:translateY(-10px);
}

.feature-card img{
    width:100%;
    height:220px;
    object-fit:cover;
}

.feature-card-content{
    padding:25px;
    text-align:center;
}

.big-btn{
    width:100%;
    padding:15px;
    font-size:16px;
    margin-top:15px;
}

.feature-btn{
    background:linear-gradient(135deg,#ff8a00,#ff5f6d);
    color:white;
    border:none;
    border-radius:12px;
    cursor:pointer;
    font-weight:bold;
    transition:0.3s;
}

.feature-btn:hover{
    transform:scale(1.05);
}

/* CALENDAR COLORS */
.calendar-header{
    display:flex;
    justify-content:space-between;
    margin-bottom:15px;
}

.calendar-grid{
    display:grid;
    grid-template-columns:repeat(7,1fr);
    gap:8px;
}

.day{
    padding:8px;
    background:#f4f4f4;
    border-radius:8px;
    font-size:12px;
    min-height:50px;
}

.groom{
    background:#9b59b6;
    color:white;
}

.spa{
    background:#27ae60;
    color:white;
}

.full{
    background:#e74c3c;
    color:white;
}

/* MODAL */
.modal{
    display:none;
    position:fixed;
    inset:0;
    background:rgba(0,0,0,0.6);
    justify-content:center;
    align-items:center;
}

.modal-content{
    background:white;
    padding:30px;
    border-radius:20px;
    width:400px;
    position:relative;
}

.close{
    position:absolute;
    top:15px;
    right:20px;
    font-size:22px;
    cursor:pointer;
}

.modal input{
    width:100%;
    padding:10px;
    margin-top:5px;
    margin-bottom:15px;
    border-radius:10px;
    border:1px solid #ccc;
}

/* MY BOOKINGS STYLES */
.bookings-list {
    max-height: 300px;
    overflow-y: auto;
}

.booking-item {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 12px;
    margin-bottom: 10px;
    background: #f8f9fa;
    border-radius: 8px;
    border-left: 4px solid #9b59b6;
}

.booking-info {
    flex: 1;
}

.status {
    padding: 2px 8px;
    border-radius: 12px;
    font-size: 12px;
    font-weight: bold;
}

.status.scheduled { background: #27ae60; color: white; }
.status.cancelled { background: #e74c3c; color: white; }

.action-btn {
    padding: 6px 12px;
    border: none;
    border-radius: 6px;
    cursor: pointer;
    font-size: 12px;
    margin-left: 5px;
}

.cancel-btn {
    background: #e74c3c;
    color: white;
}

.delay-btn {
    background: #f39c12;
    color: white;
}

.action-btn:hover {
    opacity: 0.8;
}

</style>

<?php include 'footer.php'; ?>

