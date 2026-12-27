<?php
/**
 * Surest Plug - Xclusive Tools/Pictures checkout and protected delivery.
 * Supplier credentials remain server-side; customer purchases use the Surest Plug wallet.
 */
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

function xtoJson(array $body, int $status = 200): void {
    if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}
function xtoSupplierRequest(string $key, string $method, string $path, ?array $payload = null): array {
    if (!function_exists('curl_init')) throw new RuntimeException('Server HTTP client is unavailable.');
    $ch = curl_init('https://api.xclusiveplugs.com/api/v1' . $path);
    $headers = ['Accept: application/json', 'Authorization: Bearer ' . $key];
    if ($payload !== null) $headers[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ]);
    if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    $raw = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false) {
        error_log('Xclusive tools API transport error: ' . $error);
        throw new RuntimeException('Could not reach XclusivePlugs. Please try again.');
    }
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        error_log('Xclusive tools API non-JSON response; HTTP ' . $status);
        throw new RuntimeException('XclusivePlugs returned an unreadable response.');
    }
    if ($status < 200 || $status >= 300 || ($body['success'] ?? true) === false) {
        $code = (string)($body['code'] ?? '');
        $message = (string)($body['message'] ?? 'Supplier request failed.');
        throw new RuntimeException($message . ($code !== '' ? ' (' . $code . ')' : ''));
    }
    return $body;
}
function xtoRetailPrice(float $supplierPrice): float {
    $markup = $supplierPrice <= 9999 ? 2000 : ($supplierPrice <= 49999 ? 5000 : ($supplierPrice <= 99999 ? 15000 : 20000));
    return round($supplierPrice + $markup, 2);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string)($_GET['action'] ?? '')));
if ($method === 'OPTIONS') { http_response_code(204); exit; }

$config = require __DIR__ . '/../config/suppliers.php';
$key = trim((string)($config['XCLUSIVEPLUGS_API_KEY'] ?? ''));
if ($key === '') xtoJson(['success'=>false,'code'=>'XCLUSIVE_NOT_CONFIGURED','error'=>'The tools checkout is temporarily unavailable.'], 503);

if ($method === 'POST' && $action === 'purchase') {
    $user = getCurrentUser();
    if (!$user) xtoJson(['success'=>false,'error'=>'Please sign in before purchasing.'], 401);
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $toolId = (int)($input['tool_id'] ?? 0);
    $displayedPrice = isset($input['displayed_price']) && is_numeric($input['displayed_price']) ? (float)$input['displayed_price'] : -1;
    $idempotencyKey = trim((string)($input['idempotency_key'] ?? ''));
    if ($toolId <= 0 || $displayedPrice < 0 || !preg_match('/^[A-Za-z0-9._:-]{12,100}$/', $idempotencyKey)) {
        xtoJson(['success'=>false,'error'=>'Invalid checkout details. Refresh the catalogue and try again.'], 422);
    }

    $orderRef = 'SP-XCL-' . strtoupper(substr(hash('sha256', (int)$user['id'] . '|' . $idempotencyKey), 0, 20));
    $pdo = getDBConnection();
    try {
        // Resolve the current supplier price on the server; never trust a browser-supplied price.
        $productResponse = xtoSupplierRequest($key, 'GET', '/tools/' . $toolId);
        $product = $productResponse['data'] ?? null;
        if (isset($product['tool']) && is_array($product['tool'])) $product = $product['tool'];
        if (!is_array($product)) throw new RuntimeException('The selected product is no longer available.');
        $supplierPrice = (float)($product['price'] ?? 0);
        $retailPrice = xtoRetailPrice($supplierPrice);
        if ($supplierPrice <= 0) throw new RuntimeException('The selected product has an invalid supplier price.');
        if (abs($retailPrice - $displayedPrice) > 0.009) {
            xtoJson(['success'=>false,'code'=>'PRICE_CHANGED','error'=>'This product price has changed. Please refresh the catalogue before purchasing.','current_price'=>$retailPrice], 409);
        }
        $productType = strtolower((string)($product['type'] ?? 'tool'));
        if (!in_array($productType, ['tool','tools','picture','pictures'], true)) {
            xtoJson(['success'=>false,'error'=>'Only Working Tools and Working Pictures can be purchased through this checkout.'], 422);
        }
        $category = in_array($productType, ['picture','pictures'], true) ? 'xclusive_picture' : 'xclusive_tool';
        $productName = trim((string)($product['name'] ?? $product['title'] ?? 'Xclusive digital product'));
        $pdo->beginTransaction();
        $userStmt = $pdo->prepare('SELECT id, balance, account_status FROM users WHERE id=? FOR UPDATE');
        $userStmt->execute([(int)$user['id']]);
        $lockedUser = $userStmt->fetch(PDO::FETCH_ASSOC);
        if (!$lockedUser || ($lockedUser['account_status'] ?? '') !== 'active') {
            $pdo->rollBack();
            xtoJson(['success'=>false,'error'=>'Your account is unavailable for purchases.'], 403);
        }
        // The deterministic reference makes a retried checkout return the original order.
        $existingStmt = $pdo->prepare('SELECT order_reference, amount, customer_details FROM orders WHERE order_reference=? LIMIT 1');
        $existingStmt->execute([$orderRef]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            $pdo->commit();
            $details = json_decode((string)$existing['customer_details'], true) ?: [];
            xtoJson(['success'=>true,'already_purchased'=>true,'order_reference'=>$existing['order_reference'],'product_name'=>$productName,'amount'=>(float)$existing['amount'],'download_url'=>'/api/xclusive-tools-order.php?action=download&order_reference=' . rawurlencode($existing['order_reference'])]);
        }
        $balanceBefore = (float)$lockedUser['balance'];
        if ($balanceBefore + 0.0001 < $retailPrice) {
            $pdo->rollBack();
            xtoJson(['success'=>false,'code'=>'INSUFFICIENT_CUSTOMER_BALANCE','error'=>'Insufficient wallet balance. Please fund your Surest Plug wallet.','required_amount'=>$retailPrice,'balance'=>$balanceBefore], 402);
        }

        // XclusivePlugs charges the supplier wallet and returns the protected delivery order.
        $supplierOrderResponse = xtoSupplierRequest($key, 'POST', '/tools/orders', [
            'tool_id' => $toolId,
            'idempotency_key' => $idempotencyKey
        ]);
        $supplierOrder = $supplierOrderResponse['data'] ?? [];
        $supplierOrderId = trim((string)($supplierOrder['order_id'] ?? ''));
        if ($supplierOrderId === '' || strtolower((string)($supplierOrder['status'] ?? '')) !== 'completed') {
            throw new RuntimeException('XclusivePlugs did not confirm a completed purchase. Your Surest Plug wallet has not been charged.');
        }
        $balanceAfter = round($balanceBefore - $retailPrice, 2);
        $update = $pdo->prepare('UPDATE users SET balance=?, updated_at=NOW() WHERE id=?');
        $update->execute([$balanceAfter, (int)$user['id']]);
        $details = [
            'supplier'=>'xclusive',
            'provider'=>'xclusive',
            'supplier_order_id'=>$supplierOrderId,
            'supplier_product_id'=>$toolId,
            'supplier_product_type'=>$productType,
            'supplier_cost'=>(float)($supplierOrder['price'] ?? $supplierPrice),
            'download_available'=>true,
            'purchase_date'=>date('c')
        ];
        $insert = $pdo->prepare("INSERT INTO orders (order_reference,user_id,product_id,product_name,category,amount,status,payment_status,customer_details,created_at) VALUES (?,?,NULL,?,?,?,'completed','paid',?,NOW())");
        $insert->execute([$orderRef,(int)$user['id'],$productName,$category,$retailPrice,json_encode($details, JSON_UNESCAPED_SLASHES)]);
        $txRef = 'TX-XCL-' . strtoupper(substr(hash('sha256', $orderRef), 0, 16));
        $tx = $pdo->prepare("INSERT INTO transactions (user_id,type,amount,balance_before,balance_after,reference,description,created_at) VALUES (?,'purchase',?,?,?,?,?,NOW())");
        $tx->execute([(int)$user['id'],$retailPrice,$balanceBefore,$balanceAfter,$txRef,'Purchased ' . $productName . ' (' . $orderRef . ')']);
        $notif = $pdo->prepare("INSERT INTO notifications (user_id,title,message,type,reference_id,link_route,read_status,created_at) VALUES (?,'Purchase completed successfully',?,'order',?,'orders',0,NOW())");
        $notif->execute([(int)$user['id'],'Your purchase of ' . $productName . ' is ready. Open your order to download the files.',$orderRef]);
        $pdo->commit();
        xtoJson(['success'=>true,'order_reference'=>$orderRef,'supplier_order_id'=>$supplierOrderId,'product_name'=>$productName,'amount'=>$retailPrice,'new_balance'=>$balanceAfter,'status'=>'completed','download_url'=>'/api/xclusive-tools-order.php?action=download&order_reference=' . rawurlencode($orderRef)], 201);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $supplierError = $e->getMessage();
        error_log('Xclusive tools checkout failed: ' . $supplierError);
        // Never expose XclusivePlugs' internal wallet balance or raw supplier errors to customers.
        // Keep the same neutral purchase-failure wording used by International Numbers.
        if (stripos($supplierError, 'INSUFFICIENT_BALANCE') !== false ||
            (stripos($supplierError, 'insufficient') !== false && stripos($supplierError, 'balance') !== false)) {
            xtoJson(['success'=>false,'code'=>'SUPPLIER_TEMPORARILY_UNAVAILABLE','error'=>'Failed to complete purchase. Please contact support'], 502);
        }
        xtoJson(['success'=>false,'error'=>$supplierError], 502);
    }
}

if ($method === 'GET' && $action === 'download') {
    $user = getCurrentUser();
    if (!$user) xtoJson(['success'=>false,'error'=>'Please sign in to download your purchase.'], 401);
    $orderRef = trim((string)($_GET['order_reference'] ?? ''));
    if ($orderRef === '') xtoJson(['success'=>false,'error'=>'Order reference is required.'], 400);
    $pdo = getDBConnection();
    $stmt = $pdo->prepare('SELECT order_reference,customer_details FROM orders WHERE order_reference=? AND user_id=? AND category IN ("xclusive_tool","xclusive_picture") AND status="completed" LIMIT 1');
    $stmt->execute([$orderRef,(int)$user['id']]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) xtoJson(['success'=>false,'error'=>'This completed purchase was not found in your account.'], 404);
    $details = json_decode((string)$order['customer_details'], true) ?: [];
    $supplierOrderId = trim((string)($details['supplier_order_id'] ?? ''));
    if ($supplierOrderId === '') xtoJson(['success'=>false,'error'=>'The supplier delivery reference is missing. Please contact support.'], 409);
    try {
        if (!function_exists('curl_init')) throw new RuntimeException('Server HTTP client is unavailable.');
        $url = 'https://api.xclusiveplugs.com/api/v1/tools/orders/' . rawurlencode($supplierOrderId) . '/download';
        $ch = curl_init($url);
        $disposition = '';
        $redirectUrl = '';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_HTTPHEADER=>['Accept: application/json, application/octet-stream','Authorization: Bearer '.$key],
            CURLOPT_CONNECTTIMEOUT=>10,
            CURLOPT_TIMEOUT=>120,
            CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HEADERFUNCTION=>static function($curl, string $header) use (&$disposition, &$redirectUrl): int {
                $length = strlen($header);
                if (stripos($header, 'Content-Disposition:') === 0) $disposition = trim(substr($header, 20));
                if (stripos($header, 'Location:') === 0) $redirectUrl = trim(substr($header, 9));
                return $length;
            }
        ]);
        $body = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
        $contentType = (string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        if ($body !== false && $httpCode >= 300 && $httpCode < 400 && $redirectUrl !== '' && preg_match('#^https://#i', $redirectUrl)) {
            header('Location: '.$redirectUrl, true, 302);
            exit;
        }
        if ($body === false || $httpCode < 200 || $httpCode >= 300) {
            error_log('Xclusive download failed: '.$curlError.' HTTP '.$httpCode);
            xtoJson(['success'=>false,'error'=>'The supplier could not deliver this file right now. Please try again later.'],502);
        }
        if (stripos($contentType,'application/json') !== false || stripos($contentType,'text/json') !== false) {
            $payload = json_decode($body,true);
            $downloadUrl = (string)($payload['data']['download_url'] ?? $payload['download_url'] ?? $payload['data']['url'] ?? $payload['url'] ?? '');
            if ($downloadUrl === '' || !preg_match('#^https://#i',$downloadUrl)) xtoJson(['success'=>false,'error'=>'The supplier did not return a valid delivery link. Please contact support.'],502);
            header('Location: '.$downloadUrl, true, 302);
            exit;
        }
        if (!headers_sent()) {
            header('Content-Type: '.($contentType ?: 'application/octet-stream'));
            if ($disposition !== '') header('Content-Disposition: '.$disposition);
            else header('Content-Disposition: attachment; filename="surest-plug-purchase-' . preg_replace('/[^A-Za-z0-9_-]/','', $orderRef) . '"');
            header('Content-Length: '.strlen($body));
        }
        echo $body;
        exit;
    } catch (Throwable $e) {
        error_log('Xclusive download proxy failed: '.$e->getMessage());
        xtoJson(['success'=>false,'error'=>'Unable to retrieve your purchased files. Please contact support if the problem continues.'],502);
    }
}

xtoJson(['success'=>false,'error'=>'Unsupported Xclusive tools action.'], 405);
