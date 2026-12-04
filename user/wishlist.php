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
$userAddresses = getUserAddresses($conn, $userId);
$recentAddresses = getRecentOrderAddresses($conn, $userId, 5);
$deliverySlots = getActiveDeliverySlots($conn);

function setWishFlash(&$flash, $type, $msg) {
    $flash["type"] = $type;
    $flash["msg"] = $msg;
}

function inferCategoryByNameAndImageWish($name, $imageUrl, $fallback) {
    $n = strtolower((string)$name);
    $b = strtolower((string)basename((string)$imageUrl));

    if (strpos($b, "med") === 0 || preg_match('/\b(med|cough|syrup|spray|suspension|antibiotic|multivitamin)\b/', $n)) {
        return "Medicines";
    }
    if (preg_match('/\b(fish|goldfish|betta|tropical|wafers)\b/', $n) || strpos($b, "fish") !== false) {
        return "Fish Food";
    }
    if (strpos($b, "acess") !== false || preg_match('/\b(leash|collar|harness|carrier|bed|brush|litter|tree|basket|scratching|necklace)\b/', $n)) {
        return "Accessories";
    }
    if (strpos($b, "dogff") === 0 || preg_match('/\bdog\b/', $n)) {
        return "Dog Food";
    }
    if (strpos($b, "catff") === 0 || preg_match('/\bcat\b/', $n)) {
        return "Cat Food";
    }
    return (string)$fallback;
}

function productImageByNameWish($name) {
    static $map = null;
    if ($map === null) {
        $map = require __DIR__ . "/../config/product_images.php";
        if (!is_array($map)) $map = [];
    }
    return $map[$name] ?? "";
}

function uploadedWebpImageForNameWish($name) {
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

function resolveWishlistImage($name, $dbImage) {
    $local = productImageByNameWish((string)$name);
    if ($local !== "") {
        $p = realpath(__DIR__ . "/" . $local);
        if ($p && file_exists($p)) return $local;
    }
    $uploaded = uploadedWebpImageForNameWish($name);
    if ($uploaded !== "") return $uploaded;
    return "../assets/images/shop/dogff1.webp";
}

function normalizePaymentMethodWish($raw) {
    $m = strtolower(trim((string)$raw));
    if (in_array($m, ["cash", "upi"], true)) return $m;
    return "cash";
}

function buildPaymentNoteAndDbMethodWish($paymentMethod, $postData) {
    $method = normalizePaymentMethodWish($paymentMethod);
    if ($method === "cash") {
        return ["db_method" => "cash", "payment_note" => "Payment: Cash on Delivery.", "payment_ref" => ""];
    }

    $upiId = trim((string)($postData["upi_id"] ?? ""));
    if ($upiId !== "" && !preg_match('/^[a-zA-Z0-9._-]{2,}@[a-zA-Z]{2,}$/', $upiId)) {
        throw new Exception("Enter a valid UPI ID (or leave it blank).");
    }
    $upiRef = strtoupper(trim((string)($postData["upi_ref"] ?? "")));
    if (!preg_match('/^[A-Z0-9_-]{8,32}$/', $upiRef)) {
        throw new Exception("Enter a valid UPI reference/UTR (8-32 letters/numbers).");
    }
    $note = "Payment: UPI";
    if ($upiId !== "") $note .= " " . $upiId;
    $note .= ". UTR: " . $upiRef . ".";
    return ["db_method" => "upi", "payment_note" => $note, "payment_ref" => $upiRef];
}

function normalizeShippingAddressWish($raw) {
    $addr = trim((string)$raw);
    $addr = preg_replace('/\s+/', ' ', $addr);
    return (string)$addr;
}

function normalizeCustomerMobileWish($raw, $fallback = "") {
    $digits = preg_replace('/\D+/', '', (string)$raw);
    if ($digits === "") {
        $digits = preg_replace('/\D+/', '', (string)$fallback);
    }
    if ($digits === "") return "";

    if (preg_match('/^[6-9][0-9]{9}$/', $digits)) {
        return "+91" . $digits;
    }
    if (strlen($digits) >= 10 && strlen($digits) <= 15 && $digits[0] !== "0") {
        return "+" . $digits;
    }
    return "";
}

function ensureShopOrderAddressColumnWish($conn) {
    $res = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'shipping_address'");
    if ($res && $res->num_rows > 0) {
        return true;
    }
    return (bool)$conn->query("ALTER TABLE shop_orders ADD COLUMN shipping_address VARCHAR(255) NULL");
}

function ensureShopOrderExtraColumnsWish($conn) {
    $cols = [
        "delivery_slot" => "ALTER TABLE shop_orders ADD COLUMN delivery_slot VARCHAR(120) NULL",
        "customer_note" => "ALTER TABLE shop_orders ADD COLUMN customer_note VARCHAR(255) NULL",
        "coupon_code" => "ALTER TABLE shop_orders ADD COLUMN coupon_code VARCHAR(40) NULL",
        "customer_mobile" => "ALTER TABLE shop_orders ADD COLUMN customer_mobile VARCHAR(20) NULL",
        "payment_status" => "ALTER TABLE shop_orders ADD COLUMN payment_status VARCHAR(20) NULL DEFAULT 'Pending'",
        "payment_ref" => "ALTER TABLE shop_orders ADD COLUMN payment_ref VARCHAR(80) NULL",
        "order_group_id" => "ALTER TABLE shop_orders ADD COLUMN order_group_id VARCHAR(64) NULL"
    ];
    foreach ($cols as $col => $sql) {
        $res = $conn->query("SHOW COLUMNS FROM shop_orders LIKE '{$col}'");
        if (!$res || $res->num_rows === 0) {
            $conn->query($sql);
        }
    }

    // Ensure payment_method supports UPI if it's an ENUM.
    $pm = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'payment_method'");
    if ($pm && ($row = $pm->fetch_assoc())) {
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
}

function sendOrderEmailWish($toEmail, $subject, $html) {
    if (!$toEmail) return false;
    $mailPath = __DIR__ . "/../PHPMailer/src/PHPMailer.php";
    if (!file_exists($mailPath)) return false;
    require_once __DIR__ . "/../PHPMailer/src/PHPMailer.php";
    require_once __DIR__ . "/../PHPMailer/src/SMTP.php";
    require_once __DIR__ . "/../PHPMailer/src/Exception.php";
    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isMail();
        $mail->setFrom("no-reply@pawpal.local", "PawPal");
        $mail->addAddress($toEmail);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $html;
        $mail->send();
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function buildInvoiceHtmlWish($brand, $order) {
    $brandName = htmlspecialchars($brand["company_name"] ?? "PawPal Pet Shop");
    $brandAddr = htmlspecialchars($brand["company_address"] ?? "");
    $brandPhone = htmlspecialchars($brand["company_phone"] ?? "");
    $brandGstin = htmlspecialchars($brand["company_gstin"] ?? "");
    $name = htmlspecialchars((string)($order["product_name"] ?? ""));
    $qty = (int)($order["quantity"] ?? 1);
    $unit = number_format((float)($order["unit_price"] ?? 0), 2);
    $subtotal = number_format((float)($order["subtotal"] ?? 0), 2);
    $gst = number_format((float)($order["gst"] ?? 0), 2);
    $shipping = number_format((float)($order["shipping"] ?? 0), 2);
    $discount = number_format((float)($order["discount"] ?? 0), 2);
    $total = number_format((float)($order["total"] ?? 0), 2);
    $gstRate = number_format((float)($order["gst_rate"] ?? 0), 2);
    $orderId = (int)($order["order_id"] ?? 0);
    $date = htmlspecialchars((string)($order["created_at"] ?? ""));
    $payment = htmlspecialchars((string)($order["payment_method"] ?? ""));
    return "
<!doctype html>
<html><head><meta charset='utf-8'><title>Invoice #{$orderId}</title>
<style>
body{font-family:Arial,sans-serif;margin:24px;color:#0f172a}
.card{border:1px solid #e2e8f0;border-radius:10px;padding:16px}
.row{display:flex;justify-content:space-between;gap:10px}
.muted{color:#64748b;font-size:12px}
table{width:100%;border-collapse:collapse;margin-top:12px}
th,td{border-bottom:1px solid #e2e8f0;padding:8px;text-align:left;font-size:13px}
th{background:#f8fafc}
.totals{margin-top:10px;display:grid;gap:4px;font-size:13px}
.grand{font-weight:700;font-size:14px}
</style></head><body>
<div class='card'>
  <div class='row'>
    <div>
      <h2>PawPal Invoice</h2>
      <div class='muted'>Invoice #{$orderId}</div>
      <div class='muted'>Date: {$date}</div>
      <div class='muted'>Payment: {$payment}</div>
    </div>
    <div class='muted' style='text-align:right'>
      {$brandName}<br>{$brandAddr}<br>{$brandPhone}<br>{$brandGstin}
    </div>
  </div>
  <table>
    <thead><tr><th>Item</th><th>Qty</th><th>Unit</th><th>Line Total</th></tr></thead>
    <tbody><tr><td>{$name}</td><td>{$qty}</td><td>Rs. {$unit}</td><td>Rs. {$subtotal}</td></tr></tbody>
  </table>
  <div class='totals'>
    <div>Subtotal: Rs. {$subtotal}</div>
    <div>Tax (GST {$gstRate}%): Rs. {$gst}</div>
    <div>Shipping: Rs. {$shipping}</div>
    <div>Discount: Rs. {$discount}</div>
    <div class='grand'>Total: Rs. {$total}</div>
  </div>
</div>
</body></html>";
}

function buildGroupInvoiceHtmlWish($brand, $invoice) {
    $brandName = htmlspecialchars($brand["company_name"] ?? "PawPal Pet Shop");
    $brandAddr = htmlspecialchars($brand["company_address"] ?? "");
    $brandPhone = htmlspecialchars($brand["company_phone"] ?? "");
    $brandGstin = htmlspecialchars($brand["company_gstin"] ?? "");

    $groupId = htmlspecialchars((string)($invoice["group_id"] ?? ""));
    $date = htmlspecialchars((string)($invoice["created_at"] ?? ""));
    $payment = htmlspecialchars((string)($invoice["payment_method"] ?? ""));
    $shipTo = htmlspecialchars((string)($invoice["shipping_address"] ?? ""));

    $items = $invoice["items"] ?? [];
    if (!is_array($items)) $items = [];

    $subtotal = number_format((float)($invoice["subtotal"] ?? 0), 2);
    $gst = number_format((float)($invoice["gst"] ?? 0), 2);
    $shipping = number_format((float)($invoice["shipping"] ?? 0), 2);
    $discount = number_format((float)($invoice["discount"] ?? 0), 2);
    $total = number_format((float)($invoice["total"] ?? 0), 2);
    $gstRate = number_format((float)($invoice["gst_rate"] ?? 0), 2);

    $rowsHtml = "";
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $name = htmlspecialchars((string)($it["product_name"] ?? ""));
        $qty = (int)($it["qty"] ?? 0);
        if ($qty < 1) $qty = 1;
        $unit = number_format((float)($it["unit_price"] ?? 0), 2);
        $line = number_format((float)($it["subtotal"] ?? 0), 2);
        $rowsHtml .= "<tr><td>{$name}</td><td>{$qty}</td><td>Rs. {$unit}</td><td>Rs. {$line}</td></tr>";
    }

    return "
<!doctype html>
<html><head><meta charset='utf-8'><title>Invoice #{$groupId}</title>
<style>
body{font-family:Arial,sans-serif;margin:24px;color:#0f172a;background:#f8fafc}
.card{border:1px solid #e2e8f0;border-radius:10px;padding:16px;background:#fff}
.row{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap}
.muted{color:#64748b;font-size:12px}
table{width:100%;border-collapse:collapse;margin-top:12px}
th,td{border-bottom:1px solid #e2e8f0;padding:8px;text-align:left;font-size:13px;vertical-align:top}
th{background:#f8fafc}
.totals{margin-top:10px;display:grid;gap:4px;font-size:13px}
.grand{font-weight:700;font-size:14px}
</style></head><body>
<div class='card'>
  <div class='row'>
    <div>
      <h2>PawPal Invoice</h2>
      <div class='muted'>Invoice #{$groupId}</div>
      <div class='muted'>Date: {$date}</div>
      <div class='muted'>Payment: {$payment}</div>
    </div>
    <div class='muted' style='text-align:right'>
      {$brandName}<br>{$brandAddr}<br>{$brandPhone}<br>{$brandGstin}
    </div>
  </div>
  " . ($shipTo !== "" ? "<div class='muted' style='margin-top:10px'><strong>Ship To:</strong> {$shipTo}</div>" : "") . "
  <table>
    <thead><tr><th>Item</th><th>Qty</th><th>Unit</th><th>Line Total</th></tr></thead>
    <tbody>{$rowsHtml}</tbody>
  </table>
  <div class='totals'>
    <div>Subtotal: Rs. {$subtotal}</div>
    <div>Tax (GST {$gstRate}%): Rs. {$gst}</div>
    <div>Shipping: Rs. {$shipping}</div>
    <div>Discount: Rs. {$discount}</div>
    <div class='grand'>Total: Rs. {$total}</div>
  </div>
</div>
</body></html>";
}

function ordersPaymentSupportsUpiWish($conn) {
    static $supportsUpi = null;
    if ($supportsUpi !== null) return $supportsUpi;
    $supportsUpi = false;
    $res = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'payment_method'");
    if ($res && ($row = $res->fetch_assoc())) {
        $type = strtolower((string)($row["Type"] ?? ""));
        $supportsUpi = strpos($type, "'upi'") !== false;
    }
    return $supportsUpi;
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && $userId > 0) {
    $action = $_POST["action"] ?? "";
    $wishlistId = (int)($_POST["wishlist_id"] ?? 0);
    if (isset($_POST["remove_id"])) {
        $action = "remove_wishlist";
        $wishlistId = (int)$_POST["remove_id"];
    }

    if ($action === "order_selected") {
        $selectedIds = $_POST["selected_ids"] ?? [];
        $qtyMap = $_POST["qty"] ?? [];
        $paymentInfo = buildPaymentNoteAndDbMethodWish($_POST["payment_method"] ?? "cash", $_POST);
        $shippingAddress = normalizeShippingAddressWish($_POST["shipping_address"] ?? "");
        $customerMobile = normalizeCustomerMobileWish($_POST["customer_mobile"] ?? "", $_SESSION["user"]["mobile_no"] ?? "");
        $addressLabel = trim((string)($_POST["address_label"] ?? "Address"));
        $saveAddress = isset($_POST["save_address"]) ? 1 : 0;
        $makeDefault = isset($_POST["make_default"]) ? 1 : 0;
        $selectedSlot = trim((string)($_POST["delivery_slot"] ?? ""));
        $customerNote = trim((string)($_POST["customer_note"] ?? ""));
        $couponCode = strtoupper(trim((string)($_POST["coupon_code"] ?? "")));
        if (strlen($shippingAddress) < 10 || strlen($shippingAddress) > 255) {
            setWishFlash($flash, "err", "Enter a valid shipping address (10-255 chars).");
            $_SESSION["wishlist_flash"] = $flash;
            header("Location: " . $_SERVER["REQUEST_URI"]);
            exit;
        }
        if ($customerMobile === "") {
            setWishFlash($flash, "err", "Enter a valid mobile number.");
            $_SESSION["wishlist_flash"] = $flash;
            header("Location: " . $_SERVER["REQUEST_URI"]);
            exit;
        }
        if (!ensureShopOrderAddressColumnWish($conn)) {
            setWishFlash($flash, "err", "Unable to save shipping address right now.");
            $_SESSION["wishlist_flash"] = $flash;
            header("Location: " . $_SERVER["REQUEST_URI"]);
            exit;
        }
        ensureShopOrderExtraColumnsWish($conn);
        $payment = $paymentInfo["db_method"];
        if ($payment === "upi" && !ordersPaymentSupportsUpiWish($conn)) {
            $payment = "cash";
            $paymentInfo = ["db_method" => "cash", "payment_note" => "Payment: Cash on Delivery.", "payment_ref" => ""];
        }
        $paymentStatus = "Pending";
        $paymentRef = (string)($paymentInfo["payment_ref"] ?? "");
        $orderGroupId = "WL-" . date("YmdHis") . "-" . $userId . "-" . rand(1000, 9999);
        if (!is_array($selectedIds) || count($selectedIds) < 1) {
            setWishFlash($flash, "err", "Select at least one product to order.");
            $_SESSION["wishlist_flash"] = $flash;
            header("Location: " . $_SERVER["REQUEST_URI"]);
            exit;
        }

        mysqli_begin_transaction($conn);
        try {
            $items = [];
            $subtotalAll = 0.0;
            foreach ($selectedIds as $sidRaw) {
                $sid = (int)$sidRaw;
                if ($sid < 1) {
                    continue;
                }
                $desiredQty = max(1, (int)($qtyMap[$sid] ?? 1));
                $w = $conn->prepare("
                    SELECT w.id, w.product_id, w.quantity, p.price, p.name
                    FROM wishlists w
                    INNER JOIN shop_products p ON p.id = w.product_id
                    WHERE w.id = ? AND w.user_id = ?
                    FOR UPDATE
                ");
                $w->bind_param("ii", $sid, $userId);
                $w->execute();
                $item = $w->get_result()->fetch_assoc();
                if (!$item) {
                    continue;
                }
                $wishQty = (int)$item["quantity"];
                if ($wishQty < 1) $wishQty = 1;

                if ($desiredQty !== $wishQty) {
                    $pid = (int)$item["product_id"];
                    $delta = $desiredQty - $wishQty;

                    $p = $conn->prepare("SELECT stock FROM shop_products WHERE id = ? FOR UPDATE");
                    $p->bind_param("i", $pid);
                    $p->execute();
                    $prod = $p->get_result()->fetch_assoc();
                    $stock = (int)($prod["stock"] ?? 0);

                    if ($delta > 0) {
                        if ($stock < $delta) {
                            throw new Exception("Not enough stock to increase quantity.");
                        }
                        $u1 = $conn->prepare("UPDATE shop_products SET stock = stock - ? WHERE id = ?");
                        $u1->bind_param("ii", $delta, $pid);
                        $u1->execute();
                    } else {
                        $restore = abs($delta);
                        $u2 = $conn->prepare("UPDATE shop_products SET stock = stock + ? WHERE id = ?");
                        $u2->bind_param("ii", $restore, $pid);
                        $u2->execute();
                    }

                    $u = $conn->prepare("UPDATE wishlists SET quantity = ? WHERE id = ? AND user_id = ?");
                    $u->bind_param("iii", $desiredQty, $sid, $userId);
                    $u->execute();
                    $wishQty = $desiredQty;
                }

                $qty = $wishQty;
                $lineSubtotal = (float)$item["price"] * $qty;
                $subtotalAll += $lineSubtotal;
                $items[] = [
                    "sid" => $sid,
                    "product_id" => (int)$item["product_id"],
                    "product_name" => (string)($item["name"] ?? ""),
                    "price" => (float)$item["price"],
                    "qty" => $qty,
                    "subtotal" => $lineSubtotal
                ];
            }

            if (count($items) < 1) {
                throw new Exception("No valid selected products to order.");
            }

            $groupId = "WL-" . date("YmdHis") . "-" . $userId;
            $coupon = null;
            if ($couponCode !== "") {
                $c = findActiveCoupon($conn, $couponCode);
                if ($c && $subtotalAll >= (float)$c["min_subtotal"]) {
                    $coupon = $c;
                } else {
                    $couponCode = "";
                }
            }
            $orderTotals = computeShopTotals($subtotalAll, $shopSettings, $coupon);
            $gstRate = (float)$orderTotals["gst_rate"];
            $gstTotal = (float)$orderTotals["gst_amount"];
            $shippingTotal = (float)$orderTotals["shipping"];
            $discountTotal = (float)$orderTotals["discount"];
            $grandTotalAll = (float)$orderTotals["total"];

            $sumGst = 0.0;
        $sumShip = 0.0;
        $sumDisc = 0.0;
        $sumTotal = 0.0;
        $lastIndex = count($items) - 1;

        $groupInvoiceHtml = buildGroupInvoiceHtmlWish($shopSettings, [
            "group_id" => $orderGroupId,
            "created_at" => date("Y-m-d H:i:s"),
            "payment_method" => strtoupper($payment),
            "shipping_address" => $shippingAddress,
            "items" => array_map(function ($it) {
                return [
                    "product_name" => (string)($it["product_name"] ?? ""),
                    "qty" => (int)($it["qty"] ?? 1),
                    "unit_price" => (float)($it["price"] ?? 0),
                    "subtotal" => (float)($it["subtotal"] ?? 0),
                ];
            }, $items),
            "subtotal" => (float)$subtotalAll,
            "gst" => (float)$gstTotal,
            "shipping" => (float)$shippingTotal,
            "discount" => (float)$discountTotal,
            "total" => (float)$grandTotalAll,
            "gst_rate" => (float)$gstRate,
        ]);

            foreach ($items as $i => $it) {
                $ratio = $subtotalAll > 0 ? ($it["subtotal"] / $subtotalAll) : 0.0;
                if ($i < $lastIndex) {
                    $gst = round($gstTotal * $ratio, 2);
                    $ship = round($shippingTotal * $ratio, 2);
                    $disc = round($discountTotal * $ratio, 2);
                    $total = round($it["subtotal"] + $gst + $ship - $disc, 2);
                    $sumGst += $gst;
                    $sumShip += $ship;
                    $sumDisc += $disc;
                    $sumTotal += $total;
                } else {
                    $gst = round($gstTotal - $sumGst, 2);
                    $ship = round($shippingTotal - $sumShip, 2);
                    $disc = round($discountTotal - $sumDisc, 2);
                    $total = round($grandTotalAll - $sumTotal, 2);
                }
                if ($total < 0) $total = 0.0;

                $status = "Ordered";
                $note = "Order created from wishlist. Group: " . $orderGroupId . ". Awaiting packing. " . $paymentInfo["payment_note"];
                $note .= " | Subtotal: Rs. " . number_format($it["subtotal"], 2)
                    . " | Tax (GST " . number_format($gstRate, 2) . "%): Rs. " . number_format($gst, 2)
                    . " | Shipping: Rs. " . number_format($ship, 2)
                    . " | Discount: Rs. " . number_format($disc, 2)
                    . " | Total: Rs. " . number_format($total, 2);
                if ($couponCode !== "") {
                    $note .= " | Coupon: " . $couponCode;
                }
                if ($selectedSlot !== "") {
                    $note .= " | Slot: " . $selectedSlot;
                }
                if ($customerNote !== "") {
                    $note .= " | Note: " . $customerNote;
                }

                $o = $conn->prepare("
                    INSERT INTO shop_orders (user_id, product_id, quantity, total_amount, payment_method, payment_status, payment_ref, order_group_id, status, tracking_note, shipping_address, customer_mobile, delivery_slot, customer_note, coupon_code)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $o->bind_param("iiidsssssssssss", $userId, $it["product_id"], $it["qty"], $total, $payment, $paymentStatus, $paymentRef, $orderGroupId, $status, $note, $shippingAddress, $customerMobile, $selectedSlot, $customerNote, $couponCode);
                $o->execute();
                $orderId = $conn->insert_id;

                $d = $conn->prepare("DELETE FROM wishlists WHERE id = ? AND user_id = ?");
                $d->bind_param("ii", $it["sid"], $userId);
                $d->execute();
            }

            mysqli_commit($conn);
            $userEmail = (string)($_SESSION["user"]["email"] ?? "");
            sendOrderEmailWish($userEmail, "Your PawPal Invoice #{$orderGroupId}", $groupInvoiceHtml);
            if ($coupon && isset($coupon["id"])) {
                incrementCouponUsage($conn, (int)$coupon["id"]);
            }
            if ($saveAddress) {
                addUserAddress($conn, $userId, $addressLabel ?: "Address", $shippingAddress, (bool)$makeDefault);
            }
            setWishFlash($flash, "ok", "Order placed for selected products.");
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            setWishFlash($flash, "err", $e->getMessage());
        }
    }

    if ($action === "remove_wishlist") {
        mysqli_begin_transaction($conn);
        try {
            $w = $conn->prepare("SELECT product_id, quantity FROM wishlists WHERE id = ? AND user_id = ? FOR UPDATE");
            $w->bind_param("ii", $wishlistId, $userId);
            $w->execute();
            $item = $w->get_result()->fetch_assoc();
            if ($item) {
                $restore = $conn->prepare("UPDATE shop_products SET stock = stock + ? WHERE id = ?");
                $qty = (int)$item["quantity"];
                $pid = (int)$item["product_id"];
                $restore->bind_param("ii", $qty, $pid);
                $restore->execute();

                $d = $conn->prepare("DELETE FROM wishlists WHERE id = ? AND user_id = ?");
                $d->bind_param("ii", $wishlistId, $userId);
                $d->execute();
                setWishFlash($flash, "ok", "Wishlist item removed and stock restored.");
            }
            mysqli_commit($conn);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            setWishFlash($flash, "err", "Unable to remove item right now.");
        }
    }

    $_SESSION["wishlist_flash"] = $flash;
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_SESSION["wishlist_flash"])) {
    $flash = $_SESSION["wishlist_flash"];
    unset($_SESSION["wishlist_flash"]);
}

include "header.php";

$rows = [];
$total = 0.0;
$stmt = $conn->prepare("
    SELECT w.id, w.quantity, w.created_at, p.name, p.category, p.price, p.image_url, p.description
    FROM wishlists w
    INNER JOIN shop_products p ON p.id = w.product_id
    WHERE w.user_id = ?
    ORDER BY w.created_at DESC
");
$stmt->bind_param("i", $userId);
$stmt->execute();
$res = $stmt->get_result();
while ($r = $res->fetch_assoc()) {
    $rows[] = $r;
    $total += ((float)$r["price"] * (int)$r["quantity"]);
}

$activeCouponsWish = [];
ensureShopCouponsTable($conn);
$cq = $conn->query("SELECT code, type, value, min_subtotal, max_uses, used_count, expires_at FROM shop_coupons WHERE is_active = 1");
if ($cq) {
    while ($c = $cq->fetch_assoc()) {
        $activeCouponsWish[] = $c;
    }
}
?>

<div class="wishlist-wrap">
    <div class="top">
        <h2>Wishlist</h2>
        <div class="top-links">
            <a href="shop.php">Back to Shop</a>
            <a href="orders.php">Track Orders</a>
        </div>
    </div>

    <?php if ($flash["msg"]): ?>
        <div class="flash <?php echo $flash["type"] === "ok" ? "ok" : "err"; ?>">
            <?php echo htmlspecialchars($flash["msg"]); ?>
        </div>
    <?php endif; ?>

    <?php if (!$rows): ?>
        <p class="empty">No items in wishlist.</p>
    <?php else: ?>
        <form method="post" class="bulk-order-form">
            <input type="hidden" name="action" value="order_selected">
            <div class="bulk-top">Items are selected by default. Uncheck items you do not want to order.</div>
            <div class="list">
                <?php foreach ($rows as $item): ?>
                <?php
                $wid = (int)$item["id"];
                $unitPrice = (float)$item["price"];
                $img = resolveWishlistImage($item["name"], $item["image_url"]);
                $catDisplay = inferCategoryByNameAndImageWish($item["name"], $img, $item["category"]);
                ?>
                <div class="row">
                    <div class="select-col">
                        <input type="checkbox" name="selected_ids[]" value="<?php echo $wid; ?>" class="order-check" data-price="<?php echo htmlspecialchars((string)$unitPrice); ?>" data-qty-id="qty-<?php echo $wid; ?>" checked>
                        <span>Uncheck to skip</span>
                    </div>
                        <img src="<?php echo htmlspecialchars($img); ?>" onerror="this.onerror=null;this.src='../assets/images/shop/dogff1.webp';" alt="<?php echo htmlspecialchars($item["name"]); ?>">
                    <div class="info">
                        <h3><?php echo htmlspecialchars($item["name"]); ?></h3>
                        <p><?php echo htmlspecialchars($catDisplay); ?></p>
                        <p><?php echo htmlspecialchars($item["description"]); ?></p>
                        <p>Unit Price: Rs. <?php echo number_format($unitPrice, 2); ?></p>
                    </div>
                        <div class="amount">
                            Rs. <?php echo number_format($unitPrice * (int)$item["quantity"], 2); ?>
                        </div>
                        <div class="actions">
                            <label>Quantity</label>
                            <input id="qty-<?php echo $wid; ?>" type="number" name="qty[<?php echo $wid; ?>]" min="1" value="<?php echo (int)$item["quantity"]; ?>">
                            <button type="submit" class="remove-btn" name="remove_id" value="<?php echo $wid; ?>" title="Delete from wishlist" onclick="return confirm('Remove this item from wishlist?');" formnovalidate>&#128465;</button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="bulk-actions">
                <label>Payment Method</label>
                <select name="payment_method" id="wishPaymentMethod" required>
                    <option value="cash">Cash</option>
                    <option value="upi">UPI</option>
                </select>
                <div id="wishUpiFields" class="pay-fields" style="display:none">
                    <input type="text" name="upi_id" placeholder="yourname@bank">
                    <input type="text" name="upi_ref" placeholder="UPI Reference / UTR (e.g. 1234ABC7890)" maxlength="32">
                </div>
                <select id="wishSavedAddress">
                    <option value="">Select saved address</option>
                    <?php foreach ($userAddresses as $addr): ?>
                        <option value="<?php echo htmlspecialchars($addr["address"]); ?>">
                            <?php echo htmlspecialchars($addr["label"]); ?><?php echo (int)$addr["is_default"] === 1 ? " (Default)" : ""; ?> - <?php echo htmlspecialchars($addr["address"]); ?>
                        </option>
                    <?php endforeach; ?>
                    <?php if (!$userAddresses && $recentAddresses): ?>
                        <?php foreach ($recentAddresses as $raddr): ?>
                            <option value="<?php echo htmlspecialchars($raddr); ?>">Recent address - <?php echo htmlspecialchars($raddr); ?></option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>
                <input type="text" name="customer_mobile" maxlength="20" placeholder="Mobile number" value="<?php echo htmlspecialchars((string)($_SESSION['user']['mobile_no'] ?? '')); ?>" required>
                <textarea name="shipping_address" id="wishAddress" rows="3" maxlength="255" placeholder="Shipping Address (House/Street/Area/City/State/Pincode)" required></textarea>
                <div class="addr-save">
                    <input type="text" name="address_label" placeholder="Address label (Home/Office)">
                    <label><input type="checkbox" name="save_address"> Save address</label>
                    <label><input type="checkbox" name="make_default"> Make default</label>
                </div>
                <label>Delivery Slot</label>
                <select name="delivery_slot">
                    <option value="">Select delivery slot</option>
                    <?php foreach ($deliverySlots as $s): ?>
                        <?php
                            $slotText = $s["slot_label"];
                            if (!empty($s["slot_date"])) $slotText .= " (" . $s["slot_date"] . ")";
                            if (!empty($s["start_time"]) && !empty($s["end_time"])) $slotText .= " " . $s["start_time"] . "-" . $s["end_time"];
                        ?>
                        <option value="<?php echo htmlspecialchars($slotText); ?>"><?php echo htmlspecialchars($slotText); ?></option>
                    <?php endforeach; ?>
                </select>
                <label>Order Note</label>
                <textarea name="customer_note" rows="2" maxlength="255" placeholder="Any special instructions?"></textarea>
                <label>Coupon Code</label>
                <input type="text" name="coupon_code" id="wishCoupon" placeholder="Enter coupon code">
                <div class="coupon-box">
                    <div class="coupon-title">Available Coupons</div>
                    <div class="coupon-actions">
                        <button type="button" class="coupon-best" onclick="applyBestWishCoupon()">Apply Best Coupon</button>
                    </div>
                    <?php if (!empty($activeCouponsWish)): ?>
                        <div class="coupon-list">
                            <?php foreach ($activeCouponsWish as $c): ?>
                                <?php
                                    $code = strtoupper((string)($c["code"] ?? ""));
                                    $type = strtolower((string)($c["type"] ?? "flat"));
                                    $value = (float)($c["value"] ?? 0);
                                    $min = (float)($c["min_subtotal"] ?? 0);
                                    $exp = (string)($c["expires_at"] ?? "");
                                    $label = $type === "percent" ? (rtrim(rtrim(number_format($value, 2), "0"), ".") . "% off") : ("Rs. " . rtrim(rtrim(number_format($value, 2), "0"), ".") . " off");
                                    $meta = [];
                                    if ($min > 0) $meta[] = "Min Rs. " . rtrim(rtrim(number_format($min, 2), "0"), ".");
                                    if ($exp !== "") $meta[] = "Exp " . $exp;
                                ?>
                                <?php if ($code !== ""): ?>
                                    <button type="button" class="coupon-chip" data-code="<?php echo htmlspecialchars($code); ?>" onclick="applyWishCoupon(<?php echo json_encode($code); ?>)">
                                        <span class="c-code"><?php echo htmlspecialchars($code); ?></span>
                                        <span class="c-meta"><?php echo htmlspecialchars($label . (count($meta) ? " • " . implode(" • ", $meta) : "")); ?></span>
                                    </button>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="coupon-none">No active coupons right now.</div>
                    <?php endif; ?>
                </div>
                <div class="selected-breakdown">
                    <div id="selectedGstLabel">Tax (GST 18%): Rs. <span id="selectedGst">0.00</span></div>
                    <div>Shipping (per order): Rs. <span id="selectedShipping">0.00</span></div>
                    <div>Discount: Rs. <span id="selectedDiscount">0.00</span></div>
                    <div class="grand">Total: Rs. <span id="selectedTotal">0.00</span></div>
                </div>
                <div class="bulk-actions-row">
                    <button type="submit" class="order-selected-btn">Order Selected Items</button>
                </div>
            </div>
        </form>
        <!-- Summary removed: only one total shown (selected total with breakdown). -->
    <?php endif; ?>
</div>

<script>
const shopSettings = <?php echo json_encode($shopSettings, JSON_UNESCAPED_UNICODE); ?>;
const coupons = <?php echo json_encode($activeCouponsWish, JSON_UNESCAPED_UNICODE); ?>;
function applyWishCoupon(code) {
    const el = document.getElementById("wishCoupon");
    if (el) el.value = String(code || "").trim().toUpperCase();
    updateSelectedTotal();
}
function couponDiscountForSubtotal(subtotal, c) {
    const type = String(c.type || "").toLowerCase();
    const value = Number(c.value || 0);
    if (!(value > 0)) return 0;
    if (type === "percent") return subtotal * (value / 100.0);
    return Math.min(value, subtotal);
}
function bestCouponCodeForSubtotal(subtotal) {
    if (!(subtotal > 0)) return "";
    let bestCode = "";
    let bestDiscount = 0;
    coupons.forEach(c => {
        const code = String(c.code || "").toUpperCase();
        if (!code) return;
        const minSubtotal = Number(c.min_subtotal || 0);
        const maxUses = Number(c.max_uses || 0);
        const used = Number(c.used_count || 0);
        const exp = c.expires_at ? Date.parse(c.expires_at) : null;
        const notExpired = !exp || exp >= Date.now();
        const notUsedUp = maxUses === 0 || used < maxUses;
        if (subtotal < minSubtotal || !notExpired || !notUsedUp) return;
        const d = Math.min(subtotal, couponDiscountForSubtotal(subtotal, c));
        if (d > bestDiscount) {
            bestDiscount = d;
            bestCode = code;
        }
    });
    return bestCode;
}
function applyBestWishCoupon() {
    let subtotal = 0;
    document.querySelectorAll(".order-check").forEach(chk => {
        if (!chk.checked) return;
        const price = parseFloat(chk.getAttribute("data-price")) || 0;
        const qtyInput = document.getElementById(chk.getAttribute("data-qty-id"));
        const qty = qtyInput ? Math.max(1, parseInt(qtyInput.value || "1", 10)) : 1;
        subtotal += price * qty;
    });
    const code = bestCouponCodeForSubtotal(subtotal);
    if (!code) {
        alert("No valid coupons for this order.");
        return;
    }
    applyWishCoupon(code);
}
function highlightWishCoupons(code) {
    const c = String(code || "").trim().toUpperCase();
    document.querySelectorAll(".coupon-chip[data-code]").forEach(btn => {
        const b = String(btn.getAttribute("data-code") || "").trim().toUpperCase();
        btn.classList.toggle("active", c !== "" && b === c);
    });
}
function updateSelectedTotal() {
    let subtotal = 0;
    document.querySelectorAll(".order-check").forEach(chk => {
        if (!chk.checked) return;
        const price = parseFloat(chk.getAttribute("data-price")) || 0;
        const qtyInput = document.getElementById(chk.getAttribute("data-qty-id"));
        const qty = qtyInput ? Math.max(1, parseInt(qtyInput.value || "1", 10)) : 1;
        subtotal += price * qty;
    });
    const gstRate = Math.max(0, Number(shopSettings.gst_rate || 0));
    const shipping = subtotal > 0 ? Math.max(0, Number(shopSettings.shipping_fee || 0)) : 0.0;
    const discountType = String(shopSettings.discount_type || "none").toLowerCase();
    const discountValue = Math.max(0, Number(shopSettings.discount_value || 0));
    const gstTotal = subtotal * (gstRate / 100.0);
    let discountTotal = 0.0;
    if (discountType === "flat") {
        discountTotal = Math.min(discountValue, subtotal);
    } else if (discountType === "percent") {
        discountTotal = subtotal * (discountValue / 100.0);
    }
    const couponInput = (document.getElementById("wishCoupon").value || "").trim().toUpperCase();
    if (couponInput) {
        const c = coupons.find(x => String(x.code).toUpperCase() === couponInput);
        if (c) {
            const minSubtotal = Number(c.min_subtotal || 0);
            const maxUses = Number(c.max_uses || 0);
            const used = Number(c.used_count || 0);
            const exp = c.expires_at ? Date.parse(c.expires_at) : null;
            const notExpired = !exp || exp >= Date.now();
            const notUsedUp = maxUses === 0 || used < maxUses;
            if (subtotal >= minSubtotal && notExpired && notUsedUp) {
                if (String(c.type).toLowerCase() === "flat") discountTotal += Math.min(Number(c.value || 0), subtotal);
                if (String(c.type).toLowerCase() === "percent") discountTotal += subtotal * (Number(c.value || 0) / 100.0);
            }
        }
    }
    highlightWishCoupons(couponInput);
    let grandTotal = subtotal + gstTotal + shipping - discountTotal;
    if (grandTotal < 0) grandTotal = 0.0;

    const gstEl = document.getElementById("selectedGst");
    const shipEl = document.getElementById("selectedShipping");
    const discEl = document.getElementById("selectedDiscount");
    const totalEl = document.getElementById("selectedTotal");
    const gstLabel = document.getElementById("selectedGstLabel");
    if (gstLabel && gstLabel.firstChild) gstLabel.firstChild.textContent = "Tax (GST " + gstRate.toFixed(2) + "%): Rs. ";
    if (gstEl) gstEl.textContent = gstTotal.toFixed(2);
    if (shipEl) shipEl.textContent = shipping.toFixed(2);
    if (discEl) discEl.textContent = discountTotal.toFixed(2);
    if (totalEl) totalEl.textContent = grandTotal.toFixed(2);
}
document.querySelectorAll(".order-check").forEach(el => el.addEventListener("change", updateSelectedTotal));
document.querySelectorAll(".actions input[type='number']").forEach(el => el.addEventListener("input", updateSelectedTotal));
const wishCouponEl = document.getElementById("wishCoupon");
if (wishCouponEl) wishCouponEl.addEventListener("input", updateSelectedTotal);
updateSelectedTotal();

function toggleWishlistPaymentFields() {
    const paymentEl = document.getElementById("wishPaymentMethod");
    if (!paymentEl) return;
    const payment = (paymentEl.value || "cash").toLowerCase();
    const upi = document.getElementById("wishUpiFields");
    if (upi) upi.style.display = payment === "upi" ? "grid" : "none";
}
const wishPaymentEl = document.getElementById("wishPaymentMethod");
if (wishPaymentEl) {
    wishPaymentEl.addEventListener("change", toggleWishlistPaymentFields);
    toggleWishlistPaymentFields();
}

const wishlistOrderForm = document.querySelector(".bulk-order-form");
if (wishlistOrderForm) {
    wishlistOrderForm.addEventListener("submit", function (e) {
        const paymentEl = document.getElementById("wishPaymentMethod");
        const payment = ((paymentEl && paymentEl.value) || "cash").toLowerCase();
        if (payment === "cash") return;

        if (payment === "upi") {
            const upiEl = wishlistOrderForm.querySelector("input[name='upi_id']");
            const upiRefEl = wishlistOrderForm.querySelector("input[name='upi_ref']");
            const upiId = (upiEl ? upiEl.value : "").trim();
            const upiRef = ((upiRefEl ? upiRefEl.value : "") || "").trim().toUpperCase();
            const upiPattern = /^[a-zA-Z0-9._-]{2,}@[a-zA-Z]{2,}$/;
            const upiRefPattern = /^[A-Z0-9_-]{8,32}$/;
            if (upiId !== "" && !upiPattern.test(upiId)) {
                e.preventDefault();
                alert("Enter valid UPI ID (or leave it blank).");
                return;
            }
            if (!upiRefPattern.test(upiRef)) {
                e.preventDefault();
                alert("Enter valid UPI reference/UTR (8-32 letters/numbers).");
                return;
            }
            if (upiRefEl) upiRefEl.value = upiRef;
        }

        const addrEl = wishlistOrderForm.querySelector("textarea[name='shipping_address']");
        const addr = (addrEl ? addrEl.value : "").trim();
        if (addr.length < 10 || addr.length > 255) {
            e.preventDefault();
            alert("Enter a valid shipping address (10-255 chars).");
            return;
        }
    });
}

const wishSavedAddress = document.getElementById("wishSavedAddress");
if (wishSavedAddress) {
    wishSavedAddress.addEventListener("change", function () {
        const addr = wishSavedAddress.value || "";
        const addrEl = document.getElementById("wishAddress");
        if (addrEl && addr) addrEl.value = addr;
    });
}

</script>

<style>
.wishlist-wrap{padding:24px;background:#fff7ef}
.top{display:flex;justify-content:space-between;align-items:center;gap:10px}
.top-links{display:flex;gap:8px}
.top a{text-decoration:none;background:#0f766e;color:#fff;padding:8px 10px;border-radius:8px}
.flash{padding:10px 12px;border-radius:8px;margin:12px 0}
.flash.ok{background:#dcfce7;color:#166534}
.flash.err{background:#fee2e2;color:#991b1b}
.empty{margin-top:12px}
.list{display:grid;gap:12px;margin-top:12px}
.row{background:#fff;border-radius:10px;padding:10px;display:grid;grid-template-columns:auto 120px 1fr auto auto;gap:12px;align-items:start}
.select-col{display:flex;align-items:center;gap:6px;padding-top:6px}
.row img{width:120px;height:85px;object-fit:cover;border-radius:8px}
.info h3{margin:0 0 3px}
.info p{margin:2px 0;font-size:13px;color:#475569}
.amount{font-weight:700}
.actions{display:grid;gap:8px;min-width:180px}
.actions input{padding:8px;border:1px solid #cbd5e1;border-radius:8px}
.bulk-actions{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-top:12px}
.bulk-actions-row{display:flex;gap:8px;flex-wrap:wrap}
.bulk-actions select{padding:8px;border:1px solid #cbd5e1;border-radius:8px}
.pay-fields{display:grid;gap:6px}
.pay-fields input{padding:8px;border:1px solid #cbd5e1;border-radius:8px}
.bulk-actions textarea{min-width:280px;max-width:420px;padding:8px;border:1px solid #cbd5e1;border-radius:8px}
.bulk-actions input[type="text"]{padding:8px;border:1px solid #cbd5e1;border-radius:8px}
.split{display:grid;grid-template-columns:1fr 1fr;gap:6px}
.selected-breakdown{display:grid;gap:4px;font-size:13px;color:#334155}
.selected-breakdown .grand{font-weight:700;color:#111827}
.order-selected-btn{padding:9px 14px;border:none;border-radius:8px;background:#dc2626;color:#fff;cursor:pointer}
.order-selected-btn.alt{background:#0f766e}
.bulk-top{margin:6px 0;color:#334155;font-weight:700}
.remove-btn{padding:8px 12px;border:none;border-radius:8px;background:#475569;color:#fff;cursor:pointer;font-size:18px;line-height:1}
.summary{margin-top:12px;font-weight:700}
.addr-save{display:grid;gap:6px}
@media (max-width:900px){
  .row{grid-template-columns:1fr}
  .row img{width:100%;height:180px}
  .actions{min-width:0}
}
</style>

<?php include "footer.php"; ?>
