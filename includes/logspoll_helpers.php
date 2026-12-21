<?php
/** Shared LogsPoll ledger helpers; included by the API and exercised by DB integration tests. */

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
    $providerId = trim((string)($data['order_id'] ?? $data['id'] ?? ''));
    $fulfillment = strtolower(trim((string)($data['fulfillment_status'] ?? '')));
    $payment = strtolower(trim((string)($data['payment_status'] ?? '')));
    $mapped = lpLedgerStatus($fulfillment);
    if ($payment === 'failed' || $payment === 'unpaid' || $payment === 'rejected') $mapped = 'unknown';
    if ($providerId === '') $mapped = 'unknown';

    $pdo->beginTransaction();
    try {
        // Serialize status updates and never let a delayed supplier response downgrade
        // a completed order or overwrite the credentials already persisted for it.
        $currentStmt = $pdo->prepare(
            "SELECT status, provider_order_id, provider_response FROM accounts_logs_orders WHERE id = ? FOR UPDATE"
        );
        $currentStmt->execute([(int)$ledger['id']]);
        $current = $currentStmt->fetch(PDO::FETCH_ASSOC);
        if (!$current) throw new RuntimeException('LogsPoll order ledger record was not found.');
        if ($current['status'] === 'completed' && $mapped !== 'completed') {
            $providerId = trim((string)($current['provider_order_id'] ?? $providerId));
            $savedBody = json_decode((string)($current['provider_response'] ?? ''), true);
            if (is_array($savedBody)) {
                $providerBody = $savedBody;
                $data = lpOrderData($savedBody);
                $fulfillment = strtolower(trim((string)($data['fulfillment_status'] ?? 'completed')));
                $payment = strtolower(trim((string)($data['payment_status'] ?? '')));
            } else {
                $fulfillment = 'completed';
            }
            $mapped = 'completed';
        }
        if ($providerId === '') $providerId = trim((string)($current['provider_order_id'] ?? ''));
        $orderItems = is_array($data['order_items'] ?? null) ? $data['order_items'] : [];
        $details = [
            'supplier' => 'logspoll',
            'product_id' => $ledger['product_id'],
            'logspoll_order_id' => $providerId,
            'fulfillment_status' => $fulfillment,
            'payment_status' => $payment
        ];
        // Entitlements are returned only after completed fulfillment.
        if ($mapped === 'completed') {
            $details['order_items'] = $orderItems;
            $credentials = lpCredentialsFromItems($orderItems);
            if ($credentials) $details['credentials'] = $credentials;
        }
        $storedResponse = json_encode($providerBody, JSON_UNESCAPED_SLASHES);
        $pdo->prepare(
            "UPDATE accounts_logs_orders SET provider_order_id = COALESCE(NULLIF(?, ''), provider_order_id),
             status = ?, provider_response = ?, submitted_at = COALESCE(submitted_at, NOW()),
             completed_at = CASE WHEN ? = 'completed' THEN COALESCE(completed_at, NOW()) ELSE completed_at END,
             updated_at = NOW() WHERE id = ?"
        )->execute([$providerId, $mapped, $storedResponse, $mapped, (int)$ledger['id']]);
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
