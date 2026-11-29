<?php
/**
 * Tipos de configuração do painel (admin_system.php).
 * Cada tipo tem um grupo ('admin' = operação/infra, 'uso' = recursos usados pelos participantes)
 * e uma lista de parâmetros gravados em system_parameters.
 * Campo: key, label, type (integer|boolean|string|url), default, min, max, hint.
 */

function admin_settings_types(array $config): array {
    $tc = $config['test_call'] ?? [];
    return [
        // ---------------- Administração ----------------
        'ambiente' => ['group' => 'admin', 'icon' => '🎨', 'label' => 'Ambiente',
            'desc' => 'Logo e nome exibidos no cabeçalho, na tela de login e no título das páginas.', 'fields' => []],
        'diagnostico' => ['group' => 'admin', 'icon' => '🩺', 'label' => 'Diagnóstico',
            'desc' => 'Verificação do ambiente de produção (somente leitura).', 'fields' => []],
        'banco' => ['group' => 'admin', 'icon' => '🗄️', 'label' => 'Banco de Dados',
            'desc' => 'Conexão PostgreSQL / MySQL gravada em web/config.local.php.', 'fields' => []],
        'email' => ['group' => 'admin', 'icon' => '✉️', 'label' => 'E-mail (SMTP)',
            'desc' => 'Servidor de envio de convites, recuperação de senha e notificações.', 'fields' => []],
        'midia' => ['group' => 'admin', 'icon' => '📡', 'label' => 'Mídia (WebRTC)',
            'desc' => 'Estado de TURN, WebSocket e broadcast.', 'fields' => []],
        'certificado' => ['group' => 'admin', 'icon' => '🔒', 'label' => 'Certificado (HTTPS)',
            'desc' => 'Certificado gratuito do Let\'s Encrypt. Câmera, microfone e broadcast exigem HTTPS.', 'fields' => []],
        // ---------------- Uso ----------------
        'sala' => ['group' => 'uso', 'icon' => '🎥', 'label' => 'Sala de Reunião',
            'desc' => 'Limites aplicados durante as reuniões.',
            'fields' => [
                ['key' => 'webrtc.max_mesh_participants', 'label' => 'Máximo de participantes em Mesh', 'type' => 'integer',
                 'default' => (int)($config['webrtc']['max_mesh_participants'] ?? 4), 'min' => 2, 'max' => 100,
                 'hint' => 'Acima deste valor a sala alerta que ultrapassou o limite recomendado da arquitetura WebRTC Mesh.'],
                ['key' => 'test_call.enabled', 'label' => 'Habilitar chamada de teste', 'type' => 'boolean',
                 'default' => (bool)($tc['enabled'] ?? true), 'hint' => 'Permite discar o número de teste para conferir câmera, microfone e áudio.'],
                ['key' => 'test_call.number', 'label' => 'Número da chamada de teste', 'type' => 'string',
                 'default' => (string)($tc['number'] ?? '*0000'), 'max' => 20, 'hint' => ''],
                ['key' => 'test_call.max_seconds', 'label' => 'Duração máxima da chamada de teste (segundos)', 'type' => 'integer',
                 'default' => (int)($tc['max_seconds'] ?? 120), 'min' => 5, 'max' => 3600, 'hint' => ''],
            ]],
        'chat' => ['group' => 'uso', 'icon' => '💬', 'label' => 'Chat',
            'desc' => 'Mensagens e arquivos trocados dentro das salas.',
            'fields' => [
                ['key' => 'chat.max_message_length', 'label' => 'Tamanho máximo da mensagem (caracteres)', 'type' => 'integer',
                 'default' => 2000, 'min' => 100, 'max' => 20000, 'hint' => 'Mensagens maiores são recusadas.'],
                ['key' => 'chat.upload_max_mb', 'label' => 'Tamanho máximo de arquivo enviado (MB)', 'type' => 'integer',
                 'default' => 100, 'min' => 1, 'max' => 2048,
                 'hint' => 'O limite efetivo também depende de upload_max_filesize e post_max_size do PHP.'],
                ['key' => 'test_call.chat_echo', 'label' => 'Usuário de teste responde no chat (@teste, @eco)', 'type' => 'boolean',
                 'default' => (bool)($tc['chat_echo'] ?? true), 'hint' => ''],
            ]],
        'doctor' => ['group' => 'uso', 'icon' => '🤖', 'label' => 'IA Doctor',
            'desc' => 'Usuário de inteligência artificial que responde nas conversas (API compatível com OpenAI).', 'fields' => []],
    ];
}

function admin_settings_groups(): array {
    return ['admin' => 'Administração', 'uso' => 'Uso'];
}

/** Lê o valor atual (system_parameters com fallback para config.php). */
function admin_setting_value(array $f): mixed {
    return get_system_parameter($f['key'], $f['default']);
}

/** Valida e grava os campos de um tipo. Retorna [ok, mensagem]. */
function admin_settings_save(array $type, array $post, int $userId): array {
    $values = [];
    foreach ($type['fields'] as $f) {
        $name = str_replace('.', '__', $f['key']);
        $raw = $post[$name] ?? null;
        switch ($f['type']) {
            case 'integer':
                $v = filter_var($raw, FILTER_VALIDATE_INT);
                if ($v === false || $v < $f['min'] || $v > $f['max']) {
                    return [false, $f['label'].': informe um número entre '.$f['min'].' e '.$f['max'].'.'];
                }
                break;
            case 'boolean':
                $v = !empty($raw) ? 'true' : 'false';
                break;
            case 'url':
                $v = trim((string)$raw);
                if ($v !== '' && !preg_match('#^(https?://|/)#i', $v)) {
                    return [false, $f['label'].': use um endereço começando com http://, https:// ou /.'];
                }
                if (mb_strlen($v) > ($f['max'] ?? 500)) return [false, $f['label'].': muito longo.'];
                break;
            default:
                $v = trim((string)$raw);
                if ($v === '') return [false, $f['label'].': não pode ficar vazio.'];
                if (mb_strlen($v) > ($f['max'] ?? 255)) return [false, $f['label'].': muito longo.'];
        }
        $values[$f['key']] = [$v, $f];
    }
    foreach ($values as $key => [$v, $f]) {
        $type = $f['type'] === 'url' ? 'string' : $f['type'];
        if (!set_system_parameter($key, $v, $type, $f['label'], $userId)) {
            return [false, 'Não foi possível gravar '.$f['label'].'. Verifique a tabela system_parameters.'];
        }
        audit_log('update_system_parameter', 'system_parameters', $key, ['value' => $v]);
    }
    return [true, 'Configurações de '.$type['label'].' salvas.'];
}
