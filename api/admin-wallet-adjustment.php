<?php
/**
 * Secure admin wallet adjustment.
 * MySQL is the source of truth; never credit/debit from the browser cache.
 */
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['success' => false, 'error' => 'Method not allowed.'], 405);
}

try {
    $admin = getCurrentUser();
    if (!$admin || ($admin['role'] ?? '') !== 'admin') {
        jsonResponse(['success' => false, 'error' => 'Administrator access required.'], 403);
    }

    // Reject cross-origin browser requests when an Origin header is present.
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '') {
        $originHost = parse_url($origin, PHP_URL_HOST);
        $requestHost = $_SERVER['HTTP_HOST'] ?? '';
        if (!$originHost || strcasecmp($originHost, preg_replace('/:\\d+$/', '', $requestHost)) !== 0) {
            jsonResponse(['success' => false, 'error' => 'Invalid request origin.'], 403);
        }
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        jsonResponse(['success' => false, 'error' => 'Invalid request body.'], 400);
    }

    $userId = filter_var($input['userId'] ?? null, FILTER_VALIDATE_INT);
    $amount = filter_var($input['amount'] ?? null, FILTER_VALIDATE_FLOAT);
    $type = strtolower(trim((string)($input['type'] ?? '')));
    $reason = trim((string)($input['reason'] ?? ''));

    if (!$userId || $userId < 1 || $amount === false || !is_finite((float)$amount) || $amount <= 0 || $amount > 1000000000) {
        jsonResponse(['success' => false, 'error' => 'Enter a valid user and adjustment amount.'], 400);
    }
    if (!in_array($type, ['credit', 'debit'], true)) {
        jsonResponse(['success' => false, 'error' => 'Adjustment type must be credit or debit.'], 400);
    }
    if ($reason === '' || mb_strlen($reason) > 180) {
        jsonResponse(['success' => false, 'error' => 'Provide a reason of no more than 180 characters.'], 400);
    }

    $amount = round((float)$amount, 2);
    if ($amount <= 0) {
        jsonResponse(['success' => false, 'error' => 'Adjustment amount must be at least ₦0.01.'], 400);
    }

    $pdo = getDBConnection();
    $pdo->beginTransaction();

    $userStmt = $pdo->prepare('SELECT id, full_name, email, balance, role, account_status FROM users WHERE id = ? FOR UPDATE');
    $userStmt->execute([$userId]);
    $user = $userStmt->fetch();

    if (!$user) {
        $pdo->rollBack();
        jsonResponse(['success' => false, 'error' => 'User account not found.'], 404);
    }
    if (($user['account_status'] ?? '') !== 'active') {
        $pdo->rollBack();
        jsonResponse(['success' => false, 'error' => 'Cannot adjust a suspended account.'], 400);
    }

    $before = round((float)$user['balance'], 2);
    if ($type === 'debit' && $before < $amount) {
        $pdo->rollBack();
        jsonResponse(['success' => false, 'error' => 'Insufficient wallet balance for this debit.'], 400);
    }

    $after = round($type === 'credit' ? $before + $amount : $before - $amount, 2);
    $transactionType = $type === 'credit' ? 'admin_credit' : 'admin_debit';
    $reference = generateReference('SP-ADM');
    $description = substr($reason . ' (admin #' . (int)$admin['id'] . ')', 0, 255);

    $update = $pdo->prepare('UPDATE users SET balance = ?, updated_at = NOW() WHERE id = ?');
    $update->execute([number_format($after, 2, '.', ''), $userId]);

    $tx = $pdo->prepare('INSERT INTO transactions (user_id, type, amount, balance_before, balance_after, reference, description) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $tx->execute([$userId, $transactionType, number_format($amount, 2, '.', ''), number_format($before, 2, '.', ''), number_format($after, 2, '.', ''), $reference, $description]);
    $transactionId = (int)$pdo->lastInsertId();

    $notice = $pdo->prepare('INSERT INTO notifications (user_id, title, message, type, reference_id, link_route) VALUES (?, ?, ?, \'wallet\', ?, \'dashboard\')');
    $notice->execute([
        $userId,
        $type === 'credit' ? 'Wallet credited' : 'Wallet debited',
        ($type === 'credit' ? 'Your wallet was credited with ' : 'Your wallet was debited by ') . '₦' . number_format($amount, 2) . '. Reason: ' . $reason,
        $reference
    ]);

    $pdo->commit();

    jsonResponse([
        'success' => true,
        'user' => [
            'id' => (int)$user['id'],
            'full_name' => $user['full_name'],
            'email' => $user['email'],
            'balance' => $after
        ],
        'transaction' => [
            'id' => $transactionId,
            'user_id' => (int)$userId,
            'type' => $transactionType,
            'amount' => $amount,
            'balance_before' => $before,
            'balance_after' => $after,
            'reference' => $reference,
            'description' => $description,
            'status' => 'successful',
            'created_at' => date('c')
        ]
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Admin wallet adjustment error: ' . $e->getMessage());
    jsonResponse(['success' => false, 'error' => 'Wallet adjustment failed. No change was confirmed.'], 500);
}
