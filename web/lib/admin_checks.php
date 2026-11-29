<?php
/** Verificações de ambiente usadas em Configurações > Diagnóstico e em Testes. */

function admin_db_label(array $config): string {
    $drv = function_exists('db_normalize_driver') ? db_normalize_driver((string)($config['db']['driver'] ?? 'mysql')) : (string)($config['db']['driver'] ?? 'mysql');
    return $drv === 'pgsql' ? 'PostgreSQL' : 'MySQL';
}

function admin_environment_checks(PDO $pdo, array $config): array {
    $label = admin_db_label($config);
    $pdoExt = $label === 'PostgreSQL' ? 'pdo_pgsql' : 'pdo_mysql';
    $checks = [];
    $checks[] = ['PHP >= 8.1', version_compare(PHP_VERSION, '8.1.0', '>='), PHP_VERSION];
    $checks[] = ['Driver PDO (' . $label . ')', extension_loaded($pdoExt), extension_loaded($pdoExt) ? 'carregado' : 'ausente'];
    $checks[] = ['OpenSSL', extension_loaded('openssl'), extension_loaded('openssl') ? 'carregado' : 'ausente'];
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $checks[] = ['HTTPS', $isHttps, $isHttps ? 'ativo' : 'não detectado'];
    try { $pdo->query('SELECT 1'); $db = true; } catch (Throwable $e) { $db = false; }
    $checks[] = ['Banco ' . $label, $db, $db ? 'conectado' : 'falha'];

    $turn = $config['webrtc']['turn'] ?? [];
    $turnOk = !empty($turn['enabled']) && !empty($turn['secret']) && !empty($turn['urls']) && $turn['secret'] !== 'TROQUE_POR_UM_SEGREDO_FORTE';
    $checks[] = ['TURN configurado', $turnOk, $turnOk ? 'habilitado' : 'pendente'];
    $base = (string)($config['app']['base_url'] ?? '');
    $checks[] = ['Base URL HTTPS', str_starts_with($base, 'https://'), $base ?: 'não configurada'];
    $ws = $config['websocket'] ?? [];
    $wsUrl = (string)($ws['public_url'] ?? '');
    $wsOk = !empty($ws['enabled']) && str_starts_with($wsUrl, 'wss://') && !empty($ws['http_host']) && !empty($ws['listen_port']);
    $checks[] = ['WebSocket', $wsOk, $wsOk ? $wsUrl : 'pendente'];

    require_once __DIR__ . '/db_versions.php';
    $dbv = db_current_version($pdo);
    $dbErr = (string)(get_system_parameter(DB_VERSION_ERROR_KEY, '') ?? '');
    $checks[] = ['Versão do banco', version_compare($dbv, APP_VERSION, '>=') && $dbErr === '',
        'banco ' . $dbv . ' · aplicação ' . APP_VERSION . ($dbErr !== '' ? ' · erro: ' . $dbErr : '')];

    $checks = array_merge($checks, admin_broadcast_checks($config), admin_mail_checks($config));
    return $checks;
}

function admin_mail_checks(array $config): array {
    if (function_exists('mail_diagnostic_checks')) return mail_diagnostic_checks($config);
    $mailCfg = $config['mail'] ?? [];
    $vendorOk = is_file(dirname(__DIR__) . '/vendor/autoload.php');
    $smtpOk = ($mailCfg['driver'] ?? 'smtp') === 'smtp' && !empty($mailCfg['host']) && !empty($mailCfg['from'])
        && (($mailCfg['auth'] ?? false) === false || (!empty($mailCfg['username']) && !empty($mailCfg['password']) && $mailCfg['password'] !== 'ALTERE_AQUI'));
    return [
        ['PHPMailer', $vendorOk, $vendorOk ? 'instalado' : 'execute composer install em web/'],
        ['SMTP configurado', $smtpOk, $smtpOk ? (string)$mailCfg['host'] : 'pendente'],
    ];
}

function admin_broadcast_checks(array $config): array {
    require_once __DIR__ . '/broadcast.php';
    $bcCfg = broadcast_config($config);
    $checks = [['Transporte de mídia', true, broadcast_active($config) ? 'broadcast (bcastd)' : 'p2p (WebRTC mesh)']];
    if ($bcCfg['enabled']) {
        $h = broadcast_health($config);
        $checks[] = ['Serviço broadcast', $h['ok'], $h['ok']
            ? ('online · salas ' . ($h['metrics']['bcast_rooms'] ?? '0') . ' · clientes ' . ($h['metrics']['bcast_clients'] ?? '0'))
            : ('sem resposta em ' . $bcCfg['internal_host'] . ':' . $bcCfg['internal_port'] . ' (' . $h['error'] . ')')];
        $checks[] = ['Broadcast URL WSS', str_starts_with($bcCfg['public_url'], 'wss://'), $bcCfg['public_url'] ?: 'não configurada'];
    }
    return $checks;
}

function admin_render_checks(array $checks): void {
    foreach ($checks as $c): ?>
      <div class="sr-check-row">
        <strong><?= e($c[0]) ?></strong>
        <span><span class="<?= $c[1] ? 'sr-status-ok' : 'sr-status-bad' ?>"><?= $c[1] ? 'OK' : 'PENDENTE' ?></span></span>
        <span class="sr-check-val"><?= e((string)$c[2]) ?></span>
      </div>
    <?php endforeach;
}
