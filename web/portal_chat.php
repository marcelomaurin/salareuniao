<?php
declare(strict_types=1);

/*
 * Conversas do Portal (JSON).
 *   GET  portal_chat.php?site=<slug>&channel=<id>&after=<id>  -> novas mensagens
 *   POST portal_chat.php?site=<slug>&channel=<id> (message, csrf) -> envia
 * Roda como API leve (sem o auto-provisionamento das páginas), mas com a sessão web.
 */

define('IS_API', true);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/portal.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name($config['app']['session_name'] ?? 'MAURINSOFTSESSID');
    @session_start(['read_and_close' => $_SERVER['REQUEST_METHOD'] !== 'POST']);
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function portal_chat_out(int $code, array $data): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$user = current_user();
if (!$user) portal_chat_out(401, ['error' => 'Sessão expirada. Recarregue a página.']);

$portal = portal_find($pdo, (string)($_GET['site'] ?? ''));
$role = $portal ? portal_role($pdo, $user, $portal) : null;
if (!$portal || $role === null) portal_chat_out(403, ['error' => 'Sem acesso a este site.']);

$st = $pdo->prepare('SELECT * FROM portal_channels WHERE id = ? AND portal_id = ?');
$st->execute([(int)($_GET['channel'] ?? 0), (int)$portal['id']]);
$channel = $st->fetch();
if (!$channel) portal_chat_out(404, ['error' => 'Canal não encontrado.']);
if (!portal_user_can_access_channel($pdo, $channel, (int)$user['id'])) {
    portal_chat_out(403, ['error' => 'Você não participa desta conversa específica.']);
}
$channelId = (int)$channel['id'];

$fmt = static function (array $m): array {
    return [
        'id' => (int)$m['id'],
        'user_id' => (int)$m['user_id'],
        'display_name' => (string)$m['display_name'],
        'message' => (string)$m['message'],
        'created_at_fmt' => portal_fmt_date((string)$m['created_at']),
    ];
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) portal_chat_out(403, ['error' => 'Token de segurança inválido. Recarregue a página.']);
    $msg = trim((string)($_POST['message'] ?? ''));
    if ($msg === '') portal_chat_out(400, ['error' => 'Mensagem vazia.']);
    $msg = mb_substr($msg, 0, 4000);
    $pdo->prepare('INSERT INTO portal_messages (channel_id, user_id, display_name, message) VALUES (?, ?, ?, ?)')
        ->execute([$channelId, $user['id'], $user['name'], $msg]);
    $id = portal_last_id($pdo, 'portal_messages');
    $st = $pdo->prepare('SELECT * FROM portal_messages WHERE id = ?');
    $st->execute([$id]);
    portal_chat_out(200, ['message' => $fmt($st->fetch())]);
}

$after = max(0, (int)($_GET['after'] ?? 0));
$st = $pdo->prepare('SELECT id, user_id, display_name, message, created_at FROM portal_messages WHERE channel_id = ? AND id > ? ORDER BY id LIMIT 200');
$st->execute([$channelId, $after]);
portal_chat_out(200, ['messages' => array_map($fmt, $st->fetchAll())]);
