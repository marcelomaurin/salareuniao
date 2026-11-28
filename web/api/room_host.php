<?php
declare(strict_types=1);

// Ações do administrador da sala dentro da reunião: convidar, revogar convites,
// mudar a sala entre pública e privada e encerrar a sala para todos.
require __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/invitations.php';
require_once __DIR__ . '/../lib/room_access.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function room_host_out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$input = json_decode((string)file_get_contents('php://input'), true) ?: [];
$token = trim((string)($input['token'] ?? ($_GET['token'] ?? '')));
$action = (string)($input['action'] ?? ($_GET['action'] ?? 'list'));

if ($token === '' || !is_token_room_admin($pdo, $token)) {
    room_host_out(['ok' => false, 'error' => 'forbidden'], 403);
}
room_ensure_schema($pdo);

$st = $pdo->prepare('SELECT r.*, i.participant_key AS host_key, i.id AS host_invite_id, u.email AS owner_email
                     FROM room_invites i JOIN rooms r ON r.id = i.room_id JOIN users u ON u.id = r.owner_user_id
                     WHERE i.token = ? LIMIT 1');
$st->execute([$token]);
$room = $st->fetch();
if (!$room) room_host_out(['ok' => false, 'error' => 'not_found'], 404);
$roomId = (int)$room['id'];
$hostKey = (string)$room['host_key'];

try {
    if ($action === 'list') {
        $q = $pdo->prepare("SELECT id, email, display_name, status, created_at FROM room_invites
                            WHERE room_id = ? AND email NOT LIKE '%@sala.local' ORDER BY id DESC");
        $q->execute([$roomId]);
        $invites = [];
        foreach ($q->fetchAll() as $r) {
            $invites[] = [
                'id' => (int)$r['id'],
                'email' => (string)$r['email'],
                'name' => (string)($r['display_name'] ?? ''),
                'status' => (string)$r['status'],
                'is_host' => (int)$r['id'] === (int)$room['host_invite_id'] || strtolower((string)$r['email']) === strtolower((string)$room['owner_email']),
            ];
        }
        room_host_out(['ok' => true, 'room' => ['id' => $roomId, 'name' => $room['name'], 'status' => $room['status'], 'visibility' => room_visibility_normalize($room['visibility'] ?? null)], 'invites' => $invites]);
    }

    if ($action === 'invite') {
        if ($room['status'] === 'cancelled' || $room['status'] === 'closed') room_host_out(['ok' => false, 'error' => 'room_closed'], 409);
        $emails = preg_split('/[\s,;]+/', trim((string)($input['emails'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!$emails) room_host_out(['ok' => false, 'error' => 'no_emails'], 422);
        $r = room_invite_emails($pdo, $config, $room, $emails);
        audit_log('room.invites_add', 'room', $roomId, ['count' => $r['added'], 'from' => 'room']);
        room_host_out(['ok' => true] + $r);
    }

    if ($action === 'revoke') {
        $inviteId = (int)($input['invite_id'] ?? 0);
        if (!room_revoke_invite($pdo, $roomId, $inviteId, $hostKey, (int)$room['owner_user_id'])) {
            room_host_out(['ok' => false, 'error' => 'cannot_revoke'], 422);
        }
        audit_log('room.invite_revoke', 'invite', $inviteId, ['room_id' => $roomId]);
        room_host_out(['ok' => true]);
    }

    if ($action === 'visibility') {
        $v = room_visibility_normalize((string)($input['visibility'] ?? ''));
        $pdo->prepare('UPDATE rooms SET visibility = ? WHERE id = ?')->execute([$v, $roomId]);
        audit_log('room.visibility', 'room', $roomId, ['visibility' => $v]);
        room_host_out(['ok' => true, 'visibility' => $v]);
    }

    if ($action === 'close') {
        room_close($pdo, $roomId, $hostKey, false);
        audit_log('room.close', 'room', $roomId, ['from' => 'room']);
        room_host_out(['ok' => true]);
    }

    room_host_out(['ok' => false, 'error' => 'unknown_action'], 400);
} catch (Throwable $e) {
    error_log('room_host: ' . $e->getMessage());
    room_host_out(['ok' => false, 'error' => 'server_error'], 500);
}
