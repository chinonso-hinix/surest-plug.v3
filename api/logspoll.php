<?php
/**
 * LogsPoll integration for Surest Plug Accounts & Logs.
 * Catalog access is public; the supplier key is server-side.
 * Orders use the authoritative MySQL wallet reservation/idempotency/refund ledger.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: ' . (isset($_SERVER['HTTP_ORIGIN']) && parse_url($_SERVER['HTTP_ORIGIN'], PHP_URL_HOST) === ($_SERVER['HTTP_HOST'] ?? '') ? $_SERVER['HTTP_ORIGIN'] : 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')));
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Requested-With, Idempotency-Key');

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
    if (!is_array($body)) return ['ok' => false, 'status' => $status, 'ambiguous' => $payload !== null || $status >= 500 || $status === 0, 'error' => 'LogsPoll returned an unreadable response.'];
    $providerMessage = strtolower((string)json_encode($body, JSON_UNESCAPED_SLASHES));
    // Treat explicit supplier-wallet rejection text as failure even if the API returns HTTP 200
    // or omits its success=false flag.
    $definitiveBalanceRejection = (bool)preg_match('/insufficient.{0,40}(balance|fund|credit)|(?:low|empty|not enough).{0,30}(balance|fund|credit)|(?:balance|wallet).{0,40}(insufficient|low|empty|not enough|exhausted)/i', $providerMessage);
    if ($status < 200 || $status >= 300 || (($body['success'] ?? true) === false) || (($body['ok'] ?? true) === false) || $definitiveBalanceRejection) {
        // A confirmed supplier-wallet rejection means no order was accepted; refund it immediately.
        return [
            'ok' => false,
            'status' => $status,
            'ambiguous' => $definitiveBalanceRejection ? false : ($payload !== null || $status >= 500),
            'definitive_rejection' => $definitiveBalanceRejection,
            'error' => (string)($body['message'] ?? $body['error'] ?? $body['detail'] ?? 'LogsPoll request failed.'),
            'body' => $body
        ];
    }
    return ['ok' => true, 'status' => $status, 'body' => $body];
}
function lpData(array $body): array {
    // Preserve pagination metadata when a supplier wraps its records in data.
    $metadata = [];
    $metadataKeys = ['meta', 'pagination', 'pages', 'total', 'total_pages', 'totalPages', 'page', 'per_page', 'perPage', 'has_next', 'has_more'];
    foreach ($metadataKeys as $key) {
        if (array_key_exists($key, $body)) $metadata[$key] = $body[$key];
    }

    for ($i = 0; $i < 3; $i++) {
        if (isset($body['product']) && is_array($body['product'])) { $body = $body['product']; continue; }
        if (isset($body['data']) && is_array($body['data'])) { $body = $body['data']; continue; }
        break;
    }

    if ($metadata) {
        // Wrap a direct list as records so its pagination fields can coexist
        // without changing the normalized record extraction contract.
        if (isset($body[0]) && is_array($body[0])) $body = ['records' => $body];
        foreach ($metadata as $key => $value) {
            if (!array_key_exists($key, $body)) $body[$key] = $value;
        }
    }
    return $body;
}
function lpRecords(array $data, array $keys): array {
    // Accept the supplier's documented records/products shapes and common
    // collection wrappers without treating pagination objects as product rows.
    foreach (array_values(array_unique(array_merge($keys, ['items', 'results', 'listings', 'data', 'result', 'response', 'payload']))) as $key) {
        if (!isset($data[$key]) || !is_array($data[$key])) continue;
        $candidate = $data[$key];
        if (isset($candidate[0]) && is_array($candidate[0])) return array_values($candidate);
        $nested = lpRecords($candidate, $keys);
        if ($nested) return $nested;
    }
    return isset($data[0]) && is_array($data[0]) ? array_values($data) : [];
}
function lpHasRecords(array $data, array $keys): bool {
    if (isset($data[0]) && is_array($data[0])) return true;
    foreach (array_values(array_unique(array_merge($keys, ['items', 'results', 'listings', 'data', 'result', 'response', 'payload']))) as $key) {
        if (!isset($data[$key]) || !is_array($data[$key])) continue;
        $candidate = $data[$key];
        if (isset($candidate[0]) && is_array($candidate[0])) return true;
        if (lpHasRecords($candidate, $keys)) return true;
    }
    return false;
}
function lpCanonicalCategorySlug(string $category): string {
    $normalized = strtolower(trim(preg_replace('/[^a-z0-9]+/i', ' ', $category)));
    $aliases = [
        'facebook' => ['facebook', 'fb'],
        'instagram' => ['instagram', 'ig'],
        'twitter' => ['twitter', 'twitter x'],
        'tiktok' => ['tiktok', 'tik tok'],
        'gmail' => ['gmail', 'google mail'],
        'vpn' => ['vpn']
    ];
    foreach ($aliases as $slug => $terms) {
        foreach ($terms as $term) {
            if (preg_match('/(?:^| )' . preg_quote($term, '/') . '(?: |$)/', $normalized)) return $slug;
        }
    }
    return '';
}
function lpNormalizeCategoryKey(string $value): string {
    // Match the actual selected category identifier or label. Do not singularize
    // or perform fuzzy platform matching: "Facebook Account", "Facebook Accounts"
    // and "Country Facebook" are distinct supplier categories.
    return strtolower(trim($value));
}
function lpSlugifyCategory(string $value): string {
    return strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '-', trim($value)), '-'));
}
function lpResolveCategorySlug(string $category): string {
    $category = trim($category);
    if ($category === '' || strtolower($category) === 'all') return '';

    // Live LogsPoll diagnostics confirm that main_category accepts the exact
    // category name, while its slug and ID return empty product pages. Resolve
    // any UI id/slug/name to the supplier's canonical display name.
    $response = lpRequest('/categories');
    if ($response['ok']) {
        $data = lpData($response['body']);
        $rows = lpRecords($data, ['records', 'categories']);
        $needle = lpNormalizeCategoryKey($category);
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $id = trim((string)($row['id'] ?? ''));
            $slug = trim((string)($row['slug'] ?? ''));
            $name = trim((string)($row['name'] ?? $row['short_name'] ?? ''));
            if (($id !== '' && lpNormalizeCategoryKey($id) === $needle)
                || ($slug !== '' && lpNormalizeCategoryKey($slug) === $needle)
                || ($name !== '' && lpNormalizeCategoryKey($name) === $needle)) {
                if ($name !== '') return $name;
                if ($slug !== '') return $slug;
            }
        }
    }

    // If categories cannot be fetched, preserve the caller's value rather than
    // converting a potentially valid category name into a non-matching slug.
    return $category;
}
function lpPrice(array $p): float {
    // LogsPoll's published catalogue uses price_minor (NGN minor units), while
    // older catalogue projections may expose a major-unit selling_price/price.
    foreach (['price', 'selling_price', 'price_ngn', 'unit_price', 'amount'] as $field) {
        if (isset($p[$field]) && is_numeric($p[$field]) && (float)$p[$field] > 0) return (float)$p[$field];
    }
    foreach (['price_minor', 'selling_price_minor', 'amount_minor'] as $field) {
        if (isset($p[$field]) && is_numeric($p[$field]) && (float)$p[$field] > 0) return ((float)$p[$field]) / 100;
    }
    return 0.0;
}
function lpSellingPrice(float $supplierPrice): float {
    if (!is_finite($supplierPrice) || $supplierPrice <= 0) return 0.0;
    if ($supplierPrice < 10000) return round($supplierPrice * 2);
    if ($supplierPrice <= 100000) return round($supplierPrice + 5000);
    if ($supplierPrice <= 500000) return round($supplierPrice + 15000);
    return round($supplierPrice + 25000);
}

require_once __DIR__ . '/../includes/logspoll_helpers.php';

function lpJson(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

$action = strtolower(trim((string)($_GET['action'] ?? 'products')));
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($action === 'diagnostics' && $method === 'GET') {
        if (!isAdmin()) lpJson(['success' => false, 'error' => 'Administrator access required.'], 403);
        $probe = function(string $path): array {
            $response = lpRequest($path);
            if (!$response['ok']) return ['ok' => false, 'http_status' => (int)($response['status'] ?? 0), 'error' => (string)($response['error'] ?? 'Supplier request failed.')];
            $body = $response['body']; $data = lpData($body);
            return ['ok' => true, 'http_status' => (int)($response['status'] ?? 200), 'top_level_keys' => array_slice(array_keys($body), 0, 20), 'record_count' => count(lpRecords($data, ['records', 'products', 'categories'])), 'response_shape_valid' => lpHasRecords($data, ['records', 'products', 'categories'])];
        };
        $categoryResponse = lpRequest('/categories'); $target = null;
        if ($categoryResponse['ok']) {
            foreach (lpRecords(lpData($categoryResponse['body']), ['records', 'categories']) as $row) {
                if (is_array($row) && strpos(strtolower((string)($row['name'] ?? '')), 'facebook') !== false) { $target = $row; break; }
            }
        }
        $categoryProbes = [];
        if (is_array($target)) {
            foreach (['slug' => trim((string)($target['slug'] ?? '')), 'id' => trim((string)($target['id'] ?? '')), 'name' => trim((string)($target['name'] ?? ''))] as $kind => $value) {
                if ($value !== '') $categoryProbes[$kind] = $probe('/products?page=1&main_category=' . rawurlencode($value));
            }
        }
        $facebookName = is_array($target) ? trim((string)($target['name'] ?? '')) : '';
        $facebookPage1 = $facebookName !== '' ? $probe('/products?page=1&main_category=' . rawurlencode($facebookName)) : null;
        $facebookPage2 = $facebookName !== '' ? $probe('/products?page=2&main_category=' . rawurlencode($facebookName)) : null;
        lpJson(['success' => true, 'checks' => [
            'categories' => $probe('/categories'),
            'all_products_page_1' => $probe('/products?page=1'),
            'all_products_page_2' => $probe('/products?page=2'),
            'facebook_category_found' => is_array($target),
            'facebook_category_probes' => $categoryProbes,
            'facebook_category_page_1' => $facebookPage1,
            'facebook_category_page_2' => $facebookPage2
        ], 'note' => 'Sanitized diagnostics only; no API keys, credentials, or raw product records are returned.']);
    }

    if ($action === 'categories' && $method === 'GET') {
        $r = lpRequest('/categories');
        if (!$r['ok']) lpJson(['success' => false, 'error' => 'Account categories are temporarily unavailable. Please try again shortly.'], 503);
        $categoryData = lpData($r['body']);
        $hasCategoryRows = $categoryData === []
            || isset($categoryData[0])
            || (isset($categoryData['records']) && is_array($categoryData['records']))
            || (isset($categoryData['categories']) && is_array($categoryData['categories']));
        if (!$hasCategoryRows) {
            lpJson(['success' => false, 'error' => 'Account categories are temporarily unavailable. Please try again shortly.'], 503);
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
        $category = trim((string)($_GET['category'] ?? $_GET['main_category'] ?? ''));
        $search = substr(trim((string)($_GET['q'] ?? '')), 0, 120);
        $categorySlug = lpResolveCategorySlug($category);
        $query = '/products?page=' . $page;
        if ($categorySlug !== '') $query .= '&main_category=' . rawurlencode($categorySlug);
        if ($search !== '') $query .= '&q=' . rawurlencode($search);
        $r = lpRequest($query);
        if (!$r['ok']) lpJson(['success' => false, 'error' => 'Account listings are temporarily unavailable. Please try again shortly.'], 503);
        $pageData = lpData($r['body']);
        // Match the Node catalogue mapper: accept either products or records wrappers,
        // including a direct list, without mistaking pagination metadata for products.
        $allRows = lpRecords($pageData, ['records', 'products']);
        $hasProductRows = $pageData === [] || lpHasRecords($pageData, ['records', 'products']);
        if (!$hasProductRows) {
            lpJson(['success' => false, 'error' => 'Account listings are temporarily unavailable. Please try again shortly.'], 503);
        }
        $out = [];
        foreach ($allRows as $p) {
            if (!is_array($p)) continue;
            // Match the Node mapper's non-empty name/category fallbacks exactly.
            $productName = trim((string)($p['name'] ?? ''));
            if ($productName === '') $productName = trim((string)($p['title'] ?? ''));
            $categoryObject = is_array($p['category'] ?? null) ? $p['category'] : [];
            $productCategory = trim((string)($p['category_name'] ?? $categoryObject['name'] ?? (is_scalar($p['category'] ?? null) ? $p['category'] : '')));
            if ($productCategory === '') $productCategory = 'Accounts & Logs';
            $productCategoryId = trim((string)($p['category_id'] ?? $categoryObject['id'] ?? ''));
            $productCategorySlug = trim((string)($p['category_slug'] ?? $categoryObject['slug'] ?? ''));
            // Some legacy supplier responses put a server tier (e.g. "server1") in
            // the category field. Never display that internal routing label as a category.
            if (preg_match('/^server\\d+$/i', $productCategory)) $productCategory = 'Accounts & Logs';
            $label = strtolower(($productName !== '' ? $productName : 'Account') . ' ' . $productCategory . ' ' . $productCategorySlug);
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
                'category' => $productCategory,
                'category_id' => $productCategoryId,
                'category_slug' => $productCategorySlug,
                'description' => (string)($p['description'] ?? ''),
                'price' => $sellingPrice,
                'stock' => $stock,
                'in_stock' => $stock > 0,
                'features' => []
            ];
        }
        $meta = is_array($pageData['meta'] ?? null) ? $pageData['meta'] : [];
        $nestedMeta = is_array($meta['pagination'] ?? null) ? $meta['pagination'] : [];
        $paginationMeta = is_array($pageData['pagination'] ?? null) ? $pageData['pagination'] : $nestedMeta;
        $pagesValue = $pageData['pages'] ?? $pageData['total_pages'] ?? $pageData['totalPages']
            ?? $paginationMeta['pages'] ?? $paginationMeta['last_page'] ?? $paginationMeta['total_pages'] ?? $paginationMeta['totalPages']
            ?? $meta['pages'] ?? $meta['last_page'] ?? $meta['total_pages'] ?? $meta['totalPages'] ?? null;
        $totalValue = $pageData['total'] ?? $paginationMeta['total'] ?? $meta['total'] ?? null;
        $perPageValue = $pageData['per_page'] ?? $pageData['perPage'] ?? $paginationMeta['per_page'] ?? $paginationMeta['perPage'] ?? $meta['per_page'] ?? 20;
        $perPage = is_numeric($perPageValue) && (int)$perPageValue > 0 ? (int)$perPageValue : 20;
        $pages = is_numeric($pagesValue) && (int)$pagesValue > 0 ? (int)$pagesValue : null;
        $total = is_numeric($totalValue) && (int)$totalValue >= 0 ? (int)$totalValue : null;
        $hasNextValue = $pageData['has_next'] ?? $pageData['has_more']
            ?? $paginationMeta['has_next'] ?? $paginationMeta['has_more']
            ?? $meta['has_next'] ?? $meta['has_more'] ?? null;
        if (is_bool($hasNextValue)) {
            $hasNext = $hasNextValue;
        } elseif ($hasNextValue !== null && in_array(strtolower((string)$hasNextValue), ['true', 'false', '1', '0'], true)) {
            $hasNext = filter_var($hasNextValue, FILTER_VALIDATE_BOOLEAN);
        } elseif ($pages !== null) {
            $hasNext = $page < $pages;
        } elseif ($total !== null) {
            $hasNext = ($page * $perPage) < $total;
        } else {
            // Use the supplier's unfiltered raw page size, not the number of
            // records retained after storefront validation.
            $hasNext = count($allRows) >= $perPage;
        }
        lpJson(['success' => true, 'data' => $out, 'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total, 'has_next' => $hasNext]]);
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

    if ($action === 'admin_orders' && $method === 'GET') {
        if (!isAdmin()) lpJson(['success' => false, 'error' => 'Administrator access required.'], 403);
        $pdo = getDBConnection();
        $stmt = $pdo->query(
            "SELECT order_reference, status, supplier_cost, amount
             FROM accounts_logs_orders
             ORDER BY created_at DESC
             LIMIT 500"
        );
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cost = $row['supplier_cost'] !== null ? (float)$row['supplier_cost'] : null;
            $amount = (float)$row['amount'];
            $rows[] = [
                'order_reference' => (string)$row['order_reference'],
                'status' => (string)$row['status'],
                'supplier_cost' => $cost,
                'profit' => $cost !== null ? round($amount - $cost, 2) : null
            ];
        }
        lpJson(['success' => true, 'data' => $rows]);
    }

    if ($action === 'admin_transactions' && $method === 'GET') {
        if (!isAdmin()) lpJson(['success' => false, 'error' => 'Administrator access required.'], 403);
        $pdo = getDBConnection();
        $stmt = $pdo->query(
            "SELECT t.id, t.user_id, u.full_name, u.email, t.type, t.amount,
                    t.balance_before, t.balance_after, t.reference, t.description, t.created_at,
                    CASE
                      WHEN d.deposit_reference IS NOT NULL AND d.status = 'pending' THEN 'pending'
                      WHEN d.deposit_reference IS NOT NULL AND d.status = 'rejected' THEN 'rejected'
                      WHEN d.deposit_reference IS NOT NULL AND d.status = 'approved' THEN 'successful'
                      WHEN l.refund_transaction_reference = t.reference THEN 'successful'
                      WHEN l.order_reference IS NOT NULL AND l.status = 'completed' THEN 'successful'
                      WHEN l.order_reference IS NOT NULL AND l.status = 'refunded' THEN 'rejected'
                      WHEN l.order_reference IS NOT NULL AND l.status = 'failed' THEN 'failed'
                      WHEN l.order_reference IS NOT NULL THEN 'pending'
                      ELSE 'successful'
                    END AS transaction_status
             FROM transactions t
             INNER JOIN users u ON u.id = t.user_id
             LEFT JOIN accounts_logs_orders l
               ON l.debit_transaction_reference = t.reference OR l.refund_transaction_reference = t.reference
             LEFT JOIN deposits d ON d.deposit_reference = t.reference
             WHERE l.order_reference IS NOT NULL OR d.deposit_reference IS NOT NULL
             ORDER BY t.created_at DESC, t.id DESC
             LIMIT 1000"
        );
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int)$row['id'],
                'user_id' => (int)$row['user_id'],
                'user_name' => (string)$row['full_name'],
                'user_email' => (string)$row['email'],
                'type' => (string)$row['type'],
                'amount' => (float)$row['amount'],
                'currency' => 'NGN',
                'balance_before' => (float)$row['balance_before'],
                'balance_after' => (float)$row['balance_after'],
                'reference' => (string)$row['reference'],
                'description' => (string)$row['description'],
                'status' => (string)$row['transaction_status'],
                'created_at' => (string)$row['created_at']
            ];
        }
        lpJson(['success' => true, 'data' => $rows]);
    }

    if ($action === 'order' && $method === 'POST') {
        // Checkout is enabled; the endpoint still requires the live supplier key and imported wallet ledger.
        $user = getCurrentUser();
        if (!$user) lpJson(['success' => false, 'error' => 'Please sign in before purchasing.'], 401);
        if (($user['account_status'] ?? '') !== 'active') lpJson(['success' => false, 'error' => 'Your account is not active.'], 403);
        if (lpKey() === '') lpJson(['success' => false, 'error' => 'Account ordering is temporarily unavailable. Please contact support.'], 503);

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) lpJson(['success' => false, 'error' => 'A valid JSON order request is required.'], 400);
        $productId = trim((string)($input['product_id'] ?? ''));
        $quantity = filter_var($input['quantity'] ?? 1, FILTER_VALIDATE_INT);
        $page = filter_var($input['page'] ?? 1, FILTER_VALIDATE_INT);
        $mainCategory = trim((string)($input['main_category'] ?? ''));
        $catalogSearch = trim((string)($input['q'] ?? ''));
        $idempotencyKey = trim((string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? $input['request_id'] ?? ''));
        if ($productId === '' || strlen($productId) > 120 || $quantity !== 1 || $page === false || $page < 1
            || strlen($mainCategory) > 120 || strlen($catalogSearch) > 120
            || !preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $idempotencyKey)) {
            lpJson(['success' => false, 'error' => 'A valid product_id, quantity of 1, page, and request_id are required.'], 400);
        }

        // Resolve an existing idempotency key before depending on the live catalogue.
        // A retry must still find its saved order if the product disappears or LogsPoll is offline.
        $pdo = getDBConnection();
        $ledgerTable = $pdo->query("SHOW TABLES LIKE 'accounts_logs_orders'")->fetchColumn();
        if (!$ledgerTable) {
            lpJson(['success' => false, 'code' => 'ACCOUNTS_LOGS_MIGRATION_REQUIRED', 'error' => 'Accounts & Logs checkout is ready, but its wallet ledger migration must be imported before purchases can be accepted. No money has been deducted.'], 503);
        }
        $userId = (int)$user['id'];
        $preflightStmt = $pdo->prepare(
            "SELECT order_reference, status, provider_order_id
             FROM accounts_logs_orders WHERE user_id = ? AND idempotency_key = ? LIMIT 1"
        );
        $preflightStmt->execute([$userId, $idempotencyKey]);
        $preflight = $preflightStmt->fetch(PDO::FETCH_ASSOC);
        if ($preflight) {
            if (!empty($preflight['provider_order_id'])) {
                lpJson(['success' => true, 'duplicate' => true, 'data' => [
                    'order_reference' => $preflight['order_reference'],
                    'status' => $preflight['status']
                ]]);
            }
            lpJson([
                'success' => false,
                'duplicate' => true,
                'code' => 'ORDER_RECONCILIATION_REQUIRED',
                'order_reference' => $preflight['order_reference'],
                'status' => $preflight['status'],
                'error' => 'This request already has a saved reservation. Check its order status; do not submit it again.'
            ], 202);
        }

        // Re-read the same supplier catalogue server-side. Resolve UUID/slug/name aliases
        // so category tabs and checkout validate the exact same product listing.
        $checkoutCategories = [lpResolveCategorySlug($mainCategory)];
        $catalogueRows = [];
        $catalogueError = '';
        foreach ($checkoutCategories as $categoryValue) {
            // Keep the supplier page identical to the public catalogue page.
            // Stock is revalidated below before wallet reservation, so do not add an
            // availability filter here that would shift product positions between pages.
            $catalogueParams = ['page' => $page];
            if ($categoryValue !== '') $catalogueParams['main_category'] = $categoryValue;
            if ($catalogSearch !== '') $catalogueParams['q'] = $catalogSearch;
            $catalogue = lpRequest('/products?' . http_build_query($catalogueParams));
            if (!$catalogue['ok']) {
                $catalogueError = (string)($catalogue['error'] ?? 'LogsPoll catalogue unavailable.');
                continue;
            }
            $catalogueRows = lpRecords(lpData($catalogue['body']), ['records', 'products']);
            if ($catalogueRows) break;
        }
        if (!$catalogueRows && $catalogueError !== '') lpJson(['success' => false, 'error' => 'Account listings are temporarily unavailable. Please refresh and try again.'], 503);
        $supplierProduct = null;
        foreach ($catalogueRows as $candidate) {
            if (!is_array($candidate) || (string)($candidate['id'] ?? $candidate['slug'] ?? '') !== $productId) {
                continue;
            }
            // Checkout must enforce the same Accounts & Logs-only filter as the public catalogue.
            // A caller must not be able to submit an SMM/boosting product through this endpoint.
            $candidateName = trim((string)($candidate['name'] ?? $candidate['title'] ?? ''));
            $candidateCategory = trim((string)($candidate['category_name'] ?? $candidate['category'] ?? ''));
            $candidateLabel = strtolower($candidateName . ' ' . $candidateCategory);
            if (preg_match('/smm|boost|follower|likes|views|subscriber/i', $candidateLabel)) {
                break;
            }
            $supplierProduct = $candidate;
            break;
        }
        if (!$supplierProduct) lpJson(['success' => false, 'error' => 'This product is no longer available on the selected catalogue page. Refresh the catalogue and try again.'], 409);
        $stock = (int)($supplierProduct['available_quantity'] ?? $supplierProduct['stock'] ?? 0);
        $supplierPrice = lpPrice($supplierProduct);
        $sellingPrice = lpSellingPrice($supplierPrice);
        if ($stock < 1 || $supplierPrice <= 0 || $sellingPrice <= 0) {
            lpJson(['success' => false, 'error' => 'This product is out of stock or has an invalid price.'], 409);
        }
        $productName = trim((string)($supplierProduct['name'] ?? $supplierProduct['title'] ?? 'Account'));
        $reservation = lpReserveOrder($pdo, $userId, $idempotencyKey, $productId, $productName, $sellingPrice, $supplierPrice);
        if (isset($reservation['error'])) {
            $isInactive = $reservation['error'] === 'account_inactive';
            lpJson(['success' => false, 'error' => $isInactive ? 'Your account is not active.' : 'Insufficient wallet balance.'], (int)$reservation['http_status']);
        }
        if (!empty($reservation['duplicate'])) {
            if (!empty($reservation['provider_order_id'])) {
                lpJson(['success' => true, 'duplicate' => true, 'data' => [
                    'order_reference' => $reservation['order_reference'],
                    'status' => $reservation['status']
                ]]);
            }
            lpJson([
                'success' => false,
                'duplicate' => true,
                'code' => 'ORDER_RECONCILIATION_REQUIRED',
                'order_reference' => $reservation['order_reference'],
                'status' => $reservation['status'],
                'error' => 'This request already has a saved reservation. Check its order status; do not submit it again.'
            ], 202);
        }
        $ledgerId = (int)$reservation['ledger_id'];
        $orderReference = (string)$reservation['order_reference'];
        $payload = $reservation['payload'];

        // LogsPoll confirms supplier-side idempotency. A retry with the same key cannot double-submit.
        $provider = lpRequest('/orders', true, $payload, $idempotencyKey);
        if (!$provider['ok']) {
            if (empty($provider['definitive_rejection']) && (!empty($provider['ambiguous']) || in_array((int)$provider['status'], [0, 408, 409, 425, 429], true) || (int)$provider['status'] >= 500)) {
                $pdo->prepare("UPDATE accounts_logs_orders SET status = 'unknown', failure_reason = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([substr((string)$provider['error'], 0, 2000), $ledgerId]);
                lpJson(['success' => false, 'code' => 'ORDER_STATUS_UNKNOWN', 'order_reference' => $orderReference, 'error' => 'The supplier response is uncertain. Your wallet debit is safely recorded; do not submit another order. Check this order status.'], 202);
            }
            $pdo->prepare("UPDATE accounts_logs_orders SET status = 'failed', failure_reason = ?, updated_at = NOW() WHERE id = ?")
                ->execute([substr((string)$provider['error'], 0, 2000), $ledgerId]);
            $refunded = lpRefundReservation($pdo, $ledgerId, (string)$provider['error']);
            lpJson(['success' => false, 'code' => $refunded ? 'ORDER_FAILED_REFUNDED' : 'ORDER_FAILED_REFUND_PENDING', 'order_reference' => $orderReference, 'error' => 'Something went wrong. Please contact support ⚠️', 'refunded' => $refunded], $refunded ? 400 : 202);
        }

        $providerResult = lpPersistProviderResult($pdo, ['id' => $ledgerId, 'product_id' => $productId, 'order_reference' => $orderReference], $provider['body']);
        $orderRowStmt = $pdo->prepare('SELECT id, created_at FROM orders WHERE order_reference = ? LIMIT 1');
        $orderRowStmt->execute([$orderReference]);
        $orderRow = $orderRowStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        lpJson([
            'success' => true,
            'data' => [
                'id' => (int)($orderRow['id'] ?? 0),
                'order_reference' => $orderReference,
                'amount' => $sellingPrice,
                'created_at' => $orderRow['created_at'] ?? date('Y-m-d H:i:s'),
                'status' => $providerResult['status'],
                'payment_status' => $providerResult['payment_status'],
                'fulfillment_status' => $providerResult['fulfillment_status'],
                'order_items' => $providerResult['order_items'] ?? []
            ]
        ], 201);
    }

    if ($action === 'my_orders' && $method === 'GET') {
        $user = getCurrentUser();
        if (!$user) lpJson(['success' => false, 'error' => 'Please sign in to view your orders.'], 401);
        $pdo = getDBConnection();
        $stmt = $pdo->prepare(
            "SELECT l.order_reference, l.product_name, l.amount, l.currency, l.status AS ledger_status,
                    l.created_at, l.submitted_at, l.completed_at, l.refunded_at, l.provider_response,
                    o.id AS order_id, o.status AS order_status, o.payment_status, o.customer_details
             FROM accounts_logs_orders l
             LEFT JOIN orders o ON o.order_reference = l.order_reference
             WHERE l.user_id = ?
             ORDER BY l.created_at DESC
             LIMIT 200"
        );
        $stmt->execute([(int)$user['id']]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $details = json_decode((string)($row['customer_details'] ?? ''), true);
            if (!is_array($details)) $details = [];
            // Recover customer-facing credentials from the saved supplier response if an older
            // order row predates the normalized customer_details credential fields.
            $savedProviderResponse = json_decode((string)($row['provider_response'] ?? ''), true);
            if (is_array($savedProviderResponse)) {
                $savedProviderData = lpOrderData($savedProviderResponse);
                $savedOrderItems = is_array($savedProviderData['order_items'] ?? null) ? $savedProviderData['order_items'] : [];
                if (empty($details['order_items']) && $savedOrderItems) $details['order_items'] = $savedOrderItems;
                if (empty($details['credentials']) && $savedOrderItems) {
                    $savedCredentials = lpCredentialsFromItems($savedOrderItems);
                    if ($savedCredentials) $details['credentials'] = $savedCredentials;
                }
            }
            // Return only customer-facing delivery information; never expose raw provider payloads.
            $rows[] = [
                'id' => (int)($row['order_id'] ?? 0),
                'order_reference' => (string)$row['order_reference'],
                'product_name' => (string)$row['product_name'],
                'category' => 'accounts_logs',
                'amount' => (float)$row['amount'],
                'currency' => (string)$row['currency'],
                'status' => (string)$row['ledger_status'],
                'payment_status' => (string)($row['payment_status'] ?? ($row['ledger_status'] === 'refunded' ? 'refunded' : 'paid')),
                'customer_details' => [
                    'fulfillment_status' => (string)($details['fulfillment_status'] ?? $row['ledger_status']),
                    'payment_status' => (string)($details['payment_status'] ?? ($row['payment_status'] ?? 'paid')),
                    'credentials' => is_array($details['credentials'] ?? null) ? $details['credentials'] : [],
                    'order_items' => is_array($details['order_items'] ?? null) ? $details['order_items'] : []
                ],
                'created_at' => (string)$row['created_at'],
                'updated_at' => (string)($row['completed_at'] ?? $row['submitted_at'] ?? $row['created_at'])
            ];
        }
        lpJson(['success' => true, 'data' => $rows]);
    }

    if ($action === 'status' && $method === 'GET') {
        $user = getCurrentUser();
        if (!$user) lpJson(['success' => false, 'error' => 'Please sign in to view order status.'], 401);
        $orderReference = trim((string)($_GET['order_reference'] ?? ''));
        if ($orderReference === '' || strlen($orderReference) > 60) lpJson(['success' => false, 'error' => 'A valid order_reference is required.'], 400);
        $pdo = getDBConnection();
        $isAdminUser = ($user['role'] ?? '') === 'admin';
        $ledger = lpFindOrderForViewer($pdo, $orderReference, (int)$user['id'], $isAdminUser);
        if (!$ledger) lpJson(['success' => false, 'error' => 'Order not found.'], 404);

        if (empty($ledger['provider_order_id'])
            && in_array($ledger['status'], ['failed', 'refund_pending'], true)
            && !empty($ledger['failure_reason'])) {
            // Retry only the wallet refund after a definitive supplier rejection.
            // Never replay the supplier order from a failed/refund-pending state.
            $refundSucceeded = lpRefundReservation($pdo, (int)$ledger['id'], (string)$ledger['failure_reason']);
            $ledger['status'] = $refundSucceeded ? 'refunded' : 'refund_pending';
            if (!$refundSucceeded) {
                $pdo->prepare("UPDATE accounts_logs_orders SET status = 'refund_pending', updated_at = NOW() WHERE id = ? AND refund_transaction_reference IS NULL")
                    ->execute([(int)$ledger['id']]);
            }
        }

        if (empty($ledger['provider_order_id'])
            && in_array($ledger['status'], ['reserved', 'submitted', 'unknown'], true)
            && lpKey() !== ''
            && !empty($ledger['request_payload'])) {
            // Reconcile a timeout by replaying the exact saved payload with the same
            // supplier idempotency key. This must never create a second supplier order.
            $reconciliation = lpReconciliationRequest($ledger);
            if ($reconciliation !== null) {
                $savedPayload = $reconciliation['payload'];
                $savedKey = $reconciliation['idempotency_key'];
                $retry = lpRequest('/orders', true, $savedPayload, $savedKey);
                if ($retry['ok']) {
                    $refreshed = lpPersistProviderResult($pdo, $ledger, $retry['body']);
                    $ledger['status'] = $refreshed['status'];
                    $ledger['provider_order_id'] = $refreshed['provider_order_id'];
                    $ledger['provider_response'] = json_encode($retry['body'], JSON_UNESCAPED_SLASHES);
                } elseif (!empty($retry['ambiguous']) || in_array((int)$retry['status'], [0, 408, 409, 425, 429], true) || (int)$retry['status'] >= 500) {
                    $pdo->prepare("UPDATE accounts_logs_orders SET status = 'unknown', failure_reason = ?, updated_at = NOW() WHERE id = ?")
                        ->execute([substr((string)$retry['error'], 0, 2000), (int)$ledger['id']]);
                    $ledger['status'] = 'unknown';
                } else {
                    $pdo->prepare("UPDATE accounts_logs_orders SET status = 'failed', failure_reason = ?, updated_at = NOW() WHERE id = ?")
                        ->execute([substr((string)$retry['error'], 0, 2000), (int)$ledger['id']]);
                    $refundSucceeded = lpRefundReservation($pdo, (int)$ledger['id'], (string)$retry['error']);
                    $ledger['status'] = $refundSucceeded ? 'refunded' : 'refund_pending';
                    if (!$refundSucceeded) {
                        $pdo->prepare("UPDATE accounts_logs_orders SET status = 'refund_pending', updated_at = NOW() WHERE id = ? AND refund_transaction_reference IS NULL")
                            ->execute([(int)$ledger['id']]);
                    }
                }
            }
        }

        if (!empty($ledger['provider_order_id']) && !in_array($ledger['status'], ['refunded', 'failed'], true) && lpKey() !== '') {
            $provider = lpRequest('/orders/' . rawurlencode((string)$ledger['provider_order_id']), true);
            if ($provider['ok']) {
                $refreshed = lpPersistProviderResult($pdo, $ledger, $provider['body']);
                $ledger['status'] = $refreshed['status'];
                $ledger['provider_response'] = $refreshed['provider_response'] ?? json_encode($provider['body'], JSON_UNESCAPED_SLASHES);
                $ledger['provider_order_id'] = $refreshed['provider_order_id'] ?: $ledger['provider_order_id'];
                $ledger['completed_at'] = $refreshed['status'] === 'completed' ? ($ledger['completed_at'] ?: date('Y-m-d H:i:s')) : $ledger['completed_at'];
            }
        }
        $ledger['amount'] = (float)$ledger['amount'];
        $response = [
            'order_reference' => $ledger['order_reference'],
            'product_name' => $ledger['product_name'],
            'amount' => $ledger['amount'],
            'currency' => $ledger['currency'],
            'status' => $ledger['status'],
            'created_at' => $ledger['created_at'],
            'submitted_at' => $ledger['submitted_at'],
            'completed_at' => $ledger['completed_at'],
            'refunded_at' => $ledger['refunded_at']
        ];
        if ($ledger['status'] === 'completed' && !empty($ledger['provider_response'])) {
            $stored = json_decode((string)$ledger['provider_response'], true);
            if (is_array($stored)) {
                $providerData = lpOrderData($stored);
                $response['order_items'] = $providerData['order_items'] ?? [];
                $response['credentials'] = lpCredentialsFromItems($response['order_items']);
            }
        }
        lpJson(['success' => true, 'data' => $response]);
    }

    lpJson(['success' => false, 'error' => 'This Accounts & Logs request is not available.'], 404);
} catch (Throwable $e) {
    error_log('LogsPoll API error: ' . $e->getMessage());
    lpJson(['success' => false, 'error' => 'LogsPoll request could not be completed. Please try again later.'], 500);
}
