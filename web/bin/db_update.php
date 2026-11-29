<?php
declare(strict_types=1);

/**
 * Versão do banco de dados.
 *
 *   php bin/db_update.php            mostra a versão do banco, a da aplicação e o que falta
 *   php bin/db_update.php --aplicar  aplica agora o que falta (o site também aplica
 *                                    sozinho no primeiro acesso após a atualização)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("somente linha de comando\n");
}
define('IS_API', true);
require __DIR__ . '/../lib/bootstrap.php'; // o bootstrap já aplica o que estiver pendente
require_once __DIR__ . '/../lib/db_versions.php';

if (in_array('--aplicar', $argv, true)) {
    $r = db_apply_pending_versions($pdo, true);
    echo $r['ok'] ? "ok\n" : 'ERRO: ' . $r['error'] . "\n";
}
$pend = db_pending_versions($pdo);
echo 'Aplicação: ' . APP_VERSION . "\n";
echo 'Banco:     ' . db_current_version($pdo) . "\n";
echo 'Pendentes: ' . ($pend ? implode(', ', $pend) : 'nenhuma') . "\n";
$err = (string)(get_system_parameter(DB_VERSION_ERROR_KEY, '') ?? '');
if ($err !== '') echo 'Último erro: ' . $err . "\n";
exit($err === '' ? 0 : 1);
