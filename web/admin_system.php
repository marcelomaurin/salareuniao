<?php
require __DIR__.'/lib/bootstrap.php';
require_once __DIR__.'/lib/mailer.php';
require_once __DIR__.'/lib/doctor_ai.php';
if (is_file(__DIR__.'/lib/mail_admin.php')) require_once __DIR__.'/lib/mail_admin.php';
require_once __DIR__.'/lib/admin_layout.php';
require_once __DIR__.'/lib/admin_settings.php';
require_once __DIR__.'/lib/admin_checks.php';
require_once __DIR__.'/lib/ssl_admin.php';
$admin = require_admin();

$types  = admin_settings_types($config);
$groups = admin_settings_groups();
$tipo   = (string)($_GET['tipo'] ?? 'diagnostico');
if (!isset($types[$tipo])) $tipo = 'diagnostico';
$type = $types[$tipo];

$result = null;      // ['ok'=>bool,'msg'=>string]
$mailResult = null;
$action = (string)($_POST['action'] ?? '');

/* ---------- Banco de Dados ---------- */
$activeDriver = db_normalize_driver((string)($config['db']['driver'] ?? 'mysql'));
$dbForm = [
    'driver' => $activeDriver,
    'host' => (string)($config['db']['host'] ?? 'localhost'),
    'port' => (int)($config['db']['port'] ?? ($activeDriver === 'pgsql' ? 5432 : 3306)),
    'name' => (string)($config['db']['name'] ?? ''),
    'user' => (string)($config['db']['user'] ?? ''),
];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tipo === 'banco' && $action === 'save_db') {
    verify_csrf();
    $selDriver = db_normalize_driver((string)($_POST['db_driver'] ?? 'mysql'));
    $selPort = (int)($_POST['db_port'] ?? 0);
    $selPass = (string)($_POST['db_pass'] ?? '');
    $finalPass = ($selPass !== '') ? $selPass : (string)($config['db']['pass'] ?? '');
    $dbForm = [
        'driver' => $selDriver,
        'host' => trim((string)($_POST['db_host'] ?? 'localhost')),
        'port' => $selPort > 0 ? $selPort : ($selDriver === 'pgsql' ? 5432 : 3306),
        'name' => trim((string)($_POST['db_name'] ?? '')),
        'user' => trim((string)($_POST['db_user'] ?? '')),
    ];
    try {
        // A conexão é validada antes de gravar
        $testPdo = db_connect(array_merge($dbForm, ['pass' => $finalPass, 'charset' => 'utf8mb4']));
        $testPdo->query('SELECT 1');
        $localPhp = "<?php\n"
            . "define('DB_DRIVER', " . var_export($dbForm['driver'], true) . ");\n"
            . "define('DB_HOST', " . var_export($dbForm['host'], true) . ");\n"
            . "define('DB_PORT', " . var_export($dbForm['port'], true) . ");\n"
            . "define('DB_NAME', " . var_export($dbForm['name'], true) . ");\n"
            . "define('DB_USER', " . var_export($dbForm['user'], true) . ");\n"
            . "define('DB_PASS', " . var_export($finalPass, true) . ");\n";
        if (file_put_contents(__DIR__ . '/config.local.php', $localPhp) === false) {
            throw new RuntimeException('Não foi possível gravar web/config.local.php (verifique permissões).');
        }
        audit_log('update_db_config', 'system', 'database', ['driver' => $dbForm['driver'], 'host' => $dbForm['host'], 'name' => $dbForm['name']]);
        $result = ['ok' => true, 'msg' => 'Conexão validada e configuração salva em config.local.php (' . strtoupper($dbForm['driver']) . ').'];
    } catch (Throwable $e) {
        $result = ['ok' => false, 'msg' => 'Erro ao conectar (' . ($dbForm['driver'] === 'pgsql' ? 'PostgreSQL' : 'MySQL') . '): ' . $e->getMessage() . ' Nada foi gravado.'];
    }
}

/* ---------- IA Doctor ---------- */
$doctorCfg = $tipo === 'doctor' ? doctor_ai_load_config($pdo) : [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tipo === 'doctor' && $action === 'save_doctor_ai') {
    verify_csrf();
    $doctorCfg = [
        'enabled' => !empty($_POST['doctor_enabled']),
        'endpoint_url' => trim((string)($_POST['doctor_endpoint_url'] ?? 'http://172.17.241.200/chatbot/api')),
        'model_name' => trim((string)($_POST['doctor_model_name'] ?? '')),
        'api_key' => trim((string)($_POST['doctor_api_key'] ?? '')) !== '' ? trim((string)($_POST['doctor_api_key'] ?? '')) : (string)$doctorCfg['api_key'],
        'temperature' => max(0.0, min(2.0, (float)($_POST['doctor_temperature'] ?? 0.7))),
        'max_tokens' => max(64, min(32768, (int)($_POST['doctor_max_tokens'] ?? 1024))),
        'timeout' => max(5, min(1800, (int)($_POST['doctor_timeout'] ?? 300))),
        'system_prompt' => trim((string)($_POST['doctor_system_prompt'] ?? '')),
    ];
    $uid = (int)$admin['id'];
    doctor_ai_save_param($pdo, 'doctor.enabled', $doctorCfg['enabled'] ? '1' : '0', 'boolean', $uid);
    doctor_ai_save_param($pdo, 'doctor.endpoint_url', $doctorCfg['endpoint_url'], 'string', $uid);
    doctor_ai_save_param($pdo, 'doctor.model_name', $doctorCfg['model_name'], 'string', $uid);
    doctor_ai_save_param($pdo, 'doctor.api_key', $doctorCfg['api_key'], 'string', $uid);
    doctor_ai_save_param($pdo, 'doctor.temperature', (string)$doctorCfg['temperature'], 'string', $uid);
    doctor_ai_save_param($pdo, 'doctor.max_tokens', (string)$doctorCfg['max_tokens'], 'integer', $uid);
    doctor_ai_save_param($pdo, 'doctor.timeout', (string)$doctorCfg['timeout'], 'integer', $uid);
    doctor_ai_save_param($pdo, 'doctor.system_prompt', $doctorCfg['system_prompt'], 'string', $uid);
    audit_log('update_doctor_ai', 'system_parameters', 'doctor', ['endpoint' => $doctorCfg['endpoint_url'], 'model' => $doctorCfg['model_name'], 'enabled' => $doctorCfg['enabled']]);
    $result = ['ok' => true, 'msg' => 'Configurações do usuário IA Doctor salvas.'];
}
$doctorModels = $tipo === 'doctor' ? doctor_ai_fetch_models($doctorCfg) : [];

/* ---------- E-mail (quando lib/mail_admin.php existir) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tipo === 'email' && function_exists('admin_handle_mail_settings_post')) {
    $mailResult = admin_handle_mail_settings_post($config, $admin);
}

/* ---------- Ambiente (logo e nome do site) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tipo === 'ambiente' && $action === 'save_ambiente') {
    verify_csrf();
    $brand = trim((string)($_POST['site_brand'] ?? ''));
    $product = trim((string)($_POST['site_product'] ?? ''));
    if ($brand === '' || mb_strlen($brand) > 60 || mb_strlen($product) > 80) {
        $result = ['ok' => false, 'msg' => 'Informe a marca (até 60 caracteres) e o nome do sistema (até 80).'];
    } else {
        [$okLogo, $msgLogo] = !empty($_POST['remove_logo']) ? site_logo_remove() : site_logo_save($_FILES['site_logo'] ?? []);
        $okText = set_system_parameter('site.brand', $brand, 'string', 'Marca exibida no site', (int)$admin['id'])
               && set_system_parameter('site.product', $product, 'string', 'Nome do sistema exibido no site', (int)$admin['id']);
        audit_log('update_system_parameter', 'system_parameters', 'site.branding', ['brand' => $brand, 'product' => $product, 'logo' => $msgLogo]);
        $result = ['ok' => $okLogo && $okText, 'msg' => !$okText ? 'Não foi possível gravar o nome. Verifique a tabela system_parameters.'
            : ($okLogo ? trim('Ambiente salvo. ' . $msgLogo) : $msgLogo)];
        if ($okLogo && $okText) {
            header('Location: admin_system.php?tipo=ambiente&salvo=1');
            exit;
        }
    }
}
if ($tipo === 'ambiente' && !empty($_GET['salvo']) && !$result) $result = ['ok' => true, 'msg' => 'Ambiente salvo.'];

/* ---------- Parâmetros genéricos (Sala, Chat) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save_settings' && $type['fields']) {
    verify_csrf();
    [$ok, $msg] = admin_settings_save($type, $_POST, (int)$admin['id']);
    $result = ['ok' => $ok, 'msg' => $msg];
}

/* ---------- Certificado (Let's Encrypt) ---------- */
$sslResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tipo === 'certificado') {
    $sslResult = ssl_handle_post($config, $admin);
    if ($sslResult) $result = ['ok' => $sslResult['ok'], 'msg' => $sslResult['msg']];
}
$sslCfg = $tipo === 'certificado' ? ssl_settings() : [];
$sslStatus = $tipo === 'certificado' ? ssl_status($config, $sslCfg['domain']) : [];

$checks = $tipo === 'diagnostico' ? admin_environment_checks($pdo, $config) : [];
$allOk = true; foreach ($checks as $c) $allOk = $allOk && $c[1];

admin_layout_start('Configurações', 'admin_system.php', $admin,
    'Escolha o tipo de configuração para ver e alterar suas opções.',
    ['admin_tests.php' => '🧪 Testes', 'admin.php' => '← Voltar à administração']);
?>
<div class="sr-settings">
  <!-- Seletor de tipo -->
  <nav class="sr-type-nav" aria-label="Tipos de configuração">
    <select class="sr-type-select" onchange="location.href='admin_system.php?tipo='+this.value">
      <?php foreach ($groups as $g => $gLabel): ?>
        <optgroup label="<?= e($gLabel) ?>">
          <?php foreach ($types as $k => $t): if ($t['group'] !== $g) continue; ?>
            <option value="<?= e($k) ?>" <?= $k === $tipo ? 'selected' : '' ?>><?= e($t['label']) ?></option>
          <?php endforeach; ?>
        </optgroup>
      <?php endforeach; ?>
    </select>
    <div class="panel" style="padding: 14px;">
      <?php foreach ($groups as $g => $gLabel): ?>
        <div class="sr-type-group"><?= e($gLabel) ?></div>
        <?php foreach ($types as $k => $t): if ($t['group'] !== $g) continue; ?>
          <a class="sr-type-link<?= $k === $tipo ? ' on' : '' ?>" href="admin_system.php?tipo=<?= e($k) ?>"><span><?= $t['icon'] ?></span><?= e($t['label']) ?></a>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </div>
  </nav>

  <!-- Opções do tipo selecionado -->
  <section>
    <div class="panel">
      <h2 style="margin-bottom: 4px;"><?= $type['icon'] ?> <?= e($type['label']) ?></h2>
      <p class="muted" style="margin: 0;"><?= e($groups[$type['group']]) ?> · <?= e($type['desc']) ?></p>
    </div>

    <?php if ($result): ?><p class="<?= $result['ok'] ? 'ok' : 'err' ?>"><?= e($result['msg']) ?></p><?php endif; ?>

    <?php if ($tipo === 'diagnostico'): ?>
      <p class="<?= $allOk ? 'ok' : 'err' ?>"><?= $allOk ? 'Configuração básica pronta para teste.' : 'Existem itens pendentes antes do teste externo.' ?></p>
      <div class="panel">
        <h2>Diagnóstico de produção</h2>
        <?php admin_render_checks($checks); ?>
      </div>
      <p class="muted">Para executar testes (banco, e-mail, IA Doctor, WebRTC, broadcast), use <a href="admin_tests.php">Testes</a>.</p>

    <?php elseif ($tipo === 'ambiente'): ?>
      <div class="panel">
        <h2>Identidade do site</h2>
        <form method="post" action="admin_system.php?tipo=ambiente" enctype="multipart/form-data">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="save_ambiente">
          <div class="sr-form-grid">
            <div class="sr-field"><label class="sr-label" for="site_brand">Marca (texto em destaque)</label>
              <input type="text" id="site_brand" name="site_brand" maxlength="60" required value="<?= e(site_brand()) ?>" oninput="ambPreview()"></div>
            <div class="sr-field"><label class="sr-label" for="site_product">Nome do sistema</label>
              <input type="text" id="site_product" name="site_product" maxlength="80" value="<?= e(site_product()) ?>" oninput="ambPreview()"></div>
          </div>
          <div class="sr-field">
            <label class="sr-label" for="site_logo">Logo (PNG, JPG, WEBP ou GIF, até 1 MB; de preferência quadrado)</label>
            <input type="file" id="site_logo" name="site_logo" accept="image/png,image/jpeg,image/webp,image/gif" onchange="ambPreview(this)">
            <?php if (site_logo_url()): ?>
              <label class="sr-switch" style="margin-top: 8px;"><input type="checkbox" name="remove_logo" value="1"> Remover o logo e voltar a usar a inicial da marca</label>
            <?php endif; ?>
          </div>
          <div class="sr-field">
            <span class="sr-label">Prévia do cabeçalho</span>
            <div style="display: flex; align-items: center; gap: 12px; padding: 14px 16px; border: 1px solid var(--border-glass); border-radius: 12px; background: rgba(255,255,255,.02);">
              <span id="ambLogo"><?= site_logo_html() ?></span>
              <div class="sr-brand-title" style="font-weight: 700; font-size: 1.2rem;"><span id="ambBrand"><?= e(site_brand()) ?></span> <span id="ambProduct" style="font-weight: 400; color: var(--primary);"><?= e(site_product()) ?></span></div>
            </div>
            <p class="sr-hint">Aparece no topo de todas as páginas, na tela de login, no título da aba do navegador e como ícone da aba.</p>
          </div>
          <button type="submit" class="sr-btn sr-btn-primary">Salvar Ambiente</button>
        </form>
      </div>
      <script>
        function ambPreview(input) {
          document.getElementById('ambBrand').textContent = document.getElementById('site_brand').value;
          document.getElementById('ambProduct').textContent = document.getElementById('site_product').value;
          const box = document.querySelector('#ambLogo .sr-brand-logo');
          if (input && input.files && input.files[0] && box) {
            const url = URL.createObjectURL(input.files[0]);
            box.className = 'sr-brand-logo sr-brand-logo-img';
            box.innerHTML = '';
            const img = document.createElement('img'); img.src = url; img.alt = '';
            box.appendChild(img);
          } else if (box && !box.querySelector('img')) {
            box.textContent = (document.getElementById('site_brand').value.trim().charAt(0) || 'M').toUpperCase();
          }
        }
      </script>

    <?php elseif ($tipo === 'banco'): ?>
      <div class="panel">
        <h2>Conexão</h2>
        <form method="post" action="admin_system.php?tipo=banco">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="save_db">
          <div class="sr-form-grid">
            <div class="sr-field">
              <label class="sr-label" for="db_driver">Tipo de banco</label>
              <select id="db_driver" name="db_driver" onchange="document.getElementById('db_port').value = (this.value === 'pgsql' ? 5432 : 3306);">
                <option value="pgsql" <?= $dbForm['driver'] === 'pgsql' ? 'selected' : '' ?>>PostgreSQL (pgsql)</option>
                <option value="mysql" <?= $dbForm['driver'] === 'mysql' ? 'selected' : '' ?>>MySQL / MariaDB (mysql)</option>
              </select>
            </div>
            <div class="sr-field"><label class="sr-label" for="db_host">Host</label><input type="text" id="db_host" name="db_host" value="<?= e($dbForm['host']) ?>"></div>
            <div class="sr-field"><label class="sr-label" for="db_port">Porta</label><input type="number" id="db_port" name="db_port" value="<?= e((string)$dbForm['port']) ?>"></div>
            <div class="sr-field"><label class="sr-label" for="db_name">Banco (database)</label><input type="text" id="db_name" name="db_name" value="<?= e($dbForm['name']) ?>"></div>
            <div class="sr-field"><label class="sr-label" for="db_user">Usuário</label><input type="text" id="db_user" name="db_user" value="<?= e($dbForm['user']) ?>"></div>
            <div class="sr-field"><label class="sr-label" for="db_pass">Senha (vazio = manter)</label><input type="password" id="db_pass" name="db_pass" placeholder="••••••••" autocomplete="new-password"></div>
          </div>
          <p class="sr-hint" style="margin-bottom: 14px;">Ao salvar, a conexão é testada primeiro. Se falhar, nada é gravado.</p>
          <button type="submit" class="sr-btn sr-btn-primary">Salvar banco de dados</button>
        </form>
      </div>

    <?php elseif ($tipo === 'doctor'): ?>
      <div class="panel">
        <h2>Usuário IA · Doctor</h2>
        <form method="post" action="admin_system.php?tipo=doctor">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="save_doctor_ai">
          <div class="sr-field">
            <label class="sr-switch"><input type="checkbox" name="doctor_enabled" value="1" <?= !empty($doctorCfg['enabled']) ? 'checked' : '' ?>> Ativar resposta automática do usuário IA <strong>Doctor</strong> nas conversas</label>
          </div>
          <div class="sr-form-grid">
            <div class="sr-field"><label class="sr-label" for="doctor_endpoint_url">Endpoint URL (compatível com OpenAI)</label>
              <input type="text" id="doctor_endpoint_url" name="doctor_endpoint_url" value="<?= e($doctorCfg['endpoint_url']) ?>" placeholder="http://172.17.241.200/chatbot/api"></div>
            <div class="sr-field"><label class="sr-label" for="doctor_model_name">Modelo / projeto</label>
              <?php if (!empty($doctorModels)): $foundCur = false; ?>
                <select id="doctor_model_name" name="doctor_model_name">
                  <?php foreach ($doctorModels as $dm): $sel = ($dm['id'] === $doctorCfg['model_name']); if ($sel) $foundCur = true; ?>
                    <option value="<?= e($dm['id']) ?>" <?= $sel ? 'selected' : '' ?>><?= e($dm['label']) ?></option>
                  <?php endforeach; ?>
                  <?php if (!$foundCur && $doctorCfg['model_name'] !== ''): ?><option value="<?= e($doctorCfg['model_name']) ?>" selected><?= e($doctorCfg['model_name']) ?></option><?php endif; ?>
                </select>
              <?php else: ?>
                <input type="text" id="doctor_model_name" name="doctor_model_name" value="<?= e($doctorCfg['model_name']) ?>" placeholder="projeto-10">
              <?php endif; ?></div>
            <div class="sr-field"><label class="sr-label" for="doctor_api_key">API Key (vazio = manter)</label>
              <input type="password" id="doctor_api_key" name="doctor_api_key" placeholder="••••••••" autocomplete="new-password"></div>
            <div class="sr-field"><label class="sr-label" for="doctor_temperature">Temperatura (0.0 a 2.0)</label>
              <input type="number" step="0.05" min="0" max="2" id="doctor_temperature" name="doctor_temperature" value="<?= e((string)$doctorCfg['temperature']) ?>"></div>
            <div class="sr-field"><label class="sr-label" for="doctor_max_tokens">Máximo de tokens</label>
              <input type="number" min="64" max="32768" id="doctor_max_tokens" name="doctor_max_tokens" value="<?= e((string)$doctorCfg['max_tokens']) ?>"></div>
            <div class="sr-field"><label class="sr-label" for="doctor_timeout">Timeout (segundos)</label>
              <input type="number" min="5" max="1800" id="doctor_timeout" name="doctor_timeout" value="<?= e((string)$doctorCfg['timeout']) ?>"></div>
          </div>
          <div class="sr-field" style="max-width: none;">
            <label class="sr-label" for="doctor_system_prompt">Prompt do sistema</label>
            <textarea id="doctor_system_prompt" name="doctor_system_prompt" rows="4" style="width: 100%;"><?= e($doctorCfg['system_prompt']) ?></textarea>
          </div>
          <button type="submit" class="sr-btn sr-btn-primary">Salvar IA Doctor</button>
          <a href="admin_tests.php#t-doctor" class="sr-btn sr-btn-secondary" style="margin-left: 8px;">Testar em Testes</a>
        </form>
      </div>

    <?php elseif ($tipo === 'email'): ?>
      <?php if (function_exists('admin_render_mail_settings')): ?>
        <?php admin_render_mail_settings($config, $mailResult); ?>
      <?php else: ?>
        <div class="panel">
          <h2>Servidor SMTP</h2>
          <?php admin_render_checks(admin_mail_checks($config)); ?>
          <p class="sr-hint">Hoje o SMTP é definido em <code>config.php</code> (seção <code>mail</code>). O envio de teste fica em <a href="admin_tests.php#t-mail">Testes</a>.</p>
        </div>
      <?php endif; ?>

    <?php elseif ($tipo === 'certificado'):
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        $sslReq = ssl_requirements($config, $sslCfg, $sslStatus);
        $sslReady = !in_array(false, array_map(fn($c) => $c[1], array_slice($sslReq, 0, 4)), true); ?>
      <div class="panel">
        <h2>Situação</h2>
        <?php admin_render_checks(array_values(array_filter([
            ['Esta página aberta por HTTPS', $isHttps, $isHttps ? 'sim' : 'não: câmera, microfone e broadcast ficam bloqueados no navegador'],
            ($sslStatus['certificado'] ?? '') === 'sim'
                ? ['Certificado de ' . $sslCfg['domain'], (int)($sslStatus['dias_restantes'] ?? 0) > 14,
                   'vence em ' . ($sslStatus['vence_em'] ?? '?') . ' (' . ($sslStatus['dias_restantes'] ?? '?') . ' dias) · ' . ($sslStatus['nomes'] ?? '')]
                : ($sslCfg['domain'] !== '' && $sslStatus && !isset($sslStatus['_erro']) ? ['Certificado de ' . $sslCfg['domain'], false, 'ainda não emitido'] : null),
            isset($sslStatus['renovacao_automatica']) ? ['Renovação automática', $sslStatus['renovacao_automatica'] === 'sim', $sslStatus['renovacao_automatica'] === 'sim' ? 'agendada pelo certbot' : 'sem agendamento: use "Renovar agora" ou ative o certbot.timer'] : null,
        ]))); ?>
      </div>

      <div class="panel">
        <h2>Requisitos</h2>
        <?php admin_render_checks($sslReq); ?>
        <?php if (!$sslReady): ?>
          <p class="sr-hint">Num servidor próprio (VPS), rode uma vez como root: <code>sudo bash linuxsrv/ssl/instalar.sh <?= e(ssl_php_user()) ?></code>.
          Em hospedagem compartilhada não há como rodar o certbot: ative o SSL gratuito no painel da hospedagem.</p>
        <?php endif; ?>
      </div>

      <div class="panel">
        <h2>Emitir certificado</h2>
        <form method="post" action="admin_system.php?tipo=certificado">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <div class="sr-field">
            <label class="sr-label" for="ssl_domain">Domínio</label>
            <input type="text" id="ssl_domain" name="ssl_domain" maxlength="253" value="<?= e($sslCfg['domain']) ?>" placeholder="maurinsoft.com.br" required>
            <p class="sr-hint">Só o nome, sem http:// e sem caminho. Precisa apontar (DNS) para este servidor.</p>
          </div>
          <div class="sr-field">
            <label class="sr-switch"><input type="checkbox" name="ssl_www" value="1" <?= $sslCfg['www'] ? 'checked' : '' ?>> Incluir também www.<?= e($sslCfg['domain'] ?: 'dominio') ?></label>
          </div>
          <div class="sr-field">
            <label class="sr-label" for="ssl_email">E-mail</label>
            <input type="email" id="ssl_email" name="ssl_email" maxlength="254" value="<?= e($sslCfg['email'] ?: (string)$admin['email']) ?>" required>
            <p class="sr-hint">O Let's Encrypt avisa neste e-mail se a renovação falhar.</p>
          </div>
          <div class="sr-field">
            <label class="sr-label" for="ssl_method">Servidor web</label>
            <select id="ssl_method" name="ssl_method">
              <?php foreach (SSL_METHODS as $k => $lbl): ?>
                <option value="<?= e($k) ?>" <?= $sslCfg['method'] === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
              <?php endforeach; ?>
            </select>
            <p class="sr-hint">Apache e Nginx: o certbot emite, instala no site e redireciona http para https. "Só emitir": grava em /etc/letsencrypt/live/ e você configura o servidor.</p>
          </div>
          <div class="sr-field">
            <label class="sr-label" for="ssl_webroot">Pasta pública (só para "Só emitir")</label>
            <input type="text" id="ssl_webroot" name="ssl_webroot" maxlength="255" value="<?= e($sslCfg['webroot']) ?>">
            <p class="sr-hint">Precisa ficar dentro de /var/www.</p>
          </div>
          <button type="submit" name="action" value="ssl_save" class="sr-btn sr-btn-secondary">Salvar</button>
          <button type="submit" name="action" value="ssl_test" class="sr-btn sr-btn-secondary" <?= $sslReady ? '' : 'disabled' ?>>Testar (sem emitir)</button>
          <button type="submit" name="action" value="ssl_issue" class="sr-btn sr-btn-primary" <?= $sslReady ? '' : 'disabled' ?>
                  onclick="return confirm('Emitir o certificado agora? Com Apache ou Nginx, o certbot altera a configuração do site e recarrega o servidor web.');">Emitir certificado</button>
          <button type="submit" name="action" value="ssl_renew" class="sr-btn sr-btn-secondary" <?= $sslReady ? '' : 'disabled' ?>>Renovar agora</button>
        </form>
        <p class="sr-hint">Teste primeiro: o Let's Encrypt limita as emissões reais por semana. Depois de emitir, troque <code>base_url</code> para https:// e o <code>public_url</code> do broadcast para wss:// no <code>config.php</code>.</p>
      </div>

      <?php if ($sslResult && $sslResult['out'] !== ''): ?>
      <div class="panel">
        <h2>Saída do certbot</h2>
        <pre style="white-space: pre-wrap; max-height: 420px; overflow: auto; font-size: 0.82rem;"><?= e($sslResult['out']) ?></pre>
      </div>
      <?php endif; ?>

    <?php elseif ($tipo === 'midia'): ?>
      <div class="panel">
        <h2>Estado atual</h2>
        <?php admin_render_checks(array_values(array_filter(admin_environment_checks($pdo, $config),
            fn($c) => in_array($c[0], ['TURN configurado', 'WebSocket', 'Transporte de mídia', 'Serviço broadcast', 'Broadcast URL WSS'], true)))); ?>
        <p class="sr-hint">TURN, WebSocket e broadcast são definidos em <code>config.php</code>. O limite de participantes em Mesh fica em <a href="admin_system.php?tipo=sala">Sala de Reunião</a>.</p>
      </div>

    <?php else: ?>
      <div class="panel">
        <h2>Parâmetros</h2>
        <form method="post" action="admin_system.php?tipo=<?= e($tipo) ?>">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="save_settings">
          <?php foreach ($type['fields'] as $f):
              $name = str_replace('.', '__', $f['key']);
              $val  = admin_setting_value($f); ?>
            <div class="sr-field">
              <?php if ($f['type'] === 'boolean'): ?>
                <input type="hidden" name="<?= e($name) ?>" value="">
                <label class="sr-switch"><input type="checkbox" name="<?= e($name) ?>" value="1" <?= filter_var($val, FILTER_VALIDATE_BOOLEAN) ? 'checked' : '' ?>> <?= e($f['label']) ?></label>
              <?php else: ?>
                <label class="sr-label" for="<?= e($name) ?>"><?= e($f['label']) ?></label>
                <?php if ($f['type'] === 'integer'): ?>
                  <input type="number" id="<?= e($name) ?>" name="<?= e($name) ?>" min="<?= (int)$f['min'] ?>" max="<?= (int)$f['max'] ?>" value="<?= e((string)$val) ?>" required>
                <?php else: ?>
                  <input type="text" id="<?= e($name) ?>" name="<?= e($name) ?>" maxlength="<?= (int)($f['max'] ?? 255) ?>" value="<?= e((string)$val) ?>">
                <?php endif; ?>
              <?php endif; ?>
              <?php if (!empty($f['hint'])): ?><p class="sr-hint"><?= e($f['hint']) ?></p><?php endif; ?>
            </div>
          <?php endforeach; ?>
          <button type="submit" class="sr-btn sr-btn-primary">Salvar <?= e($type['label']) ?></button>
        </form>
      </div>
    <?php endif; ?>
  </section>
</div>
<?php admin_layout_end(); ?>
