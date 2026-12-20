<?php
/**
 * LogsPoll integration for Surest Plug Accounts & Logs.
 * Customer wallet operations are performed only against the MySQL users/orders/transactions tables.
 * Supplier credentials and API key remain server-side.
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
    if (isset($p['price']) && is_numeric($p['price'])) return (float)$p['price'];
    if (isset($p['price_minor']) && is_numeric($p['price_minor'])) return ((float)$p['price_minor']) / 100;
    return 0.0;
}
function lpDeliveredDetails(array $body): ?array {
    $data = lpData($body);
    $items = $data['order_items'] ?? ($body['order_items'] ?? []);
    $entitlements = [];
    if (is_array($items)) foreach ($items as $item) {
        if (is_array($item['product_entitlements'] ?? null)) $entitlements[] = $item['product_entitlements'];
    }
    if (is_array($data['product_entitlements'] ?? null)) $entitlements[] = $data['product_entitlements'];
    if (is_array($data['credentials'] ?? null)) $entitlements[] = $data['credentials'];
    if (!$entitlements) return null;

    $credentials = ['supplier' => 'logspoll', 'entitlements' => $entitlements];
    $allowed = ['username', 'password', 'email', 'email_password', 'two_factor_key', 'two_factor_code', 'recovery_email'];
    $instructions = [];
    foreach ($entitlements as $entitlement) {
        foreach ($entitlement as $key => $value) {
            if (!is_scalar($value) || trim((string)$value) === '') continue;
            $normalized = strtolower((string)$key);
            if (in_array($normalized, $allowed, true)) $credentials[$normalized] = (string)$value;
            if (in_array($normalized, ['instructions', 'details', 'note'], true)) $instructions[] = (string)$value;
        }
    }
    if ($instructions) {
        $credentials['additional_info'] = implode("\n", $instructions);
    } else {
        $credentials['additional_info'] = json_encode($entitlements, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    $credentials['raw_details'] = json_encode($entitlements, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $credentials;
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
        $rows = $r['body']['records'] ?? $r['body']['categories'] ?? $r['body']['data']['records'] ?? $r['body']['data']['categories'] ?? [];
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
        $query = '/products?availability=in-stock&limit=200';
        if (!empty($_GET['category'])) $query .= '&category=' . rawurlencode((string)$_GET['category']);
        if (!empty($_GET['q'])) $query .= '&q=' . rawurlencode((string)$_GET['q']);
        $r = lpRequest($query);
        if (!$r['ok']) lpJson(['success' => false, 'error' => $r['error']], 503);
        $rows = $r['body']['products'] ?? $r['body']['data']['products'] ?? [];
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $p) {
            $label = strtolower((string)($p['name'] ?? '') . ' ' . (string)($p['category_name'] ?? ''));
            if (preg_match('/smm|boost|follower|likes|views|subscriber/', $label)) continue;
            $stock = (int)($p['available_quantity'] ?? 0);
            $price = lpPrice($p);
            if ($price <= 0) continue;
            $out[] = [
                'id' => (string)($p['id'] ?? $p['slug'] ?? ''),
                'title' => (string)($p['name'] ?? 'Account'),
                'category' => (string)($p['category_name'] ?? 'Accounts & Logs'),
                'description' => (string)($p['description'] ?? ''),
                'supplier_price' => 0,
                'price' => $price,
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
        $b = lpData($balance['body']);
        lpJson(['success' => true, 'data' => ['connected' => true, 'provider' => 'LogsPoll', 'balance' => $b['balance'] ?? $b['wallet']['balance'] ?? 0, 'currency' => $b['currency'] ?? $b['wallet']['currency'] ?? 'NGN', 'categories_count' => count($cats['body']['records'] ?? []), 'products_count' => (int)($prods['body']['total'] ?? count($prods['body']['products'] ?? []))]]);
    }

    if ($action === 'status' && $method === 'GET') {
        $user = getCurrentUser();
        if (!$user) lpJson(['success' => false, 'error' => 'A secure wallet session is required. Sign in with your Surest Plug email and password. Google sign-in wallets must be linked before purchasing.'], 401);
        $requestedUserId = (int)($_GET['userId'] ?? 0);
        if ($requestedUserId > 0 && $requestedUserId !== (int)$user['id']) lpJson(['success' => false, 'error' => 'The signed-in account does not match this order. Please refresh and sign in again.'], 403);
        $reference = trim((string)($_GET['orderReference'] ?? $_GET['reference'] ?? ''));
        if ($reference === '') lpJson(['success' => false, 'error' => 'Order reference is required.'], 400);
        $pdo = getDBConnection();
        $stmt = $pdo->prepare("SELECT id, order_reference, product_name, amount, status, payment_status, customer_details, created_at FROM orders WHERE order_reference = ? AND user_id = ? AND category = 'account_logs' LIMIT 1");
        $stmt->execute([$reference, (int)$user['id']]);
        $order = $stmt->fetch();
        if (!$order) lpJson(['success' => false, 'error' => 'Order not found.'], 404);
        $details = json_decode((string)$order['customer_details'], true) ?: [];
        if ($order['status'] === 'processing') {
            $retryingCreate = empty($details['supplier_order_id']);
            // If the original create request timed out before its response was saved,
            // safely repeat it with the same supplier idempotency key.
            if (!empty($details['supplier_order_id'])) {
                $check = lpRequest('/orders/' . rawurlencode((string)$details['supplier_order_id']), true);
            } elseif (!empty($details['idempotency_key']) && !empty($details['supplier_product_id'])) {
                $retryPayload = ['product_id' => $details['supplier_product_id'], 'quantity' => (int)($details['quantity'] ?? 1), 'request_id' => $details['idempotency_key']];
                $check = lpRequest('/orders', true, $retryPayload, (string)$details['idempotency_key']);
            } else {
                $check = ['ok' => false];
            }
            if (!$check['ok'] && $retryingCreate && empty($check['ambiguous']) && ($check['status'] ?? 0) >= 400 && ($check['status'] ?? 0) < 500) {
                $pdo->beginTransaction();
                $lock = $pdo->prepare("SELECT id, status FROM orders WHERE id = ? FOR UPDATE");
                $lock->execute([$order['id']]);
                $fresh = $lock->fetch();
                if ($fresh && $fresh['status'] === 'processing') {
                    $lockBalance = $pdo->prepare("SELECT balance FROM users WHERE id = ? FOR UPDATE");
                    $lockBalance->execute([(int)$user['id']]);
                    $before = (float)$lockBalance->fetchColumn();
                    $amount = (float)$order['amount'];
                    $after = round($before + $amount, 2);
                    $pdo->prepare("UPDATE users SET balance = ? WHERE id = ?")->execute([$after, (int)$user['id']]);
                    $pdo->prepare("UPDATE orders SET status = 'refunded', payment_status = 'refunded' WHERE id = ?")->execute([$order['id']]);
                    $pdo->prepare("INSERT INTO transactions (user_id, type, amount, balance_before, balance_after, reference, description) VALUES (?, 'refund', ?, ?, ?, ?, ?)")->execute([(int)$user['id'], $amount, $before, $after, $reference . '-RF', 'LogsPoll rejected the retry; wallet refunded.']);
                    $order['status'] = 'refunded';
                    $order['payment_status'] = 'refunded';
                }
                $pdo->commit();
            }
            if ($check['ok']) {
                $body = $check['body'];
                $data = lpData($body);
                $fulfillment = strtolower((string)($data['fulfillment_status'] ?? $data['status'] ?? 'processing'));
                $credentials = lpDeliveredDetails($body);
                $resolvedSupplierId = $data['order_id'] ?? $data['id'] ?? $data['reference'] ?? ($details['supplier_order_id'] ?? null);
                $pdo->beginTransaction();
                $lock = $pdo->prepare("SELECT id, status, customer_details FROM orders WHERE id = ? FOR UPDATE");
                $lock->execute([$order['id']]);
                $fresh = $lock->fetch();
                if ($fresh && $fresh['status'] === 'processing') {
                    $freshDetails = json_decode((string)$fresh['customer_details'], true) ?: [];
                    if ($resolvedSupplierId) $freshDetails['supplier_order_id'] = (string)$resolvedSupplierId;
                    if ($credentials && $fulfillment === 'delivered') {
                        $freshDetails['credentials'] = $credentials;
                        $freshDetails['provider_status'] = 'delivered';
                        $pdo->prepare("UPDATE orders SET status = 'completed', customer_details = ? WHERE id = ?")->execute([json_encode($freshDetails, JSON_UNESCAPED_SLASHES), $order['id']]);
                        $details = $freshDetails;
                        $order['status'] = 'completed';
                    } elseif (in_array($fulfillment, ['failed', 'cancelled', 'canceled', 'refunded'], true)) {
                        $lockBalance = $pdo->prepare("SELECT balance FROM users WHERE id = ? FOR UPDATE");
                        $lockBalance->execute([(int)$user['id']]);
                        $before = (float)$lockBalance->fetchColumn();
                        $amount = (float)$order['amount'];
                        $after = round($before + $amount, 2);
                        $pdo->prepare("UPDATE users SET balance = ? WHERE id = ?")->execute([$after, (int)$user['id']]);
                        $pdo->prepare("UPDATE orders SET status = 'refunded', payment_status = 'refunded' WHERE id = ?")->execute([$order['id']]);
                        $pdo->prepare("INSERT INTO transactions (user_id, type, amount, balance_before, balance_after, reference, description) VALUES (?, 'refund', ?, ?, ?, ?, ?)")->execute([(int)$user['id'], $amount, $before, $after, $reference . '-RF', 'LogsPoll order failed; automatic wallet refund.']);
                        $order['status'] = 'refunded';
                        $order['payment_status'] = 'refunded';
                    } else {
                        $freshDetails['provider_status'] = $fulfillment;
                        $pdo->prepare("UPDATE orders SET customer_details = ? WHERE id = ?")->execute([json_encode($freshDetails, JSON_UNESCAPED_SLASHES), $order['id']]);
                        $details = $freshDetails;
                    }
                }
                $pdo->commit();
            }
        }
        $balanceStmt = $pdo->prepare("SELECT balance FROM users WHERE id = ? LIMIT 1");
        $balanceStmt->execute([(int)$user['id']]);
        lpJson(['success' => true, 'data' => ['order_reference' => $order['order_reference'], 'product_name' => $order['product_name'], 'amount' => (float)$order['amount'], 'status' => $order['status'], 'payment_status' => $order['payment_status'], 'credentials' => $details['credentials'] ?? null, 'balance_after' => (float)$balanceStmt->fetchColumn(), 'created_at' => $order['created_at']]]);
    }

    if ($action === 'order' && $method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) lpJson(['success' => false, 'error' => 'Invalid order request.'], 400);
        $user = getCurrentUser();
        if (!$user) lpJson(['success' => false, 'error' => 'A secure wallet session is required. Sign in with your Surest Plug email and password. Google sign-in wallets must be linked before purchasing.'], 401);
        $requestedUserId = (int)($input['userId'] ?? 0);
        if ($requestedUserId !== (int)$user['id']) lpJson(['success' => false, 'error' => 'The signed-in account does not match this order. Please refresh and sign in again.'], 403);
        $productId = trim((string)($input['productId'] ?? $input['product_id'] ?? ''));
        $quantity = filter_var($input['quantity'] ?? 1, FILTER_VALIDATE_INT);
        $idem = trim((string)($input['idempotencyKey'] ?? $input['request_id'] ?? ''));
        if ($productId === '' || !$quantity || $quantity < 1 || $quantity > 50 || !preg_match('/^[A-Za-z0-9._:-]{12,128}$/', $idem)) {
            lpJson(['success' => false, 'error' => 'Invalid product, quantity, or order reference.'], 400);
        }

        $productResponse = lpRequest('/products/' . rawurlencode($productId));
        if (!$productResponse['ok']) lpJson(['success' => false, 'error' => 'Unable to verify the selected product with LogsPoll. Please try again.'], 503);
        $product = lpData($productResponse['body']);
        $price = lpPrice($product);
        $stock = (int)($product['available_quantity'] ?? 0);
        if ($price <= 0 || $stock < $quantity) lpJson(['success' => false, 'error' => 'This product is unavailable or has insufficient stock.'], 409);
        $total = round($price * $quantity, 2);
        $userId = (int)$user['id'];
        $orderRef = 'SP-LP-' . strtoupper(substr(hash('sha256', $userId . ':' . $idem), 0, 20));
        $pdo = getDBConnection();
        $supplierOrderId = null;
        $existing = null;

        $pdo->beginTransaction();
        $find = $pdo->prepare("SELECT id, status, payment_status, customer_details, amount FROM orders WHERE order_reference = ? AND user_id = ? LIMIT 1 FOR UPDATE");
        $find->execute([$orderRef, $userId]);
        $existing = $find->fetch();
        if ($existing) {
            $details = json_decode((string)$existing['customer_details'], true) ?: [];
            $supplierOrderId = $details['supplier_order_id'] ?? null;
            if ($existing['status'] === 'completed') {
                $pdo->commit();
                lpJson(['success' => true, 'data' => ['order_reference' => $orderRef, 'order_id' => $existing['id'], 'status' => 'completed', 'credentials' => $details['credentials'] ?? null, 'amount' => (float)$existing['amount'], 'balance_after' => (float)$user['balance']]]);
            }
            if (in_array($existing['status'], ['refunded', 'cancelled'], true)) {
                $pdo->commit();
                lpJson(['success' => false, 'error' => 'This order was already refunded or cancelled. Start a new order if you still want to purchase.'], 409);
            }
        } else {
            $lockUser = $pdo->prepare("SELECT id, balance, account_status FROM users WHERE id = ? LIMIT 1 FOR UPDATE");
            $lockUser->execute([$userId]);
            $lockedUser = $lockUser->fetch();
            if (!$lockedUser || $lockedUser['account_status'] !== 'active') { $pdo->rollBack(); lpJson(['success' => false, 'error' => 'Your account is inactive.'], 403); }
            $balanceBefore = (float)$lockedUser['balance'];
            if ($balanceBefore < $total) { $pdo->rollBack(); lpJson(['success' => false, 'error' => 'Insufficient wallet balance.'], 400); }
            $balanceAfter = round($balanceBefore - $total, 2);
            $details = ['supplier' => 'logspoll', 'supplier_product_id' => $productId, 'idempotency_key' => $idem, 'quantity' => $quantity, 'product_title' => (string)($product['name'] ?? 'Account'), 'supplier_order_id' => null];
            $pdo->prepare("UPDATE users SET balance = ? WHERE id = ?")->execute([$balanceAfter, $userId]);
            $insert = $pdo->prepare("INSERT INTO orders (order_reference, user_id, product_name, category, amount, status, payment_status, customer_details) VALUES (?, ?, ?, 'account_logs', ?, 'processing', 'paid', ?)");
            $insert->execute([$orderRef, $userId, $details['product_title'], $total, json_encode($details, JSON_UNESCAPED_SLASHES)]);
            $orderId = (int)$pdo->lastInsertId();
            $tx = $pdo->prepare("INSERT INTO transactions (user_id, type, amount, balance_before, balance_after, reference, description) VALUES (?, 'purchase', ?, ?, ?, ?, ?)");
            $tx->execute([$userId, $total, $balanceBefore, $balanceAfter, $orderRef, 'LogsPoll account purchase: ' . $details['product_title'] . ' x' . $quantity]);
            $pdo->commit();
        }

        // The same idempotency key is sent on every retry. A network timeout is treated as ambiguous,
        // so the reserved wallet amount remains attached to this processing order until it is reconciled.
        $supplierPayload = ['product_id' => $productId, 'quantity' => $quantity, 'request_id' => $idem];
        $supplier = lpRequest('/orders', true, $supplierPayload, $idem);
        if (!$supplier['ok']) {
            if (!$supplier['ambiguous'] && $supplier['status'] >= 400 && $supplier['status'] < 500) {
                $pdo->beginTransaction();
                $lockOrder = $pdo->prepare("SELECT id, status, customer_details FROM orders WHERE order_reference = ? AND user_id = ? LIMIT 1 FOR UPDATE");
                $lockOrder->execute([$orderRef, $userId]);
                $row = $lockOrder->fetch();
                if ($row && !in_array($row['status'], ['refunded', 'cancelled', 'completed'], true)) {
                    $lockBalance = $pdo->prepare("SELECT balance FROM users WHERE id = ? FOR UPDATE");
                    $lockBalance->execute([$userId]);
                    $bal = (float)$lockBalance->fetchColumn();
                    $afterRefund = round($bal + $total, 2);
                    $pdo->prepare("UPDATE users SET balance = ? WHERE id = ?")->execute([$afterRefund, $userId]);
                    $pdo->prepare("UPDATE orders SET status = 'refunded', payment_status = 'refunded' WHERE id = ?")->execute([$row['id']]);
                    $pdo->prepare("INSERT INTO transactions (user_id, type, amount, balance_before, balance_after, reference, description) VALUES (?, 'refund', ?, ?, ?, ?, ?)")->execute([$userId, $total, $bal, $afterRefund, $orderRef . '-RF', 'Automatic refund: LogsPoll rejected the order.']);
                }
                $pdo->commit();
                lpJson(['success' => false, 'error' => $supplier['error'] . ' Your wallet has been refunded.'], 502);
            }
            $balanceQuery = $pdo->prepare("SELECT balance FROM users WHERE id = ? LIMIT 1");
            $balanceQuery->execute([$userId]);
            lpJson(['success' => false, 'pending' => true, 'order_reference' => $orderRef, 'balance_after' => (float)$balanceQuery->fetchColumn(), 'error' => 'Your order is being verified with the supplier. Your wallet has been reserved; please check your order history shortly.'], 202);
        }

        $body = $supplier['body'];
        $data = lpData($body);
        $supplierOrderId = $data['order_id'] ?? $data['id'] ?? $data['reference'] ?? null;
        $fulfillment = strtolower((string)($data['fulfillment_status'] ?? $data['status'] ?? 'processing'));
        $credentials = lpDeliveredDetails($body);
        $pdo->beginTransaction();
        $lockOrder = $pdo->prepare("SELECT id, customer_details FROM orders WHERE order_reference = ? AND user_id = ? LIMIT 1 FOR UPDATE");
        $lockOrder->execute([$orderRef, $userId]);
        $row = $lockOrder->fetch();
        if ($row) {
            $details = json_decode((string)$row['customer_details'], true) ?: [];
            if ($supplierOrderId) $details['supplier_order_id'] = (string)$supplierOrderId;
            if ($credentials && $fulfillment === 'delivered') {
                $details['credentials'] = $credentials;
                $details['provider_status'] = 'delivered';
                $pdo->prepare("UPDATE orders SET status = 'completed', customer_details = ? WHERE id = ?")->execute([json_encode($details, JSON_UNESCAPED_SLASHES), $row['id']]);
            } else {
                $details['provider_status'] = $fulfillment;
                $pdo->prepare("UPDATE orders SET status = 'processing', customer_details = ? WHERE id = ?")->execute([json_encode($details, JSON_UNESCAPED_SLASHES), $row['id']]);
            }
        }
        $pdo->commit();
        if ($credentials && $fulfillment === 'delivered') {
            $balanceQuery = $pdo->prepare("SELECT balance FROM users WHERE id = ? LIMIT 1");
            $balanceQuery->execute([$userId]);
            lpJson(['success' => true, 'data' => ['order_reference' => $orderRef, 'order_id' => $row['id'] ?? null, 'status' => 'completed', 'credentials' => $credentials, 'amount' => $total, 'supplier_order_id' => $supplierOrderId, 'balance_after' => (float)$balanceQuery->fetchColumn()]]);
        }
        $balanceQuery = $pdo->prepare("SELECT balance FROM users WHERE id = ? LIMIT 1");
        $balanceQuery->execute([$userId]);
        lpJson(['success' => false, 'pending' => true, 'order_reference' => $orderRef, 'supplier_order_id' => $supplierOrderId, 'balance_after' => (float)$balanceQuery->fetchColumn(), 'error' => 'Your payment is secured and the supplier is processing delivery. Check your order history for updates.'], 202);
    }

    lpJson(['success' => false, 'error' => 'Unknown LogsPoll action.'], 404);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('LogsPoll API error: ' . $e->getMessage());
    // If the wallet reservation was already committed, report it as pending rather than
    // telling the customer the purchase failed. The same request can then be reconciled.
    if (isset($pdo, $orderRef, $userId) && $pdo instanceof PDO) {
        try {
            $checkOrder = $pdo->prepare("SELECT status FROM orders WHERE order_reference = ? AND user_id = ? LIMIT 1");
            $checkOrder->execute([$orderRef, $userId]);
            if ($checkOrder->fetchColumn() === 'processing') {
                $balanceStmt = $pdo->prepare("SELECT balance FROM users WHERE id = ? LIMIT 1");
                $balanceStmt->execute([$userId]);
                lpJson(['success' => false, 'pending' => true, 'order_reference' => $orderRef, 'balance_after' => (float)$balanceStmt->fetchColumn(), 'error' => 'Your order is being reconciled with the supplier. Your wallet has been reserved; check your order history shortly.'], 202);
            }
        } catch (Throwable $ignored) {}
    }
    lpJson(['success' => false, 'error' => 'LogsPoll request could not be completed. Please contact support if your wallet was debited.'], 500);
}
