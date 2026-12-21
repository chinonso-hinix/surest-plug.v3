<?php
/**
 * Public announcement and safe site configuration settings.
 * Only allowlisted operational settings are readable or writable here.
 */
require_once __DIR__ . '/../includes/auth.php';
header('Content-Type: application/json; charset=utf-8');

function siteSettingsJson(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}
function siteSettingsAllowed(): array {
    return [
        'announcement_headline', 'announcement_enabled',
        'bank_name', 'bank_account_number', 'bank_account_name', 'contact_whatsapp'
    ];
}
try {
    $pdo = getDBConnection();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET') {
        $user = getCurrentUser();
        $keys = siteSettingsAllowed();
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ($placeholders)");
        $stmt->execute($keys);
        $settings = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }
        // Bank details are shown only to signed-in users; no secret provider settings are returned.
        if (!$user) {
            unset($settings['bank_name'], $settings['bank_account_number'], $settings['bank_account_name'], $settings['contact_whatsapp']);
        }
        if (($user['role'] ?? '') === 'admin') {
            $settings['announcement_enabled'] = !isset($settings['announcement_enabled']) || !in_array(strtolower((string)$settings['announcement_enabled']), ['0', 'false', 'off'], true);
        }
        siteSettingsJson(['success' => true, 'settings' => $settings]);
    }
    if ($method === 'POST') {
        $user = getCurrentUser();
        if (!$user || ($user['role'] ?? '') !== 'admin') siteSettingsJson(['success' => false, 'error' => 'Administrator access required.'], 403);
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) siteSettingsJson(['success' => false, 'error' => 'Valid settings are required.'], 400);
        $allowed = siteSettingsAllowed();
        $values = [];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $input)) continue;
            $value = $input[$key];
            if ($key === 'announcement_enabled') $value = $value ? '1' : '0';
            else $value = trim((string)$value);
            if (strlen((string)$value) > 2000) siteSettingsJson(['success' => false, 'error' => 'A setting value is too long.'], 400);
            $values[$key] = (string)$value;
        }
        if (!$values) siteSettingsJson(['success' => false, 'error' => 'No supported settings were supplied.'], 400);
        $stmt = $pdo->prepare(
            "INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()"
        );
        $pdo->beginTransaction();
        foreach ($values as $key => $value) $stmt->execute([$key, $value]);
        $pdo->commit();
        siteSettingsJson(['success' => true, 'settings' => $values]);
    }
    siteSettingsJson(['success' => false, 'error' => 'Method not allowed.'], 405);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Site settings API error: ' . $e->getMessage());
    siteSettingsJson(['success' => false, 'error' => 'Site settings could not be loaded or saved.'], 500);
}
