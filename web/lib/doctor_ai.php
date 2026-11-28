<?php
declare(strict_types=1);

/**
 * Carrega a configuração do usuário IA "Doctor" a partir de system_parameters.
 */
function doctor_ai_load_config(PDO $pdo): array
{
    $defaults = [
        'enabled' => true,
        'endpoint_url' => 'http://172.17.241.200/chatbot/api',
        'model_name' => 'projeto-10',
        'api_key' => '',
        'temperature' => 0.7,
        'max_tokens' => 1024,
        'timeout' => 300,
        'system_prompt' => 'Você é o Doctor, assistente de Inteligência Artificial integrado ao Sala Reunião. Responda em português de forma clara, objetiva e prestativa.',
    ];

    try {
        $st = $pdo->query("SELECT parameter_key, parameter_value FROM system_parameters WHERE parameter_key LIKE 'doctor.%'");
        foreach ($st->fetchAll() as $row) {
            $k = (string)$row['parameter_key'];
            $v = (string)($row['parameter_value'] ?? '');
            switch ($k) {
                case 'doctor.enabled':
                    $defaults['enabled'] = ($v === '1' || strtolower($v) === 'true');
                    break;
                case 'doctor.endpoint_url':
                    if ($v !== '') $defaults['endpoint_url'] = $v;
                    break;
                case 'doctor.model_name':
                    if ($v !== '') $defaults['model_name'] = $v;
                    break;
                case 'doctor.api_key':
                    $defaults['api_key'] = $v;
                    break;
                case 'doctor.temperature':
                    $defaults['temperature'] = (float)$v;
                    break;
                case 'doctor.max_tokens':
                    $defaults['max_tokens'] = max(64, (int)$v);
                    break;
                case 'doctor.timeout':
                    $defaults['timeout'] = max(5, (int)$v);
                    break;
                case 'doctor.system_prompt':
                    if ($v !== '') $defaults['system_prompt'] = $v;
                    break;
            }
        }
    } catch (Throwable $e) {
    }

    return $defaults;
}

/**
 * Salva a configuração do Doctor em system_parameters (compatível com PostgreSQL e MySQL).
 */
function doctor_ai_save_param(PDO $pdo, string $key, string $val, string $type, int $userId): void
{
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'pgsql') {
        $st = $pdo->prepare("
            INSERT INTO system_parameters (parameter_key, parameter_value, parameter_type, updated_at, updated_by)
            VALUES (?, ?, ?, NOW(), ?)
            ON CONFLICT (parameter_key) DO UPDATE SET
                parameter_value = EXCLUDED.parameter_value,
                parameter_type = EXCLUDED.parameter_type,
                updated_at = NOW(),
                updated_by = EXCLUDED.updated_by
        ");
    } else {
        $st = $pdo->prepare("
            INSERT INTO system_parameters (parameter_key, parameter_value, parameter_type, updated_at, updated_by)
            VALUES (?, ?, ?, NOW(), ?)
            ON DUPLICATE KEY UPDATE
                parameter_value = VALUES(parameter_value),
                parameter_type = VALUES(parameter_type),
                updated_at = NOW(),
                updated_by = VALUES(updated_by)
        ");
    }
    $st->execute([$key, $val, $type, $userId]);
}

function doctor_ai_chat_url(string $endpointUrl): string
{
    $u = rtrim(trim($endpointUrl), '/');
    if ($u === '') {
        return '';
    }
    if (str_ends_with($u, '.php') || str_ends_with($u, '/v1/chat/completions') || str_ends_with($u, '/chat/completions')) {
        return $u;
    }
    if (str_contains($u, '/chatbot/api')) {
        if (str_ends_with($u, '/v1')) {
            return $u . '/chat/completions.php';
        }
        return $u . '/v1/chat/completions.php';
    }
    if (str_ends_with($u, '/v1')) {
        return $u . '/chat/completions';
    }
    return $u . '/v1/chat/completions';
}

function doctor_ai_models_url(string $endpointUrl): string
{
    $u = rtrim(trim($endpointUrl), '/');
    if ($u === '') {
        return '';
    }
    if (str_contains($u, '/chatbot/api')) {
        $base = preg_replace('#/v1(/chat/completions(\.php)?)?$#', '', $u);
        return rtrim((string)$base, '/') . '/models.php';
    }
    if (str_ends_with($u, '/v1')) {
        return $u . '/models';
    }
    return $u . '/v1/models';
}

/**
 * Busca os modelos/projetos disponíveis diretamente na API do Chatbot.
 */
function doctor_ai_fetch_models(array $cfg): array
{
    $url = doctor_ai_models_url((string)($cfg['endpoint_url'] ?? ''));
    if ($url === '') {
        return [];
    }
    $headers = ['Accept: application/json'];
    if (!empty($cfg['api_key'])) {
        $headers[] = 'Authorization: Bearer ' . trim((string)$cfg['api_key']);
    }

    $raw = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 6,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create([
            'http' => ['method' => 'GET', 'header' => implode("\r\n", $headers) . "\r\n", 'timeout' => 6, 'ignore_errors' => true],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
    }

    $data = json_decode((string)$raw, true);
    if (!is_array($data) || empty($data['data']) || !is_array($data['data'])) {
        return [];
    }

    $out = [];
    foreach ($data['data'] as $m) {
        $id = (string)($m['id'] ?? '');
        if ($id === '' || $id === 'sms-chatbot-ia') continue;
        $nome = (string)($m['metadata']['nome'] ?? '');
        $out[] = [
            'id' => $id,
            'label' => $nome !== '' ? ($id . ' — ' . $nome) : $id,
        ];
    }
    return $out;
}

/**
 * Executa uma chamada OpenAI-compatible para o Doctor.
 */
function doctor_ai_call(array $cfg, array $messages): array
{
    $url = doctor_ai_chat_url((string)$cfg['endpoint_url']);
    if ($url === '') {
        return ['ok' => false, 'error' => 'Endpoint do Doctor não configurado.'];
    }

    $payload = json_encode([
        'model' => (string)$cfg['model_name'],
        'messages' => $messages,
        'temperature' => (float)$cfg['temperature'],
        'max_tokens' => (int)$cfg['max_tokens'],
        'stream' => false,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
    ];
    if (!empty($cfg['api_key'])) {
        $headers[] = 'Authorization: Bearer ' . trim((string)$cfg['api_key']);
    }

    $timeout = max(300, (int)($cfg['timeout'] ?? 300));
    if (function_exists('set_time_limit')) {
        @set_time_limit($timeout + 30);
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(15, $timeout),
            CURLOPT_TIMEOUT => $timeout,
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $err !== '') {
            return ['ok' => false, 'error' => 'Falha de conexão com IA: ' . $err];
        }
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $payload,
                'timeout' => $timeout,
                'ignore_errors' => true,
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        $code = 200;
        if ($raw === false) {
            return ['ok' => false, 'error' => 'Falha de conexão HTTP com IA.'];
        }
    }

    $data = json_decode((string)$raw, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'Resposta inválida da IA (HTTP ' . $code . ').'];
    }
    if (isset($data['error']['message'])) {
        return ['ok' => false, 'error' => (string)$data['error']['message']];
    }
    $content = (string)($data['choices'][0]['message']['content'] ?? '');
    // Remove cabeçalho de fonte e bloco de módulos relacionados do chatbot para resposta limpa
    $content = (string)preg_replace('/^\s*>\s*\*\*Fonte:\*\*[^\r\n]*(\r?\n)+/iu', '', $content);
    $content = (string)preg_replace('/\r?\n*\*\*Assistente\s*[—-]\s*m[óo]dulos relacionados:\*\*[\s\S]*$/iu', '', $content);
    if (trim($content) === '') {
        return ['ok' => false, 'error' => 'A IA retornou uma resposta vazia.'];
    }
    return ['ok' => true, 'content' => trim($content)];
}

/**
 * Gera e persiste a resposta do Doctor em direct_messages.
 */
function doctor_ai_reply(PDO $pdo, int $doctorId, int $userId, string $userMessage): ?array
{
    $cfg = doctor_ai_load_config($pdo);
    if (empty($cfg['enabled'])) {
        return null;
    }

    $messages = [];
    if (!empty($cfg['system_prompt'])) {
        $messages[] = ['role' => 'system', 'content' => (string)$cfg['system_prompt']];
    }

    // Carrega últimas 12 mensagens da conversa para contexto
    $q = $pdo->prepare("
        SELECT sender_id, message
        FROM direct_messages
        WHERE (sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?)
        ORDER BY id DESC
        LIMIT 12
    ");
    $q->execute([$userId, $doctorId, $doctorId, $userId]);
    $hist = array_reverse($q->fetchAll());
    foreach ($hist as $h) {
        $messages[] = [
            'role' => ((int)$h['sender_id'] === $doctorId) ? 'assistant' : 'user',
            'content' => (string)$h['message'],
        ];
    }

    if (empty($hist)) {
        $messages[] = ['role' => 'user', 'content' => $userMessage];
    }

    $res = doctor_ai_call($cfg, $messages);
    $replyText = $res['ok']
        ? (string)$res['content']
        : ('[Doctor IA indisponível] ' . (string)$res['error']);

    $ins = $pdo->prepare("INSERT INTO direct_messages (sender_id, recipient_id, message) VALUES (?, ?, ?)");
    $ins->execute([$doctorId, $userId, $replyText]);
    $replyId = (int)$pdo->lastInsertId();

    return [
        'id' => $replyId,
        'sender_id' => $doctorId,
        'recipient_id' => $userId,
        'sender_name' => 'Doctor',
        'message' => $replyText,
        'created_at' => date('Y-m-d H:i:s'),
    ];
}
