<?php
/**
 * Surest Plug - authenticated MySQL support desk.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../includes/auth.php';

function supportJson(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}
function supportInput(): array {
    $raw = json_decode(file_get_contents('php://input'), true);
    return is_array($raw) ? $raw : $_POST;
}
function supportCurrentUser(): array {
    $user = getCurrentUser();
    if (!$user) supportJson(['success'=>false,'error'=>'Please sign in to use support.'],401);
    return $user;
}
function supportTicketPayload(PDO $pdo, int $ticketId): ?array {
    $stmt = $pdo->prepare("SELECT t.*, u.full_name AS user_name, u.email AS user_email FROM support_tickets t JOIN users u ON u.id=t.user_id WHERE t.id=? LIMIT 1");
    $stmt->execute([$ticketId]);
    $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$ticket) return null;
    $messages = $pdo->prepare("SELECT m.*, u.full_name AS sender_name FROM support_messages m LEFT JOIN users u ON u.id=m.sender_id WHERE m.ticket_id=? ORDER BY m.id ASC");
    $messages->execute([$ticketId]);
    $ticket['messages'] = $messages->fetchAll(PDO::FETCH_ASSOC);
    return $ticket;
}

try {
    $user = supportCurrentUser();
    $pdo = getDBConnection();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = strtolower(trim((string)($_GET['action'] ?? '')));

    if ($method === 'GET') {
        $isAdmin = ($user['role'] ?? '') === 'admin';
        $sql = "SELECT t.id FROM support_tickets t";
        $params = [];
        if (!$isAdmin) {
            $sql .= " WHERE t.user_id=?";
            $params[] = (int)$user['id'];
        }
        $sql .= " ORDER BY COALESCE(t.updated_at,t.created_at) DESC, t.id DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $tickets = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $ticket = supportTicketPayload($pdo, (int)$id);
            if ($ticket) $tickets[] = $ticket;
        }
        supportJson(['success'=>true,'tickets'=>$tickets]);
    }

    if ($method !== 'POST') supportJson(['success'=>false,'error'=>'Method not allowed.'],405);
    $input = supportInput();

    // Ticket status changes must be persisted in MySQL, never only in the browser cache.
    if ($action === 'status') {
        if (($user['role'] ?? '') !== 'admin') supportJson(['success'=>false,'error'=>'Administrator access is required.'],403);
        $ticketId = (int)($input['ticket_id'] ?? 0);
        $status = strtolower(trim((string)($input['status'] ?? '')));
        if ($ticketId <= 0 || !in_array($status, ['open','in_progress','answered','closed'], true)) {
            supportJson(['success'=>false,'error'=>'A valid ticket and status are required.'],400);
        }
        $update = $pdo->prepare("UPDATE support_tickets SET status=?,updated_at=NOW() WHERE id=?");
        $update->execute([$status,$ticketId]);
        if ($update->rowCount() === 0) {
            $check = $pdo->prepare("SELECT id FROM support_tickets WHERE id=? LIMIT 1");
            $check->execute([$ticketId]);
            if (!$check->fetchColumn()) supportJson(['success'=>false,'error'=>'Support ticket not found.'],404);
        }
        supportJson(['success'=>true,'ticket'=>supportTicketPayload($pdo,$ticketId)]);
    }

    $message = trim((string)($input['message'] ?? ''));
    $messageType = (($input['message_type'] ?? 'text') === 'voice') ? 'voice' : 'text';
    $audioData = isset($input['audio_data']) ? (string)$input['audio_data'] : null;
    $audioDuration = max(0, (int)($input['audio_duration'] ?? 0));
    if ($message === '' && !$audioData) supportJson(['success'=>false,'error'=>'Please provide a message or voice note.'],400);
    if (strlen($message) > 20000 || ($audioData !== null && strlen($audioData) > 12000000)) supportJson(['success'=>false,'error'=>'Support message is too large.'],413);

    if ($action === 'reply') {
        $ticketId = (int)($input['ticket_id'] ?? 0);
        if ($ticketId <= 0) supportJson(['success'=>false,'error'=>'A valid ticket is required.'],400);
        $ticketStmt = $pdo->prepare("SELECT id,user_id,ticket_code FROM support_tickets WHERE id=? LIMIT 1");
        $ticketStmt->execute([$ticketId]);
        $ticket = $ticketStmt->fetch(PDO::FETCH_ASSOC);
        if (!$ticket) supportJson(['success'=>false,'error'=>'Support ticket not found.'],404);
        $isAdmin = ($user['role'] ?? '') === 'admin';
        if (!$isAdmin && (int)$ticket['user_id'] !== (int)$user['id']) supportJson(['success'=>false,'error'=>'You cannot reply to this ticket.'],403);
        $senderRole = $isAdmin ? 'admin' : 'user';
        $pdo->beginTransaction();
        $msg = $pdo->prepare("INSERT INTO support_messages (ticket_id,sender_id,sender_role,message_type,message,audio_data,audio_duration,created_at) VALUES (?,?,?,?,?,?,?,NOW())");
        $msg->execute([$ticketId,(int)$user['id'],$senderRole,$messageType,$message !== '' ? $message : 'Voice Note Attachment',$audioData,$audioDuration]);
        $pdo->prepare("UPDATE support_tickets SET status=?,updated_at=NOW() WHERE id=?")->execute([$isAdmin?'answered':'open',$ticketId]);
        if ($isAdmin) {
            $n = $pdo->prepare("INSERT INTO notifications (user_id,title,message,type,reference_id,link_route,read_status,created_at) VALUES (?,?,?,?,?,'support',0,NOW())");
            $n->execute([(int)$ticket['user_id'],'Support Ticket Reply','Support has replied to ticket '.$ticket['ticket_code'],'support',$ticketId]);
        }
        $pdo->commit();
        supportJson(['success'=>true,'message'=>'Reply sent successfully.','ticket'=>supportTicketPayload($pdo,$ticketId)]);
    }

    if ($action !== '') supportJson(['success'=>false,'error'=>'Unknown support action.'],400);
    if (($user['role'] ?? '') === 'admin') supportJson(['success'=>false,'error'=>'Administrators cannot create customer tickets.'],403);
    $subject = trim((string)($input['subject'] ?? ''));
    if ($subject === '' || strlen($subject) > 180) supportJson(['success'=>false,'error'=>'A valid ticket subject is required.'],400);
    $code = 'SP-TCK-' . strtoupper(bin2hex(random_bytes(4)));
    $pdo->beginTransaction();
    $ticketStmt = $pdo->prepare("INSERT INTO support_tickets (ticket_code,user_id,subject,priority,status,created_at,updated_at) VALUES (?,?,?,'medium','open',NOW(),NOW())");
    $ticketStmt->execute([$code,(int)$user['id'],$subject]);
    $ticketId = (int)$pdo->lastInsertId();
    $msgStmt = $pdo->prepare("INSERT INTO support_messages (ticket_id,sender_id,sender_role,message_type,message,audio_data,audio_duration,created_at) VALUES (?,?,'user',?,?,?,?,NOW())");
    $msgStmt->execute([$ticketId,(int)$user['id'],$messageType,$message !== '' ? $message : 'Voice Note Attachment',$audioData,$audioDuration]);
    $pdo->commit();
    supportJson(['success'=>true,'message'=>'Ticket created successfully.','ticket'=>supportTicketPayload($pdo,$ticketId)],201);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Support API error: '.$e->getMessage());
    supportJson(['success'=>false,'error'=>'Support service is temporarily unavailable. Please try again.'],500);
}
