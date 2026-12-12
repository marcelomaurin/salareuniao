<?php
declare(strict_types=1);

/**
 * Entrada para outro sistema disparar um fluxo do Portal com gatilho "Chamada de outro sistema".
 *
 *   POST api/portal_flow_hook.php?site=<slug>&fluxo=<id>
 *   Cabeçalho X-Chave: <chave mostrada na tela do fluxo>   (ou ?chave=)
 *   Corpo: JSON qualquer. No fluxo, use {{dados:campo}} ou {{dados:campo.subcampo}}.
 */

define('IS_API', true);
require __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/portal.php';
require_once __DIR__ . '/../lib/portal_extensions.php';
header('Content-Type: application/json; charset=utf-8');

$out = static function (array $d, int $code = 200): void {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $out(['ok' => false, 'error' => 'use_post'], 405);
}
portal_flows_ensure_schema($pdo);
$portal = portal_find($pdo, (string)($_GET['site'] ?? ''));
$wfId = (int)($_GET['fluxo'] ?? 0);
$st = $pdo->prepare("SELECT * FROM portal_workflows WHERE id = ? AND portal_id = ? AND trigger_type = 'webhook'");
$st->execute([$wfId, (int)($portal['id'] ?? 0)]);
$wf = $portal ? $st->fetch() : null;
$key = (string)($_SERVER['HTTP_X_CHAVE'] ?? $_GET['chave'] ?? '');
$expected = (string)(portal_flow_config($wf ?: [])['chave'] ?? '');
if (!$wf || $expected === '' || !hash_equals($expected, $key)) {
    $out(['ok' => false, 'error' => 'not_found'], 404);
}
if (empty($wf['active'])) {
    $out(['ok' => false, 'error' => 'flow_paused'], 409);
}
$raw = file_get_contents('php://input', false, null, 0, 262144);
$data = json_decode((string)$raw, true);
if ($raw !== '' && !is_array($data)) {
    $out(['ok' => false, 'error' => 'invalid_json'], 400);
}
$ctx = array_merge(portal_flow_base_context($portal, null, 'webhook'), ['dados' => $data ?: [], 'origem_ip' => client_ip()]);
$jobId = portal_flow_enqueue($pdo, (int)$portal['id'], (int)$wf['id'], 'workflow', ['ctx' => $ctx], null);
audit_log('portal.flow_webhook', 'portal', (int)$portal['id'], ['workflow_id' => (int)$wf['id'], 'job' => $jobId]);
$out(['ok' => true, 'fila' => $jobId]);
