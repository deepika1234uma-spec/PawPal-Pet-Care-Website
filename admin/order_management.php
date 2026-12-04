<?php
session_start();
if (!isset($_SESSION["user"])) {
    header("Location: ../auth/login.php");
    exit;
}

include "../config/dp.php";
include "../config/shop_settings.php";

$user = $_SESSION["user"];
$isAdmin = ((int)($user["is_admin"] ?? 0) === 1) || (strtolower($user["email"] ?? "") === "admin@pawpal.com");
if (!$isAdmin) {
    http_response_code(403);
    echo "<h3 style='font-family:Arial;padding:20px'>Access denied. Admin only.</h3>";
    exit;
}

$flash = "";
$shopSettings = getShopSettings($conn);
$adminId = (int)($user["id"] ?? 0);
$adminEmail = (string)($user["email"] ?? "");
$allowedStatuses = ["Ordered", "Packed", "Out for Delivery", "Delivered", "Return Requested", "Returned", "Refunded", "Cancel Requested", "Cancelled", "Shipped", "Order Placed"];
$userNameCol = "username";
$nameCheck = $conn->query("SHOW COLUMNS FROM users LIKE 'name'");
if ($nameCheck && $nameCheck->num_rows > 0) {
    $userNameCol = "name";
}
$hasShippingAddress = false;
$addrCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'shipping_address'");
if ($addrCol && $addrCol->num_rows > 0) {
    $hasShippingAddress = true;
}
$hasCustomerMobile = false;
$mobileCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'customer_mobile'");
if (!$mobileCol || $mobileCol->num_rows === 0) {
    $conn->query("ALTER TABLE shop_orders ADD COLUMN customer_mobile VARCHAR(20) NULL");
    $mobileCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'customer_mobile'");
}
if ($mobileCol && $mobileCol->num_rows > 0) {
    $hasCustomerMobile = true;
}
$refundCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'refund_status'");
if (!$refundCol || $refundCol->num_rows === 0) {
    $conn->query("ALTER TABLE shop_orders ADD COLUMN refund_status VARCHAR(40) NULL");
}
$slotCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'delivery_slot'");
if (!$slotCol || $slotCol->num_rows === 0) {
    $conn->query("ALTER TABLE shop_orders ADD COLUMN delivery_slot VARCHAR(120) NULL");
}
$noteCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'customer_note'");
if (!$noteCol || $noteCol->num_rows === 0) {
    $conn->query("ALTER TABLE shop_orders ADD COLUMN customer_note VARCHAR(255) NULL");
}
$couponCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'coupon_code'");
if (!$couponCol || $couponCol->num_rows === 0) {
    $conn->query("ALTER TABLE shop_orders ADD COLUMN coupon_code VARCHAR(40) NULL");
}

// Payment status/ref columns
$payStatusCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'payment_status'");
if (!$payStatusCol || $payStatusCol->num_rows === 0) {
    $conn->query("ALTER TABLE shop_orders ADD COLUMN payment_status VARCHAR(20) NULL DEFAULT 'Pending'");
}
$payRefCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'payment_ref'");
if (!$payRefCol || $payRefCol->num_rows === 0) {
    $conn->query("ALTER TABLE shop_orders ADD COLUMN payment_ref VARCHAR(80) NULL");
}
$groupCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'order_group_id'");
if (!$groupCol || $groupCol->num_rows === 0) {
    $conn->query("ALTER TABLE shop_orders ADD COLUMN order_group_id VARCHAR(64) NULL");
}

// Ensure payment_method supports UPI if it's an ENUM.
$pmCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'payment_method'");
if ($pmCol && ($row = $pmCol->fetch_assoc())) {
    $type = strtolower((string)($row["Type"] ?? ""));
    if (strpos($type, "enum(") !== false && strpos($type, "'upi'") === false) {
        $null = strtoupper((string)($row["Null"] ?? "")) === "YES" ? "NULL" : "NOT NULL";
        $default = $row["Default"] ?? null;
        $defaultClause = "";
        if ($default !== null) {
            $d = str_replace("'", "''", (string)$default);
            $defaultClause = " DEFAULT '{$d}'";
        } elseif ($null === "NOT NULL") {
            $defaultClause = " DEFAULT 'cash'";
        }
        $conn->query("ALTER TABLE shop_orders MODIFY COLUMN payment_method ENUM('cash','card','upi') {$null}{$defaultClause}");
    }
}

function paymentLabelAdmin($method, $trackingNote) {
    $note = strtolower((string)$trackingNote);
    if (strpos($note, "payment: upi") !== false) return "UPI";
    if (strpos($note, "payment: card") !== false) return "CARD";
    $m = strtolower(trim((string)$method));
    if ($m === "upi") return "UPI";
    return $m === "card" ? "CARD" : "CASH";
}

function parseInvoiceAmountsAdmin($trackingNote, $totalAmount) {
    $amounts = [
        "subtotal" => (float)$totalAmount,
        "gst" => 0.0,
        "shipping" => 0.0,
        "discount" => 0.0,
        "total" => (float)$totalAmount,
        "gst_rate" => 0.0
    ];
    $note = (string)$trackingNote;
    $extract = function($pattern) use ($note) {
        if (preg_match($pattern, $note, $m)) {
            $num = str_replace(",", "", $m[1]);
            return (float)$num;
        }
        return null;
    };
    $subtotal = $extract('/Subtotal:\s*Rs\.\s*([0-9,]+(?:\.[0-9]+)?)/i');
    $gst = $extract('/Tax\s*\\(GST[^\\)]*\\):\s*Rs\.\s*([0-9,]+(?:\.[0-9]+)?)/i');
    $shipping = $extract('/Shipping:\s*Rs\.\s*([0-9,]+(?:\.[0-9]+)?)/i');
    $discount = $extract('/Discount:\s*Rs\.\s*([0-9,]+(?:\.[0-9]+)?)/i');
    $total = $extract('/Total:\s*Rs\.\s*([0-9,]+(?:\.[0-9]+)?)/i');
    if ($subtotal !== null) $amounts["subtotal"] = $subtotal;
    if ($gst !== null) $amounts["gst"] = $gst;
    if ($shipping !== null) $amounts["shipping"] = $shipping;
    if ($discount !== null) $amounts["discount"] = $discount;
    if ($total !== null) $amounts["total"] = $total;
    if ($amounts["subtotal"] > 0 && $amounts["gst"] > 0) {
        $amounts["gst_rate"] = ($amounts["gst"] / $amounts["subtotal"]) * 100.0;
    }
    return $amounts;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (isset($_POST["settings_action"]) && $_POST["settings_action"] === "save_settings") {
        $oldSettings = $shopSettings;
        $gstRate = max(0, (float)($_POST["gst_rate"] ?? 0));
        $shippingFee = max(0, (float)($_POST["shipping_fee"] ?? 0));
        $discountType = strtolower(trim((string)($_POST["discount_type"] ?? "none")));
        $discountValue = max(0, (float)($_POST["discount_value"] ?? 0));
        if (!in_array($discountType, ["none", "flat", "percent"], true)) {
            $discountType = "none";
        }
        $companyName = trim((string)($_POST["company_name"] ?? ""));
        $companyAddress = trim((string)($_POST["company_address"] ?? ""));
        $companyPhone = trim((string)($_POST["company_phone"] ?? ""));
        $companyGstin = trim((string)($_POST["company_gstin"] ?? ""));
        $lowStockThreshold = max(1, (int)($_POST["low_stock_threshold"] ?? 5));
        if ($companyName === "") $companyName = "PawPal Pet Shop";
        if ($companyAddress === "") $companyAddress = "Address not set";
        if ($companyPhone === "") $companyPhone = "Phone not set";
        if ($companyGstin === "") $companyGstin = "GSTIN not set";
        setShopSetting($conn, "gst_rate", (string)$gstRate);
        setShopSetting($conn, "shipping_fee", (string)$shippingFee);
        setShopSetting($conn, "discount_type", $discountType);
        setShopSetting($conn, "discount_value", (string)$discountValue);
        setShopSetting($conn, "company_name", $companyName);
        setShopSetting($conn, "company_address", $companyAddress);
        setShopSetting($conn, "company_phone", $companyPhone);
        setShopSetting($conn, "company_gstin", $companyGstin);
        setShopSetting($conn, "low_stock_threshold", (string)$lowStockThreshold);
        $shopSettings = getShopSettings($conn);
        logShopSettingsChange($conn, $adminId, $adminEmail, $oldSettings, $shopSettings);
        $flash = "Pricing settings updated (applies to new orders).";
    } elseif (isset($_POST["coupon_action"])) {
        ensureShopCouponsTable($conn);
        $action = $_POST["coupon_action"];
        if ($action === "save_coupon") {
            $code = strtoupper(trim((string)($_POST["coupon_code"] ?? "")));
            $type = strtolower(trim((string)($_POST["coupon_type"] ?? "flat")));
            $value = max(0, (float)($_POST["coupon_value"] ?? 0));
            $minSubtotal = max(0, (float)($_POST["coupon_min"] ?? 0));
            $maxUses = max(0, (int)($_POST["coupon_max_uses"] ?? 0));
            $expiresAt = trim((string)($_POST["coupon_expires"] ?? ""));
            if ($code === "" || !in_array($type, ["flat","percent"], true) || $value <= 0) {
                $flash = "Invalid coupon details.";
            } else {
                $stmt = $conn->prepare("
                    INSERT INTO shop_coupons (code, type, value, min_subtotal, max_uses, expires_at, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, 1)
                    ON DUPLICATE KEY UPDATE type = VALUES(type), value = VALUES(value), min_subtotal = VALUES(min_subtotal),
                        max_uses = VALUES(max_uses), expires_at = VALUES(expires_at), is_active = 1
                ");
                $stmt->bind_param("ssddis", $code, $type, $value, $minSubtotal, $maxUses, $expiresAt);
                $stmt->execute();
                $flash = "Coupon saved.";
            }
        } elseif ($action === "toggle_coupon") {
            $cid = (int)($_POST["coupon_id"] ?? 0);
            $toggle = (int)($_POST["coupon_active"] ?? 0) ? 1 : 0;
            if ($cid > 0) {
                $stmt = $conn->prepare("UPDATE shop_coupons SET is_active = ? WHERE id = ?");
                $stmt->bind_param("ii", $toggle, $cid);
                $stmt->execute();
                $flash = "Coupon updated.";
            }
        }
    } elseif (isset($_POST["slot_action"])) {
        ensureDeliverySlotsTable($conn);
        $action = $_POST["slot_action"];
        if ($action === "save_slot") {
            $label = trim((string)($_POST["slot_label"] ?? ""));
            $date = trim((string)($_POST["slot_date"] ?? ""));
            $start = trim((string)($_POST["slot_start"] ?? ""));
            $end = trim((string)($_POST["slot_end"] ?? ""));
            if ($label === "") {
                $flash = "Slot label required.";
            } else {
                $stmt = $conn->prepare("
                    INSERT INTO delivery_slots (slot_label, slot_date, start_time, end_time, is_active)
                    VALUES (?, ?, ?, ?, 1)
                ");
                // mysqli_stmt::bind_param expects variables (passed by reference), not expressions.
                $dateParam = ($date !== "") ? $date : null;
                $startParam = ($start !== "") ? $start : null;
                $endParam = ($end !== "") ? $end : null;
                $stmt->bind_param("ssss", $label, $dateParam, $startParam, $endParam);
                $stmt->execute();
                $flash = "Delivery slot added.";
            }
        } elseif ($action === "toggle_slot") {
            $sid = (int)($_POST["slot_id"] ?? 0);
            $toggle = (int)($_POST["slot_active"] ?? 0) ? 1 : 0;
            if ($sid > 0) {
                $stmt = $conn->prepare("UPDATE delivery_slots SET is_active = ? WHERE id = ?");
                $stmt->bind_param("ii", $toggle, $sid);
                $stmt->execute();
                $flash = "Delivery slot updated.";
            }
        }
    } else {
        $orderId = (int)($_POST["order_id"] ?? 0);
        $status = trim($_POST["status"] ?? "");
        $note = trim($_POST["tracking_note"] ?? "");
        $paymentStatus = trim((string)($_POST["payment_status"] ?? ""));
        $paymentRef = trim((string)($_POST["payment_ref"] ?? ""));
        $allowedPay = ["Pending", "Paid", "Failed", "Refunded"];
        if ($paymentStatus === "" || !in_array($paymentStatus, $allowedPay, true)) {
            $paymentStatus = "Pending";
        }
        if ($paymentRef === "") $paymentRef = null;

        if ($orderId < 1 || !in_array($status, $allowedStatuses, true)) {
            $flash = "Invalid update request.";
        } else {
            $refundStatus = null;
            $s = strtolower($status);
            if ($s === "return requested") $refundStatus = "In Progress";
            if ($s === "returned") $refundStatus = "Processing";
            if ($s === "refunded") $refundStatus = "Refunded";
            if ($refundStatus !== null) {
                $stmt = $conn->prepare("UPDATE shop_orders SET status = ?, tracking_note = ?, refund_status = ?, payment_status = ?, payment_ref = ? WHERE id = ?");
                $stmt->bind_param("sssssi", $status, $note, $refundStatus, $paymentStatus, $paymentRef, $orderId);
            } else {
                $stmt = $conn->prepare("UPDATE shop_orders SET status = ?, tracking_note = ?, payment_status = ?, payment_ref = ? WHERE id = ?");
                $stmt->bind_param("ssssi", $status, $note, $paymentStatus, $paymentRef, $orderId);
            }
            $stmt->execute();
            $flash = "Order updated.";
        }
    }
}

$orders = [];
$q = $conn->query("
    SELECT o.id, o.user_id, o.quantity, o.total_amount, o.payment_method, o.payment_status, o.payment_ref, o.status, o.tracking_note, o.created_at, o.delivery_slot, o.customer_note, o.refund_status, o.coupon_code"
           . ($hasShippingAddress ? ", o.shipping_address" : "")
           . ($hasCustomerMobile ? ", o.customer_mobile" : "") . ",
           p.name AS product_name,
           u.{$userNameCol} AS customer_name, u.email AS customer_email
    FROM shop_orders o
    INNER JOIN shop_products p ON p.id = o.product_id
    LEFT JOIN users u ON u.id = o.user_id
    ORDER BY o.created_at DESC
");
while ($row = $q->fetch_assoc()) {
    $orders[] = $row;
}

$settingsHistory = [];
$conn->query("CREATE TABLE IF NOT EXISTS shop_settings_audit (
    id INT AUTO_INCREMENT PRIMARY KEY,
    admin_id INT NULL,
    admin_email VARCHAR(190) NULL,
    old_settings TEXT NULL,
    new_settings TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");
$h = $conn->query("SELECT admin_email, old_settings, new_settings, created_at FROM shop_settings_audit ORDER BY created_at DESC LIMIT 20");
if ($h) {
    while ($row = $h->fetch_assoc()) {
        $settingsHistory[] = $row;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Admin Order Management</title>
    <style>
        body{font-family:Arial,sans-serif;margin:0;background:#f8fafc}
        .wrap{max-width:1200px;margin:20px auto;padding:0 14px}
        .top{display:flex;justify-content:space-between;align-items:center}
        .top a{background:#0f766e;color:#fff;text-decoration:none;padding:8px 10px;border-radius:8px}
        .flash{margin:12px 0;padding:10px;background:#dcfce7;color:#166534;border-radius:8px}
        .settings{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;background:#fff;padding:12px;border-radius:10px;border:1px solid #e2e8f0;margin:12px 0}
        .settings label{font-size:12px;color:#475569}
        .settings-note{grid-column:1/-1;color:#64748b;font-size:12px}
        .settings textarea{width:100%;padding:6px;border:1px solid #cbd5e1;border-radius:6px;min-height:60px;resize:vertical}
        .history{margin:10px 0 16px;background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px}
        .history h3{margin:0 0 8px;font-size:14px}
        .history .row{font-size:12px;color:#334155;border-top:1px dashed #e2e8f0;padding:8px 0}
        .history .row:first-of-type{border-top:none}
        .section{margin:12px 0}
        .coupons{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px}
        .coupons h3{margin:0 0 8px;font-size:14px}
        .coupons table{margin-top:8px}
        .low-stock{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px}
        .low-stock h3{margin:0 0 8px;font-size:14px}
        table{width:100%;border-collapse:collapse;background:#fff;border-radius:10px;overflow:hidden}
        th,td{padding:10px;border-bottom:1px solid #e2e8f0;font-size:13px;vertical-align:top}
        th{background:#f1f5f9;text-align:left}
        select,input[type=text]{width:100%;padding:6px;border:1px solid #cbd5e1;border-radius:6px}
        button{margin-top:6px;border:none;background:#0f766e;color:#fff;padding:7px 10px;border-radius:6px;cursor:pointer}
    .invoice-link{display:inline-block;background:#2563eb;color:#fff;text-decoration:none;padding:6px 10px;border-radius:8px;font-size:12px;font-weight:800}
    </style>
</head>
<body>
<div class="wrap">
    <div class="top">
        <h2>PawPal Admin: Shop Orders</h2>
        <a href="../user/dashboard.php">Back to Dashboard</a>
    </div>
    <?php if ($flash): ?><div class="flash"><?php echo htmlspecialchars($flash); ?></div><?php endif; ?>

    <form method="post" class="settings">
        <input type="hidden" name="settings_action" value="save_settings">
        <div>
            <label>GST Rate (%)</label>
            <input type="text" name="gst_rate" value="<?php echo htmlspecialchars((string)$shopSettings["gst_rate"]); ?>">
        </div>
        <div>
            <label>Shipping Fee (Rs.)</label>
            <input type="text" name="shipping_fee" value="<?php echo htmlspecialchars((string)$shopSettings["shipping_fee"]); ?>">
        </div>
        <div>
            <label>Discount Type</label>
            <select name="discount_type">
                <?php foreach (["none","flat","percent"] as $dt): ?>
                    <option value="<?php echo $dt; ?>" <?php echo $dt === strtolower((string)$shopSettings["discount_type"]) ? "selected" : ""; ?>>
                        <?php echo strtoupper($dt); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label>Discount Value</label>
            <input type="text" name="discount_value" value="<?php echo htmlspecialchars((string)$shopSettings["discount_value"]); ?>">
        </div>
        <div>
            <label>Low Stock Threshold</label>
            <input type="text" name="low_stock_threshold" value="<?php echo htmlspecialchars((string)$shopSettings["low_stock_threshold"]); ?>">
        </div>
        <div>
            <label>Company Name</label>
            <input type="text" name="company_name" value="<?php echo htmlspecialchars((string)$shopSettings["company_name"]); ?>">
        </div>
        <div>
            <label>Company Phone</label>
            <input type="text" name="company_phone" value="<?php echo htmlspecialchars((string)$shopSettings["company_phone"]); ?>">
        </div>
        <div>
            <label>Company GSTIN</label>
            <input type="text" name="company_gstin" value="<?php echo htmlspecialchars((string)$shopSettings["company_gstin"]); ?>">
        </div>
        <div style="grid-column:1/-1">
            <label>Company Address</label>
            <textarea name="company_address"><?php echo htmlspecialchars((string)$shopSettings["company_address"]); ?></textarea>
        </div>
        <button type="submit">Save Pricing Settings</button>
        <div class="settings-note">Applies to new orders only.</div>
    </form>

    <div class="section coupons">
        <h3>Coupon Codes</h3>
        <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:8px">
            <input type="hidden" name="coupon_action" value="save_coupon">
            <input type="text" name="coupon_code" placeholder="CODE (e.g. PAW10)" required>
            <select name="coupon_type">
                <option value="flat">FLAT</option>
                <option value="percent">PERCENT</option>
            </select>
            <input type="text" name="coupon_value" placeholder="Value" required>
            <input type="text" name="coupon_min" placeholder="Min Subtotal">
            <input type="text" name="coupon_max_uses" placeholder="Max Uses (0=âˆž)">
            <input type="text" name="coupon_expires" placeholder="Expires (YYYY-MM-DD HH:MM:SS)">
            <button type="submit">Save Coupon</button>
        </form>
        <?php
            ensureShopCouponsTable($conn);
            $couponRows = [];
            $cq = $conn->query("SELECT id, code, type, value, min_subtotal, max_uses, used_count, is_active, expires_at FROM shop_coupons ORDER BY created_at DESC LIMIT 50");
            if ($cq) { while ($row = $cq->fetch_assoc()) { $couponRows[] = $row; } }
        ?>
        <table>
            <thead>
                <tr>
                    <th>Code</th><th>Type</th><th>Value</th><th>Min</th><th>Uses</th><th>Expires</th><th>Active</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$couponRows): ?>
                    <tr><td colspan="7">No coupons yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($couponRows as $c): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($c["code"]); ?></td>
                        <td><?php echo htmlspecialchars(strtoupper($c["type"])); ?></td>
                        <td><?php echo htmlspecialchars($c["value"]); ?></td>
                        <td><?php echo htmlspecialchars($c["min_subtotal"]); ?></td>
                        <td><?php echo htmlspecialchars($c["used_count"]); ?>/<?php echo (int)$c["max_uses"] === 0 ? "âˆž" : (int)$c["max_uses"]; ?></td>
                        <td><?php echo htmlspecialchars((string)($c["expires_at"] ?? "-")); ?></td>
                        <td>
                            <form method="post">
                                <input type="hidden" name="coupon_action" value="toggle_coupon">
                                <input type="hidden" name="coupon_id" value="<?php echo (int)$c["id"]; ?>">
                                <input type="hidden" name="coupon_active" value="<?php echo (int)$c["is_active"] ? "0" : "1"; ?>">
                                <button type="submit"><?php echo (int)$c["is_active"] ? "Disable" : "Enable"; ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="section coupons">
        <h3>Delivery Slots</h3>
        <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:8px">
            <input type="hidden" name="slot_action" value="save_slot">
            <input type="text" name="slot_label" placeholder="Slot label (e.g. Evening)">
            <input type="date" name="slot_date">
            <input type="time" name="slot_start">
            <input type="time" name="slot_end">
            <button type="submit">Add Slot</button>
        </form>
        <?php
            ensureDeliverySlotsTable($conn);
            $slotRows = [];
            $sq = $conn->query("SELECT id, slot_label, slot_date, start_time, end_time, is_active FROM delivery_slots ORDER BY slot_date IS NULL, slot_date, start_time");
            if ($sq) { while ($row = $sq->fetch_assoc()) { $slotRows[] = $row; } }
        ?>
        <table>
            <thead><tr><th>Slot</th><th>Date</th><th>Time</th><th>Active</th></tr></thead>
            <tbody>
                <?php if (!$slotRows): ?>
                    <tr><td colspan="4">No slots yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($slotRows as $s): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($s["slot_label"]); ?></td>
                        <td><?php echo htmlspecialchars((string)($s["slot_date"] ?? "-")); ?></td>
                        <td><?php echo htmlspecialchars(trim((string)($s["start_time"] ?? "") . "-" . (string)($s["end_time"] ?? ""))); ?></td>
                        <td>
                            <form method="post">
                                <input type="hidden" name="slot_action" value="toggle_slot">
                                <input type="hidden" name="slot_id" value="<?php echo (int)$s["id"]; ?>">
                                <input type="hidden" name="slot_active" value="<?php echo (int)$s["is_active"] ? "0" : "1"; ?>">
                                <button type="submit"><?php echo (int)$s["is_active"] ? "Disable" : "Enable"; ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="section low-stock">
        <h3>Low Stock Items (â‰¤ <?php echo (int)$shopSettings["low_stock_threshold"]; ?>)</h3>
        <?php
            $threshold = (int)$shopSettings["low_stock_threshold"];
            $ls = $conn->query("SELECT name, stock FROM shop_products WHERE stock <= {$threshold} ORDER BY stock ASC LIMIT 20");
        ?>
        <table>
            <thead><tr><th>Product</th><th>Stock</th></tr></thead>
            <tbody>
                <?php if (!$ls || $ls->num_rows === 0): ?>
                    <tr><td colspan="2">No low stock items.</td></tr>
                <?php else: ?>
                    <?php while ($r = $ls->fetch_assoc()): ?>
                        <tr><td><?php echo htmlspecialchars($r["name"]); ?></td><td><?php echo (int)$r["stock"]; ?></td></tr>
                    <?php endwhile; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($settingsHistory): ?>
        <div class="history">
            <h3>Settings History (Last 20)</h3>
            <?php foreach ($settingsHistory as $h): ?>
                <?php
                    $old = json_decode((string)($h["old_settings"] ?? ""), true) ?: [];
                    $new = json_decode((string)($h["new_settings"] ?? ""), true) ?: [];
                    $admin = $h["admin_email"] ?: "Admin";
                ?>
                <div class="row">
                    <strong><?php echo htmlspecialchars($admin); ?></strong> â€” <?php echo htmlspecialchars((string)$h["created_at"]); ?><br>
                    GST: <?php echo htmlspecialchars((string)($old["gst_rate"] ?? "-")); ?> â†’ <?php echo htmlspecialchars((string)($new["gst_rate"] ?? "-")); ?>,
                    Shipping: <?php echo htmlspecialchars((string)($old["shipping_fee"] ?? "-")); ?> â†’ <?php echo htmlspecialchars((string)($new["shipping_fee"] ?? "-")); ?>,
                    Discount: <?php echo htmlspecialchars((string)($old["discount_type"] ?? "-")); ?> <?php echo htmlspecialchars((string)($old["discount_value"] ?? "")); ?>
                    â†’ <?php echo htmlspecialchars((string)($new["discount_type"] ?? "-")); ?> <?php echo htmlspecialchars((string)($new["discount_value"] ?? "")); ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <table>
        <thead>
            <tr>
                <th>Order</th>
                <th>Customer</th>
                <th>Product</th>
                <th>Payment</th>
                <th>Status Update</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!$orders): ?>
                <tr><td colspan="5">No orders found.</td></tr>
            <?php endif; ?>
            <?php foreach ($orders as $o): ?>
                <?php
                    $inv = parseInvoiceAmountsAdmin($o["tracking_note"], $o["total_amount"]);
                    $qty = (int)$o["quantity"];
                    $unitPrice = $qty > 0 ? ($inv["subtotal"] / $qty) : 0.0;
                    $custName = $o["customer_name"] ?: ("User #" . $o["user_id"]);
                ?>
                <tr>
                    <td>
                        #<?php echo (int)$o["id"]; ?><br>
                        Qty: <?php echo (int)$o["quantity"]; ?><br>
                        Amount: Rs. <?php echo number_format((float)$o["total_amount"], 2); ?><br>
                        <?php if (!empty($o["coupon_code"])): ?>
                        Coupon: <?php echo htmlspecialchars((string)$o["coupon_code"]); ?><br>
                        <?php endif; ?>
                        <?php if ($hasShippingAddress): ?>
                        Address: <?php echo htmlspecialchars((string)($o["shipping_address"] ?? "-")); ?><br>
                        <?php endif; ?>
                        <?php if ($hasCustomerMobile && !empty($o["customer_mobile"])): ?>
                        Mobile: <?php echo htmlspecialchars((string)$o["customer_mobile"]); ?><br>
                        <?php endif; ?>
                        <?php if (!empty($o["delivery_slot"])): ?>
                        Slot: <?php echo htmlspecialchars((string)$o["delivery_slot"]); ?><br>
                        <?php endif; ?>
                        <?php if (!empty($o["customer_note"])): ?>
                        Note: <?php echo htmlspecialchars((string)$o["customer_note"]); ?><br>
                        <?php endif; ?>
                        <?php if (!empty($o["refund_status"])): ?>
                        Refund: <?php echo htmlspecialchars((string)$o["refund_status"]); ?><br>
                        <?php endif; ?>
                        At: <?php echo htmlspecialchars($o["created_at"]); ?>
                        <br>
                        <a class="invoice-link" href="invoice.php?id=<?php echo (int)$o['id']; ?>" target="_blank"
                            data-order-id="<?php echo (int)$o["id"]; ?>"
                            data-date="<?php echo htmlspecialchars($o["created_at"]); ?>"
                            data-name="<?php echo htmlspecialchars($o["product_name"]); ?>"
                            data-qty="<?php echo $qty; ?>"
                            data-unit="<?php echo number_format($unitPrice, 2, '.', ''); ?>"
                            data-subtotal="<?php echo number_format($inv["subtotal"], 2, '.', ''); ?>"
                            data-gst="<?php echo number_format($inv["gst"], 2, '.', ''); ?>"
                            data-shipping="<?php echo number_format($inv["shipping"], 2, '.', ''); ?>"
                            data-discount="<?php echo number_format($inv["discount"], 2, '.', ''); ?>"
                            data-total="<?php echo number_format($inv["total"], 2, '.', ''); ?>"
                            data-gst-rate="<?php echo number_format($inv["gst_rate"], 2, '.', ''); ?>"
                            data-payment="<?php echo htmlspecialchars(paymentLabelAdmin($o["payment_method"], $o["tracking_note"])); ?>"
                            data-payment-status="<?php echo htmlspecialchars((string)($o["payment_status"] ?? "")); ?>"
                            data-payment-ref="<?php echo htmlspecialchars((string)($o["payment_ref"] ?? "")); ?>"
                            data-address="<?php echo htmlspecialchars((string)($o["shipping_address"] ?? "")); ?>"
                            data-mobile="<?php echo htmlspecialchars((string)($o["customer_mobile"] ?? "")); ?>"
                            data-customer="<?php echo htmlspecialchars($custName); ?>"
                            data-email="<?php echo htmlspecialchars((string)($o["customer_email"] ?? "")); ?>"
                        >Invoice</a>
                    </td>
                    <td>
                        <?php echo htmlspecialchars($o["customer_name"] ?: "User #" . $o["user_id"]); ?><br>
                        <?php echo htmlspecialchars($o["customer_email"] ?? ""); ?>
                    </td>
                    <td><?php echo htmlspecialchars($o["product_name"]); ?></td>
                    <td>
                        <?php echo htmlspecialchars(paymentLabelAdmin($o["payment_method"], $o["tracking_note"])); ?><br>
                        <span style="color:#64748b;font-size:12px">Status: <?php echo htmlspecialchars((string)($o["payment_status"] ?? "Pending")); ?></span>
                        <?php if (!empty($o["payment_ref"])): ?>
                            <br><span style="color:#64748b;font-size:12px">Ref: <?php echo htmlspecialchars((string)$o["payment_ref"]); ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <form method="post">
                            <input type="hidden" name="order_id" value="<?php echo (int)$o["id"]; ?>">
                            <select name="status">
                                <?php foreach ($allowedStatuses as $status): ?>
                                    <option value="<?php echo htmlspecialchars($status); ?>" <?php echo $status === $o["status"] ? "selected" : ""; ?>>
                                        <?php echo htmlspecialchars($status); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <select name="payment_status" style="margin-left:6px">
                                <?php foreach (["Pending","Paid","Failed","Refunded"] as $ps): ?>
                                    <option value="<?php echo $ps; ?>" <?php echo ($ps === ($o["payment_status"] ?? "Pending")) ? "selected" : ""; ?>>
                                        Pay: <?php echo $ps; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <input type="text" name="payment_ref" value="<?php echo htmlspecialchars((string)($o["payment_ref"] ?? "")); ?>" placeholder="UPI Ref/UTR (optional)" style="margin-left:6px">
                            <input type="text" name="tracking_note" value="<?php echo htmlspecialchars($o["tracking_note"] ?? ""); ?>" placeholder="Tracking note">
                            <button type="submit">Save</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<script></script>
</body>
</html>

