<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/logspoll_helpers.php';

$host = getenv('MYSQL_HOST') ?: '127.0.0.1';
$db = getenv('MYSQL_DATABASE') ?: 'surestplug_test';
$user = getenv('MYSQL_USER') ?: 'root';
$pass = getenv('MYSQL_PASSWORD') ?: 'root';
$dsn = "mysql:host={$host};dbname={$db};charset=utf8mb4";
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$pdo = new PDO($dsn, $user, $pass, $options);

function assertSameValue($expected, $actual, string $message): void {
    if ($expected !== $actual) {
        fwrite(STDERR, $message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

// Both documented Accounts & Logs suppliers return credentials under "items".
$xclusiveResponse = lpNormalizeProviderResponse([
    'data' => ['order_id' => 'xclusive-order-100', 'status' => 'completed',
        'items' => [['details' => ['email' => 'xclusive@example.test', 'password' => 'x-pass']]]]
]);
assertSameValue('xclusive-order-100', $xclusiveResponse['order_id'] ?? null, 'Xclusive order IDs must normalize.');
assertSameValue('completed', $xclusiveResponse['fulfillment_status'] ?? null, 'Xclusive completion status must normalize.');
assertSameValue('paid', $xclusiveResponse['payment_status'] ?? null, 'Completed supplier orders must normalize as paid.');
assertSameValue('xclusive@example.test', lpCredentialsFromItems($xclusiveResponse['order_items'] ?? [])['email'] ?? null, 'Xclusive item details must reach the common credential parser.');

$logsPanelResponse = lpNormalizeProviderResponse([
    'order' => ['id' => 'logspanel-order-200', 'status' => 'processing',
        'items' => [['credentials' => ['username' => 'panel-user', 'password' => 'panel-pass']]]]
]);
assertSameValue('logspanel-order-200', $logsPanelResponse['order_id'] ?? null, 'LogsPanel order IDs must normalize.');
assertSameValue('processing', $logsPanelResponse['fulfillment_status'] ?? null, 'LogsPanel processing status must normalize.');
assertSameValue('pending', $logsPanelResponse['payment_status'] ?? null, 'Non-completed supplier orders must not be marked paid.');
assertSameValue('panel-user', lpCredentialsFromItems($logsPanelResponse['order_items'] ?? [])['username'] ?? null, 'LogsPanel credentials must reach the common credential parser.');


$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
$pdo->exec('DROP TABLE IF EXISTS accounts_logs_orders');
$pdo->exec('DROP TABLE IF EXISTS transactions');
$pdo->exec('DROP TABLE IF EXISTS orders');
$pdo->exec('DROP TABLE IF EXISTS users');
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

$pdo->exec("CREATE TABLE users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    balance DECIMAL(15,2) NOT NULL DEFAULT 0,
    account_status VARCHAR(30) NOT NULL DEFAULT 'active',
    updated_at DATETIME NULL
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE transactions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    type ENUM('deposit','purchase','refund','admin_credit','admin_debit','referral_reward') NOT NULL,
    amount DECIMAL(15,2) NOT NULL,
    balance_before DECIMAL(15,2) NOT NULL,
    balance_after DECIMAL(15,2) NOT NULL,
    reference VARCHAR(60) NOT NULL,
    description VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (user_id),
    INDEX (reference)
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE orders (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_reference VARCHAR(50) NOT NULL UNIQUE,
    user_id INT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NULL,
    product_name VARCHAR(200) NOT NULL,
    category VARCHAR(50) NOT NULL,
    amount DECIMAL(15,2) NOT NULL,
    status ENUM('pending','processing','completed','cancelled','refunded') NOT NULL DEFAULT 'pending',
    payment_status ENUM('paid','unpaid','refunded') NOT NULL DEFAULT 'paid',
    customer_details LONGTEXT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB");

$migration = file_get_contents(__DIR__ . '/../migrations/20261221_accounts_logs_orders.sql');
if ($migration === false) throw new RuntimeException('Could not read Accounts & Logs migration.');
$pdo->exec($migration);

$pdo->prepare("INSERT INTO users (balance, account_status) VALUES (1000.00, 'active')")->execute();
$userId = (int)$pdo->lastInsertId();

// Do not fork while the parent has an open PDO socket: child teardown can close
// the inherited descriptor and invalidate the parent's MySQL connection.
$pdo = null;
// Two independent requests with the same idempotency key must reserve and debit only once.
if (!function_exists('pcntl_fork')) throw new RuntimeException('pcntl is required for concurrent ledger integration tests.');
$reserveWorkers = [];
for ($i = 0; $i < 2; $i++) {
    $pid = pcntl_fork();
    if ($pid === -1) throw new RuntimeException('Could not fork reservation worker.');
    if ($pid === 0) {
        try {
            $workerPdo = new PDO($dsn, $user, $pass, $options);
            $result = lpReserveOrder($workerPdo, $userId, 'reserve-test-key-0001', 'product-1', 'Test account', 200.00, 100.00);
            exit(isset($result['error']) ? 2 : 0);
        } catch (Throwable $e) {
            fwrite(STDERR, $e->getMessage() . "\\n");
            exit(3);
        }
    }
    $reserveWorkers[] = $pid;
}
foreach ($reserveWorkers as $pid) {
    pcntl_waitpid($pid, $status);
    assertSameValue(0, pcntl_wexitstatus($status), 'Concurrent reservation worker failed.');
}
$pdo = new PDO($dsn, $user, $pass, $options);
assertSameValue('800.00', (string)$pdo->query("SELECT balance FROM users WHERE id={$userId}")->fetchColumn(), 'Concurrent duplicate reservations must debit the wallet once.');
assertSameValue(1, (int)$pdo->query("SELECT COUNT(*) FROM accounts_logs_orders WHERE user_id={$userId} AND idempotency_key='reserve-test-key-0001'")->fetchColumn(), 'A single idempotency key must create one ledger row.');
assertSameValue(1, (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE user_id={$userId} AND type='purchase'")->fetchColumn(), 'A single idempotency key must create one purchase transaction.');
assertSameValue(1, (int)$pdo->query("SELECT COUNT(*) FROM orders o INNER JOIN accounts_logs_orders a ON o.order_reference COLLATE utf8mb4_unicode_ci = a.order_reference WHERE a.user_id={$userId}")->fetchColumn(), 'A single idempotency key must create one order-history row.');
$refundLedgerId = (int)$pdo->query("SELECT id FROM accounts_logs_orders WHERE user_id={$userId} AND idempotency_key='reserve-test-key-0001'")->fetchColumn();

// Again close the parent connection before forking concurrent refund workers.
$pdo = null;
// Run two independent refund attempts concurrently against the same reservation.
if (!function_exists('pcntl_fork')) throw new RuntimeException('pcntl is required for the concurrent refund integration test.');
$children = [];
for ($i = 0; $i < 2; $i++) {
    $pid = pcntl_fork();
    if ($pid === -1) throw new RuntimeException('Could not fork refund worker.');
    if ($pid === 0) {
        try {
            $workerPdo = new PDO($dsn, $user, $pass, $options);
            $ok = lpRefundReservation($workerPdo, $refundLedgerId, 'Integration test rejection');
            exit($ok ? 0 : 2);
        } catch (Throwable $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
            exit(3);
        }
    }
    $children[] = $pid;
}
foreach ($children as $pid) {
    pcntl_waitpid($pid, $status);
    assertSameValue(0, pcntl_wexitstatus($status), 'Concurrent refund worker failed.');
}
$pdo = new PDO($dsn, $user, $pass, $options);
assertSameValue('1000.00', (string)$pdo->query("SELECT balance FROM users WHERE id={$userId}")->fetchColumn(), 'Concurrent refunds must credit the wallet exactly once.');
assertSameValue(1, (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE user_id={$userId} AND type='refund'")->fetchColumn(), 'Exactly one refund transaction must exist.');
assertSameValue('refunded', (string)$pdo->query("SELECT status FROM accounts_logs_orders WHERE id={$refundLedgerId}")->fetchColumn(), 'Ledger must finish refunded.');
$refundOrderStmt = $pdo->prepare("SELECT o.status FROM orders o JOIN accounts_logs_orders a ON a.order_reference = o.order_reference COLLATE utf8mb4_unicode_ci WHERE a.id = ?");
$refundOrderStmt->execute([$refundLedgerId]);
assertSameValue('refunded', (string)$refundOrderStmt->fetchColumn(), 'Customer order history must show refunded.');
assertSameValue(true, lpRefundReservation($pdo, $refundLedgerId, 'Repeated refund check'), 'A repeated refund must be idempotently successful.');
$duplicateAfterRefund = lpReserveOrder($pdo, $userId, 'reserve-test-key-0001', 'product-1', 'Test account', 200.00, 100.00);
assertSameValue(true, $duplicateAfterRefund['duplicate'] ?? false, 'Reusing a refunded order idempotency key must not create a fresh debit.');
assertSameValue('1000.00', (string)$pdo->query("SELECT balance FROM users WHERE id={$userId}")->fetchColumn(), 'Repeated refund or duplicate retry must not change the wallet again.');

// A delayed processing response must not downgrade a completed order or erase its credentials.
$completedBody = [
    'order_id' => 'lp-order-completed',
    'fulfillment_status' => 'completed',
    'payment_status' => 'paid',
    'order_items' => [['product_entitlements' => ['instructions' => 'login@example.test:secret']]]
];
$pdo->prepare("INSERT INTO orders (order_reference,user_id,product_name,category,amount,status,payment_status,customer_details) VALUES ('SP-AL-COMPLETE-TEST',?,'Completed account','accounts_logs',200.00,'completed','paid',?)")
    ->execute([$userId, json_encode(['credentials' => ['additional_info' => 'login@example.test:secret']])]);
$pdo->prepare(
    "INSERT INTO accounts_logs_orders (user_id,idempotency_key,order_reference,product_id,product_name,amount,supplier_cost,status,provider_order_id,provider_response)
     VALUES (?, 'complete-test-key-0001','SP-AL-COMPLETE-TEST','product-2','Completed account',200.00,100.00,'completed','lp-order-completed',?)"
)->execute([$userId, json_encode($completedBody)]);
$completedLedgerId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO users (balance, account_status) VALUES (0.00, 'active')")->execute();
$otherUserId = (int)$pdo->lastInsertId();
assertSameValue(null, lpFindOrderForViewer($pdo, 'SP-AL-COMPLETE-TEST', $otherUserId, false), 'A customer must not be able to look up another customer order.');
assertSameValue($completedLedgerId, (int)lpFindOrderForViewer($pdo, 'SP-AL-COMPLETE-TEST', $userId, false)['id'], 'The owner must be able to look up their own order.');
assertSameValue($completedLedgerId, (int)lpFindOrderForViewer($pdo, 'SP-AL-COMPLETE-TEST', $otherUserId, true)['id'], 'An admin must be able to inspect an order.');
$stale = ['order_id' => 'lp-order-completed', 'fulfillment_status' => 'processing', 'payment_status' => 'paid'];
$result = lpPersistProviderResult($pdo, ['id' => $completedLedgerId, 'product_id' => 'product-2', 'order_reference' => 'SP-AL-COMPLETE-TEST'], $stale);
assertSameValue('completed', $result['status'], 'A stale supplier response must not downgrade completed ledger status.');
assertSameValue('completed', (string)$pdo->query("SELECT status FROM orders WHERE order_reference='SP-AL-COMPLETE-TEST'")->fetchColumn(), 'A stale supplier response must not downgrade order history.');
$storedDetails = json_decode((string)$pdo->query("SELECT customer_details FROM orders WHERE order_reference='SP-AL-COMPLETE-TEST'")->fetchColumn(), true);
assertSameValue('login@example.test:secret', $storedDetails['credentials']['additional_info'] ?? null, 'Previously delivered credentials must remain intact.');
assertSameValue(false, lpRefundReservation($pdo, $completedLedgerId, 'Must not refund a supplier-accepted order'), 'A supplier-accepted order must never be refunded by the reservation refund helper.');
assertSameValue('1000.00', (string)$pdo->query("SELECT balance FROM users WHERE id={$userId}")->fetchColumn(), 'A provider-accepted order must not trigger a wallet refund.');

// Pending supplier responses must not expose entitlements through customer order details.
$pendingBody = ['order_id' => 'lp-order-pending', 'fulfillment_status' => 'processing', 'payment_status' => 'paid',
    'order_items' => [['product_entitlements' => ['instructions' => 'pending-secret']]]];
$pdo->prepare("INSERT INTO orders (order_reference,user_id,product_name,category,amount,status,payment_status) VALUES ('SP-AL-PENDING-TEST',?,'Pending account','accounts_logs',200.00,'processing','paid')")->execute([$userId]);
$pdo->prepare(
    "INSERT INTO accounts_logs_orders (user_id,idempotency_key,order_reference,product_id,product_name,amount,supplier_cost,status)
     VALUES (?, 'pending-test-key-0001','SP-AL-PENDING-TEST','product-3','Pending account',200.00,100.00,'reserved')"
)->execute([$userId]);
$pendingLedgerId = (int)$pdo->lastInsertId();
$pendingResult = lpPersistProviderResult($pdo, ['id' => $pendingLedgerId, 'product_id' => 'product-3', 'order_reference' => 'SP-AL-PENDING-TEST'], $pendingBody);
assertSameValue('processing', $pendingResult['status'], 'Pending supplier response should remain processing.');
assertSameValue(false, array_key_exists('order_items', $pendingResult), 'Pending response must not return order items.');
$pendingDetails = json_decode((string)$pdo->query("SELECT customer_details FROM orders WHERE order_reference='SP-AL-PENDING-TEST'")->fetchColumn(), true);
assertSameValue(false, array_key_exists('credentials', $pendingDetails), 'Pending credentials must not appear in customer order details.');
assertSameValue(false, array_key_exists('order_items', $pendingDetails), 'Pending order items must not appear in customer order details.');

// The same ledger must retain which Accounts & Logs supplier served an order.
$pdo->prepare("UPDATE users SET balance = 1000.00 WHERE id = ?")->execute([$otherUserId]);
$providerReservation = lpReserveOrder($pdo, $otherUserId, 'provider-test-key-0001', 'xclusive:product-9', 'Provider-routed account', 200.00, 100.00, 'xclusive');
$providerLedger = $pdo->prepare("SELECT request_payload FROM accounts_logs_orders WHERE order_reference = ?");
$providerLedger->execute([$providerReservation['order_reference']]);
$providerPayload = json_decode((string)$providerLedger->fetchColumn(), true);
assertSameValue('xclusive', $providerPayload['provider'] ?? null, 'The durable retry payload must retain the selected supplier.');
$providerOrder = $pdo->prepare("SELECT customer_details FROM orders WHERE order_reference = ?");
$providerOrder->execute([$providerReservation['order_reference']]);
$providerDetails = json_decode((string)$providerOrder->fetchColumn(), true);
assertSameValue('xclusive', $providerDetails['supplier'] ?? null, 'Order history must retain the supplier internally for routing.');
assertSameValue(true, lpRefundReservation($pdo, (int)$providerReservation['ledger_id'], 'Provider routing test cleanup'), 'Provider-routed reservations must retain the standard exactly-once refund path.');

echo "Accounts & Logs ledger integration tests passed: concurrent reservation/debit, concurrent exactly-once refund, idempotent retry, owner/admin authorization, monotonic completion, and pending credential privacy.\n";
