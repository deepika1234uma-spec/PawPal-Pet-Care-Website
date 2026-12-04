<?php
session_start();
if (!isset($_SESSION["user"])) {
    header("Location: ../auth/login.php");
    exit;
}

include "../config/dp.php";

$userId = (int)($_SESSION["user"]["id"] ?? 0);
$flash = "";
$flashType = "ok";

function ensureUsersNameColumn(mysqli $conn): void {
    $c = $conn->query("SHOW COLUMNS FROM users LIKE 'name'");
    if ($c && $c->num_rows > 0) return;
    $conn->query("ALTER TABLE users ADD COLUMN name VARCHAR(190) NULL");
}

function ensureUsersMobileColumn(mysqli $conn): void {
    $c = $conn->query("SHOW COLUMNS FROM users LIKE 'mobile_no'");
    if ($c && $c->num_rows > 0) return;
    $conn->query("ALTER TABLE users ADD COLUMN mobile_no VARCHAR(20) NULL");
}

function normalizeProfileMobile(string $raw): string {
    $digits = preg_replace('/\D+/', '', trim($raw));
    if ($digits === "") return "";

    // Default: accept India 10-digit and store +91XXXXXXXXXX.
    if (preg_match('/^[6-9][0-9]{9}$/', $digits)) {
        return "+91" . $digits;
    }

    // Intl: store +{10-15 digits}.
    if (strlen($digits) >= 10 && strlen($digits) <= 15 && $digits[0] !== "0") {
        return "+" . $digits;
    }

    return "";
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["update_name"])) {
    $newName = trim((string)($_POST["profile_name"] ?? ""));
    if ($newName === "") {
        $_SESSION["profile_flash"] = ["type" => "err", "msg" => "Please enter your name."];
        header("Location: user_profile.php");
        exit;
    }
    $nameLen = function_exists("mb_strlen") ? mb_strlen($newName) : strlen($newName);
    if ($nameLen > 60) {
        $_SESSION["profile_flash"] = ["type" => "err", "msg" => "Name is too long (max 60 characters)."];
        header("Location: user_profile.php");
        exit;
    }
    ensureUsersNameColumn($conn);
    $u = $conn->prepare("UPDATE users SET name = ? WHERE id = ?");
    $u->bind_param("si", $newName, $userId);
    if ($u->execute()) {
        $_SESSION["user"]["name"] = $newName;
        $_SESSION["profile_flash"] = ["type" => "ok", "msg" => "Name updated."];
        header("Location: user_profile.php");
        exit;
    }
    $flash = "Unable to update name right now.";
    $flashType = "err";
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["update_mobile"])) {
    $rawMobile = trim((string)($_POST["profile_mobile"] ?? ""));
    $normalized = normalizeProfileMobile($rawMobile);
    if ($normalized === "") {
        $_SESSION["profile_flash"] = ["type" => "err", "msg" => "Enter a valid mobile number (10 digits for India or 10-15 digits for other countries)."];
        header("Location: user_profile.php");
        exit;
    }

    ensureUsersMobileColumn($conn);
    $u = $conn->prepare("UPDATE users SET mobile_no = ? WHERE id = ?");
    $u->bind_param("si", $normalized, $userId);
    if ($u->execute()) {
        $_SESSION["user"]["mobile_no"] = $normalized;
        $_SESSION["profile_flash"] = ["type" => "ok", "msg" => "Mobile number updated."];
        header("Location: user_profile.php");
        exit;
    }
    $flash = "Unable to update mobile number right now.";
    $flashType = "err";
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_FILES["profile_photo"])) {
    $file = $_FILES["profile_photo"];
    if ($file["error"] !== UPLOAD_ERR_OK) {
        $flash = "Upload failed. Please try again.";
        $flashType = "err";
    } else {
        $ext = strtolower(pathinfo($file["name"], PATHINFO_EXTENSION));
        $allowed = ["jpg", "jpeg", "png", "webp"];
        if (!in_array($ext, $allowed, true)) {
            $flash = "Only JPG, PNG, or WEBP images are allowed.";
            $flashType = "err";
        } else {
            $targetDir = __DIR__ . "/../assets/images/profiles";
            if (!is_dir($targetDir)) {
                mkdir($targetDir, 0777, true);
            }
            $newName = "user_" . $userId . "_" . time() . "." . $ext;
            $targetPath = $targetDir . "/" . $newName;
            if (move_uploaded_file($file["tmp_name"], $targetPath)) {
                $dbPath = "../assets/images/profiles/" . $newName;
                $u = $conn->prepare("UPDATE users SET profile_image = ? WHERE id = ?");
                $u->bind_param("si", $dbPath, $userId);
                if ($u->execute()) {
                    $_SESSION["user"]["profile_image"] = $dbPath;
                    $_SESSION["profile_flash"] = ["type" => "ok", "msg" => "Profile photo updated."];
                    header("Location: user_profile.php");
                    exit;
                } else {
                    $flash = "Image saved but database update failed.";
                    $flashType = "err";
                }
            } else {
                $flash = "Could not save image file.";
                $flashType = "err";
            }
        }
    }
}

if (isset($_SESSION["profile_flash"])) {
    $flash = $_SESSION["profile_flash"]["msg"] ?? "";
    $flashType = $_SESSION["profile_flash"]["type"] ?? "ok";
    unset($_SESSION["profile_flash"]);
}

include "header.php";

$currentImage = $_SESSION["user"]["profile_image"] ?? "";
if (!$currentImage) {
    $currentImage = "../assets/images/profiles/default-avatar.svg";
}
?>

<div class="profile-wrap">
    <h2>My Profile</h2>
    <?php if ($flash): ?>
        <p class="flash <?php echo $flashType; ?>"><?php echo htmlspecialchars($flash); ?></p>
    <?php endif; ?>
    <div class="profile-card">
        <img src="<?php echo htmlspecialchars($currentImage); ?>" onerror="this.onerror=null;this.src='../assets/images/profiles/default-avatar.svg';" alt="Profile image" class="profile-photo">
        <h3><?php echo htmlspecialchars($_SESSION["user"]["name"] ?? "User"); ?></h3>
        <p><?php echo htmlspecialchars($_SESSION["user"]["email"] ?? ""); ?></p>

        <form method="post" class="name-form">
            <input type="hidden" name="update_name" value="1">
            <input type="text" name="profile_name" maxlength="60" placeholder="Your name" value="<?php echo htmlspecialchars((string)($_SESSION['user']['name'] ?? '')); ?>" required>
            <button type="submit">Update Name</button>
        </form>

        <form method="post" class="mobile-form">
            <input type="hidden" name="update_mobile" value="1">
            <input type="text" name="profile_mobile" maxlength="20" placeholder="Mobile number" value="<?php echo htmlspecialchars((string)($_SESSION['user']['mobile_no'] ?? '')); ?>" required>
            <button type="submit">Update Mobile</button>
        </form>

        <form method="post" enctype="multipart/form-data" class="photo-form">
            <input type="file" name="profile_photo" accept=".jpg,.jpeg,.png,.webp" required>
            <button type="submit">Upload Photo</button>
        </form>
    </div>
</div>

<style>
.profile-wrap{padding:24px;background:#fff7ef}
.profile-card{max-width:420px;margin:0 auto;background:#fff;border-radius:12px;padding:20px;box-shadow:0 4px 16px rgba(0,0,0,.08);text-align:center}
.profile-photo{width:120px;height:120px;border-radius:50%;object-fit:cover;border:3px solid #e2e8f0;margin-bottom:10px}
.name-form{display:grid;gap:10px;margin-top:12px}
.name-form input,.name-form button{padding:10px;border-radius:8px}
.name-form input{border:1px solid #cbd5e1}
.name-form button{border:none;background:#1d4ed8;color:#fff;cursor:pointer}
.mobile-form{display:grid;gap:10px;margin-top:10px}
.mobile-form input,.mobile-form button{padding:10px;border-radius:8px}
.mobile-form input{border:1px solid #cbd5e1}
.mobile-form button{border:none;background:#0ea5e9;color:#fff;cursor:pointer}
.photo-form{display:grid;gap:10px;margin-top:12px}
.photo-form input,.photo-form button{padding:10px;border-radius:8px}
.photo-form input{border:1px solid #cbd5e1}
.photo-form button{border:none;background:#0f766e;color:#fff;cursor:pointer}
.flash{padding:10px;border-radius:8px;text-align:center;max-width:420px;margin:10px auto}
.flash.ok{background:#dcfce7;color:#166534}
.flash.err{background:#fee2e2;color:#991b1b}
</style>

<?php include "footer.php"; ?>
