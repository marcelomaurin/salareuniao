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
 * Extrai texto legível de um documento anexado para análise pela IA.
 */
function doctor_ai_extract_document_text(string $filePath, string $origName = '', int $maxChars = 24000): array
{
    if (!is_file($filePath) || !is_readable($filePath)) {
        return ['ok' => false, 'text' => '', 'note' => 'Arquivo não encontrado para leitura.'];
    }
    $name = $origName !== '' ? $origName : basename($filePath);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $text = '';

    $plainExts = [
        'txt', 'md', 'markdown', 'csv', 'tsv', 'json', 'xml', 'html', 'htm',
        'sql', 'log', 'ini', 'conf', 'cfg', 'yaml', 'yml', 'env',
        'php', 'pas', 'lpr', 'lfm', 'js', 'ts', 'css', 'py', 'sh', 'bat', 'c', 'cpp', 'h', 'java', 'rtf'
    ];

    if (in_array($ext, $plainExts, true) || $ext === '') {
        $raw = (string)@file_get_contents($filePath, false, null, 0, 524288);
        if ($ext === 'rtf') {
            $raw = preg_replace('/\{\\\\[^{}]+\}|\\\\[a-z]+\d*\s?|[{}]/i', ' ', $raw);
        }
        if ($raw !== '' && !preg_match('//u', $raw)) {
            $raw = function_exists('mb_convert_encoding') ? mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1,Windows-1252') : $raw;
        }
        $text = trim((string)$raw);
    } elseif (in_array($ext, ['docx', 'odt', 'ods', 'odp', 'xlsx', 'pptx'], true) && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($filePath) === true) {
            $chunks = [];
            if ($ext === 'docx') {
                $xml = $zip->getFromName('word/document.xml');
                if (is_string($xml)) $chunks[] = $xml;
            } elseif (in_array($ext, ['odt', 'ods', 'odp'], true)) {
                $xml = $zip->getFromName('content.xml');
                if (is_string($xml)) $chunks[] = $xml;
            } elseif ($ext === 'xlsx') {
                $shared = $zip->getFromName('xl/sharedStrings.xml');
                if (is_string($shared)) $chunks[] = $shared;
                for ($i = 1; $i <= 10; $i++) {
                    $sheet = $zip->getFromName("xl/worksheets/sheet{$i}.xml");
                    if (!is_string($sheet)) break;
                    $chunks[] = $sheet;
                }
            } elseif ($ext === 'pptx') {
                for ($i = 1; $i <= 40; $i++) {
                    $slide = $zip->getFromName("ppt/slides/slide{$i}.xml");
                    if (!is_string($slide)) break;
                    $chunks[] = $slide;
                }
            }
            $zip->close();
            if ($chunks) {
                $joined = implode("\n", $chunks);
                $joined = preg_replace('/<\/(w:p|text:p|p|row|tr|si)>/i', "\n", $joined);
                $text = trim(html_entity_decode(strip_tags((string)$joined), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $text = (string)preg_replace('/[ \t]+/', ' ', $text);
                $text = (string)preg_replace('/\n{3,}/', "\n\n", $text);
            }
        }
    } elseif ($ext === 'pdf') {
        if (function_exists('exec')) {
            $out = [];
            $ret = 1;
            @exec('pdftotext -enc UTF-8 ' . escapeshellarg($filePath) . ' - 2>/dev/null', $out, $ret);
            if ($ret === 0 && !empty($out)) {
                $text = trim(implode("\n", $out));
            }
        }
        if ($text === '') {
            $raw = (string)@file_get_contents($filePath, false, null, 0, 2097152);
            $parts = [];
            if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $raw, $m)) {
                foreach ($m[1] as $stream) {
                    $dec = @gzuncompress($stream);
                    if ($dec === false) $dec = @gzinflate($stream);
                    $src = is_string($dec) ? $dec : $stream;
                    if (preg_match_all('/\(([^()\\\\]*(?:\\\\.[^()\\\\]*)*)\)\s*Tj/s', $src, $tm)) {
                        foreach ($tm[1] as $t) $parts[] = stripcslashes($t);
                    }
                }
            }
            $text = trim(implode(' ', $parts));
        }
        if ($text === '') {
            return ['ok' => false, 'text' => '', 'note' => 'PDF sem texto extraível (pode ser imagem digitalizada ou protegido).'];
        }
    } else {
        return ['ok' => false, 'text' => '', 'note' => 'Formato .' . $ext . ' não suportado para extração direta de texto.'];
    }

    if ($text === '') {
        return ['ok' => false, 'text' => '', 'note' => 'Documento vazio ou sem texto legível.'];
    }
    if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $maxChars) {
        $text = mb_substr($text, 0, $maxChars, 'UTF-8') . "\n...[conteúdo truncado]";
    } elseif (strlen($text) > $maxChars) {
        $text = substr($text, 0, $maxChars) . "\n...[conteúdo truncado]";
    }
    return ['ok' => true, 'text' => $text, 'note' => ''];
}

/**
 * Gera e persiste a resposta do Doctor em direct_messages.
 */
function doctor_ai_reply(PDO $pdo, int $doctorId, int $userId, string $userMessage, ?string $attachmentPath = null, string $attachmentName = ''): ?array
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
        SELECT id, sender_id, message, attachment_name
        FROM direct_messages
        WHERE (sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?)
        ORDER BY id DESC
        LIMIT 12
    ");
    $q->execute([$userId, $doctorId, $doctorId, $userId]);
    $hist = array_reverse($q->fetchAll());

    $docAppendix = '';
    if ($attachmentPath !== null && $attachmentPath !== '' && is_file($attachmentPath)) {
        $docName = $attachmentName !== '' ? $attachmentName : basename($attachmentPath);
        $extRes = doctor_ai_extract_document_text($attachmentPath, $docName);
        if ($extRes['ok']) {
            $docAppendix = "\n\n[Documento anexado: {$docName}]\nAnalise o conteúdo do documento abaixo e responda de forma clara ao usuário:\n---\n" . $extRes['text'] . "\n---";
        } else {
            $docAppendix = "\n\n[Documento anexado: {$docName} — " . $extRes['note'] . ']';
        }
    }

    $lastIdx = count($hist) - 1;
    foreach ($hist as $idx => $h) {
        $content = (string)$h['message'];
        if ($idx === $lastIdx && (int)$h['sender_id'] === $userId && $docAppendix !== '') {
            $content .= $docAppendix;
        } elseif (!empty($h['attachment_name']) && (int)$h['sender_id'] === $userId) {
            $content .= "\n[Anexo: " . (string)$h['attachment_name'] . ']';
        }
        $messages[] = [
            'role' => ((int)$h['sender_id'] === $doctorId) ? 'assistant' : 'user',
            'content' => $content,
        ];
    }

    if (empty($hist)) {
        $messages[] = ['role' => 'user', 'content' => $userMessage . $docAppendix];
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
