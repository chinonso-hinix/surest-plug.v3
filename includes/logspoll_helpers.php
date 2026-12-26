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
/**
 * Normalize the documented Xclusive Plugs / LogsPanel Logs order shape into
 * the shared ledger shape. Keep the raw supplier response untouched elsewhere.
 */
function lpNormalizeProviderResponse(array $body): array {
    $data = lpOrderData($body);
    if (!isset($data['order_id']) && isset($data['id']) && is_scalar($data['id'])) {
        $data['order_id'] = (string)$data['id'];
    }
    if (!isset($data['fulfillment_status'])) {
        $status = strtolower(trim((string)($data['status'] ?? '')));
        if ($status !== '') $data['fulfillment_status'] = $status;
    }
    if (!isset($data['payment_status'])) {
        $status = strtolower(trim((string)($data['fulfillment_status'] ?? '')));
        if (in_array($status, ['completed', 'complete', 'delivered', 'fulfilled'], true)) {
            $data['payment_status'] = 'paid';
        } elseif ($status !== '') {
            $data['payment_status'] = 'pending';
        }
    }
    if (!isset($data['order_items']) && isset($data['items']) && is_array($data['items'])) {
        $data['order_items'] = array_map(static function ($item) {
            if (!is_array($item)) return ['product_entitlements' => $item];
            if (isset($item['details']) && !isset($item['product_entitlements'])) {
                $item['product_entitlements'] = $item['details'];
            } elseif (isset($item['credentials']) && !isset($item['product_entitlements'])) {
                $item['product_entitlements'] = $item['credentials'];
            }
            return $item;
        }, $data['items']);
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
    $credentials = [];
    $instructions = [];
    $aliases = [
        'username' => ['username', 'user_name', 'login', 'account_username', 'login_username', 'handle'],
        'password' => ['password', 'account_password', 'login_password'],
        'email' => ['email', 'account_email', 'login_email'],
        'phone_number' => ['phone_number', 'phone', 'mobile', 'account_phone'],
        'two_factor' => ['two_factor', 'two_factor_code', '2fa', '2fa_code', 'authenticator', 'two_factor_secret', '2fa_secret'],
        'backup_codes' => ['backup_codes', 'recovery_codes']
    ];
    $normalizedAliases = [];
    foreach ($aliases as $target => $keys) foreach ($keys as $key) $normalizedAliases[strtolower(preg_replace('/[^a-z0-9]/i', '', $key))] = $target;
    $setCredential = function (string $key, $value) use (&$credentials, $normalizedAliases): void {
        $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', $key));
        $target = $normalizedAliases[$normalized] ?? null;
        if ($target !== null && !isset($credentials[$target]) && is_scalar($value)) {
            $clean = trim((string)$value);
            if ($clean !== '') $credentials[$target] = $clean;
        }
    };
    $parseInstruction = function ($raw) use (&$instructions, $setCredential): void {
        if (!is_scalar($raw)) return;
        $raw = trim((string)$raw);
        if ($raw === '') return;
        // Preserve the original supplier-delivered instruction string for backward compatibility.
        $instructions[] = $raw;
        $labelPattern = '/(?:^|[\r\n;])\s*(username|user|login|email|password|phone|phone_number|mobile|2fa|2fa_secret|two_factor|authenticator|backup_codes|recovery_codes)\s*[:=]\s+([^\r\n;]+)/i';
        if (preg_match_all($labelPattern, $raw, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) $setCredential($match[1], trim($match[2]));
            return;
        }
        $parts = array_values(array_filter(array_map('trim', explode(':', $raw)), static fn($part) => $part !== ''));
        $template = strtolower(implode(':', array_slice($parts, 0, 3)));
        if (preg_match('/^(email|username|user|login):password:(2fa|2fa_secret|two_factor)/', $template)) {
            $instructions[] = $raw;
            return;
        }
        if (count($parts) >= 2) {
            if (filter_var($parts[0], FILTER_VALIDATE_EMAIL)) {
                $setCredential('email', $parts[0]); $setCredential('password', $parts[1]);
                if (isset($parts[2])) $setCredential('two_factor', $parts[2]);
                if (count($parts) > 3) $instructions[] = implode(':', array_slice($parts, 3));
                return;
            }
            if (isset($parts[2]) && filter_var($parts[2], FILTER_VALIDATE_EMAIL)) {
                $setCredential('username', $parts[0]); $setCredential('password', $parts[1]); $setCredential('email', $parts[2]);
                if (isset($parts[3])) $setCredential('two_factor', $parts[3]);
                if (count($parts) > 4) $instructions[] = implode(':', array_slice($parts, 4));
                return;
            }
            if (count($parts) >= 3) {
                $setCredential('username', $parts[0]); $setCredential('password', $parts[1]); $setCredential('two_factor', $parts[2]);
                if (count($parts) > 3) $instructions[] = implode(':', array_slice($parts, 3));
                return;
            }
            $setCredential('username', $parts[0]); $setCredential('password', $parts[1]);
            return;
        }
        $instructions[] = $raw;
    };
    $walk = function ($value) use (&$walk, $setCredential, $parseInstruction): void {
        if (!is_array($value)) { if (is_string($value)) $parseInstruction($value); return; }
        if (isset($value['key'], $value['value']) && is_scalar($value['key'])) $setCredential((string)$value['key'], $value['value']);
        foreach ($value as $key => $nested) {
            if (is_string($key)) {
                $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', $key));
                if (in_array($normalized, ['instructions','additionalinfo','deliveryinstructions'], true) && is_scalar($nested)) {
                    $parseInstruction($nested); continue;
                }
                $setCredential($key, $nested);
            }
            if (is_array($nested)) $walk($nested);
            elseif (is_string($nested) && (!is_string($key) || in_array($normalized, ['productentitlements','credentials','entitlements','deliverydetails','accountdetails'], true))) $parseInstruction($nested);
        }
    };
    $walk($orderItems);
    if ($instructions) $credentials['additional_info'] = implode("\n\n", array_values(array_unique($instructions)));
    return $credentials;
}
function lpReconciliationRequest(array $ledger): ?array {
    $savedPayload = json_decode((string)($ledger['request_payload'] ?? ''), true);
    if (!is_array($savedPayload)) return null;
    $savedKey = trim((string)($savedPayload['request_id'] ?? ''));
    $savedProductId = trim((string)($savedPayload['product_id'] ?? ''));
    $ledgerProductId = trim((string)($ledger['product_id'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $savedKey)
        || $savedProductId === ''
        || $ledgerProductId === ''
        || !hash_equals($ledgerProductId, $savedProductId)
        || (int)($savedPayload['quantity'] ?? 0) !== 1) {
        return null;
    }
    return ['payload' => $savedPayload, 'idempotency_key' => $savedKey];
}

function lpFindOrderForViewer(PDO $pdo, string $orderReference, int $viewerId, bool $isAdmin): ?array {
    $sql = "SELECT * FROM accounts_logs_orders WHERE order_reference = ?" . ($isAdmin ? "" : " AND user_id = ?") . " LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $params = [$orderReference];
    if (!$isAdmin) $params[] = $viewerId;
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function lpReserveOrder(PDO $pdo, int $userId, string $idempotencyKey, string $productId, string $productName, float $sellingPrice, float $supplierPrice, string $provider = 'logspoll'): array {
    $pdo->beginTransaction();
    try {
        // Serialize wallet reservations per user, then enforce the unique idempotency key.
        $walletStmt = $pdo->prepare("SELECT id, balance, account_status FROM users WHERE id = ? FOR UPDATE");
        $walletStmt->execute([$userId]);
        $wallet = $walletStmt->fetch(PDO::FETCH_ASSOC);
        if (!$wallet || $wallet['account_status'] !== 'active') {
            $pdo->rollBack();
            return ['error' => 'account_inactive', 'http_status' => 403];
        }
        $existingStmt = $pdo->prepare(
            "SELECT order_reference, status, provider_order_id FROM accounts_logs_orders
             WHERE user_id = ? AND idempotency_key = ? LIMIT 1 FOR UPDATE"
        );
        $existingStmt->execute([$userId, $idempotencyKey]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            $pdo->commit();
            return [
                'duplicate' => true,
                'order_reference' => $existing['order_reference'],
                'status' => $existing['status'],
                'provider_order_id' => $existing['provider_order_id']
            ];
        }
        $before = (float)$wallet['balance'];
        if ($before < $sellingPrice) {
            $pdo->rollBack();
            return ['error' => 'insufficient_balance', 'http_status' => 400];
        }
        $after = $before - $sellingPrice;
        $orderReference = lpReference('SP-AL');
        $debitReference = lpReference('TX-AL');
        $payload = ['provider' => $provider, 'product_id' => $productId, 'quantity' => 1, 'request_id' => $idempotencyKey];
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
             VALUES (?, ?, NULL, ?, 'accounts_logs', ?, 'processing', 'paid', ?)"
        )->execute([$orderReference, $userId, $productName, $sellingPrice, json_encode(['supplier' => $provider, 'delivery_status' => 'pending'])]);
        $pdo->commit();
        return [
            'duplicate' => false,
            'ledger_id' => $ledgerId,
            'order_reference' => $orderReference,
            'payload' => $payload
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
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
    $data = lpNormalizeProviderResponse($providerBody);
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
                $data = lpNormalizeProviderResponse($savedBody);
                $fulfillment = strtolower(trim((string)($data['fulfillment_status'] ?? 'completed')));
                $payment = strtolower(trim((string)($data['payment_status'] ?? '')));
            } else {
                $fulfillment = 'completed';
            }
            $mapped = 'completed';
        }
        if ($providerId === '') $providerId = trim((string)($current['provider_order_id'] ?? ''));
        $orderItems = is_array($data['order_items'] ?? null) ? $data['order_items'] : [];
        // A completed-order status refresh may omit entitlements even though an earlier
        // successful response already delivered them. Keep the saved credentials intact.
        if ($mapped === 'completed') {
            $savedBody = json_decode((string)($current['provider_response'] ?? ''), true);
            if (is_array($savedBody)) {
                $savedData = lpNormalizeProviderResponse($savedBody);
                $savedItems = is_array($savedData['order_items'] ?? null) ? $savedData['order_items'] : [];
                $savedCredentials = lpCredentialsFromItems($savedItems);
                $incomingCredentials = lpCredentialsFromItems($orderItems);
                $credentialKeys = ['username' => true, 'password' => true, 'email' => true, 'phone_number' => true, 'two_factor' => true, 'backup_codes' => true];
                $hasIncomingCredentials = (bool)array_intersect_key($incomingCredentials, $credentialKeys);
                if (!$hasIncomingCredentials && $savedCredentials) {
                    $providerBody = $savedBody;
                    $data = $savedData;
                    $orderItems = $savedItems;
                }
            }
        }
        $details = [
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
    $result = ['status' => $mapped, 'provider_order_id' => $providerId, 'payment_status' => $payment, 'fulfillment_status' => $fulfillment, 'provider_response' => $storedResponse];
    if ($mapped === 'completed') $result['order_items'] = $orderItems;
    return $result;
}
