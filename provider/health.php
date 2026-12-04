<?php
include __DIR__ . "/header.php";
include "../config/dp.php";

$userNameCol = "username";
$nameCheck = $conn->query("SHOW COLUMNS FROM users LIKE 'name'");
if ($nameCheck && $nameCheck->num_rows > 0) {
    $userNameCol = "name";
}

$flash = "";
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $id = (int)($_POST["id"] ?? 0);
    $status = trim((string)($_POST["status"] ?? ""));
    $allowed = ["Scheduled", "Rescheduled", "Cancelled", "Completed"];
    if ($id > 0 && in_array($status, $allowed, true)) {
        $stmt = $conn->prepare("UPDATE appointments SET status = ? WHERE id = ?");
        $stmt->bind_param("si", $status, $id);
        $stmt->execute();
        $flash = "Updated.";
    }
}

$rows = [];
$q = $conn->query("\n    SELECT a.id, a.service, a.appointment_date, a.appointment_time, a.status, a.notes,\n           p.name AS pet_name,\n           u.{$userNameCol} AS customer_name, u.email AS customer_email\n    FROM appointments a\n    LEFT JOIN pets p ON p.id = a.pet_id\n    LEFT JOIN users u ON u.id = a.user_id\n    ORDER BY a.appointment_date DESC, a.appointment_time DESC\n    LIMIT 200\n");
if ($q) {
    while ($r = $q->fetch_assoc()) {
        $r["status"] = $r["status"] ?: "Scheduled";
        $rows[] = $r;
    }
}
?>

<div class="wrap">
    <div class="top">
        <h2>Health Appointments</h2>
        <a class="back" href="dashboard.php">Back</a>
    </div>

    <?php if ($flash): ?>
        <div class="flash ok"><?php echo htmlspecialchars($flash); ?></div>
    <?php endif; ?>

    <table>
        <thead>
            <tr>
                <th>ID</th><th>Customer</th><th>Pet</th><th>Service</th><th>Date</th><th>Time</th><th>Status</th><th>Update</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="8">No appointments.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $a): ?>
                <tr>
                    <td>#<?php echo (int)$a["id"]; ?></td>
                    <td><?php echo htmlspecialchars((string)($a["customer_name"] ?: "User")); ?><br><span class="muted"><?php echo htmlspecialchars((string)($a["customer_email"] ?? "")); ?></span></td>
                    <td><?php echo htmlspecialchars((string)($a["pet_name"] ?: "-")); ?></td>
                    <td><?php echo htmlspecialchars((string)$a["service"]); ?></td>
                    <td><?php echo htmlspecialchars((string)$a["appointment_date"]); ?></td>
                    <td><?php echo htmlspecialchars((string)$a["appointment_time"]); ?></td>
                    <td><span class="tag"><?php echo htmlspecialchars((string)$a["status"]); ?></span></td>
                    <td>
                        <form method="post" class="rowform">
                            <input type="hidden" name="id" value="<?php echo (int)$a["id"]; ?>">
                            <select name="status">
                                <?php foreach (["Scheduled","Rescheduled","Completed","Cancelled"] as $s): ?>
                                    <option value="<?php echo $s; ?>" <?php echo $s === $a["status"] ? "selected" : ""; ?>><?php echo $s; ?></option>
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
.muted{color:#64748b;font-size:12px}
.tag{display:inline-block;background:#f8fafc;border:1px solid #e2e8f0;padding:3px 8px;border-radius:999px;font-weight:800}
.rowform{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
.rowform select{padding:6px;border:1px solid #cbd5e1;border-radius:8px}
.rowform button{padding:7px 10px;border:none;border-radius:8px;background:#2563eb;color:#fff;font-weight:800;cursor:pointer}
.flash{padding:10px 12px;border-radius:8px;margin:10px 0;font-weight:800}
.flash.ok{background:#dcfce7;color:#166534}
</style>

<?php include __DIR__ . "/footer.php"; ?>
