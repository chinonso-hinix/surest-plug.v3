<?php
/**
 * Surest Plug - International Numbers API
 * Server-authoritative Xclusive Plugs integration for new International Number orders; legacy supplier orders remain trackable.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/app_config.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/instantnums.php'; // Legacy order-status compatibility only. New catalogues and purchases use Xclusive Plugs.
require_once __DIR__ . '/../config/suppliers.php';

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
    if (in_array($s, ['received','code_received','sms_received','success','successful'], true)) return ['received','Verification code received'];
    if (in_array($s, ['completed','finished','expired','timeout','timed_out','failed','rejected'], true)) return ['expired','Expired without verification code'];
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
    $smsRaw = $data['full_sms'] ?? $data['sms'] ?? $data['code'] ?? $provider['full_sms'] ?? $provider['sms'] ?? $provider['code'] ?? null;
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



/* -------------------------------------------------------------------------
 * New International Numbers catalogues, quotes and purchases use Xclusive Plugs only.
 * LogsPanel is retained solely to check pre-existing LogsPanel orders.
 * ------------------------------------------------------------------------- */
function intl_supplier_request(string $provider, string $path, string $method='GET', array $payload=[]): array {
    $cfg = require __DIR__ . '/../config/suppliers.php';
    $provider = strtolower($provider);
    if ($provider === 'xclusive') {
        $base = 'https://api.xclusiveplugs.com/api/v1';
        $key = trim((string)($cfg['XCLUSIVEPLUGS_API_KEY'] ?? getenv('XCLUSIVEPLUGS_API_KEY') ?: ''));
    } elseif ($provider === 'logspanel') {
        $base = 'https://www.logspanel.com/api/v1';
        $key = trim((string)($cfg['LOGSPANEL_API_KEY'] ?? getenv('LOGSPANEL_API_KEY') ?: ''));
    } else {
        return ['success'=>false,'error'=>'Unsupported number provider.','_http_code'=>400];
    }
    if ($key === '') return ['success'=>false,'error'=>'Number provider credentials are not configured.','_http_code'=>503];
    $url = $base . '/' . ltrim($path, '/');
    $ch = curl_init($url);
    $headers = ['Accept: application/json','Authorization: Bearer ' . $key];
    $opts = [CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>18,CURLOPT_FOLLOWLOCATION=>false];
    $method = strtoupper($method);
    if ($method !== 'GET') {
        $opts[CURLOPT_CUSTOMREQUEST] = $method;
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_HTTPHEADER] = $headers;
        if ($payload) $opts[CURLOPT_POSTFIELDS] = json_encode($payload);
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch); $err = curl_error($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $body = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($body)) return ['success'=>false,'error'=>$err ?: 'Invalid response from number provider.','_http_code'=>$http];
    $body['_http_code'] = $http;
    if ($http < 200 || $http >= 300 || (array_key_exists('success',$body) && !$body['success'])) {
        $body['success'] = false;
        $body['error'] = (string)($body['message'] ?? $body['error'] ?? 'Number provider request failed.');
    } else { $body['success'] = true; }
    return $body;
}

function intl_supplier_data(array $r): array {
    $d = $r['data'] ?? $r;
    return is_array($d) ? $d : [];
}
function intl_supplier_rows(array $r): array {
    $d = intl_supplier_data($r);
    foreach (['countries','services','servers','available_servers','server_ids','items','records','results'] as $k) {
        if (isset($d[$k]) && is_array($d[$k])) { $d = $d[$k]; break; }
    }
    return is_array($d) && array_is_list($d) ? array_values(array_filter($d,'is_array')) : [];
}
function intl_supplier_server_ids(): array {
    // Xclusive documents stable public server IDs: Server 1 is the default
    // and Server 2 is selected explicitly with server_id=2. Do not infer
    // these IDs from /numbers/servers response formatting: an unexpected
    // wrapper/shape there previously hid Server 2 from the customer UI.
    // Actual country/service availability is still verified against each
    // server's live catalogue before it is offered.
    return [1, 2];
}
function intl_supplier_country_slug(array $c): string {
    $code = strtolower(trim((string)($c['short'] ?? $c['code'] ?? $c['iso2'] ?? $c['country_code'] ?? '')));
    if (preg_match('/^[a-z]{2}$/',$code)) return $code;
    $name = strtolower(trim((string)($c['name'] ?? $c['country_name'] ?? '')));
    return trim(preg_replace('/[^a-z0-9]+/','-', $name),'-');
}
function intl_supplier_countries(string $provider, ?int $serverId=null): array {
    $path = 'numbers/countries';
    if ($provider === 'xclusive' && $serverId !== null && $serverId !== 1) $path .= '?server_id=' . rawurlencode((string)$serverId);
    $r = intl_supplier_request($provider,$path);
    return !empty($r['success']) ? intl_supplier_rows($r) : [];
}
function intl_country_selection_slug(string $value): string {
    $value = trim($value);
    if (strpos($value,'spn_country|') === 0) return substr($value,12);
    return trim(preg_replace('/[^a-z0-9]+/','-',strtolower($value)),'-');
}
function intl_match_supplier_country(array $countries, string $slug): ?array {
    foreach ($countries as $c) {
        if (intl_supplier_country_slug($c) === $slug) return $c;
    }
    return null;
}
function intl_resolve_supplier_country_name(array $selection): string {
    $provider=$selection['provider']; $server=(int)$selection['internal_server'];
    $rows=intl_supplier_countries($provider,$provider==='xclusive'?$server:null);
    foreach ($rows as $c) if ((string)($c['id']??$c['country_id']??'')===(string)$selection['country_id']) return trim((string)($c['name']??$c['country_name']??''));
    return '';
}
function intl_parse_number_selection(string $id): ?array {
    $p = explode('|',$id,5);
    if (count($p)!==5 || $p[0]!=='spn_sel') return null;
    $provider = $p[1] === 'x' ? 'xclusive' : '';
    $server = (int)$p[2];
    if (!$provider || $server < 1) return null;
    return ['provider'=>$provider,'internal_server'=>$server,'country_id'=>$p[3],'service_id'=>$p[4]];
}
function intl_supplier_service_rows(string $provider, int $serverId, string $countryId): array {
    $path='numbers/services?country_id='.rawurlencode($countryId);
    if ($provider==='xclusive' && $serverId!==1) $path.='&server_id='.rawurlencode((string)$serverId);
    $r=intl_supplier_request($provider,$path);
    return !empty($r['success']) ? intl_supplier_rows($r) : [];
}
function intl_service_id(array $row): string { return trim((string)($row['service_id'] ?? $row['id'] ?? $row['service'] ?? $row['code'] ?? '')); }
function intl_service_name(array $row): string { return trim((string)($row['service_name'] ?? $row['name'] ?? $row['title'] ?? '')); }
function intl_service_price(array $row): ?float {
    foreach (['price','final_price','amount','cost'] as $k) if (isset($row[$k]) && is_numeric($row[$k]) && (float)$row[$k]>0) return (float)$row[$k];
    return null;
}
function intl_service_stock(array $row): ?int {
    foreach (['available_quantity','stock','available','quantity','count'] as $k) if (isset($row[$k]) && is_numeric($row[$k])) return max(0,(int)$row[$k]);
    return null;
}
function intl_supplier_quote(array $selection): array {
    $provider=$selection['provider']; $server=(int)$selection['internal_server']; $countryId=(string)$selection['country_id']; $serviceId=(string)$selection['service_id'];
    if ($provider==='xclusive') {
        $path='numbers/quote?country_id='.rawurlencode($countryId).'&service_id='.rawurlencode($serviceId);
        if ($server!==1) $path.='&server_id='.rawurlencode((string)$server);
        $r=intl_supplier_request('xclusive',$path);
        if (empty($r['success'])) return ['success'=>false,'error'=>$r['error']??'Live quote unavailable.','_http_code'=>$r['_http_code']??0];
        $d=intl_supplier_data($r); $price=intl_service_price($d); $stock=intl_service_stock($d);
        if ($price===null) return ['success'=>false,'error'=>'Supplier returned no valid NGN quote.'];
        return ['success'=>true,'cost_ngn'=>$price,'stock'=>$stock,'raw'=>$d];
    }
    return ['success'=>false,'error'=>'Only Xclusive Plugs is enabled for new International Number purchases.'];
}
function intl_supplier_order_request(array $row, string $action): array {
    $key=(string)($row['provider_key']??'instantnums');
    if ($key==='instantnums' || $key==='') {
        $id=(string)$row['provider_order_id'];
        if ($action==='status') return intl_provider('sms/'.rawurlencode($id));
        return intl_provider('sms/'.rawurlencode($id).'/cancel','POST',[]);
    }
    $rawId=(string)($row['provider_order_raw_id']??'');
    if ($rawId==='') {
        $id=(string)$row['provider_order_id'];
        $rawId=preg_replace('/^(x\\d+_|lp_)/','',$id);
    }
    if ($rawId==='') return ['success'=>false,'error'=>'Provider order reference is missing.'];
    $path='numbers/orders/'.rawurlencode($rawId);
    if ($action==='status') return intl_supplier_request($key,$path.'/check','POST',[]);
    return intl_supplier_request($key,$path.'/cancel','POST',[]);
}
function intl_ensure_number_order_columns(PDO $pdo): void {
    $cols=[]; foreach ($pdo->query('SHOW COLUMNS FROM international_number_orders')->fetchAll(PDO::FETCH_ASSOC) as $c) $cols[$c['Field']]=true;
    $needed=[
        'provider_key'=>"ALTER TABLE international_number_orders ADD COLUMN provider_key VARCHAR(24) NOT NULL DEFAULT 'instantnums' AFTER provider_order_id",
        'provider_server_id'=>"ALTER TABLE international_number_orders ADD COLUMN provider_server_id VARCHAR(16) NULL AFTER provider_key",
        'provider_country_id'=>"ALTER TABLE international_number_orders ADD COLUMN provider_country_id VARCHAR(64) NULL AFTER provider_server_id",
        'provider_service_id'=>"ALTER TABLE international_number_orders ADD COLUMN provider_service_id VARCHAR(100) NULL AFTER provider_country_id",
        'provider_order_raw_id'=>"ALTER TABLE international_number_orders ADD COLUMN provider_order_raw_id VARCHAR(100) NULL AFTER provider_service_id",
        'idempotency_key'=>"ALTER TABLE international_number_orders ADD COLUMN idempotency_key VARCHAR(128) NULL AFTER provider_order_raw_id",
        'admin_status_override'=>"ALTER TABLE international_number_orders ADD COLUMN admin_status_override VARCHAR(20) NULL AFTER idempotency_key"
    ];
    foreach ($needed as $name=>$sql) if (!isset($cols[$name])) $pdo->exec($sql);
    $pdo->exec("ALTER TABLE international_number_orders MODIFY service_id VARCHAR(100) NOT NULL");
    $pdo->exec("CREATE TABLE IF NOT EXISTS international_number_supplier_attempts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id INT UNSIGNED NOT NULL,
        selection_key VARCHAR(220) NOT NULL,
        idempotency_key VARCHAR(128) NOT NULL,
        provider_key VARCHAR(24) NOT NULL,
        status VARCHAR(24) NOT NULL DEFAULT 'submitted',
        provider_order_id VARCHAR(120) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uq_intl_supplier_attempt_key (idempotency_key),
        INDEX idx_intl_attempt_user_selection (user_id,selection_key,status,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function intl_is_usa_whatsapp(array $row): bool {
    $country=strtolower((string)($row['country_name']??'')); $service=strtolower((string)($row['service_name']??''));
    return (strpos($country,'united states')!==false || $country==='usa' || (string)($row['country_id']??'')==='1' || (string)($row['provider_country_id']??'')==='1') && strpos($service,'whatsapp')!==false;
}
function intl_supplier_error_message(array $r): string {
    $code=strtoupper((string)($r['code']??$r['error_code']??''));
    if ($code==='NUMBER_OUT_OF_STOCK' || $code==='OUT_OF_STOCK') return 'Numbers are temporarily out of stock for this selection.';
    if ((int)($r['_http_code']??0)===409) return 'The service price or availability changed. Refresh the service list and try again.';
    if ($code==='INSUFFICIENT_BALANCE') return 'Number service is temporarily unavailable. Please refresh and try again or contact support.';
    return 'Number service is temporarily unavailable. Please try again shortly.';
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
    // Site Server 1 lists countries with any live Xclusive pool. Site Server 2
    // lists only countries available from at least two pools, so customers
    // cannot select a country that has no second-cheapest option.
    $requestedServer=(int)($_GET['server']??1);
    if (!in_array($requestedServer,[1,2],true)) intl_json(['success'=>false,'error'=>'Invalid number server selection.'],400);
    $merged=[]; $countryPools=[]; $successfulSources=0; $sourceFailures=[];
    $sources=intl_supplier_server_ids();
    foreach ($sources as $server) {
        $path='numbers/countries';
        if ($server!==1) $path.='?server_id='.rawurlencode((string)$server);
        $response=intl_supplier_request('xclusive',$path);
        if (empty($response['success'])) {
            $sourceFailures[]=['provider'=>'xclusive','server'=>$server,'http'=>(int)($response['_http_code']??0)];
            continue;
        }
        $successfulSources++;
        foreach (intl_supplier_rows($response) as $c) {
            $name=trim((string)($c['name']??$c['country_name']??'')); if ($name==='') continue;
            $slug=intl_supplier_country_slug($c); if ($slug==='') continue;
            $countryPools[$slug][(int)$server]=true;
            if (!isset($merged[$slug])) $merged[$slug]=[
                'id'=>'spn_country|'.$slug,'name'=>$name,
                'code'=>strtoupper((string)($c['short']??$c['code']??$c['iso2']??'')),
                'prefix'=>(string)($c['calling_code']??$c['prefix']??$c['dial_code']??$c['phone_code']??''),
                'flag'=>(string)($c['flag_emoji']??'')
            ];
        }
    }
    $hasSecondServer=false;
    foreach ($countryPools as $poolSet) if (count($poolSet)>=2) { $hasSecondServer=true; break; }
    if ($requestedServer===2) {
        $merged=array_filter($merged,fn($country,$slug)=>count($countryPools[$slug]??[])>=2,ARRAY_FILTER_USE_BOTH);
    }
    $out=array_values($merged); usort($out,fn($a,$b)=>strcmp($a['name'],$b['name']));
    if ($successfulSources===0 || (!$out && $requestedServer===1)) intl_json(['success'=>false,'error'=>'The live number country catalogue could not be loaded from Xclusive Plugs. Please retry.','diagnostics'=>$sourceFailures],503);
    $availableServers=['1']; if ($hasSecondServer) $availableServers[]='2';
    intl_json(['success'=>true,'data'=>$out,'servers'=>$availableServers,'partial'=>count($sourceFailures)>0]);
}

if ($route === 'services') {
    $slug=intl_country_selection_slug((string)($_GET['country']??''));
    if ($slug==='') intl_json(['success'=>false,'error'=>'Choose a country first.'],400);
    $out=[]; $successfulSources=0; $sourceFailures=[];
    $requestedServer=(int)($_GET['server']??1);
    if (!in_array($requestedServer,[1,2],true)) intl_json(['success'=>false,'error'=>'Invalid number server selection.'],400);
    // Query every currently available Xclusive pool, then rank each service by live price.
    $sources=intl_supplier_server_ids();
    foreach ($sources as $server) {
        $provider='xclusive';
        $countryPath='numbers/countries';
        if ($server!==1) $countryPath.='?server_id='.rawurlencode((string)$server);
        $countryResponse=intl_supplier_request($provider,$countryPath);
        if (empty($countryResponse['success'])) {
            $sourceFailures[]=['provider'=>$provider,'server'=>$server,'stage'=>'countries','http'=>(int)($countryResponse['_http_code']??0)];
            continue;
        }
        $country=intl_match_supplier_country(intl_supplier_rows($countryResponse),$slug);
        if (!$country) { $successfulSources++; continue; }
        $countryId=(string)($country['id']??$country['country_id']??'');
        if ($countryId==='') { $successfulSources++; continue; }
        $servicePath='numbers/services?country_id='.rawurlencode($countryId);
        if ($server!==1) $servicePath.='&server_id='.rawurlencode((string)$server);
        $serviceResponse=intl_supplier_request($provider,$servicePath);
        if (empty($serviceResponse['success'])) {
            $sourceFailures[]=['provider'=>$provider,'server'=>$server,'stage'=>'services','http'=>(int)($serviceResponse['_http_code']??0)];
            continue;
        }
        $successfulSources++;
        foreach (intl_supplier_rows($serviceResponse) as $item) {
            $sid=intl_service_id($item); $name=intl_service_name($item); $cost=intl_service_price($item);
            if ($sid==='' || $name==='' || $cost===null) continue;
            $retail=round($cost+1500,2); $stock=intl_service_stock($item);
            $providerCode='x'; $internalServer=(int)$server;
            $id='spn_sel|'.$providerCode.'|'.$internalServer.'|'.$countryId.'|'.$sid;
            $display=$name.' · ₦'.number_format($retail,2);
            $out[]=['id'=>$id,'name'=>$display,'service_name'=>$name,'category'=>(string)($item['category']??'other'),'price'=>$retail,'stock'=>$stock,'popular'=>(bool)($item['popular']??false)];
        }
    }
    if ($successfulSources===0) intl_json(['success'=>false,'error'=>'The live number services could not be loaded from Xclusive Plugs. Please retry.','diagnostics'=>$sourceFailures],503);
    // Keep the cheapest row from each supplier pool, then rank pool options by live price.
    $servicePools=[];
    foreach ($out as $serviceRow) {
        // Match pools by normalized service name. Supplier categories can differ
        // between pools even when the underlying activation service is identical.
        $serviceNameKey=preg_replace('/[^a-z0-9]+/','',strtolower(trim((string)$serviceRow['service_name'])));
        $key='xclusive|'.$serviceNameKey;
        $parts=explode('|',(string)$serviceRow['id'],5);
        $pool=(int)($parts[2]??0);
        if (!in_array($pool,$sources,true)) continue;
        if (!isset($servicePools[$key][$pool]) || (float)$serviceRow['price']<(float)$servicePools[$key][$pool]['price']) {
            $servicePools[$key][$pool]=$serviceRow;
        }
    }
    $rankedServices=[];
    foreach ($servicePools as $poolRows) {
        $options=array_values($poolRows);
        usort($options,fn($a,$b)=>($a['price']<=>$b['price']) ?: strcmp($a['name'],$b['name']));
        $ranked=$options[$requestedServer-1]??null;
        if ($ranked!==null) $rankedServices[]=$ranked;
    }
    $out=$rankedServices;
    usort($out,fn($a,$b)=>($a['price']<=>$b['price']) ?: strcmp($a['name'],$b['name']));
    intl_json(['success'=>true,'data'=>$out,'partial'=>count($sourceFailures)>0,'warning'=>count($sourceFailures)>0?'Some supplier catalogues could not be reached.':'' ]);
}

if (in_array($route,['stock','price','availability'],true)) {
    $selection=intl_parse_number_selection((string)($_GET['service']??''));
    if (!$selection) intl_json(['success'=>false,'available'=>false,'stock'=>null,'error'=>'Please refresh the service list and select a valid number service.'],400);
    $quote=intl_supplier_quote($selection);
    if (empty($quote['success'])) intl_json(['success'=>false,'available'=>false,'stock'=>null,'error'=>intl_supplier_error_message($quote),'errorCode'=>'PROVIDER_UNAVAILABLE'],503);
    $stock=$quote['stock'];
    if ($stock===null) intl_json(['success'=>false,'available'=>false,'stock'=>null,'error'=>'Supplier did not provide a verified stock count. Please try another service.'],502);
    $cost=(float)$quote['cost_ngn']; $price=round($cost+1500,2);
    intl_json(['success'=>true,'available'=>$stock>0,'stock'=>$stock,'price'=>$price,'price_ngn'=>$price,'customer_price'=>$price,'data'=>[
        'service'=>(string)($_GET['service']??''),'country'=>(string)($_GET['country']??''),'stock'=>$stock,'available'=>$stock,
        'supplier_cost_ngn'=>$cost,'customer_price'=>$price,'price_ngn'=>$price,'price'=>$price,'currency'=>'NGN'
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
    $user=intl_user(); $input=intl_input();
    $serviceId=trim((string)($input['service']??'')); $countryId=trim((string)($input['country']??''));
    $selection=intl_parse_number_selection($serviceId);
    if (!$selection) intl_json(['success'=>false,'error'=>'Please refresh the service list and select a valid number service.'],400);
    $pdo=getDBConnection(); intl_ensure_number_order_columns($pdo);
    $quote=intl_supplier_quote($selection);
    if (empty($quote['success'])) intl_json(['success'=>false,'error'=>intl_supplier_error_message($quote)],503);
    if ($quote['stock']!==null && (int)$quote['stock']<=0) intl_json(['success'=>false,'error'=>'Numbers are temporarily out of stock for this selection.','errorCode'=>'OUT_OF_STOCK'],409);
    $supplierCost=(float)$quote['cost_ngn']; $customerPrice=round($supplierCost+1500,2);
    if ($supplierCost<=0 || $customerPrice<=0) intl_json(['success'=>false,'error'=>'Live number price is unavailable.'],502);
    $bal=$pdo->prepare('SELECT balance,account_status FROM users WHERE id=? LIMIT 1'); $bal->execute([(int)$user['id']]); $wallet=$bal->fetch(PDO::FETCH_ASSOC);
    if (!$wallet || ($wallet['account_status']??'')==='suspended') intl_json(['success'=>false,'error'=>'Your account is unavailable.'],403);
    if ((float)$wallet['balance']<$customerPrice) intl_json(['success'=>false,'error'=>'Insufficient wallet balance. Please fund your wallet to continue.'],400);

    $idempotency='SP-NUM-'.strtoupper(bin2hex(random_bytes(12)));
    $provider=$selection['provider']; $server=(int)$selection['internal_server'];
    $selectionKey=$provider.'|'.$server.'|'.$selection['country_id'].'|'.$selection['service_id'];
    $pendingCheck=$pdo->prepare("SELECT id FROM international_number_supplier_attempts WHERE user_id=? AND selection_key=? AND status IN ('submitted','unknown') AND created_at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE) LIMIT 1");
    $pendingCheck->execute([(int)$user['id'],$selectionKey]);
    if ($pendingCheck->fetchColumn()) intl_json(['success'=>false,'pending'=>true,'error'=>'A previous request for this number is still being checked. Please do not submit another purchase yet; contact support if it remains pending.'],409);
    $attempt=$pdo->prepare("INSERT INTO international_number_supplier_attempts (user_id,selection_key,idempotency_key,provider_key,status) VALUES (?,?,?,?, 'submitted')");
    $attempt->execute([(int)$user['id'],$selectionKey,$idempotency,$provider]);
    $payload=['country_id'=>$selection['country_id'],'service_id'=>$selection['service_id'],'idempotency_key'=>$idempotency];
    if ($provider==='xclusive') {
        if ($server!==1) $payload['server_id']=$server;
        $payload['expected_price']=number_format($supplierCost,2,'.','');
    }
    $providerResult=intl_supplier_request($provider,'numbers/orders','POST',$payload);
    $pd=intl_supplier_data($providerResult);
    $rawOrderId=(string)($pd['order_id']??$pd['id']??$providerResult['order_id']??'');
    $phone=(string)($pd['number']??$pd['phone_number']??$pd['phone']??'');
    $pending=(strtolower((string)($pd['status']??''))==='pending' || !empty($pd['request_key']) || (($provider==='xclusive' && ($providerResult['order_outcome']??'')==='unknown')));
    if ($pending && ($rawOrderId==='' || $phone==='')) {
        $pdo->prepare("UPDATE international_number_supplier_attempts SET status='unknown' WHERE idempotency_key=?")->execute([$idempotency]);
        error_log('International number supplier purchase pending reconciliation: '.$provider.' '.$idempotency);
        intl_json(['success'=>false,'pending'=>true,'error'=>'Your number request is being verified. Please do not submit another request for this selection yet. Contact support if it does not update.','request_reference'=>$idempotency],202);
    }
    if (empty($providerResult['success']) || $rawOrderId==='' || $phone==='') {
        $pdo->prepare("UPDATE international_number_supplier_attempts SET status='failed' WHERE idempotency_key=?")->execute([$idempotency]);
        intl_json(['success'=>false,'error'=>intl_supplier_error_message($providerResult),'errorCode'=>(string)($providerResult['code']??'PROVIDER_UNAVAILABLE')],(int)($providerResult['_http_code']??502)>=400?(int)$providerResult['_http_code']:502);
    }
    $actualCost=intl_service_price($pd); if ($actualCost===null) $actualCost=$supplierCost;
    $customerPrice=round($actualCost+1500,2);
    $prefix='x'.$server.'_';
    $providerOrderId=$prefix.$rawOrderId;
    $serviceName=trim((string)($pd['service_name']??$input['service_name']??'International Number'));
    $serviceName=preg_replace('/\s*[·-]\s*Server \d+.*$/u','',$serviceName);
    $countryName=trim((string)($pd['country_name']??''));
    if ($countryName==='') $countryName=intl_resolve_supplier_country_name($selection);
    if ($serviceName==='') $serviceName='International Number';
    $purchasedAt=date('Y-m-d H:i:s');
    $purchasedTimestamp=time();
    $expiryValue=$pd['expires_at']??$pd['expiresAt']??$pd['expiry_at']??$pd['expiryAt']??$pd['expires_at_timestamp']??null;
    $expiryTimestamp=null;
    if (is_numeric($expiryValue)) {
        $candidate=(int)$expiryValue;
        if ($candidate>9999999999) $candidate=(int)floor($candidate/1000);
        if ($candidate>$purchasedTimestamp) $expiryTimestamp=$candidate;
    } elseif (is_string($expiryValue) && trim($expiryValue)!=='') {
        $candidate=strtotime($expiryValue);
        if ($candidate!==false && $candidate>$purchasedTimestamp) $expiryTimestamp=$candidate;
    }
    if ($expiryTimestamp===null) {
        foreach (['expires_in_seconds','expiry_seconds','ttl_seconds','time_left','remaining_seconds'] as $key) {
            if (isset($pd[$key]) && is_numeric($pd[$key]) && (float)$pd[$key]>0) {
                $expiryTimestamp=$purchasedTimestamp+(int)$pd[$key]; break;
            }
        }
    }
    if ($expiryTimestamp===null) {
        foreach (['expires_in_minutes','expiry_minutes'] as $key) {
            if (isset($pd[$key]) && is_numeric($pd[$key]) && (float)$pd[$key]>0) {
                $expiryTimestamp=$purchasedTimestamp+(int)round((float)$pd[$key]*60); break;
            }
        }
    }
    if ($expiryTimestamp===null && isset($pd['expires_in']) && is_numeric($pd['expires_in']) && (float)$pd['expires_in']>0) {
        $expiryTimestamp=$purchasedTimestamp+(int)$pd['expires_in'];
    }
    if ($expiryTimestamp===null) $expiryTimestamp=$purchasedTimestamp+1200;
    $expiresAt=date('Y-m-d H:i:s',$expiryTimestamp);
    $orderRef=generateReference('SP-NUM-IN');
    try {
        $pdo->beginTransaction();
        $check=$pdo->prepare('SELECT * FROM international_number_orders WHERE provider_order_id=? LIMIT 1'); $check->execute([$providerOrderId]); $existing=$check->fetch(PDO::FETCH_ASSOC);
        if ($existing) { $pdo->commit(); intl_json(['success'=>true,'data'=>['order_id'=>$existing['provider_order_id'],'phone_number'=>$existing['phone_number'],'customer_price'=>(float)$existing['customer_price'],'supplier_cost_ngn'=>(float)$existing['supplier_cost_ngn'],'purchased_at'=>$existing['purchased_at'],'expires_at'=>$existing['expires_at']]]); }
        $u=$pdo->prepare('SELECT * FROM users WHERE id=? FOR UPDATE'); $u->execute([(int)$user['id']]); $locked=$u->fetch(PDO::FETCH_ASSOC);
        if (!$locked || ($locked['account_status']??'')==='suspended') throw new Exception('Account is unavailable.');
        if ((float)$locked['balance']<$customerPrice) throw new Exception('Insufficient wallet balance.');
        $before=(float)$locked['balance']; $after=round($before-$customerPrice,2);
        $pdo->prepare('UPDATE users SET balance=?,updated_at=NOW() WHERE id=?')->execute([$after,(int)$user['id']]);
        $profit=round($customerPrice-$actualCost,2);
        $pdo->prepare("INSERT INTO international_number_orders
            (provider_order_id,provider_key,provider_server_id,provider_country_id,provider_service_id,provider_order_raw_id,idempotency_key,
             user_id,order_reference,country_id,country_name,service_id,service_name,phone_number,cost_usd,supplier_cost_ngn,customer_price,profit_ngn,
             provider_status,normalized_status,status_label,purchased_at,expires_at,last_sync,last_checked)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,'waiting_for_code','waiting','Waiting for verification code...',?,?,NOW(),NOW())")
            ->execute([$providerOrderId,$provider,$provider==='xclusive'?(string)$server:null,$selection['country_id'],$selection['service_id'],$rawOrderId,$idempotency,
                (int)$user['id'],$orderRef,$countryId,$countryName,$selection['service_id'],$serviceName,$phone,$actualCost,$customerPrice,$profit,$purchasedAt,$expiresAt]);
        $txRef=generateReference('TX-PUR');
        $pdo->prepare("INSERT INTO transactions (user_id,type,amount,balance_before,balance_after,reference,description,created_at) VALUES (?, 'purchase', ?, ?, ?, ?, ?, NOW())")
            ->execute([(int)$user['id'],$customerPrice,$before,$after,$txRef,'International Number - '.$phone]);
        $pdo->prepare("INSERT INTO notifications (user_id,title,message,type,reference_id,link_route,read_status,created_at) VALUES (?,?,?,?,?,'numbers',0,NOW())")
            ->execute([(int)$user['id'],'International Number Activated! 📱','Your virtual number '.$phone.' is ready.','order',$orderRef]);
        $pdo->prepare("UPDATE international_number_supplier_attempts SET status='succeeded',provider_order_id=? WHERE idempotency_key=?")->execute([$providerOrderId,$idempotency]);
        $pdo->commit();
        intl_json(['success'=>true,'data'=>['order_id'=>$providerOrderId,'phone_number'=>$phone,'customer_price'=>$customerPrice,'cost_usd'=>0,'supplier_cost_ngn'=>$actualCost,'profit_ngn'=>$profit,'purchased_at'=>$purchasedAt,'expires_at'=>$expiresAt,'order_reference'=>$orderRef,'new_balance'=>$after]]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $cancelRow=['provider_key'=>$provider,'provider_server_id'=>(string)$server,'provider_order_raw_id'=>$rawOrderId,'provider_order_id'=>$providerOrderId];
        $cancelResult=intl_supplier_order_request($cancelRow,'cancel');
        $pdo->prepare("UPDATE international_number_supplier_attempts SET status=? WHERE idempotency_key=?")->execute([!empty($cancelResult['success'])?'failed':'unknown',$idempotency]);
        $msg=strpos(strtolower($e->getMessage()),'insufficient')!==false?'Insufficient wallet balance. Please fund your wallet to continue.':'Unable to complete the number purchase. Please try again.';
        intl_json(['success'=>false,'error'=>$msg],400);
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

    $pdo=getDBConnection(); intl_ensure_number_order_columns($pdo);
    $stmt=$pdo->prepare("SELECT * FROM international_number_orders WHERE provider_order_id=? AND user_id=? LIMIT 1");
    $stmt->execute([$orderId,(int)$user['id']]);
    $row=$stmt->fetch();
    if (!$row) intl_json(['success'=>false,'error'=>'Order not found.'],404);

    // A completed cancellation/refund is terminal in MySQL. Do not let a
    // stale supplier status response resurrect it as waiting/processing on refresh.
    if (!empty($row['admin_status_override']) || (int)$row['refunded'] === 1 || in_array(strtolower((string)$row['normalized_status']), ['cancelled','refunded','expired'], true)) {
        intl_json(['success'=>true,'data'=>intl_order_row($row)]);
    }

    $provider=intl_supplier_order_request($row,'status');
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

    $pdo=getDBConnection(); intl_ensure_number_order_columns($pdo);
    $stmt=$pdo->prepare("SELECT * FROM international_number_orders WHERE provider_order_id=? AND user_id=? LIMIT 1");
    $stmt->execute([$orderId,(int)$user['id']]);
    $row=$stmt->fetch();
    if (!$row) intl_json(['success'=>false,'error'=>'Order not found.'],404);

    if ((int)$row['refunded']===1 || in_array($row['normalized_status'],['cancelled','refunded','expired'],true)) {
        intl_json(['success'=>true,'refunded'=>true,'data'=>intl_order_row($row)]);
    }

    if (intl_is_usa_whatsapp($row)) {
        intl_json(['success'=>false,'error'=>'USA WhatsApp activations cannot be manually cancelled. They remain active until the supplier expires them and are refunded if no SMS code arrives.'],400);
    }
    if (in_array($row['normalized_status'],['received','completed'],true) || !empty($row['sms'])) {
        intl_json(['success'=>false,'error'=>'This number has already received a verification code and cannot be cancelled.'],400);
    }

    $provider=intl_supplier_order_request($row,'cancel');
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
    intl_ensure_number_order_columns($pdo);

    $stmt=$pdo->prepare("
        SELECT * FROM international_number_orders
        WHERE user_id=?
          AND refunded=0
          AND normalized_status NOT IN ('received','completed','cancelled','refunded','expired')
          AND (admin_status_override IS NULL OR admin_status_override='')
          AND expires_at <= NOW()
        ORDER BY expires_at ASC
        LIMIT 20
    ");
    $stmt->execute([(int)$user['id']]);
    $rows=$stmt->fetchAll();

    $processed=0;
    foreach ($rows as $row) {
        $provider=intl_supplier_order_request($row,'status');
        $normalized=null;
        if (!empty($provider['success'])) {
            [$normalized,$label,$code,$fullSms]=intl_sync_status($pdo,$row,$provider);
            if ($code) continue;
        }

        // USA WhatsApp must never be cancelled by our timer. Wait for the
        // supplier's own status to report expiry/cancellation, then refund.
        if (intl_is_usa_whatsapp($row)) {
            if (in_array($normalized,['cancelled','refunded','expired'],true)) {
                try {
                    $pdo->beginTransaction();
                    $fresh=$pdo->prepare("SELECT * FROM international_number_orders WHERE id=? FOR UPDATE");
                    $fresh->execute([(int)$row['id']]);
                    $locked=$fresh->fetch();
                    if ($locked && !$locked['refunded']) {
                        $ref=intl_refund_locked($pdo,$locked,'International number expired');
                        $pdo->prepare("UPDATE international_number_orders SET refunded=1,refund_transaction_reference=?,cancelled_at=IFNULL(cancelled_at,NOW()),cancellation_pending=0 WHERE id=?")
                            ->execute([$ref,(int)$row['id']]);
                    }
                    $pdo->commit();
                    $processed++;
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                }
            }
            continue;
        }

        // Legacy InstantNums activations can remain in a permanent cancellation-pending
        // state when the retired supplier no longer accepts requests. Once such an
        // activation is over 24 hours past its saved expiry, finalize it locally and
        // refund it (the provider status check above still gets first chance to return an OTP).
        $isLegacyInstantNums = strtolower((string)($row['provider_key'] ?? 'instantnums')) === 'instantnums';
        $expiryTime = strtotime((string)($row['expires_at'] ?? '')) ?: 0;
        if ($isLegacyInstantNums && $expiryTime > 0 && $expiryTime <= (time() - 86400)) {
            try {
                $pdo->beginTransaction();
                $fresh=$pdo->prepare("SELECT * FROM international_number_orders WHERE id=? FOR UPDATE");
                $fresh->execute([(int)$row['id']]);
                $locked=$fresh->fetch();
                if ($locked && !$locked['refunded'] && empty($locked['sms']) && empty($locked['full_sms'])) {
                    $ref=intl_refund_locked($pdo,$locked,'Legacy InstantNums activation expired');
                    $pdo->prepare("UPDATE international_number_orders SET normalized_status='expired',status_label='Expired',provider_status='expired',provider_cancelled=1,refunded=1,refund_transaction_reference=?,cancelled_at=IFNULL(cancelled_at,NOW()),cancellation_pending=0,last_sync=NOW(),last_checked=NOW(),updated_at=NOW() WHERE id=?")
                        ->execute([$ref,(int)$row['id']]);
                }
                $pdo->commit();
                $processed++;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Legacy InstantNums expiry finalization failed: '.$e->getMessage());
            }
            continue;
        }

        $cancel=intl_supplier_order_request($row,'cancel');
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
