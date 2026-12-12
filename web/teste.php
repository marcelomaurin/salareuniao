<?php
declare(strict_types=1);

// Página de verificação da instalação. Mostra detalhes do servidor, então só fica aberta
// enquanto não existe config.php (primeira instalação). Depois disso exige administrador,
// a não ser que config.php libere: 'seguranca' => ['liberar_pagina_teste' => true].
if (is_file(__DIR__ . '/config.php')) {
    $cfgTeste = require __DIR__ . '/config.php';
    $liberada = is_array($cfgTeste) && !empty($cfgTeste['seguranca']['liberar_pagina_teste']);
    if (!$liberada) {
        require __DIR__ . '/lib/bootstrap.php';
        require_admin();
    }
}

header('Content-Type: text/html; charset=utf-8');

$results = [];
$addCheck = static function (string $group, string $name, bool $ok, string $detail, bool $required = true) use (&$results): void {
    $results[] = [
        'group' => $group,
        'name' => $name,
        'ok' => $ok,
        'detail' => $detail,
        'required' => $required,
    ];
};

// 1. PHP & Extensões
$addCheck('PHP', 'Versão do PHP (>= 8.1)', version_compare(PHP_VERSION, '8.1.0', '>='), PHP_VERSION . ' (' . PHP_SAPI . ')');
$addCheck('PHP', 'Extensão PDO', extension_loaded('pdo'), extension_loaded('pdo') ? 'carregada' : 'ausente');
$addCheck('PHP', 'Extensão pdo_pgsql (PostgreSQL)', extension_loaded('pdo_pgsql'), extension_loaded('pdo_pgsql') ? 'carregada' : 'ausente', false);
$addCheck('PHP', 'Extensão pdo_mysql (MySQL)', extension_loaded('pdo_mysql'), extension_loaded('pdo_mysql') ? 'carregada' : 'ausente', false);
$addCheck('PHP', 'Extensão OpenSSL', extension_loaded('openssl'), extension_loaded('openssl') ? OPENSSL_VERSION_TEXT : 'ausente');
$addCheck('PHP', 'Extensão mbstring', extension_loaded('mbstring'), extension_loaded('mbstring') ? 'carregada' : 'ausente');
$addCheck('PHP', 'Extensão json', extension_loaded('json'), extension_loaded('json') ? 'carregada' : 'ausente');
$addCheck('PHP', 'Extensão curl', extension_loaded('curl'), extension_loaded('curl') ? 'carregada' : 'ausente', false);
$addCheck('PHP', 'Extensão session', extension_loaded('session'), extension_loaded('session') ? 'carregada' : 'ausente');

// 2. Arquivos e Permissões
$configPath = __DIR__ . '/config.php';
$localConfigPath = __DIR__ . '/config.local.php';
$dbLibPath = __DIR__ . '/lib/db.php';
$vendorPath = __DIR__ . '/vendor/autoload.php';

$addCheck('Arquivos', 'web/config.php', is_file($configPath), is_file($configPath) ? 'encontrado' : 'ausente (copie de config.example.php)');
$addCheck('Arquivos', 'web/config.local.php', is_file($localConfigPath), is_file($localConfigPath) ? 'encontrado' : 'não criado (opcional)', false);
$addCheck('Arquivos', 'web/lib/db.php', is_file($dbLibPath), is_file($dbLibPath) ? 'encontrado' : 'ausente');
$addCheck('Arquivos', 'vendor/autoload.php (PHPMailer/Composer)', is_file($vendorPath), is_file($vendorPath) ? 'instalado' : 'ausente (execute composer install)', false);
$addCheck('Arquivos', 'Permissão de escrita em web/', is_writable(__DIR__), is_writable(__DIR__) ? 'gravável' : 'somente leitura (admin_system.php precisa gravar config.local.php)', false);

// 3. Banco de Dados
$config = null;
if (is_file($configPath)) {
    try {
        $config = require $configPath;
    } catch (Throwable $e) {
        $addCheck('Banco de Dados', 'Leitura de config.php', false, $e->getMessage());
    }
}

if (is_array($config) && is_file($dbLibPath)) {
    require_once $dbLibPath;
    $dbCfg = $config['db'] ?? [];
    $driver = db_normalize_driver((string)($dbCfg['driver'] ?? 'mysql'));
    $host = (string)($dbCfg['host'] ?? '');
    $port = (int)($dbCfg['port'] ?? ($driver === 'pgsql' ? 5432 : 3306));
    $dbName = (string)($dbCfg['name'] ?? '');
    $dbUser = (string)($dbCfg['user'] ?? '');

    $neededExt = $driver === 'pgsql' ? 'pdo_pgsql' : 'pdo_mysql';
    $addCheck(
        'Banco de Dados',
        'Driver configurado (' . strtoupper($driver) . ')',
        extension_loaded($neededExt),
        sprintf('%s · %s:%d · db=%s · user=%s', $driver, $host, $port, $dbName, $dbUser)
    );

    try {
        $pdo = db_connect($dbCfg);
        $pdo->query('SELECT 1');
        $addCheck('Banco de Dados', 'Conexão PDO + SELECT 1', true, 'conectado com sucesso');

        $requiredTables = ['users', 'api_tokens', 'rooms', 'room_invites', 'room_presence', 'system_parameters'];
        $missing = [];
        foreach ($requiredTables as $tbl) {
            try {
                $pdo->query("SELECT 1 FROM $tbl LIMIT 1");
            } catch (Throwable $te) {
                $missing[] = $tbl;
            }
        }
        $addCheck(
            'Banco de Dados',
            'Tabelas essenciais',
            count($missing) === 0,
            count($missing) === 0 ? 'todas presentes (' . implode(', ', $requiredTables) . ')' : 'ausentes: ' . implode(', ', $missing)
        );

        if (!in_array('users', $missing, true)) {
            $userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
            $addCheck('Banco de Dados', 'Usuários cadastrados', $userCount > 0, $userCount . ' usuário(s) ativo(s)/total', false);
        }
    } catch (Throwable $e) {
        $addCheck('Banco de Dados', 'Conexão PDO + SELECT 1', false, $e->getMessage());
    }
}

// 4. Ambiente Web
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
    || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);
$addCheck('Ambiente Web', 'HTTPS ativo', $isHttps, $isHttps ? 'ativo' : 'não detectado (necessário para WebRTC em produção)', false);

$allRequiredOk = true;
foreach ($results as $r) {
    if ($r['required'] && !$r['ok']) {
        $allRequiredOk = false;
        break;
    }
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Teste de Requisitos · Sala Reunião</title>
  <style>
    body { font-family: Arial, sans-serif; margin: 24px; background: #f1f5f9; color: #0f172a; }
    .card { max-width: 900px; margin: 0 auto; background: #fff; border: 1px solid #cbd5e1; border-radius: 12px; padding: 24px; box-shadow: 0 2px 8px rgba(0,0,0,0.04); }
    h1 { margin-top: 0; font-size: 1.5rem; }
    h2 { margin-top: 22px; margin-bottom: 8px; font-size: 1.05rem; color: #334155; border-bottom: 2px solid #e2e8f0; padding-bottom: 4px; }
    .banner { padding: 12px 16px; border-radius: 8px; font-weight: bold; margin-bottom: 16px; }
    .banner.ok { background: #dcfce7; color: #166534; }
    .banner.bad { background: #fee2e2; color: #991b1b; }
    .row { display: grid; grid-template-columns: 260px 110px 1fr; gap: 12px; padding: 8px 4px; border-bottom: 1px solid #f1f5f9; font-size: 0.92rem; align-items: center; }
    .status-ok { color: #15803d; font-weight: bold; }
    .status-warn { color: #b45309; font-weight: bold; }
    .status-fail { color: #b91c1c; font-weight: bold; }
    .meta { margin-top: 18px; font-size: 0.82rem; color: #64748b; }
    @media (max-width: 680px) { .row { grid-template-columns: 1fr; gap: 4px; } }
  </style>
</head>
<body>
  <div class="card">
    <h1>Teste de Requisitos · Sala Reunião</h1>
    <div class="banner <?= $allRequiredOk ? 'ok' : 'bad' ?>">
      <?= $allRequiredOk ? 'Todos os requisitos obrigatórios foram atendidos.' : 'Existem requisitos obrigatórios pendentes.' ?>
    </div>

    <?php
    $currentGroup = '';
    foreach ($results as $r):
        if ($r['group'] !== $currentGroup):
            $currentGroup = $r['group'];
            echo '<h2>' . htmlspecialchars($currentGroup, ENT_QUOTES, 'UTF-8') . '</h2>';
        endif;
        $cls = $r['ok'] ? 'status-ok' : ($r['required'] ? 'status-fail' : 'status-warn');
        $lbl = $r['ok'] ? 'OK' : ($r['required'] ? 'FALHOU' : 'AVISO');
    ?>
      <div class="row">
        <strong><?= htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') ?></strong>
        <span class="<?= $cls ?>"><?= $lbl ?></span>
        <span><?= htmlspecialchars($r['detail'], ENT_QUOTES, 'UTF-8') ?></span>
      </div>
    <?php endforeach; ?>

    <div class="meta">
      Document Root: <?= htmlspecialchars((string)($_SERVER['DOCUMENT_ROOT'] ?? '-'), ENT_QUOTES, 'UTF-8') ?> |
      Script: <?= htmlspecialchars(__FILE__, ENT_QUOTES, 'UTF-8') ?>
    </div>
  </div>
</body>
</html>
