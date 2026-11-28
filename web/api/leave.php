<?php
require __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/room_access.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(['ok' => true, 'service' => 'Maurinsoft WebRTC Leave API', 'status' => 'online']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true) ?: [];
$token = trim((string)($input['token'] ?? ''));

if ($token === '') {
    echo json_encode(['ok' => true, 'notice' => 'no_token']);
    exit;
}

$st = $pdo->prepare("SELECT i.* FROM room_invites i WHERE i.token=? AND i.status='approved' LIMIT 1");
$st->execute([$token]);
$me = $st->fetch();

if (!$me || empty($me['participant_key'])) {
    echo json_encode(['ok' => true, 'notice' => 'participant_not_found']);
    exit;
}

$pdo->beginTransaction();
try {
    // Fecha a presença em aberto (SQL portável MySQL/PostgreSQL; usa last_seen_at da presença)
    room_attendance_close($pdo, (int)$me['room_id'], (string)$me['participant_key']);

    $pdo->prepare('DELETE FROM room_presence WHERE room_id=? AND participant_key=?')->execute([$me['room_id'], $me['participant_key']]);

    $q = $pdo->prepare("INSERT INTO signaling_messages(room_id, sender_key, recipient_key, message_type, payload) VALUES (?, ?, NULL, 'leave', '{}')");
    $q->execute([$me['room_id'], $me['participant_key']]);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Error leaving room: ' . $e->getMessage());
}
echo json_encode(['ok' => true]);
