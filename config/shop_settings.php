<?php
function ensureShopSettingsTable($conn) {
    $conn->query("
        CREATE TABLE IF NOT EXISTS shop_settings (
            setting_key VARCHAR(64) PRIMARY KEY,
            setting_value VARCHAR(255) NOT NULL
        )
    ");
}

function ensureShopSettingsAuditTable($conn) {
    $conn->query("
        CREATE TABLE IF NOT EXISTS shop_settings_audit (
            id INT AUTO_INCREMENT PRIMARY KEY,
            admin_id INT NULL,
            admin_email VARCHAR(190) NULL,
            old_settings TEXT NULL,
            new_settings TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

function ensureShopCouponsTable($conn) {
    $conn->query("
        CREATE TABLE IF NOT EXISTS shop_coupons (
            id INT AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(40) UNIQUE NOT NULL,
            type ENUM('flat','percent') NOT NULL,
            value DECIMAL(10,2) NOT NULL,
            min_subtotal DECIMAL(10,2) DEFAULT 0,
            max_uses INT DEFAULT 0,
            used_count INT DEFAULT 0,
            is_active TINYINT(1) DEFAULT 1,
            expires_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

function findActiveCoupon($conn, $code) {
    ensureShopCouponsTable($conn);
    $stmt = $conn->prepare("
        SELECT id, code, type, value, min_subtotal, max_uses, used_count, is_active, expires_at
        FROM shop_coupons
        WHERE code = ? AND is_active = 1
        LIMIT 1
    ");
    $stmt->bind_param("s", $code);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) return null;
    if (!empty($row["expires_at"]) && strtotime($row["expires_at"]) < time()) return null;
    if ((int)$row["max_uses"] > 0 && (int)$row["used_count"] >= (int)$row["max_uses"]) return null;
    return $row;
}

function incrementCouponUsage($conn, $couponId) {
    $stmt = $conn->prepare("UPDATE shop_coupons SET used_count = used_count + 1 WHERE id = ?");
    $stmt->bind_param("i", $couponId);
    $stmt->execute();
}

function ensureUserAddressesTable($conn) {
    $conn->query("
        CREATE TABLE IF NOT EXISTS user_addresses (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            label VARCHAR(60) NOT NULL,
            address VARCHAR(255) NOT NULL,
            is_default TINYINT(1) DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

function getUserAddresses($conn, $userId) {
    ensureUserAddressesTable($conn);
    $stmt = $conn->prepare("SELECT id, label, address, is_default FROM user_addresses WHERE user_id = ? ORDER BY is_default DESC, created_at DESC");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    while ($r = $res->fetch_assoc()) $rows[] = $r;
    return $rows;
}

function shopOrdersHasShippingAddressColumn($conn) {
    $res = $conn->query("SHOW COLUMNS FROM shop_orders LIKE 'shipping_address'");
    return (bool)($res && $res->num_rows > 0);
}

function getRecentOrderAddresses($conn, $userId, $limit = 5) {
    $userId = (int)$userId;
    if ($userId < 1) return [];
    if (!shopOrdersHasShippingAddressColumn($conn)) return [];

    $limit = (int)$limit;
    if ($limit < 1) $limit = 1;
    if ($limit > 10) $limit = 10;

    $stmt = $conn->prepare("
        SELECT shipping_address
        FROM shop_orders
        WHERE user_id = ? AND shipping_address IS NOT NULL AND shipping_address <> ''
        ORDER BY created_at DESC
        LIMIT {$limit}
    ");
    if (!$stmt) return [];
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();

    $seen = [];
    $rows = [];
    while ($r = $res->fetch_assoc()) {
        $addr = trim((string)($r["shipping_address"] ?? ""));
        if ($addr === "") continue;
        if (isset($seen[$addr])) continue;
        $seen[$addr] = true;
        $rows[] = $addr;
    }
    return $rows;
}

function addUserAddress($conn, $userId, $label, $address, $isDefault = false) {
    ensureUserAddressesTable($conn);
    if ($isDefault) {
        $u = $conn->prepare("UPDATE user_addresses SET is_default = 0 WHERE user_id = ?");
        $u->bind_param("i", $userId);
        $u->execute();
    }
    $stmt = $conn->prepare("INSERT INTO user_addresses (user_id, label, address, is_default) VALUES (?, ?, ?, ?)");
    $isDefaultInt = $isDefault ? 1 : 0;
    $stmt->bind_param("issi", $userId, $label, $address, $isDefaultInt);
    $stmt->execute();
}

function ensureDeliverySlotsTable($conn) {
    $conn->query("
        CREATE TABLE IF NOT EXISTS delivery_slots (
            id INT AUTO_INCREMENT PRIMARY KEY,
            slot_label VARCHAR(120) NOT NULL,
            slot_date DATE NULL,
            start_time TIME NULL,
            end_time TIME NULL,
            is_active TINYINT(1) DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

function getActiveDeliverySlots($conn) {
    ensureDeliverySlotsTable($conn);
    $rows = [];
    $q = $conn->query("SELECT id, slot_label, slot_date, start_time, end_time FROM delivery_slots WHERE is_active = 1 ORDER BY slot_date IS NULL, slot_date, start_time");
    if ($q) {
        while ($r = $q->fetch_assoc()) $rows[] = $r;
    }
    return $rows;
}

function setShopSetting($conn, $key, $value) {
    ensureShopSettingsTable($conn);
    $stmt = $conn->prepare("
        INSERT INTO shop_settings (setting_key, setting_value)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ");
    $stmt->bind_param("ss", $key, $value);
    $stmt->execute();
}

function getShopSetting($conn, $key, $default) {
    ensureShopSettingsTable($conn);
    $stmt = $conn->prepare("SELECT setting_value FROM shop_settings WHERE setting_key = ?");
    $stmt->bind_param("s", $key);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    if ($res && isset($res["setting_value"])) {
        return $res["setting_value"];
    }
    return $default;
}

function getShopSettings($conn) {
    $settings = [];
    $settings["gst_rate"] = (float)getShopSetting($conn, "gst_rate", "18");
    $settings["shipping_fee"] = (float)getShopSetting($conn, "shipping_fee", "50");
    $settings["discount_type"] = (string)getShopSetting($conn, "discount_type", "none");
    $settings["discount_value"] = (float)getShopSetting($conn, "discount_value", "0");
    $settings["company_name"] = (string)getShopSetting($conn, "company_name", "PawPal Pet Shop");
    $settings["company_address"] = (string)getShopSetting($conn, "company_address", "Address not set");
    $settings["company_phone"] = (string)getShopSetting($conn, "company_phone", "Phone not set");
    $settings["company_gstin"] = (string)getShopSetting($conn, "company_gstin", "GSTIN not set");
    $settings["low_stock_threshold"] = (int)getShopSetting($conn, "low_stock_threshold", "5");
    return $settings;
}

function computeShopTotals($subtotal, $settings, $coupon = null) {
    $gstRate = max(0, (float)($settings["gst_rate"] ?? 0));
    $shipping = max(0, (float)($settings["shipping_fee"] ?? 0));
    $discountType = strtolower((string)($settings["discount_type"] ?? "none"));
    $discountValue = max(0, (float)($settings["discount_value"] ?? 0));
    $gstAmount = $subtotal * ($gstRate / 100.0);
    $discountBase = 0.0;
    if ($discountType === "flat") {
        $discountBase = min($discountValue, $subtotal);
    } elseif ($discountType === "percent") {
        $discountBase = $subtotal * ($discountValue / 100.0);
    }
    $discountCoupon = 0.0;
    if (is_array($coupon) && isset($coupon["type"], $coupon["value"])) {
        if (($coupon["type"] ?? "") === "flat") {
            $discountCoupon = min((float)$coupon["value"], $subtotal);
        } elseif (($coupon["type"] ?? "") === "percent") {
            $discountCoupon = $subtotal * ((float)$coupon["value"] / 100.0);
        }
    }
    $discount = min($subtotal, $discountBase + $discountCoupon);
    $total = $subtotal + $gstAmount + $shipping - $discount;
    if ($total < 0) $total = 0.0;
    return [
        "gst_rate" => $gstRate,
        "gst_amount" => $gstAmount,
        "shipping" => $shipping,
        "discount" => $discount,
        "discount_base" => $discountBase,
        "discount_coupon" => $discountCoupon,
        "total" => $total
    ];
}

function logShopSettingsChange($conn, $adminId, $adminEmail, $oldSettings, $newSettings) {
    ensureShopSettingsAuditTable($conn);
    $oldJson = json_encode($oldSettings, JSON_UNESCAPED_UNICODE);
    $newJson = json_encode($newSettings, JSON_UNESCAPED_UNICODE);
    $stmt = $conn->prepare("
        INSERT INTO shop_settings_audit (admin_id, admin_email, old_settings, new_settings)
        VALUES (?, ?, ?, ?)
    ");
    $stmt->bind_param("isss", $adminId, $adminEmail, $oldJson, $newJson);
    $stmt->execute();
}
