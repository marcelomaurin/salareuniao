<?php
declare(strict_types=1);

/**
 * Configurações › Certificado: certificado gratuito do Let's Encrypt.
 *
 * O PHP não roda o certbot diretamente. Ele chama, pelo sudo, só o auxiliar
 * linuxsrv/ssl/salareuniao-ssl (instalado em /usr/local/sbin por
 * linuxsrv/ssl/instalar.sh), que valida domínio, e-mail e método.
 * Em hospedagem compartilhada (sem sudo nem certbot) a tela explica que o SSL
 * gratuito é ativado pelo painel da hospedagem.
 */

const SSL_HELPER_DEFAULT = '/usr/local/sbin/salareuniao-ssl';
const SSL_METHODS = ['apache' => 'Apache (emite e instala)', 'nginx' => 'Nginx (emite e instala)', 'webroot' => 'Só emitir (pasta pública)'];

function ssl_helper_path(array $config): string {
    return (string)($config['ssl']['helper'] ?? SSL_HELPER_DEFAULT);
}

function ssl_settings(): array {
    $host = (string)parse_url((string)($GLOBALS['config']['app']['base_url'] ?? ''), PHP_URL_HOST);
    return [
        'domain' => (string)(get_system_parameter('ssl.domain', '') ?: (ssl_valid_domain(strtolower($host)) ? strtolower($host) : '')),
        'email' => (string)get_system_parameter('ssl.email', ''),
        'method' => (string)(get_system_parameter('ssl.method', '') ?: 'apache'),
        'www' => (bool)get_system_parameter('ssl.include_www', false),
        'webroot' => (string)(get_system_parameter('ssl.webroot', '') ?: dirname(__DIR__)),
    ];
}

function ssl_valid_domain(string $d): bool {
    return strlen($d) <= 253 && (bool)preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d);
}

/** proc_open liberado no PHP (hospedagens compartilhadas costumam bloquear). */
function ssl_can_exec(): bool {
    if (!function_exists('proc_open')) return false;
    $off = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    return !in_array('proc_open', $off, true);
}

/**
 * Executa o auxiliar pelo sudo, sem shell (lista de argumentos).
 * @return array{rc:int, out:string}
 */
function ssl_run(array $config, array $args, int $timeout = 240): array {
    if (!ssl_can_exec()) return ['rc' => 127, 'out' => 'O PHP deste servidor não permite executar programas (proc_open desativado).'];
    $cmd = array_merge(['sudo', '-n', ssl_helper_path($config)], array_map('strval', $args));
    $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) return ['rc' => 127, 'out' => 'Não foi possível executar o sudo.'];
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $end = time() + $timeout;
    while (true) {
        $r = [$pipes[1], $pipes[2]]; $w = null; $x = null;
        if (@stream_select($r, $w, $x, 1) > 0) {
            foreach ($r as $p) $out .= (string)fread($p, 8192);
        }
        $st = proc_get_status($proc);
        if (!$st['running']) {
            $out .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $rc = (int)$st['exitcode'];
            break;
        }
        if (time() > $end) {
            proc_terminate($proc);
            $out .= "\nTempo esgotado depois de {$timeout} s.";
            $rc = 124;
            break;
        }
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    if ($rc !== 0 && str_contains($out, 'a password is required')) {
        $out = "O sudo pediu senha: o auxiliar não está liberado para o usuário do PHP.\n"
            . "Rode no servidor: sudo bash linuxsrv/ssl/instalar.sh " . ssl_php_user() . "\n\n" . $out;
    }
    return ['rc' => $rc, 'out' => mb_substr(trim($out), -20000)];
}

function ssl_php_user(): string {
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $u = posix_getpwuid(posix_geteuid());
        if (!empty($u['name'])) return (string)$u['name'];
    }
    return get_current_user() ?: 'www-data';
}

/** Situação: o que o auxiliar informa (status) em pares chave => valor. */
function ssl_status(array $config, string $domain): array {
    if (!is_file(ssl_helper_path($config))) return [];
    $r = ssl_run($config, ssl_valid_domain($domain) ? ['status', $domain] : ['status'], 30);
    if ($r['rc'] !== 0) return ['_erro' => $r['out']];
    $out = [];
    foreach (preg_split('/\r?\n/', $r['out']) as $line) {
        if (preg_match('/^([a-z_]+): (.*)$/', $line, $m)) $out[$m[1]] = trim($m[2]);
    }
    return $out;
}

/**
 * Requisitos para emitir. Cada item: [nome, ok, detalhe].
 */
function ssl_requirements(array $config, array $s, array $status): array {
    $c = [];
    $helper = ssl_helper_path($config);
    $exec = ssl_can_exec();
    $c[] = ['PHP pode executar programas', $exec, $exec ? 'proc_open liberado' : 'proc_open desativado (comum em hospedagem compartilhada)'];
    $installed = is_file($helper);
    $c[] = ['Auxiliar instalado', $installed, $installed ? $helper : 'falta rodar linuxsrv/ssl/instalar.sh como root'];
    $sudoOk = $installed && $exec && !isset($status['_erro']) && $status !== [];
    $c[] = ['Liberado no sudo para ' . ssl_php_user(), $sudoOk, $sudoOk ? 'sim' : (isset($status['_erro']) ? strtok($status['_erro'], "\n") : 'não verificado')];
    $certbot = (string)($status['certbot'] ?? '');
    $c[] = ['certbot', $certbot !== '' && $certbot !== 'ausente' && !str_starts_with($certbot, 'com erro'),
        $certbot === 'ausente' ? 'não instalado (rode linuxsrv/ssl/instalar.sh)' : ($certbot ?: 'não verificado')];
    if (in_array($s['method'], ['apache', 'nginx'], true)) {
        $plug = ($status['plugin_' . $s['method']] ?? '') === 'sim';
        $c[] = ['Módulo do certbot para ' . $s['method'], $plug, $plug ? 'instalado' : 'instale python3-certbot-' . $s['method']];
    }
    $ips = [];
    if ($s['domain'] !== '' && ssl_valid_domain($s['domain'])) {
        foreach (@dns_get_record($s['domain'], DNS_A | DNS_AAAA) ?: [] as $rec) $ips[] = $rec['ip'] ?? $rec['ipv6'] ?? '';
    }
    $ips = array_values(array_filter($ips));
    $c[] = ['Domínio aponta para um servidor', $ips !== [], $ips ? implode(', ', $ips) . ' (este servidor: ' . ($_SERVER['SERVER_ADDR'] ?? '?') . ')' : 'o DNS não devolveu endereço'];
    $c[] = ['Porta 80 aberta na internet', true, 'não dá para conferir daqui: o Let\'s Encrypt valida por http://' . ($s['domain'] ?: 'dominio') . '/.well-known/ — use "Testar"'];
    return $c;
}

/** Trata os botões da tela. Devolve ['ok'=>bool,'msg'=>string,'out'=>string] ou null. */
function ssl_handle_post(array $config, array $admin): ?array {
    $action = (string)($_POST['action'] ?? '');
    if (!in_array($action, ['ssl_save', 'ssl_test', 'ssl_issue', 'ssl_renew'], true)) return null;
    verify_csrf();
    $domain = strtolower(trim((string)($_POST['ssl_domain'] ?? '')));
    $email = trim((string)($_POST['ssl_email'] ?? ''));
    $method = (string)($_POST['ssl_method'] ?? 'apache');
    $www = !empty($_POST['ssl_www']);
    $webroot = trim((string)($_POST['ssl_webroot'] ?? ''));
    if ($action !== 'ssl_renew') {
        if (!ssl_valid_domain($domain)) return ['ok' => false, 'msg' => 'Domínio inválido. Use só o nome, por exemplo: maurinsoft.com.br', 'out' => ''];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'msg' => 'Informe um e-mail válido (o Let\'s Encrypt avisa nele antes do vencimento).', 'out' => ''];
        if (!isset(SSL_METHODS[$method])) return ['ok' => false, 'msg' => 'Método inválido.', 'out' => ''];
        $uid = (int)$admin['id'];
        set_system_parameter('ssl.domain', $domain, 'string', 'Domínio do certificado', $uid);
        set_system_parameter('ssl.email', $email, 'string', 'E-mail do Let\'s Encrypt', $uid);
        set_system_parameter('ssl.method', $method, 'string', 'Método do certbot', $uid);
        set_system_parameter('ssl.include_www', $www, 'boolean', 'Incluir www no certificado', $uid);
        set_system_parameter('ssl.webroot', $webroot, 'string', 'Pasta pública (método webroot)', $uid);
    }
    if ($action === 'ssl_save') return ['ok' => true, 'msg' => 'Dados do certificado salvos.', 'out' => ''];

    $args = match ($action) {
        'ssl_renew' => ['renovar'],
        default => [$action === 'ssl_test' ? 'testar' : 'emitir', $domain, $email, $method, $www ? '1' : '0', $webroot],
    };
    @set_time_limit(300);
    $r = ssl_run($config, $args, 280);
    $ok = $r['rc'] === 0;
    audit_log('admin_ssl', 'system', $action, ['ok' => $ok, 'domain' => $domain, 'method' => $method]);
    set_system_parameter('ssl.last_result', date('c') . ' ' . $action . ' rc=' . $r['rc'], 'string', 'Última ação do certificado', (int)$admin['id']);
    $msg = match (true) {
        $action === 'ssl_test' && $ok => 'Teste aprovado: o Let\'s Encrypt conseguiu validar o domínio. Pode emitir.',
        $action === 'ssl_issue' && $ok => 'Certificado emitido. Agora troque base_url para https:// e, no broadcast, public_url para wss:// no config.php.',
        $action === 'ssl_renew' && $ok => 'Renovação concluída (só renova o que vence em menos de 30 dias).',
        default => 'Não deu certo. Veja a saída abaixo.',
    };
    return ['ok' => $ok, 'msg' => $msg, 'out' => $r['out']];
}
