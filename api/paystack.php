<?php
/**
 * Surest Plug - Paystack API Endpoint (PHP Backend for InfinityFree / cPanel)
 * Secure proxy between Customer Browser and Paystack REST API.
 * Never exposes the PAYSTACK_SECRET_KEY to the client.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/paystack.php';

$rawInput = file_get_contents('php://input');
$postData = json_decode($rawInput, true) ?: $_POST;
$action = $_GET['action'] ?? $postData['action'] ?? '';

// Support route parsing e.g. /api/paystack/initialize
if (empty($action)) {
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    if (strpos($uri, 'initialize') !== false) {
        $action = 'initialize';
    } elseif (strpos($uri, 'verify') !== false) {
        $action = 'verify';
    } elseif (strpos($uri, 'config') !== false) {
        $action = 'config';
    }
}

switch ($action) {
    case 'initialize':
    case 'init':
        $user = getCurrentUser();
        if (!$user || ($user['account_status'] ?? '') !== 'active') {
            http_response_code(401);
            echo json_encode(['success' => false, 'error' => 'Please sign in with an active account before funding your wallet.']);
            break;
        }
        $amount = $postData['amount'] ?? 0;
        $callbackUrl = $postData['callbackUrl'] ?? $postData['callback_url'] ?? '';
        $res = paystack_initialize(
            (string)$user['email'],
            $amount,
            (int)$user['id'],
            (string)$user['full_name'],
            $callbackUrl
        );
        http_response_code($res['success'] ? 200 : 400);
        echo json_encode($res);
        break;

    case 'verify':
        $user = getCurrentUser();
        if (!$user || ($user['account_status'] ?? '') !== 'active') {
            http_response_code(401);
            echo json_encode(['success' => false, 'verified' => false, 'error' => 'Please sign in with an active account to verify this payment.']);
            break;
        }

        $reference = trim((string)($postData['reference'] ?? $_GET['reference'] ?? ''));
        $expectedCredit = filter_var($postData['expectedAmount'] ?? $postData['amount'] ?? $_GET['amount'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($reference === '' || $expectedCredit === false || $expectedCredit < 1000) {
            http_response_code(400);
            echo json_encode(['success' => false, 'verified' => false, 'error' => 'A valid payment reference and wallet credit amount are required.']);
            break;
        }

        // Verify the gateway payment, then credit the signed-in MySQL account exactly once.
        // The browser-supplied user ID and email are deliberately ignored.
        $verified = paystack_verify($reference, null, (int)$user['id'], (string)$user['email']);
        if (empty($verified['success']) || empty($verified['verified'])) {
            http_response_code(400);
            echo json_encode($verified);
            break;
        }

        $metadata = is_array($verified['metadata'] ?? null) ? $verified['metadata'] : [];
        $metadataUserId = (int)($metadata['userId'] ?? $metadata['user_id'] ?? 0);
        $creditAmount = round((float)($metadata['wallet_credit_amount'] ?? $expectedCredit), 2);
        $paidAmount = round((float)($verified['paidAmount'] ?? $verified['amount'] ?? 0), 2);
        $purpose = (string)($metadata['purpose'] ?? '');
        if ($metadataUserId !== (int)$user['id'] || $purpose !== 'wallet_funding' || abs($creditAmount - round((float)$expectedCredit, 2)) > 0.01 || $paidAmount + 0.01 < $creditAmount) {
            http_response_code(403);
            echo json_encode(['success' => false, 'verified' => false, 'error' => 'This Paystack transaction does not match the signed-in wallet funding request.']);
            break;
        }

        try {
            $pdo = getDBConnection();
            $pdo->beginTransaction();
            $walletStmt = $pdo->prepare("SELECT id, firebase_uid, full_name, email, phone, profile_image, role, balance, account_status, referral_code, referral_unlocked, referred_by, referred_by_code, welcome_seen, admin_welcome_seen, created_at, updated_at FROM users WHERE id = ? FOR UPDATE");
            $walletStmt->execute([(int)$user['id']]);
            $wallet = $walletStmt->fetch(PDO::FETCH_ASSOC);
            if (!$wallet || ($wallet['account_status'] ?? '') !== 'active') {
                $pdo->rollBack();
                http_response_code(403);
                echo json_encode(['success' => false, 'verified' => false, 'error' => 'The wallet account is unavailable.']);
                break;
            }

            $existingStmt = $pdo->prepare("SELECT id FROM transactions WHERE user_id = ? AND reference = ? AND type = 'deposit' LIMIT 1");
            $existingStmt->execute([(int)$user['id'], $reference]);
            $existing = $existingStmt->fetchColumn();
            $alreadyProcessed = (bool)$existing;
            $balanceBefore = round((float)$wallet['balance'], 2);
            if (!$alreadyProcessed) {
                $balanceAfter = round($balanceBefore + $creditAmount, 2);
                $pdo->prepare("UPDATE users SET balance = ?, updated_at = NOW() WHERE id = ?")->execute([$balanceAfter, (int)$user['id']]);
                $description = 'Instant wallet funding via Paystack. Amount credited: ₦' . number_format($creditAmount, 2) . '; gateway charge: ₦' . number_format(max(0, $paidAmount - $creditAmount), 2) . ' (Ref: ' . $reference . ')';
                $pdo->prepare("INSERT INTO transactions (user_id, type, amount, balance_before, balance_after, reference, description, created_at) VALUES (?, 'deposit', ?, ?, ?, ?, ?, NOW())")
                    ->execute([(int)$user['id'], $creditAmount, $balanceBefore, $balanceAfter, $reference, $description]);
                $pdo->prepare("INSERT INTO deposits (deposit_reference, user_id, amount, payment_method, payment_reference, status, created_at, reviewed_at) VALUES (?, ?, ?, 'Paystack', ?, 'approved', NOW(), NOW())")
                    ->execute([$reference, (int)$user['id'], $creditAmount, $reference]);
                $pdo->prepare("INSERT INTO notifications (user_id, title, message, type, reference_id, link_route, read_status, created_at) VALUES (?, 'Wallet funded successfully', ?, 'deposit', ?, 'wallet', 0, NOW())")
                    ->execute([(int)$user['id'], '₦' . number_format($creditAmount, 2) . ' has been added to your wallet through Paystack.', $reference]);
                $wallet['balance'] = $balanceAfter;
            }
            $pdo->commit();

            $wallet['id'] = (int)$wallet['id'];
            $wallet['balance'] = round((float)$wallet['balance'], 2);
            $gatewayFee = round(max(0, $paidAmount - $creditAmount), 2);
            http_response_code(200);
            echo json_encode([
                'success' => true,
                'verified' => true,
                'alreadyProcessed' => $alreadyProcessed,
                'reference' => $reference,
                'amount' => $creditAmount,
                'paidAmount' => $paidAmount,
                'fee' => $gatewayFee,
                'balance' => $wallet['balance'],
                'user' => $wallet
            ]);
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
            error_log('Paystack wallet credit failed: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'verified' => false, 'error' => 'Payment was verified but wallet credit could not be confirmed. Please contact support with your payment reference.']);
        }
        break;

    case 'config':
        echo json_encode([
            'success' => true,
            'publicKey' => PAYSTACK_PUBLIC_KEY
        ]);
        break;

    default:
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid Paystack action requested.'
        ]);
        break;
}
