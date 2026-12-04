<?php
include __DIR__ . "/header.php";
include "../config/dp.php";

// Ensure status column exists
$st = $conn->query("SHOW COLUMNS FROM pet_services_bookings LIKE 'status'");
if (!$st || $st->num_rows === 0) {
    $conn->query("ALTER TABLE pet_services_bookings ADD COLUMN status VARCHAR(20) NULL DEFAULT 'Scheduled'");
}

$flash = "";
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $id = (int)($_POST["id"] ?? 0);
    $status = trim((string)($_POST["status"] ?? ""));
    $allowed = ["Scheduled", "Cancelled", "Completed"];
    if ($id > 0 && in_array($status, $allowed, true)) {
        $stmt = $conn->prepare("UPDATE pet_services_bookings SET status = ? WHERE id = ?");
        $stmt->bind_param("si", $status, $id);
        $stmt->execute();
        $flash = "Updated.";
    }
}

$rows = [];
$q = $conn->query("SELECT id, customer_name, service_type, booking_date, booking_time, status FROM pet_services_bookings ORDER BY booking_date DESC, booking_time DESC, id DESC LIMIT 200");
if ($q) { while ($r = $q->fetch_assoc()) { $rows[] = $r; } }
?>

<div class="wrap">
    <div class="top">
        <h2>Pet Care (When Away) Bookings</h2>
        <a class="back" href="dashboard.php">Back</a>
    </div>

    <?php if ($flash): ?>
        <div class="flash ok"><?php echo htmlspecialchars($flash); ?></div>
    <?php endif; ?>

    <table>
        <thead>
            <tr>
                <th>ID</th><th>Customer</th><th>Service</th><th>Date</th><th>Time</th><th>Status</th><th>Update</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="7">No bookings.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $b): ?>
                <tr>
                    <td>#<?php echo (int)$b["id"]; ?></td>
                    <td><?php echo htmlspecialchars((string)$b["customer_name"]); ?></td>
                    <td><?php echo htmlspecialchars((string)$b["service_type"]); ?></td>
                    <td><?php echo htmlspecialchars((string)$b["booking_date"]); ?></td>
                    <td><?php echo htmlspecialchars((string)$b["booking_time"]); ?></td>
                    <td><span class="tag"><?php echo htmlspecialchars((string)($b["status"] ?: "Scheduled")); ?></span></td>
                    <td>
                        <form method="post" class="rowform">
                            <input type="hidden" name="id" value="<?php echo (int)$b["id"]; ?>">
                            <select name="status">
                                <?php foreach (["Scheduled","Completed","Cancelled"] as $s): ?>
                                    <option value="<?php echo $s; ?>" <?php echo $s === ($b["status"] ?: "Scheduled") ? "selected" : ""; ?>><?php echo $s; ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit">Save</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<style>
.wrap{max-width:1200px;margin:20px auto;padding:0 14px}
.top{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
.back{background:#0f766e;color:#fff;text-decoration:none;padding:8px 10px;border-radius:8px;font-weight:800}
table{width:100%;border-collapse:collapse;background:#fff;border-radius:10px;overflow:hidden;border:1px solid #e2e8f0}
th,td{padding:9px;border-bottom:1px solid #e2e8f0;font-size:13px;text-align:left;vertical-align:top}
th{background:#f1f5f9}
.tag{display:inline-block;background:#f8fafc;border:1px solid #e2e8f0;padding:3px 8px;border-radius:999px;font-weight:800}
.rowform{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
.rowform select{padding:6px;border:1px solid #cbd5e1;border-radius:8px}
.rowform button{padding:7px 10px;border:none;border-radius:8px;background:#2563eb;color:#fff;font-weight:800;cursor:pointer}
.flash{padding:10px 12px;border-radius:8px;margin:10px 0;font-weight:800}
.flash.ok{background:#dcfce7;color:#166534}
</style>

<?php include __DIR__ . "/footer.php"; ?>
