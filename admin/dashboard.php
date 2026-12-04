<?php
session_start();
if (!isset($_SESSION["user"])) {
    header("Location: ../auth/login.php");
    exit;
}

include "../config/dp.php";

$user = $_SESSION["user"];
$isAdmin = ((int)($user["is_admin"] ?? 0) === 1) || (strtolower($user["email"] ?? "") === "admin@pawpal.com");
if (!$isAdmin) {
    http_response_code(403);
    echo "<h3 style='font-family:Arial;padding:20px'>Access denied. Admin only.</h3>";
    exit;
}

$userNameCol = "username";
$nameCheck = $conn->query("SHOW COLUMNS FROM users LIKE 'name'");
if ($nameCheck && $nameCheck->num_rows > 0) {
    $userNameCol = "name";
}

function scalarInt(mysqli $conn, string $sql): int {
    $res = $conn->query($sql);
    if (!$res) return 0;
    $row = $res->fetch_row();
    return (int)($row[0] ?? 0);
}

function scalarFloat(mysqli $conn, string $sql): float {
    $res = $conn->query($sql);
    if (!$res) return 0.0;
    $row = $res->fetch_row();
    return (float)($row[0] ?? 0);
}

$totalUsers = scalarInt($conn, "SELECT COUNT(*) FROM users");
$totalPets = scalarInt($conn, "SELECT COUNT(*) FROM pets");
$activeOrders = scalarInt($conn, "SELECT COUNT(*) FROM shop_orders WHERE status NOT IN ('Delivered','Cancelled','Refunded')");
$todayAppointments = scalarInt($conn, "SELECT COUNT(*) FROM appointments WHERE DATE(appointment_date) = CURDATE()");
$todayGrooming = scalarInt($conn, "SELECT COUNT(*) FROM bookings WHERE DATE(booking_date) = CURDATE()");
$todayServices = scalarInt($conn, "SELECT COUNT(*) FROM pet_services_bookings WHERE DATE(booking_date) = CURDATE()");
$lowStock = scalarInt($conn, "SELECT COUNT(*) FROM shop_products WHERE stock > 0 AND stock <= 5");
$outOfStock = scalarInt($conn, "SELECT COUNT(*) FROM shop_products WHERE stock <= 0");

// New order stats
$ordersToday = scalarInt($conn, "SELECT COUNT(*) FROM shop_orders WHERE DATE(created_at) = CURDATE()");
$ordersYesterday = scalarInt($conn, "SELECT COUNT(*) FROM shop_orders WHERE DATE(created_at) = DATE_SUB(CURDATE(), INTERVAL 1 DAY)");
$ordersThisMonth = scalarInt($conn, "SELECT COUNT(*) FROM shop_orders WHERE YEAR(created_at) = YEAR(CURDATE()) AND MONTH(created_at) = MONTH(CURDATE())");
$ordersLastMonth = scalarInt($conn, "SELECT COUNT(*) FROM shop_orders WHERE YEAR(created_at) = YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)) AND MONTH(created_at) = MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))");
$ordersThisYear = scalarInt($conn, "SELECT COUNT(*) FROM shop_orders WHERE YEAR(created_at) = YEAR(CURDATE())");
$totalOrders = scalarInt($conn, "SELECT COUNT(*) FROM shop_orders");

$revenueToday = scalarFloat($conn, "SELECT COALESCE(SUM(total_amount),0) FROM shop_orders WHERE DATE(created_at) = CURDATE()");
$revenueThisMonth = scalarFloat($conn, "SELECT COALESCE(SUM(total_amount),0) FROM shop_orders WHERE YEAR(created_at) = YEAR(CURDATE()) AND MONTH(created_at) = MONTH(CURDATE())");
$revenueThisYear = scalarFloat($conn, "SELECT COALESCE(SUM(total_amount),0) FROM shop_orders WHERE YEAR(created_at) = YEAR(CURDATE())");

$frozenUsers = scalarInt($conn, "SELECT COUNT(*) FROM users WHERE is_frozen = 1");
$loginLockedUsers = scalarInt($conn, "SELECT COUNT(*) FROM users WHERE lock_until IS NOT NULL AND lock_until > NOW()");


$recentOrders = [];
$q1 = $conn->query("
    SELECT o.id, o.status, o.total_amount, o.created_at,
           p.name AS product_name,
           u.{$userNameCol} AS customer_name
    FROM shop_orders o
    INNER JOIN shop_products p ON p.id = o.product_id
    LEFT JOIN users u ON u.id = o.user_id
    ORDER BY o.created_at DESC
    LIMIT 8
");
if ($q1) {
    while ($row = $q1->fetch_assoc()) {
        $recentOrders[] = $row;
    }
}

$recentAppointments = [];
$q2 = $conn->query("
    SELECT a.id, a.service, a.appointment_date, a.appointment_time,
           p.name AS pet_name,
           u.{$userNameCol} AS customer_name
    FROM appointments a
    LEFT JOIN pets p ON p.id = a.pet_id
    LEFT JOIN users u ON u.id = a.user_id
    ORDER BY a.appointment_date DESC, a.appointment_time DESC
    LIMIT 8
");
if ($q2) {
    while ($row = $q2->fetch_assoc()) {
        $recentAppointments[] = $row;
    }
}

$topProducts = [];
$tp = $conn->query("
    SELECT p.name, SUM(o.total_amount) AS revenue, SUM(o.quantity) AS qty
    FROM shop_orders o
    INNER JOIN shop_products p ON p.id = o.product_id
    GROUP BY o.product_id
    ORDER BY revenue DESC
    LIMIT 5
");
if ($tp) {
    while ($row = $tp->fetch_assoc()) $topProducts[] = $row;
}

$sales7d = [];
$sd = $conn->query("
    SELECT DATE(created_at) AS d, SUM(total_amount) AS revenue, COUNT(*) AS orders
    FROM shop_orders
    WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
    GROUP BY DATE(created_at)
    ORDER BY d ASC
");
if ($sd) {
    while ($row = $sd->fetch_assoc()) $sales7d[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Admin Dashboard</title>
    <style>
        body{font-family:Arial,sans-serif;margin:0;background:#f8fafc;color:#0f172a}
        .wrap{max-width:1200px;margin:20px auto;padding:0 14px}
        .top{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
        .top a{background:#0f766e;color:#fff;text-decoration:none;padding:8px 10px;border-radius:8px}
        .grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:14px 0 18px}
        .card{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:12px}
        .k{font-size:13px;color:#475569}
        .v{font-size:25px;font-weight:700;margin-top:3px}
        .two{display:grid;grid-template-columns:1fr 1fr;gap:12px}
        h3{margin:4px 0 10px;font-size:18px}
        table{width:100%;border-collapse:collapse;background:#fff;border-radius:10px;overflow:hidden}
        th,td{padding:9px;border-bottom:1px solid #e2e8f0;font-size:13px;text-align:left}
        th{background:#f1f5f9}
        .links{display:flex;gap:8px;flex-wrap:wrap;margin:8px 0 14px}
        .links a{background:#1d4ed8;color:#fff;text-decoration:none;padding:8px 10px;border-radius:8px;font-size:13px}
        @media (max-width:980px){.grid{grid-template-columns:repeat(2,minmax(0,1fr))}.two{grid-template-columns:1fr}}
    </style>
</head>
<body>
<div class="wrap">
    <div class="top">
        <h2> PawPal Admin Dashboard</h2>
        <a href="../auth/logout.php">Logout</a>
    </div>

    <div class="links">
        <a href="order_management.php">Open Order Management</a>
        <a href="users_management.php">Open User Management</a>
        <a href="product_management.php">Open Product Management</a>
    </div>

    <div class="grid">
        <div class="card"><div class="k">Total Users</div><div class="v"><?php echo $totalUsers; ?></div></div>
        <div class="card"><div class="k">Total Pets</div><div class="v"><?php echo $totalPets; ?></div></div>
        <div class="card"><div class="k">Active Orders</div><div class="v"><?php echo $activeOrders; ?></div></div>
        <div class="card"><div class="k">Today's Appointments</div><div class="v"><?php echo $todayAppointments; ?></div></div>
        <div class="card"><div class="k">Today's Grooming Bookings</div><div class="v"><?php echo $todayGrooming; ?></div></div>
        <div class="card"><div class="k">Today's Service Bookings</div><div class="v"><?php echo $todayServices; ?></div></div>
        <div class="card"><div class="k">Low Stock Items (1-5)</div><div class="v"><?php echo $lowStock; ?></div></div>
        <div class="card"><div class="k">Out of Stock Items</div><div class="v"><?php echo $outOfStock; ?></div></div>
        <div class="card"><div class="k">Orders Today</div><div class="v"><?php echo $ordersToday; ?></div></div>
        <div class="card"><div class="k">Orders Yesterday</div><div class="v"><?php echo $ordersYesterday; ?></div></div>
        <div class="card"><div class="k">Orders This Month</div><div class="v"><?php echo $ordersThisMonth; ?></div></div>
        <div class="card"><div class="k">Orders Last Month</div><div class="v"><?php echo $ordersLastMonth; ?></div></div>
        <div class="card"><div class="k">Orders This Year</div><div class="v"><?php echo $ordersThisYear; ?></div></div>
        <div class="card"><div class="k">Total Orders</div><div class="v"><?php echo $totalOrders; ?></div></div>
        <div class="card"><div class="k">Revenue Today</div><div class="v">Rs. <?php echo number_format($revenueToday, 2); ?></div></div>
        <div class="card"><div class="k">Revenue This Month</div><div class="v">Rs. <?php echo number_format($revenueThisMonth, 2); ?></div></div>
        <div class="card"><div class="k">Revenue This Year</div><div class="v">Rs. <?php echo number_format($revenueThisYear, 2); ?></div></div>
        <div class="card"><div class="k">Frozen Accounts</div><div class="v"><?php echo $frozenUsers; ?></div></div>
        <div class="card"><div class="k">Login Locked Users</div><div class="v"><?php echo $loginLockedUsers; ?></div></div>
    </div>


    <div class="two">
        <div class="card">
            <h3>Top Products (Revenue)</h3>
            <table>
                <thead>
                    <tr><th>Product</th><th>Qty</th><th>Revenue</th></tr>
                </thead>
                <tbody>
                    <?php if (!$topProducts): ?>
                    <tr><td colspan="3">No sales yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($topProducts as $p): ?>
                    <tr>
                        <td><?php echo htmlspecialchars((string)$p["name"]); ?></td>
                        <td><?php echo (int)$p["qty"]; ?></td>
                        <td>Rs. <?php echo number_format((float)$p["revenue"], 2); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="card">
            <h3>Sales (Last 7 Days)</h3>
            <table>
                <thead>
                    <tr><th>Date</th><th>Orders</th><th>Revenue</th></tr>
                </thead>
                <tbody>
                    <?php if (!$sales7d): ?>
                    <tr><td colspan="3">No recent sales.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($sales7d as $d): ?>
                    <tr>
                        <td><?php echo htmlspecialchars((string)$d["d"]); ?></td>
                        <td><?php echo (int)$d["orders"]; ?></td>
                        <td>Rs. <?php echo number_format((float)$d["revenue"], 2); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="card">
            <h3>Recent Orders</h3>
            <table>
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Customer</th>
                        <th>Product</th>
                        <th>Status</th>
                        <th>Amount</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$recentOrders): ?>
                    <tr><td colspan="5">No orders found.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($recentOrders as $o): ?>
                    <tr>
                        <td>#<?php echo (int)$o["id"]; ?><br><?php echo htmlspecialchars((string)$o["created_at"]); ?></td>
                        <td><?php echo htmlspecialchars((string)($o["customer_name"] ?: "User")); ?></td>
                        <td><?php echo htmlspecialchars((string)$o["product_name"]); ?></td>
                        <td><?php echo htmlspecialchars((string)$o["status"]); ?></td>
                        <td>Rs. <?php echo number_format((float)$o["total_amount"], 2); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="card">
            <h3>Recent Appointments</h3>
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Customer</th>
                        <th>Pet</th>
                        <th>Service</th>
                        <th>Schedule</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$recentAppointments): ?>
                    <tr><td colspan="5">No appointments found.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($recentAppointments as $a): ?>
                    <tr>
                        <td>#<?php echo (int)$a["id"]; ?></td>
                        <td><?php echo htmlspecialchars((string)($a["customer_name"] ?: "User")); ?></td>
                        <td><?php echo htmlspecialchars((string)($a["pet_name"] ?: "-")); ?></td>
                        <td><?php echo htmlspecialchars((string)$a["service"]); ?></td>
                        <td><?php echo htmlspecialchars((string)$a["appointment_date"] . " " . (string)$a["appointment_time"]); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>

