<?php
session_start();
if (!isset($_SESSION["user"])) {
    header("Location: ../auth/login.php");
    exit;
}

include "../config/dp.php";
include "../config/shop_settings.php";

$groupCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'order_group_id'");
if (!$groupCol || $groupCol->num_rows === 0) {
    $conn->query("ALTER TABLE shop_orders ADD COLUMN order_group_id VARCHAR(64) NULL");
}

$user = $_SESSION["user"];
$isAdmin = ((int)($user["is_admin"] ?? 0) === 1) || (strtolower($user["email"] ?? "") === "admin@pawpal.com");
if (!$isAdmin) {
    http_response_code(403);
    echo "<h3 style='font-family:Arial;padding:20px'>Access denied. Admin only.</h3>";
    exit;
}

$orderId = (int)($_GET["id"] ?? 0);
if ($orderId < 1) {
    http_response_code(400);
    echo "Invalid request.";
    exit;
}

function parseInvoiceAmountsForGroupAdmin(string $trackingNote, float $totalAmount): array {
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

$stmt = $conn->prepare("
    SELECT o.id, o.user_id, o.quantity, o.total_amount, o.payment_method, o.payment_status, o.payment_ref,
           o.status, o.tracking_note, o.created_at, o.shipping_address, o.customer_mobile, o.delivery_slot, o.customer_note,
           o.coupon_code, o.order_group_id,
           p.name AS product_name,
           u.email AS customer_email,
           COALESCE(u.name, u.username) AS customer_name
    FROM shop_orders o
    INNER JOIN shop_products p ON p.id = o.product_id
    LEFT JOIN users u ON u.id = o.user_id
    WHERE o.id = ?
    LIMIT 1
");
$stmt->bind_param("i", $orderId);
$stmt->execute();
$base = $stmt->get_result()->fetch_assoc();
if (!$base) {
    http_response_code(404);
    echo "Order not found.";
    exit;
}

$groupId = trim((string)($base["order_group_id"] ?? ""));
$orders = [];
if ($groupId !== "") {
    $st = $conn->prepare("
        SELECT o.id, o.quantity, o.total_amount, o.tracking_note, o.created_at, o.coupon_code,
               p.name AS product_name
        FROM shop_orders o
        INNER JOIN shop_products p ON p.id = o.product_id
        WHERE o.user_id = ? AND o.order_group_id = ?
        ORDER BY o.id ASC
    ");
    $uid = (int)$base["user_id"];
    $st->bind_param("is", $uid, $groupId);
    $st->execute();
    $res = $st->get_result();
    while ($row = $res->fetch_assoc()) $orders[] = $row;
} else {
    $orders[] = $base;
    $groupId = "ORDER-" . (int)$base["id"];
}

$sum = ["subtotal" => 0.0, "gst" => 0.0, "shipping" => 0.0, "discount" => 0.0, "total" => 0.0];
$gstRate = 0.0;
foreach ($orders as $o) {
    $a = parseInvoiceAmountsForGroupAdmin((string)($o["tracking_note"] ?? ""), (float)($o["total_amount"] ?? 0));
    $sum["subtotal"] += (float)$a["subtotal"];
    $sum["gst"] += (float)$a["gst"];
    $sum["shipping"] += (float)$a["shipping"];
    $sum["discount"] += (float)$a["discount"];
    $sum["total"] += (float)$a["total"];
    if ($gstRate <= 0 && (float)$a["gst_rate"] > 0) $gstRate = (float)$a["gst_rate"];
}

$shopSettings = getShopSettings($conn);
$brandName = (string)($shopSettings["company_name"] ?? "PawPal Pet Shop");
$brandAddr = (string)($shopSettings["company_address"] ?? "");
$brandPhone = (string)($shopSettings["company_phone"] ?? "");
$brandGstin = (string)($shopSettings["company_gstin"] ?? "");

$custName = trim((string)($base["customer_name"] ?? ""));
if ($custName === "") $custName = "User #" . (int)($base["user_id"] ?? 0);

?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <title>Invoice <?php echo htmlspecialchars($groupId); ?></title>
  <style>
    body{font-family:Arial, sans-serif;margin:24px;color:#0f172a;background:#f8fafc}
    .card{border:1px solid #e2e8f0;border-radius:10px;padding:16px;background:#fff}
    .row{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap}
    h1{margin:0 0 10px;font-size:22px}
    .muted{color:#64748b;font-size:12px}
    .actions{display:flex;gap:8px;margin-bottom:10px;flex-wrap:wrap}
    .btn{border:none;background:#0f766e;color:#fff;padding:6px 10px;border-radius:6px;cursor:pointer;font-size:12px;font-weight:800}
    .btn.secondary{background:#2563eb}
    table{width:100%;border-collapse:collapse;margin-top:12px}
    th,td{border-bottom:1px solid #e2e8f0;padding:8px;text-align:left;font-size:13px;vertical-align:top}
    th{background:#f8fafc}
    .totals{margin-top:10px;display:grid;gap:4px;font-size:13px}
    .grand{font-weight:800;font-size:14px}
    @media print{.actions{display:none} body{background:#fff}}
  </style>
</head>
<body>
  <div class="card">
    <div class="actions">
      <button class="btn" onclick="window.print()">Print</button>
      <button class="btn secondary" onclick="window.print()">Download PDF</button>
    </div>
    <div class="row">
      <div>
        <h1>🐾 PawPal Invoice</h1>
        <div class="muted">Invoice #<?php echo htmlspecialchars($groupId); ?></div>
        <div class="muted">Date: <?php echo htmlspecialchars((string)($base["created_at"] ?? "")); ?></div>
        <div class="muted">Bill To: <?php echo htmlspecialchars($custName); ?><?php echo !empty($base["customer_email"]) ? " (" . htmlspecialchars((string)$base["customer_email"]) . ")" : ""; ?></div>
        <div class="muted">Payment: <?php echo htmlspecialchars((string)($base["payment_method"] ?? "")); ?></div>
        <?php if (!empty($base["payment_status"])): ?>
          <div class="muted">Payment Status: <?php echo htmlspecialchars((string)$base["payment_status"]); ?></div>
        <?php endif; ?>
        <?php if (!empty($base["payment_ref"])): ?>
          <div class="muted">Payment Ref: <?php echo htmlspecialchars((string)$base["payment_ref"]); ?></div>
        <?php endif; ?>
      </div>
      <div class="muted" style="text-align:right">
        <div><?php echo htmlspecialchars($brandName); ?></div>
        <div><?php echo htmlspecialchars($brandAddr); ?></div>
        <div><?php echo htmlspecialchars($brandPhone); ?></div>
        <div><?php echo htmlspecialchars($brandGstin); ?></div>
      </div>
    </div>
    <?php if (!empty($base["shipping_address"])): ?>
      <div style="margin-top:10px"><strong>Ship To:</strong> <?php echo htmlspecialchars((string)$base["shipping_address"]); ?></div>
    <?php endif; ?>
    <table>
      <thead>
        <tr>
          <th>Item</th>
          <th>Qty</th>
          <th>Unit</th>
          <th>Line Total</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($orders as $o): ?>
          <?php
            $a = parseInvoiceAmountsForGroupAdmin((string)($o["tracking_note"] ?? ""), (float)($o["total_amount"] ?? 0));
            $qty = (int)($o["quantity"] ?? 0);
            $unit = $qty > 0 ? ((float)$a["subtotal"] / $qty) : 0.0;
          ?>
          <tr>
            <td><?php echo htmlspecialchars((string)($o["product_name"] ?? "")); ?></td>
            <td><?php echo (int)$qty; ?></td>
            <td>Rs. <?php echo number_format($unit, 2); ?></td>
            <td>Rs. <?php echo number_format((float)$a["subtotal"], 2); ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <div class="totals">
      <div>Subtotal: Rs. <?php echo number_format($sum["subtotal"], 2); ?></div>
      <div>Tax (GST <?php echo number_format($gstRate, 2); ?>%): Rs. <?php echo number_format($sum["gst"], 2); ?></div>
      <div>Shipping: Rs. <?php echo number_format($sum["shipping"], 2); ?></div>
      <div>Discount: Rs. <?php echo number_format($sum["discount"], 2); ?></div>
      <div class="grand">Total: Rs. <?php echo number_format($sum["total"], 2); ?></div>
    </div>
  </div>
</body>
</html>
