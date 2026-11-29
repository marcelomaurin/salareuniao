<?php
declare(strict_types=1);

/**
 * Integração do site PHP com o serviço broadcast (bcastd, em broadcast/).
 *
 * O bcastd é a autoridade em tempo real da sala (sala de espera, orador,
 * chat, banimentos). O PHP continua com login, cadastro de salas, convites
 * por e-mail e histórico. A troca do transporte é feita por configuração:
 *
 *   'media' => ['transport' => 'broadcast'],     // ou 'p2p' (legado)
 *   'broadcast' => ['enabled' => true, 'public_url' => 'wss://.../salareuniao/broadcast', ...]
 */

function broadcast_config(array $config): array {
    $b = $config['broadcast'] ?? [];
    return [
        'enabled' => !empty($b['enabled']),
        'public_url' => (string)($b['public_url'] ?? ''),
        'internal_host' => (string)($b['internal_host'] ?? '127.0.0.1'),
        'internal_port' => (int)($b['internal_port'] ?? 8090),
        'chunk_ms' => max(100, min(1000, (int)($b['chunk_ms'] ?? 250))),
    ];
}

/** true quando a mídia deve usar o servidor de broadcast em vez do P2P. */
function broadcast_active(array $config): bool {
    $transport = (string)($config['media']['transport'] ?? 'p2p');
    $b = broadcast_config($config);
    return $transport === 'broadcast' && $b['enabled'] && $b['public_url'] !== '';
}

/**
 * Redireciona room.php / join.php para a página do broadcast quando ativo.
 * Mantém o token individual (convite) ou o token público da sala.
 */
function broadcast_redirect_if_active(array $config, string $inviteToken, string $roomToken): void {
    if (!broadcast_active($config)) {
        return;
    }
    $q = [];
    if ($inviteToken !== '' && preg_match('/^[a-f0-9]{32,128}$/i', $inviteToken)) {
        $q['token'] = $inviteToken;
    }
    if ($roomToken !== '' && preg_match('/^[a-f0-9]{32,128}$/i', $roomToken)) {
        $q['room_token'] = $roomToken;
    }
    if (!$q) {
        return;
    }
    header('Location: broadcast.php?' . http_build_query($q));
    exit;
}

/** Consulta /healthz e /metrics do bcastd (somente acessível em 127.0.0.1). */
function broadcast_health(array $config): array {
    $b = broadcast_config($config);
    $out = ['ok' => false, 'metrics' => [], 'error' => ''];
    $fetch = static function (string $path) use ($b, &$out): ?string {
        $errno = 0;
        $errstr = '';
        $fp = @fsockopen($b['internal_host'], $b['internal_port'], $errno, $errstr, 2.0);
        if (!$fp) {
            $out['error'] = $errstr !== '' ? $errstr : 'sem conexão';
            return null;
        }
        stream_set_timeout($fp, 2);
        fwrite($fp, "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        $resp = stream_get_contents($fp);
        fclose($fp);
        if (!is_string($resp) || !str_contains($resp, "\r\n\r\n")) {
            return null;
        }
        [$head, $body] = explode("\r\n\r\n", $resp, 2);
        return str_contains($head, ' 200 ') ? $body : null;
    };
    $health = $fetch('/healthz');
    $out['ok'] = $health !== null && trim($health) === 'ok';
    if ($out['ok']) {
        $metrics = $fetch('/metrics') ?? '';
        foreach (preg_split('/\r?\n/', $metrics) as $line) {
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $parts = preg_split('/\s+/', trim($line));
            if (count($parts) === 2) {
                $out['metrics'][$parts[0]] = $parts[1];
            }
        }
    }
    return $out;
}

/**
 * Teste real do protocolo v1 do bcastd (docs/PROTOCOL.md), feito pelo próprio
 * servidor PHP em 127.0.0.1. Abre um WebSocket como um navegador faria e confere
 * as respostas que o bcastd de fato envia:
 *   ping                      -> pong
 *   v = 2                     -> error protocol_version
 *   comando antes do hello    -> error not_authenticated
 *   hello com sala inexistente-> error room_not_found (passa pelo banco)
 * Devolve uma lista no formato [nome, ok, detalhe] de admin_render_checks().
 */
function broadcast_protocol_probe(array $config): array {
    $b = broadcast_config($config);
    $checks = [];
    $host = parse_url($b['public_url'], PHP_URL_HOST);
    $origin = $host ? 'https://' . $host : (string)($config['app']['base_url'] ?? '');
    $origin = rtrim((string)preg_replace('#^(https?://[^/]+).*$#', '$1', $origin), '/');

    $errno = 0;
    $errstr = '';
    $fp = @fsockopen($b['internal_host'], $b['internal_port'], $errno, $errstr, 2.0);
    if (!$fp) {
        return [['Protocolo: conexão', false, 'sem conexão com ' . $b['internal_host'] . ':' . $b['internal_port'] . ($errstr !== '' ? ' (' . $errstr . ')' : '')]];
    }
    stream_set_timeout($fp, 3);

    $key = base64_encode(random_bytes(16));
    fwrite($fp, "GET /salareuniao/broadcast HTTP/1.1\r\nHost: 127.0.0.1\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
        . "Sec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\nOrigin: {$origin}\r\n\r\n");
    $head = '';
    while (!str_contains($head, "\r\n\r\n")) {
        $c = fread($fp, 1);
        if ($c === '' || $c === false) break;
        $head .= $c;
        if (strlen($head) > 8192) break;
    }
    $expect = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
    $upgraded = str_contains($head, ' 101 ') && stripos($head, 'Sec-WebSocket-Accept: ' . $expect) !== false;
    if (!$upgraded) {
        fclose($fp);
        $line = strtok($head, "\r\n") ?: 'sem resposta';
        $hint = str_contains($head, ' 403 ') ? ' · confira allowed_origin = ' . $origin . ' no broadcast.conf' : '';
        return [['Protocolo: abertura do WebSocket', false, $line . $hint]];
    }
    $checks[] = ['Protocolo: abertura do WebSocket', true, 'RFC 6455 aceito (origem ' . $origin . ')'];

    $send = static function (array $msg) use ($fp): void {
        $data = json_encode($msg, JSON_UNESCAPED_UNICODE);
        $len = strlen($data);
        $mask = random_bytes(4);
        $hdr = chr(0x81) . ($len < 126 ? chr(0x80 | $len) : chr(0x80 | 126) . pack('n', $len));
        $masked = '';
        for ($i = 0; $i < $len; $i++) $masked .= $data[$i] ^ $mask[$i % 4];
        fwrite($fp, $hdr . $mask . $masked);
    };
    $readExact = static function (int $n) use ($fp): ?string {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($fp, $n - strlen($buf));
            if ($chunk === '' || $chunk === false) return null;
            $buf .= $chunk;
        }
        return $buf;
    };
    /** Lê o próximo quadro de texto JSON (ignora outros); null se fechou ou esgotou o tempo. */
    $recv = static function () use ($readExact): ?array {
        for ($tries = 0; $tries < 10; $tries++) {
            $h = $readExact(2);
            if ($h === null) return null;
            $op = ord($h[0]) & 0x0F;
            $len = ord($h[1]) & 0x7F;
            if ($len === 126) { $x = $readExact(2); if ($x === null) return null; $len = unpack('n', $x)[1]; }
            elseif ($len === 127) { $x = $readExact(8); if ($x === null) return null; $len = unpack('J', $x)[1]; }
            $payload = $len > 0 ? $readExact($len) : '';
            if ($payload === null) return null;
            if ($op === 0x8) return null;
            if ($op === 0x1) { $j = json_decode($payload, true); if (is_array($j)) return $j; }
        }
        return null;
    };
    $describe = static fn(?array $m): string => $m === null ? 'sem resposta'
        : ('recebido ' . ($m['t'] ?? '?') . (isset($m['code']) ? ' ' . $m['code'] : ''));

    $send(['v' => 1, 't' => 'ping']);
    $m = $recv();
    $checks[] = ['Protocolo: ping → pong', ($m['t'] ?? '') === 'pong', $describe($m)];

    $send(['v' => 2, 't' => 'ping']);
    $m = $recv();
    $checks[] = ['Protocolo: versão diferente de 1 recusada', ($m['t'] ?? '') === 'error' && ($m['code'] ?? '') === 'protocol_version', $describe($m)];

    $send(['v' => 1, 't' => 'chat.send', 'text' => 'teste']);
    $m = $recv();
    $checks[] = ['Protocolo: comando antes do hello recusado', ($m['t'] ?? '') === 'error' && ($m['code'] ?? '') === 'not_authenticated', $describe($m)];

    $send(['v' => 1, 't' => 'hello', 'room_token' => str_repeat('0', 64), 'name' => 'Teste do painel', 'client' => 'admin']);
    $m = $recv();
    $code = (string)($m['code'] ?? '');
    $checks[] = ['Protocolo: hello passa pelo banco', ($m['t'] ?? '') === 'error' && $code === 'room_not_found',
        $code === 'service_unavailable' ? 'o bcastd não conseguiu consultar o banco (service_unavailable)' : $describe($m)];

    fclose($fp);
    return $checks;
}
