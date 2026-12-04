<?php
session_start();
if (!isset($_SESSION["user"])) {
    header("Location: ../auth/login.php");
    exit;
}

include "../config/dp.php";

$user = $_SESSION["user"];
$currentAdminId = (int)($user["id"] ?? 0);
$isAdmin = ((int)($user["is_admin"] ?? 0) === 1) || (strtolower($user["email"] ?? "") === "admin@pawpal.com");
if (!$isAdmin) {
    http_response_code(403);
    echo "<h3 style='font-family:Arial;padding:20px'>Access denied. Admin only.</h3>";
    exit;
}

function ensureUserAdminColumns(mysqli $conn): void {
    $parts = [];
    $c1 = $conn->query("SHOW COLUMNS FROM users LIKE 'is_frozen'");
    if (!($c1 && $c1->num_rows > 0)) {
        $parts[] = "ADD COLUMN is_frozen TINYINT(1) NOT NULL DEFAULT 0";
    }
    $c2 = $conn->query("SHOW COLUMNS FROM users LIKE 'freeze_reason'");
    if (!($c2 && $c2->num_rows > 0)) {
        $parts[] = "ADD COLUMN freeze_reason VARCHAR(255) NULL";
    }
    $c3 = $conn->query("SHOW COLUMNS FROM users LIKE 'failed_login_attempts'");
    if (!($c3 && $c3->num_rows > 0)) {
        $parts[] = "ADD COLUMN failed_login_attempts INT NOT NULL DEFAULT 0";
    }
    $c4 = $conn->query("SHOW COLUMNS FROM users LIKE 'lock_until'");
    if (!($c4 && $c4->num_rows > 0)) {
        $parts[] = "ADD COLUMN lock_until DATETIME NULL DEFAULT NULL";
    }
    if ($parts) {
        $conn->query("ALTER TABLE users " . implode(", ", $parts));
    }
}

ensureUserAdminColumns($conn);

$flash = "";
$q = trim((string)($_GET["q"] ?? ""));
$userNameCol = "username";
$nameCheck = $conn->query("SHOW COLUMNS FROM users LIKE 'name'");
if ($nameCheck && $nameCheck->num_rows > 0) {
    $userNameCol = "name";
}
$hasMobile = false;
$mobileCheck = $conn->query("SHOW COLUMNS FROM users LIKE 'mobile_no'");
if ($mobileCheck && $mobileCheck->num_rows > 0) {
    $hasMobile = true;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = trim((string)($_POST["action"] ?? ""));
    $targetId = (int)($_POST["user_id"] ?? 0);
    $freezeReason = trim((string)($_POST["freeze_reason"] ?? ""));

    if ($targetId < 1) {
        $flash = "Invalid user action.";
    } elseif ($targetId === $currentAdminId && in_array($action, ["freeze", "remove_admin"], true)) {
        $flash = "You cannot freeze or remove admin role from your own account.";
    } else {
        if ($action === "freeze") {
            if ($freezeReason === "") $freezeReason = "Policy/admin action";
            $s = $conn->prepare("UPDATE users SET is_frozen = 1, freeze_reason = ? WHERE id = ?");
            $s->bind_param("si", $freezeReason, $targetId);
            $s->execute();
            $flash = "User account frozen.";
        } elseif ($action === "unfreeze") {
            $s = $conn->prepare("UPDATE users SET is_frozen = 0, freeze_reason = NULL WHERE id = ?");
            $s->bind_param("i", $targetId);
            $s->execute();
            $flash = "User account unfrozen.";
        } elseif ($action === "make_admin") {
            $s = $conn->prepare("UPDATE users SET is_admin = 1 WHERE id = ?");
            $s->bind_param("i", $targetId);
            $s->execute();
            $flash = "User promoted to admin.";
        } elseif ($action === "remove_admin") {
            $s = $conn->prepare("UPDATE users SET is_admin = 0 WHERE id = ?");
            $s->bind_param("i", $targetId);
            $s->execute();
            $flash = "Admin role removed.";
        } elseif ($action === "unlock_login") {
            $s = $conn->prepare("UPDATE users SET failed_login_attempts = 0, lock_until = NULL WHERE id = ?");
            $s->bind_param("i", $targetId);
            $s->execute();
            $flash = "Login lock/attempts cleared.";
        } else {
            $flash = "Unsupported action.";
        }
    }
}

$users = [];
$sql = "
    SELECT u.id, u.{$userNameCol} AS name, u.email, " . ($hasMobile ? "u.mobile_no," : "'' AS mobile_no,") . "
           u.is_admin, u.is_frozen, u.freeze_reason, u.failed_login_attempts, u.lock_until,
           (SELECT COUNT(*) FROM pets p WHERE p.user_id = u.id) AS pets_count,
           (SELECT COUNT(*) FROM appointments a WHERE a.user_id = u.id) AS appointments_count,
           (SELECT COUNT(*) FROM shop_orders o WHERE o.user_id = u.id) AS orders_count
    FROM users u
";

if ($q !== "") {
    $stmt = $conn->prepare($sql . " WHERE u.email LIKE CONCAT('%', ?, '%') OR u.{$userNameCol} LIKE CONCAT('%', ?, '%') ORDER BY u.id DESC");
    $stmt->bind_param("ss", $q, $q);
    $stmt->execute();
    $res = $stmt->get_result();
} else {
    $res = $conn->query($sql . " ORDER BY u.id DESC");
}

if ($res) {
    while ($r = $res->fetch_assoc()) {
        $users[] = $r;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Admin User Management</title>
    <style>
        body{font-family:Arial,sans-serif;margin:0;background:#f8fafc;color:#0f172a}
        .wrap{max-width:1250px;margin:20px auto;padding:0 14px}
        .top{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
        .top a{background:#0f766e;color:#fff;text-decoration:none;padding:8px 10px;border-radius:8px}
        .search{display:flex;gap:8px;margin:12px 0}
        .search input{padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;min-width:280px}
        .search button{border:none;background:#1d4ed8;color:#fff;padding:8px 11px;border-radius:8px;cursor:pointer}
        .flash{padding:10px;background:#dcfce7;color:#166534;border-radius:8px;margin:8px 0 12px}
        table{width:100%;border-collapse:collapse;background:#fff;border-radius:10px;overflow:hidden}
        th,td{padding:9px;border-bottom:1px solid #e2e8f0;font-size:12px;vertical-align:top;text-align:left}
        th{background:#f1f5f9}
        .tag{display:inline-block;padding:2px 8px;border-radius:999px;color:#fff;font-size:11px}
        .a1{background:#15803d}
        .a0{background:#64748b}
        .f1{background:#b91c1c}
        .f0{background:#0f766e}
        .ops form{display:grid;gap:6px}
        .ops button{border:none;border-radius:6px;padding:6px 8px;color:#fff;cursor:pointer;font-size:11px}
        .freeze{background:#b91c1c}
        .unfreeze{background:#15803d}
        .admin{background:#7c3aed}
        .unlock{background:#0369a1}
        .ops input{padding:6px;border:1px solid #cbd5e1;border-radius:6px;font-size:11px}
    </style>
</head>
<body>
<div class="wrap">
    <div class="top">
        <h2> PawPal Admin: User Monitoring & Controls</h2>
        <a href="dashboard.php">Back to Admin Dashboard</a>
    </div>

    <form method="get" class="search">
        <input type="text" name="q" placeholder="Search by name or email" value="<?php echo htmlspecialchars($q); ?>">
        <button type="submit">Search</button>
    </form>

    <?php if ($flash !== ""): ?>
        <div class="flash"><?php echo htmlspecialchars($flash); ?></div>
    <?php endif; ?>

    <table>
        <thead>
            <tr>
                <th>User</th>
                <th>Contact</th>
                <th>Role</th>
                <th>Status</th>
                <th>Monitoring</th>
                <th>Security</th>
                <th>Admin Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!$users): ?>
                <tr><td colspan="7">No users found.</td></tr>
            <?php endif; ?>
            <?php foreach ($users as $u): ?>
                <tr>
                    <td>
                        #<?php echo (int)$u["id"]; ?><br>
                        <?php echo htmlspecialchars((string)($u["name"] ?: "User")); ?><br>
                        <?php if ((int)$u["id"] === $currentAdminId): ?><strong>(You)</strong><?php endif; ?>
                    </td>
                    <td>
                        <?php echo htmlspecialchars((string)$u["email"]); ?><br>
                        <?php echo htmlspecialchars((string)($u["mobile_no"] ?: "-")); ?>
                    </td>
                    <td>
                        <?php if ((int)$u["is_admin"] === 1): ?>
                            <span class="tag a1">Admin</span>
                        <?php else: ?>
                            <span class="tag a0">User</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ((int)$u["is_frozen"] === 1): ?>
                            <span class="tag f1">Frozen</span><br>
                            <?php echo htmlspecialchars((string)($u["freeze_reason"] ?: "No reason")); ?>
                        <?php else: ?>
                            <span class="tag f0">Active</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        Pets: <?php echo (int)$u["pets_count"]; ?><br>
                        Appointments: <?php echo (int)$u["appointments_count"]; ?><br>
                        Orders: <?php echo (int)$u["orders_count"]; ?>
                    </td>
                    <td>
                        Failed Attempts: <?php echo (int)$u["failed_login_attempts"]; ?><br>
                        Lock Until: <?php echo htmlspecialchars((string)($u["lock_until"] ?: "-")); ?>
                    </td>
                    <td class="ops">
                        <form method="post">
                            <input type="hidden" name="user_id" value="<?php echo (int)$u["id"]; ?>">
                            <?php if ((int)$u["is_frozen"] === 1): ?>
                                <button class="unfreeze" type="submit" name="action" value="unfreeze">Unfreeze</button>
                            <?php else: ?>
                                <input type="text" name="freeze_reason" maxlength="180" placeholder="Freeze reason">
                                <button class="freeze" type="submit" name="action" value="freeze">Freeze</button>
                            <?php endif; ?>

                            <?php if ((int)$u["is_admin"] === 1): ?>
                                <button class="admin" type="submit" name="action" value="remove_admin">Remove Admin</button>
                            <?php else: ?>
                                <button class="admin" type="submit" name="action" value="make_admin">Make Admin</button>
                            <?php endif; ?>

                            <button class="unlock" type="submit" name="action" value="unlock_login">Unlock Login</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
</body>
</html>

