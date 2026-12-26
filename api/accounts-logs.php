<?php
/**
 * Surest Plug Accounts & Logs: Xclusive (Server 1) + LogsPanel (Server 2).
 * Supplier identity and API credentials remain server-side. MySQL ledger is authoritative.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: ' . (isset($_SERVER['HTTP_ORIGIN']) && parse_url($_SERVER['HTTP_ORIGIN'], PHP_URL_HOST) === ($_SERVER['HTTP_HOST'] ?? '') ? $_SERVER['HTTP_ORIGIN'] : 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')));
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Requested-With, Idempotency-Key');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '') {
        $originHost = strtolower((string)parse_url($origin, PHP_URL_HOST));
        $requestHost = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($originHost === '' || ($originHost !== $requestHost && $originHost !== preg_replace('/:\\d+$/', '', $requestHost))) {
            http_response_code(403);
            echo json_encode(['success'=>false,'error'=>'Cross-origin order requests are not allowed.']);
            exit;
        }
    }
}

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/logspoll_helpers.php';

function alJson(array $body, int $status = 200): void {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}
function alProvider(int $server): array {
    $config = require __DIR__ . '/../config/suppliers.php';
    if ($server === 1) return ['name' => 'xclusive', 'base' => 'https://api.xclusiveplugs.com/api/v1', 'key' => (string)($config['XCLUSIVEPLUGS_API_KEY'] ?? '')];
    if ($server === 2) return ['name' => 'logspanel', 'base' => 'https://logspanel.com/api/v1', 'key' => (string)($config['LOGSPANEL_API_KEY'] ?? '')];
    return [];
}
function alRequest(array $provider, string $path, ?array $payload = null, ?string $idempotency = null): array {
    if (empty($provider['key'])) return ['ok' => false, 'status' => 503, 'error' => 'This account server is temporarily unavailable.'];
    if (!function_exists('curl_init')) return ['ok' => false, 'status' => 503, 'error' => 'Server HTTP client is unavailable.'];
    $headers = ['Accept: application/json', 'Authorization: Bearer ' . $provider['key']];
    if ($payload !== null) $headers[] = 'Content-Type: application/json';
    if ($idempotency !== null) $headers[] = 'Idempotency-Key: ' . $idempotency;
    $ch = curl_init(rtrim($provider['base'], '/') . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CUSTOMREQUEST => $payload === null ? 'GET' : 'POST',
        CURLOPT_POSTFIELDS => $payload === null ? null : json_encode($payload)
    ]);
    $raw = curl_exec($ch); $error = curl_error($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($raw === false) return ['ok' => false, 'status' => 0, 'ambiguous' => $payload !== null, 'error' => $error ?: 'Supplier connection failed.'];
    $body = json_decode($raw, true);
    if (!is_array($body)) return ['ok' => false, 'status' => $status, 'ambiguous' => $payload !== null || $status >= 500, 'error' => 'Supplier returned an unreadable response.'];
    $message = strtolower((string)json_encode($body, JSON_UNESCAPED_SLASHES));
    $balanceReject = (bool)preg_match('/insufficient.{0,40}(balance|fund|credit)|(?:low|empty|not enough).{0,30}(balance|fund|credit)/i', $message);
    if ($status < 200 || $status >= 300 || ($body['success'] ?? true) === false || ($body['ok'] ?? true) === false || $balanceReject) {
        // Treat ordinary 4xx order validation/auth errors as confirmed rejection.
        // Timeouts/rate limits remain ambiguous; LogsPanel documents 409 as rejection,
        // while an Xclusive 409 is kept ambiguous to protect against duplicate conflicts.
        $retryable = in_array($status, [408, 409, 425, 429], true);
        $definitive = $balanceReject || ($payload !== null && $status >= 400 && $status < 500 && !$retryable)
            || ($status === 409 && $payload !== null && ($provider['name'] ?? '') === 'logspanel');
        return ['ok' => false, 'status' => $status, 'ambiguous' => !$definitive && ($payload !== null || $status >= 500 || $status === 0),
            'definitive_rejection' => $definitive, 'error' => (string)($body['message'] ?? $body['error'] ?? $body['detail'] ?? 'Supplier request failed.'), 'body' => $body];
    }
    return ['ok' => true, 'status' => $status, 'body' => $body];
}
function alData(array $body): array {
    for ($i=0; $i<4; $i++) {
        if (isset($body['data']) && is_array($body['data'])) { $body = $body['data']; continue; }
        if (isset($body['categories']) && is_array($body['categories'])) {
            $meta = $body['meta'] ?? $body['pagination'] ?? [];
            $body = ['categories' => $body['categories'], 'meta' => is_array($meta) ? $meta : []];
            break;
        }
        break;
    }
    return $body;
}
function alRows(array $data): array {
    foreach (['categories','records','products','items'] as $key) if (isset($data[$key]) && is_array($data[$key])) return array_values($data[$key]);
    return isset($data[0]) && is_array($data[0]) ? $data : [];
}
function alPrice(array $row): float {
    foreach (['price','selling_price','amount'] as $key) if (isset($row[$key]) && is_numeric($row[$key]) && (float)$row[$key] > 0) return (float)$row[$key];
    return 0.0;
}
function alSellingPrice(float $cost): float {
    if (!is_finite($cost) || $cost <= 0) return 0.0;
    if ($cost < 10000) return round($cost * 2);
    if ($cost <= 100000) return round($cost + 5000);
    if ($cost <= 500000) return round($cost + 15000);
    return round($cost + 25000);
}
/**
 * Fetch catalogue pages concurrently. LogsPanel exposes a paginated catalogue;
 * sequential page requests made total load time grow with every supplier page.
 * Keep a small concurrency window to reduce latency without flooding the supplier.
 */
function alRequestMany(array $provider, array $paths): array {
    if (empty($provider['key'])) return ['ok' => false, 'error' => 'This account server is temporarily unavailable.'];
    if (!function_exists('curl_multi_init')) {
        $results = [];
        foreach ($paths as $key => $path) {
            $result = alRequest($provider, $path);
            if (!$result['ok']) return ['ok' => false, 'error' => $result['error']];
            $results[$key] = $result;
        }
        return ['ok' => true, 'results' => $results];
    }

    $multi = curl_multi_init();
    $handles = [];
    $headers = ['Accept: application/json', 'Authorization: Bearer ' . $provider['key']];
    foreach ($paths as $key => $path) {
        $ch = curl_init(rtrim($provider['base'], '/') . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ]);
        curl_multi_add_handle($multi, $ch);
        $handles[$key] = $ch;
    }

    $running = null;
    do {
        $status = curl_multi_exec($multi, $running);
        if ($status > CURLM_OK) break;
        if ($running) {
            $selected = curl_multi_select($multi, 0.5);
            if ($selected === -1) usleep(10000);
        }
    } while ($running);

    $results = [];
    foreach ($handles as $key => $ch) {
        $raw = curl_multi_getcontent($ch);
        $error = curl_error($ch);
        $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_multi_remove_handle($multi, $ch);
        curl_close($ch);

        $body = is_string($raw) ? json_decode($raw, true) : null;
        if ($raw === false || !is_array($body)) {
            curl_multi_close($multi);
            return ['ok' => false, 'error' => $error ?: 'LogsPanel returned an unreadable catalogue response.'];
        }
        if ($httpStatus < 200 || $httpStatus >= 300
            || ($body['success'] ?? true) === false
            || ($body['ok'] ?? true) === false) {
            $message = (string)($body['message'] ?? $body['error'] ?? $body['detail'] ?? 'Supplier catalogue request failed.');
            curl_multi_close($multi);
            return ['ok' => false, 'error' => $message];
        }
        $results[$key] = ['ok' => true, 'status' => $httpStatus, 'body' => $body];
    }
    curl_multi_close($multi);
    return ['ok' => true, 'results' => $results];
}

function alCatalog(int $server, int $page = 1): array {
    $provider = alProvider($server);
    if (!$provider || $provider['key'] === '') return ['ok' => false, 'error' => 'This account server is not configured yet.'];
    if ($server === 1) {
        $response = alRequest($provider, '/logs/categories?all=1');
        if (!$response['ok']) return ['ok' => false, 'error' => $response['error']];
        return ['ok' => true, 'rows' => alRows(alData($response['body']))];
    }

    $all = [];
    $maxPages = 20;
    // Fetch five pages at a time; the supplier's response latency is paid per
    // batch rather than once for every catalogue page.
    for ($start = 1; $start <= $maxPages; $start += 5) {
        $paths = [];
        for ($p = $start; $p <= min($start + 4, $maxPages); $p++) {
            $paths[$p] = '/logs/categories?per_page=100&page=' . $p;
        }
        $batch = alRequestMany($provider, $paths);
        if (!$batch['ok']) return ['ok' => false, 'error' => $batch['error']];

        $stop = false;
        foreach ($paths as $p => $_path) {
            $response = $batch['results'][$p] ?? null;
            if (!$response || !$response['ok']) return ['ok' => false, 'error' => 'LogsPanel returned an incomplete catalogue page.'];
            $data = alData($response['body']);
            $rows = alRows($data);
            foreach ($rows as $row) if (is_array($row)) $all[] = $row;
            $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
            $pagination = is_array($data['pagination'] ?? null) ? $data['pagination'] : [];
            $last = (int)($data['last_page'] ?? $data['total_pages'] ?? $data['pages'] ?? $meta['last_page'] ?? $meta['total_pages'] ?? $pagination['last_page'] ?? $pagination['total_pages'] ?? 0);
            if (!$rows || ($last > 0 && $p >= $last) || count($rows) < 100) {
                $stop = true;
                break;
            }
        }
        if ($stop) break;
    }
    return ['ok' => true, 'rows' => $all];
}
function alMappedProduct(array $row, int $server): ?array {
    $id = trim((string)($row['id'] ?? $row['category_id'] ?? $row['product_ref'] ?? ''));
    $name = trim((string)($row['name'] ?? $row['title'] ?? ''));
    if ($id === '' || $name === '') return null;
    $parent = $row['parent_category_name'] ?? $row['category_name'] ?? $row['parent_category'] ?? $row['category'] ?? '';
    $category = is_array($parent) ? (string)($parent['name'] ?? $parent['title'] ?? 'Accounts & Logs') : (string)$parent;
    if ($category === '' || ctype_digit($category)) $category = 'Accounts & Logs';
    $label = strtolower($name . ' ' . $category . ' ' . (string)($row['type'] ?? ''));
    if (preg_match('/smm|boost|follower|likes|views|subscriber|comments|shares/i', $label)) return null;
    $cost = alPrice($row); $price = alSellingPrice($cost);
    if ($price <= 0) return null;
    $stock = (int)($row['available_quantity'] ?? $row['stock'] ?? 0);
    return ['id' => ($server === 1 ? 's1:' : 's2:') . $id, 'title' => $name, 'category' => $category,
        'description' => (string)($row['description'] ?? ''), 'supplier_price' => $cost, 'price' => $price,
        'stock' => $stock, 'in_stock' => $stock > 0, 'features' => [], 'server' => $server];
}
function alRequireLedger(PDO $pdo): void {
    $exists = $pdo->query("SHOW TABLES LIKE 'accounts_logs_orders'")->fetchColumn();
    if (!$exists) alJson(['success'=>false,'code'=>'ACCOUNTS_LOGS_MIGRATION_REQUIRED','error'=>'Accounts & Logs checkout is not ready yet. No money has been deducted.'],503);
}
function alOrderResponse(PDO $pdo, array $ledger, array $body): array {
    $normalized = lpNormalizeProviderResponse($body);
    return lpPersistProviderResult($pdo, $ledger, $normalized);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string)($_GET['action'] ?? 'products')));
$server = (int)($_GET['server'] ?? 1);
try {
    if (in_array($action, ['categories','products'], true) && $method === 'GET') {
        $catalog = alCatalog($server, max(1, (int)($_GET['page'] ?? 1)));
        if (!$catalog['ok']) alJson(['success'=>false,'error'=>$catalog['error']],503);
        $mapped = [];
        foreach ($catalog['rows'] as $row) { $item = alMappedProduct($row, $server); if ($item) $mapped[] = $item; }
        if ($action === 'products') {
            $category = trim((string)($_GET['category'] ?? ''));
            if ($category !== '' && strtolower($category) !== 'all') $mapped = array_values(array_filter($mapped, fn($p) => strcasecmp($p['category'], $category) === 0));
            // Always present the cheapest accounts first, with stable title ordering for equal prices.
            usort($mapped, static fn($a,$b) => ((float)$a['price'] <=> (float)$b['price']) ?: strcasecmp((string)$a['title'],(string)$b['title']));
            alJson(['success'=>true,'data'=>$mapped,'pagination'=>['page'=>1,'pages'=>1,'total'=>count($mapped),'has_more'=>false]]);
        }
        $groups = [];
        foreach ($mapped as $item) {
            $key = strtolower($item['category']);
            if (!isset($groups[$key])) $groups[$key] = ['id'=>$item['category'],'name'=>$item['category'],'slug'=>$item['category'],'product_count'=>0];
            $groups[$key]['product_count']++;
        }
        alJson(['success'=>true,'data'=>array_values($groups)]);
    }

    if ($action === 'order' && $method === 'POST') {
        $user = getCurrentUser();
        if (!$user) alJson(['success'=>false,'error'=>'Please sign in before purchasing.'],401);
        if (($user['account_status'] ?? '') !== 'active') alJson(['success'=>false,'error'=>'Your account is not active.'],403);
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) alJson(['success'=>false,'error'=>'A valid JSON order request is required.'],400);
        $productId = trim((string)($input['product_id'] ?? ''));
        $quantity = filter_var($input['quantity'] ?? 1, FILTER_VALIDATE_INT);
        $idempotency = trim((string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? $input['request_id'] ?? ''));
        if (!preg_match('/^(s1|s2):(.+)$/', $productId, $match) || $quantity !== 1
            || !preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $idempotency)) alJson(['success'=>false,'error'=>'A valid product and purchase request are required.'],400);
        $server = $match[1] === 's1' ? 1 : 2; $providerName = $server === 1 ? 'xclusive' : 'logspanel'; $categoryId = $match[2];
        $provider = alProvider($server);
        if (!$provider || $provider['key'] === '') alJson(['success'=>false,'error'=>'This account server is temporarily unavailable.'],503);
        $pdo = getDBConnection(); alRequireLedger($pdo);
        $userId = (int)$user['id'];
        $existing = $pdo->prepare("SELECT l.order_reference,l.status,l.provider_order_id,l.amount,l.created_at,o.id AS order_id,o.payment_status,o.customer_details
            FROM accounts_logs_orders l LEFT JOIN orders o ON o.order_reference COLLATE utf8mb4_unicode_ci=l.order_reference
            WHERE l.user_id=? AND l.idempotency_key=? LIMIT 1");
        $existing->execute([$userId,$idempotency]); $saved = $existing->fetch(PDO::FETCH_ASSOC);
        if ($saved) {
            if (!empty($saved['provider_order_id'])) {
                $details = json_decode((string)($saved['customer_details'] ?? ''), true);
                if (!is_array($details)) $details = [];
                alJson(['success'=>true,'duplicate'=>true,'data'=>[
                    'id'=>(int)($saved['order_id'] ?? 0),'order_reference'=>$saved['order_reference'],
                    'amount'=>(float)$saved['amount'],'created_at'=>$saved['created_at'],
                    'status'=>$saved['status'],'payment_status'=>$saved['payment_status'] ?? 'paid',
                    'fulfillment_status'=>$details['fulfillment_status'] ?? $saved['status'],
                    'order_items'=>$details['order_items'] ?? []
                ]]);
            }
            alJson(['success'=>false,'duplicate'=>true,'code'=>'ORDER_RECONCILIATION_REQUIRED','order_reference'=>$saved['order_reference'],'status'=>$saved['status'],'error'=>'This order request is already reserved. Check Orders before trying again.'],202);
        }
        // Even if a browser retry accidentally creates a new key, never start a
        // second purchase for the same product while an earlier supplier order is unresolved.
        $active = $pdo->prepare("SELECT order_reference,status FROM accounts_logs_orders WHERE user_id=? AND product_id=? AND status IN ('reserved','submitted','unknown','processing') ORDER BY created_at DESC LIMIT 1");
        $active->execute([$userId,$productId]); $activeOrder = $active->fetch(PDO::FETCH_ASSOC);
        if ($activeOrder) alJson(['success'=>false,'duplicate'=>true,'code'=>'ORDER_ALREADY_PENDING','order_reference'=>$activeOrder['order_reference'],'status'=>$activeOrder['status'],'error'=>'You already have an order for this account awaiting supplier confirmation. Check Orders before purchasing again.'],202);
        $catalog = alCatalog($server);
        if (!$catalog['ok']) alJson(['success'=>false,'error'=>$catalog['error']],503);
        $supplierProduct = null;
        foreach ($catalog['rows'] as $row) {
            $rowId = (string)($row['id'] ?? $row['category_id'] ?? $row['product_ref'] ?? '');
            if ($rowId === $categoryId) { $supplierProduct = $row; break; }
        }
        if (!$supplierProduct) alJson(['success'=>false,'error'=>'This account is no longer available. Refresh the catalogue.'],409);
        $mapped = alMappedProduct($supplierProduct,$server);
        if (!$mapped || !$mapped['in_stock']) alJson(['success'=>false,'error'=>'This account is out of stock or unavailable.'],409);
        $reservation = lpReserveOrder($pdo,$userId,$idempotency,$productId,$mapped['title'],$mapped['price'],$mapped['supplier_price'],$providerName);
        if (isset($reservation['error'])) alJson(['success'=>false,'error'=>$reservation['error']==='account_inactive'?'Your account is not active.':'Insufficient wallet balance.'],(int)$reservation['http_status']);
        if (!empty($reservation['duplicate'])) alJson(['success'=>false,'duplicate'=>true,'code'=>'ORDER_RECONCILIATION_REQUIRED','order_reference'=>$reservation['order_reference'],'status'=>$reservation['status'],'error'=>'This order request is already reserved. Check Orders before trying again.'],202);
        $ledgerId=(int)$reservation['ledger_id']; $orderReference=(string)$reservation['order_reference'];
        $providerResult=alRequest($provider,'/logs/orders',['category_id'=>$categoryId,'quantity'=>1,'idempotency_key'=>$idempotency],$idempotency);
        if (!$providerResult['ok']) {
            if (!empty($providerResult['ambiguous']) || in_array((int)$providerResult['status'],[0,408,425,429],true) || (int)$providerResult['status']>=500) {
                $pdo->prepare("UPDATE accounts_logs_orders SET status='unknown',failure_reason=?,updated_at=NOW() WHERE id=?")->execute([substr((string)$providerResult['error'],0,2000),$ledgerId]);
                alJson(['success'=>false,'code'=>'ORDER_STATUS_UNKNOWN','order_reference'=>$orderReference,'error'=>'Supplier confirmation is pending. Your wallet reservation is saved; check Orders before retrying.'],202);
            }
            $pdo->prepare("UPDATE accounts_logs_orders SET status='failed',failure_reason=?,updated_at=NOW() WHERE id=?")->execute([substr((string)$providerResult['error'],0,2000),$ledgerId]);
            $refunded=lpRefundReservation($pdo,$ledgerId,(string)$providerResult['error']);
            alJson(['success'=>false,'code'=>$refunded?'ORDER_FAILED_REFUNDED':'ORDER_FAILED_REFUND_PENDING','order_reference'=>$orderReference,'error'=>'The account order failed. '.($refunded?'Your wallet has been refunded.':'Your refund is being processed.'),'refunded'=>$refunded],$refunded?400:202);
        }
        $persisted=alOrderResponse($pdo,['id'=>$ledgerId,'product_id'=>$productId,'order_reference'=>$orderReference],$providerResult['body']);
        $orderStmt=$pdo->prepare('SELECT id,created_at FROM orders WHERE order_reference=? LIMIT 1');$orderStmt->execute([$orderReference]);$orderRow=$orderStmt->fetch(PDO::FETCH_ASSOC)?:[];
        alJson(['success'=>true,'data'=>['id'=>(int)($orderRow['id']??0),'order_reference'=>$orderReference,'amount'=>$mapped['price'],'created_at'=>$orderRow['created_at']??date('Y-m-d H:i:s'),'status'=>$persisted['status'],'payment_status'=>$persisted['payment_status'],'fulfillment_status'=>$persisted['fulfillment_status'],'order_items'=>$persisted['order_items']??[]]],201);
    }

    if ($action === 'status' && $method === 'GET') {
        $user=getCurrentUser(); if(!$user) alJson(['success'=>false,'error'=>'Please sign in to view order status.'],401);
        $ref=trim((string)($_GET['order_reference']??'')); if($ref==='') alJson(['success'=>false,'error'=>'A valid order reference is required.'],400);
        $pdo=getDBConnection();alRequireLedger($pdo);$ledger=lpFindOrderForViewer($pdo,$ref,(int)$user['id'],($user['role']??'')==='admin');
        if(!$ledger) alJson(['success'=>false,'error'=>'Order not found.'],404);
        if (empty($ledger['provider_order_id']) && in_array($ledger['status'],['failed','refund_pending'],true) && !empty($ledger['failure_reason'])) {
            $refunded = lpRefundReservation($pdo,(int)$ledger['id'],(string)$ledger['failure_reason']);
            $ledger['status'] = $refunded ? 'refunded' : 'refund_pending';
        }
        if(empty($ledger['provider_order_id']) && in_array($ledger['status'],['reserved','submitted','unknown'],true) && !empty($ledger['request_payload'])){
            $retry=lpReconciliationRequest($ledger);
            if($retry){$payload=$retry['payload'];$provName=(string)($payload['provider']??'');$srv=$provName==='xclusive'?1:($provName==='logspanel'?2:0);$prov=alProvider($srv);$id=substr((string)$ledger['product_id'],strpos((string)$ledger['product_id'],':')+1);
                if($srv && $prov['key']!==''){$resp=alRequest($prov,'/logs/orders',['category_id'=>$id,'quantity'=>1,'idempotency_key'=>$retry['idempotency_key']],$retry['idempotency_key']);
                    if($resp['ok']){ $saved=alOrderResponse($pdo,$ledger,$resp['body']);$ledger['status']=$saved['status'];$ledger['provider_order_id']=$saved['provider_order_id'];}
                    elseif(!empty($resp['ambiguous'])||in_array((int)$resp['status'],[0,408,425,429],true)||(int)$resp['status']>=500){$pdo->prepare("UPDATE accounts_logs_orders SET status='unknown',failure_reason=?,updated_at=NOW() WHERE id=?")->execute([substr((string)$resp['error'],0,2000),(int)$ledger['id']]);}
                    else{$pdo->prepare("UPDATE accounts_logs_orders SET status='failed',failure_reason=?,updated_at=NOW() WHERE id=?")->execute([substr((string)$resp['error'],0,2000),(int)$ledger['id']]);$refunded=lpRefundReservation($pdo,(int)$ledger['id'],(string)$resp['error']);$ledger['status']=$refunded?'refunded':'refund_pending';}
                }
            }
        }
        if(!empty($ledger['provider_order_id'])&&!in_array($ledger['status'],['refunded','failed'],true)){
            $payload=json_decode((string)$ledger['request_payload'],true)?:[];$srv=($payload['provider']??'')==='xclusive'?1:2;$prov=alProvider($srv);
            if($prov['key']!==''){$detail=alRequest($prov,'/logs/orders/'.rawurlencode((string)$ledger['provider_order_id']));
                if($detail['ok']){$saved=alOrderResponse($pdo,$ledger,$detail['body']);$ledger['status']=$saved['status'];}
            }
        }
        $stmt=$pdo->prepare('SELECT l.order_reference,l.product_name,l.amount,l.currency,l.status,l.created_at,l.submitted_at,l.completed_at,o.customer_details FROM accounts_logs_orders l LEFT JOIN orders o ON o.order_reference COLLATE utf8mb4_unicode_ci=l.order_reference WHERE l.id=? LIMIT 1');
        $stmt->execute([(int)$ledger['id']]);$row=$stmt->fetch(PDO::FETCH_ASSOC)?:[];
        $details=json_decode((string)($row['customer_details']??''),true)?:[];
        alJson(['success'=>true,'data'=>['order_reference'=>$row['order_reference']??$ref,'product_name'=>$row['product_name']??'Account','amount'=>(float)($row['amount']??0),'currency'=>$row['currency']??'NGN','status'=>$row['status']??$ledger['status'],'created_at'=>$row['created_at']??null,'submitted_at'=>$row['submitted_at']??null,'completed_at'=>$row['completed_at']??null,'customer_details'=>$details]]);
    }

    if ($action === 'my_orders' && $method === 'GET') {
        $user = getCurrentUser();
        if (!$user) alJson(['success'=>false,'error'=>'Please sign in to view your orders.'],401);
        $pdo = getDBConnection(); alRequireLedger($pdo);
        $stmt = $pdo->prepare(
            "SELECT l.order_reference,l.product_name,l.amount,l.currency,l.status,l.created_at,l.submitted_at,l.completed_at,
                    o.id AS order_id,o.payment_status,o.customer_details
             FROM accounts_logs_orders l LEFT JOIN orders o ON o.order_reference COLLATE utf8mb4_unicode_ci=l.order_reference
             WHERE l.user_id=? ORDER BY l.created_at DESC LIMIT 200"
        );
        $stmt->execute([(int)$user['id']]); $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $details = json_decode((string)($row['customer_details'] ?? ''), true);
            if (!is_array($details)) $details = [];
            $credentials = is_array($details['credentials'] ?? null) ? $details['credentials'] : [];
            $items = is_array($details['order_items'] ?? null) ? $details['order_items'] : [];
            if (!$credentials && $items) $credentials = lpCredentialsFromItems($items);
            $rows[] = [
                'id'=>(int)($row['order_id'] ?? 0),
                'order_reference'=>(string)$row['order_reference'],
                'product_name'=>(string)$row['product_name'],
                'category'=>'account_logs',
                'amount'=>(float)$row['amount'],
                'currency'=>(string)$row['currency'],
                'status'=>(string)$row['status'],
                'payment_status'=>(string)($row['payment_status'] ?? 'paid'),
                'customer_details'=>[
                    'fulfillment_status'=>(string)($details['fulfillment_status'] ?? $row['status']),
                    'payment_status'=>(string)($details['payment_status'] ?? ($row['payment_status'] ?? 'paid')),
                    'credentials'=>$credentials,
                    'order_items'=>$items
                ],
                'created_at'=>(string)$row['created_at'],
                'updated_at'=>(string)($row['completed_at'] ?? $row['submitted_at'] ?? $row['created_at'])
            ];
        }
        alJson(['success'=>true,'data'=>$rows]);
    }

    alJson(['success'=>false,'error'=>'Invalid Accounts & Logs action.'],400);
} catch (Throwable $e) {
    error_log('Accounts & Logs API error: '.$e->getMessage());
    alJson(['success'=>false,'error'=>'Accounts & Logs service is temporarily unavailable.'],500);
}
