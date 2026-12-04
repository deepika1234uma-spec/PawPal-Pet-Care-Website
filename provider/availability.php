<?php
include __DIR__ . "/header.php";
include "../config/dp.php";
require_once "../config/provider_availability.php";

$providerEmail = strtolower(trim((string)($_SESSION['user']['email'] ?? PROVIDER_EMAIL)));
$flash = ["type" => "", "msg" => ""]; 

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = trim((string)($_POST["action"] ?? ""));
    $serviceType = normalizeProviderServiceType((string)($_POST["service_type"] ?? "health"));
    $day = trim((string)($_POST["day_date"] ?? ""));
    $reason = trim((string)($_POST["reason"] ?? ""));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
        $flash = ["type" => "err", "msg" => "Select a valid date."];
    } else {
        ensureProviderUnavailableTable($conn);
        if ($action === "add") {
            $stmt = $conn->prepare("INSERT INTO provider_unavailable (provider_email, service_type, day_date, reason) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE reason = VALUES(reason)");
            $stmt->bind_param("ssss", $providerEmail, $serviceType, $day, $reason);
            $stmt->execute();
            $flash = ["type" => "ok", "msg" => "Marked busy."];
        } elseif ($action === "remove") {
            $stmt = $conn->prepare("DELETE FROM provider_unavailable WHERE provider_email = ? AND service_type = ? AND day_date = ?");
            $stmt->bind_param("sss", $providerEmail, $serviceType, $day);
            $stmt->execute();
            $flash = ["type" => "ok", "msg" => "Marked available."];
        }
    }
}

$selectedService = normalizeProviderServiceType((string)($_GET['service'] ?? 'health'));
$busyRows = getProviderBusyDates($conn, $selectedService, $providerEmail);
?>

<div class="wrap">
    <div class="top">
        <h2>Availability</h2>
        <a class="back" href="dashboard.php">Back</a>
    </div>

    <div class="tabs">
        <a class="tab <?php echo $selectedService === 'health' ? 'active' : ''; ?>" href="availability.php?service=health">Health</a>
        <a class="tab <?php echo $selectedService === 'grooming' ? 'active' : ''; ?>" href="availability.php?service=grooming">Grooming</a>
        <a class="tab <?php echo $selectedService === 'petcare' ? 'active' : ''; ?>" href="availability.php?service=petcare">Pet Care</a>
    </div>

    <?php if ($flash['msg']): ?>
        <div class="flash <?php echo $flash['type'] === 'ok' ? 'ok' : 'err'; ?>"><?php echo htmlspecialchars($flash['msg']); ?></div>
    <?php endif; ?>

    <div class="card">
        <h3>Mark a date</h3>
        <form method="post" class="form">
            <input type="hidden" name="service_type" value="<?php echo htmlspecialchars($selectedService); ?>">
            <label>Date</label>
            <input type="date" name="day_date" required>
            <label>Reason (optional)</label>
            <input type="text" name="reason" maxlength="255" placeholder="Holiday / Fully booked / Closed">
            <div class="btns">
                <button type="submit" name="action" value="add" class="btn">Mark Busy</button>
                <button type="submit" name="action" value="remove" class="btn secondary">Mark Available</button>
            </div>
        </form>
        <p class="muted">Busy dates will block new bookings on the user side.</p>
    </div>

    <div class="card" style="margin-top:12px">
        <h3>Busy dates (<?php echo htmlspecialchars($selectedService); ?>)</h3>
        <table>
            <thead><tr><th>Date</th><th>Reason</th></tr></thead>
            <tbody>
            <?php if (!$busyRows): ?>
                <tr><td colspan="2">No busy dates.</td></tr>
            <?php endif; ?>
            <?php foreach ($busyRows as $r): ?>
                <tr>
                    <td><?php echo htmlspecialchars((string)$r['day_date']); ?></td>
                    <td><?php echo htmlspecialchars((string)($r['reason'] ?? '')); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<style>
.wrap{max-width:1000px;margin:20px auto;padding:0 14px}
.top{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
.back{background:#0f766e;color:#fff;text-decoration:none;padding:8px 10px;border-radius:8px;font-weight:800}
.tabs{display:flex;gap:8px;flex-wrap:wrap;margin:12px 0}
.tab{background:#fff;border:1px solid #e2e8f0;border-radius:999px;padding:7px 12px;text-decoration:none;color:#0f172a;font-weight:900}
.tab.active{background:#111827;color:#fff;border-color:#111827}
.card{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:14px}
.form{display:grid;gap:8px;max-width:520px}
.form input[type='date'],.form input[type='text']{padding:8px;border:1px solid #cbd5e1;border-radius:8px}
.btns{display:flex;gap:8px;flex-wrap:wrap;margin-top:6px}
.btn{border:none;border-radius:8px;padding:9px 12px;font-weight:900;cursor:pointer;background:#dc2626;color:#fff}
.btn.secondary{background:#2563eb}
.muted{color:#64748b;font-weight:700;margin-top:8px}
.flash{padding:10px 12px;border-radius:8px;margin:10px 0;font-weight:900}
.flash.ok{background:#dcfce7;color:#166534}
.flash.err{background:#fee2e2;color:#991b1b}

table{width:100%;border-collapse:collapse;margin-top:10px}
th,td{padding:9px;border-bottom:1px solid #e2e8f0;font-size:13px;text-align:left}
th{background:#f1f5f9}
</style>

<?php include __DIR__ . "/footer.php"; ?>
