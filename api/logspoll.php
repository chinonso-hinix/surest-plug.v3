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
    if ($status < 200 || $status >= 300 || (($body['success'] ?? true) === false) || (($body['ok'] ?? true) === false)) {
        // A non-2xx POST response does not, by itself, prove that no supplier order was created.
        // Keep the reservation pending reconciliation unless LogsPoll provides a documented definitive rejection contract.
        return ['ok' => false, 'status' => $status, 'ambiguous' => $payload !== null || $status >= 500, 'error' => (string)($body['message'] ?? $body['error'] ?? 'LogsPoll request failed.'), 'body' => $body];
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

function lpReference(string $prefix): string {
    return $prefix . '-' . strtoupper(bin2hex(random_bytes(8)));
}
function lpOrderData(array $body): array {
    $data = $body;
    for ($i = 0; $i < 4; $i++) {
        if (isset($data['order']) && is_array($data['order'])) { $data = $data['order']; continue; }
        if (isset($data['data']) && is_array($data['data'])) { $data = $data['data']; continue; }
        break;
    }
    return $data;
}
function lpLedgerStatus(string $fulfillment): string {
    $status = strtolower(trim($fulfillment));
    if (in_array($status, ['delivered', 'completed', 'complete', 'fulfilled'], true)) return 'completed';
    if (in_array($status, ['pending', 'processing', 'queued', 'in_progress'], true)) return 'processing';
    return 'unknown';
}

function lpCredentialsFromItems($orderItems): array {
    if (!is_array($orderItems)) return [];
    $instructions = [];
    foreach ($orderItems as $item) {
        if (!is_array($item)) continue;
        $entitlements = $item['product_entitlements'] ?? null;
        if (is_array($entitlements) && isset($entitlements['instructions']) && is_scalar($entitlements['instructions'])) {
            $instruction = trim((string)$entitlements['instructions']);
            if ($instruction !== '') $instructions[] = $instruction;
        }
    }
    return $instructions ? ['additional_info' => implode("\n\n", $instructions)] : [];
}
function lpRefundReservation(PDO $pdo, int $ledgerId, string $reason): bool {
    // Lock wallet first, then ledger, matching the reservation transaction's lock order.
    $ownerStmt = $pdo->prepare("SELECT user_id FROM accounts_logs_orders WHERE id = ? LIMIT 1");
    $ownerStmt->execute([$ledgerId]);
    $ownerId = (int)$ownerStmt->fetchColumn();
    if ($ownerId <= 0) return false;

    $pdo->beginTransaction();
    try {
        $userStmt = $pdo->prepare("SELECT id, balance FROM users WHERE id = ? FOR UPDATE");
        $userStmt->execute([$ownerId]);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) throw new RuntimeException('Wallet owner not found during refund.');

        $ledgerStmt = $pdo->prepare("SELECT * FROM accounts_logs_orders WHERE id = ? AND user_id = ? FOR UPDATE");
        $ledgerStmt->execute([$ledgerId, $ownerId]);
        $ledger = $ledgerStmt->fetch(PDO::FETCH_ASSOC);
        if (!$ledger) { $pdo->rollBack(); return false; }
        if ($ledger['status'] === 'refunded' || !empty($ledger['refund_transaction_reference'])) {
            $pdo->commit();
            return true;
        }
        if (!in_array($ledger['status'], ['reserved', 'submitted', 'failed', 'refund_pending'], true) || !empty($ledger['provider_order_id'])) {
            $pdo->rollBack();
            return false;
        }

        $amount = (float)$ledger['amount'];
        $before = (float)$user['balance'];
        $after = $before + $amount;
        $refundRef = lpReference('TX-AL-REF');
        $pdo->prepare("UPDATE users SET balance = ?, updated_at = NOW() WHERE id = ?")->execute([$after, $ownerId]);
        $pdo->prepare(
            "INSERT INTO transactions (user_id, type, amount, balance_before, balance_after, reference, description)
             VALUES (?, 'refund', ?, ?, ?, ?, ?)"
        )->execute([$ownerId, $amount, $before, $after, $refundRef, 'Accounts & Logs refund: ' . $ledger['order_reference']]);
        $ledgerUpdate = $pdo->prepare(
            "UPDATE accounts_logs_orders SET status = 'refunded', refund_transaction_reference = ?,
             refunded_at = NOW(), failure_reason = ?, updated_at = NOW() WHERE id = ? AND refund_transaction_reference IS NULL"
        );
        $ledgerUpdate->execute([$refundRef, substr($reason, 0, 2000), $ledgerId]);
        if ($ledgerUpdate->rowCount() !== 1) throw new RuntimeException('Refund ledger was concurrently modified.');
        $pdo->prepare(
            "UPDATE orders SET status = 'refunded', payment_status = 'refunded', updated_at = NOW()
             WHERE order_reference = ?"
        )->execute([$ledger['order_reference']]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('LogsPoll refund error: ' . $e->getMessage());
        return false;
    }
}

function lpPersistProviderResult(PDO $pdo, array $ledger, array $providerBody): array {
    $data = lpOrderData($providerBody);
    // Only use documented order identifiers for GET /orders/:id; a payment/reference token
    // is not assumed to be a valid provider order ID.
    $providerId = trim((string)($data['order_id'] ?? $data['id'] ?? ''));
    $fulfillment = strtolower(trim((string)($data['fulfillment_status'] ?? '')));
    $payment = strtolower(trim((string)($data['payment_status'] ?? '')));
    $mapped = lpLedgerStatus($fulfillment);
    if ($payment === 'failed' || $payment === 'unpaid' || $payment === 'rejected') $mapped = 'unknown';
    if ($providerId === '') $mapped = 'unknown';

    $orderItems = is_array($data['order_items'] ?? null) ? $data['order_items'] : [];
    $details = [
        'supplier' => 'logspoll',
        'product_id' => $ledger['product_id'],
        'logspoll_order_id' => $providerId,
        'fulfillment_status' => $fulfillment,
        'payment_status' => $payment
    ];
    // LogsPoll documents delivered credentials as product_entitlements.instructions.
    // Do not expose order_items or entitlement instructions until fulfillment is completed.
    if ($mapped === 'completed') {
        $details['order_items'] = $orderItems;
        $credentials = lpCredentialsFromItems($orderItems);
        if ($credentials) $details['credentials'] = $credentials;
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            "UPDATE accounts_logs_orders SET provider_order_id = COALESCE(NULLIF(?, ''), provider_order_id),
             status = ?, provider_response = ?, submitted_at = COALESCE(submitted_at, NOW()),
             completed_at = CASE WHEN ? = 'completed' THEN COALESCE(completed_at, NOW()) ELSE completed_at END,
             updated_at = NOW() WHERE id = ?"
        )->execute([$providerId, $mapped, json_encode($providerBody, JSON_UNESCAPED_SLASHES), $mapped, (int)$ledger['id']]);
        $orderStatus = $mapped === 'completed' ? 'completed' : 'processing';
        $customerDetails = json_encode($details, JSON_UNESCAPED_SLASHES);
        $pdo->prepare(
            "UPDATE orders SET status = ?, payment_status = CASE WHEN ? = 'completed' THEN 'paid' ELSE payment_status END,
             customer_details = ?, updated_at = NOW() WHERE order_reference = ?"
        )->execute([$orderStatus, $mapped, $customerDetails, $ledger['order_reference']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $result = ['status' => $mapped, 'provider_order_id' => $providerId, 'payment_status' => $payment, 'fulfillment_status' => $fulfillment];
    if ($mapped === 'completed') $result['order_items'] = $orderItems;
    return $result;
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

    if ($action === 'order' && $method === 'POST') {
        // Keep checkout disabled by default until automated and production-host tests pass.
        $checkoutConfig = lpConfig();
        $checkoutEnabledValue = $checkoutConfig['LOGSPOLL_ACCOUNTS_CHECKOUT_ENABLED'] ?? (getenv('LOGSPOLL_ACCOUNTS_CHECKOUT_ENABLED') ?: false);
        if (!filter_var($checkoutEnabledValue, FILTER_VALIDATE_BOOLEAN)) {
            lpJson([
                'success' => false,
                'code' => 'ACCOUNTS_CHECKOUT_DISABLED',
                'error' => 'Accounts & Logs checkout is temporarily disabled while the new wallet workflow is being verified. No money has been deducted.'
            ], 503);
        }
        $user = getCurrentUser();
        if (!$user) lpJson(['success' => false, 'error' => 'Please sign in before purchasing.'], 401);
        if (($user['account_status'] ?? '') !== 'active') lpJson(['success' => false, 'error' => 'Your account is not active.'], 403);
        if (lpKey() === '') lpJson(['success' => false, 'error' => 'LogsPoll API key is not configured on the server.'], 503);

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) lpJson(['success' => false, 'error' => 'A valid JSON order request is required.'], 400);
        $productId = trim((string)($input['product_id'] ?? ''));
        $quantity = filter_var($input['quantity'] ?? 1, FILTER_VALIDATE_INT);
        $page = filter_var($input['page'] ?? 1, FILTER_VALIDATE_INT);
        $idempotencyKey = trim((string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? $input['request_id'] ?? ''));
        if ($productId === '' || strlen($productId) > 120 || $quantity !== 1 || $page === false || $page < 1
            || !preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $idempotencyKey)) {
            lpJson(['success' => false, 'error' => 'A valid product_id, quantity of 1, page, and request_id are required.'], 400);
        }

        // Resolve an existing idempotency key before depending on the live catalogue.
        // A retry must still find its saved order if the product disappears or LogsPoll is offline.
        $pdo = getDBConnection();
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
                    'status' => $preflight['status'],
                    'provider_order_id' => $preflight['provider_order_id']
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

        // Re-read the supplier catalogue server-side. Never trust a client-supplied price.
        $catalogue = lpRequest('/products?availability=in-stock&page=' . $page);
        if (!$catalogue['ok']) lpJson(['success' => false, 'error' => $catalogue['error']], 503);
        $catalogueData = lpData($catalogue['body']);
        $catalogueRows = lpRecords($catalogueData, ['records', 'products']);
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
        // Lock the wallet and check idempotency in the same transaction.
        $pdo->beginTransaction();
        try {
            $walletStmt = $pdo->prepare("SELECT id, balance, account_status FROM users WHERE id = ? FOR UPDATE");
            $walletStmt->execute([$userId]);
            $wallet = $walletStmt->fetch(PDO::FETCH_ASSOC);
            if (!$wallet || $wallet['account_status'] !== 'active') {
                $pdo->rollBack();
                lpJson(['success' => false, 'error' => 'Your account is not active.'], 403);
            }
            $existingStmt = $pdo->prepare("SELECT * FROM accounts_logs_orders WHERE user_id = ? AND idempotency_key = ? LIMIT 1 FOR UPDATE");
            $existingStmt->execute([$userId, $idempotencyKey]);
            $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                if (!empty($existing['provider_order_id'])) {
                    $pdo->commit();
                    lpJson(['success' => true, 'duplicate' => true, 'data' => ['order_reference' => $existing['order_reference'], 'status' => $existing['status'], 'provider_order_id' => $existing['provider_order_id']]]);
                }
                $pdo->commit();
                lpJson([
                    'success' => false,
                    'duplicate' => true,
                    'code' => 'ORDER_RECONCILIATION_REQUIRED',
                    'order_reference' => $existing['order_reference'],
                    'status' => $existing['status'],
                    'error' => 'This request already has a saved reservation. Check its order status; do not submit it again.'
                ], 202);
            } else {
                $before = (float)$wallet['balance'];
                if ($before < $sellingPrice) {
                    $pdo->rollBack();
                    lpJson(['success' => false, 'error' => 'Insufficient wallet balance.'], 400);
                }
                $after = $before - $sellingPrice;
                $orderReference = lpReference('SP-AL');
                $debitReference = lpReference('TX-AL');
                $payload = ['product_id' => $productId, 'quantity' => 1, 'request_id' => $idempotencyKey];
                $pdo->prepare(
                    "INSERT INTO accounts_logs_orders
                     (user_id, idempotency_key, order_reference, product_id, product_name, amount, supplier_cost,
                      status, balance_before, balance_after, debit_transaction_reference, request_payload)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'reserved', ?, ?, ?, ?)"
                )->execute([$userId, $idempotencyKey, $orderReference, $productId, $productName, $sellingPrice, $supplierPrice, $before, $after, $debitReference, json_encode($payload)]);
                $ledgerId = (int)$pdo->lastInsertId();
                $pdo->prepare("UPDATE users SET balance = ?, updated_at = NOW() WHERE id = ?")->execute([$after, $userId]);
                $pdo->prepare(
                    "INSERT INTO transactions (user_id, type, amount, balance_before, balance_after, reference, description)
                     VALUES (?, 'purchase', ?, ?, ?, ?, ?)"
                )->execute([$userId, $sellingPrice, $before, $after, $debitReference, 'Accounts & Logs purchase: ' . $productName . ' (' . $orderReference . ')']);
                $pdo->prepare(
                    "INSERT INTO orders (order_reference, user_id, product_id, product_name, category, amount, status, payment_status, customer_details)
                     VALUES (?, ?, NULL, ?, 'accounts_logs', ?, 'processing', 'pending', ?)"
                )->execute([$orderReference, $userId, $productName, $sellingPrice, json_encode(['supplier' => 'logspoll', 'product_id' => $productId, 'delivery_status' => 'pending'])]);
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        // LogsPoll confirms supplier-side idempotency. A retry with the same key cannot double-submit.
        $provider = lpRequest('/orders', true, $payload, $idempotencyKey);
        if (!$provider['ok']) {
            if (!empty($provider['ambiguous']) || in_array((int)$provider['status'], [0, 408, 409, 425, 429], true) || (int)$provider['status'] >= 500) {
                $pdo->prepare("UPDATE accounts_logs_orders SET status = 'unknown', failure_reason = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([substr((string)$provider['error'], 0, 2000), $ledgerId]);
                lpJson(['success' => false, 'code' => 'ORDER_STATUS_UNKNOWN', 'order_reference' => $orderReference, 'error' => 'The supplier response is uncertain. Your wallet debit is safely recorded; do not submit another order. Check this order status.'], 202);
            }
            $pdo->prepare("UPDATE accounts_logs_orders SET status = 'failed', failure_reason = ?, updated_at = NOW() WHERE id = ?")
                ->execute([substr((string)$provider['error'], 0, 2000), $ledgerId]);
            $refunded = lpRefundReservation($pdo, $ledgerId, (string)$provider['error']);
            lpJson(['success' => false, 'code' => $refunded ? 'ORDER_FAILED_REFUNDED' : 'ORDER_FAILED_REFUND_PENDING', 'order_reference' => $orderReference, 'error' => $refunded ? 'LogsPoll rejected the order. Your wallet has been refunded.' : 'The order failed and the refund needs reconciliation.'], $refunded ? 400 : 202);
        }

        $providerData = lpOrderData($provider['body']);
        $providerResult = lpPersistProviderResult($pdo, ['id' => $ledgerId, 'product_id' => $productId, 'order_reference' => $orderReference], $provider['body']);
        lpJson([
            'success' => true,
            'data' => [
                'order_reference' => $orderReference,
                'provider_order_id' => $providerResult['provider_order_id'],
                'status' => $providerResult['status'],
                'payment_status' => $providerResult['payment_status'],
                'fulfillment_status' => $providerResult['fulfillment_status'],
                'order_items' => $providerResult['order_items']
            ]
        ], 201);
    }

    if ($action === 'status' && $method === 'GET') {
        $user = getCurrentUser();
        if (!$user) lpJson(['success' => false, 'error' => 'Please sign in to view order status.'], 401);
        $orderReference = trim((string)($_GET['order_reference'] ?? ''));
        if ($orderReference === '' || strlen($orderReference) > 60) lpJson(['success' => false, 'error' => 'A valid order_reference is required.'], 400);
        $pdo = getDBConnection();
        $isAdminUser = ($user['role'] ?? '') === 'admin';
        $sql = "SELECT * FROM accounts_logs_orders WHERE order_reference = ?" . ($isAdminUser ? "" : " AND user_id = ?") . " LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $params = [$orderReference];
        if (!$isAdminUser) $params[] = (int)$user['id'];
        $stmt->execute($params);
        $ledger = $stmt->fetch(PDO::FETCH_ASSOC);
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
            $savedPayload = json_decode((string)$ledger['request_payload'], true);
            $savedKey = is_array($savedPayload) ? trim((string)($savedPayload['request_id'] ?? '')) : '';
            if (is_array($savedPayload) && preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $savedKey)) {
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

        if (!empty($ledger['provider_order_id']) && !in_array($ledger['status'], ['completed', 'refunded', 'failed'], true) && lpKey() !== '') {
            $provider = lpRequest('/orders/' . rawurlencode((string)$ledger['provider_order_id']), true);
            if ($provider['ok']) {
                $refreshed = lpPersistProviderResult($pdo, $ledger, $provider['body']);
                $ledger['status'] = $refreshed['status'];
                $ledger['provider_response'] = json_encode($provider['body'], JSON_UNESCAPED_SLASHES);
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
            'provider_order_id' => $ledger['provider_order_id'],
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

    lpJson(['success' => false, 'error' => 'Unknown LogsPoll action.'], 404);
} catch (Throwable $e) {
    error_log('LogsPoll API error: ' . $e->getMessage());
    lpJson(['success' => false, 'error' => 'LogsPoll request could not be completed. Please try again later.'], 500);
}
