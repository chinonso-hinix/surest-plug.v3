<?php
/**
 * Surest Plug - International Numbers API
 * Server-authoritative InstantNums integration for InfinityFree/PHP.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/app_config.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/instantnums.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

function intl_json($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function intl_method() {
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

function intl_input() {
    $raw = file_get_contents('php://input');
    if (!$raw) return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function intl_user() {
    $user = getCurrentUser();
    if (!$user) intl_json(['success' => false, 'error' => 'Authentication required.'], 401);
    return $user;
}

function intl_canonical_country($value) {
    $raw = trim((string)$value);
    if ($raw === '') return 'US';
    $str = strtolower(trim(preg_replace('/\\s+/', ' ', preg_replace('/\\(.*?\\)/', '', $raw))));

    // Resolve numeric legacy country IDs against the supplier's live country
    // catalogue first. This avoids ambiguous/stale hardcoded ID-to-country maps.
    if (ctype_digit($raw)) {
        $response = intl_provider('countries');
        if (!empty($response['success'])) {
            $data = isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;
            foreach (['countries', 'items', 'records'] as $wrapper) {
                if (isset($data[$wrapper]) && is_array($data[$wrapper])) { $data = $data[$wrapper]; break; }
            }
            if (is_array($data)) {
                foreach ($data as $countryRow) {
                    if (!is_array($countryRow)) continue;
                    $id = (string)($countryRow['id'] ?? $countryRow['country_id'] ?? $countryRow['country'] ?? '');
                    if ($id !== $raw) continue;
                    $code = strtoupper(trim((string)($countryRow['code'] ?? $countryRow['iso2'] ?? $countryRow['country_code'] ?? $countryRow['country_iso2'] ?? '')));
                    if (preg_match('/^[A-Z]{2}$/', $code)) return $code;
                    $name = strtolower(trim((string)($countryRow['name'] ?? $countryRow['country_name'] ?? '')));
                    if ($name !== '') $str = $name;
                    break;
                }
            }
        }
    }

    // InstantNums expects ISO-3166 alpha-2 country codes. Keep the frontend's
    // existing numeric IDs in the UI/database and translate only for requests.
    $map = [
        'usa'=>'US','us'=>'US','united states'=>'US','united states of america'=>'US','america'=>'US','1'=>'US',
        'uk'=>'GB','gb'=>'GB','united kingdom'=>'GB','great britain'=>'GB','england'=>'GB','2'=>'GB',
        'netherlands'=>'NL','holland'=>'NL','nl'=>'NL','3'=>'NL',
        'latvia'=>'LV','lv'=>'LV','5'=>'LV','sweden'=>'SE','se'=>'SE','6'=>'SE',
        'russia'=>'RU','ru'=>'RU','7'=>'RU','kazakhstan'=>'KZ','kz'=>'KZ',
        'portugal'=>'PT','pt'=>'PT','8'=>'PT','indonesia'=>'ID','id'=>'ID','9'=>'ID',
        'estonia'=>'EE','ee'=>'EE','10'=>'EE','vietnam'=>'VN','vn'=>'VN','11'=>'VN',
        'philippines'=>'PH','ph'=>'PH','12'=>'PH','romania'=>'RO','ro'=>'RO','13'=>'RO',
        'nigeria'=>'NG','ng'=>'NG','14'=>'NG','india'=>'IN','in'=>'IN','15'=>'IN',
        'kenya'=>'KE','ke'=>'KE','16'=>'KE','denmark'=>'DK','dk'=>'DK','19'=>'DK',
        'malaysia'=>'MY','my'=>'MY','20'=>'MY','poland'=>'PL','pl'=>'PL','21'=>'PL',
        'france'=>'FR','fr'=>'FR','23'=>'FR','germany'=>'DE','de'=>'DE','24'=>'DE',
        'ukraine'=>'UA','ua'=>'UA','25'=>'UA','egypt'=>'EG','eg'=>'EG','31'=>'EG',
        'ireland'=>'IE','ie'=>'IE','32'=>'IE','canada'=>'CA','ca'=>'CA','36'=>'CA',
        'ghana'=>'GH','gh'=>'GH','42'=>'GH','argentina'=>'AR','ar'=>'AR','43'=>'AR',
        'cameroon'=>'CM','cm'=>'CM','45'=>'CM','mexico'=>'MX','mx'=>'MX','53'=>'MX',
        'spain'=>'ES','es'=>'ES','55'=>'ES','turkey'=>'TR','tr'=>'TR','60'=>'TR',
        'brazil'=>'BR','br'=>'BR','68'=>'BR','italy'=>'IT','it'=>'IT','79'=>'IT',
        'south africa'=>'ZA','za'=>'ZA','153'=>'ZA','australia'=>'AU','au'=>'AU','159'=>'AU'
    ];
    if (isset($map[$str])) return $map[$str];
    return preg_match('/^[a-z]{2}$/i', $raw) ? strtoupper($raw) : $raw;
}

function intl_canonical_service($value, string $country = ''): string {
    $raw = trim((string)$value);
    if ($raw === '') return '';
    $key = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '', $raw)));
    // Legacy IDs are retained in the UI and order records. InstantNums receives
    // the documented service slug instead.
    $map = [
        '900'=>'whatsapp','whatsapp'=>'whatsapp',
        '901'=>'telegram','telegram'=>'telegram',
        '902'=>'google','google'=>'google','gmail'=>'google','googlegmailyoutube'=>'google',
        '903'=>'instagram','instagram'=>'instagram',
        '904'=>'facebook','facebook'=>'facebook',
        '905'=>'x','twitter'=>'x','x'=>'x','xtwitter'=>'x',
        '906'=>'openai','openai'=>'openai','chatgpt'=>'openai','openaichatgpt'=>'openai',
        '907'=>'netflix','netflix'=>'netflix',
        '908'=>'discord','discord'=>'discord',
        '909'=>'paypal','paypal'=>'paypal',
        '910'=>'snapchat','snapchat'=>'snapchat',
        '911'=>'amazon','amazon'=>'amazon',
        '912'=>'apple','apple'=>'apple',
        '913'=>'linkedin','linkedin'=>'linkedin',
        '914'=>'tinder','tinder'=>'tinder',
        '915'=>'steam','steam'=>'steam',
        '916'=>'uber','uber'=>'uber','ubereats'=>'uber',
        '917'=>'coinbase','coinbase'=>'coinbase',
        '918'=>'binance','binance'=>'binance',
        '919'=>'wechat','wechat'=>'wechat',
        '920'=>'viber','viber'=>'viber',
        '921'=>'line','line'=>'line',
        '922'=>'claude','923'=>'claude','claude'=>'claude','anthropic'=>'claude',
        '924'=>'tiktok','tiktok'=>'tiktok','douyin'=>'tiktok','tiktokdouyin'=>'tiktok',
        '925'=>'spotify','spotify'=>'spotify'
    ];
    if (isset($map[$key])) return $map[$key];

    // Some live service catalogues expose an opaque numeric ID plus a separate
    // slug. Resolve that ID from the same country's live catalogue rather than
    // guessing a supplier identifier or forwarding the numeric ID as a slug.
    if ($country !== '' && (ctype_digit($raw) || preg_match('/^[0-9a-f-]{20,}$/i', $raw))) {
        $response = intl_provider('services', 'GET', ['country' => $country]);
        if (!empty($response['success'])) {
            $data = intl_extract_data($response);
            foreach (['services', 'apps', 'applications', 'items', 'records'] as $wrapper) {
                if (isset($data[$wrapper]) && is_array($data[$wrapper])) { $data = $data[$wrapper]; break; }
            }
            if (is_array($data)) {
                foreach ($data as $item) {
                    if (!is_array($item)) continue;
                    $itemId = (string)($item['id'] ?? $item['service_id'] ?? $item['service'] ?? $item['code'] ?? '');
                    if ($itemId !== $raw) continue;
                    foreach (['slug', 'service', 'service_code', 'code', 'name', 'service_name'] as $slugKey) {
                        $candidate = trim((string)($item[$slugKey] ?? ''));
                        if ($candidate !== '' && !ctype_digit($candidate)) return strtolower($candidate);
                    }
                }
            }
        }
    }
    return strtolower($raw);
}

function intl_get_pricing_config($pdo = null): array {
    $config = [
        'usd_to_ngn_rate' => (float)INSTANTNUMS_USD_TO_NGN_RATE,
        'markup_below_1000_ngn' => (float)INSTANTNUMS_MARKUP_BELOW_1000_NGN,
        'markup_1000_and_above_ngn' => (float)INSTANTNUMS_MARKUP_1000_AND_ABOVE_NGN
    ];
    $pdo = $pdo ?: getDBConnection();
    $pdo->exec("CREATE TABLE IF NOT EXISTS system_settings (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        setting_key VARCHAR(60) NOT NULL UNIQUE,
        setting_value TEXT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $keys = [
        'instantnums_usd_to_ngn_rate' => 'usd_to_ngn_rate',
        'instantnums_markup_below_1000_ngn' => 'markup_below_1000_ngn',
        'instantnums_markup_1000_and_above_ngn' => 'markup_1000_and_above_ngn'
    ];
    $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN (?, ?, ?)");
    $stmt->execute(array_keys($keys));
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $field = $keys[$row['setting_key']] ?? null;
        if ($field !== null && is_numeric($row['setting_value']) && is_finite((float)$row['setting_value'])) {
            $value = (float)$row['setting_value'];
            if ($field === 'usd_to_ngn_rate' ? $value > 0 : $value >= 0) {
                $config[$field] = $value;
            }
        }
    }
    return $config;
}

function intl_calculate_retail_price(float $costUsd, array $config): float {
    if (!is_finite($costUsd) || $costUsd <= 0) return 0.0;
    $supplierNgn = $costUsd * (float)$config['usd_to_ngn_rate'];
    $markup = $supplierNgn < 1000
        ? (float)$config['markup_below_1000_ngn']
        : (float)$config['markup_1000_and_above_ngn'];
    return round($supplierNgn + $markup, 2);
}
function intl_services() {
    return [
        ['id'=>'924','name'=>'TikTok / Douyin'],
        ['id'=>'900','name'=>'WhatsApp'],
        ['id'=>'901','name'=>'Telegram'],
        ['id'=>'902','name'=>'Google / Gmail / YouTube'],
        ['id'=>'903','name'=>'Instagram'],
        ['id'=>'904','name'=>'Facebook'],
        ['id'=>'905','name'=>'X / Twitter'],
        ['id'=>'906','name'=>'OpenAI / ChatGPT'],
        ['id'=>'907','name'=>'Netflix'],
        ['id'=>'908','name'=>'Discord'],
        ['id'=>'909','name'=>'PayPal'],
        ['id'=>'910','name'=>'Snapchat'],
        ['id'=>'911','name'=>'Amazon'],
        ['id'=>'912','name'=>'Apple'],
        ['id'=>'913','name'=>'LinkedIn'],
        ['id'=>'914','name'=>'Tinder'],
        ['id'=>'915','name'=>'Steam'],
        ['id'=>'916','name'=>'Uber / UberEats'],
        ['id'=>'917','name'=>'Coinbase'],
        ['id'=>'918','name'=>'Binance'],
        ['id'=>'919','name'=>'WeChat'],
        ['id'=>'920','name'=>'Viber'],
        ['id'=>'921','name'=>'LINE'],
        ['id'=>'922','name'=>'Claude / Anthropic'],
        ['id'=>'923','name'=>'Claude AI'],
        ['id'=>'925','name'=>'Spotify']
    ];
}

function intl_default_countries() {
    return [
        ['id'=>'1','name'=>'USA'],
        ['id'=>'2','name'=>'United Kingdom (UK)'],
        ['id'=>'3','name'=>'Netherlands'],
        ['id'=>'23','name'=>'France'],
        ['id'=>'24','name'=>'Germany'],
        ['id'=>'68','name'=>'Brazil'],
        ['id'=>'15','name'=>'India'],
        ['id'=>'14','name'=>'Nigeria'],
        ['id'=>'42','name'=>'Ghana'],
        ['id'=>'16','name'=>'Kenya'],
        ['id'=>'36','name'=>'Canada'],
        ['id'=>'159','name'=>'Australia'],
        ['id'=>'55','name'=>'Spain'],
        ['id'=>'79','name'=>'Italy'],
        ['id'=>'53','name'=>'Mexico']
    ];
}

function classifyProviderError($error): string
{
    $message = strtolower(trim((string) $error));

    if ($message === '') {
        return 'PROVIDER_UNAVAILABLE';
    }

    if (
        strpos($message, 'timeout') !== false ||
        strpos($message, 'timed out') !== false ||
        strpos($message, 'connection') !== false ||
        strpos($message, 'curl') !== false
    ) {
        return 'TIMEOUT';
    }

    if (
        strpos($message, 'insufficient') !== false ||
        strpos($message, 'balance') !== false ||
        strpos($message, 'credit') !== false
    ) {
        return 'PROVIDER_INSUFFICIENT_BALANCE';
    }

    if (
        strpos($message, 'invalid') !== false ||
        strpos($message, 'malformed') !== false ||
        strpos($message, 'json') !== false
    ) {
        return 'INVALID_RESPONSE';
    }

    return 'PROVIDER_UNAVAILABLE';
}

function sanitizeProviderError($error): string
{
    $message = trim((string) $error);
    if ($message === '') {
        return 'International number service is temporarily unavailable.';
    }

    $lower = strtolower($message);

    if (
        strpos($lower, 'insufficient') !== false ||
        strpos($lower, 'balance') !== false ||
        strpos($lower, 'credit') !== false
    ) {
        return 'International number service is temporarily unavailable.';
    }

    if (
        strpos($lower, 'timeout') !== false ||
        strpos($lower, 'timed out') !== false ||
        strpos($lower, 'connection') !== false ||
        strpos($lower, 'curl') !== false
    ) {
        return 'Unable to reach international number service.';
    }

    if (
        strpos($lower, 'out of stock') !== false ||
        strpos($lower, 'not available') !== false ||
        strpos($lower, 'unavailable') !== false
    ) {
        return 'The requested number is currently unavailable.';
    }

    return 'International number service is temporarily unavailable.';
}

function intl_provider($endpoint, $method='GET', $payload=[]) {
    return instantnums_request($endpoint, $method, $payload);
}

function intl_error_response($result) {
    $httpCode = (int)($result['_http_code'] ?? 0);
    $raw = (string)($result['error'] ?? '');
    $code = classifyProviderError($raw);
    $message = 'Something went wrong. Please contact support ⚠️';
    if (strpos($code, 'OUT_OF_STOCK') !== false) {
        $message = 'Numbers are temporarily out of stock for this selection.';
    }
    return [
        'success' => false,
        'error' => $message,
        'errorCode' => $code,
        'status' => $code,
        '_http_code' => $httpCode
    ];
}

function intl_extract_data($result) {
    if (isset($result['data']) && is_array($result['data'])) return $result['data'];
    return is_array($result) ? $result : [];
}

function intl_extract_cost($result) {
    // Prefer explicitly USD-denominated wholesale fields. Only inspect the
    // selected quote/activation object; do not recursively pick a different
    // product's price from an unrelated nested catalogue array.
    $d = intl_extract_data($result);
    $usdKeys = ['price_usd','priceUsd','cost_usd','costUsd','wholesale_price_usd','wholesalePriceUsd','wholesale_cost_usd'];
    $genericKeys = ['price','cost'];
    foreach ([$usdKeys, $genericKeys] as $keys) {
        foreach ($keys as $key) {
            if (isset($d[$key]) && is_numeric($d[$key]) && is_finite((float)$d[$key]) && (float)$d[$key] > 0) {
                return (float)$d[$key];
            }
        }
    }
    foreach ([$usdKeys, $genericKeys] as $keys) {
        foreach ($keys as $key) {
            if (isset($result[$key]) && is_numeric($result[$key]) && is_finite((float)$result[$key]) && (float)$result[$key] > 0) {
                return (float)$result[$key];
            }
        }
    }
    return null;
}

function intl_extract_stock($result) {
    $d = intl_extract_data($result);
    foreach (['available','stock','count','quantity'] as $key) {
        if (isset($d[$key]) && is_numeric($d[$key])) return max(0, (int)$d[$key]);
    }
    foreach (['available','stock','count','quantity'] as $key) {
        if (isset($result[$key]) && is_numeric($result[$key])) return max(0, (int)$result[$key]);
    }
    return null;
}

function intl_order_row($row) {
    return [
        'id' => (int)$row['id'],
        'orderId' => $row['provider_order_id'],
        'userId' => (int)$row['user_id'],
        'orderReference' => $row['order_reference'],
        'countryId' => $row['country_id'],
        'countryName' => $row['country_name'],
        'serviceId' => $row['service_id'],
        'serviceName' => $row['service_name'],
        'phoneNumber' => $row['phone_number'],
        'customerPrice' => (float)$row['customer_price'],
        'costUsd' => (float)$row['cost_usd'],
        'supplierCostNgn' => (float)$row['supplier_cost_ngn'],
        'profitNgn' => (float)$row['profit_ngn'],
        'providerStatus' => $row['provider_status'],
        'normalizedStatus' => $row['normalized_status'],
        'statusLabel' => $row['status_label'],
        'sms' => $row['sms'],
        'fullSms' => $row['full_sms'],
        'purchasedAt' => $row['purchased_at'],
        'expiresAt' => $row['expires_at'],
        'receivedAt' => $row['received_at'],
        'cancelledAt' => $row['cancelled_at'],
        'providerCancelled' => (bool)$row['provider_cancelled'],
        'cancellationPending' => (bool)$row['cancellation_pending'],
        'refunded' => (bool)$row['refunded'],
        'refundTransactionReference' => $row['refund_transaction_reference'],
        'lastSync' => $row['last_sync'],
        'lastChecked' => $row['last_checked'],
        'createdAt' => $row['created_at']
    ];
}

function intl_normalize_status($providerStatus, $sms) {
    $s = strtolower(trim((string)$providerStatus));
    if (in_array($s, ['cancelled','canceled'], true)) return ['cancelled','Cancelled'];
    if ($s === 'refunded') return ['refunded','Cancelled (Refunded)'];
    if (in_array($s, ['expired','timeout','timed_out'], true)) return ['expired','Expired'];
    if ($sms !== null && trim((string)$sms) !== '') return ['received','Verification code received'];
    if (in_array($s, ['received','code_received','sms_received'], true)) return ['received','Verification code received'];
    if (in_array($s, ['completed','finished'], true)) return ['expired','Expired without verification code'];
    return ['waiting','Waiting for verification code...'];
}

function intl_sanitize_sms($value) {
    if ($value === null) return [null, null];
    $full = trim((string)$value);
    if ($full === '') return [null, null];
    $lower = strtolower($full);
    if (in_array($lower, ['none','null','undefined','false','n/a','na'], true)) return [null,null];

    $code = null;
    if (preg_match('/\b\d{4,8}\b/', $full, $m)) $code = $m[0];
    return [$code, $full];
}

function intl_refund_locked($pdo, $row, $reason='International number cancelled') {
    if ((int)$row['refunded'] === 1) {
        return $row['refund_transaction_reference'];
    }

    $userStmt = $pdo->prepare("SELECT id,balance FROM users WHERE id=? FOR UPDATE");
    $userStmt->execute([(int)$row['user_id']]);
    $user = $userStmt->fetch();
    if (!$user) throw new Exception('User account not found.');

    $before = (float)$user['balance'];
    $amount = (float)$row['customer_price'];
    $after = round($before + $amount, 2);
    $ref = generateReference('TX-REF');

    $pdo->prepare("UPDATE users SET balance=?, updated_at=NOW() WHERE id=?")
        ->execute([$after, (int)$row['user_id']]);

    $pdo->prepare("
        INSERT INTO transactions
        (user_id,type,amount,balance_before,balance_after,reference,description,created_at)
        VALUES (?, 'refund', ?, ?, ?, ?, ?, NOW())
    ")->execute([
        (int)$row['user_id'], $amount, $before, $after, $ref,
        $reason . ' - ' . $row['order_reference']
    ]);

    $pdo->prepare("
        INSERT INTO notifications
        (user_id,title,message,type,reference_id,link_route,read_status,created_at)
        VALUES (?, 'International Number Refunded', ?, 'wallet', ?, 'transactions', 0, NOW())
    ")->execute([
        (int)$row['user_id'],
        '₦' . number_format($amount,2) . ' has been refunded to your wallet.',
        $row['order_reference']
    ]);

    return $ref;
}

function intl_sync_status($pdo, $row, $provider) {
    $data = intl_extract_data($provider);
    $providerStatus = $data['status'] ?? $provider['status'] ?? 'waiting';
    $smsRaw = $data['full_sms'] ?? $data['sms'] ?? $provider['full_sms'] ?? $provider['sms'] ?? null;
    [$code,$fullSms] = intl_sanitize_sms($smsRaw);
    [$normalized,$label] = intl_normalize_status($providerStatus, $fullSms);

    $receivedAt = $code ? ($row['received_at'] ?: date('Y-m-d H:i:s')) : $row['received_at'];

    $stmt = $pdo->prepare("
        UPDATE international_number_orders
        SET provider_status=?, normalized_status=?, status_label=?, sms=?, full_sms=?,
            received_at=?, last_sync=NOW(), last_checked=NOW(), updated_at=NOW()
        WHERE id=?
    ");
    $stmt->execute([
        (string)$providerStatus, $normalized, $label, $code, $fullSms,
        $receivedAt, (int)$row['id']
    ]);

    return [$normalized,$label,$code,$fullSms];
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$route = trim(preg_replace('#^/api/international-numbers/?#i', '', $path), '/');
$method = intl_method();

if ($route === 'admin/pricing-config') {
    $admin = getCurrentUser();
    if (!$admin) intl_json(['success' => false, 'error' => 'Authentication required.'], 401);
    if (($admin['role'] ?? '') !== 'admin') intl_json(['success' => false, 'error' => 'Admin access required.'], 403);

    $pdo = getDBConnection();
    if ($method === 'GET') {
        intl_json(['success' => true, 'data' => intl_get_pricing_config($pdo)]);
    }
    if ($method !== 'POST') intl_json(['success' => false, 'error' => 'Method not allowed.'], 405);

    $input = intl_input();
    $rate = $input['usd_to_ngn_rate'] ?? null;
    $tierOne = $input['markup_below_1000_ngn'] ?? null;
    $tierTwo = $input['markup_1000_and_above_ngn'] ?? null;
    if (!is_numeric($rate) || !is_numeric($tierOne) || !is_numeric($tierTwo)) {
        intl_json(['success' => false, 'error' => 'Enter a valid exchange rate and both markup amounts.'], 400);
    }
    $rate = (float)$rate;
    $tierOne = (float)$tierOne;
    $tierTwo = (float)$tierTwo;
    if (!is_finite($rate) || !is_finite($tierOne) || !is_finite($tierTwo)
        || $rate <= 0 || $rate > 1000000 || $tierOne < 0 || $tierOne > 10000000
        || $tierTwo < 0 || $tierTwo > 10000000) {
        intl_json(['success' => false, 'error' => 'The exchange rate or markup is outside the allowed range.'], 400);
    }

    $values = [
        'instantnums_usd_to_ngn_rate' => number_format($rate, 4, '.', ''),
        'instantnums_markup_below_1000_ngn' => number_format($tierOne, 2, '.', ''),
        'instantnums_markup_1000_and_above_ngn' => number_format($tierTwo, 2, '.', '')
    ];
    try {
        $pdo->beginTransaction();
        $save = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_at)
            VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()");
        foreach ($values as $key => $value) $save->execute([$key, $value]);
        $pdo->commit();
        intl_json(['success' => true, 'message' => 'International Numbers pricing settings saved.', 'data' => intl_get_pricing_config($pdo)]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('International Numbers pricing settings save failed: ' . $e->getMessage());
        intl_json(['success' => false, 'error' => 'Unable to save International Numbers pricing settings. Please try again.'], 500);
    }
}

if ($route === 'admin/availability-diagnostic' && $method === 'GET') {
    $admin = getCurrentUser();
    if (!$admin) intl_json(['success'=>false,'error'=>'Authentication required.'],401);
    if (($admin['role'] ?? '') !== 'admin') intl_json(['success'=>false,'error'=>'Admin access required.'],403);

    $countryInput = trim((string)($_GET['country'] ?? '1'));
    $serviceInput = trim((string)($_GET['service'] ?? ''));
    if ($serviceInput === '') intl_json(['success'=>false,'error'=>'Service is required.'],400);
    $country = intl_canonical_country($countryInput);
    $service = intl_canonical_service($serviceInput,$country);

    $summarize = function(array $result): array {
        $body = isset($result['data']) && is_array($result['data']) ? $result['data'] : $result;
        $message = (string)($result['error'] ?? $body['message'] ?? $body['error'] ?? '');
        return [
            'ok' => !empty($result['success']),
            'http_status' => (int)($result['_http_code'] ?? $result['http_code'] ?? 0),
            'error_code' => (string)($result['errorCode'] ?? $result['error_code'] ?? ''),
            'message' => $message !== '' ? substr($message,0,240) : null,
            'response_fields' => array_slice(array_keys($body),0,20)
        ];
    };

    $stockResult = intl_provider('stock','GET',['service'=>$service,'country'=>$country]);
    $priceResult = intl_provider('price','GET',['service'=>$service,'country'=>$country]);
    $stock = !empty($stockResult['success']) ? intl_extract_stock($stockResult) : null;
    $cost = !empty($priceResult['success']) ? intl_extract_cost($priceResult) : null;
    intl_json([
        'success'=>true,
        'selection'=>['country'=>$country,'service'=>$service],
        'stock_check'=>$summarize($stockResult),
        'price_check'=>$summarize($priceResult),
        'verified_stock'=>$stock,
        'price_available'=>is_numeric($cost) && (float)$cost > 0,
        'note'=>'Admin-only diagnostics. No API key or raw response body is returned.'
    ]);
}

if ($route === 'countries') {
    $r = intl_provider('countries');
    if (!empty($r['success'])) {
        $d = intl_extract_data($r);
        if (isset($d['countries']) && is_array($d['countries'])) $d = $d['countries'];
        if (is_array($d) && array_is_list($d)) {
            $out=[];
            foreach ($d as $c) {
                if (!is_array($c)) continue;
                $code = $c['code'] ?? $c['iso2'] ?? $c['country_code'] ?? null;
                $id = $c['id'] ?? $c['country_id'] ?? $c['country'] ?? $code;
                $name = $c['name'] ?? $c['country_name'] ?? null;
                if ($id !== null && $name) $out[]=[
                    'id'=>(string)$id,'code'=>$code !== null ? strtoupper((string)$code) : null,
                    'name'=>(string)$name,
                    'prefix'=>(string)($c['prefix'] ?? $c['dial_code'] ?? $c['phone_code'] ?? $c['calling_code'] ?? '')
                ];
            }
            if ($out) intl_json(['success'=>true,'data'=>$out]);
        }
    }
    intl_json(['success'=>true,'data'=>intl_default_countries()]);
}

if ($route === 'services') {
    $country = intl_canonical_country($_GET['country'] ?? '');
    $r = intl_provider('services','GET',['country'=>$country]);
    if (!empty($r['success'])) {
        $d = intl_extract_data($r);
        foreach (['services','apps','applications','items','records'] as $key) {
            if (isset($d[$key]) && is_array($d[$key])) { $d = $d[$key]; break; }
        }
        if (is_array($d) && array_is_list($d) && count($d)) {
            $services = [];
            foreach ($d as $item) {
                if (!is_array($item)) continue;
                $id = $item['id'] ?? $item['service_id'] ?? $item['service'] ?? $item['code'] ?? null;
                $name = $item['name'] ?? $item['service_name'] ?? $item['title'] ?? $item['label'] ?? null;
                if ($id !== null && $name) $services[] = array_merge($item, ['id'=>(string)$id, 'name'=>(string)$name]);
            }
            if ($services) intl_json(['success'=>true,'data'=>$services]);
        }
    }
    // Keep the established InstantNums service IDs available as choices if its
    // catalogue endpoint is temporarily unavailable; price/stock are still checked live.
    intl_json(['success'=>true,'data'=>intl_services(),'catalogue_fallback'=>true]);
}

if ($route === 'stock') {
    $serviceId=(string)($_GET['service'] ?? '');
    $countryId=(string)($_GET['country'] ?? '');
    $country=intl_canonical_country($countryId);
    $service=intl_canonical_service($serviceId,$country);
    $r=intl_provider('stock','GET',['service'=>$service,'country'=>$country]);
    if (empty($r['success'])) intl_json(intl_error_response($r));
    $stock=intl_extract_stock($r);
    if ($stock === null) intl_json(['success'=>false,'error'=>'Provider did not return a valid numeric stock count.'],502);
    intl_json(['success'=>true,'data'=>[
        'service'=>$service,'country'=>$country,'available'=>$stock,'is_in_stock'=>$stock>0
    ]]);
}

if ($route === 'price') {
    $serviceId=(string)($_GET['service'] ?? '');
    $countryId=(string)($_GET['country'] ?? '');
    $country=intl_canonical_country($countryId);
    $service=intl_canonical_service($serviceId,$country);
    $r=intl_provider('price','GET',['service'=>$service,'country'=>$country]);
    if (empty($r['success'])) {
        intl_json(['success'=>false,'error'=>'Something went wrong. Please contact support ⚠️','errorCode'=>classifyProviderError($r['error'] ?? '')],503);
    }
    $cost=intl_extract_cost($r);
    if (!is_numeric($cost) || (float)$cost <= 0) {
        intl_json(['success'=>false,'error'=>'Live price is unavailable for this selection. Please try again later.','errorCode'=>'INVALID_PRICE'],502);
    }
    $cost=(float)$cost;
    $pricingConfig=intl_get_pricing_config();
    $price=intl_calculate_retail_price($cost,$pricingConfig);
    $supplierNgn=round($cost*$pricingConfig['usd_to_ngn_rate'],2);
    intl_json(['success'=>true,'data'=>[
        'service'=>$serviceId,'country'=>$countryId,
        'cost_usd'=>$cost,'supplier_cost_ngn'=>$supplierNgn,
        'customer_price'=>$price,'price_ngn'=>$price,'price'=>$price
    ]]);
}

if ($route === 'availability') {
    $serviceId=(string)($_GET['service'] ?? '');
    $countryId=(string)($_GET['country'] ?? '');
    $country=intl_canonical_country($countryId);
    $service=intl_canonical_service($serviceId,$country);
    $stockR=intl_provider('stock','GET',['service'=>$service,'country'=>$country]);
    if (empty($stockR['success'])) intl_json([
        'success'=>false,'available'=>false,'stock'=>null,
        'error'=>sanitizeProviderError($stockR['error'] ?? ''),
        'errorCode'=>classifyProviderError($stockR['error'] ?? '')['code']
    ]);
    $stock=intl_extract_stock($stockR);
    if ($stock === null) intl_json(['success'=>false,'available'=>false,'stock'=>null,'error'=>'Invalid provider response.'],502);
    $priceR=intl_provider('price','GET',['service'=>$service,'country'=>$country]);
    if (empty($priceR['success'])) intl_json(['success'=>false,'available'=>false,'stock'=>$stock,'error'=>'Something went wrong. Please contact support ⚠️','errorCode'=>classifyProviderError($priceR['error'] ?? '')],503);
    $cost=intl_extract_cost($priceR);
    if (!is_numeric($cost) || (float)$cost <= 0) intl_json(['success'=>false,'available'=>false,'stock'=>$stock,'error'=>'Live price is unavailable for this selection. Please try again later.','errorCode'=>'INVALID_PRICE'],502);
    $cost=(float)$cost;
    $pricingConfig=intl_get_pricing_config();
    $price=intl_calculate_retail_price($cost,$pricingConfig);
    $supplierNgn=round($cost*$pricingConfig['usd_to_ngn_rate'],2);
    intl_json(['success'=>true,'available'=>$stock>0,'stock'=>$stock,'price'=>$price,'price_ngn'=>$price,'customer_price'=>$price,'data'=>[
        'service'=>$serviceId,'country'=>$countryId,'stock'=>$stock,'available'=>$stock,
        'cost_usd'=>$cost,'supplier_cost_ngn'=>$supplierNgn,'customer_price'=>$price,'price_ngn'=>$price,'price'=>$price
    ]]);
}

if ($route === 'balance') {
    $user=intl_user();
    if (($user['role'] ?? '') !== 'admin') intl_json(['success'=>false,'error'=>'Admin access required.'],403);
    $r=intl_provider('balance');
    if (empty($r['success'])) intl_json(intl_error_response($r));
    intl_json(['success'=>true,'data'=>intl_extract_data($r)]);
}

if ($route === 'purchase' && $method === 'POST') {
    $user=intl_user();
    $input=intl_input();
    $serviceId=trim((string)($input['service'] ?? ''));
    $countryId=trim((string)($input['country'] ?? ''));
    $country=intl_canonical_country($countryId);
    $service=intl_canonical_service($serviceId,$country);

    if ($serviceId === '' || $service === '') intl_json(['success'=>false,'error'=>'Service is required.'],400);

    $pdo=getDBConnection();
    $pricingConfig=intl_get_pricing_config($pdo);

    // Obtain a live country + service quote using the supplier's service slug
    // and ISO country code before creating a supplier reservation.
    $quote=intl_provider('price','GET',['service'=>$service,'country'=>$country]);
    if (empty($quote['success'])) intl_json(intl_error_response($quote),503);
    $quotedCost=intl_extract_cost($quote);
    if (!is_numeric($quotedCost) || (float)$quotedCost <= 0) intl_json(['success'=>false,'error'=>'Live price is unavailable for this selection. Please try again later.','errorCode'=>'INVALID_PRICE'],502);

    // Only call InstantNums after live pricing has been confirmed.
    $provider=intl_provider('sms/purchase','POST',['service'=>$service,'country'=>$country]);
    if (empty($provider['success'])) intl_json(intl_error_response($provider));

    $d=intl_extract_data($provider);
    $providerOrderId=(string)($d['order_id'] ?? $d['orderId'] ?? $provider['order_id'] ?? '');
    $phone=(string)($d['phone_number'] ?? $d['phoneNumber'] ?? $provider['phone_number'] ?? '');
    $providerCost=intl_extract_cost($provider);
    $cost=is_numeric($providerCost) ? (float)$providerCost : 0.0;

    if ($providerOrderId === '' || $phone === '') {
        intl_json(['success'=>false,'error'=>'Provider returned an incomplete number reservation.'],502);
    }

    if ($cost <= 0) $cost=(float)$quotedCost;
    // Apply the same database-backed exchange rate and tiered markup used by
    // the live quote endpoint, using this specific activation's USD wholesale cost.
    $supplierNgn=round($cost*$pricingConfig['usd_to_ngn_rate'],2);
    $customerPrice=intl_calculate_retail_price($cost,$pricingConfig);
    if ($customerPrice <= 0 || $supplierNgn <= 0) {
        intl_json(['success'=>false,'error'=>'Live price is unavailable for this selection. Please try again later.','errorCode'=>'INVALID_PRICE'],502);
    }
    $profit=(float)($customerPrice-$supplierNgn);

    try {
        $pdo->beginTransaction();

        $check=$pdo->prepare("SELECT * FROM international_number_orders WHERE provider_order_id=? LIMIT 1");
        $check->execute([$providerOrderId]);
        $existing=$check->fetch();
        if ($existing) {
            $pdo->commit();
            intl_json(['success'=>true,'data'=>[
                'order_id'=>$existing['provider_order_id'],
                'phone_number'=>$existing['phone_number'],
                'customer_price'=>(float)$existing['customer_price'],
                'cost_usd'=>(float)$existing['cost_usd'],
                'supplier_cost_ngn'=>(float)$existing['supplier_cost_ngn'],
                'profit_ngn'=>(float)$existing['profit_ngn'],
                'purchased_at'=>$existing['purchased_at'],
                'expires_at'=>$existing['expires_at']
            ]]);
        }

        $u=$pdo->prepare("SELECT * FROM users WHERE id=? FOR UPDATE");
        $u->execute([(int)$user['id']]);
        $locked=$u->fetch();
        if (!$locked || $locked['account_status']==='suspended') throw new Exception('Account is unavailable.');
        if ((float)$locked['balance'] < $customerPrice) {
            $pdo->rollBack();
            intl_provider('sms/' . rawurlencode($providerOrderId) . '/cancel','POST',[]);
            intl_json(['success'=>false,'error'=>'Insufficient wallet balance. Please fund your wallet to continue.'],400);
        }

        $before=(float)$locked['balance'];
        $after=round($before-$customerPrice,2);
        $orderRef=generateReference('SP-NUM-IN');
        $purchasedAt=date('Y-m-d H:i:s');
        $expiresAt=date('Y-m-d H:i:s',time()+1200);

        $pdo->prepare("
            UPDATE users SET balance=?, updated_at=NOW() WHERE id=?
        ")->execute([$after,(int)$user['id']]);

        $pdo->prepare("
            INSERT INTO international_number_orders
            (provider_order_id,user_id,order_reference,country_id,country_name,service_id,service_name,
             phone_number,cost_usd,supplier_cost_ngn,customer_price,profit_ngn,provider_status,
             normalized_status,status_label,purchased_at,expires_at,last_sync,last_checked)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())
        ")->execute([
            $providerOrderId,(int)$user['id'],$orderRef,$countryId,null,$serviceId,null,
            $phone,$cost,$supplierNgn,$customerPrice,$profit,'waiting',
            'waiting','Waiting for verification code...',$purchasedAt,$expiresAt
        ]);

        $txRef=generateReference('TX-PUR');
        $pdo->prepare("
            INSERT INTO transactions
            (user_id,type,amount,balance_before,balance_after,reference,description,created_at)
            VALUES (?, 'purchase', ?, ?, ?, ?, ?, NOW())
        ")->execute([
            (int)$user['id'],$customerPrice,$before,$after,$txRef,
            'International Number - ' . $phone
        ]);

        $pdo->prepare("
            INSERT INTO notifications
            (user_id,title,message,type,reference_id,link_route,read_status,created_at)
            VALUES (?,?,?,?,?,'numbers',0,NOW())
        ")->execute([
            (int)$user['id'],'International Number Activated! 📱',
            'Your virtual number ' . $phone . ' is ready.',
            'order',$orderRef
        ]);

        $pdo->commit();

        intl_json(['success'=>true,'data'=>[
            'order_id'=>$providerOrderId,
            'phone_number'=>$phone,
            'customer_price'=>$customerPrice,
            'cost_usd'=>$cost,
            'supplier_cost_ngn'=>$supplierNgn,
            'profit_ngn'=>$profit,
            'purchased_at'=>$purchasedAt,
            'expires_at'=>$expiresAt,
            'order_reference'=>$orderRef,
            'new_balance'=>$after
        ]]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        intl_provider('sms/' . rawurlencode($providerOrderId) . '/cancel','POST',[]);
        intl_json(['success'=>false,'error'=>'Unable to complete the number purchase. Please try again.'],500);
    }
}

if ($route === 'record-order' && $method === 'POST') {
    // Purchases are now recorded atomically by /purchase.
    intl_user();
    intl_json(['success'=>true,'message'=>'Order is already recorded by the server.']);
}

if ($route === 'status') {
    $user=intl_user();
    $orderId=trim((string)($_GET['order_id'] ?? ''));
    if ($orderId==='') intl_json(['success'=>false,'error'=>'Order ID is required.'],400);

    $pdo=getDBConnection();
    $stmt=$pdo->prepare("SELECT * FROM international_number_orders WHERE provider_order_id=? AND user_id=? LIMIT 1");
    $stmt->execute([$orderId,(int)$user['id']]);
    $row=$stmt->fetch();
    if (!$row) intl_json(['success'=>false,'error'=>'Order not found.'],404);

    $provider=intl_provider('sms/' . rawurlencode($orderId));
    if (!empty($provider['success'])) {
        [$normalized,$label,$code,$fullSms]=intl_sync_status($pdo,$row,$provider);

        if (in_array($normalized,['cancelled','refunded','expired'],true) && !$row['refunded']) {
            $pdo->beginTransaction();
            try {
                $fresh=$pdo->prepare("SELECT * FROM international_number_orders WHERE id=? FOR UPDATE");
                $fresh->execute([(int)$row['id']]);
                $locked=$fresh->fetch();
                if ($locked && !$locked['refunded']) {
                    $ref=intl_refund_locked($pdo,$locked,'International number ' . $normalized);
                    $pdo->prepare("UPDATE international_number_orders SET refunded=1,refund_transaction_reference=?,cancelled_at=IFNULL(cancelled_at,NOW()) WHERE id=?")
                        ->execute([$ref,(int)$row['id']]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
            }
        }
    }

    $stmt=$pdo->prepare("SELECT * FROM international_number_orders WHERE id=? LIMIT 1");
    $stmt->execute([(int)$row['id']]);
    $fresh=$stmt->fetch();
    intl_json(['success'=>true,'data'=>intl_order_row($fresh)]);
}

if ($route === 'cancel' && $method === 'POST') {
    $user=intl_user();
    $input=intl_input();
    $orderId=trim((string)($input['order_id'] ?? ''));
    if ($orderId==='') intl_json(['success'=>false,'error'=>'Order ID is required.'],400);

    $pdo=getDBConnection();
    $stmt=$pdo->prepare("SELECT * FROM international_number_orders WHERE provider_order_id=? AND user_id=? LIMIT 1");
    $stmt->execute([$orderId,(int)$user['id']]);
    $row=$stmt->fetch();
    if (!$row) intl_json(['success'=>false,'error'=>'Order not found.'],404);

    if ((int)$row['refunded']===1 || in_array($row['normalized_status'],['cancelled','refunded','expired'],true)) {
        intl_json(['success'=>true,'refunded'=>true,'data'=>intl_order_row($row)]);
    }

    if (in_array($row['normalized_status'],['received','completed'],true) || !empty($row['sms'])) {
        intl_json(['success'=>false,'error'=>'This number has already received a verification code and cannot be cancelled.'],400);
    }

    $provider=intl_provider('sms/' . rawurlencode($orderId) . '/cancel','POST',[]);
    $raw=strtolower((string)($provider['error'] ?? ''));

    if (empty($provider['success']) && !preg_match('/already cancelled|already canceled|refunded|expired|not active/', $raw)) {
        intl_json(['success'=>false,'error'=>'Unable to cancel the number right now. Please try again.'],502);
    }

    try {
        $pdo->beginTransaction();
        $fresh=$pdo->prepare("SELECT * FROM international_number_orders WHERE id=? FOR UPDATE");
        $fresh->execute([(int)$row['id']]);
        $locked=$fresh->fetch();

        if (!$locked['refunded']) {
            $ref=intl_refund_locked($pdo,$locked,'International number cancelled');
            $pdo->prepare("
                UPDATE international_number_orders
                SET normalized_status='cancelled',status_label='Cancelled (Refunded)',
                    provider_status='cancelled',provider_cancelled=1,refunded=1,
                    refund_transaction_reference=?,cancelled_at=NOW(),cancellation_pending=0,
                    last_sync=NOW(),last_checked=NOW(),updated_at=NOW()
                WHERE id=?
            ")->execute([$ref,(int)$row['id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        intl_json(['success'=>false,'error'=>'Cancellation could not be completed.'],500);
    }

    $stmt=$pdo->prepare("SELECT * FROM international_number_orders WHERE id=?");
    $stmt->execute([(int)$row['id']]);
    intl_json(['success'=>true,'refunded'=>true,'data'=>intl_order_row($stmt->fetch())]);
}

if ($route === 'orders') {
    $user=intl_user();
    $pdo=getDBConnection();
    $stmt=$pdo->prepare("SELECT * FROM international_number_orders WHERE user_id=? ORDER BY created_at DESC LIMIT 100");
    $stmt->execute([(int)$user['id']]);
    $rows=$stmt->fetchAll();
    intl_json(['success'=>true,'data'=>array_map('intl_order_row',$rows)]);
}

if ($route === 'process-expired' && $method === 'POST') {
    $user=intl_user();
    $pdo=getDBConnection();

    $stmt=$pdo->prepare("
        SELECT * FROM international_number_orders
        WHERE user_id=?
          AND refunded=0
          AND normalized_status NOT IN ('received','completed','cancelled','refunded','expired')
          AND expires_at <= NOW()
        ORDER BY expires_at ASC
        LIMIT 20
    ");
    $stmt->execute([(int)$user['id']]);
    $rows=$stmt->fetchAll();

    $processed=0;
    foreach ($rows as $row) {
        $provider=intl_provider('sms/' . rawurlencode($row['provider_order_id']));
        if (!empty($provider['success'])) {
            [$normalized,$label,$code,$fullSms]=intl_sync_status($pdo,$row,$provider);
            if ($code) continue;
        }

        $cancel=intl_provider('sms/' . rawurlencode($row['provider_order_id']) . '/cancel','POST',[]);
        $raw=strtolower((string)($cancel['error'] ?? ''));
        if (empty($cancel['success']) && !preg_match('/already cancelled|already canceled|refunded|expired|not active/', $raw)) {
            $pdo->prepare("UPDATE international_number_orders SET cancellation_pending=1,cancellation_attempts=cancellation_attempts+1,cancellation_error=?,last_checked=NOW() WHERE id=?")
                ->execute([substr((string)($cancel['error'] ?? 'Cancellation failed'),0,1000),(int)$row['id']]);
            continue;
        }

        try {
            $pdo->beginTransaction();
            $fresh=$pdo->prepare("SELECT * FROM international_number_orders WHERE id=? FOR UPDATE");
            $fresh->execute([(int)$row['id']]);
            $locked=$fresh->fetch();

            if ($locked && !$locked['refunded']) {
                $ref=intl_refund_locked($pdo,$locked,'International number expired');
                $pdo->prepare("
                    UPDATE international_number_orders
                    SET normalized_status='expired',status_label='Expired',
                        provider_status='cancelled',provider_cancelled=1,refunded=1,
                        refund_transaction_reference=?,cancelled_at=NOW(),
                        cancellation_pending=0,last_sync=NOW(),last_checked=NOW()
                    WHERE id=?
                ")->execute([$ref,(int)$row['id']]);
            }
            $pdo->commit();
            $processed++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    intl_json(['success'=>true,'processed'=>$processed]);
}

intl_json(['success'=>false,'error'=>'International Numbers endpoint not found.'],404);
