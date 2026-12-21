<?php
/**
 * Surest Plug - Authenticated MySQL Support Desk API.
 * MySQL is authoritative for ticket ownership, messages and status.
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/auth.php';

function supportJson(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

try {
    $currentUser = getCurrentUser();
    if (!$currentUser) {
        supportJson(['success' => false, 'error' => 'Please sign in to access support.'], 401);
    }

    $pdo = getDBConnection();
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $action = strtolower(trim((string)($_GET['action'] ?? '')));

    if ($method === 'GET') {
        $isAdmin = ($currentUser['role'] ?? '') === 'admin';
        $sql = "SELECT t.*, u.full_name AS user_name, u.email AS user_email
                FROM support_tickets t
                INNER JOIN users u ON u.id = t.user_id";
        $params = [];
        if (!$isAdmin) {
            $sql .= " WHERE t.user_id = ?";
            $params[] = (int)$currentUser['id'];
        }
        $sql .= " ORDER BY t.updated_at DESC, t.id DESC LIMIT 500";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $messageStmt = $pdo->prepare(
            "SELECT m.id, m.ticket_id, m.sender_id, m.sender_role, m.message_type,
                    m.message, m.audio_data, m.audio_duration, m.created_at,
                    u.full_name AS sender_name
             FROM support_messages m
             LEFT JOIN users u ON u.id = m.sender_id
             WHERE m.ticket_id = ?
             ORDER BY m.id ASC"
        );

        foreach ($tickets as &$ticket) {
            $messageStmt->execute([(int)$ticket['id']]);
            $ticket['messages'] = $messageStmt->fetchAll(PDO::FETCH_ASSOC);
            $ticket['id'] = (int)$ticket['id'];
            $ticket['user_id'] = (int)$ticket['user_id'];
            foreach ($ticket['messages'] as &$message) {
                $message['id'] = (int)$message['id'];
                $message['ticket_id'] = (int)$message['ticket_id'];
                $message['sender_id'] = (int)$message['sender_id'];
                $message['audio_duration'] = (int)($message['audio_duration'] ?? 0);
            }
            unset($message);
        }
        unset($ticket);

        supportJson(['success' => true, 'tickets' => $tickets]);
    }

    if ($method === 'POST' && $action === '') {
        if (($currentUser['role'] ?? '') === 'admin') {
            supportJson(['success' => false, 'error' => 'Administrators cannot open customer support tickets.'], 403);
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $input = is_array($input) ? $input : $_POST;
        $subject = trim((string)($input['subject'] ?? ''));
        $message = trim((string)($input['message'] ?? ''));
        $messageType = (($input['message_type'] ?? 'text') === 'voice') ? 'voice' : 'text';
        $audioData = isset($input['audio_data']) ? (string)$input['audio_data'] : null;
        $audioDuration = max(0, (int)($input['audio_duration'] ?? 0));

        if ($subject === '' || mb_strlen($subject) > 200) {
            supportJson(['success' => false, 'error' => 'Please provide a valid support subject.'], 400);
        }
        if ($message === '' && !$audioData) {
            supportJson(['success' => false, 'error' => 'Please provide a message or voice note.'], 400);
        }

        $ticketCode = 'TKT-' . strtoupper(bin2hex(random_bytes(4)));
        $pdo->beginTransaction();
        $ticketStmt = $pdo->prepare(
            "INSERT INTO support_tickets (ticket_code, user_id, subject, priority, status, created_at)
             VALUES (?, ?, ?, 'medium', 'open', NOW())"
        );
        $ticketStmt->execute([$ticketCode, (int)$currentUser['id'], $subject]);
        $ticketId = (int)$pdo->lastInsertId();

        $messageStmt = $pdo->prepare(
            "INSERT INTO support_messages
                (ticket_id, sender_id, sender_role, message_type, message, audio_data, audio_duration, created_at)
             VALUES (?, ?, 'user', ?, ?, ?, ?, NOW())"
        );
        $messageStmt->execute([
            $ticketId,
            (int)$currentUser['id'],
            $messageType,
            $message !== '' ? $message : 'Voice Note Attachment',
            $audioData,
            $audioDuration
        ]);
        $pdo->commit();

        supportJson([
            'success' => true,
            'message' => 'Support ticket submitted successfully.',
            'ticket_id' => $ticketId,
            'ticket_code' => $ticketCode
        ], 201);
    }

    if ($method === 'POST' && $action === 'reply') {
        $input = json_decode(file_get_contents('php://input'), true);
        $input = is_array($input) ? $input : $_POST;
        $ticketId = (int)($input['ticket_id'] ?? 0);
        $message = trim((string)($input['message'] ?? ''));
        $messageType = (($input['message_type'] ?? 'text') === 'voice') ? 'voice' : 'text';
        $audioData = isset($input['audio_data']) ? (string)$input['audio_data'] : null;
        $audioDuration = max(0, (int)($input['audio_duration'] ?? 0));
        $isAdmin = ($currentUser['role'] ?? '') === 'admin';

        if ($ticketId < 1 || ($message === '' && !$audioData)) {
            supportJson(['success' => false, 'error' => 'A valid ticket and message are required.'], 400);
        }

        $pdo->beginTransaction();
        $ticketStmt = $pdo->prepare("SELECT id, user_id, ticket_code FROM support_tickets WHERE id = ? FOR UPDATE");
        $ticketStmt->execute([$ticketId]);
        $ticket = $ticketStmt->fetch(PDO::FETCH_ASSOC);
        if (!$ticket || (!$isAdmin && (int)$ticket['user_id'] !== (int)$currentUser['id'])) {
            $pdo->rollBack();
            supportJson(['success' => false, 'error' => 'Support ticket not found.'], 404);
        }

        $senderRole = $isAdmin ? 'admin' : 'user';
        $messageStmt = $pdo->prepare(
            "INSERT INTO support_messages
                (ticket_id, sender_id, sender_role, message_type, message, audio_data, audio_duration, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())"
        );
        $messageStmt->execute([
            $ticketId,
            (int)$currentUser['id'],
            $senderRole,
            $messageType,
            $message !== '' ? $message : 'Voice Note Attachment',
            $audioData,
            $audioDuration
        ]);

        $newStatus = $isAdmin ? 'answered' : 'open';
        $pdo->prepare("UPDATE support_tickets SET status = ?, updated_at = NOW() WHERE id = ?")
            ->execute([$newStatus, $ticketId]);

        if ($isAdmin) {
            $notice = $pdo->prepare(
                "INSERT INTO notifications (user_id, title, message, type, reference_id, link_route, read_status, created_at)
                 VALUES (?, 'Support Ticket Reply', ?, 'support', ?, 'support', 0, NOW())"
            );
            $notice->execute([
                (int)$ticket['user_id'],
                'Support has replied to ticket ' . $ticket['ticket_code'],
                (string)$ticketId
            ]);
        }

        $pdo->commit();
        supportJson(['success' => true, 'message' => 'Reply sent successfully.']);
    }

    if ($method === 'PUT' && $action === '') {
        if (($currentUser['role'] ?? '') !== 'admin') {
            supportJson(['success' => false, 'error' => 'Administrator access required.'], 403);
        }
        $input = json_decode(file_get_contents('php://input'), true);
        $input = is_array($input) ? $input : $_POST;
        $ticketId = (int)($input['ticket_id'] ?? 0);
        $status = strtolower(trim((string)($input['status'] ?? '')));
        if ($ticketId < 1 || !in_array($status, ['open', 'in_progress', 'answered', 'closed'], true)) {
            supportJson(['success' => false, 'error' => 'Invalid support ticket update.'], 400);
        }
        $stmt = $pdo->prepare("UPDATE support_tickets SET status = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$status, $ticketId]);
        if ($stmt->rowCount() < 1) {
            $check = $pdo->prepare("SELECT id FROM support_tickets WHERE id = ? LIMIT 1");
            $check->execute([$ticketId]);
            if (!$check->fetch()) supportJson(['success' => false, 'error' => 'Support ticket not found.'], 404);
        }
        supportJson(['success' => true, 'message' => 'Support ticket updated.']);
    }

    supportJson(['success' => false, 'error' => 'Support endpoint not found.'], 404);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Support API Error: ' . $e->getMessage());
    supportJson(['success' => false, 'error' => 'Support service is temporarily unavailable.'], 500);
}
