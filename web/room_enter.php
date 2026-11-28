<?php
declare(strict_types=1);

// Entrada de um usuário logado numa sala vista na tela inicial.
// Pública: entra direto. Privada: só com convite para o e-mail do usuário.
require __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/room_access.php';
header('Cache-Control: no-store');

$user = require_login();
room_ensure_schema($pdo);
$roomId = (int)($_GET['id'] ?? 0);

$st = $pdo->prepare('SELECT id, name, status, visibility FROM rooms WHERE id = ? LIMIT 1');
$st->execute([$roomId]);
$room = $st->fetch();
if (!$room) {
    http_response_code(404);
    exit('Sala não encontrada.');
}

$email = strtolower(trim((string)$user['email']));
$inv = $pdo->prepare('SELECT * FROM room_invites WHERE room_id = ? AND LOWER(email) = ? ORDER BY id DESC LIMIT 1');
$inv->execute([$roomId, $email]);
$invite = $inv->fetch();

if ($invite && $invite['status'] === 'rejected') {
    header('Location: kicked.php?room_name=' . urlencode((string)$room['name']));
    exit;
}

if (!room_is_public($room)) {
    if ($invite) {
        header('Location: join.php?token=' . urlencode((string)$invite['token']));
        exit;
    }
    http_response_code(403);
    exit('<div style="font-family: sans-serif; padding: 40px; text-align: center; background: #0b1120; color: #f1f5f9; min-height: 100vh;">'
        . '<h1>🔒 Sala privada</h1><p style="color: #94a3b8;">A sala <strong>' . e((string)$room['name']) . '</strong> só aceita participantes convidados. Peça um convite ao organizador.</p>'
        . '<a href="index.php" style="color: #60a5fa; text-decoration: none;">Voltar ao início</a></div>');
}

if ($room['status'] !== 'open') {
    exit('<div style="font-family: sans-serif; padding: 40px; text-align: center; background: #0b1120; color: #f1f5f9; min-height: 100vh;">'
        . '<h1>Sala ainda não aberta</h1><p style="color: #94a3b8;">A sala <strong>' . e((string)$room['name']) . '</strong> ainda não foi aberta pelo organizador.</p>'
        . '<a href="index.php" style="color: #60a5fa; text-decoration: none;">Voltar ao início</a></div>');
}

// Sala pública e aberta: garante um convite aprovado para o usuário e entra
if ($invite) {
    $pdo->prepare("UPDATE room_invites SET status = 'approved', display_name = COALESCE(display_name, ?),
                   participant_key = COALESCE(participant_key, ?), requested_at = COALESCE(requested_at, NOW()), approved_at = NOW() WHERE id = ?")
        ->execute([(string)$user['name'], bin2hex(random_bytes(32)), (int)$invite['id']]);
    $token = (string)$invite['token'];
} else {
    $token = bin2hex(random_bytes(32));
    $pdo->prepare("INSERT INTO room_invites (room_id, email, token, status, display_name, participant_key, request_ip, request_user_agent, requested_at, approved_at)
                   VALUES (?, ?, ?, 'approved', ?, ?, ?, ?, NOW(), NOW())")
        ->execute([$roomId, $email, $token, (string)$user['name'], bin2hex(random_bytes(32)), client_ip(), substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
}
audit_log('room.enter_public', 'room', $roomId);
header('Location: room.php?token=' . urlencode($token));
