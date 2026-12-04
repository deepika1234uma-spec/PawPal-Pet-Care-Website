<?php

if (!defined('PROVIDER_EMAIL')) {
    define('PROVIDER_EMAIL', 'deepika567890email.com@gmail.com');
}

function ensureProviderUnavailableTable(mysqli $conn): void {
    $conn->query("
        CREATE TABLE IF NOT EXISTS provider_unavailable (
            id INT AUTO_INCREMENT PRIMARY KEY,
            provider_email VARCHAR(190) NOT NULL,
            service_type VARCHAR(30) NOT NULL,
            day_date DATE NOT NULL,
            reason VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_provider_service_day (provider_email, service_type, day_date)
        )
    ");
}

function normalizeProviderServiceType(string $raw): string {
    $s = strtolower(trim($raw));
    if (in_array($s, ["health", "grooming", "petcare"], true)) return $s;
    return "health";
}

function isProviderBusyOnDate(mysqli $conn, string $serviceType, string $dateYmd, ?string $providerEmail = null): bool {
    ensureProviderUnavailableTable($conn);
    $serviceType = normalizeProviderServiceType($serviceType);
    $providerEmail = strtolower(trim($providerEmail ?: PROVIDER_EMAIL));
    $dateYmd = trim($dateYmd);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateYmd)) return false;

    $stmt = $conn->prepare("SELECT 1 FROM provider_unavailable WHERE provider_email = ? AND service_type = ? AND day_date = ? LIMIT 1");
    $stmt->bind_param("sss", $providerEmail, $serviceType, $dateYmd);
    $stmt->execute();
    $res = $stmt->get_result();
    return $res && $res->num_rows > 0;
}

function getProviderBusyDates(mysqli $conn, string $serviceType, ?string $providerEmail = null): array {
    ensureProviderUnavailableTable($conn);
    $serviceType = normalizeProviderServiceType($serviceType);
    $providerEmail = strtolower(trim($providerEmail ?: PROVIDER_EMAIL));

    $rows = [];
    $stmt = $conn->prepare("SELECT day_date, reason FROM provider_unavailable WHERE provider_email = ? AND service_type = ? ORDER BY day_date ASC");
    $stmt->bind_param("ss", $providerEmail, $serviceType);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
    }
    return $rows;
}
