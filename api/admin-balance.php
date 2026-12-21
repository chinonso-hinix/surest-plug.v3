<?php
/**
 * Authoritative admin wallet credit/debit endpoint.
 * All balance changes are committed to MySQL in one transaction.
 */
require_once __DIR__ . '/../includes/auth.php';
header('Content-Type: application/json; charset=utf-8');

function adminBalanceJson(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        adminBalanceJson(['success' => false, 'error' => 'Method not allowed.'], 405);
    }
    $admin = getCurrentUser();
    if (!$admin || ($admin['role'] ?? '') !== 'admin') {
        adminBalanceJson(['success' => false, 'error' => 'Administrator access is required.'], 403);
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) $input = $_POST;

    $userId = filter_var($input['user_id'] ?? null, FILTER_VALIDATE_INT);
    $amount = filter_var($input['amount'] ?? null, FILTER_VALIDATE_FLOAT);
    $type = strtolower(trim((string)($input['type'] ?? '')));
    $reason = trim((string)($input['reason'] ?? ''));

    if (!$userId || $userId < 1 || $amount === false || !is_finite((float)$amount) || $amount <= 0 || $amount > 100000000) {
        adminBalanceJson(['success' => false, 'error' => 'Enter a valid user and amount.'], 400);
    }
    if (!in_array($type, ['credit', 'debit'], true)) {
        adminBalanceJson(['success' => false, 'error' => 'Select credit or debit.'], 400);
    }
    if ($reason === '' || strlen($reason) > 500) {
        adminBalanceJson(['success' => false, 'error' => 'A reason of up to 500 characters is required.'], 400);
    }

    $pdo = getDBConnection();
    $pdo->beginTransaction();

    $userStmt = $pdo->prepare("SELECT id, full_name, email, role, balance, account_status FROM users WHERE id = ? FOR UPDATE");
    $userStmt->execute([(int)$userId]);
    $target = $userStmt->fetch(PDO::FETCH_ASSOC);
    if (!$target) {
        $pdo->rollBack();
        adminBalanceJson(['success' => false, 'error' => 'User account not found.'], 404);
    }

    $before = round((float)$target['balance'], 2);
    $amount = round((float)$amount, 2);
    $after = $type === 'credit' ? round($before + $amount, 2) : round($before - $amount, 2);
    if ($type === 'debit' && $after < 0) {
        $pdo->rollBack();
        adminBalanceJson(['success' => false, 'error' => 'Insufficient wallet balance for this debit.'], 400);
    }

    $update = $pdo->prepare("UPDATE users SET balance = ?, updated_at = NOW() WHERE id = ?");
    $update->execute([$after, (int)$userId]);

    $reference = 'ADM-' . strtoupper(bin2hex(random_bytes(8)));
    $txType = $type === 'credit' ? 'admin_credit' : 'admin_debit';
    $description = ($type === 'credit' ? 'Admin wallet credit: ' : 'Admin wallet debit: ') . $reason;
    $tx = $pdo->prepare(
        "INSERT INTO transactions (user_id, type, amount, balance_before, balance_after, reference, description, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())"
    );
    $tx->execute([(int)$userId, $txType, $amount, $before, $after, $reference, $description]);
    $transactionId = (int)$pdo->lastInsertId();

    $notification = $pdo->prepare(
        "INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, 'system')"
    );
    $notification->execute([
        (int)$userId,
        $type === 'credit' ? 'Wallet credited' : 'Wallet debited',
        'Your wallet was ' . $type . 'ed by ₦' . number_format($amount, 2) . '. Reason: ' . $reason
    ]);

    $pdo->commit();

    $target['balance'] = $after;
    $target['id'] = (int)$target['id'];
    $transaction = [
        'id' => $transactionId,
        'user_id' => (int)$userId,
        'type' => $txType,
        'amount' => $amount,
        'currency' => 'NGN',
        'balance_before' => $before,
        'balance_after' => $after,
        'reference' => $reference,
        'description' => $description,
        'status' => 'successful',
        'created_at' => date('Y-m-d H:i:s')
    ];
    adminBalanceJson(['success' => true, 'user' => $target, 'transaction' => $transaction]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Admin wallet adjustment failed: ' . $e->getMessage());
    adminBalanceJson(['success' => false, 'error' => 'Wallet adjustment failed. No balance change was confirmed.'], 500);
}
