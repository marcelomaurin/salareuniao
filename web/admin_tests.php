<?php
require __DIR__.'/lib/bootstrap.php';
require_once __DIR__.'/lib/mailer.php';
require_once __DIR__.'/lib/doctor_ai.php';
if (is_file(__DIR__.'/lib/mail_admin.php')) require_once __DIR__.'/lib/mail_admin.php';
require_once __DIR__.'/lib/admin_layout.php';
require_once __DIR__.'/lib/admin_checks.php';
require_once __DIR__.'/lib/test_call.php';
require_once __DIR__.'/lib/broadcast.php';
$admin = require_admin();

$results = [];      // por teste: ['ok'=>bool,'msg'=>string,'checks'=>[]]
$mailResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('admin_handle_mail_settings_post')) {
        $mailResult = admin_handle_mail_settings_post($config, $admin);
    }
    if ($mailResult === null) {
        verify_csrf();
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'test_db') {
            $t = microtime(true);
            try {
                $pdo->query('SELECT 1')->fetchColumn();
                $ms = round((microtime(true) - $t) * 1000, 1);
                $results['db'] = ['ok' => true, 'msg' => 'Banco '.admin_db_label($config).' respondeu em '.$ms.' ms.'];
            } catch (Throwable $e) {
                $results['db'] = ['ok' => false, 'msg' => 'Falha: '.$e->getMessage()];
            }
        } elseif ($action === 'test_mail') {
            $subject = 'Teste de e-mail - '.($config['app']['name'] ?? 'Sala Reunião');
            $html = mail_layout($subject, '<p>O envio SMTP da aplicação está funcionando.</p><p>Este teste foi solicitado pelo painel administrativo.</p>');
            $sent = send_app_mail($config, $admin['email'], $subject, $html, 'Teste SMTP do Sala Reunião.');
            $results['mail'] = $sent
                ? ['ok' => true, 'msg' => 'E-mail de teste enviado para '.$admin['email'].'.']
                : ['ok' => false, 'msg' => 'Falha ao enviar. Consulte o log do PHP e a configuração de e-mail.'];
        } elseif ($action === 'test_doctor_ai') {
            $cfg = doctor_ai_load_config($pdo);
            $r = doctor_ai_call($cfg, [
                ['role' => 'system', 'content' => $cfg['system_prompt'] ?: 'Responda apenas: OK.'],
                ['role' => 'user', 'content' => 'Teste de conexão. Responda em uma frase curta.'],
            ]);
            $results['doctor'] = $r['ok']
                ? ['ok' => true, 'msg' => 'Conexão OK. Resposta do Doctor: '.$r['content']]
                : ['ok' => false, 'msg' => 'Falha ao testar o Doctor: '.$r['error']];
        } elseif ($action === 'test_broadcast') {
            $bcCfg = broadcast_config($config);
            if (!$bcCfg['enabled']) {
                // Nada foi testado: não afirmar que o serviço respondeu.
                $results['broadcast'] = ['ok' => false, 'msg' => 'Não testado: broadcast.enabled está desligado no config.php. As salas usam P2P (WebRTC mesh).'];
            } else {
                $c = admin_broadcast_checks($config);
                $healthOk = true; foreach ($c as $x) $healthOk = $healthOk && $x[1];
                $proto = $healthOk ? broadcast_protocol_probe($config) : [];
                $protoOk = $proto !== [];
                foreach ($proto as $x) $protoOk = $protoOk && $x[1];
                $c = array_merge($c, $proto);
                if (!$healthOk) {
                    $msg = 'O serviço não respondeu; o protocolo não foi testado.';
                } elseif (!$protoOk) {
                    $msg = 'O serviço está no ar, mas o protocolo v1 não respondeu como o especificado.';
                } elseif (!broadcast_active($config)) {
                    $msg = 'Protocolo v1 respondeu corretamente, mas as salas ainda usam P2P: ajuste media.transport = \'broadcast\' no config.php.';
                } else {
                    $msg = 'Protocolo v1 respondeu corretamente e as salas usam o broadcast.';
                }
                $results['broadcast'] = ['ok' => $healthOk && $protoOk && broadcast_active($config), 'msg' => $msg, 'checks' => $c];
            }
        }
        if ($results) { $last = end($results); audit_log('admin_test', 'system', $action, ['ok' => $last['ok']]); }
    }
}

$doctorCfg = doctor_ai_load_config($pdo);
$tc = test_call_settings($config);

function test_result(?array $r): void {
    if (!$r) return; ?>
    <p class="<?= $r['ok'] ? 'ok' : 'err' ?>"><?= e($r['msg']) ?></p>
    <?php if (!empty($r['checks'])) admin_render_checks($r['checks']);
}

admin_layout_start('Testes', 'admin_tests.php', $admin,
    'Execute testes do ambiente. As configurações ficam em Configurações.',
    ['admin_system.php' => '⚙️ Configurações', 'admin.php' => '← Voltar à administração']);
?>
<div class="cards">
  <a class="card" href="#t-db" style="text-decoration:none">🗄️ Banco de dados<strong><?= e(admin_db_label($config)) ?></strong><span class="muted">tempo de resposta</span></a>
  <a class="card" href="#t-mail" style="text-decoration:none">✉️ E-mail<strong>SMTP</strong><span class="muted">envio real de mensagem</span></a>
  <a class="card" href="#t-doctor" style="text-decoration:none">🤖 IA Doctor<strong><?= e($doctorCfg['model_name'] ?: '-') ?></strong><span class="muted"><?= !empty($doctorCfg['enabled']) ? 'ativado' : 'desativado' ?></span></a>
  <a class="card" href="#t-webrtc" style="text-decoration:none">📡 WebRTC<strong>ICE / TURN</strong><span class="muted">conexão entre redes</span></a>
  <a class="card" href="#t-broadcast" style="text-decoration:none">📺 Broadcast<strong>bcastd</strong><span class="muted">serviço e protocolo v1</span></a>
  <a class="card" href="#t-call" style="text-decoration:none">📞 Chamada de teste<strong><?= e($tc['number']) ?></strong><span class="muted"><?= $tc['enabled'] ? 'habilitada' : 'desabilitada' ?></span></a>
</div>

<div class="panel" id="t-db">
  <h2>🗄️ Banco de dados</h2>
  <?php test_result($results['db'] ?? null); ?>
  <form method="post" action="admin_tests.php#t-db">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="test_db">
    <button type="submit" class="sr-btn sr-btn-primary">Testar conexão</button>
  </form>
  <p class="sr-hint">Configure em <a href="admin_system.php?tipo=banco">Configurações › Banco de Dados</a>.</p>
</div>

<div id="t-mail">
<?php if (function_exists('admin_render_mail_test')): ?>
  <?php admin_render_mail_test($config, $admin, $mailResult); ?>
<?php else: ?>
  <div class="panel">
    <h2>✉️ E-mail</h2>
    <?php test_result($results['mail'] ?? null); ?>
    <form method="post" action="admin_tests.php#t-mail">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="test_mail">
      <button type="submit" class="sr-btn sr-btn-primary">Enviar e-mail de teste para <?= e($admin['email']) ?></button>
    </form>
    <p class="sr-hint">Configure em <a href="admin_system.php?tipo=email">Configurações › E-mail</a>.</p>
  </div>
<?php endif; ?>
</div>

<div class="panel" id="t-doctor">
  <h2>🤖 IA Doctor</h2>
  <?php test_result($results['doctor'] ?? null); ?>
  <p class="muted">Envia uma pergunta curta ao endpoint <code><?= e($doctorCfg['endpoint_url']) ?></code> usando a configuração salva.</p>
  <form method="post" action="admin_tests.php#t-doctor">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="test_doctor_ai">
    <button type="submit" class="sr-btn sr-btn-primary">Testar IA Doctor</button>
  </form>
  <p class="sr-hint">Configure em <a href="admin_system.php?tipo=doctor">Configurações › IA Doctor</a>.</p>
</div>

<div class="panel" id="t-webrtc">
  <h2>📡 WebRTC</h2>
  <?php if (broadcast_active($config)): ?>
  <p class="muted">As salas usam o broadcast (bcastd): a mídia passa pelo servidor por WebSocket e o WebRTC P2P abaixo não é usado. Teste o serviço em <a href="#t-broadcast">Broadcast</a>.</p>
  <?php else: ?>
  <?php admin_render_checks(array_values(array_filter(admin_environment_checks($pdo, $config),
      fn($c) => in_array($c[0], ['TURN configurado', 'WebSocket', 'Base URL HTTPS', 'HTTPS'], true)))); ?>
  <p style="margin-top: 14px;">Com os itens acima OK, abra uma sala em dois computadores conectados a redes diferentes. Na tela da reunião aparecerá:</p>
  <ul style="margin: 8px 0 14px 20px; color: var(--text-muted); line-height: 1.7;">
    <li><strong>ICE: P2P direto</strong> quando a mídia estiver direta entre os navegadores.</li>
    <li><strong>ICE: TURN relay</strong> quando o Coturn estiver encaminhando a mídia.</li>
  </ul>
  <?php endif; ?>
  <a href="room_create.php" class="sr-btn sr-btn-secondary">+ Criar sala de teste</a>
</div>

<div class="panel" id="t-broadcast">
  <h2>📺 Broadcast</h2>
  <?php test_result($results['broadcast'] ?? null); ?>
  <form method="post" action="admin_tests.php#t-broadcast">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="test_broadcast">
    <button type="submit" class="sr-btn sr-btn-primary">Testar serviço e protocolo</button>
  </form>
  <p class="sr-hint">Abre um WebSocket local e confere: ping → pong, recusa de versão diferente de 1, recusa de comando antes do hello e hello passando pelo banco (sala inexistente → room_not_found).</p>
</div>

<div class="panel" id="t-call">
  <h2>📞 Chamada de teste</h2>
  <?php if ($tc['enabled']): ?>
    <p>Dentro de qualquer sala, use o menu da reunião › <strong>Ligar para o Número de Teste</strong> (<?= e($tc['number']) ?>) para receber vídeo e áudio de teste por até <?= (int)$tc['max_seconds'] ?> segundos e conferir câmera, microfone e alto-falante.
    <?php if ($tc['chat_echo']): ?> No chat, mensagens começando com <?= implode(', ', array_map(fn($x) => '<code>'.e($x).'</code>', $tc['echo_prefixes'])) ?> recebem resposta automática.<?php endif; ?></p>
  <?php else: ?>
    <p class="err">A chamada de teste está desabilitada.</p>
  <?php endif; ?>
  <a href="admin_system.php?tipo=sala" class="sr-btn sr-btn-secondary">Configurar em Sala de Reunião</a>
</div>
<?php admin_layout_end(); ?>
