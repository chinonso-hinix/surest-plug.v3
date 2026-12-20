<?php
/**
 * Surest Plug - Paystack API Endpoint (PHP Backend for InfinityFree / cPanel)
 * Secure proxy between Customer Browser and Paystack REST API.
 * Never exposes the PAYSTACK_SECRET_KEY to the client.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/paystack.php';
require_once __DIR__ . '/../includes/auth.php';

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
        // Never trust a browser-supplied account ID, email, or name for wallet funding.
        $currentUser = getCurrentUser();
        if (!$currentUser) {
            http_response_code(401);
            echo json_encode(['success' => false, 'error' => 'Please sign in to fund your wallet.']);
            break;
        }

        $amount = $postData['amount'] ?? 0;
        $userId = (string)$currentUser['id'];
        $email = (string)$currentUser['email'];
        $name = (string)$currentUser['full_name'];
        $callbackUrl = $postData['callbackUrl'] ?? $postData['callback_url'] ?? '';
        // Identity fields in metadata are overwritten by paystack_initialize with the session identity.
        $metadata = is_array($postData['metadata'] ?? null) ? $postData['metadata'] : [];

        $res = paystack_initialize($email, $amount, $userId, $name, $callbackUrl, $metadata);
        http_response_code($res['success'] ? 200 : 400);
        echo json_encode($res);
        break;

    case 'verify':
        // Verification must be performed against the same authenticated MySQL account.
        $currentUser = getCurrentUser();
        if (!$currentUser) {
            http_response_code(401);
            echo json_encode(['success' => false, 'verified' => false, 'error' => 'Please sign in to verify this payment.']);
            break;
        }

        $reference = $postData['reference'] ?? $_GET['reference'] ?? '';
        $amount = $postData['expectedAmount'] ?? $postData['amount'] ?? $_GET['amount'] ?? null;
        $userId = (string)$currentUser['id'];
        $email = (string)$currentUser['email'];

        $res = paystack_verify($reference, $amount, $userId, $email);
        http_response_code(($res['success'] && $res['verified']) ? 200 : 400);
        echo json_encode($res);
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
