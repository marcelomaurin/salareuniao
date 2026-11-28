<?php
declare(strict_types=1);

/*
 * Painel de configuração de e-mail (SMTP), reutilizável em qualquer página
 * administrativa que já tenha carregado lib/bootstrap.php e require_admin().
 *
 *   $mailResult = admin_handle_mail_settings_post($config, $admin); // em POST
 *   admin_render_mail_settings($config, $mailResult);               // formulário
 *   admin_render_mail_test($config, $admin, $mailResult);           // card de teste
 *   mail_diagnostic_checks($config);                                // linhas de diagnóstico
 *
 * Os valores ficam em system_parameters ('mail.settings' json e
 * 'mail.password' criptografada). Sem nada salvo vale o config.php.
 */

require_once __DIR__.'/mailer.php';

/** Trata mail_save / mail_reset / mail_test. Devolve null se o POST não é deste painel. */
function admin_handle_mail_settings_post(array $config, array $admin): ?array {
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST') return null;
    $action=(string)($_POST['action']??'');
    if(!in_array($action,['mail_save','mail_reset','mail_test'],true)) return null;
    verify_csrf();
    $uid=(int)($admin['id']??0);

    if($action==='mail_test'){
        $to=strtolower(trim((string)($_POST['mail_test_to']??'')));
        if($to==='') $to=(string)($admin['email']??'');
        if(!filter_var($to,FILTER_VALIDATE_EMAIL)) return ['ok'=>false,'msg'=>'Informe um e-mail de destino válido.','action'=>$action];
        $s=mail_settings($config);
        $app=(string)($config['app']['name']??'Sala Reunião');
        $subject='Teste de e-mail - '.$app;
        $via=$s['driver']==='smtp'?('SMTP '.$s['host'].':'.$s['port']):'função mail() do PHP';
        $html=mail_layout($subject,
            '<p>O envio de e-mail da aplicação está funcionando.</p>'
            .'<p>Este teste foi solicitado por <strong>'.html_escape((string)($admin['name']??'administrador')).'</strong> no painel administrativo, em '.html_escape(date('d/m/Y H:i')).'.</p>'
            .'<p style="font-size:12px;color:#6b7280">Transporte: '.html_escape($via).'</p>', $app);
        $ok=send_app_mail($config,$to,$subject,$html);
        if(function_exists('audit_log')) audit_log('mail.test','mail',null,['to'=>$to,'ok'=>$ok]);
        return $ok
            ? ['ok'=>true,'msg'=>'E-mail de teste enviado para '.$to.'. Confira a caixa de entrada (e o spam).','action'=>$action]
            : ['ok'=>false,'msg'=>'Falha ao enviar para '.$to.': '.(mail_last_error()?:'erro desconhecido, consulte o log do PHP.'),'action'=>$action];
    }

    if($action==='mail_reset'){
        try{
            $db=mail_db();
            if(!$db) throw new RuntimeException('sem banco');
            $db->prepare('DELETE FROM system_parameters WHERE parameter_key IN (?, ?)')->execute([MAIL_PARAM_SETTINGS,MAIL_PARAM_PASSWORD]);
            if(function_exists('audit_log')) audit_log('mail.settings_reset','system_parameters','mail');
            return ['ok'=>true,'msg'=>'Configuração do painel removida. Voltou a valer o config.php.','action'=>$action];
        }catch(Throwable $e){
            return ['ok'=>false,'msg'=>'Não foi possível remover a configuração salva.','action'=>$action];
        }
    }

    // mail_save
    $line=fn(string $k,int $max=190):string=>mb_substr(mail_clean_header((string)($_POST[$k]??'')),0,$max);
    $drv=(string)($_POST['mail_driver']??'smtp');
    $enc=(string)($_POST['mail_encryption']??'tls');
    $new=[
        'driver'=>in_array($drv,['smtp','mail','disabled'],true)?$drv:'smtp',
        'host'=>$line('mail_host'),
        'port'=>(int)($_POST['mail_port']??587),
        'encryption'=>in_array($enc,['tls','ssl',''],true)?$enc:'tls',
        'auth'=>!empty($_POST['mail_auth']),
        'username'=>$line('mail_username'),
        'from'=>strtolower($line('mail_from')),
        'from_name'=>$line('mail_from_name',120),
        'reply_to'=>strtolower($line('mail_reply_to')),
        'timeout'=>(int)($_POST['mail_timeout']??15),
        'verify_peer'=>!empty($_POST['mail_verify_peer']),
        'fallback_mail'=>!empty($_POST['mail_fallback']),
    ];
    $errors=[];
    if($new['driver']!=='disabled'&&!filter_var($new['from'],FILTER_VALIDATE_EMAIL)) $errors[]='o e-mail do remetente é inválido';
    if($new['reply_to']!==''&&!filter_var($new['reply_to'],FILTER_VALIDATE_EMAIL)) $errors[]='o e-mail de resposta é inválido';
    if($new['driver']==='smtp'){
        if($new['host']===''||!preg_match('/^[A-Za-z0-9.\-:\[\]]+$/',$new['host'])) $errors[]='informe o servidor SMTP';
        if($new['port']<1||$new['port']>65535) $errors[]='a porta deve estar entre 1 e 65535';
    }
    if($new['timeout']<3||$new['timeout']>120) $new['timeout']=15;

    $pass=(string)($_POST['mail_password']??'');
    // Senha de app do Google é exibida em blocos ("abcd efgh ijkl mnop"); os espaços não fazem parte da senha
    if(preg_match('/(^|\.)(gmail|googlemail)\.com$/i',$new['host'])) $pass=preg_replace('/\s+/','',$pass)??$pass;
    $clear=!empty($_POST['mail_password_clear']);
    if(str_contains($pass,"\n")||str_contains($pass,"\r")) $errors[]='a senha contém quebra de linha';
    $current=mail_settings($config);
    if($new['driver']==='smtp'&&$new['auth']){
        if($new['username']==='') $errors[]='informe o usuário SMTP';
        $willHave=$pass!==''||(!$clear&&$current['password']!=='');
        if(!$willHave) $errors[]='informe a senha SMTP';
    }
    if($errors) return ['ok'=>false,'msg'=>'Não salvo: '.implode('; ',$errors).'.','action'=>$action];

    $okAll=set_system_parameter(MAIL_PARAM_SETTINGS,$new,'json','Configuração de envio de e-mail (SMTP).',$uid);
    if($pass!==''){
        $blob=mail_encrypt_secret($config,$pass);
        if($blob===null) return ['ok'=>false,'msg'=>'Configuração salva, mas a senha não: não foi possível criar a chave de criptografia (defina SALA_SECRET_KEY ou permita escrita em web/storage/private).','action'=>$action];
        $okAll=set_system_parameter(MAIL_PARAM_PASSWORD,$blob,'secret','Senha SMTP criptografada.',$uid)&&$okAll;
    }elseif($clear){
        try{ mail_db()?->prepare('DELETE FROM system_parameters WHERE parameter_key = ?')->execute([MAIL_PARAM_PASSWORD]); }catch(Throwable $e){}
    }
    if(function_exists('audit_log')){
        $log=$new;
        audit_log('mail.settings_update','system_parameters','mail',$log+['password_changed'=>$pass!==''||$clear]);
    }
    $warn='';
    if($new['driver']==='smtp'&&preg_match('/(^|\.)(gmail|googlemail)\.com$/i',$new['host'])&&$new['username']!==''&&strtolower($new['from'])!==strtolower($new['username'])){
        $warn=' Atenção: no Gmail o remetente deve ser o próprio usuário ('.$new['username'].') ou um alias cadastrado nele; senão o Gmail troca o remetente.';
    }
    return $okAll
        ? ['ok'=>true,'msg'=>'Configuração de e-mail salva. Use "Enviar e-mail de teste" para conferir.'.$warn,'action'=>$action]
        : ['ok'=>false,'msg'=>'Erro ao gravar no banco. Verifique se a tabela system_parameters existe.','action'=>$action];
}

/** Linhas de diagnóstico no formato [rótulo, ok, valor]. */
function mail_diagnostic_checks(array $config): array {
    $s=mail_settings($config);
    app_mail_bootstrap();
    $phpm=class_exists('PHPMailer\\PHPMailer\\PHPMailer');
    $ok=mail_is_configured($s);
    if($s['driver']==='disabled') $val='envio desativado';
    elseif($s['driver']==='mail') $val='função mail() do PHP';
    else $val=$ok?($s['host'].':'.$s['port'].' ('.($s['encryption']?:'sem criptografia').')'):'pendente';
    if($s['password_error']!=='') { $ok=false; $val='senha salva ilegível, informe novamente'; }
    return [
        ['Envio de e-mail',$ok,$val.' · origem: '.($s['source']==='db'?'painel':'config.php')],
        ['Cliente SMTP',true,$phpm?'PHPMailer':'cliente interno (PHPMailer não instalado)'],
    ];
}

function admin_mail_alert(?array $result, array $actions): void {
    if(!$result||!in_array($result['action']??'',$actions,true)) return;
    echo '<div class="sr-alert '.($result['ok']?'sr-alert-success':'sr-alert-error').'" style="margin-bottom:16px"><span>'.($result['ok']?'✅':'⚠️').'</span> '.e($result['msg']).'</div>';
}

/** Formulário de configuração SMTP. */
function admin_render_mail_settings(array $config, ?array $result=null): void {
    $s=mail_settings($config);
    $hasPass=$s['password']!=='';
    $sel=fn(string $a,string $b):string=>$a===$b?' selected':'';
    $chk=fn(bool $v):string=>$v?' checked':'';
    ?>
    <div class="sr-panel sr-mail-settings">
      <h2>E-mail (SMTP)</h2>
      <p class="sr-hint" style="margin-top:-8px;margin-bottom:16px">Usado nos convites de reunião, reenvios, cancelamentos, recuperação de senha e avisos de conta.
        Origem atual: <strong><?=$s['source']==='db'?'configuração salva neste painel':'config.php / variáveis SMTP_*'?></strong>.</p>
      <?php admin_mail_alert($result,['mail_save','mail_reset']); ?>
      <?php if($s['password_error']!==''):?><div class="sr-alert sr-alert-error" style="margin-bottom:16px"><span>⚠️</span> <?=e($s['password_error'])?></div><?php endif;?>
      <form method="post" autocomplete="off" id="srMailForm">
        <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
        <input type="hidden" name="action" value="mail_save">
        <?php
          $hostLc=strtolower($s['host']);
          $provider=preg_match('/(^|\.)(gmail|googlemail)\.com$/',$hostLc)?'gmail':(str_contains($hostLc,'hostinger')?'hostinger':'custom');
        ?>
        <div data-mail-smtp style="margin-bottom:16px">
          <label class="sr-label" for="mail_provider">Provedor de e-mail</label>
          <select class="sr-input" id="mail_provider" style="max-width:360px">
            <option value="gmail"<?=$sel($provider,'gmail')?>>Gmail / Google Workspace</option>
            <option value="hostinger"<?=$sel($provider,'hostinger')?>>Hostinger</option>
            <option value="custom"<?=$sel($provider,'custom')?>>Outro servidor SMTP (personalizado)</option>
          </select>
          <div class="sr-hint" data-provider-hint="gmail" style="margin-top:8px">
            <strong>Gmail:</strong> servidor smtp.gmail.com, porta 587 com STARTTLS. A conta Google precisa ter a <strong>verificação em duas etapas</strong> ativa;
            depois crie uma <strong>senha de app</strong> em <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener">myaccount.google.com/apppasswords</a> e cole aqui (os espaços são ignorados).
            Use o e-mail completo como usuário e, como remetente, o mesmo e-mail (ou um alias configurado no Gmail). Limite do Gmail: cerca de 500 envios por dia.
          </div>
          <div class="sr-hint" data-provider-hint="hostinger" style="margin-top:8px">
            <strong>Hostinger:</strong> servidor smtp.hostinger.com, porta 465 com SSL (a 587 com STARTTLS também funciona).
            Use o e-mail completo criado no hPanel (ex.: contato@seudominio.com.br) como usuário e a senha dessa caixa de e-mail. O remetente deve ser o mesmo e-mail.
          </div>
          <div class="sr-hint" data-provider-hint="custom" style="margin-top:8px">Preencha servidor, porta e criptografia conforme o seu provedor.</div>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;margin-bottom:16px">
          <div>
            <label class="sr-label" for="mail_driver">Modo de envio</label>
            <select class="sr-input" id="mail_driver" name="mail_driver">
              <option value="smtp"<?=$sel($s['driver'],'smtp')?>>Servidor SMTP</option>
              <option value="mail"<?=$sel($s['driver'],'mail')?>>Função mail() do PHP (sendmail)</option>
              <option value="disabled"<?=$sel($s['driver'],'disabled')?>>Desativado</option>
            </select>
          </div>
          <div data-mail-smtp>
            <label class="sr-label" for="mail_host">Servidor SMTP</label>
            <input class="sr-input" id="mail_host" name="mail_host" value="<?=e($s['host'])?>" placeholder="smtp.seu-dominio.com.br" maxlength="190">
          </div>
          <div data-mail-smtp>
            <label class="sr-label" for="mail_port">Porta</label>
            <input class="sr-input" type="number" id="mail_port" name="mail_port" min="1" max="65535" value="<?=e((string)$s['port'])?>">
            <p class="sr-hint">587 (STARTTLS), 465 (SSL) ou 25.</p>
          </div>
          <div data-mail-smtp>
            <label class="sr-label" for="mail_encryption">Criptografia</label>
            <select class="sr-input" id="mail_encryption" name="mail_encryption">
              <option value="tls"<?=$sel($s['encryption'],'tls')?>>STARTTLS (porta 587)</option>
              <option value="ssl"<?=$sel($s['encryption'],'ssl')?>>SSL/TLS direto (porta 465)</option>
              <option value=""<?=$sel($s['encryption'],'')?>>Nenhuma</option>
            </select>
          </div>
        </div>

        <div data-mail-smtp style="margin-bottom:16px">
          <label style="display:inline-flex;gap:8px;align-items:center;cursor:pointer">
            <input type="checkbox" name="mail_auth" id="mail_auth" value="1"<?=$chk($s['auth'])?>> Servidor exige autenticação (usuário e senha)
          </label>
        </div>
        <div data-mail-smtp data-mail-auth style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;margin-bottom:16px">
          <div>
            <label class="sr-label" for="mail_username">Usuário SMTP</label>
            <input class="sr-input" id="mail_username" name="mail_username" value="<?=e($s['username'])?>" maxlength="190" autocomplete="off">
          </div>
          <div>
            <label class="sr-label" for="mail_password">Senha SMTP</label>
            <input class="sr-input" type="password" id="mail_password" name="mail_password" value="" autocomplete="new-password"
                   placeholder="<?=$hasPass?'•••••••• (mantida; digite para trocar)':'Digite a senha'?>">
            <p class="sr-hint"><?=$hasPass?($s['password_source']==='db'?'Senha guardada criptografada no banco.':'Senha vem do config.php / SMTP_PASS.'):'Nenhuma senha definida.'?></p>
            <?php if($s['password_source']==='db'):?>
            <label style="display:inline-flex;gap:8px;align-items:center;font-size:.85rem;cursor:pointer;color:var(--text-muted)">
              <input type="checkbox" name="mail_password_clear" value="1"> Apagar a senha salva
            </label>
            <?php endif;?>
          </div>
        </div>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;margin-bottom:16px">
          <div>
            <label class="sr-label" for="mail_from">E-mail do remetente</label>
            <input class="sr-input" type="email" id="mail_from" name="mail_from" value="<?=e($s['from'])?>" placeholder="noreply@seu-dominio.com.br" maxlength="190">
          </div>
          <div>
            <label class="sr-label" for="mail_from_name">Nome do remetente</label>
            <input class="sr-input" id="mail_from_name" name="mail_from_name" value="<?=e($s['from_name'])?>" maxlength="120">
          </div>
          <div>
            <label class="sr-label" for="mail_reply_to">Responder para (opcional)</label>
            <input class="sr-input" type="email" id="mail_reply_to" name="mail_reply_to" value="<?=e($s['reply_to'])?>" maxlength="190">
          </div>
          <div data-mail-smtp>
            <label class="sr-label" for="mail_timeout">Tempo limite (segundos)</label>
            <input class="sr-input" type="number" id="mail_timeout" name="mail_timeout" min="3" max="120" value="<?=e((string)$s['timeout'])?>">
          </div>
        </div>

        <div data-mail-smtp style="display:flex;flex-direction:column;gap:8px;margin-bottom:20px">
          <label style="display:inline-flex;gap:8px;align-items:center;cursor:pointer">
            <input type="checkbox" name="mail_verify_peer" value="1"<?=$chk($s['verify_peer'])?>> Verificar o certificado TLS do servidor
          </label>
          <span class="sr-hint" style="margin:0 0 0 24px">Desmarque só para servidor interno com certificado próprio.</span>
          <label style="display:inline-flex;gap:8px;align-items:center;cursor:pointer">
            <input type="checkbox" name="mail_fallback" value="1"<?=$chk($s['fallback_mail'])?>> Se o SMTP falhar, tentar a função mail() do PHP
          </label>
        </div>

        <div style="display:flex;gap:10px;flex-wrap:wrap">
          <button type="submit" class="sr-btn sr-btn-primary">Salvar configuração de e-mail</button>
        </div>
      </form>
      <?php if($s['source']==='db'):?>
      <form method="post" style="margin-top:12px" onsubmit="return confirm('Remover a configuração salva no painel e voltar ao config.php?')">
        <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
        <input type="hidden" name="action" value="mail_reset">
        <button type="submit" class="sr-btn sr-btn-secondary sr-btn-sm">Voltar ao padrão do config.php</button>
      </form>
      <?php endif;?>
    </div>
    <script>
    (function(){
      var f=document.getElementById('srMailForm'); if(!f) return;
      var drv=f.querySelector('#mail_driver'), auth=f.querySelector('#mail_auth'), prov=f.querySelector('#mail_provider');
      var presets={gmail:{host:'smtp.gmail.com',port:587,enc:'tls'},hostinger:{host:'smtp.hostinger.com',port:465,enc:'ssl'}};
      function hints(){ f.querySelectorAll('[data-provider-hint]').forEach(function(el){ el.style.display=el.getAttribute('data-provider-hint')===prov.value?'':'none'; }); }
      if(prov){
        prov.addEventListener('change',function(){
          var p=presets[prov.value];
          if(p){
            f.querySelector('#mail_host').value=p.host; f.querySelector('#mail_port').value=p.port;
            f.querySelector('#mail_encryption').value=p.enc; auth.checked=true;
            var u=f.querySelector('#mail_username'), from=f.querySelector('#mail_from');
            if(u.value && !from.value) from.value=u.value;
            sync();
          }
          hints();
        });
        f.querySelector('#mail_username').addEventListener('change',function(){
          var from=f.querySelector('#mail_from');
          if(prov.value!=='custom' && !from.value) from.value=this.value;
        });
        hints();
      }
      function sync(){
        var smtp=drv.value==='smtp';
        f.querySelectorAll('[data-mail-smtp]').forEach(function(el){ el.style.display=smtp?'':'none'; });
        f.querySelectorAll('[data-mail-auth]').forEach(function(el){ el.style.display=(smtp&&auth.checked)?'grid':'none'; });
      }
      drv.addEventListener('change',sync); auth.addEventListener('change',sync); sync();
    })();
    </script>
    <?php
}

/** Card "Enviar e-mail de teste". */
function admin_render_mail_test(array $config, array $admin, ?array $result=null): void {
    $s=mail_settings($config);
    $to=(string)($_POST['mail_test_to']??($admin['email']??''));
    ?>
    <div class="sr-panel sr-mail-test">
      <h2>Teste de e-mail</h2>
      <p class="sr-hint" style="margin-top:-8px;margin-bottom:16px">Envia uma mensagem com a configuração salva
        (<?=e($s['driver']==='smtp'?('SMTP '.$s['host'].':'.$s['port']):($s['driver']==='mail'?'função mail()':'envio desativado'))?>).</p>
      <?php admin_mail_alert($result,['mail_test']); ?>
      <form method="post" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
        <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
        <input type="hidden" name="action" value="mail_test">
        <div style="flex:1 1 260px">
          <label class="sr-label" for="mail_test_to">Enviar para</label>
          <input class="sr-input" type="email" id="mail_test_to" name="mail_test_to" value="<?=e($to)?>" required maxlength="190">
        </div>
        <button type="submit" class="sr-btn sr-btn-primary">Enviar e-mail de teste</button>
      </form>
    </div>
    <?php
}
