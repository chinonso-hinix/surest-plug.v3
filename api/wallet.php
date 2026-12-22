<?php
/**
 * MySQL-backed manual wallet funding requests and admin review.
 */
require_once __DIR__ . '/../includes/auth.php';
header('Content-Type: application/json; charset=utf-8');

function walletJson(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}
function walletInput(): array {
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : $_POST;
}

try {
    $user = getCurrentUser();
    $action = strtolower(trim((string)($_GET['action'] ?? '')));
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!$user) walletJson(['success' => false, 'error' => 'Please sign in to access wallet funding.'], 401);
    $pdo = getDBConnection();

    if ($method === 'GET' && $action === 'balance') {
        $stmt = $pdo->prepare("SELECT id, full_name, email, role, balance, account_status, updated_at FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([(int)$user['id']]);
        $wallet = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$wallet) walletJson(['success' => false, 'error' => 'Wallet account could not be found.'], 404);
        $wallet['id'] = (int)$wallet['id'];
        $wallet['balance'] = (float)$wallet['balance'];
        walletJson(['success' => true, 'user' => $wallet]);
    }

    if ($method === 'GET' && $action === 'deposits') {
        $isAdminUser = ($user['role'] ?? '') === 'admin';
        $sql = "SELECT d.*, u.full_name, u.email FROM deposits d INNER JOIN users u ON u.id = d.user_id";
        if (!$isAdminUser) $sql .= " WHERE d.user_id = ?";
        $sql .= " ORDER BY d.created_at DESC LIMIT 500";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($isAdminUser ? [] : [(int)$user['id']]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int)$row['id'],
                'deposit_reference' => (string)$row['deposit_reference'],
                'user_id' => (int)$row['user_id'],
                'user_name' => (string)$row['full_name'],
                'user_email' => (string)$row['email'],
                'amount' => (float)$row['amount'],
                'payment_method' => (string)$row['payment_method'],
                'payment_reference' => (string)($row['payment_reference'] ?? ''),
                'proof_image' => !empty($row['proof_image']) ? 'receipt_uploaded' : null,
                'status' => (string)$row['status'],
                'admin_note' => $row['admin_note'],
                'reviewed_by' => $row['reviewed_by'] === null ? null : (int)$row['reviewed_by'],
                'created_at' => (string)$row['created_at'],
                'reviewed_at' => $row['reviewed_at']
            ];
        }
        walletJson(['success' => true, 'deposits' => $rows]);
    }

    if ($method === 'GET' && $action === 'proof') {
        $depositId = filter_var($_GET['deposit_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$depositId || $depositId < 1) walletJson(['success' => false, 'error' => 'A valid deposit ID is required.'], 400);
        $stmt = $pdo->prepare("SELECT user_id, proof_image FROM deposits WHERE id = ? LIMIT 1");
        $stmt->execute([$depositId]);
        $proofRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$proofRow || (($user['role'] ?? '') !== 'admin' && (int)$proofRow['user_id'] !== (int)$user['id'])) {
            walletJson(['success' => false, 'error' => 'Deposit receipt not found.'], 404);
        }
        walletJson(['success' => true, 'proof_image' => $proofRow['proof_image']]);
    }

    if ($method === 'GET' && $action === 'transactions') {
        $isAdminUser = ($user['role'] ?? '') === 'admin';
        $sql = "SELECT t.id, t.user_id, u.full_name, u.email, t.type, t.amount,
                       t.balance_before, t.balance_after, t.reference, t.description, t.created_at,
                       CASE
                         WHEN EXISTS (SELECT 1 FROM deposits d WHERE d.deposit_reference = t.reference AND d.status = 'pending') THEN 'pending'
                         WHEN EXISTS (SELECT 1 FROM deposits d WHERE d.deposit_reference = t.reference AND d.status = 'rejected') THEN 'rejected'
                         WHEN EXISTS (SELECT 1 FROM accounts_logs_orders l WHERE l.debit_transaction_reference = t.reference AND l.status IN ('failed','refunded','refund_pending')) THEN 'failed'
                         WHEN EXISTS (SELECT 1 FROM accounts_logs_orders l WHERE l.debit_transaction_reference = t.reference AND l.status <> 'completed') THEN 'pending'
                         ELSE 'successful'
                       END AS transaction_status
                FROM transactions t
                INNER JOIN users u ON u.id = t.user_id";
        if (!$isAdminUser) $sql .= " WHERE t.user_id = ?";
        $sql .= " ORDER BY t.created_at DESC, t.id DESC LIMIT 1000";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($isAdminUser ? [] : [(int)$user['id']]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int)$row['id'], 'user_id' => (int)$row['user_id'],
                'user_name' => (string)$row['full_name'], 'user_email' => (string)$row['email'],
                'type' => (string)$row['type'], 'amount' => (float)$row['amount'], 'currency' => 'NGN',
                'balance_before' => (float)$row['balance_before'], 'balance_after' => (float)$row['balance_after'],
                'reference' => (string)$row['reference'], 'description' => (string)$row['description'],
                'status' => (string)$row['transaction_status'], 'created_at' => (string)$row['created_at']
            ];
        }
        $todaySales = null;
        if ($isAdminUser) {
            $lagosZone = new DateTimeZone('Africa/Lagos');
            $lagosStart = (new DateTimeImmutable('now', $lagosZone))->setTime(0, 0, 0);
            $lagosEnd = $lagosStart->modify('+1 day');
            $salesSql = "SELECT COALESCE(SUM(sale_rows.amount), 0) FROM (
                            SELECT t.amount
                            FROM transactions t
                            WHERE t.created_at >= ? AND t.created_at < ?
                              AND t.type IN ('purchase','product_purchase','boosting_purchase','account_logs_purchase','international_number_purchase','custom_request_payment')
                              AND NOT EXISTS (SELECT 1 FROM deposits d WHERE d.deposit_reference = t.reference)
                              AND NOT EXISTS (SELECT 1 FROM accounts_logs_orders l WHERE l.debit_transaction_reference = t.reference AND l.status <> 'completed')
                              AND NOT EXISTS (SELECT 1 FROM accounts_logs_orders l WHERE l.refund_transaction_reference = t.reference)
                            UNION ALL
                            SELECT l.amount
                            FROM accounts_logs_orders l
                            WHERE l.status = 'completed' AND l.created_at >= ? AND l.created_at < ?
                              AND NOT EXISTS (SELECT 1 FROM transactions t WHERE t.reference = l.debit_transaction_reference)
                         ) AS sale_rows";
            $salesStmt = $pdo->prepare($salesSql);
            $salesStmt->execute([
                $lagosStart->format('Y-m-d H:i:s'), $lagosEnd->format('Y-m-d H:i:s'),
                $lagosStart->format('Y-m-d H:i:s'), $lagosEnd->format('Y-m-d H:i:s')
            ]);
            $todaySales = (float)$salesStmt->fetchColumn();
        }
        walletJson(['success' => true, 'transactions' => $rows, 'today_sales' => $todaySales]);
    }

    if ($method === 'POST' && $action === 'submit') {
        if (($user['account_status'] ?? '') !== 'active') walletJson(['success' => false, 'error' => 'Your account is not active.'], 403);
        $input = walletInput();
        $amount = filter_var($input['amount'] ?? null, FILTER_VALIDATE_FLOAT);
        $paymentMethod = trim((string)($input['payment_method'] ?? ''));
        $paymentReference = trim((string)($input['payment_reference'] ?? ''));
        $proof = (string)($input['proof_image'] ?? '');
        if ($amount === false || $amount < 1000 || $amount > 100000000) walletJson(['success' => false, 'error' => 'Minimum funding amount is ₦1,000.'], 400);
        if ($paymentMethod === '' || strlen($paymentMethod) > 50) walletJson(['success' => false, 'error' => 'Select a valid payment method.'], 400);
        if ($proof === '' || strlen($proof) > 8 * 1024 * 1024) walletJson(['success' => false, 'error' => 'A valid payment receipt is required (maximum 8 MB).'], 400);
        $reference = 'SP-DEP-' . strtoupper(bin2hex(random_bytes(5)));
        $pdo->beginTransaction();
        $walletStmt = $pdo->prepare("SELECT balance FROM users WHERE id = ? FOR UPDATE");
        $walletStmt->execute([(int)$user['id']]);
        $balance = (float)$walletStmt->fetchColumn();
        $stmt = $pdo->prepare(
            "INSERT INTO deposits (deposit_reference, user_id, amount, payment_method, payment_reference, proof_image, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, 'pending', NOW())"
        );
        $stmt->execute([$reference, (int)$user['id'], round($amount, 2), $paymentMethod, $paymentReference ?: null, $proof]);
        $depositId = (int)$pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO transactions (user_id, type, amount, balance_before, balance_after, reference, description, created_at)
             VALUES (?, 'deposit', ?, ?, ?, ?, ?, NOW())"
        )->execute([(int)$user['id'], round($amount, 2), $balance, $balance, $reference, 'Wallet deposit submitted via ' . $paymentMethod . ' (Pending verification)']);
        $pdo->prepare(
            "INSERT INTO notifications (user_id, title, message, type, reference_id, link_route, read_status, created_at)
             VALUES (?, 'Deposit Submitted', ?, 'deposit', ?, 'wallet', 0, NOW())"
        )->execute([(int)$user['id'], 'Your deposit request of ₦' . number_format($amount, 2) . ' is awaiting admin verification.', $depositId]);
        $adminNotice = $pdo->prepare(
            "INSERT INTO notifications (user_id, title, message, type, reference_id, link_route, read_status, created_at)
             SELECT id, 'New Deposit Awaiting Review', ?, 'deposit', ?, 'admin', 0, NOW() FROM users WHERE role = 'admin'"
        );
        $adminNotice->execute([$user['full_name'] . ' submitted a deposit of ₦' . number_format($amount, 2) . ' for review.', $depositId]);
        $pdo->commit();
        walletJson(['success' => true, 'deposit' => [
            'id' => $depositId, 'deposit_reference' => $reference, 'user_id' => (int)$user['id'],
            'user_name' => (string)$user['full_name'], 'user_email' => (string)$user['email'],
            'amount' => round($amount, 2), 'payment_method' => $paymentMethod,
            'payment_reference' => $paymentReference, 'proof_image' => $proof,
            'status' => 'pending', 'created_at' => date('Y-m-d H:i:s')
        ]], 201);
    }

    if ($method === 'POST' && in_array($action, ['approve', 'reject'], true)) {
        if (($user['role'] ?? '') !== 'admin') walletJson(['success' => false, 'error' => 'Administrator access required.'], 403);
        $input = walletInput();
        $depositId = filter_var($input['deposit_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$depositId || $depositId < 1) walletJson(['success' => false, 'error' => 'A valid deposit ID is required.'], 400);
        $pdo->beginTransaction();
        $depositStmt = $pdo->prepare("SELECT * FROM deposits WHERE id = ? FOR UPDATE");
        $depositStmt->execute([$depositId]);
        $deposit = $depositStmt->fetch(PDO::FETCH_ASSOC);
        if (!$deposit || $deposit['status'] !== 'pending') {
            $pdo->rollBack();
            walletJson(['success' => false, 'error' => !$deposit ? 'Deposit not found.' : 'Deposit has already been processed.'], 409);
        }
        $note = trim((string)($input['note'] ?? ''));
        if ($action === 'approve') {
            $walletStmt = $pdo->prepare("SELECT id, balance FROM users WHERE id = ? FOR UPDATE");
            $walletStmt->execute([(int)$deposit['user_id']]);
            $wallet = $walletStmt->fetch(PDO::FETCH_ASSOC);
            if (!$wallet) throw new RuntimeException('Wallet owner not found.');
            $amount = (float)$deposit['amount'];
            if ($amount < 1000) throw new RuntimeException('Deposit amount is below the ₦1,000 minimum.');
            $before = (float)$wallet['balance'];
            $after = round($before + $amount, 2);
            $pdo->prepare("UPDATE users SET balance = ?, updated_at = NOW() WHERE id = ?")->execute([$after, (int)$deposit['user_id']]);
            $updateTx = $pdo->prepare(
                "UPDATE transactions SET balance_before = ?, balance_after = ?, description = ?
                 WHERE user_id = ? AND reference = ? AND type = 'deposit'"
            );
            $updateTx->execute([$before, $after, 'Wallet deposit approved (' . $deposit['payment_method'] . ')', (int)$deposit['user_id'], $deposit['deposit_reference']]);
            if ($updateTx->rowCount() === 0) {
                $pdo->prepare(
                    "INSERT INTO transactions (user_id, type, amount, balance_before, balance_after, reference, description, created_at)
                     VALUES (?, 'deposit', ?, ?, ?, ?, ?, NOW())"
                )->execute([(int)$deposit['user_id'], $amount, $before, $after, $deposit['deposit_reference'], 'Wallet deposit approved (' . $deposit['payment_method'] . ')']);
            }
            $pdo->prepare("UPDATE deposits SET status = 'approved', admin_note = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
                ->execute([$note ?: null, (int)$user['id'], $depositId]);
            $message = 'Your deposit of ₦' . number_format($amount, 2) . ' has been verified and credited to your wallet.';
            $title = 'Deposit Approved';
        } else {
            $reason = $note ?: 'Payment receipt could not be verified.';
            $pdo->prepare("UPDATE deposits SET status = 'rejected', admin_note = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
                ->execute([$reason, (int)$user['id'], $depositId]);
            $pdo->prepare("UPDATE transactions SET description = ? WHERE user_id = ? AND reference = ? AND type = 'deposit'")
                ->execute(['Wallet deposit declined: ' . $reason, (int)$deposit['user_id'], $deposit['deposit_reference']]);
            $message = 'Your deposit request was declined. Reason: ' . $reason;
            $title = 'Deposit Declined';
        }
        $pdo->prepare(
            "INSERT INTO notifications (user_id, title, message, type, reference_id, link_route, read_status, created_at)
             VALUES (?, ?, ?, 'deposit', ?, 'wallet', 0, NOW())"
        )->execute([(int)$deposit['user_id'], $title, $message, $depositId]);
        $updatedUser = null;
        if ($action === 'approve') {
            $updatedUserStmt = $pdo->prepare("SELECT id, full_name, email, role, balance, account_status, updated_at FROM users WHERE id = ? LIMIT 1");
            $updatedUserStmt->execute([(int)$deposit['user_id']]);
            $updatedUser = $updatedUserStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$updatedUser) throw new RuntimeException('Updated wallet owner could not be reloaded.');
            $updatedUser['id'] = (int)$updatedUser['id'];
            $updatedUser['balance'] = (float)$updatedUser['balance'];
        }
        $pdo->commit();
        walletJson([
            'success' => true,
            'message' => $action === 'approve' ? 'Deposit approved and wallet credited.' : 'Deposit rejected.',
            'user' => $updatedUser
        ]);
    }

    walletJson(['success' => false, 'error' => 'Unknown wallet action.'], 404);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Wallet API error: ' . $e->getMessage());
    walletJson(['success' => false, 'error' => 'Wallet request could not be completed. Please try again.'], 500);
}
