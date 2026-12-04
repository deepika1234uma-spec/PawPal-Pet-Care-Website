<?php
session_start();
if (!isset($_SESSION['user'])) {
    header("Location: ../index.php");
    exit;
}

include "../config/dp.php";
include "../config/shop_settings.php";

$userId = (int)($_SESSION["user"]["id"] ?? 0);
$userName = trim($_SESSION["user"]["name"] ?? "User");
$search = trim($_GET["q"] ?? "");
$category = trim($_GET["c"] ?? "");
$allowedCategories = ["Dog Food", "Cat Food", "Fish Food", "Accessories", "Medicines"];
if (!in_array($category, $allowedCategories, true)) {
    $category = "";
}
$flash = ["type" => "", "msg" => ""];
$orderedNow = false;
$shopSettings = getShopSettings($conn);
$userAddresses = getUserAddresses($conn, $userId);
$recentAddresses = getRecentOrderAddresses($conn, $userId, 5);
$deliverySlots = getActiveDeliverySlots($conn);
$photoCol = $conn->query("SHOW COLUMNS FROM product_reviews LIKE 'photo_url'");
if (!$photoCol || $photoCol->num_rows === 0) {
    $conn->query("ALTER TABLE product_reviews ADD COLUMN photo_url VARCHAR(255) NULL");
}

function setFlash(&$flash, $type, $msg) {
    $flash["type"] = $type;
    $flash["msg"] = $msg;
}

function fallbackImageByCategory($category) {
    $map = [
        "Dog Food" => "../assets/images/shop/dogff1.webp",
        "Cat Food" => "../assets/images/shop/catff1.webp",
        "Fish Food" => "../assets/images/shop/dogff1.webp",
        "Accessories" => "../assets/images/shop/dogacess1.webp",
        "Medicines" => "../assets/images/shop/med1.webp"
    ];
    return $map[$category] ?? "../assets/images/shop/dogff1.webp";
}

function inferCategoryByNameAndImage($name, $imageUrl, $fallback) {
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

function productImageByName($name) {
    static $map = null;
    if ($map === null) {
        $map = require __DIR__ . "/../config/product_images.php";
        if (!is_array($map)) $map = [];
    }
    return $map[$name] ?? "";
}

function displayNameByImage($imageUrl, $fallbackName) {
    static $byImage = null;
    if ($byImage === null) {
        $byImage = [];
        $map = require __DIR__ . "/../config/product_images.php";
        if (is_array($map)) {
            foreach ($map as $name => $path) {
                $base = strtolower((string)basename((string)$path));
                if ($base !== "") $byImage[$base] = $name;
            }
        }
    }
    $base = strtolower((string)basename((string)$imageUrl));
    if ($base !== "" && isset($byImage[$base])) return $byImage[$base];
    return (string)$fallbackName;
}

function uploadedWebpImageForName($name) {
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

function resolveProductImage($name, $dbImage, $category) {
    $localByName = productImageByName((string)$name);
    if ($localByName !== "") {
        $localPath = realpath(__DIR__ . "/" . $localByName);
        if ($localPath && file_exists($localPath)) return $localByName;
    }
    $uploaded = uploadedWebpImageForName($name);
    if ($uploaded !== "") return $uploaded;
    return fallbackImageByCategory($category);
}

function normalizePaymentMethod($raw) {
    $m = strtolower(trim((string)$raw));
    if (in_array($m, ["cash", "upi"], true)) return $m;
    return "cash";
}

function buildPaymentNoteAndDbMethod($paymentMethod, $postData) {
    $method = normalizePaymentMethod($paymentMethod);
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

function normalizeShippingAddress($raw) {
    $addr = trim((string)$raw);
    $addr = preg_replace('/\s+/', ' ', $addr);
    return (string)$addr;
}

function normalizeCustomerMobile($raw, $fallback = "") {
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

function ensureShopOrderAddressColumn($conn) {
    $res = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'shipping_address'");
    if ($res && $res->num_rows > 0) {
        return true;
    }
    return (bool)$conn->query("ALTER TABLE shop_orders ADD COLUMN shipping_address VARCHAR(255) NULL");
}

function ordersPaymentSupportsUpi($conn) {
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

function ensureShopOrderExtraColumns($conn) {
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

function sendOrderEmail($toEmail, $subject, $html) {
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

function buildInvoiceHtml($brand, $order) {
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

if ($_SERVER["REQUEST_METHOD"] === "POST" && $userId > 0) {
    $action = $_POST["action"] ?? "";
    $productId = (int)($_POST["product_id"] ?? 0);
    $qty = max(1, (int)($_POST["qty"] ?? 1));

    if ($action === "add_review") {
        $rating = (int)($_POST["rating"] ?? 0);
        $comment = trim($_POST["comment"] ?? "");
        $photoUrl = null;
        if ($productId <= 0 || $rating < 1 || $rating > 5 || $comment === "") {
            setFlash($flash, "error", "Please enter valid rating and comment.");
        } else {
            if (isset($_FILES["review_photo"]) && $_FILES["review_photo"]["error"] === UPLOAD_ERR_OK) {
                $tmp = $_FILES["review_photo"]["tmp_name"];
                $name = $_FILES["review_photo"]["name"];
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                $allowed = ["jpg","jpeg","png","webp"];
                if (in_array($ext, $allowed, true)) {
                    $dir = __DIR__ . "/../assets/images/reviews";
                    if (!is_dir($dir)) mkdir($dir, 0777, true);
                    $file = "review_" . time() . "_" . rand(1000,9999) . "." . $ext;
                    $dest = $dir . "/" . $file;
                    if (move_uploaded_file($tmp, $dest)) {
                        $photoUrl = "../assets/images/reviews/" . $file;
                    }
                }
            }
            $stmt = $conn->prepare("INSERT INTO product_reviews (product_id, user_id, user_name, rating, comment, photo_url) VALUES (?,?,?,?,?,?)");
            $stmt->bind_param("iiisss", $productId, $userId, $userName, $rating, $comment, $photoUrl);
            $stmt->execute();
            setFlash($flash, "ok", "Review added.");
        }
    }

    if ($action === "add_wishlist" || $action === "place_order") {
        mysqli_begin_transaction($conn);
        try {
            $p = $conn->prepare("SELECT id, name, price, stock FROM shop_products WHERE id = ? AND is_active = 1 FOR UPDATE");
            $p->bind_param("i", $productId);
            $p->execute();
            $product = $p->get_result()->fetch_assoc();

            if (!$product) {
                throw new Exception("Product not found.");
            }
            if ((int)$product["stock"] < $qty) {
                throw new Exception("Product not available in requested quantity.");
            }

            $u = $conn->prepare("UPDATE shop_products SET stock = stock - ? WHERE id = ?");
            $u->bind_param("ii", $qty, $productId);
            $u->execute();

            if ($action === "add_wishlist") {
                $w = $conn->prepare("
                    INSERT INTO wishlists (user_id, product_id, quantity)
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity)
                ");
                $w->bind_param("iii", $userId, $productId, $qty);
                $w->execute();
                setFlash($flash, "ok", "Added to wishlist. Stock updated.");
            } else {
                $paymentInfo = buildPaymentNoteAndDbMethod($_POST["payment_method"] ?? "cash", $_POST);
                $shippingAddress = normalizeShippingAddress($_POST["shipping_address"] ?? "");
                $customerMobile = normalizeCustomerMobile($_POST["customer_mobile"] ?? "", $_SESSION["user"]["mobile_no"] ?? "");
                $addressLabel = trim((string)($_POST["address_label"] ?? "Address"));
                $saveAddress = !empty($_POST["save_address"]) ? 1 : 0;
                $makeDefault = !empty($_POST["make_default"]) ? 1 : 0;
                $selectedSlot = trim((string)($_POST["delivery_slot"] ?? ""));
                $customerNote = trim((string)($_POST["customer_note"] ?? ""));
                $couponCode = strtoupper(trim((string)($_POST["coupon_code"] ?? "")));
                if (strlen($shippingAddress) < 10 || strlen($shippingAddress) > 255) {
                    throw new Exception("Enter a valid shipping address (10-255 chars).");
                }
                if ($customerMobile === "") {
                    throw new Exception("Enter a valid mobile number.");
                }
                if (!ensureShopOrderAddressColumn($conn)) {
                    throw new Exception("Unable to save shipping address right now.");
                }
                ensureShopOrderExtraColumns($conn);
                $payment = $paymentInfo["db_method"];
                if ($payment === "upi" && !ordersPaymentSupportsUpi($conn)) {
                    $payment = "cash";
                    $paymentInfo = ["db_method" => "cash", "payment_note" => "Payment: Cash on Delivery.", "payment_ref" => ""];
                }
                $paymentStatus = "Pending";
                $paymentRef = (string)($paymentInfo["payment_ref"] ?? "");
                $orderGroupId = "ORD-" . date("YmdHis") . "-" . $userId . "-" . rand(1000, 9999);
                $status = "Ordered";
                $note = "Order confirmed. Awaiting packing. " . $paymentInfo["payment_note"];
                $subtotal = (float)$product["price"] * $qty;
                $coupon = null;
                if ($couponCode !== "") {
                    $c = findActiveCoupon($conn, $couponCode);
                    if ($c && $subtotal >= (float)$c["min_subtotal"]) {
                        $coupon = $c;
                    } else {
                        $couponCode = "";
                    }
                }
                $totals = computeShopTotals($subtotal, $shopSettings, $coupon);
                $total = (float)$totals["total"];
                $note .= " | Subtotal: Rs. " . number_format($subtotal, 2)
                    . " | Tax (GST " . number_format((float)$totals["gst_rate"], 2) . "%): Rs. " . number_format((float)$totals["gst_amount"], 2)
                    . " | Shipping: Rs. " . number_format((float)$totals["shipping"], 2)
                    . " | Discount: Rs. " . number_format((float)$totals["discount"], 2)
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
                $o->bind_param("iiidsssssssssss", $userId, $productId, $qty, $total, $payment, $paymentStatus, $paymentRef, $orderGroupId, $status, $note, $shippingAddress, $customerMobile, $selectedSlot, $customerNote, $couponCode);
                $o->execute();
                $orderId = $conn->insert_id;
                if ($coupon && isset($coupon["id"])) {
                    incrementCouponUsage($conn, (int)$coupon["id"]);
                }
                if ($saveAddress) {
                    addUserAddress($conn, $userId, $addressLabel ?: "Address", $shippingAddress, (bool)$makeDefault);
                }
                $userEmail = (string)($_SESSION["user"]["email"] ?? "");
                $invoiceHtml = buildInvoiceHtml($shopSettings, [
                    "order_id" => $orderId,
                    "created_at" => date("Y-m-d H:i:s"),
                    "payment_method" => strtoupper($payment),
                    "product_name" => (string)$product["name"],
                    "quantity" => $qty,
                    "unit_price" => (float)$product["price"],
                    "subtotal" => $subtotal,
                    "gst" => (float)$totals["gst_amount"],
                    "shipping" => (float)$totals["shipping"],
                    "discount" => (float)$totals["discount"],
                    "total" => $total,
                    "gst_rate" => (float)$totals["gst_rate"]
                ]);
                sendOrderEmail($userEmail, "Your PawPal Invoice #{$orderId}", $invoiceHtml);
                setFlash($flash, "ok", "Order placed successfully.");
                $orderedNow = true;
            }

            mysqli_commit($conn);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            setFlash($flash, "error", $e->getMessage());
        }
    }

    $_SESSION["shop_flash"] = $flash;
    $_SESSION["shop_ordered_now"] = $orderedNow ? 1 : 0;
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_SESSION["shop_flash"])) {
    $flash = $_SESSION["shop_flash"];
    unset($_SESSION["shop_flash"]);
}
if (isset($_SESSION["shop_ordered_now"])) {
    $orderedNow = ((int)$_SESSION["shop_ordered_now"] === 1);
    unset($_SESSION["shop_ordered_now"]);
}

include "header.php";

$products = [];
$baseSql = "
    SELECT p.id, p.name, p.category, p.description, p.price, p.stock, p.image_url,
           COALESCE(AVG(r.rating), 0) AS avg_rating,
           COUNT(r.id) AS review_count
    FROM shop_products p
    LEFT JOIN product_reviews r ON r.product_id = p.id
    WHERE p.is_active = 1
";

if ($search !== "") {
    $productStmt = $conn->prepare($baseSql . "
        AND (p.name LIKE CONCAT('%', ?, '%') OR p.category LIKE CONCAT('%', ?, '%') OR p.description LIKE CONCAT('%', ?, '%'))
        GROUP BY p.id ORDER BY p.category, p.name
    ");
    $productStmt->bind_param("sss", $search, $search, $search);
} else {
    $productStmt = $conn->prepare($baseSql . " GROUP BY p.id ORDER BY p.category, p.name");
}

$productStmt->execute();
$q = $productStmt->get_result();
while ($row = $q->fetch_assoc()) {
    $imageUrl = resolveProductImage($row["name"], $row["image_url"], $row["category"]);
    $computedCategory = inferCategoryByNameAndImage($row["name"], $imageUrl, $row["category"]);
    if ($category !== "" && $computedCategory !== $category) {
        continue;
    }
    $row["category"] = $computedCategory;
    $row["_resolved_image"] = $imageUrl;
    $products[] = $row;
}

$reviewsByProduct = [];
$rv = $conn->query("SELECT product_id, user_name, rating, comment, created_at, photo_url FROM product_reviews ORDER BY created_at DESC");
while ($r = $rv->fetch_assoc()) {
    $pid = (int)$r["product_id"];
    if (!isset($reviewsByProduct[$pid])) {
        $reviewsByProduct[$pid] = [];
    }
    if (count($reviewsByProduct[$pid]) < 3) {
        $reviewsByProduct[$pid][] = $r;
    }
}

$wishlistCount = 0;
$wc = $conn->prepare("SELECT COUNT(*) AS c FROM wishlists WHERE user_id = ?");
$wc->bind_param("i", $userId);
$wc->execute();
$wishlistCount = (int)$wc->get_result()->fetch_assoc()["c"];

// Cart removed: wishlist acts as cart

$productsForJs = [];
foreach ($products as $pp) {
    $pid = (int)$pp["id"];
    $imgForName = $pp["_resolved_image"] ?? resolveProductImage($pp["name"], $pp["image_url"], $pp["category"]);
    $displayName = displayNameByImage($imgForName, $pp["name"]);
    $productsForJs[$pid] = [
        "name" => $displayName,
        "category" => $pp["category"],
        "description" => $pp["description"],
        "price" => (float)$pp["price"],
        "rating" => (float)$pp["avg_rating"],
        "review_count" => (int)$pp["review_count"],
        "reviews" => $reviewsByProduct[$pid] ?? []
    ];
}

$couponsForJs = [];
ensureShopCouponsTable($conn);
$cq = $conn->query("SELECT code, type, value, min_subtotal, max_uses, used_count, expires_at FROM shop_coupons WHERE is_active = 1");
if ($cq) {
    while ($c = $cq->fetch_assoc()) {
        $couponsForJs[] = $c;
    }
}
?>

<div class="shop-wrap">
    <div class="shop-top">
        <h2>Pet Shop</h2>
        <div class="shop-links">
            <a href="wishlist.php">Wishlist (<?php echo $wishlistCount; ?>)</a>
            <a href="orders.php">Track Orders</a>
        </div>
    </div>

    <form method="get" class="search-bar">
        <input type="text" name="q" placeholder="Search products, category or description" value="<?php echo htmlspecialchars($search); ?>">
        <?php if ($category !== ""): ?>
            <input type="hidden" name="c" value="<?php echo htmlspecialchars($category); ?>">
        <?php endif; ?>
        <button type="submit">Search</button>
        <?php if ($search !== "" || $category !== ""): ?>
            <a href="shop.php" class="clear-btn">Clear</a>
        <?php endif; ?>
    </form>
    <div class="chips">
        <a href="shop.php<?php echo $search !== "" ? '?q=' . urlencode($search) : ''; ?>" class="chip <?php echo $category === '' ? 'active' : ''; ?>">All</a>
        <?php foreach ($allowedCategories as $cat): ?>
            <?php
            $query = "c=" . urlencode($cat);
            if ($search !== "") $query .= "&q=" . urlencode($search);
            ?>
            <a href="shop.php?<?php echo $query; ?>" class="chip <?php echo $category === $cat ? 'active' : ''; ?>">
                <?php echo htmlspecialchars($cat); ?>
            </a>
        <?php endforeach; ?>
    </div>

    <?php if ($flash["msg"]): ?>
        <div class="flash <?php echo $flash["type"] === "ok" ? "ok" : "err"; ?>">
            <?php echo htmlspecialchars($flash["msg"]); ?>
        </div>
    <?php endif; ?>
    <?php if ($orderedNow): ?>
        <div class="after-order">
            <a href="orders.php">Track this order now</a>
        </div>
    <?php endif; ?>

    <p class="note">Select quantity, choose payment (cash/upi), click <strong>Order Now</strong>, then open <strong>Track Orders</strong>.</p>

    <?php if (!$products): ?>
        <p class="empty">No products found for "<?php echo htmlspecialchars($search); ?>".</p>
    <?php endif; ?>

    <div class="grid">
        <?php foreach ($products as $p): ?>
            <?php $pid = (int)$p["id"]; ?>
            <div class="card" onclick="openProductModal(<?php echo $pid; ?>)">
                <?php
                $imageUrl = $p["_resolved_image"] ?? resolveProductImage($p["name"], $p["image_url"], $p["category"]);
                $fallback = fallbackImageByCategory($p["category"]);
                $displayName = displayNameByImage($imageUrl, $p["name"]);
                ?>
                <img src="<?php echo htmlspecialchars($imageUrl); ?>" onerror="this.onerror=null;this.src='<?php echo htmlspecialchars($fallback); ?>';" alt="<?php echo htmlspecialchars($displayName); ?>">
                <h3><?php echo htmlspecialchars($displayName); ?></h3>
                <p class="price">Rs. <?php echo number_format((float)$p["price"], 2); ?></p>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<div id="productModal" class="product-modal" onclick="closeProductModal(event)">
    <div class="product-modal-content">
        <button class="modal-close" onclick="closeProductModal(event)">&times;</button>
        <h3 id="pmName"></h3>
        <p id="pmCategory" class="pm-meta"></p>
        <p id="pmPrice" class="pm-price"></p>
        <p id="pmRating" class="pm-rating"></p>
        <p id="pmDesc" class="pm-desc"></p>
        <div class="pm-buy">
            <label>Qty</label>
            <input type="number" id="pmQty" min="1" max="10" value="1">
            <label>Payment</label>
            <select id="pmPayment">
                <option value="cash">Cash</option>
                <option value="upi">UPI</option>
            </select>
            <div id="pmUpiFields" class="pm-pay-fields" style="display:none">
                <input type="text" id="pmUpiId" placeholder="yourname@bank">
                <input type="text" id="pmUpiRef" placeholder="UPI Reference / UTR (e.g. 1234ABC7890)" maxlength="32">
            </div>
            <label>Shipping Address</label>
            <select id="pmSavedAddress">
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
            <label>Mobile Number</label>
            <input type="text" id="pmMobile" maxlength="20" placeholder="Mobile number" value="<?php echo htmlspecialchars((string)($_SESSION['user']['mobile_no'] ?? '')); ?>" required>
            <textarea id="pmAddress" rows="3" maxlength="255" placeholder="House/Flat, Street, Area, City, State, Pincode"></textarea>
            <div class="pm-save-addr">
                <input type="text" id="pmAddressLabel" placeholder="Address label (Home/Office)">
                <label><input type="checkbox" id="pmSaveAddress"> Save address</label>
                <label><input type="checkbox" id="pmDefaultAddress"> Make default</label>
            </div>
            <label>Delivery Slot</label>
            <select id="pmDeliverySlot">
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
            <textarea id="pmCustomerNote" rows="2" maxlength="255" placeholder="Any special instructions?"></textarea>
            <label>Coupon Code</label>
            <input type="text" id="pmCoupon" placeholder="Enter coupon code">
            <div class="coupon-box">
                <div class="coupon-title">Available Coupons</div>
                <div class="coupon-actions">
                    <button type="button" class="coupon-best" onclick="applyBestPmCoupon()">Apply Best Coupon</button>
                </div>
                <?php if ($couponsForJs): ?>
                    <div class="coupon-list">
                        <?php foreach ($couponsForJs as $c): ?>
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
                                <button type="button" class="coupon-chip" data-code="<?php echo htmlspecialchars($code); ?>" onclick="applyPmCoupon(<?php echo json_encode($code); ?>)">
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
            <div class="pm-breakdown">
                <div>Subtotal: Rs. <span id="pmSubtotal">0.00</span></div>
                <div id="pmGstLabel">Tax (GST 18%): Rs. <span id="pmGst">0.00</span></div>
                <div>Shipping (per order): Rs. <span id="pmShipping">0.00</span></div>
                <div>Discount: Rs. <span id="pmDiscount">0.00</span></div>
                <div class="pm-grand">Total: Rs. <span id="pmTotal">0.00</span></div>
            </div>
            <div class="pm-buy-actions">
                <button type="button" class="pm-wish-btn" onclick="submitQuickAction('add_wishlist')">Add to Wishlist</button>
                <button type="button" class="pm-order-btn" onclick="submitQuickAction('place_order')">Order Now</button>
            </div>
        </div>
        <div class="pm-comments">
            <h4>Customer Comments</h4>
            <div id="pmComments"></div>
        </div>
        <form id="quickReviewForm" method="post" enctype="multipart/form-data" class="pm-review-box">
            <h4>Add Your Review</h4>
            <input type="hidden" name="action" value="add_review">
            <input type="hidden" name="product_id" id="qrProductId">
            <select name="rating" id="pmReviewRating">
                <option value="5">5 - Excellent</option>
                <option value="4">4 - Good</option>
                <option value="3">3 - Average</option>
                <option value="2">2 - Poor</option>
                <option value="1">1 - Bad</option>
            </select>
            <input type="text" name="comment" id="pmReviewComment" maxlength="220" placeholder="Write your comment">
            <input type="file" name="review_photo" accept="image/*">
            <button type="button" class="pm-review-btn" onclick="submitReviewFromModal()">Post Comment</button>
        </form>
    </div>
</div>
<form id="quickActionForm" method="post" style="display:none">
    <input type="hidden" name="product_id" id="qaProductId">
    <input type="hidden" name="action" id="qaAction">
    <input type="hidden" name="qty" id="qaQty">
    <input type="hidden" name="payment_method" id="qaPayment">
    <input type="hidden" name="upi_id" id="qaUpiId">
    <input type="hidden" name="upi_ref" id="qaUpiRef">
    <input type="hidden" name="shipping_address" id="qaShippingAddress">
    <input type="hidden" name="customer_mobile" id="qaCustomerMobile">
    <input type="hidden" name="address_label" id="qaAddressLabel">
    <input type="hidden" name="save_address" id="qaSaveAddress">
    <input type="hidden" name="make_default" id="qaDefaultAddress">
    <input type="hidden" name="delivery_slot" id="qaDeliverySlot">
    <input type="hidden" name="customer_note" id="qaCustomerNote">
    <input type="hidden" name="coupon_code" id="qaCoupon">
</form>

<script>
const productData = <?php echo json_encode($productsForJs, JSON_UNESCAPED_UNICODE); ?>;
const shopSettings = <?php echo json_encode($shopSettings, JSON_UNESCAPED_UNICODE); ?>;
const coupons = <?php echo json_encode($couponsForJs, JSON_UNESCAPED_UNICODE); ?>;
let activeProductId = 0;
function applyPmCoupon(code) {
    const el = document.getElementById("pmCoupon");
    if (el) el.value = String(code || "").trim().toUpperCase();
    updatePmTotals();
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
function applyBestPmCoupon() {
    const p = productData[activeProductId];
    if (!p) return;
    const qty = Math.max(1, parseInt(document.getElementById("pmQty").value || "1", 10));
    const subtotal = Number(p.price) * qty;
    const code = bestCouponCodeForSubtotal(subtotal);
    if (!code) {
        alert("No valid coupons for this order.");
        return;
    }
    applyPmCoupon(code);
}
function highlightPmCoupons(code) {
    const c = String(code || "").trim().toUpperCase();
    document.querySelectorAll(".coupon-chip[data-code]").forEach(btn => {
        const b = String(btn.getAttribute("data-code") || "").trim().toUpperCase();
        btn.classList.toggle("active", c !== "" && b === c);
    });
}
function starsText(rating) {
    const r = Math.max(0, Math.min(5, parseFloat(rating || 0)));
    const full = Math.floor(r);
    const half = (r - full) >= 0.5 ? 1 : 0;
    const empty = 5 - full - half;
    return "★".repeat(full) + (half ? "☆" : "") + "✩".repeat(empty);
}
function fallbackComments(name) {
    return [
        { user_name: "Aman", rating: 5, comment: "Very good quality. My pet liked it." },
        { user_name: "Riya", rating: 4, comment: "Packaging was good and delivery was quick." },
        { user_name: "Karan", rating: 5, comment: "Worth the price. Will buy again." }
    ];
}
function openProductModal(id) {
    const p = productData[id];
    if (!p) return;
    activeProductId = id;
    document.getElementById("pmName").textContent = p.name;
    document.getElementById("pmCategory").textContent = p.category;
    document.getElementById("pmPrice").textContent = "Price: Rs. " + Number(p.price).toFixed(2);
    document.getElementById("pmRating").textContent = starsText(p.rating) + " " + Number(p.rating).toFixed(1) + "/5 (" + p.review_count + " ratings)";
    document.getElementById("pmDesc").textContent = p.description;
    const commentsWrap = document.getElementById("pmComments");
    commentsWrap.innerHTML = "";
    const comments = (p.reviews && p.reviews.length) ? p.reviews : fallbackComments(p.name);
    comments.forEach(r => {
            const el = document.createElement("div");
            el.className = "pm-comment-row";
            const photo = r.photo_url ? "<img class='pm-review-photo' src='" + r.photo_url + "' alt='review photo'>" : "";
            el.innerHTML = "<strong>" + (r.user_name || "User") + "</strong> <span>" + starsText(r.rating) + "</span><p>" + (r.comment || "") + "</p>" + photo;
            commentsWrap.appendChild(el);
    });
    document.getElementById("productModal").style.display = "flex";
    togglePaymentFields();
    updatePmTotals();
    const qrId = document.getElementById("qrProductId");
    if (qrId) qrId.value = String(activeProductId);
}
function updatePmTotals() {
    const p = productData[activeProductId];
    if (!p) return;
    const qty = Math.max(1, parseInt(document.getElementById("pmQty").value || "1", 10));
    const subtotal = Number(p.price) * qty;
    const gstRate = Math.max(0, Number(shopSettings.gst_rate || 0));
    const shipping = Math.max(0, Number(shopSettings.shipping_fee || 0));
    const discountType = String(shopSettings.discount_type || "none").toLowerCase();
    const discountValue = Math.max(0, Number(shopSettings.discount_value || 0));
    const gst = subtotal * (gstRate / 100.0);
    let discount = 0.0;
    if (discountType === "flat") {
        discount = Math.min(discountValue, subtotal);
    } else if (discountType === "percent") {
        discount = subtotal * (discountValue / 100.0);
    }
    const couponInput = (document.getElementById("pmCoupon").value || "").trim().toUpperCase();
    let couponDiscount = 0.0;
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
                if (String(c.type).toLowerCase() === "flat") couponDiscount = Math.min(Number(c.value || 0), subtotal);
                if (String(c.type).toLowerCase() === "percent") couponDiscount = subtotal * (Number(c.value || 0) / 100.0);
            }
        }
    }
    highlightPmCoupons(couponInput);
    discount = Math.min(subtotal, discount + couponDiscount);
    let total = subtotal + gst + shipping - discount;
    if (total < 0) total = 0.0;

    const subEl = document.getElementById("pmSubtotal");
    const gstEl = document.getElementById("pmGst");
    const shipEl = document.getElementById("pmShipping");
    const discEl = document.getElementById("pmDiscount");
    const totalEl = document.getElementById("pmTotal");
    const gstLabel = document.getElementById("pmGstLabel");
    if (gstLabel && gstLabel.firstChild) gstLabel.firstChild.textContent = "Tax (GST " + gstRate.toFixed(2) + "%): Rs. ";
    if (subEl) subEl.textContent = subtotal.toFixed(2);
    if (gstEl) gstEl.textContent = gst.toFixed(2);
    if (shipEl) shipEl.textContent = shipping.toFixed(2);
    if (discEl) discEl.textContent = discount.toFixed(2);
    if (totalEl) totalEl.textContent = total.toFixed(2);
}
function togglePaymentFields() {
    const payment = (document.getElementById("pmPayment").value || "cash").toLowerCase();
    const upiWrap = document.getElementById("pmUpiFields");
    if (upiWrap) upiWrap.style.display = payment === "upi" ? "grid" : "none";
}
function submitQuickAction(action) {
    if (!activeProductId) return;
    const paymentMethod = (document.getElementById("pmPayment").value || "cash").toLowerCase();
    const upiId = (document.getElementById("pmUpiId").value || "").trim();
    const upiRef = (document.getElementById("pmUpiRef").value || "").trim().toUpperCase();
    const shippingAddress = (document.getElementById("pmAddress").value || "").trim();
    const customerMobile = (document.getElementById("pmMobile").value || "").trim();
    const addressLabel = (document.getElementById("pmAddressLabel").value || "").trim();
    const saveAddress = document.getElementById("pmSaveAddress").checked;
    const makeDefault = document.getElementById("pmDefaultAddress").checked;
    const deliverySlot = (document.getElementById("pmDeliverySlot").value || "").trim();
    const customerNote = (document.getElementById("pmCustomerNote").value || "").trim();
    const couponCode = (document.getElementById("pmCoupon").value || "").trim();
    const upiPattern = /^[a-zA-Z0-9._-]{2,}@[a-zA-Z]{2,}$/;
    const upiRefPattern = /^[A-Z0-9_-]{8,32}$/;

    if (action === "place_order" && paymentMethod === "upi") {
        if (upiId !== "" && !upiPattern.test(upiId)) {
            alert("Enter valid UPI ID (or leave it blank).");
            return;
        }
        if (!upiRefPattern.test(upiRef)) {
            alert("Enter valid UPI reference/UTR (8-32 letters/numbers).");
            return;
        }
    }
    if (action === "place_order" && (shippingAddress.length < 10 || shippingAddress.length > 255)) {
        alert("Enter a valid shipping address (10-255 chars).");
        return;
    }
    if (action === "place_order" && customerMobile.replace(/\D+/g, "").length < 10) {
        alert("Enter a valid mobile number.");
        return;
    }

    document.getElementById("qaProductId").value = String(activeProductId);
    document.getElementById("qaAction").value = action;
    document.getElementById("qaQty").value = document.getElementById("pmQty").value || "1";
    document.getElementById("qaPayment").value = paymentMethod || "cash";
    document.getElementById("qaUpiId").value = upiId;
    document.getElementById("qaUpiRef").value = upiRef;
    document.getElementById("qaShippingAddress").value = shippingAddress;
    document.getElementById("qaCustomerMobile").value = customerMobile;
    document.getElementById("qaAddressLabel").value = addressLabel;
    document.getElementById("qaSaveAddress").value = saveAddress ? "1" : "";
    document.getElementById("qaDefaultAddress").value = makeDefault ? "1" : "";
    document.getElementById("qaDeliverySlot").value = deliverySlot;
    document.getElementById("qaCustomerNote").value = customerNote;
    document.getElementById("qaCoupon").value = couponCode;
    document.getElementById("quickActionForm").submit();
}
function submitReviewFromModal() {
    if (!activeProductId) return;
    const comment = (document.getElementById("pmReviewComment").value || "").trim();
    if (!comment) {
        alert("Please write a comment.");
        return;
    }
    document.getElementById("quickReviewForm").submit();
}
function closeProductModal(e) {
    if (e && e.target && e.target.classList && !e.target.classList.contains("product-modal") && !e.target.classList.contains("modal-close")) return;
    document.getElementById("productModal").style.display = "none";
}
document.getElementById("pmPayment").addEventListener("change", togglePaymentFields);
document.getElementById("pmQty").addEventListener("input", updatePmTotals);
document.getElementById("pmCoupon").addEventListener("input", updatePmTotals);
const addrSelect = document.getElementById("pmSavedAddress");
if (addrSelect) {
    addrSelect.addEventListener("change", function () {
        const addr = addrSelect.value || "";
        if (addr) document.getElementById("pmAddress").value = addr;
    });
}
</script>

<style>
.shop-wrap{padding:24px;background:#fff7ef}
.shop-top{display:flex;justify-content:space-between;align-items:center;gap:12px}
.shop-top h2{
  margin:0;
  color:#fff;
  background:linear-gradient(135deg,#ff8a00,#ff5f6d);
  padding:10px 14px;
  border-radius:12px;
  box-shadow:0 8px 20px rgba(0,0,0,.2);
}
.shop-links{display:flex;gap:10px}
.shop-links a{text-decoration:none;background:#0f766e;color:#fff;padding:8px 10px;border-radius:8px}
.search-bar{display:flex;gap:8px;align-items:center;margin:12px 0}
.search-bar input{flex:1;padding:10px;border:1px solid #cbd5e1;border-radius:8px}
.search-bar button{padding:10px 14px;border:none;border-radius:8px;background:#0f766e;color:#fff;cursor:pointer}
.clear-btn{text-decoration:none;background:#475569;color:#fff;padding:10px 12px;border-radius:8px}
.chips{display:flex;gap:8px;flex-wrap:wrap;margin:0 0 12px}
.chip{text-decoration:none;padding:6px 10px;border-radius:999px;background:#e2e8f0;color:#0f172a;font-size:13px}
.chip.active{background:#0f766e;color:#fff}
.flash{padding:10px 12px;border-radius:8px;margin:12px 0}
.flash.ok{background:#dcfce7;color:#166534}
.flash.err{background:#fee2e2;color:#991b1b}
.after-order a{display:inline-block;margin:0 0 12px;text-decoration:none;background:#1d4ed8;color:#fff;padding:10px 12px;border-radius:8px}
.note{margin:0 0 12px;color:#475569}
.empty{margin:10px 0 14px;color:#475569}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px}
.card{background:#fff;padding:10px;border-radius:8px;box-shadow:0 2px 8px rgba(0,0,0,.08);border:1px solid #e2e8f0;cursor:pointer}
.card img{width:100%;height:185px;object-fit:cover;border-radius:6px}
.card h3{margin:8px 0 4px;font-size:14px;line-height:1.35;color:#0f172a;min-height:38px}
.price{font-weight:700;color:#111827;margin:0}
.product-modal{display:none;position:fixed;inset:0;background:rgba(15,23,42,.6);align-items:center;justify-content:center;z-index:12000}
.product-modal-content{background:#fff;width:min(640px,92vw);max-height:80vh;overflow:auto;border-radius:12px;padding:16px;position:relative}
.modal-close{position:absolute;right:10px;top:8px;border:none;background:#ef4444;color:#fff;border-radius:50%;width:28px;height:28px;cursor:pointer}
.pm-meta{color:#475569;margin:3px 0}
.pm-price{font-weight:700;margin:4px 0}
.pm-rating{color:#f59e0b;font-weight:700}
.pm-desc{color:#334155;margin:8px 0}
.pm-buy{display:grid;grid-template-columns:1fr;gap:6px;background:#f8fafc;padding:10px;border-radius:8px;margin:10px 0}
.pm-buy input,.pm-buy select,.pm-buy textarea{padding:8px;border:1px solid #cbd5e1;border-radius:8px}
.pm-pay-fields{display:grid;gap:6px}
.pm-split{display:grid;grid-template-columns:1fr 1fr;gap:6px}
.pm-save-addr{display:grid;gap:6px}
.pm-breakdown{display:grid;gap:4px;font-size:13px;color:#334155}
.pm-breakdown .pm-grand{font-weight:700;color:#111827}
.pm-buy-actions{display:flex;gap:8px;flex-wrap:wrap}
.pm-wish-btn,.pm-order-btn{padding:8px 12px;border:none;border-radius:8px;color:#fff;cursor:pointer}
.pm-wish-btn{background:#0f766e}
.pm-order-btn{background:#dc2626}
.pm-comments h4{margin:8px 0}
.pm-comment-row{background:#f8fafc;padding:8px;border-radius:8px;margin-bottom:6px;font-size:13px}
.pm-comment-row p{margin:4px 0 0}
.pm-review-photo{display:block;margin-top:6px;width:120px;height:90px;object-fit:cover;border-radius:6px;border:1px solid #e2e8f0}
.pm-review-box{margin-top:12px;border-top:1px dashed #cbd5e1;padding-top:10px;display:grid;gap:6px}
.pm-review-box select,.pm-review-box input{padding:8px;border:1px solid #cbd5e1;border-radius:8px}
.pm-review-btn{padding:8px 12px;border:none;border-radius:8px;background:#0f766e;color:#fff;cursor:pointer}
@media (max-width:700px){
  .shop-top{flex-direction:column;align-items:flex-start}
}
</style>

<?php include "footer.php"; ?>
