<?php
session_start();
include "../config/dp.php";

$error = "";

function ensureProviderColumn(mysqli $conn): bool {
    $exists = $conn->query("SHOW COLUMNS FROM users LIKE 'is_provider'");
    if ($exists && $exists->num_rows > 0) {
        return true;
    }
    return (bool)$conn->query("ALTER TABLE users ADD COLUMN is_provider TINYINT(1) NOT NULL DEFAULT 0");
}

function ensureUserMobileColumn(mysqli $conn): bool {
    $exists = $conn->query("SHOW COLUMNS FROM users LIKE 'mobile_no'");
    if (!$exists || $exists->num_rows < 1) {
        return (bool)$conn->query("ALTER TABLE users ADD COLUMN mobile_no VARCHAR(20) NULL");
    }
    return (bool)$conn->query("ALTER TABLE users MODIFY COLUMN mobile_no VARCHAR(20) NULL");
}

function onlyDigits(string $raw): string {
    return preg_replace('/\D+/', '', $raw);
}

function isSimpleSequentialDigits(string $digits): bool {
    if (strlen($digits) < 6) {
        return false;
    }
    $asc = "01234567890123456789";
    $desc = "98765432109876543210";
    return strpos($asc, $digits) !== false || strpos($desc, $digits) !== false;
}

function isClearlyInvalidDigits(string $digits): bool {
    if ($digits === "") return true;
    if (preg_match('/^(\d)\1+$/', $digits)) return true;
    if (isSimpleSequentialDigits($digits)) return true;
    return false;
}

function normalizeMobile(string $country, string $mobileRaw, ?string &$message): string {
    $country = strtoupper(trim($country));
    $raw = trim($mobileRaw);
    $digits = onlyDigits($raw);

    if ($country === "IN") {
        if (!preg_match('/^[6-9][0-9]{9}$/', $digits)) {
            $message = "India mobile must be exactly 10 digits and start with 6-9.";
            return "";
        }
        if (isClearlyInvalidDigits($digits)) {
            $message = "Enter a real valid India mobile number.";
            return "";
        }
        return "+91" . $digits;
    }

    if (strlen($digits) < 10 || strlen($digits) > 15) {
        $message = "Other-country mobile must be 10 to 15 digits.";
        return "";
    }
    if ($digits[0] === "0") {
        $message = "Other-country mobile cannot start with 0.";
        return "";
    }
    if (isClearlyInvalidDigits($digits)) {
        $message = "Enter a real valid mobile number.";
        return "";
    }
    return "+" . $digits;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $name = trim($_POST["name"] ?? "");
    $email = trim($_POST["email"] ?? "");
    $mobileCountry = strtoupper(trim($_POST["mobile_country"] ?? "IN"));
    if (!in_array($mobileCountry, ["IN", "INTL"], true)) {
        $mobileCountry = "IN";
    }
    $mobile = trim($_POST["mobile_no"] ?? "");
    $password = $_POST["password"] ?? "";
    $confirmPassword = $_POST["confirm_password"] ?? "";

    if ($name === "" || $email === "" || $mobile === "" || $password === "" || $confirmPassword === "") {
        $error = "Please fill all fields.";
    } elseif (!preg_match('/^[a-zA-Z ]{2,60}$/', $name)) {
        $error = "Name must be 2-60 letters only.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Please enter a valid email.";
    } elseif ($password !== $confirmPassword) {
        $error = "Password and confirm password do not match.";
    } elseif (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^a-zA-Z0-9]).{8,72}$/', $password)) {
        $error = "Password must be 8+ chars with uppercase, lowercase, number, and special character.";
    } elseif (!ensureUserMobileColumn($conn)) {
        $error = "Unable to prepare registration fields. Please try again.";
    } elseif (!ensureProviderColumn($conn)) {
        $error = "Unable to prepare registration fields. Please try again.";
    } else {
        $mobileError = null;
        $normalizedMobile = normalizeMobile($mobileCountry, $mobile, $mobileError);
        if ($normalizedMobile === "") {
            $error = $mobileError ?? "Invalid mobile number.";
        } else {
            $check = $conn->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
            $check->bind_param("s", $email);
            $check->execute();
            $existsEmail = $check->get_result()->fetch_assoc();

            if ($existsEmail) {
                $error = "Email is already registered.";
            } else {
                $legacyIndia = "";
                if ($mobileCountry === "IN") {
                    $legacyIndia = substr($normalizedMobile, 3);
                    $checkMobile = $conn->prepare("SELECT id FROM users WHERE mobile_no = ? OR mobile_no = ? LIMIT 1");
                    $checkMobile->bind_param("ss", $normalizedMobile, $legacyIndia);
                } else {
                    $checkMobile = $conn->prepare("SELECT id FROM users WHERE mobile_no = ? LIMIT 1");
                    $checkMobile->bind_param("s", $normalizedMobile);
                }
                $checkMobile->execute();
                $existsMobile = $checkMobile->get_result()->fetch_assoc();

                if ($existsMobile) {
                    $error = "Mobile number is already registered.";
                } else {
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $isProvider = strtolower($email) === "deepika567890email.com@gmail.com" ? 1 : 0;
                    $hasName = false;
                    $colRes = $conn->query("SHOW COLUMNS FROM users LIKE 'name'");
                    if ($colRes && $colRes->num_rows > 0) {
                        $hasName = true;
                    }

                    if ($hasName) {
                        $stmt = $conn->prepare("INSERT INTO users (name, email, mobile_no, password, is_provider) VALUES (?, ?, ?, ?, ?)");
                    } else {
                        $stmt = $conn->prepare("INSERT INTO users (username, email, mobile_no, password, is_provider) VALUES (?, ?, ?, ?, ?)");
                    }
                    $stmt->bind_param("ssssi", $name, $email, $normalizedMobile, $hash, $isProvider);
                    $stmt->execute();
                    header("Location: login.php");
                    exit;
                }
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Register | PawPal</title>
    <link rel="stylesheet" href="../assets/css/style_v2.css">
</head>
<body>

<div class="login-container">
    <form method="POST">
        <h2>🐾 PawPal - Create Account</h2>
        <?php if ($error): ?>
            <p style="background:#fee2e2;color:#991b1b;padding:8px 10px;border-radius:8px;margin-bottom:10px;"><?php echo htmlspecialchars($error); ?></p>
        <?php endif; ?>
        <input type="text" name="name" placeholder="Name" required value="<?php echo htmlspecialchars($_POST['name'] ?? ''); ?>">
        <input type="email" name="email" placeholder="Email" required value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>">
        <select name="mobile_country" id="mobileCountry" required>
            <option value="IN" <?php echo (strtoupper($_POST['mobile_country'] ?? 'IN') === 'IN') ? 'selected' : ''; ?>>India (+91)</option>
            <option value="INTL" <?php echo (strtoupper($_POST['mobile_country'] ?? '') === 'INTL') ? 'selected' : ''; ?>>Other Countries</option>
        </select>
        <input type="text" name="mobile_no" id="mobileNo" placeholder="10-digit Indian number" required value="<?php echo htmlspecialchars($_POST['mobile_no'] ?? ''); ?>">
        <input type="password" name="password" placeholder="Password" required>
        <input type="password" name="confirm_password" placeholder="Confirm Password" required>
        <button type="submit" name="register">Register</button>
        <p style="margin-top:10px;font-size:14px;">Already have an account? <a href="login.php">Login</a></p>
    </form>
</div>

<script>
function applyMobileRules() {
    const countryEl = document.getElementById("mobileCountry");
    const mobileEl = document.getElementById("mobileNo");
    if (!countryEl || !mobileEl) return;

    const country = (countryEl.value || "IN").toUpperCase();
    if (country === "IN") {
        mobileEl.placeholder = "10-digit Indian number";
        mobileEl.pattern = "[6-9][0-9]{9}";
        mobileEl.maxLength = 10;
    } else {
        mobileEl.placeholder = "Enter number with country digits (10-15)";
        mobileEl.removeAttribute("pattern");
        mobileEl.maxLength = 18;
    }
}
document.getElementById("mobileCountry").addEventListener("change", applyMobileRules);
applyMobileRules();
</script>

</body>
</html>
