<?php
session_start();
if (!isset($_SESSION['user'])) {
    header("Location: ../index.php");
    exit;
}

include "../config/dp.php";
include "../config/shop_settings.php";

$userId = (int)($_SESSION["user"]["id"] ?? 0);
$flash = ["type" => "", "msg" => ""];
$shopSettings = getShopSettings($conn);

$groupCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'order_group_id'");
if (!$groupCol || $groupCol->num_rows === 0) {
    $conn->query("ALTER TABLE shop_orders ADD COLUMN order_group_id VARCHAR(64) NULL");
}

$cols = [
    "delivery_slot" => "ALTER TABLE shop_orders ADD COLUMN delivery_slot VARCHAR(120) NULL",
    "customer_note" => "ALTER TABLE shop_orders ADD COLUMN customer_note VARCHAR(255) NULL",
    "refund_status" => "ALTER TABLE shop_orders ADD COLUMN refund_status VARCHAR(40) NULL",
    "coupon_code" => "ALTER TABLE shop_orders ADD COLUMN coupon_code VARCHAR(40) NULL"
];
foreach ($cols as $col => $sql) {
    $res = $conn->query("SHOW COLUMNS FROM shop_orders LIKE '{$col}'");
    if (!$res || $res->num_rows === 0) {
        $conn->query($sql);
    }
}

function uploadedWebpImageForNameOrder($name) {
    static $pool = null;
    if ($pool === null) {
        $files = glob(__DIR__ . "/../assets/images/shop/*.webp");
        $pool = [];
        foreach ($files as $f) {
            $pool[] = "../assets/images/shop/" . basename($f);
        }
    }
    if (!$pool || count($pool) === 0) return "";
    $idx = abs((int)crc32((string)$name)) % count($pool);
    return $pool[$idx];
}

function resolveOrderImage($name, $dbImage) {
    $uploaded = uploadedWebpImageForNameOrder($name);
    if ($uploaded !== "") return $uploaded;
    $img = trim((string)$dbImage);
    if ($img !== "") return $img;
    return "../assets/images/shop/default-product.svg";
}

function canCancelOrder($status) {
    $s = strtolower(trim((string)$status));
    return !in_array($s, ["delivered", "cancelled", "cancel requested", "return requested", "returned", "refunded"], true);
}

function canRequestReturn($status) {
    $s = strtolower(trim((string)$status));
    return $s === "delivered";
}

function requestCancel($conn, $userId, $orderId, $reason) {
    $s = $conn->prepare("SELECT id, status FROM shop_orders WHERE id = ? AND user_id = ? FOR UPDATE");
    $s->bind_param("ii", $orderId, $userId);
    $s->execute();
    $order = $s->get_result()->fetch_assoc();
    if (!$order || !canCancelOrder($order["status"])) return false;

    $note = "Cancel requested. Reason: " . $reason;
    $u = $conn->prepare("UPDATE shop_orders SET status = 'Cancel Requested', tracking_note = ? WHERE id = ? AND user_id = ?");
    $u->bind_param("sii", $note, $orderId, $userId);
    $u->execute();
    return true;
}

function statusClass($status) {
    $s = strtolower(trim($status));
    if ($s === "delivered") return "done";
    if ($s === "out for delivery" || $s === "shipped") return "ship";
    if ($s === "packed") return "pack";
    if ($s === "return requested") return "retreq";
    if ($s === "returned") return "returned";
    if ($s === "refunded") return "refunded";
    if ($s === "cancel requested") return "retreq";
    if ($s === "cancelled") return "cancel";
    return "placed";
}

function paymentLabel($method, $trackingNote) {
    $note = strtolower((string)$trackingNote);
    if (strpos($note, "payment: upi") !== false) return "UPI";
    if (strpos($note, "payment: card") !== false) return "CARD";
    $m = strtolower(trim((string)$method));
    if ($m === "upi") return "UPI";
    if ($m === "card") return "CARD";
    return "CASH";
}

function parseInvoiceAmounts($trackingNote, $totalAmount) {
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

function trackingSteps($status) {
    $s = strtolower(trim((string)$status));
    if ($s === "cancelled") {
        return [
            ["label" => "Ordered", "state" => "done"],
            ["label" => "Cancelled", "state" => "current"]
        ];
    }
    if ($s === "return requested") {
        return [
            ["label" => "Ordered", "state" => "done"],
            ["label" => "Packed", "state" => "done"],
            ["label" => "Out for Delivery", "state" => "done"],
            ["label" => "Delivered", "state" => "done"],
            ["label" => "Return Requested", "state" => "current"],
            ["label" => "Returned", "state" => "pending"],
            ["label" => "Refunded", "state" => "pending"]
        ];
    }
    if ($s === "cancel requested") {
        return [
            ["label" => "Ordered", "state" => "done"],
            ["label" => "Cancel Requested", "state" => "current"],
            ["label" => "Cancelled", "state" => "pending"]
        ];
    }
    if ($s === "returned") {
        return [
            ["label" => "Ordered", "state" => "done"],
            ["label" => "Packed", "state" => "done"],
            ["label" => "Out for Delivery", "state" => "done"],
            ["label" => "Delivered", "state" => "done"],
            ["label" => "Return Requested", "state" => "done"],
            ["label" => "Returned", "state" => "current"],
            ["label" => "Refunded", "state" => "pending"]
        ];
    }
    if ($s === "refunded") {
        return [
            ["label" => "Ordered", "state" => "done"],
            ["label" => "Packed", "state" => "done"],
            ["label" => "Out for Delivery", "state" => "done"],
            ["label" => "Delivered", "state" => "done"],
            ["label" => "Return Requested", "state" => "done"],
            ["label" => "Returned", "state" => "done"],
            ["label" => "Refunded", "state" => "current"]
        ];
    }
    if ($s === "out for delivery" || $s === "shipped") {
        return [
            ["label" => "Ordered", "state" => "done"],
            ["label" => "Packed", "state" => "done"],
            ["label" => "Out for Delivery", "state" => "current"],
            ["label" => "Delivered", "state" => "pending"]
        ];
    }
    if ($s === "packed") {
        return [
            ["label" => "Ordered", "state" => "done"],
            ["label" => "Packed", "state" => "current"],
            ["label" => "Out for Delivery", "state" => "pending"],
            ["label" => "Delivered", "state" => "pending"]
        ];
    }
    if ($s === "delivered") {
        return [
            ["label" => "Ordered", "state" => "done"],
            ["label" => "Packed", "state" => "done"],
            ["label" => "Out for Delivery", "state" => "done"],
            ["label" => "Delivered", "state" => "current"]
        ];
    }
    return [
        ["label" => "Ordered", "state" => "current"],
        ["label" => "Packed", "state" => "pending"],
        ["label" => "Out for Delivery", "state" => "pending"],
        ["label" => "Delivered", "state" => "pending"]
    ];
}

function requestReturn($conn, $userId, $orderId, $reason) {
    $s = $conn->prepare("SELECT id, status FROM shop_orders WHERE id = ? AND user_id = ? FOR UPDATE");
    $s->bind_param("ii", $orderId, $userId);
    $s->execute();
    $order = $s->get_result()->fetch_assoc();
    if (!$order || !canRequestReturn($order["status"])) return false;

    $note = "Return requested. Reason: " . $reason;
    $u = $conn->prepare("UPDATE shop_orders SET status = 'Return Requested', tracking_note = ?, refund_status = 'In Progress' WHERE id = ? AND user_id = ?");
    $u->bind_param("sii", $note, $orderId, $userId);
    $u->execute();
    return true;
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && $userId > 0) {
    $action = $_POST["action"] ?? "";
    mysqli_begin_transaction($conn);
    try {
        $count = 0;
        if ($action === "cancel_order") {
            $orderId = (int)($_POST["order_id"] ?? 0);
            $reason = trim((string)($_POST["cancel_reason"] ?? ""));
            if ($orderId < 1 || $reason === "") {
                throw new Exception("Enter cancel reason.");
            }
            if ($orderId > 0 && requestCancel($conn, $userId, $orderId, $reason)) $count++;
        } elseif ($action === "request_return") {
            $orderId = (int)($_POST["order_id"] ?? 0);
            $reason = trim((string)($_POST["return_reason"] ?? ""));
            if ($orderId < 1 || $reason === "") {
                throw new Exception("Enter return reason.");
            }
            if (requestReturn($conn, $userId, $orderId, $reason)) {
                $count = 1;
                mysqli_commit($conn);
                $_SESSION["orders_flash"] = ["type" => "ok", "msg" => "Return request submitted."];
                header("Location: " . $_SERVER["REQUEST_URI"]);
                exit;
            }
            throw new Exception("Return can be requested only after delivery.");
        } elseif ($action === "cancel_selected") {
            $selected = $_POST["selected_ids"] ?? [];
            $reason = trim((string)($_POST["cancel_reason"] ?? ""));
            if ($reason === "") {
                throw new Exception("Enter cancel reason.");
            }
            if (!is_array($selected) || count($selected) < 1) {
                throw new Exception("No selected order to cancel.");
            }
            foreach ($selected as $sidRaw) {
                $sid = (int)$sidRaw;
                if ($sid > 0 && requestCancel($conn, $userId, $sid, $reason)) $count++;
            }
        } elseif ($action === "cancel_all") {
            $reason = trim((string)($_POST["cancel_reason"] ?? ""));
            if ($reason === "") {
                throw new Exception("Enter cancel reason.");
            }
            $sel = $conn->prepare("SELECT id FROM shop_orders WHERE user_id = ? AND status NOT IN ('Cancelled','Delivered','Return Requested','Returned','Refunded') FOR UPDATE");
            $sel->bind_param("i", $userId);
            $sel->execute();
            $rs = $sel->get_result();
            while ($row = $rs->fetch_assoc()) {
                if (requestCancel($conn, $userId, (int)$row["id"], $reason)) $count++;
            }
        }
        mysqli_commit($conn);
        $flash = ["type" => "ok", "msg" => $count > 0 ? "Cancel request sent for {$count} order(s)." : "No eligible orders were updated."];
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        $flash = ["type" => "err", "msg" => $e->getMessage()];
    }
    $_SESSION["orders_flash"] = $flash;
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_SESSION["orders_flash"])) {
    $flash = $_SESSION["orders_flash"];
    unset($_SESSION["orders_flash"]);
}

include "header.php";

$hasPaymentStatus = false;
$psCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'payment_status'");
if ($psCol && $psCol->num_rows > 0) $hasPaymentStatus = true;
$hasPaymentRef = false;
$prCol = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'payment_ref'");
if ($prCol && $prCol->num_rows > 0) $hasPaymentRef = true;

$orders = [];
$ordersSql = "
    SELECT o.id, o.product_id, o.quantity, o.total_amount, o.payment_method"
        . ($hasPaymentStatus ? ", o.payment_status" : ", '' AS payment_status")
        . ($hasPaymentRef ? ", o.payment_ref" : ", '' AS payment_ref") . ",
           o.order_group_id, o.status, o.tracking_note, o.created_at, o.shipping_address,
           o.delivery_slot, o.customer_note, o.refund_status, o.coupon_code,
           p.name, p.image_url
    FROM shop_orders o
    INNER JOIN shop_products p ON p.id = o.product_id
    WHERE o.user_id = ?
    ORDER BY o.created_at DESC
";
$stmt = $conn->prepare($ordersSql);
$stmt->bind_param("i", $userId);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $orders[] = $row;
}

$groups = [];
foreach ($orders as $o) {
    $gid = trim((string)($o["order_group_id"] ?? ""));
    if ($gid === "") $gid = "ORDER-" . (int)$o["id"];
    if (!isset($groups[$gid])) {
        $groups[$gid] = ["group_id" => $gid, "base" => $o, "orders" => []];
    }
    $groups[$gid]["orders"][] = $o;
}
?>

<div class="order-wrap">
    <div class="top">
        <h2>Order Tracking</h2>
        <a href="shop.php">Back to Shop</a>
    </div>

    <?php if ($flash["msg"]): ?>
        <div class="flash <?php echo $flash["type"] === "ok" ? "ok" : "err"; ?>">
            <?php echo htmlspecialchars($flash["msg"]); ?>
        </div>
    <?php endif; ?>

    <?php if (!$orders): ?>
        <p class="empty">No orders yet.</p>
    <?php else: ?>
        <form method="post" class="bulk-cancel-form">
            <input type="hidden" name="action" id="bulkAction" value="cancel_selected">
            <input type="hidden" name="cancel_reason" id="bulkCancelReason">
            <p class="bulk-note">Orders are grouped. Uncheck groups you want to keep.</p>
            <div class="bulk-btns">
                <button type="submit" formnovalidate onclick="return submitBulkCancel('cancel_selected');">Cancel Selected</button>
                <button type="submit" formnovalidate onclick="return submitBulkCancel('cancel_all');">Cancel All</button>
            </div>
            <div class="order-list">
                <?php foreach ($groups as $g): ?>
                <?php
                    $base = $g["base"];
                    $gid = (string)$g["group_id"];
                    $fallback = "../assets/images/shop/default-product.svg";
                    $img = resolveOrderImage($base["name"], $base["image_url"]);

                    $allSameStatus = true;
                    $firstStatus = (string)($base["status"] ?? "");
                    $anyCancelable = false;
                    $groupSum = ["subtotal" => 0.0, "gst" => 0.0, "shipping" => 0.0, "discount" => 0.0, "total" => 0.0];
                    foreach ($g["orders"] as $go) {
                        if ((string)($go["status"] ?? "") !== $firstStatus) $allSameStatus = false;
                        if (canCancelOrder($go["status"])) $anyCancelable = true;
                        $a = parseInvoiceAmounts($go["tracking_note"], $go["total_amount"]);
                        $groupSum["subtotal"] += (float)$a["subtotal"];
                        $groupSum["gst"] += (float)$a["gst"];
                        $groupSum["shipping"] += (float)$a["shipping"];
                        $groupSum["discount"] += (float)$a["discount"];
                        $groupSum["total"] += (float)$a["total"];
                    }
                    $groupStatus = $allSameStatus ? $firstStatus : "Multiple";
                    ?>
                    <div class="order-card group-card">
                        <div class="sel">
                            <?php if ($anyCancelable): ?>
                                <input type="checkbox" class="group-check" data-group="<?php echo htmlspecialchars($gid); ?>" checked>
                                <span>Uncheck group</span>
                                <?php foreach ($g["orders"] as $go): ?>
                                    <?php if (canCancelOrder($go["status"])): ?>
                                        <input type="checkbox" class="order-check" data-group="<?php echo htmlspecialchars($gid); ?>" name="selected_ids[]" value="<?php echo (int)$go["id"]; ?>" checked style="display:none">
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="lock">Locked</span>
                            <?php endif; ?>
                        </div>
                        <div class="main">
                            <h3>Order: <?php echo htmlspecialchars($gid); ?></h3>
                            <p>Items: <?php echo (int)count($g["orders"]); ?> | Total: Rs. <?php echo number_format((float)$groupSum["total"], 2); ?></p>
                            <?php if (!empty($base["coupon_code"])): ?>
                                <p>Coupon: <?php echo htmlspecialchars((string)$base["coupon_code"]); ?></p>
                            <?php endif; ?>
                            <?php if (!empty($base["delivery_slot"])): ?>
                                <p>Slot: <?php echo htmlspecialchars((string)$base["delivery_slot"]); ?></p>
                            <?php endif; ?>
                            <?php if (!empty($base["customer_note"])): ?>
                                <p>Note: <?php echo htmlspecialchars((string)$base["customer_note"]); ?></p>
                            <?php endif; ?>
                            <?php if (!empty($base["refund_status"])): ?>
                                <p>Refund: <?php echo htmlspecialchars((string)$base["refund_status"]); ?></p>
                            <?php endif; ?>
                            <p>Payment: <?php echo htmlspecialchars(paymentLabel($base["payment_method"], $base["tracking_note"])); ?></p>
                            <?php if (!empty($base["payment_status"])): ?>
                                <p>Payment Status: <?php echo htmlspecialchars((string)$base["payment_status"]); ?></p>
                            <?php endif; ?>
                            <?php if (!empty($base["payment_ref"])): ?>
                                <p>Payment Ref: <?php echo htmlspecialchars((string)$base["payment_ref"]); ?></p>
                            <?php endif; ?>
                            <a class="invoice-link" href="invoice.php?id=<?php echo (int)$base['id']; ?>" target="_blank">Invoice</a>

                            <div class="items">
                                <?php foreach ($g["orders"] as $go): ?>
                                    <?php
                                        $canReturn = canRequestReturn($go["status"]);
                                        $itemImg = resolveOrderImage($go["name"], $go["image_url"]);
                                    ?>
                                    <div class="item-row">
                                        <img class="item-img" src="<?php echo htmlspecialchars($itemImg); ?>" onerror="this.onerror=null;this.src='<?php echo htmlspecialchars($fallback); ?>';" alt="<?php echo htmlspecialchars((string)$go["name"]); ?>">
                                        <div class="item-name"><?php echo htmlspecialchars((string)$go["name"]); ?></div>
                                        <div class="item-meta">Qty: <?php echo (int)$go["quantity"]; ?> | Amount: Rs. <?php echo number_format((float)$go["total_amount"], 2); ?></div>
                                        <div class="item-status">
                                            <span class="tag <?php echo statusClass($go["status"]); ?>"><?php echo htmlspecialchars((string)$go["status"]); ?></span>
                                        </div>
                                        <?php if ($canReturn): ?>
                                            <div class="return-form">
                                                <input type="text" id="return-reason-<?php echo (int)$go["id"]; ?>" maxlength="160" placeholder="Why are you returning this item?">
                                                <button type="button" onclick="submitReturnRequest(<?php echo (int)$go["id"]; ?>)">Request Return</button>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <p class="status-row">
                                <span>Current Status</span>
                                <span class="tag <?php echo statusClass($groupStatus); ?>"><?php echo htmlspecialchars($groupStatus); ?></span>
                            </p>
                            <?php if ($allSameStatus): ?>
                                <div class="fk-track-wrap">
                                    <div class="fk-track">
                                        <?php foreach (trackingSteps($groupStatus) as $step): ?>
                                            <div class="fk-step <?php echo htmlspecialchars($step["state"]); ?>">
                                                <div class="fk-dot"></div>
                                                <div class="fk-label"><?php echo htmlspecialchars($step["label"]); ?></div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                            <p class="note"><?php echo htmlspecialchars((string)($base["tracking_note"] ?: "Tracking will be updated soon.")); ?></p>
                            <p class="time">Ordered on <?php echo htmlspecialchars((string)$base["created_at"]); ?></p>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </form>
        <form id="returnForm" method="post" style="display:none">
            <input type="hidden" name="action" value="request_return">
            <input type="hidden" name="order_id" id="returnOrderId">
            <input type="hidden" name="return_reason" id="returnReason">
        </form>
    <?php endif; ?>
</div>

<style>
.order-wrap{padding:24px;background:#fff7ef}
.top{display:flex;justify-content:space-between;align-items:center}
.top a{text-decoration:none;background:#0f766e;color:#fff;padding:8px 10px;border-radius:8px}
.flash{padding:10px 12px;border-radius:8px;margin:12px 0}
.flash.ok{background:#dcfce7;color:#166534}
.flash.err{background:#fee2e2;color:#991b1b}
.bulk-note{margin:8px 0;color:#334155;font-weight:700}
.bulk-btns{display:flex;gap:8px;margin-bottom:10px}
.bulk-btns button{border:none;background:#b91c1c;color:#fff;padding:8px 10px;border-radius:8px;cursor:pointer}
.order-list{display:grid;gap:12px;margin-top:12px}
.order-card{background:#fff;border-radius:10px;padding:10px;display:grid;grid-template-columns:auto 130px 1fr;gap:12px}
.group-card{grid-template-columns:auto 1fr}
.sel{display:flex;flex-direction:column;gap:6px;align-items:flex-start;font-size:12px;color:#475569;padding-top:4px}
.lock{padding:2px 8px;background:#e2e8f0;border-radius:999px}
.order-card img{width:130px;height:95px;object-fit:cover;border-radius:8px}
.main h3{margin:0 0 4px}
.main p{margin:3px 0;color:#334155;font-size:13px}
.items{margin:8px 0 4px;display:grid;gap:8px}
.item-row{border:1px solid #e2e8f0;border-radius:10px;padding:8px;background:#f8fafc;display:grid;grid-template-columns:64px 1fr;gap:8px;align-items:start}
.item-img{width:64px;height:48px;object-fit:cover;border-radius:8px;border:1px solid #e2e8f0;background:#fff}
.item-name{font-weight:800;color:#0f172a;font-size:13px}
.item-meta{color:#334155;font-size:12px;margin-top:2px}
.item-status{margin-top:6px}
.status-row{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:6px}
.tag{padding:2px 8px;border-radius:999px;color:#fff;font-size:12px}
.tag.placed{background:#475569}
.tag.pack{background:#ea580c}
.tag.ship{background:#0369a1}
.tag.done{background:#15803d}
.tag.retreq{background:#8b5cf6}
.tag.returned{background:#a16207}
.tag.refunded{background:#16a34a}
.tag.cancel{background:#b91c1c}
.fk-track-wrap{margin:10px 0 8px;overflow-x:auto;padding-bottom:6px}
.fk-track{display:flex;align-items:flex-start;min-width:max-content}
.fk-step{position:relative;min-width:125px;padding-right:20px}
.fk-step:last-child{padding-right:0}
.fk-step::after{
  content:"";
  position:absolute;
  left:24px;
  top:7px;
  width:calc(100% - 24px);
  height:2px;
  background:#cbd5e1;
}
.fk-step:last-child::after{display:none}
.fk-dot{
  width:14px;
  height:14px;
  border-radius:50%;
  background:#cbd5e1;
  border:2px solid #cbd5e1;
}
.fk-label{
  margin-top:7px;
  font-size:12px;
  color:#64748b;
  line-height:1.3;
  padding-right:8px;
}
.fk-step.done .fk-dot{background:#22c55e;border-color:#22c55e}
.fk-step.current .fk-dot{background:#2874f0;border-color:#2874f0;box-shadow:0 0 0 3px rgba(40,116,240,.2)}
.fk-step.done::after{background:#22c55e}
.fk-step.current::after{background:linear-gradient(to right,#2874f0,#cbd5e1)}
.fk-step.done .fk-label{color:#166534;font-weight:700}
.fk-step.current .fk-label{color:#1d4ed8;font-weight:700}
.fk-step.pending .fk-label{color:#94a3b8}
.return-form{display:flex;gap:6px;flex-wrap:wrap;margin:8px 0}
.return-form input{padding:7px 8px;border:1px solid #cbd5e1;border-radius:8px;min-width:220px}
.return-form button{padding:7px 10px;border:none;border-radius:8px;background:#7c3aed;color:#fff;cursor:pointer}
.invoice-link{display:inline-block;margin:6px 0 2px;padding:7px 10px;border:none;border-radius:8px;background:#0f766e;color:#fff;cursor:pointer;font-size:12px;text-decoration:none}
.note{font-style:italic}
.time{color:#64748b}
@media (max-width:700px){
  .order-card{grid-template-columns:1fr}
  .order-card img{width:100%;height:180px}
}
</style>

<?php include "footer.php"; ?>

<script>
document.querySelectorAll(".group-check").forEach(el => {
    el.addEventListener("change", function () {
        const gid = el.getAttribute("data-group");
        document.querySelectorAll('.order-check[data-group="' + gid + '"]').forEach(chk => {
            chk.checked = el.checked;
        });
    });
});

function submitBulkCancel(action) {
    const reason = prompt("Enter cancel reason:");
    if (!reason) return false;
    document.getElementById("bulkAction").value = action;
    document.getElementById("bulkCancelReason").value = reason.trim();
    return confirm(action === "cancel_all" ? "Cancel ALL cancellable orders?" : "Cancel selected orders?");
}

function submitReturnRequest(orderId) {
    const input = document.getElementById("return-reason-" + orderId);
    const reason = (input ? input.value : "").trim();
    if (!reason) {
        alert("Enter return reason.");
        return;
    }
    document.getElementById("returnOrderId").value = String(orderId);
    document.getElementById("returnReason").value = reason;
    document.getElementById("returnForm").submit();
}
</script>
