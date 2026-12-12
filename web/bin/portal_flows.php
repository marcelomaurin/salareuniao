<?php
declare(strict_types=1);

/**
 * Agendador dos fluxos do Portal. Agende no cron a cada minuto:
 *   * * * * * php /var/www/salareuniao/web/bin/portal_flows.php >> /var/log/salareuniao-fluxos.log 2>&1
 *
 * - fluxos agendados (todo dia, semana, mês ou a cada N horas);
 * - lembretes de data de coluna, tarefas perto do prazo e atrasadas;
 * - lembretes e prazo vencido das aprovações;
 * - processa a fila (com novas tentativas para o que falhou).
 *
 * Sem o cron, a fila ainda roda logo depois de cada página do portal, mas agendamentos,
 * datas e prazos de aprovação só andam com o cron.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("somente linha de comando\n");
}
define('IS_API', true);
require __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/portal.php';
require_once __DIR__ . '/../lib/portal_extensions.php';

// Uma execução por vez
$lock = fopen(sys_get_temp_dir() . '/salareuniao_portal_flows.lock', 'c');
if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$t = portal_flow_tick($pdo);
// Busca: indexa o conteúdo de documentos novos ou com versão nova
$idx = portal_search_index_pending($pdo, null, 20);
if ((int)date('i') === 0) portal_search_cleanup($pdo);
if ($idx > 0) echo '[' . date('c') . "] busca: {$idx} documento(s) indexado(s)\n";
$n = portal_flow_process_queue($pdo, 200, 55);
if ($n > 0 || array_sum($t) > 0) {
    echo '[' . date('c') . '] fila: ' . $n . ' trabalho(s); agendados: ' . $t['agendados'] . '; datas: ' . $t['datas']
        . '; tarefas: ' . $t['tarefas'] . '; lembretes de aprovação: ' . $t['lembretes'] . '; aprovações vencidas: ' . $t['vencidas'] . "\n";
}
