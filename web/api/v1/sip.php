<?php
require __DIR__ . '/_bootstrap.php';
api_require_method('GET', 'POST');
$u = api_user($pdo);
$me = (int)($u['id'] ?? 0);

function sip_get_param(PDO $pdo, string $key, string $default = ''): string {
    try {
        $st = $pdo->prepare('SELECT param_value FROM system_parameters WHERE param_key = ? LIMIT 1');
        $st->execute([$key]);
        $val = $st->fetchColumn();
        return ($val !== false && $val !== null) ? (string)$val : $default;
    } catch (Throwable $e) {
        return $default;
    }
}

function sip_set_param(PDO $pdo, string $key, string $val): void {
    try {
        if (db_is_pgsql($pdo)) {
            $pdo->prepare('INSERT INTO system_parameters (param_key, param_value) VALUES (?, ?) ON CONFLICT (param_key) DO UPDATE SET param_value = EXCLUDED.param_value')
                ->execute([$key, $val]);
        } else {
            $pdo->prepare('INSERT INTO system_parameters (param_key, param_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE param_value = VALUES(param_value)')
                ->execute([$key, $val]);
        }
    } catch (Throwable $e) {}
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($u['role'] ?? '') !== 'admin') {
        api_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
    $in = api_input();
    if (isset($in['enabled'])) sip_set_param($pdo, 'sip.enabled', !empty($in['enabled']) ? '1' : '0');
    if (isset($in['server_uri'])) sip_set_param($pdo, 'sip.server_uri', trim((string)$in['server_uri']));
    if (isset($in['realm'])) sip_set_param($pdo, 'sip.realm', trim((string)$in['realm']));
    if (isset($in['sip_port'])) sip_set_param($pdo, 'sip.port', (string)(int)$in['sip_port']);
    if (isset($in['rtp_port'])) sip_set_param($pdo, 'sip.rtp_port', (string)(int)$in['rtp_port']);
    api_json(['ok' => true]);
}

$ramal = '';
try {
    $stR = $pdo->prepare('SELECT ramal FROM users WHERE id = ? LIMIT 1');
    $stR->execute([$me]);
    $ramal = trim((string)($stR->fetchColumn() ?: ''));
} catch (Throwable $e) {}

$host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
$hostOnly = explode(':', $host)[0];
$sipPort = (int)sip_get_param($pdo, 'sip.port', '5060');
$rtpPort = (int)sip_get_param($pdo, 'sip.rtp_port', '42000');
$enabled = sip_get_param($pdo, 'sip.enabled', '1') === '1';
$serverUri = trim(sip_get_param($pdo, 'sip.server_uri', ''));
if ($serverUri === '') {
    $serverUri = 'sip:' . $hostOnly . ':' . $sipPort;
}
$realm = trim(sip_get_param($pdo, 'sip.realm', 'salareuniao'));
if ($realm === '') $realm = 'salareuniao';

api_json([
    'ok' => true,
    'sip' => [
        'enabled'    => $enabled,
        'server_uri' => $serverUri,
        'realm'      => $realm,
        'sip_port'   => $sipPort,
        'rtp_port'   => $rtpPort,
        'ramal'      => $ramal !== '' ? $ramal : (string)$me,
        'username'   => $ramal !== '' ? $ramal : (string)$me,
    ],
]);
