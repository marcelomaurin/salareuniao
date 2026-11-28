<?php
/*
 * Número de teste para a página da sala (room.php).
 * Autenticação pelo token do convite aprovado, igual às demais APIs da sala.
 *
 *   GET  /api/test_call.php?token=...                    -> dados do número de teste
 *   POST /api/test_call.php  token=...&number=*0000       -> "disca" o número
 */
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/test_call.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

function tc_out(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') tc_out(['ok' => false, 'error' => 'method_not_allowed'], 405);

$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
if ($token === '') tc_out(['ok' => false, 'error' => 'token_required'], 401);

$st = $pdo->prepare("SELECT i.id, i.room_id, i.status FROM room_invites i WHERE i.token = ? LIMIT 1");
$st->execute([$token]);
$invite = $st->fetch();
if (!$invite || $invite['status'] !== 'approved') tc_out(['ok' => false, 'error' => 'invite_not_approved'], 403);

$settings = test_call_settings($config);
if (!$settings['enabled']) tc_out(['ok' => false, 'error' => 'test_call_disabled'], 404);
$desc = test_call_descriptor($config, '');

if ($method === 'GET') tc_out(['ok' => true, 'test_number' => $desc]);

$number = test_call_normalize_number((string)($_POST['number'] ?? $desc['number']));
if ($number !== test_call_normalize_number($desc['number'])) tc_out(['ok' => false, 'error' => 'number_not_found'], 404);

tc_out(['ok' => true, 'call' => $desc + [
    'call_id' => bin2hex(random_bytes(8)),
    'state' => 'ringing',
    'started_at' => gmdate('c'),
]]);
