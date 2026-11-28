<?php
declare(strict_types=1);

/*
 * Número de teste (chamada de eco simulada).
 *
 * Ao "discar" o número de teste o cliente recebe um participante remoto
 * simulado que transmite um vídeo de teste com áudio e vídeo. Nada passa pelo
 * servidor de mídia: o cliente toca o arquivo configurado (ou gera um sinal
 * sintético) e o envia por um par RTCPeerConnection local (loopback), para que
 * a mídia chegue pelo mesmo caminho de uma chamada real (ontrack).
 *
 * Configuração opcional em config.php:
 *   'test_call' => [
 *       'enabled'      => true,
 *       'number'       => '*0000',
 *       'display_name' => 'Número de Teste',
 *       'video'        => 'assets/media/test_call.webm', // relativo a web/, ou URL absoluta; '' = sinal sintético
 *       'loop'         => true,
 *       'max_seconds'  => 120,
 *   ],
 */

function test_call_settings(array $config): array {
    $c = is_array($config['test_call'] ?? null) ? $config['test_call'] : [];
    // Valores salvos em Administração > Configurações têm prioridade sobre o config.php
    if (function_exists('get_system_parameter')) {
        foreach (['enabled', 'number', 'max_seconds', 'chat_echo'] as $k) {
            $v = get_system_parameter('test_call.' . $k, null);
            if ($v !== null && $v !== '') $c[$k] = $v;
        }
    }
    return [
        'enabled' => (bool)($c['enabled'] ?? true),
        'number' => (string)($c['number'] ?? '*0000'),
        'display_name' => (string)($c['display_name'] ?? 'Número de Teste'),
        'video' => (string)($c['video'] ?? 'assets/media/test_call.webm'),
        'loop' => (bool)($c['loop'] ?? true),
        'max_seconds' => max(5, min(3600, (int)($c['max_seconds'] ?? 120))),
        'chat_echo' => (bool)($c['chat_echo'] ?? true),
        'echo_prefixes' => array_values(array_filter(array_map('strval',
            (array)($c['echo_prefixes'] ?? ['@teste', '@eco', '*0000'])))),
    ];
}

/**
 * Chat eco do usuário de teste.
 * Se a mensagem começar com um dos prefixos (ex.: "@teste olá"), devolve o texto
 * que o usuário de teste deve responder; caso contrário, null.
 */
function test_call_echo_reply(array $config, string $message): ?string {
    $s = test_call_settings($config);
    if (!$s['enabled'] || !$s['chat_echo']) return null;
    $msg = trim($message);
    foreach ($s['echo_prefixes'] as $prefix) {
        $len = strlen($prefix);
        if ($len === 0 || strncasecmp($msg, $prefix, $len) !== 0) continue;
        $next = substr($msg, $len, 1);
        if ($next !== '' && $next !== false && !preg_match('/[\s,:;!?.]/', $next)) continue; // "@testefoo" não conta
        $rest = trim(ltrim(substr($msg, $len), ",:;"));
        if ($rest === '') {
            return 'Olá! Sou o ' . $s['display_name'] . ' (' . $s['number'] . '), estou sempre online. '
                . 'Envie "' . $s['echo_prefixes'][0] . ' sua mensagem" que eu repito.';
        }
        return 'Eco: ' . $rest;
    }
    return null;
}

/**
 * Grava a resposta eco no chat da sala, como o participante de teste, e devolve a linha.
 */
function test_call_post_echo(PDO $pdo, array $config, int $roomId, string $message): ?array {
    $reply = test_call_echo_reply($config, $message);
    if ($reply === null) return null;
    $s = test_call_settings($config);
    $name = mb_substr($s['display_name'], 0, 120);
    $q = $pdo->prepare('INSERT INTO room_messages(room_id, participant_key, display_name, message) VALUES (?, ?, ?, ?)');
    $q->execute([$roomId, 'test-call', $name, $reply]);
    return [
        'id' => (int)$pdo->lastInsertId(),
        'participant_key' => 'test-call',
        'display_name' => $name,
        'message' => $reply,
        'created_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * Normaliza um número discado: mantém dígitos, * e #.
 */
function test_call_normalize_number(string $n): string {
    return preg_replace('/[^0-9*#]/', '', $n) ?? '';
}

/**
 * Descritor público do número de teste, devolvido pelas APIs.
 * $baseUrl é o prefixo usado para montar a URL do vídeo (ex.: '' para caminhos
 * relativos à pasta web/, ou 'https://host/salareuniao/' para clientes externos).
 */
function test_call_descriptor(array $config, string $baseUrl = ''): array {
    $s = test_call_settings($config);
    $video = trim($s['video']);
    $videoUrl = null;
    if ($video !== '') {
        if (preg_match('#^https?://#i', $video)) {
            $videoUrl = $video;
        } else {
            $local = dirname(__DIR__) . '/' . ltrim($video, '/');
            if (is_file($local)) {
                $videoUrl = $baseUrl . ltrim($video, '/');
            }
        }
    }
    return [
        'number' => $s['number'],
        'display_name' => $s['display_name'],
        'participant_key' => 'test-call',
        'source' => $videoUrl !== null ? 'video' : 'synthetic',
        'video_url' => $videoUrl,
        'loop' => $s['loop'],
        'max_seconds' => $s['max_seconds'],
        'has_audio' => true,
        'has_video' => true,
        'online' => true,
        'chat_echo' => $s['chat_echo'],
        'echo_prefixes' => $s['echo_prefixes'],
    ];
}

/**
 * URL base pública da pasta web/ (para clientes da API v1, que não são páginas).
 */
function test_call_public_base(array $config): string {
    $base = (string)($config['app']['base_url'] ?? '');
    if ($base !== '') return rtrim($base, '/') . '/';
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    // .../web/api/v1/test_call.php -> .../web/
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'), 3)), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir . '/';
}
