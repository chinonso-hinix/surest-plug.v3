<?php
/**
 * LogsPoll integration for Surest Plug Accounts & Logs.
 * Catalog access is public; the supplier key is server-side.
 * Ordering stays fail-closed until Surest Plug's customer wallet ledger is authoritative.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: ' . (isset($_SERVER['HTTP_ORIGIN']) && parse_url($_SERVER['HTTP_ORIGIN'], PHP_URL_HOST) === ($_SERVER['HTTP_HOST'] ?? '') ? $_SERVER['HTTP_ORIGIN'] : 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')));
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/../includes/auth.php';

// Reject cross-site order submissions. Same-origin JSON requests are allowed.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '') {
        $originHost = strtolower((string)parse_url($origin, PHP_URL_HOST));
        $requestHost = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($originHost === '' || ($originHost !== $requestHost && $originHost !== preg_replace('/:\\d+$/', '', $requestHost))) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Cross-origin order requests are not allowed.']);
            exit;
        }
    }
}

function lpConfig(): array {
    $cfg = [];
    $path = __DIR__ . '/../config/server_config.php';
    if (is_file($path)) {
        $loaded = require $path;
        if (is_array($loaded)) $cfg = $loaded;
    }
    return $cfg;
}
function lpKey(): string {
    $cfg = lpConfig();
    return trim((string)($cfg['LOGSPOLL_API_KEY'] ?? getenv('LOGSPOLL_API_KEY') ?: ''));
}
function lpBase(): string {
    $cfg = lpConfig();
    return rtrim((string)($cfg['LOGSPOLL_API_BASE_URL'] ?? getenv('LOGSPOLL_API_BASE_URL') ?: 'https://logspoll.com/api/v1'), '/');
}
function lpRequest(string $path, bool $auth = false, ?array $payload = null, ?string $idempotency = null): array {
    $url = lpBase() . $path;
    $headers = ['Accept: application/json'];
    if ($auth) {
        $key = lpKey();
        if ($key === '') return ['ok' => false, 'status' => 503, 'error' => 'LogsPoll API key is not configured on the server.'];
        $headers[] = 'Authorization: Bearer ' . $key;
    }
    if ($payload !== null) $headers[] = 'Content-Type: application/json';
    if ($idempotency !== null) $headers[] = 'Idempotency-Key: ' . $idempotency;
    if (!function_exists('curl_init')) return ['ok' => false, 'status' => 503, 'error' => 'Server HTTP client is unavailable.'];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CUSTOMREQUEST => $payload === null ? 'GET' : 'POST',
        CURLOPT_POSTFIELDS => $payload === null ? null : json_encode($payload),
    ]);
    $raw = curl_exec($ch);
    $curlError = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false) return ['ok' => false, 'status' => 0, 'ambiguous' => true, 'error' => $curlError ?: 'Supplier connection failed.'];
    $body = json_decode($raw, true);
    if (!is_array($body)) return ['ok' => false, 'status' => $status, 'ambiguous' => $status >= 500 || $status === 0, 'error' => 'LogsPoll returned an unreadable response.'];
    if ($status < 200 || $status >= 300 || (($body['success'] ?? true) === false) || (($body['ok'] ?? true) === false)) {
        return ['ok' => false, 'status' => $status, 'ambiguous' => $status >= 500, 'error' => (string)($body['message'] ?? $body['error'] ?? 'LogsPoll request failed.'), 'body' => $body];
    }
    return ['ok' => true, 'status' => $status, 'body' => $body];
}
function lpData(array $body): array {
    for ($i = 0; $i < 3; $i++) {
        if (isset($body['product']) && is_array($body['product'])) { $body = $body['product']; continue; }
        if (isset($body['data']) && is_array($body['data'])) { $body = $body['data']; continue; }
        break;
    }
    return $body;
}
function lpRecords(array $data, array $keys): array {
    foreach ($keys as $key) {
        if (isset($data[$key]) && is_array($data[$key])) return array_values($data[$key]);
    }
    return isset($data[0]) && is_array($data[0]) ? $data : [];
}
function lpPrice(array $p): float {
    if (isset($p['price']) && is_numeric($p['price']) && (float)$p['price'] > 0) return (float)$p['price'];
    if (isset($p['price_minor']) && is_numeric($p['price_minor']) && (float)$p['price_minor'] > 0) return ((float)$p['price_minor']) / 100;
    return 0.0;
}
function lpSellingPrice(float $supplierPrice): float {
    if (!is_finite($supplierPrice) || $supplierPrice <= 0) return 0.0;
    if ($supplierPrice < 10000) return round($supplierPrice * 2);
    if ($supplierPrice <= 100000) return round($supplierPrice + 5000);
    if ($supplierPrice <= 500000) return round($supplierPrice + 15000);
    return round($supplierPrice + 25000);
}

function lpJson(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

$action = strtolower(trim((string)($_GET['action'] ?? 'products')));
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($action === 'categories' && $method === 'GET') {
        $r = lpRequest('/categories');
        if (!$r['ok']) lpJson(['success' => false, 'error' => $r['error']], 503);
        $categoryData = lpData($r['body']);
        $hasCategoryRows = $categoryData === []
            || isset($categoryData[0])
            || (isset($categoryData['records']) && is_array($categoryData['records']))
            || (isset($categoryData['categories']) && is_array($categoryData['categories']));
        if (!$hasCategoryRows) {
            lpJson(['success' => false, 'error' => 'LogsPoll returned an invalid categories response.'], 503);
        }
        $rows = $categoryData['records'] ?? $categoryData['categories'] ?? (isset($categoryData[0]) ? $categoryData : []);
        $rows = array_values(array_filter(is_array($rows) ? $rows : [], function($c) {
            if (!is_array($c)) return false;
            $label = strtolower((string)($c['name'] ?? $c['slug'] ?? ''));
            return !preg_match('/smm|boost|follower|likes|views|subscriber/', $label);
        }));
        $out = array_map(function($c) {
            return ['id' => (string)($c['id'] ?? $c['slug'] ?? ''), 'name' => (string)($c['name'] ?? $c['short_name'] ?? $c['slug'] ?? 'Accounts'), 'slug' => (string)($c['slug'] ?? $c['id'] ?? ''), 'product_count' => (int)($c['product_count'] ?? 0)];
        }, $rows);
        lpJson(['success' => true, 'data' => $out]);
    }

    if ($action === 'products' && $method === 'GET') {
        $pageValue = isset($_GET['page']) && is_numeric($_GET['page']) ? (float)$_GET['page'] : 1.0;
        $page = is_finite($pageValue) && $pageValue > 0 && floor($pageValue) === $pageValue && $pageValue <= PHP_INT_MAX
            ? (int)$pageValue
            : 1;
        $query = '/products?availability=in-stock&page=' . $page;
        $category = trim((string)($_GET['category'] ?? ''));
        if ($category !== '' && $category !== 'all') $query .= '&main_category=' . rawurlencode($category);
        $search = substr(trim((string)($_GET['q'] ?? '')), 0, 120);
        if ($search !== '') $query .= '&q=' . rawurlencode($search);
        $r = lpRequest($query);
        if (!$r['ok']) lpJson(['success' => false, 'error' => $r['error']], 503);
        $pageData = lpData($r['body']);
        // Match the Node catalogue mapper: accept either products or records wrappers,
        // including a direct list, without mistaking pagination metadata for products.
        $allRows = lpRecords($pageData, ['records', 'products']);
        $hasProductRows = $pageData === []
            || (isset($pageData['records']) && is_array($pageData['records']))
            || (isset($pageData['products']) && is_array($pageData['products']))
            || (isset($pageData[0]) && is_array($pageData[0]));
        if (!$hasProductRows) {
            lpJson(['success' => false, 'error' => 'LogsPoll returned an invalid catalogue page.'], 503);
        }
        $out = [];
        foreach ($allRows as $p) {
            if (!is_array($p)) continue;
            // Match the Node mapper's non-empty name/category fallbacks exactly.
            $productName = trim((string)($p['name'] ?? ''));
            if ($productName === '') $productName = trim((string)($p['title'] ?? ''));
            $productCategory = trim((string)($p['category_name'] ?? ''));
            if ($productCategory === '') $productCategory = trim((string)($p['category'] ?? 'Accounts & Logs'));
            // Some legacy supplier responses put a server tier (e.g. "server1") in
            // the category field. Never display that internal routing label as a category.
            if (preg_match('/^server\\d+$/i', $productCategory)) $productCategory = 'Accounts & Logs';
            $label = strtolower(($productName !== '' ? $productName : 'Account') . ' ' . ($productCategory !== '' ? $productCategory : 'Accounts & Logs'));
            if (preg_match('/smm|boost|follower|likes|views|subscriber/i', $label)) continue;
            $productId = trim((string)($p['id'] ?? ''));
            if ($productId === '') $productId = trim((string)($p['slug'] ?? ''));
            if ($productId === '') continue;
            $stock = (int)($p['available_quantity'] ?? $p['stock'] ?? 0);
            $supplierPrice = lpPrice($p);
            $sellingPrice = lpSellingPrice($supplierPrice);
            if ($supplierPrice <= 0 || $sellingPrice <= 0) continue;
            $out[] = [
                'id' => $productId,
                'title' => $productName !== '' ? $productName : 'Account',
                'category' => $productCategory !== '' ? $productCategory : 'Accounts & Logs',
                'description' => (string)($p['description'] ?? ''),
                'price' => $sellingPrice,
                'stock' => $stock,
                'in_stock' => $stock > 0,
                'features' => []
            ];
        }
        $pages = isset($pageData['pages']) && is_numeric($pageData['pages']) ? (int)$pageData['pages'] : null;
        $total = isset($pageData['total']) && is_numeric($pageData['total']) ? (int)$pageData['total'] : null;
        lpJson(['success' => true, 'data' => $out, 'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total]]);
    }

    if ($action === 'test' && $method === 'GET') {
        if (!isAdmin()) lpJson(['success' => false, 'error' => 'Administrator access required.'], 403);
        $balance = lpRequest('/balance', true);
        if (!$balance['ok']) lpJson(['success' => false, 'error' => $balance['error']], 503);
        $cats = lpRequest('/categories');
        $prods = lpRequest('/products?page=1');
        if (!$cats['ok'] || !$prods['ok']) {
            $error = !$cats['ok'] ? $cats['error'] : $prods['error'];
            lpJson(['success' => false, 'error' => $error ?: 'LogsPoll catalogue check failed.'], 503);
        }
        $catData = lpData($cats['body']);
        $productData = lpData($prods['body']);
        $categoryRows = $catData['records'] ?? $catData['categories'] ?? ($catData === [] || isset($catData[0]) ? $catData : null);
        $productRows = lpRecords($productData, ['records', 'products']);
        $hasCategories = $catData === [] || is_array($categoryRows);
        $hasProducts = $productData === []
            || isset($productData['records']) && is_array($productData['records'])
            || isset($productData['products']) && is_array($productData['products'])
            || isset($productData[0]) && is_array($productData[0]);
        if (!$hasCategories || !$hasProducts) {
            lpJson(['success' => false, 'error' => 'LogsPoll returned an invalid catalogue response during connection testing.'], 503);
        }
        // Confirm credentials and catalogue shape without exposing the supplier's private wallet balance.
        lpJson(['success' => true, 'data' => ['connected' => true, 'provider' => 'LogsPoll', 'categories_count' => count($categoryRows), 'products_count' => (int)($productData['total'] ?? count($productRows))]]);
    }

    if ($action === 'order' && $method === 'POST') {
        lpJson([
            'success' => false,
            'code' => 'WALLET_LEDGER_NOT_READY',
            'error' => 'Accounts & Logs purchases are temporarily unavailable while the customer wallet and refund ledger are being unified. No money has been deducted.'
        ], 503);
    }

    if ($action === 'status' && $method === 'GET') {
        $user = getCurrentUser();
        if (!$user) {
            lpJson(['success' => false, 'error' => 'Please sign in to view order status.'], 401);
        }

        $orderReference = trim((string)($_GET['order_reference'] ?? ''));
        if ($orderReference === '' || strlen($orderReference) > 60) {
            lpJson(['success' => false, 'error' => 'A valid order_reference is required.'], 400);
        }

        $pdo = getDBConnection();
        if (($user['role'] ?? '') === 'admin') {
            $stmt = $pdo->prepare(
                "SELECT order_reference, product_name, amount, currency, status,
                        created_at, updated_at, submitted_at, completed_at, refunded_at
                 FROM accounts_logs_orders
                 WHERE order_reference = ? LIMIT 1"
            );
            $stmt->execute([$orderReference]);
        } else {
            $stmt = $pdo->prepare(
                "SELECT order_reference, product_name, amount, currency, status,
                        created_at, updated_at, submitted_at, completed_at, refunded_at
                 FROM accounts_logs_orders
                 WHERE order_reference = ? AND user_id = ? LIMIT 1"
            );
            $stmt->execute([$orderReference, (int)$user['id']]);
        }

        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            lpJson(['success' => false, 'error' => 'Order not found.'], 404);
        }

        $order['amount'] = (float)$order['amount'];
        lpJson(['success' => true, 'data' => $order]);
    }

    lpJson(['success' => false, 'error' => 'Unknown LogsPoll action.'], 404);
} catch (Throwable $e) {
    error_log('LogsPoll API error: ' . $e->getMessage());
    lpJson(['success' => false, 'error' => 'LogsPoll request could not be completed. Please try again later.'], 500);
}
