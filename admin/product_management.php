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

$flash = ["type" => "", "msg" => ""];
$q = trim((string)($_GET["q"] ?? ""));

function setProductFlash(&$flash, string $type, string $msg): void {
    $flash["type"] = $type;
    $flash["msg"] = $msg;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = trim((string)($_POST["action"] ?? ""));
    $productId = (int)($_POST["product_id"] ?? 0);

    if ($action === "add_product") {
        $name = trim((string)($_POST["name"] ?? ""));
        $category = trim((string)($_POST["category"] ?? ""));
        $description = trim((string)($_POST["description"] ?? ""));
        $price = (float)($_POST["price"] ?? 0);
        $stock = (int)($_POST["stock"] ?? 0);
        $imageUrl = trim((string)($_POST["image_url"] ?? ""));
        $isActive = (int)($_POST["is_active"] ?? 1) === 1 ? 1 : 0;

        if ($name === "" || $category === "" || $description === "" || $price <= 0 || $stock < 0) {
            setProductFlash($flash, "err", "Enter valid product details.");
        } else {
            $stmt = $conn->prepare("
                INSERT INTO shop_products (name, category, description, price, stock, image_url, is_active)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->bind_param("sssdisi", $name, $category, $description, $price, $stock, $imageUrl, $isActive);
            if ($stmt->execute()) {
                setProductFlash($flash, "ok", "Product added.");
            } else {
                setProductFlash($flash, "err", "Unable to add product.");
            }
        }
    }

    if ($action === "update_product" && $productId > 0) {
        $name = trim((string)($_POST["name"] ?? ""));
        $category = trim((string)($_POST["category"] ?? ""));
        $description = trim((string)($_POST["description"] ?? ""));
        $price = (float)($_POST["price"] ?? 0);
        $imageUrl = trim((string)($_POST["image_url"] ?? ""));
        $isActive = (int)($_POST["is_active"] ?? 1) === 1 ? 1 : 0;

        if ($name === "" || $category === "" || $description === "" || $price <= 0) {
            setProductFlash($flash, "err", "Enter valid product details for update.");
        } else {
            $stmt = $conn->prepare("
                UPDATE shop_products
                SET name = ?, category = ?, description = ?, price = ?, image_url = ?, is_active = ?
                WHERE id = ?
            ");
            $stmt->bind_param("sssdsii", $name, $category, $description, $price, $imageUrl, $isActive, $productId);
            if ($stmt->execute()) {
                setProductFlash($flash, "ok", "Product updated.");
            } else {
                setProductFlash($flash, "err", "Unable to update product.");
            }
        }
    }

    if ($action === "adjust_stock" && $productId > 0) {
        $delta = (int)($_POST["delta"] ?? 0);
        if ($delta === 0) {
            setProductFlash($flash, "err", "Stock change cannot be 0.");
        } else {
            mysqli_begin_transaction($conn);
            try {
                $sel = $conn->prepare("SELECT stock FROM shop_products WHERE id = ? FOR UPDATE");
                $sel->bind_param("i", $productId);
                $sel->execute();
                $row = $sel->get_result()->fetch_assoc();
                if (!$row) {
                    throw new Exception("Product not found.");
                }
                $current = (int)$row["stock"];
                $next = $current + $delta;
                if ($next < 0) {
                    throw new Exception("Stock cannot go below 0.");
                }

                $upd = $conn->prepare("UPDATE shop_products SET stock = ? WHERE id = ?");
                $upd->bind_param("ii", $next, $productId);
                $upd->execute();
                mysqli_commit($conn);
                setProductFlash($flash, "ok", "Stock updated from {$current} to {$next}.");
            } catch (Throwable $e) {
                mysqli_rollback($conn);
                setProductFlash($flash, "err", $e->getMessage());
            }
        }
    }

    if ($action === "set_stock" && $productId > 0) {
        $stock = (int)($_POST["stock"] ?? -1);
        if ($stock < 0) {
            setProductFlash($flash, "err", "Stock must be 0 or more.");
        } else {
            $upd = $conn->prepare("UPDATE shop_products SET stock = ? WHERE id = ?");
            $upd->bind_param("ii", $stock, $productId);
            if ($upd->execute()) {
                setProductFlash($flash, "ok", "Stock set successfully.");
            } else {
                setProductFlash($flash, "err", "Unable to set stock.");
            }
        }
    }

    if ($action === "delete_product" && $productId > 0) {
        mysqli_begin_transaction($conn);
        try {
            $c = $conn->prepare("SELECT COUNT(*) AS c FROM shop_orders WHERE product_id = ?");
            $c->bind_param("i", $productId);
            $c->execute();
            $hasOrders = (int)($c->get_result()->fetch_assoc()["c"] ?? 0) > 0;

            if ($hasOrders) {
                $u = $conn->prepare("UPDATE shop_products SET is_active = 0, stock = 0 WHERE id = ?");
                $u->bind_param("i", $productId);
                $u->execute();
                setProductFlash($flash, "ok", "Product archived (disabled) because order history exists.");
            } else {
                $d = $conn->prepare("DELETE FROM shop_products WHERE id = ?");
                $d->bind_param("i", $productId);
                $d->execute();
                setProductFlash($flash, "ok", "Product deleted.");
            }
            mysqli_commit($conn);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            setProductFlash($flash, "err", "Unable to delete product.");
        }
    }
}

$products = [];
$sql = "
    SELECT p.id, p.name, p.category, p.description, p.price, p.stock, p.image_url, p.is_active,
           (SELECT COUNT(*) FROM shop_orders o WHERE o.product_id = p.id) AS order_count
    FROM shop_products p
";
if ($q !== "") {
    $stmt = $conn->prepare($sql . " WHERE p.name LIKE CONCAT('%', ?, '%') OR p.category LIKE CONCAT('%', ?, '%') ORDER BY p.id DESC");
    $stmt->bind_param("ss", $q, $q);
    $stmt->execute();
    $res = $stmt->get_result();
} else {
    $res = $conn->query($sql . " ORDER BY p.id DESC");
}
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $products[] = $r;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Admin Product Management</title>
    <style>
        body{font-family:Arial,sans-serif;margin:0;background:#f8fafc;color:#0f172a}
        .wrap{max-width:1280px;margin:20px auto;padding:0 14px}
        .top{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
        .top a{background:#0f766e;color:#fff;text-decoration:none;padding:8px 10px;border-radius:8px}
        .search{display:flex;gap:8px;margin:12px 0}
        .search input{padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;min-width:280px}
        .search button{border:none;background:#1d4ed8;color:#fff;padding:8px 11px;border-radius:8px;cursor:pointer}
        .flash{padding:10px;border-radius:8px;margin:10px 0}
        .flash.ok{background:#dcfce7;color:#166534}
        .flash.err{background:#fee2e2;color:#991b1b}
        .card{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:12px;margin-bottom:12px}
        .add-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px}
        .add-grid input,.add-grid textarea,.add-grid select{padding:8px;border:1px solid #cbd5e1;border-radius:8px}
        .add-grid textarea{grid-column:1 / -1}
        .add-btn{margin-top:8px;border:none;background:#15803d;color:#fff;padding:8px 12px;border-radius:8px;cursor:pointer}
        table{width:100%;border-collapse:collapse;background:#fff;border-radius:10px;overflow:hidden}
        th,td{padding:8px;border-bottom:1px solid #e2e8f0;font-size:12px;vertical-align:top;text-align:left}
        th{background:#f1f5f9}
        .ops form{display:grid;gap:6px;margin-bottom:8px}
        .ops input,.ops textarea,.ops select{padding:6px;border:1px solid #cbd5e1;border-radius:6px;font-size:11px}
        .ops button{border:none;border-radius:6px;padding:6px 8px;color:#fff;cursor:pointer;font-size:11px}
        .blue{background:#1d4ed8}
        .green{background:#15803d}
        .orange{background:#ea580c}
        .red{background:#b91c1c}
    </style>
</head>
<body>
<div class="wrap">
    <div class="top">
        <h2>PawPal Admin: Product Management</h2>
        <a href="dashboard.php">Back to Admin Dashboard</a>
    </div>

    <div class="card">
        <h3>Add New Product</h3>
        <form method="post">
            <input type="hidden" name="action" value="add_product">
            <div class="add-grid">
                <input type="text" name="name" placeholder="Product Name" required>
                <input type="text" name="category" placeholder="Category" required>
                <input type="number" step="0.01" min="0.01" name="price" placeholder="Price" required>
                <input type="number" min="0" name="stock" placeholder="Stock" required>
                <input type="text" name="image_url" placeholder="Image URL (optional)">
                <select name="is_active">
                    <option value="1">Active</option>
                    <option value="0">Inactive</option>
                </select>
                <textarea name="description" rows="2" placeholder="Description" required></textarea>
            </div>
            <button type="submit" class="add-btn">Add Product</button>
        </form>
    </div>

    <form method="get" class="search">
        <input type="text" name="q" placeholder="Search by name/category" value="<?php echo htmlspecialchars($q); ?>">
        <button type="submit">Search</button>
    </form>

    <?php if ($flash["msg"] !== ""): ?>
        <div class="flash <?php echo $flash["type"] === "ok" ? "ok" : "err"; ?>"><?php echo htmlspecialchars($flash["msg"]); ?></div>
    <?php endif; ?>

    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Product</th>
                <th>Stock</th>
                <th>Price</th>
                <th>Status</th>
                <th>Orders</th>
                <th>Admin Controls</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!$products): ?>
                <tr><td colspan="7">No products found.</td></tr>
            <?php endif; ?>
            <?php foreach ($products as $p): ?>
                <tr>
                    <td>#<?php echo (int)$p["id"]; ?></td>
                    <td>
                        <strong><?php echo htmlspecialchars((string)$p["name"]); ?></strong><br>
                        <?php echo htmlspecialchars((string)$p["category"]); ?><br>
                        <?php echo htmlspecialchars((string)$p["description"]); ?>
                    </td>
                    <td><?php echo (int)$p["stock"]; ?></td>
                    <td>Rs. <?php echo number_format((float)$p["price"], 2); ?></td>
                    <td><?php echo (int)$p["is_active"] === 1 ? "Active" : "Inactive"; ?></td>
                    <td><?php echo (int)$p["order_count"]; ?></td>
                    <td class="ops">
                        <form method="post">
                            <input type="hidden" name="action" value="adjust_stock">
                            <input type="hidden" name="product_id" value="<?php echo (int)$p["id"]; ?>">
                            <input type="number" name="delta" placeholder="Stock +/- (e.g. 5 or -3)" required>
                            <button class="orange" type="submit">Apply Stock Change</button>
                        </form>

                        <form method="post">
                            <input type="hidden" name="action" value="set_stock">
                            <input type="hidden" name="product_id" value="<?php echo (int)$p["id"]; ?>">
                            <input type="number" min="0" name="stock" placeholder="Set exact stock" required>
                            <button class="blue" type="submit">Set Stock</button>
                        </form>

                        <form method="post">
                            <input type="hidden" name="action" value="update_product">
                            <input type="hidden" name="product_id" value="<?php echo (int)$p["id"]; ?>">
                            <input type="text" name="name" value="<?php echo htmlspecialchars((string)$p["name"]); ?>" required>
                            <input type="text" name="category" value="<?php echo htmlspecialchars((string)$p["category"]); ?>" required>
                            <input type="number" step="0.01" min="0.01" name="price" value="<?php echo htmlspecialchars((string)$p["price"]); ?>" required>
                            <input type="text" name="image_url" value="<?php echo htmlspecialchars((string)$p["image_url"]); ?>">
                            <select name="is_active">
                                <option value="1" <?php echo (int)$p["is_active"] === 1 ? "selected" : ""; ?>>Active</option>
                                <option value="0" <?php echo (int)$p["is_active"] === 0 ? "selected" : ""; ?>>Inactive</option>
                            </select>
                            <textarea name="description" rows="2" required><?php echo htmlspecialchars((string)$p["description"]); ?></textarea>
                            <button class="green" type="submit">Save Product</button>
                        </form>

                        <form method="post" onsubmit="return confirm('Delete this product? If order history exists it will be archived instead.');">
                            <input type="hidden" name="action" value="delete_product">
                            <input type="hidden" name="product_id" value="<?php echo (int)$p["id"]; ?>">
                            <button class="red" type="submit">Delete / Archive</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
</body>
</html>

