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
        $rows = $categoryData['records'] ?? $categoryData['categories'] ?? (isset($categoryData[0]) ? $categoryData : []);
        $rows = array_values(array_filter(is_array($rows) ? $rows : [], function($c) {
            $label = strtolower((string)($c['name'] ?? $c['slug'] ?? ''));
            return !preg_match('/smm|boost|follower|likes|views|subscriber/', $label);
        }));
        $out = array_map(function($c) {
            return ['id' => (string)($c['id'] ?? $c['slug'] ?? ''), 'name' => (string)($c['name'] ?? $c['short_name'] ?? $c['slug'] ?? 'Accounts'), 'slug' => (string)($c['slug'] ?? $c['id'] ?? ''), 'product_count' => (int)($c['product_count'] ?? 0)];
        }, $rows);
        lpJson(['success' => true, 'data' => $out]);
    }

    if ($action === 'products' && $method === 'GET') {
        $allRows = [];
        // LogsPoll's documented catalogue can exceed 20 pages (the supplied example reports 63).
        // Keep a hard ceiling, but never return a silently truncated catalogue.
        $maxPages = 100;
        for ($page = 1; $page <= $maxPages; $page++) {
            $query = '/products?availability=in-stock&limit=200&page=' . $page;
            if (!empty($_GET['category'])) $query .= '&category=' . rawurlencode((string)$_GET['category']);
            if (!empty($_GET['q'])) $query .= '&q=' . rawurlencode((string)$_GET['q']);
            $r = lpRequest($query);
            if (!$r['ok']) {
                if ($page === 1) lpJson(['success' => false, 'error' => $r['error']], 503);
                lpJson(['success' => false, 'error' => 'LogsPoll catalogue pagination failed; an incomplete product list was not returned.'], 503);
            }
            $pageData = lpData($r['body']);
            $rows = $pageData['products'] ?? (isset($pageData[0]) ? $pageData : []);
            $reportedPages = isset($pageData['pages']) && is_numeric($pageData['pages']) ? (int)$pageData['pages'] : 0;
            $reportedTotal = isset($pageData['total']) && is_numeric($pageData['total']) ? (int)$pageData['total'] : 0;
            if (!is_array($rows)) {
                lpJson(['success' => false, 'error' => 'LogsPoll returned an invalid catalogue page.'], 503);
            }
            if (!$rows) {
                if (($reportedPages > 0 && $page < $reportedPages) || ($reportedTotal > count($allRows))) {
                    lpJson(['success' => false, 'error' => 'LogsPoll catalogue ended before its reported total; an incomplete product list was not returned.'], 503);
                }
                break;
            }
            $allRows = array_merge($allRows, $rows);
            // Prefer supplier metadata. Otherwise request the next page until an empty
            // page confirms completion; do not assume a short page means the last page.
            if ($reportedPages > 0 && $page >= $reportedPages) break;
            if ($reportedTotal > 0 && count($allRows) >= $reportedTotal) break;
            if ($page === $maxPages) {
                lpJson(['success' => false, 'error' => 'LogsPoll catalogue exceeds the supported pagination limit; an incomplete product list was not returned.'], 503);
            }
        }
        $out = [];
        foreach ($allRows as $p) {
            // Match the Node mapper's non-empty name/category fallbacks exactly.
            $productName = trim((string)($p['name'] ?? ''));
            if ($productName === '') $productName = trim((string)($p['title'] ?? ''));
            $productCategory = trim((string)($p['category_name'] ?? ''));
            if ($productCategory === '') $productCategory = trim((string)($p['category'] ?? 'Accounts & Logs'));
            // Some legacy supplier responses put a server tier (e.g. "server1") in
            // the category field. Never display that internal routing label as a category.
            if (preg_match('/^server\\d+$/i', $productCategory)) $productCategory = 'Accounts & Logs';
            $label = strtolower(($productName !== '' ? $productName : 'Account') . ' ' . ($productCategory !== '' ? $productCategory : 'Accounts & Logs'));
            if (preg_match('/smm|boost|follower|likes|views|subscriber/', $label)) continue;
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
                'supplier_price' => $supplierPrice,
                'price' => $sellingPrice,
                'stock' => $stock,
                'in_stock' => $stock > 0,
                'features' => []
            ];
        }
        lpJson(['success' => true, 'data' => $out]);
    }

    if ($action === 'test' && $method === 'GET') {
        if (!isAdmin()) lpJson(['success' => false, 'error' => 'Administrator access required.'], 403);
        $balance = lpRequest('/balance', true);
        if (!$balance['ok']) lpJson(['success' => false, 'error' => $balance['error']], 503);
        $cats = lpRequest('/categories');
        $prods = lpRequest('/products?limit=1');
        if (!$cats['ok'] || !$prods['ok']) {
            $error = !$cats['ok'] ? $cats['error'] : $prods['error'];
            lpJson(['success' => false, 'error' => $error ?: 'LogsPoll catalogue check failed.'], 503);
        }
        $catData = lpData($cats['body']);
        $productData = lpData($prods['body']);
        $categoryRows = $catData['records'] ?? $catData['categories'] ?? (isset($catData[0]) ? $catData : []);
        $productRows = $productData['products'] ?? (isset($productData[0]) ? $productData : []);
        // Confirm credentials without exposing the supplier's private wallet balance in admin diagnostics.
        lpJson(['success' => true, 'data' => ['connected' => true, 'provider' => 'LogsPoll', 'categories_count' => is_array($categoryRows) ? count($categoryRows) : 0, 'products_count' => (int)($productData['total'] ?? (is_array($productRows) ? count($productRows) : 0))]]);
    }

    if ($action === 'order' && $method === 'POST') {
        lpJson([
            'success' => false,
            'code' => 'WALLET_LEDGER_NOT_READY',
            'error' => 'Accounts & Logs purchases are temporarily unavailable while the customer wallet and refund ledger are being unified. No money has been deducted.'
        ], 503);
    }

    if ($action === 'status' && $method === 'GET') {
        lpJson([
            'success' => false,
            'code' => 'ORDER_STATUS_NOT_AVAILABLE',
            'error' => 'LogsPoll order tracking will be enabled together with secure customer-wallet ordering.'
        ], 503);
    }

    lpJson(['success' => false, 'error' => 'Unknown LogsPoll action.'], 404);
} catch (Throwable $e) {
    error_log('LogsPoll API error: ' . $e->getMessage());
    lpJson(['success' => false, 'error' => 'LogsPoll request could not be completed. Please try again later.'], 500);
}
