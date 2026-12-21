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
                'proof_image' => $row['proof_image'],
                'status' => (string)$row['status'],
                'admin_note' => $row['admin_note'],
                'reviewed_by' => $row['reviewed_by'] === null ? null : (int)$row['reviewed_by'],
                'created_at' => (string)$row['created_at'],
                'reviewed_at' => $row['reviewed_at']
            ];
        }
        walletJson(['success' => true, 'deposits' => $rows]);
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
        $stmt = $pdo->prepare(
            "INSERT INTO deposits (deposit_reference, user_id, amount, payment_method, payment_reference, proof_image, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, 'pending', NOW())"
        );
        $stmt->execute([$reference, (int)$user['id'], round($amount, 2), $paymentMethod, $paymentReference ?: null, $proof]);
        $depositId = (int)$pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO notifications (user_id, title, message, type, reference_id, link_route, read_status, created_at)
             VALUES (?, 'Deposit Submitted', ?, 'deposit', ?, 'wallet', 0, NOW())"
        )->execute([(int)$user['id'], 'Your deposit request of ₦' . number_format($amount, 2) . ' is awaiting admin verification.', $depositId]);
        $adminNotice = $pdo->prepare(
            "INSERT INTO notifications (user_id, title, message, type, reference_id, link_route, read_status, created_at)
             SELECT id, 'New Deposit Awaiting Review', ?, 'deposit', ?, 'admin', 0, NOW() FROM users WHERE role = 'admin'"
        );
        $adminNotice->execute([$user['full_name'] . ' submitted a deposit of ₦' . number_format($amount, 2) . ' for review.', $depositId]);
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
            $pdo->prepare(
                "INSERT INTO transactions (user_id, type, amount, balance_before, balance_after, reference, description, created_at)
                 VALUES (?, 'deposit', ?, ?, ?, ?, ?, NOW())"
            )->execute([(int)$deposit['user_id'], $amount, $before, $after, $deposit['deposit_reference'], 'Wallet deposit approved (' . $deposit['payment_method'] . ')']);
            $pdo->prepare("UPDATE deposits SET status = 'approved', admin_note = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
                ->execute([$note ?: null, (int)$user['id'], $depositId]);
            $message = 'Your deposit of ₦' . number_format($amount, 2) . ' has been verified and credited to your wallet.';
            $title = 'Deposit Approved';
        } else {
            $reason = $note ?: 'Payment receipt could not be verified.';
            $pdo->prepare("UPDATE deposits SET status = 'rejected', admin_note = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
                ->execute([$reason, (int)$user['id'], $depositId]);
            $message = 'Your deposit request was declined. Reason: ' . $reason;
            $title = 'Deposit Declined';
        }
        $pdo->prepare(
            "INSERT INTO notifications (user_id, title, message, type, reference_id, link_route, read_status, created_at)
             VALUES (?, ?, ?, 'deposit', ?, 'wallet', 0, NOW())"
        )->execute([(int)$deposit['user_id'], $title, $message, $depositId]);
        $pdo->commit();
        walletJson(['success' => true, 'message' => $action === 'approve' ? 'Deposit approved and wallet credited.' : 'Deposit rejected.']);
    }

    walletJson(['success' => false, 'error' => 'Unknown wallet action.'], 404);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Wallet API error: ' . $e->getMessage());
    walletJson(['success' => false, 'error' => 'Wallet request could not be completed. Please try again.'], 500);
}
