<?php
declare(strict_types=1);

/*
 * Envio de e-mail do Sala Reunião.
 *
 * Configuração efetiva = $config['mail'] (config.php / variáveis SMTP_*)
 * sobrescrita pelo que o administrador salvou no painel de e-mail
 * (tabela system_parameters, chaves 'mail.settings' e 'mail.password').
 * A senha SMTP fica criptografada no banco (sodium secretbox ou AES-256-GCM)
 * e nunca é devolvida ao navegador.
 *
 * Transporte: PHPMailer quando instalado (composer install); caso contrário um
 * cliente SMTP interno (STARTTLS/SSL, AUTH LOGIN/PLAIN). Driver 'mail' usa a
 * função mail() do PHP e 'disabled' desliga todo envio.
 */

use PHPMailer\PHPMailer\PHPMailer;

const MAIL_PARAM_SETTINGS = 'mail.settings';
const MAIL_PARAM_PASSWORD = 'mail.password';

function app_mail_bootstrap(): void {
    static $loaded=false;
    if($loaded)return;
    $autoload=__DIR__.'/../vendor/autoload.php';
    if(is_file($autoload)) require_once $autoload;
    $loaded=true;
}

if(!function_exists('html_escape')){
function html_escape(string $value): string {
    return htmlspecialchars($value,ENT_QUOTES,'UTF-8');
}
}

function mail_layout(string $title,string $contentHtml,string $footer='Sala Reunião'): string {
    $t=html_escape($title);
    $f=html_escape($footer);
    return '<!doctype html><html><body style="margin:0;background:#f3f4f6;font-family:Arial,sans-serif;color:#1f2937">'
        .'<div style="max-width:640px;margin:32px auto;background:#fff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden">'
        .'<div style="background:#111827;color:#fff;padding:20px 24px"><h1 style="margin:0;font-size:22px">'.$t.'</h1></div>'
        .'<div style="padding:24px;line-height:1.55">'.$contentHtml.'</div>'
        .'<div style="padding:14px 24px;background:#f9fafb;color:#6b7280;font-size:12px">'.$f.'</div>'
        .'</div></body></html>';
}

/* ------------------------------------------------------------------ */
/* Último erro (exibido no teste do painel)                            */
/* ------------------------------------------------------------------ */

function mail_set_last_error(string $msg): void { $GLOBALS['__sala_mail_last_error']=$msg; }
function mail_last_error(): string { return (string)($GLOBALS['__sala_mail_last_error']??''); }

/* ------------------------------------------------------------------ */
/* Criptografia da senha SMTP                                          */
/* ------------------------------------------------------------------ */

/** Diretório privado (negado ao servidor web) para a chave local. */
function mail_private_dir(): string {
    return __DIR__.'/../storage/private';
}

/**
 * Chave de 32 bytes. Ordem: env SALA_SECRET_KEY, $config['app']['secret_key'],
 * arquivo storage/private/secret.key (gerado na primeira vez).
 */
function mail_secret_key(array $config, bool $create=false): ?string {
    $raw=getenv('SALA_SECRET_KEY');
    if($raw===false||trim($raw)==='') $raw=(string)($config['app']['secret_key']??'');
    if(trim($raw)!=='') return hash('sha256','salareuniao-mail|'.trim($raw),true);

    $dir=mail_private_dir();
    $file=$dir.'/secret.key';
    if(is_file($file)){
        $k=base64_decode(trim((string)@file_get_contents($file)),true);
        if(is_string($k)&&strlen($k)===32) return $k;
    }
    if(!$create) return null;
    if(!is_dir($dir)&&!@mkdir($dir,0700,true)) return null;
    @file_put_contents($dir.'/.htaccess',"Require all denied\nDeny from all\n");
    @file_put_contents($dir.'/index.html','');
    $k=random_bytes(32);
    if(@file_put_contents($file,base64_encode($k)."\n",LOCK_EX)===false) return null;
    @chmod($file,0600);
    return $k;
}

function mail_encrypt_secret(array $config,string $plain): ?string {
    $key=mail_secret_key($config,true);
    if($key===null) return null;
    if(function_exists('sodium_crypto_secretbox')){
        $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:sb:'.base64_encode($nonce.sodium_crypto_secretbox($plain,$nonce,$key));
    }
    if(function_exists('openssl_encrypt')){
        $iv=random_bytes(12);$tag='';
        $c=openssl_encrypt($plain,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag);
        if($c===false) return null;
        return 'v1:gcm:'.base64_encode($iv.$tag.$c);
    }
    return null;
}

function mail_decrypt_secret(array $config,string $blob): ?string {
    $key=mail_secret_key($config,false);
    if($key===null||$blob==='') return null;
    $parts=explode(':',$blob,3);
    if(count($parts)!==3||$parts[0]!=='v1') return null;
    $bin=base64_decode($parts[2],true);
    if($bin===false) return null;
    if($parts[1]==='sb'&&function_exists('sodium_crypto_secretbox_open')){
        $n=SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if(strlen($bin)<=$n) return null;
        $p=sodium_crypto_secretbox_open(substr($bin,$n),substr($bin,0,$n),$key);
        return $p===false?null:$p;
    }
    if($parts[1]==='gcm'&&function_exists('openssl_decrypt')){
        if(strlen($bin)<=28) return null;
        $p=openssl_decrypt(substr($bin,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($bin,0,12),substr($bin,12,16));
        return $p===false?null:$p;
    }
    return null;
}

/* ------------------------------------------------------------------ */
/* Configuração efetiva                                                */
/* ------------------------------------------------------------------ */

function mail_db(): ?PDO {
    global $pdo;
    return (isset($pdo)&&$pdo instanceof PDO)?$pdo:null;
}

function mail_db_param(string $key): ?string {
    $db=mail_db();
    if(!$db) return null;
    try{
        $st=$db->prepare('SELECT parameter_value FROM system_parameters WHERE parameter_key = ?');
        $st->execute([$key]);
        $v=$st->fetchColumn();
        return ($v===false||$v===null)?null:(string)$v;
    }catch(Throwable $e){
        return null;
    }
}

/** Campos editáveis pelo painel (exceto a senha). */
function mail_setting_fields(): array {
    return ['driver','host','port','encryption','auth','username','from','from_name','reply_to','timeout','verify_peer','fallback_mail'];
}

/**
 * Configuração usada no envio. Chaves extras: 'source' = 'db' quando há
 * configuração salva pelo painel, 'config' quando vem só do config.php;
 * 'password_source' = 'db' | 'config' | ''; 'password_error'.
 */
function mail_settings(array $config): array {
    $base=$config['mail']??[];
    $s=[
        'driver'=>(string)($base['driver']??'smtp'),
        'host'=>(string)($base['host']??''),
        'port'=>(int)($base['port']??587),
        'encryption'=>(string)($base['encryption']??'tls'),
        'auth'=>!empty($base['auth']),
        'username'=>(string)($base['username']??''),
        'password'=>(string)($base['password']??''),
        'from'=>(string)($base['from']??''),
        'from_name'=>(string)($base['from_name']??($config['app']['name']??'Sala Reunião')),
        'reply_to'=>(string)($base['reply_to']??''),
        'timeout'=>(int)($base['timeout']??15),
        'verify_peer'=>array_key_exists('verify_peer',$base)?(bool)$base['verify_peer']:true,
        'fallback_mail'=>!empty($base['fallback_mail']),
        'source'=>'config',
        'password_source'=>((string)($base['password']??''))!==''?'config':'',
        'password_error'=>'',
    ];

    $json=mail_db_param(MAIL_PARAM_SETTINGS);
    $saved=$json!==null?json_decode($json,true):null;
    if(is_array($saved)){
        foreach(mail_setting_fields() as $f){
            if(array_key_exists($f,$saved)) $s[$f]=$saved[$f];
        }
        foreach(['driver','host','encryption','username','from','from_name','reply_to'] as $f) $s[$f]=(string)$s[$f];
        $s['port']=(int)$s['port'];
        $s['timeout']=(int)$s['timeout'];
        $s['auth']=(bool)$s['auth'];
        $s['verify_peer']=(bool)$s['verify_peer'];
        $s['fallback_mail']=(bool)$s['fallback_mail'];
        $s['source']='db';
    }

    $blob=mail_db_param(MAIL_PARAM_PASSWORD);
    if($blob!==null&&$blob!==''){
        $plain=mail_decrypt_secret($config,$blob);
        if($plain!==null){
            $s['password']=$plain;
            $s['password_source']='db';
        }else{
            $s['password_error']='A senha salva não pôde ser descriptografada (a chave mudou?). Informe a senha novamente.';
        }
    }
    if($s['timeout']<3||$s['timeout']>120) $s['timeout']=15;
    if(!in_array($s['encryption'],['tls','ssl',''],true)) $s['encryption']='tls';
    if(!in_array($s['driver'],['smtp','mail','disabled'],true)) $s['driver']='smtp';
    return $s;
}

/** Diz se a configuração tem o mínimo para enviar. */
function mail_is_configured(array $s): bool {
    if($s['driver']==='disabled') return false;
    if(!filter_var($s['from'],FILTER_VALIDATE_EMAIL)) return false;
    if($s['driver']==='mail') return true;
    if($s['host']==='') return false;
    if($s['auth']&&($s['username']===''||$s['password']===''||$s['password']==='ALTERE_AQUI')) return false;
    return true;
}

/* ------------------------------------------------------------------ */
/* Envio                                                               */
/* ------------------------------------------------------------------ */

function mail_clean_header(string $v): string {
    return trim(str_replace(["\r","\n","\0"],' ',$v));
}

function mail_html_to_text(string $html): string {
    $t=preg_replace('#<br\s*/?>|</p>|</div>|</h[1-6]>#i',"\n",$html)??$html;
    $t=html_entity_decode(strip_tags($t),ENT_QUOTES,'UTF-8');
    return trim(preg_replace("/\n{3,}/","\n\n",$t)??$t);
}

function send_app_mail(array $config,string $to,string $subject,string $html,string $text=''): bool {
    mail_set_last_error('');
    $s=mail_settings($config);
    $to=mail_clean_header($to);
    if(!filter_var($to,FILTER_VALIDATE_EMAIL)){
        mail_set_last_error('Destinatário inválido.');
        return false;
    }
    if($s['driver']==='disabled'){
        mail_set_last_error('O envio de e-mail está desativado nas configurações.');
        return false;
    }
    if($text==='') $text=mail_html_to_text($html);
    if(!filter_var($s['from'],FILTER_VALIDATE_EMAIL)){
        mail_set_last_error('Remetente (From) não configurado ou inválido.');
        error_log('SalaReuniao mail: remetente inválido.');
        return false;
    }

    if($s['driver']==='smtp'){
        $ok=mail_send_smtp($s,$to,$subject,$html,$text);
        if($ok) return true;
        if($s['password_error']!==''&&$s['auth']) mail_set_last_error(mail_last_error().' — '.$s['password_error']);
        error_log('SalaReuniao mail SMTP error: '.mail_last_error());
        if(!$s['fallback_mail']) return false;
        $smtpErr=mail_last_error();
        $ok=mail_send_php($s,$to,$subject,$html,$text);
        if(!$ok) mail_set_last_error($smtpErr.' | Alternativa mail() também falhou.');
        return $ok;
    }
    return mail_send_php($s,$to,$subject,$html,$text);
}

function mail_send_smtp(array $s,string $to,string $subject,string $html,string $text): bool {
    app_mail_bootstrap();
    if(!class_exists(PHPMailer::class)) return smtp_builtin_send($s,$to,$subject,$html,$text);
    try{
        $m=new PHPMailer(true);
        $m->isSMTP();
        $m->Host=$s['host'];
        $m->Port=(int)$s['port'];
        $m->Timeout=(int)$s['timeout'];
        $m->SMTPAuth=(bool)$s['auth'];
        if($m->SMTPAuth){
            $m->Username=$s['username'];
            $m->Password=$s['password'];
        }
        if($s['encryption']!==''){
            $m->SMTPSecure=$s['encryption'];
        }else{
            $m->SMTPSecure='';
            $m->SMTPAutoTLS=false;
        }
        if(!$s['verify_peer']){
            $m->SMTPOptions=['ssl'=>['verify_peer'=>false,'verify_peer_name'=>false,'allow_self_signed'=>true]];
        }
        $m->CharSet='UTF-8';
        $m->setFrom($s['from'],mail_clean_header($s['from_name']));
        if($s['reply_to']!==''&&filter_var($s['reply_to'],FILTER_VALIDATE_EMAIL)) $m->addReplyTo($s['reply_to']);
        $m->addAddress($to);
        $m->Subject=$subject;
        $m->isHTML(true);
        $m->Body=$html;
        $m->AltBody=$text;
        return $m->send();
    }catch(Throwable $e){
        mail_set_last_error($e->getMessage());
        return false;
    }
}

function mail_send_php(array $s,string $to,string $subject,string $html,string $text): bool {
    [$headers,$body]=mail_build_mime($s,$to,$subject,$html,$text,false);
    $ok=@mail($to,mail_encode_header($subject),$body,implode("\r\n",$headers));
    if(!$ok) mail_set_last_error('A função mail() do PHP recusou a mensagem (sendmail não configurado?).');
    return $ok;
}

function mail_encode_header(string $v): string {
    $v=mail_clean_header($v);
    if(preg_match('/[^\x20-\x7e]/',$v)) return '=?UTF-8?B?'.base64_encode($v).'?=';
    return $v;
}

function mail_format_address(string $email,string $name=''): string {
    $name=mail_clean_header($name);
    if($name==='') return '<'.$email.'>';
    if(preg_match('/[^\x20-\x7e]/',$name)) return mail_encode_header($name).' <'.$email.'>';
    return '"'.addcslashes($name,'"\\').'" <'.$email.'>';
}

/**
 * Monta cabeçalhos e corpo multipart/alternative.
 * $full=true inclui To/Subject (SMTP); false omite (mail() os recebe à parte).
 */
function mail_build_mime(array $s,string $to,string $subject,string $html,string $text,bool $full): array {
    $boundary='=_sr_'.bin2hex(random_bytes(12));
    $domain=substr(strrchr($s['from'],'@')?:'@localhost',1);
    $h=[];
    $h[]='Date: '.date('r');
    $h[]='From: '.mail_format_address($s['from'],(string)$s['from_name']);
    if($full){
        $h[]='To: <'.$to.'>';
        $h[]='Subject: '.mail_encode_header($subject);
    }
    if($s['reply_to']!==''&&filter_var($s['reply_to'],FILTER_VALIDATE_EMAIL)) $h[]='Reply-To: <'.$s['reply_to'].'>';
    $h[]='Message-ID: <'.bin2hex(random_bytes(16)).'@'.$domain.'>';
    $h[]='MIME-Version: 1.0';
    $h[]='X-Mailer: SalaReuniao';
    $h[]='Content-Type: multipart/alternative; boundary="'.$boundary.'"';
    $body='--'.$boundary."\r\n"
        ."Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        .chunk_split(base64_encode($text),76,"\r\n")
        .'--'.$boundary."\r\n"
        ."Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        .chunk_split(base64_encode($html),76,"\r\n")
        .'--'.$boundary."--\r\n";
    return [$h,$body];
}

/* ------------------------------------------------------------------ */
/* Cliente SMTP interno (usado quando o PHPMailer não está instalado)  */
/* ------------------------------------------------------------------ */

function smtp_builtin_send(array $s,string $to,string $subject,string $html,string $text): bool {
    $host=$s['host'];
    $port=(int)$s['port']?:587;
    $timeout=(int)$s['timeout']?:15;
    $verify=(bool)$s['verify_peer'];
    $ssl=['verify_peer'=>$verify,'verify_peer_name'=>$verify,'allow_self_signed'=>!$verify,'SNI_enabled'=>true,'peer_name'=>$host];
    $ctx=stream_context_create(['ssl'=>$ssl]);
    $remote=($s['encryption']==='ssl'?'ssl://':'tcp://').$host.':'.$port;
    $errno=0;$errstr='';
    $fp=@stream_socket_client($remote,$errno,$errstr,$timeout,STREAM_CLIENT_CONNECT,$ctx);
    if(!$fp){
        mail_set_last_error("Não foi possível conectar a {$host}:{$port} (".($errstr?:'erro '.$errno).").");
        return false;
    }
    stream_set_timeout($fp,$timeout);

    $read=function() use($fp): array {
        $lines='';$code=0;
        while(($line=fgets($fp,1024))!==false){
            $lines.=$line;
            $code=(int)substr($line,0,3);
            if(strlen($line)<4||$line[3]!=='-') break;
        }
        return [$code,trim($lines)];
    };
    $cmd=function(string $c,array $expect,string $label='') use($fp,$read): array {
        fwrite($fp,$c."\r\n");
        [$code,$resp]=$read();
        if(!in_array($code,$expect,true)){
            throw new RuntimeException(($label!==''?$label:strtok($c,' ')).' falhou: '.($resp!==''?$resp:'sem resposta do servidor'));
        }
        return [$code,$resp];
    };

    try{
        [$code,$resp]=$read();
        if($code!==220) throw new RuntimeException('Saudação inesperada do servidor: '.($resp?:'sem resposta'));
        $ehloName=preg_replace('/[^A-Za-z0-9.\-]/','',(string)($_SERVER['SERVER_NAME']??(gethostname()?:'')))?:'localhost';
        // RFC 5321: endereço IP no EHLO vai entre colchetes (Gmail e outros recusam/penalizam IP sem colchetes)
        if(filter_var($ehloName,FILTER_VALIDATE_IP)) $ehloName='['.$ehloName.']';
        elseif(!str_contains($ehloName,'.')) $ehloName='localhost.localdomain';
        [,$caps]=$cmd('EHLO '.$ehloName,[250]);

        if($s['encryption']==='tls'){
            $cmd('STARTTLS',[220]);
            $method=STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if(defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) $method|=STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            if(defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) $method|=STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            if(!@stream_socket_enable_crypto($fp,true,$method)){
                throw new RuntimeException('Falha ao iniciar TLS (STARTTLS). Verifique o certificado do servidor ou desmarque a verificação de certificado.');
            }
            [,$caps]=$cmd('EHLO '.$ehloName,[250]);
        }

        if($s['auth']){
            $u=(string)$s['username'];$p=(string)$s['password'];
            if($u===''||$p==='') throw new RuntimeException('Autenticação SMTP ativada, mas usuário ou senha estão vazios.');
            $hasLogin=(bool)preg_match('/AUTH[ =][^\r\n]*LOGIN/i',$caps);
            $hasPlain=(bool)preg_match('/AUTH[ =][^\r\n]*PLAIN/i',$caps);
            if($hasPlain&&!$hasLogin){
                $cmd('AUTH PLAIN '.base64_encode("\0".$u."\0".$p),[235],'Autenticação');
            }else{
                $cmd('AUTH LOGIN',[334],'Autenticação');
                $cmd(base64_encode($u),[334],'Autenticação (usuário)');
                $cmd(base64_encode($p),[235],'Autenticação (senha)');
            }
        }

        $cmd('MAIL FROM:<'.$s['from'].'>',[250],'Remetente');
        $cmd('RCPT TO:<'.$to.'>',[250,251],'Destinatário');
        $cmd('DATA',[354]);
        [$headers,$body]=mail_build_mime($s,$to,$subject,$html,$text,true);
        $data=implode("\r\n",$headers)."\r\n\r\n".$body;
        $data=preg_replace('/^\./m','..',$data)??$data;
        fwrite($fp,$data."\r\n.\r\n");
        [$code,$resp]=$read();
        if($code!==250) throw new RuntimeException('Servidor recusou a mensagem: '.$resp);
        @fwrite($fp,"QUIT\r\n");
        fclose($fp);
        return true;
    }catch(Throwable $e){
        $msg=$e->getMessage();
        if(str_starts_with($msg,'Autenticação')){
            if(stripos($host,'gmail.com')!==false||stripos($host,'googlemail.com')!==false){
                $msg.=' — No Gmail, use uma senha de app (conta com verificação em duas etapas), não a senha normal da conta.';
            }elseif(stripos($host,'hostinger')!==false){
                $msg.=' — Na Hostinger, use o e-mail completo como usuário e a senha dessa caixa de e-mail (hPanel → E-mails).';
            }
        }
        mail_set_last_error($msg);
        @fwrite($fp,"QUIT\r\n");
        @fclose($fp);
        return false;
    }
}
