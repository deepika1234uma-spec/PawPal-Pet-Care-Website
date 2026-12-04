<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
session_start();

include '../config/dp.php';

const PROVIDER_EMAIL = 'deepika567890email.com@gmail.com';

function ensureLoginLockColumns(mysqli $conn): void {
    $needAttempts = true;
    $needLockUntil = true;

    $c1 = $conn->query("SHOW COLUMNS FROM users LIKE 'failed_login_attempts'");
    if ($c1 && $c1->num_rows > 0) {
        $needAttempts = false;
    }

    $c2 = $conn->query("SHOW COLUMNS FROM users LIKE 'lock_until'");
    if ($c2 && $c2->num_rows > 0) {
        $needLockUntil = false;
    }

    if (!$needAttempts && !$needLockUntil) {
        return;
    }

    $parts = [];
    if ($needAttempts) {
        $parts[] = "ADD COLUMN failed_login_attempts INT NOT NULL DEFAULT 0";
    }
    if ($needLockUntil) {
        $parts[] = "ADD COLUMN lock_until DATETIME NULL DEFAULT NULL";
    }

    if ($parts) {
        $sql = "ALTER TABLE users " . implode(", ", $parts);
        $conn->query($sql);
    }
}

function ensureAccountFreezeColumns(mysqli $conn): void {
    $needFrozen = true;
    $needReason = true;

    $c1 = $conn->query("SHOW COLUMNS FROM users LIKE 'is_frozen'");
    if ($c1 && $c1->num_rows > 0) {
        $needFrozen = false;
    }

    $c2 = $conn->query("SHOW COLUMNS FROM users LIKE 'freeze_reason'");
    if ($c2 && $c2->num_rows > 0) {
        $needReason = false;
    }

    if (!$needFrozen && !$needReason) {
        return;
    }

    $parts = [];
    if ($needFrozen) {
        $parts[] = "ADD COLUMN is_frozen TINYINT(1) NOT NULL DEFAULT 0";
    }
    if ($needReason) {
        $parts[] = "ADD COLUMN freeze_reason VARCHAR(255) NULL";
    }
    if ($parts) {
        $sql = "ALTER TABLE users " . implode(", ", $parts);
        $conn->query($sql);
    }
}

function ensureProviderColumns(mysqli $conn): void {
    $needProvider = true;
    $c = $conn->query("SHOW COLUMNS FROM users LIKE 'is_provider'");
    if ($c && $c->num_rows > 0) {
        $needProvider = false;
    }
    if ($needProvider) {
        $conn->query("ALTER TABLE users ADD COLUMN is_provider TINYINT(1) NOT NULL DEFAULT 0");
    }
}

ensureLoginLockColumns($conn);
ensureAccountFreezeColumns($conn);
ensureProviderColumns($conn);
$hasAttemptsCol = false;
$hasLockUntilCol = false;
$hasFrozenCol = false;
$hasFreezeReasonCol = false;
$t1 = $conn->query("SHOW COLUMNS FROM users LIKE 'failed_login_attempts'");
if ($t1 && $t1->num_rows > 0) {
    $hasAttemptsCol = true;
}
$t2 = $conn->query("SHOW COLUMNS FROM users LIKE 'lock_until'");
if ($t2 && $t2->num_rows > 0) {
    $hasLockUntilCol = true;
}
$t3 = $conn->query("SHOW COLUMNS FROM users LIKE 'is_frozen'");
if ($t3 && $t3->num_rows > 0) {
    $hasFrozenCol = true;
}
$t4 = $conn->query("SHOW COLUMNS FROM users LIKE 'freeze_reason'");
if ($t4 && $t4->num_rows > 0) {
    $hasFreezeReasonCol = true;
}
$canUseLockout = $hasAttemptsCol && $hasLockUntilCol;

$email = trim((string)($_POST['email'] ?? ''));
$password = (string)($_POST['password'] ?? '');

if ($email === '' || $password === '') {
    $_SESSION['login_error'] = 'Please enter email and password.';
    $_SESSION['login_email'] = $email;
    header('Location: login.php');
    exit;
}

$stmt = $conn->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
$stmt->bind_param("s", $email);
$stmt->execute();
$result = $stmt->get_result();

if (mysqli_num_rows($result) == 1) {
    $user = mysqli_fetch_assoc($result);

    if ($hasFrozenCol && (int)($user['is_frozen'] ?? 0) === 1) {
        $reason = "";
        if ($hasFreezeReasonCol) {
            $reason = trim((string)($user["freeze_reason"] ?? ""));
        }
        $_SESSION['login_error'] = $reason !== ""
            ? "Your account is frozen by admin. Reason: {$reason}"
            : "Your account is frozen by admin. Contact support.";
        $_SESSION['login_email'] = $email;
        header('Location: login.php');
        exit;
    }

    $isLocked = false;
    $remainingSeconds = 0;

    if ($canUseLockout && !empty($user['lock_until'])) {
        $lockTs = strtotime((string)$user['lock_until']);
        if ($lockTs !== false && $lockTs > time()) {
            $isLocked = true;
            $remainingSeconds = (int)max(1, $lockTs - time());
        }
    }

    if ($isLocked) {
        $wait = (int)ceil($remainingSeconds / 60);
        $_SESSION['login_error'] = "Account is frozen due to multiple failed attempts. Try again in {$wait} minute(s).";
        $_SESSION['login_email'] = $email;
        header('Location: login.php');
        exit;
    }

if (password_verify($password, $user['password'])) {
        if ($canUseLockout) {
            $reset = $conn->prepare("UPDATE users SET failed_login_attempts = 0, lock_until = NULL WHERE id = ?");
            if ($reset) {
                $reset->bind_param("i", $user['id']);
                $reset->execute();
            }
        }

        $displayName = trim((string)($user['name'] ?? ''));
        if ($displayName === '' && isset($user['username'])) {
            $displayName = trim((string)$user['username']);
        }
        if ($displayName === '' && isset($user['email'])) {
            $parts = explode('@', (string)$user['email']);
            $displayName = $parts[0] ?? 'User';
        }
        if ($displayName === '') {
            $displayName = 'User';
        }

        $_SESSION['user'] = [
            'id' => $user['id'],
            'name' => $displayName,
            'email' => $user['email'],
            'mobile_no' => $user['mobile_no'] ?? '',
            'is_admin' => (int)($user['is_admin'] ?? 0),
            'is_provider' => (int)($user['is_provider'] ?? 0),
            'profile_image' => $user['profile_image'] ?? ''
        ];

        $emailLower = strtolower(trim((string)($user['email'] ?? '')));
        $isAdmin = ((int)($user['is_admin'] ?? 0) === 1) || ($emailLower === 'admin@pawpal.com');
        $isProvider = ((int)($user['is_provider'] ?? 0) === 1) || ($emailLower === strtolower(PROVIDER_EMAIL));
        if ($isAdmin) {
            header('Location: ../admin/dashboard.php');
        } elseif ($isProvider) {
            // Provider/company dashboard
            $_SESSION['user']['is_provider'] = 1;
            $mark = $conn->prepare("UPDATE users SET is_provider = 1 WHERE id = ?");
            if ($mark) {
                $mark->bind_param("i", $user['id']);
                $mark->execute();
            }
            header('Location: ../provider/dashboard.php');
        } else {
            header('Location: ../user/dashboard.php');
        }
        exit;
    } else {
        if ($canUseLockout) {
            $attempts = (int)($user['failed_login_attempts'] ?? 0) + 1;

            if ($attempts >= 3) {
                $lock = $conn->prepare("UPDATE users SET failed_login_attempts = 3, lock_until = DATE_ADD(NOW(), INTERVAL 1 MINUTE) WHERE id = ?");
                if ($lock) {
                    $lock->bind_param("i", $user['id']);
                    $lock->execute();
                }
                $_SESSION['login_error'] = 'Wrong password. Account frozen for 1 minute after 3 failed attempts.';
            } else {
                $upd = $conn->prepare("UPDATE users SET failed_login_attempts = ? WHERE id = ?");
                if ($upd) {
                    $upd->bind_param("ii", $attempts, $user['id']);
                    $upd->execute();
                }
                $left = 3 - $attempts;
                $_SESSION['login_error'] = "Wrong password. {$left} attempt(s) left before 1 minute freeze.";
            }
        } else {
            $_SESSION['login_error'] = 'Wrong password. Please try again.';
        }

        $_SESSION['login_email'] = $email;
        header('Location: login.php');
        exit;
    }
}

$_SESSION['login_error'] = 'User not found.';
$_SESSION['login_email'] = $email;
header('Location: login.php');
exit;
