<?php
/**
 * Surest Plug - MySQL manual wallet funding requests.
 * The deposits table is authoritative; all actions require a PHP session.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../includes/auth.php';

function depositJson(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}
function depositInput(): array {
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : $_POST;
}
function depositRow(PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare("SELECT d.*, u.full_name AS user_name, u.email AS user_email FROM deposits d JOIN users u ON u.id=d.user_id WHERE d.id=? LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $row['id'] = (int)$row['id'];
    $row['user_id'] = (int)$row['user_id'];
    $row['amount'] = (float)$row['amount'];
    if ($row['reviewed_by'] !== null) $row['reviewed_by'] = (int)$row['reviewed_by'];
    return $row;
}

try {
    $user = getCurrentUser();
    if (!$user) depositJson(['success'=>false,'error'=>'Please sign in to continue.'],401);
    $pdo = getDBConnection();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $isAdmin = ($user['role'] ?? '') === 'admin';
    $action = strtolower(trim((string)($_GET['action'] ?? '')));

    if ($method === 'GET') {
        $sql = "SELECT d.*, u.full_name AS user_name, u.email AS user_email FROM deposits d JOIN users u ON u.id=d.user_id";
        $params = [];
        if (!$isAdmin) {
            $sql .= " WHERE d.user_id=?";
            $params[] = (int)$user['id'];
        }
        $sql .= " ORDER BY d.created_at DESC, d.id DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $deposits = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($deposits as &$deposit) {
            $deposit['id'] = (int)$deposit['id'];
            $deposit['user_id'] = (int)$deposit['user_id'];
            $deposit['amount'] = (float)$deposit['amount'];
            if ($deposit['reviewed_by'] !== null) $deposit['reviewed_by'] = (int)$deposit['reviewed_by'];
        }
        depositJson(['success'=>true,'deposits'=>$deposits]);
    }

    if ($method !== 'POST') depositJson(['success'=>false,'error'=>'Method not allowed.'],405);
    $input = depositInput();

    if ($action === '') {
        if ($isAdmin) depositJson(['success'=>false,'error'=>'Administrators cannot submit customer funding requests.'],403);
        $amount = (float)($input['amount'] ?? 0);
        $paymentMethod = trim((string)($input['payment_method'] ?? ''));
        $paymentReference = trim((string)($input['payment_reference'] ?? ''));
        $proofImage = (string)($input['proof_image'] ?? '');
        if (!is_finite($amount) || $amount < 1000) depositJson(['success'=>false,'error'=>'Minimum funding amount is ₦1,000.'],400);
        if ($paymentMethod === '' || strlen($paymentMethod) > 50) depositJson(['success'=>false,'error'=>'Please select a valid payment method.'],400);
        if ($proofImage === '' || strlen($proofImage) > 12000000) depositJson(['success'=>false,'error'=>'Please upload a valid payment receipt image (maximum 9 MB).'],400);

        $depositReference = 'SP-DEP-' . strtoupper(bin2hex(random_bytes(5)));
        $pdo->beginTransaction();
        $userStmt = $pdo->prepare("SELECT id, balance, full_name, email FROM users WHERE id=? AND account_status='active' FOR UPDATE");
        $userStmt->execute([(int)$user['id']]);
        $account = $userStmt->fetch(PDO::FETCH_ASSOC);
        if (!$account) {
            $pdo->rollBack();
            depositJson(['success'=>false,'error'=>'Your account is unavailable. Please sign in again.'],401);
        }
        $insert = $pdo->prepare("INSERT INTO deposits (deposit_reference,user_id,amount,payment_method,payment_reference,proof_image,status,created_at) VALUES (?,?,?,?,?,?,'pending',NOW())");
        $insert->execute([$depositReference,(int)$account['id'],$amount,$paymentMethod,$paymentReference !== '' ? $paymentReference : null,$proofImage]);
        $depositId = (int)$pdo->lastInsertId();
        $tx = $pdo->prepare("INSERT INTO transactions (user_id,type,amount,balance_before,balance_after,reference,description,created_at) VALUES (?,'deposit',?,?,?,?,?,NOW())");
        $tx->execute([(int)$account['id'],$amount,(float)$account['balance'],(float)$account['balance'],$depositReference,'Wallet deposit via '.$paymentMethod.' (Pending verification)']);
        $notification = $pdo->prepare("INSERT INTO notifications (user_id,title,message,type,reference_id,link_route,read_status,created_at) VALUES (?,?,?,?,?,'wallet',0,NOW())");
        $notification->execute([(int)$account['id'],'Deposit Submitted','Your deposit of ₦'.number_format($amount,2).' has been submitted for admin verification. Reference: '.$depositReference,'deposit',(string)$depositId]);
        $pdo->commit();
        depositJson(['success'=>true,'message'=>'Funding request submitted for review.','deposit'=>depositRow($pdo,$depositId)],201);
    }

    if (!$isAdmin) depositJson(['success'=>false,'error'=>'Administrator access is required.'],403);
    $depositId = (int)($input['deposit_id'] ?? 0);
    if ($depositId <= 0) depositJson(['success'=>false,'error'=>'A valid deposit request is required.'],400);
    if (!in_array($action,['approve','reject'],true)) depositJson(['success'=>false,'error'=>'Unknown deposit action.'],400);

    $pdo->beginTransaction();
    $lock = $pdo->prepare("SELECT * FROM deposits WHERE id=? FOR UPDATE");
    $lock->execute([$depositId]);
    $deposit = $lock->fetch(PDO::FETCH_ASSOC);
    if (!$deposit) {
        $pdo->rollBack();
        depositJson(['success'=>false,'error'=>'Deposit request not found.'],404);
    }
    if ($deposit['status'] !== 'pending') {
        $pdo->rollBack();
        depositJson(['success'=>false,'error'=>'This deposit request has already been processed.'],409);
    }
    $amount = (float)$deposit['amount'];
    $ownerId = (int)$deposit['user_id'];
    $userStmt = $pdo->prepare("SELECT id,balance,full_name,email FROM users WHERE id=? FOR UPDATE");
    $userStmt->execute([$ownerId]);
    $owner = $userStmt->fetch(PDO::FETCH_ASSOC);
    if (!$owner) {
        $pdo->rollBack();
        depositJson(['success'=>false,'error'=>'The customer account could not be found.'],404);
    }

    if ($action === 'approve') {
        if ($amount < 1000) {
            $pdo->rollBack();
            depositJson(['success'=>false,'error'=>'Deposit amount is below the minimum required ₦1,000.'],400);
        }
        $before = (float)$owner['balance'];
        $after = round($before + $amount, 2);
        $pdo->prepare("UPDATE users SET balance=?,updated_at=NOW() WHERE id=?")->execute([$after,$ownerId]);
        $pdo->prepare("UPDATE deposits SET status='approved',reviewed_by=?,reviewed_at=NOW() WHERE id=?")->execute([(int)$user['id'],$depositId]);
        $txFind = $pdo->prepare("SELECT id FROM transactions WHERE user_id=? AND reference=? ORDER BY id DESC LIMIT 1");
        $txFind->execute([$ownerId,$deposit['deposit_reference']]);
        $txId = $txFind->fetchColumn();
        if ($txId) {
            $pdo->prepare("UPDATE transactions SET balance_before=?,balance_after=?,description=? WHERE id=?")->execute([$before,$after,'Wallet deposit approved ('.$deposit['payment_method'].')',(int)$txId]);
        } else {
            $pdo->prepare("INSERT INTO transactions (user_id,type,amount,balance_before,balance_after,reference,description,created_at) VALUES (?,'deposit',?,?,?,?,?,NOW())")->execute([$ownerId,$amount,$before,$after,$deposit['deposit_reference'],'Wallet deposit approved ('.$deposit['payment_method'].')']);
        }
        $message = 'Your deposit of ₦'.number_format($amount,2).' has been verified and credited to your wallet.';
        $pdo->prepare("INSERT INTO notifications (user_id,title,message,type,reference_id,link_route,read_status,created_at) VALUES (?,'Deposit Approved',?,'deposit',?,'wallet',0,NOW())")->execute([$ownerId,$message,(string)$depositId]);
    } else {
        $reason = trim((string)($input['reason'] ?? 'Payment receipt could not be verified.'));
        if ($reason === '') $reason = 'Payment receipt could not be verified.';
        $reason = substr($reason,0,1000);
        $pdo->prepare("UPDATE deposits SET status='rejected',admin_note=?,reviewed_by=?,reviewed_at=NOW() WHERE id=?")->execute([$reason,(int)$user['id'],$depositId]);
        $txFind = $pdo->prepare("SELECT id FROM transactions WHERE user_id=? AND reference=? ORDER BY id DESC LIMIT 1");
        $txFind->execute([$ownerId,$deposit['deposit_reference']]);
        $txId = $txFind->fetchColumn();
        if ($txId) $pdo->prepare("UPDATE transactions SET description=? WHERE id=?")->execute(['Wallet deposit declined ('.$reason.')',(int)$txId]);
        $pdo->prepare("INSERT INTO notifications (user_id,title,message,type,reference_id,link_route,read_status,created_at) VALUES (?,'Deposit Declined',?,'deposit',?,'wallet',0,NOW())")->execute([$ownerId,'Your deposit of ₦'.number_format($amount,2).' was declined. Reason: '.$reason,(string)$depositId]);
    }

    $pdo->commit();
    depositJson(['success'=>true,'deposit'=>depositRow($pdo,$depositId),'user'=>[
        'id'=>$ownerId,'full_name'=>$owner['full_name'],'email'=>$owner['email'],
        'balance'=>$action === 'approve' ? $after : (float)$owner['balance']
    ]]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Deposits API error: '.$e->getMessage());
    depositJson(['success'=>false,'error'=>'The funding service is temporarily unavailable. Please try again.'],500);
}
