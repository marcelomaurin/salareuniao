<?php
declare(strict_types=1);

/*
 * Fluxos do Portal (modelo SharePoint / Power Automate).
 *
 * Um fluxo tem UM gatilho (o que dispara) e uma lista de PASSOS. Cada passo é uma ação e
 * pode ter uma condição ("só executar se ..."). O passo "parar" encerra o fluxo e o passo
 * "aprovacao" pede aprovação e guarda os passos "ao aprovar" e "ao recusar", que rodam
 * quando a aprovação termina.
 *
 * Os eventos não executam nada durante o clique do usuário: entram numa FILA
 * (portal_flow_queue) que é processada depois que a página já foi entregue e pelo
 * agendador (bin/portal_flows.php, a cada minuto). Falhas são repetidas até 3 vezes,
 * continuando do passo que falhou, e cada execução guarda o resultado de cada passo.
 *
 * Fluxos antigos (uma ação em action_type) continuam funcionando: viram um passo só.
 *
 * Requer lib/bootstrap.php e lib/portal.php carregados.
 */

const PORTAL_FLOW_TRIGGERS = [
    // grupo => [chave => rótulo]
    'Manual' => [
        'manual' => 'Execução manual',
        'document_selected' => 'Documento escolhido (botão ⚡ no documento)',
        'item_selected' => 'Item de lista escolhido (botão ⚡ no item)',
    ],
    'Documentos' => [
        'document_created' => 'Documento enviado',
        'document_updated' => 'Nova versão de documento',
        'document_moved' => 'Documento movido',
        'document_deleted' => 'Documento excluído',
    ],
    'Listas' => [
        'list_item_created' => 'Item adicionado em lista',
        'list_item_updated' => 'Item alterado em lista',
        'list_item_deleted' => 'Item excluído de lista',
        'date_column' => 'Data de uma coluna chegando (lembrete de vencimento)',
    ],
    'Tarefas' => [
        'task_created' => 'Tarefa criada',
        'task_completed' => 'Tarefa concluída',
        'task_due_soon' => 'Tarefa perto do prazo',
        'task_overdue' => 'Tarefa atrasada',
    ],
    'Aprovações' => [
        'approval_completed' => 'Aprovação terminada',
    ],
    'Agenda' => [
        'schedule' => 'Agendado (todo dia, semana ou mês)',
    ],
    'Site e reuniões' => [
        'member_added' => 'Membro adicionado ao site',
        'room_scheduled' => 'Reunião marcada no site',
        'room_closed' => 'Reunião encerrada',
        'recording_ready' => 'Gravação de reunião pronta',
        'participant_joined' => 'Participante entrou na reunião',
    ],
    'Outros sistemas' => [
        'webhook' => 'Chamada de outro sistema',
    ],
];

const PORTAL_FLOW_ACTIONS = [
    'email_grupo' => 'Enviar e-mail aos membros (só quem tem acesso ao item)',
    'email_pessoa' => 'Enviar e-mail a uma pessoa (responsável, autor, coluna...)',
    'email_pessoas' => 'Enviar e-mail para endereços',
    'aviso' => 'Aviso dentro do sistema',
    'mensagem_canal' => 'Publicar mensagem num canal de conversa',
    'criar_tarefa' => 'Criar tarefa (com responsável e prazo)',
    'status_tarefa' => 'Mudar o estado da tarefa',
    'alterar_item' => 'Alterar coluna do item da lista',
    'criar_item' => 'Criar item em outra lista',
    'copiar_documento' => 'Copiar o documento para outro local',
    'mover_documento' => 'Mover o documento para outro local',
    'permissao' => 'Mudar permissão do documento',
    'aprovacao' => 'Pedir aprovação',
    'chamar_sistema' => 'Chamar outro sistema (envia os dados em JSON)',
    'parar' => 'Parar o fluxo',
];

const PORTAL_FLOW_OPS = [
    'igual' => 'é igual a',
    'diferente' => 'é diferente de',
    'contem' => 'contém',
    'nao_contem' => 'não contém',
    'vazio' => 'está vazio',
    'nao_vazio' => 'não está vazio',
    'maior' => 'é maior que',
    'menor' => 'é menor que',
];

/* =====================================================================
 * Esquema
 * ===================================================================== */

function portal_flows_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $pg = db_is_pgsql($pdo);
    $id = $pg ? 'BIGSERIAL PRIMARY KEY' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
    $ref = $pg ? 'BIGINT' : 'BIGINT UNSIGNED';
    $ts = $pg ? 'TIMESTAMP' : 'DATETIME';
    $txt = $pg ? 'TEXT' : 'LONGTEXT';
    $end = $pg ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $tables = [
        "CREATE TABLE IF NOT EXISTS portal_flow_queue (
            id {$id},
            portal_id {$ref} NOT NULL,
            workflow_id {$ref} NOT NULL DEFAULT 0,
            kind VARCHAR(20) NOT NULL DEFAULT 'workflow',
            payload_json {$txt} NOT NULL,
            user_id {$ref} NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'pending',
            attempts INT NOT NULL DEFAULT 0,
            next_step INT NOT NULL DEFAULT 0,
            run_after {$ts} NOT NULL DEFAULT CURRENT_TIMESTAMP,
            locked_at {$ts} NULL,
            last_error VARCHAR(500) NULL,
            created_at {$ts} NOT NULL DEFAULT CURRENT_TIMESTAMP,
            finished_at {$ts} NULL
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_flow_fired (
            workflow_id {$ref} NOT NULL,
            fire_key VARCHAR(120) NOT NULL,
            fired_at {$ts} NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (workflow_id, fire_key)
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_notifications (
            id {$id},
            portal_id {$ref} NOT NULL,
            user_id {$ref} NOT NULL,
            title VARCHAR(200) NOT NULL,
            body TEXT NULL,
            link VARCHAR(500) NULL,
            created_at {$ts} NOT NULL DEFAULT CURRENT_TIMESTAMP,
            read_at {$ts} NULL
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_subscriptions (
            id {$id},
            portal_id {$ref} NOT NULL,
            user_id {$ref} NOT NULL,
            object_type VARCHAR(12) NOT NULL,
            object_id {$ref} NOT NULL,
            created_at {$ts} NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (user_id, object_type, object_id)
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_approvals (
            id {$id},
            portal_id {$ref} NOT NULL,
            workflow_id {$ref} NULL,
            object_type VARCHAR(12) NOT NULL DEFAULT '',
            object_id {$ref} NOT NULL DEFAULT 0,
            title VARCHAR(255) NOT NULL,
            message TEXT NULL,
            mode VARCHAR(10) NOT NULL DEFAULT 'primeiro',
            status VARCHAR(12) NOT NULL DEFAULT 'pendente',
            requested_by {$ref} NULL,
            due_at {$ts} NULL,
            reminder_days INT NOT NULL DEFAULT 0,
            last_reminder_at {$ts} NULL,
            on_expire VARCHAR(10) NOT NULL DEFAULT 'recusar',
            config_json {$txt} NOT NULL,
            created_at {$ts} NOT NULL DEFAULT CURRENT_TIMESTAMP,
            completed_at {$ts} NULL,
            result_comment TEXT NULL
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_approval_responses (
            id {$id},
            approval_id {$ref} NOT NULL,
            user_id {$ref} NOT NULL,
            decision VARCHAR(12) NOT NULL DEFAULT 'pendente',
            comment TEXT NULL,
            responded_at {$ts} NULL,
            UNIQUE (approval_id, user_id)
        ){$end}",
    ];
    foreach ($tables as $sql) {
        try { $pdo->exec($sql); } catch (Throwable $e) { error_log('portal_flows schema: ' . $e->getMessage()); }
    }
    $cols = [
        'portal_workflows' => ['steps_json ' . $txt . ' NULL', 'trigger_config_json TEXT NULL', 'next_run_at ' . $ts . ' NULL', 'fail_count INT NOT NULL DEFAULT 0'],
        'portal_workflow_logs' => ['details ' . $txt . ' NULL', 'trigger_type VARCHAR(40) NULL'],
    ];
    foreach ($cols as $table => $defs) {
        foreach ($defs as $def) {
            try {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN " . ($pg ? 'IF NOT EXISTS ' : '') . $def);
            } catch (Throwable $e) {
                // MySQL sem IF NOT EXISTS: a coluna já existe
            }
        }
    }
    foreach ([
        'CREATE INDEX idx_flow_queue_status ON portal_flow_queue (status, run_after)',
        'CREATE INDEX idx_portal_notif_user ON portal_notifications (user_id, read_at)',
        'CREATE INDEX idx_portal_approval_status ON portal_approvals (status, due_at)',
        'CREATE INDEX idx_portal_subs_object ON portal_subscriptions (object_type, object_id)',
    ] as $ix) {
        try { $pdo->exec($pg ? str_replace('CREATE INDEX ', 'CREATE INDEX IF NOT EXISTS ', $ix) : $ix); } catch (Throwable $e) {}
    }
}

/* =====================================================================
 * Utilidades
 * ===================================================================== */

function portal_flow_now(): string
{
    return date('Y-m-d H:i:s');
}

function portal_flow_label(string $trigger): string
{
    foreach (PORTAL_FLOW_TRIGGERS as $items) {
        if (isset($items[$trigger])) {
            return $items[$trigger];
        }
    }
    return $trigger;
}

function portal_flow_valid_trigger(string $trigger): bool
{
    foreach (PORTAL_FLOW_TRIGGERS as $items) {
        if (isset($items[$trigger])) {
            return true;
        }
    }
    return false;
}

/** Endereço completo de uma página do portal (para e-mails e avisos). */
function portal_flow_abs_url(string $relative): string
{
    global $config;
    $base = rtrim((string)($config['app']['base_url'] ?? ''), '/');
    return $base !== '' ? $base . '/' . ltrim($relative, '/') : $relative;
}

function portal_flow_portal(PDO $pdo, int $portalId): ?array
{
    static $cache = [];
    if (!isset($cache[$portalId])) {
        $st = $pdo->prepare('SELECT * FROM portals WHERE id = ?');
        $st->execute([$portalId]);
        $cache[$portalId] = $st->fetch() ?: null;
    }
    return $cache[$portalId];
}

function portal_flow_user(PDO $pdo, int $userId): ?array
{
    if ($userId <= 0) {
        return null;
    }
    $st = $pdo->prepare('SELECT id, name, email, role, active FROM users WHERE id = ?');
    $st->execute([$userId]);
    return $st->fetch() ?: null;
}

/** Papel da pessoa no site, sem depender da sessão. */
function portal_flow_role(PDO $pdo, array $portal, int $userId): ?string
{
    $u = portal_flow_user($pdo, $userId);
    return $u ? portal_role($pdo, $u, $portal) : null;
}

/** A pessoa pode ler o item do contexto (documento) com as permissões por pasta? */
function portal_flow_user_can_read(PDO $pdo, array $portal, int $userId, array $ctx): bool
{
    $role = portal_flow_role($pdo, $portal, $userId);
    if ($role === null) {
        return false;
    }
    if (!empty($ctx['document_id']) && !empty($ctx['library_id'])) {
        $acl = portal_acl_context($pdo, (int)$portal['id'], portal_flow_user($pdo, $userId), $role);
        return portal_acl_can_read($acl, (int)$ctx['library_id'], !empty($ctx['folder_id']) ? (int)$ctx['folder_id'] : null, (int)$ctx['document_id']);
    }
    return true;
}

/* =====================================================================
 * Contexto e variáveis
 * ===================================================================== */

/** Variáveis comuns a todo evento. */
function portal_flow_base_context(array $portal, ?array $user, string $trigger): array
{
    return [
        'evento' => $trigger,
        'portal' => (string)$portal['name'],
        'portal_slug' => (string)$portal['slug'],
        'usuario' => (string)($user['name'] ?? 'Sistema'),
        'usuario_id' => (int)($user['id'] ?? 0),
        'usuario_email' => (string)($user['email'] ?? ''),
        'data' => date('d/m/Y'),
        'hora' => date('H:i'),
        'link' => portal_flow_abs_url(portal_url_for($portal)),
    ];
}

/** Variáveis de um documento. */
function portal_flow_doc_context(PDO $pdo, array $portal, array $doc): array
{
    $st = $pdo->prepare('SELECT name FROM portal_libraries WHERE id = ?');
    $st->execute([(int)$doc['library_id']]);
    $libName = (string)$st->fetchColumn();
    $folderName = '';
    if (!empty($doc['folder_id'])) {
        $st = $pdo->prepare('SELECT name FROM portal_folders WHERE id = ?');
        $st->execute([(int)$doc['folder_id']]);
        $folderName = (string)$st->fetchColumn();
    }
    $author = portal_flow_user($pdo, (int)($doc['uploaded_by'] ?? 0));
    return [
        'document_id' => (int)$doc['id'],
        'library_id' => (int)$doc['library_id'],
        'folder_id' => !empty($doc['folder_id']) ? (int)$doc['folder_id'] : 0,
        'documento' => (string)$doc['original_name'],
        'biblioteca' => $libName,
        'pasta' => $folderName,
        'versao' => (string)($doc['version_no'] ?? 1),
        'comentario' => (string)($doc['version_comment'] ?? ''),
        'tamanho' => portal_human_size((int)($doc['file_size'] ?? 0)),
        'criado_por' => (string)($author['name'] ?? ''),
        'criado_por_id' => (int)($author['id'] ?? 0),
        'criado_por_email' => (string)($author['email'] ?? ''),
        'link' => portal_flow_abs_url(portal_url_for($portal, 'docs', array_filter(['lib' => (int)$doc['library_id'], 'folder' => !empty($doc['folder_id']) ? (int)$doc['folder_id'] : null]))),
        'link_arquivo' => portal_flow_abs_url('portal_file.php?doc=' . (int)$doc['id']),
        'object' => ['type' => 'document', 'id' => (int)$doc['id']],
    ];
}

/** Variáveis de um item de lista (cada coluna vira {{campo:Nome}}). */
function portal_flow_item_context(PDO $pdo, array $portal, array $list, array $item): array
{
    $data = json_decode((string)($item['data_json'] ?? '{}'), true);
    if (!is_array($data)) {
        $data = [];
    }
    $author = portal_flow_user($pdo, (int)($item['created_by'] ?? 0));
    $editor = portal_flow_user($pdo, (int)($item['updated_by'] ?? 0));
    $ctx = [
        'list_id' => (int)$list['id'],
        'item_id' => (int)($item['id'] ?? 0),
        'lista' => (string)$list['name'],
        'item' => implode(' | ', array_filter(array_map('strval', $data), static fn($v) => $v !== '')),
        'criado_por' => (string)($author['name'] ?? ''),
        'criado_por_id' => (int)($author['id'] ?? 0),
        'criado_por_email' => (string)($author['email'] ?? ''),
        'alterado_por' => (string)($editor['name'] ?? ''),
        'alterado_por_id' => (int)($editor['id'] ?? 0),
        'campos' => array_map('strval', $data),
        'link' => portal_flow_abs_url(portal_url_for($portal, 'lists', ['list' => (int)$list['id']])),
        'object' => ['type' => 'list_item', 'id' => (int)($item['id'] ?? 0)],
    ];
    return $ctx;
}

/** Variáveis de uma tarefa. */
function portal_flow_task_context(PDO $pdo, array $portal, array $task): array
{
    $resp = portal_flow_user($pdo, (int)($task['assigned_to'] ?? 0));
    $author = portal_flow_user($pdo, (int)($task['created_by'] ?? 0));
    return [
        'task_id' => (int)$task['id'],
        'tarefa' => (string)$task['title'],
        'descricao' => (string)($task['description'] ?? ''),
        'responsavel' => (string)($resp['name'] ?? ''),
        'responsavel_id' => (int)($resp['id'] ?? 0),
        'responsavel_email' => (string)($resp['email'] ?? ''),
        'prazo' => portal_flow_fmt_date((string)($task['due_date'] ?? '')),
        'prioridade' => (string)(PORTAL_TASK_PRIORITIES[$task['priority'] ?? ''] ?? ($task['priority'] ?? '')),
        'status' => (string)(PORTAL_TASK_STATUSES[$task['status'] ?? ''] ?? ($task['status'] ?? '')),
        'criado_por' => (string)($author['name'] ?? ''),
        'criado_por_id' => (int)($author['id'] ?? 0),
        'criado_por_email' => (string)($author['email'] ?? ''),
        'link' => portal_flow_abs_url(portal_url_for($portal, 'tasks')),
        'object' => ['type' => 'task', 'id' => (int)$task['id']],
    ];
}

/** Variáveis de uma reunião. */
function portal_flow_room_context(PDO $pdo, array $room): array
{
    return [
        'room_id' => (int)$room['id'],
        'sala' => (string)$room['name'],
        'inicio' => !empty($room['starts_at']) ? date('d/m/Y H:i', strtotime((string)$room['starts_at']) ?: time()) : '',
    ];
}

/** Lê uma data em AAAA-MM-DD, DD/MM/AAAA ou DD-MM-AAAA. */
function portal_flow_parse_date(string $v): ?string
{
    $v = trim($v);
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
    }
    if (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})/', $v, $m) && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }
    return null;
}

function portal_flow_fmt_date(string $v): string
{
    $d = portal_flow_parse_date($v);
    return $d ? date('d/m/Y', strtotime($d)) : $v;
}

/** Valor de uma variável: chave, "campo:Coluna" ou "dados:chave". */
function portal_flow_var(array $ctx, string $key)
{
    $key = trim($key);
    if (strncmp($key, 'campo:', 6) === 0) {
        return $ctx['campos'][substr($key, 6)] ?? '';
    }
    if (strncmp($key, 'dados:', 6) === 0) {
        $v = $ctx['dados'] ?? [];
        foreach (explode('.', substr($key, 6)) as $part) {
            $v = is_array($v) && array_key_exists($part, $v) ? $v[$part] : '';
        }
        return is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE);
    }
    $v = $ctx[$key] ?? '';
    return is_scalar($v) ? (string)$v : '';
}

/** Troca {{variavel}}, {{campo:Coluna}} e {{dados:chave}} pelos valores. */
function portal_flow_render(string $tpl, array $ctx): string
{
    return (string)preg_replace_callback('/\{\{\s*([^{}]+?)\s*\}\}/u', static fn($m) => portal_flow_var($ctx, $m[1]), $tpl);
}

/** Avalia a condição de um passo. */
function portal_flow_condition(array $cond, array $ctx): bool
{
    $field = trim((string)($cond['field'] ?? ''));
    if ($field === '') {
        return true;
    }
    $left = mb_strtolower(trim((string)portal_flow_var($ctx, $field)));
    $right = mb_strtolower(trim(portal_flow_render((string)($cond['value'] ?? ''), $ctx)));
    $num = static function (string $v) {
        $d = portal_flow_parse_date($v);
        if ($d) return (float)strtotime($d);
        $n = str_replace(['.', ','], ['', '.'], $v);
        return is_numeric($n) ? (float)$n : (is_numeric($v) ? (float)$v : null);
    };
    switch ((string)($cond['op'] ?? 'igual')) {
        case 'igual': return $left === $right;
        case 'diferente': return $left !== $right;
        case 'contem': return $right === '' || mb_strpos($left, $right) !== false;
        case 'nao_contem': return $right === '' || mb_strpos($left, $right) === false;
        case 'vazio': return $left === '';
        case 'nao_vazio': return $left !== '';
        case 'maior':
        case 'menor':
            $a = $num($left);
            $b = $num($right);
            if ($a === null || $b === null) return false;
            return $cond['op'] === 'maior' ? $a > $b : $a < $b;
    }
    return false;
}

/* =====================================================================
 * Pessoas (destinatários, responsáveis, aprovadores)
 * ===================================================================== */

/**
 * Resolve quem: 'usuario', 'criado_por', 'alterado_por', 'responsavel', 'proprietarios',
 * 'membros', 'grupo' (todos com acesso ao item), 'campo:Coluna' (e-mail ou nome de um
 * membro), 'id:N' ou uma lista separada por vírgula. Devolve só membros do site.
 */
function portal_flow_people(PDO $pdo, array $portal, array $ctx, string $who): array
{
    $pid = (int)$portal['id'];
    $out = [];
    $add = static function (?array $u) use (&$out) {
        if ($u && !empty($u['active']) && !isset($out[(int)$u['id']])) {
            $out[(int)$u['id']] = $u;
        }
    };
    $members = static function (string $roleSql = '') use ($pdo, $pid): array {
        $st = $pdo->prepare("SELECT u.id, u.name, u.email, u.role, u.active FROM portal_members m JOIN users u ON u.id = m.user_id WHERE m.portal_id = ? {$roleSql}");
        $st->execute([$pid]);
        return $st->fetchAll();
    };
    foreach (preg_split('/\s*,\s*/', trim($who)) ?: [] as $w) {
        if ($w === '') continue;
        if (in_array($w, ['usuario', 'criado_por', 'alterado_por', 'responsavel'], true)) {
            $add(portal_flow_user($pdo, (int)($ctx[$w . '_id'] ?? 0)));
        } elseif ($w === 'proprietarios') {
            foreach ($members("AND m.role = 'owner'") as $u) $add($u);
        } elseif ($w === 'membros' || $w === 'grupo') {
            foreach ($members() as $u) {
                if ($w === 'membros' || portal_flow_user_can_read($pdo, $portal, (int)$u['id'], $ctx)) $add($u);
            }
        } elseif (strncmp($w, 'id:', 3) === 0) {
            $add(portal_flow_user($pdo, (int)substr($w, 3)));
        } elseif (strncmp($w, 'campo:', 6) === 0) {
            foreach (preg_split('/[,;]+/', (string)portal_flow_var($ctx, $w)) ?: [] as $val) {
                $val = mb_strtolower(trim($val));
                if ($val === '') continue;
                foreach ($members() as $u) {
                    if (mb_strtolower((string)$u['email']) === $val || mb_strtolower((string)$u['name']) === $val) $add($u);
                }
            }
        }
    }
    // Só quem é do site (um usuário avulso por id ou campo precisa ser membro)
    $ids = array_column($members(), 'id');
    return array_values(array_filter($out, static fn($u) => in_array($u['id'], $ids) || portal_is_sysadmin($u)));
}

/* =====================================================================
 * Avisos dentro do sistema e e-mail
 * ===================================================================== */

function portal_flow_notify(PDO $pdo, int $portalId, int $userId, string $title, string $body = '', string $link = ''): void
{
    portal_flows_ensure_schema($pdo);
    $pdo->prepare('INSERT INTO portal_notifications (portal_id, user_id, title, body, link) VALUES (?, ?, ?, ?, ?)')
        ->execute([$portalId, $userId, mb_substr($title, 0, 200), $body !== '' ? mb_substr($body, 0, 4000) : null, $link !== '' ? mb_substr($link, 0, 500) : null]);
}

function portal_flow_unread_count(PDO $pdo, int $portalId, int $userId): int
{
    try {
        $st = $pdo->prepare('SELECT COUNT(*) FROM portal_notifications WHERE portal_id = ? AND user_id = ? AND read_at IS NULL');
        $st->execute([$portalId, $userId]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/** Envia e-mail. Devolve true se saiu. */
function portal_flow_mail(string $to, string $subject, string $body, array $portal, string $link = ''): bool
{
    global $config;
    require_once __DIR__ . '/mailer.php';
    $html = '<p>' . nl2br(html_escape($body)) . '</p>';
    if ($link !== '') {
        $html .= '<p><a href="' . html_escape($link) . '">Abrir no portal</a></p>';
    }
    return send_app_mail($config, $to, $subject, mail_layout($subject, $html, 'Portal: ' . (string)$portal['name']));
}

/* =====================================================================
 * Fila
 * ===================================================================== */

function portal_flow_enqueue(PDO $pdo, int $portalId, int $workflowId, string $kind, array $payload, ?int $userId, ?string $runAfter = null): int
{
    portal_flows_ensure_schema($pdo);
    $pdo->prepare('INSERT INTO portal_flow_queue (portal_id, workflow_id, kind, payload_json, user_id, run_after) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$portalId, $workflowId, $kind, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $userId, $runAfter ?? portal_flow_now()]);
    portal_flow_kick();
    return portal_last_id($pdo, 'portal_flow_queue');
}

/**
 * Processa a fila depois que a página foi entregue ao usuário (para quem não tem o
 * agendador no cron). Pode ser desligado com 'fluxos' => ['executar_apos_pagina' => false].
 */
function portal_flow_kick(): void
{
    global $config;
    static $registered = false;
    if ($registered || PHP_SAPI === 'cli' || (($config['fluxos']['executar_apos_pagina'] ?? true) === false)) {
        return;
    }
    $registered = true;
    register_shutdown_function(static function () {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        ignore_user_abort(true);
        try {
            portal_flow_process_queue(get_pdo(), 8, 20);
        } catch (Throwable $e) {
            error_log('portal_flow_kick: ' . $e->getMessage());
        }
    });
}

/** Processa até $max trabalhos ou $seconds segundos. Devolve quantos rodaram. */
function portal_flow_process_queue(PDO $pdo, int $max = 50, int $seconds = 50): int
{
    portal_flows_ensure_schema($pdo);
    $start = time();
    $done = 0;
    // Trabalhos presos (processo caiu no meio) voltam para a fila depois de 10 minutos
    $stale = date('Y-m-d H:i:s', time() - 600);
    $pdo->prepare("UPDATE portal_flow_queue SET status = 'pending' WHERE status = 'running' AND locked_at < ?")->execute([$stale]);
    while ($done < $max && time() - $start < $seconds) {
        $st = $pdo->prepare("SELECT * FROM portal_flow_queue WHERE status = 'pending' AND run_after <= ? ORDER BY id LIMIT 1");
        $st->execute([portal_flow_now()]);
        $job = $st->fetch();
        if (!$job) {
            break;
        }
        $claim = $pdo->prepare("UPDATE portal_flow_queue SET status = 'running', locked_at = ?, attempts = attempts + 1 WHERE id = ? AND status = 'pending'");
        $claim->execute([portal_flow_now(), (int)$job['id']]);
        if ($claim->rowCount() !== 1) {
            continue; // outro processo pegou
        }
        $job['attempts'] = (int)$job['attempts'] + 1;
        portal_flow_run_job($pdo, $job);
        $done++;
    }
    return $done;
}

function portal_flow_run_job(PDO $pdo, array $job): void
{
    $payload = json_decode((string)$job['payload_json'], true) ?: [];
    $portal = portal_flow_portal($pdo, (int)$job['portal_id']);
    $finish = static function (string $status, ?string $err = null, int $nextStep = 0, ?string $runAfter = null) use ($pdo, $job) {
        $pdo->prepare('UPDATE portal_flow_queue SET status = ?, last_error = ?, next_step = ?, run_after = COALESCE(?, run_after), finished_at = ? WHERE id = ?')
            ->execute([$status, $err !== null ? mb_substr($err, 0, 500) : null, $nextStep, $runAfter, in_array($status, ['done', 'error'], true) ? portal_flow_now() : null, (int)$job['id']]);
    };
    if (!$portal) {
        $finish('error', 'Site não encontrado.');
        return;
    }
    try {
        if ($job['kind'] === 'subscribers') {
            portal_flow_notify_subscribers($pdo, $portal, $payload['ctx'] ?? [], (int)($job['user_id'] ?? 0));
            $finish('done');
            return;
        }
        $wf = null;
        if ((int)$job['workflow_id'] > 0) {
            $st = $pdo->prepare('SELECT * FROM portal_workflows WHERE id = ?');
            $st->execute([(int)$job['workflow_id']]);
            $wf = $st->fetch() ?: null;
            if (!$wf) {
                $finish('error', 'Fluxo excluído.');
                return;
            }
        }
        $steps = $job['kind'] === 'steps' ? ($payload['steps'] ?? []) : portal_flow_steps($wf ?? []);
        $ctx = $payload['ctx'] ?? [];
        $res = portal_flow_run_steps($pdo, $portal, $wf, $steps, $ctx, (int)($job['user_id'] ?? 0), (int)$job['next_step']);
        $prev = $payload['log'] ?? [];
        $log = array_merge($prev, $res['log']);
        if ($res['status'] === 'error' && (int)$job['attempts'] < 3) {
            // Tenta de novo a partir do passo que falhou: 1, 5 e 15 minutos
            $wait = [1 => 60, 2 => 300][(int)$job['attempts']] ?? 900;
            $payload['log'] = $log;
            $pdo->prepare('UPDATE portal_flow_queue SET payload_json = ? WHERE id = ?')->execute([json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (int)$job['id']]);
            $finish('pending', $res['error'], $res['failed_step'], date('Y-m-d H:i:s', time() + $wait));
            return;
        }
        if ($wf) {
            portal_flow_log($pdo, $wf, $res['status'], $log, (int)($job['user_id'] ?? 0), (string)($ctx['evento'] ?? ''));
        }
        $finish($res['status'] === 'error' ? 'error' : 'done', $res['error']);
    } catch (Throwable $e) {
        error_log('portal_flow job ' . $job['id'] . ': ' . $e->getMessage());
        if ((int)$job['attempts'] < 3) {
            $finish('pending', $e->getMessage(), (int)$job['next_step'], date('Y-m-d H:i:s', time() + 300));
        } else {
            $finish('error', $e->getMessage());
        }
    }
}

/** Grava o histórico da execução e pausa o fluxo depois de 5 falhas seguidas. */
function portal_flow_log(PDO $pdo, array $wf, string $status, array $log, int $userId, string $trigger): void
{
    $summary = implode(' · ', array_map(static fn($l) => $l['msg'], array_filter($log, static fn($l) => ($l['status'] ?? '') !== 'pulado')));
    $pdo->prepare('UPDATE portal_workflows SET last_run_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([(int)$wf['id']]);
    $pdo->prepare('INSERT INTO portal_workflow_logs (workflow_id, status, summary, executed_by, details, trigger_type) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([(int)$wf['id'], $status === 'error' ? 'error' : 'ok', mb_substr($summary ?: 'Nenhum passo executado.', 0, 500), $userId ?: null,
                   json_encode($log, JSON_UNESCAPED_UNICODE), $trigger ?: null]);
    if ($status === 'error') {
        $pdo->prepare('UPDATE portal_workflows SET fail_count = fail_count + 1 WHERE id = ?')->execute([(int)$wf['id']]);
        $st = $pdo->prepare('SELECT fail_count FROM portal_workflows WHERE id = ?');
        $st->execute([(int)$wf['id']]);
        if ((int)$st->fetchColumn() >= 5) {
            $pdo->prepare('UPDATE portal_workflows SET active = 0 WHERE id = ?')->execute([(int)$wf['id']]);
            $pdo->prepare('INSERT INTO portal_workflow_logs (workflow_id, status, summary, trigger_type) VALUES (?, ?, ?, ?)')
                ->execute([(int)$wf['id'], 'error', 'Fluxo pausado sozinho depois de 5 falhas seguidas. Corrija e ative de novo.', 'sistema']);
        }
    } else {
        $pdo->prepare('UPDATE portal_workflows SET fail_count = 0 WHERE id = ?')->execute([(int)$wf['id']]);
    }
}

/* =====================================================================
 * Passos
 * ===================================================================== */

/** Passos do fluxo (fluxos antigos viram um passo só). */
function portal_flow_steps(array $wf): array
{
    $steps = json_decode((string)($wf['steps_json'] ?? ''), true);
    if (is_array($steps) && $steps) {
        return $steps;
    }
    $cfg = json_decode((string)($wf['action_config_json'] ?? '{}'), true) ?: [];
    $subject = (string)($cfg['subject'] ?? '');
    $body = (string)($cfg['body'] ?? '');
    return match ((string)($wf['action_type'] ?? '')) {
        'send_email_group' => [['action' => 'email_grupo', 'quem' => 'membros', 'assunto' => $subject, 'texto' => $body]],
        'send_email_custom' => [['action' => 'email_pessoas', 'para' => (string)($cfg['to'] ?? ''), 'assunto' => $subject, 'texto' => $body]],
        'create_task' => [['action' => 'criar_tarefa', 'titulo' => $subject, 'texto' => $body]],
        'post_chat' => [['action' => 'mensagem_canal', 'canal' => 0, 'texto' => ($subject !== '' ? $subject . ': ' : '') . $body]],
        default => [],
    };
}

/**
 * Executa os passos a partir de $from. Devolve status (ok|error|parado), log por passo,
 * erro e o passo que falhou.
 */
function portal_flow_run_steps(PDO $pdo, array $portal, ?array $wf, array $steps, array $ctx, int $userId, int $from = 0): array
{
    $log = [];
    $wfName = (string)($wf['name'] ?? 'Fluxo');
    foreach (array_values($steps) as $i => $step) {
        if ($i < $from) {
            continue;
        }
        $action = (string)($step['action'] ?? '');
        $label = PORTAL_FLOW_ACTIONS[$action] ?? $action;
        if (!empty($step['se']) && is_array($step['se']) && !portal_flow_condition($step['se'], $ctx)) {
            $log[] = ['step' => $i + 1, 'action' => $action, 'status' => 'pulado', 'msg' => 'Passo ' . ($i + 1) . ' pulado (condição não atendida)'];
            continue;
        }
        if ($action === 'parar') {
            $log[] = ['step' => $i + 1, 'action' => $action, 'status' => 'ok', 'msg' => 'Fluxo parado no passo ' . ($i + 1)];
            return ['status' => 'parado', 'log' => $log, 'error' => null, 'failed_step' => 0];
        }
        try {
            $msg = portal_flow_action($pdo, $portal, $wf, $step, $ctx, $userId);
            $log[] = ['step' => $i + 1, 'action' => $action, 'status' => 'ok', 'msg' => $msg];
        } catch (Throwable $e) {
            $log[] = ['step' => $i + 1, 'action' => $action, 'status' => 'erro', 'msg' => 'Passo ' . ($i + 1) . ' (' . $label . '): ' . $e->getMessage()];
            return ['status' => 'error', 'log' => $log, 'error' => $e->getMessage(), 'failed_step' => $i];
        }
    }
    return ['status' => 'ok', 'log' => $log, 'error' => null, 'failed_step' => 0];
}

/** Executa uma ação. Devolve um resumo; lança exceção quando falha. */
function portal_flow_action(PDO $pdo, array $portal, ?array $wf, array $step, array &$ctx, int $userId): string
{
    $pid = (int)$portal['id'];
    $r = static fn(string $k, string $def = '') => portal_flow_render((string)($step[$k] ?? $def), $ctx);
    $wfName = (string)($wf['name'] ?? 'Fluxo');
    $subject = static fn() => $r('assunto') !== '' ? $r('assunto') : '[' . $portal['name'] . '] ' . $wfName;
    $link = (string)($ctx['link'] ?? '');

    switch ((string)($step['action'] ?? '')) {
        case 'email_grupo':
        case 'email_pessoa': {
            $who = $step['action'] === 'email_grupo' ? ((string)($step['quem'] ?? 'grupo') === 'membros' ? 'membros' : 'grupo') : (string)($step['quem'] ?? 'responsavel');
            $people = portal_flow_people($pdo, $portal, $ctx, $who);
            // Nunca manda o nome de um documento restrito para quem não pode lê-lo
            $people = array_values(array_filter($people, static fn($u) => portal_flow_user_can_read($pdo, $portal, (int)$u['id'], $ctx)));
            if (!$people) return 'E-mail: ninguém para avisar';
            $sent = 0;
            foreach ($people as $u) {
                if (trim((string)$u['email']) !== '' && portal_flow_mail((string)$u['email'], $subject(), $r('texto'), $portal, $link)) $sent++;
            }
            if ($sent === 0) throw new RuntimeException('nenhum e-mail saiu (' . (function_exists('mail_last_error') ? mail_last_error() : 'verifique o servidor de e-mail') . ')');
            return "E-mail enviado para {$sent}/" . count($people) . ' pessoa(s)';
        }
        case 'email_pessoas': {
            $emails = array_filter(array_map('trim', preg_split('/[,;\s]+/', $r('para')) ?: []), static fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL));
            if (!$emails) throw new RuntimeException('nenhum endereço válido');
            $sent = 0;
            foreach ($emails as $em) {
                if (portal_flow_mail($em, $subject(), $r('texto'), $portal, $link)) $sent++;
            }
            if ($sent === 0) throw new RuntimeException('nenhum e-mail saiu');
            return "E-mail enviado para {$sent}/" . count($emails) . ' endereço(s)';
        }
        case 'aviso': {
            $people = portal_flow_people($pdo, $portal, $ctx, (string)($step['quem'] ?? 'grupo'));
            $people = array_values(array_filter($people, static fn($u) => portal_flow_user_can_read($pdo, $portal, (int)$u['id'], $ctx)));
            $title = $r('titulo') !== '' ? $r('titulo') : $wfName;
            foreach ($people as $u) {
                portal_flow_notify($pdo, $pid, (int)$u['id'], $title, $r('texto'), $link);
            }
            return 'Aviso para ' . count($people) . ' pessoa(s)';
        }
        case 'mensagem_canal': {
            $chId = (int)($step['canal'] ?? 0);
            $st = $pdo->prepare('SELECT id, name FROM portal_channels WHERE portal_id = ?' . ($chId ? ' AND id = ?' : '') . ' ORDER BY id LIMIT 1');
            $st->execute($chId ? [$pid, $chId] : [$pid]);
            $ch = $st->fetch();
            if (!$ch) throw new RuntimeException('canal de conversa não encontrado');
            $pdo->prepare('INSERT INTO portal_messages (channel_id, user_id, display_name, message) VALUES (?, ?, ?, ?)')
                ->execute([(int)$ch['id'], $userId ?: null, '⚡ ' . $wfName, mb_substr($r('texto'), 0, 2000)]);
            return 'Mensagem publicada em #' . $ch['name'];
        }
        case 'criar_tarefa': {
            $title = mb_substr(trim($r('titulo')) ?: $wfName, 0, 200);
            $resp = (string)($step['responsavel'] ?? '') !== '' ? (portal_flow_people($pdo, $portal, $ctx, (string)$step['responsavel'])[0] ?? null) : null;
            $days = (string)($step['prazo_dias'] ?? '') !== '' ? (int)$step['prazo_dias'] : null;
            $due = $days !== null ? date('Y-m-d', strtotime('+' . $days . ' days')) : null;
            $prio = array_key_exists((string)($step['prioridade'] ?? ''), PORTAL_TASK_PRIORITIES) ? (string)$step['prioridade'] : 'media';
            $pdo->prepare('INSERT INTO portal_tasks (portal_id, title, description, assigned_to, workflow_id, priority, status, due_date, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$pid, $title, $r('texto'), $resp ? (int)$resp['id'] : null, $wf ? (int)$wf['id'] : null, $prio, 'pendente', $due, $userId ?: null]);
            if ($resp) {
                portal_flow_notify($pdo, $pid, (int)$resp['id'], 'Nova tarefa para você: ' . $title, $due ? 'Prazo: ' . date('d/m/Y', strtotime($due)) : '', portal_flow_abs_url(portal_url_for($portal, 'tasks')));
            }
            return 'Tarefa criada: ' . $title . ($resp ? ' (para ' . $resp['name'] . ')' : '');
        }
        case 'status_tarefa': {
            $taskId = (int)($ctx['task_id'] ?? 0);
            $status = (string)($step['status'] ?? '');
            if (!$taskId) throw new RuntimeException('este evento não tem tarefa');
            if (!isset(PORTAL_TASK_STATUSES[$status])) throw new RuntimeException('estado inválido');
            $pdo->prepare('UPDATE portal_tasks SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND portal_id = ?')->execute([$status, $taskId, $pid]);
            return 'Tarefa marcada como ' . PORTAL_TASK_STATUSES[$status];
        }
        case 'alterar_item': {
            $itemId = (int)($ctx['item_id'] ?? 0);
            $col = (string)($step['coluna'] ?? '');
            if (!$itemId || $col === '') throw new RuntimeException('este evento não tem item de lista');
            $st = $pdo->prepare('SELECT i.* FROM portal_list_items i JOIN portal_lists l ON l.id = i.list_id WHERE i.id = ? AND l.portal_id = ?');
            $st->execute([$itemId, $pid]);
            $item = $st->fetch();
            if (!$item) throw new RuntimeException('item não encontrado');
            $data = json_decode((string)$item['data_json'], true) ?: [];
            $data[$col] = $r('valor');
            $pdo->prepare('UPDATE portal_list_items SET data_json = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([json_encode($data, JSON_UNESCAPED_UNICODE), $itemId]);
            $ctx['campos'][$col] = $data[$col];
            return 'Item alterado: ' . $col . ' = ' . $data[$col];
        }
        case 'criar_item': {
            $listId = (int)($step['lista'] ?? 0);
            $st = $pdo->prepare('SELECT * FROM portal_lists WHERE id = ? AND portal_id = ?');
            $st->execute([$listId, $pid]);
            $list = $st->fetch();
            if (!$list) throw new RuntimeException('lista de destino não encontrada');
            $cols = json_decode((string)$list['columns_json'], true) ?: [];
            $vals = is_array($step['valores'] ?? null) ? $step['valores'] : [];
            $data = [];
            foreach ($cols as $c) {
                $data[$c] = portal_flow_render((string)($vals[$c] ?? ''), $ctx);
            }
            $pdo->prepare('INSERT INTO portal_list_items (list_id, data_json, created_by) VALUES (?, ?, ?)')->execute([$listId, json_encode($data, JSON_UNESCAPED_UNICODE), $userId ?: null]);
            return 'Item criado na lista ' . $list['name'];
        }
        case 'copiar_documento':
        case 'mover_documento':
            return portal_flow_copy_move($pdo, $portal, $step, $ctx, $userId, $step['action'] === 'mover_documento');
        case 'permissao': {
            $docId = (int)($ctx['document_id'] ?? 0);
            if (!$docId) throw new RuntimeException('este evento não tem documento');
            $mode = (string)($step['modo'] ?? 'liberar');
            if ($mode === 'herdar') {
                portal_acl_inherit($pdo, 'document', $docId);
                return 'Documento voltou a seguir as permissões da pasta';
            }
            if ($mode === 'restringir') {
                portal_acl_restrict($pdo, $pid, 'document', $docId, $userId, !empty($step['copiar_membros']));
            }
            $people = (string)($step['quem'] ?? '') !== '' ? portal_flow_people($pdo, $portal, $ctx, (string)$step['quem']) : [];
            if ($people && !portal_acl_is_restricted(portal_acl_context($pdo, $pid, null, null), 'document', $docId)) {
                portal_acl_restrict($pdo, $pid, 'document', $docId, $userId, true);
            }
            foreach ($people as $u) {
                portal_acl_grant($pdo, $pid, 'document', $docId, (int)$u['id'], ($step['acesso'] ?? 'read') === 'edit' ? 'edit' : 'read', $userId);
            }
            audit_log('portal.acl_flow', 'portal', $pid, ['document_id' => $docId, 'mode' => $mode, 'workflow_id' => (int)($wf['id'] ?? 0)]);
            return 'Permissão do documento: ' . ($mode === 'restringir' ? 'restrito' : 'liberado') . ($people ? ' para ' . count($people) . ' pessoa(s)' : '');
        }
        case 'aprovacao':
            return portal_approval_start($pdo, $portal, $wf, $step, $ctx, $userId);
        case 'chamar_sistema':
            return portal_flow_http($step, $ctx, $r('url'));
    }
    throw new RuntimeException('ação desconhecida');
}

function portal_flow_copy_move(PDO $pdo, array $portal, array $step, array &$ctx, int $userId, bool $move): string
{
    $pid = (int)$portal['id'];
    $docId = (int)($ctx['document_id'] ?? 0);
    if (!$docId) throw new RuntimeException('este evento não tem documento');
    $st = $pdo->prepare('SELECT d.* FROM portal_documents d JOIN portal_libraries l ON l.id = d.library_id WHERE d.id = ? AND l.portal_id = ?');
    $st->execute([$docId, $pid]);
    $doc = $st->fetch();
    if (!$doc) throw new RuntimeException('documento não encontrado');
    $libId = (int)($step['biblioteca'] ?? 0) ?: (int)$doc['library_id'];
    $folderId = (int)($step['pasta'] ?? 0) ?: null;
    $st = $pdo->prepare('SELECT id, name FROM portal_libraries WHERE id = ? AND portal_id = ?');
    $st->execute([$libId, $pid]);
    $lib = $st->fetch();
    if (!$lib) throw new RuntimeException('biblioteca de destino não encontrada');
    if ($folderId) {
        $st = $pdo->prepare('SELECT id FROM portal_folders WHERE id = ? AND library_id = ?');
        $st->execute([$folderId, $libId]);
        if (!$st->fetchColumn()) throw new RuntimeException('pasta de destino não encontrada');
    }
    $src = portal_document_path($pdo, (int)$doc['library_id'], $pid, (string)$doc['stored_name']);
    if ($src === '') throw new RuntimeException('arquivo do documento não encontrado');
    require_once __DIR__ . '/docstore.php';
    if ($move && $libId === (int)$doc['library_id']) {
        $pdo->prepare('UPDATE portal_documents SET folder_id = ?, updated_at = NOW() WHERE id = ?')->execute([$folderId, $docId]);
        $ctx['folder_id'] = $folderId ?? 0;
        return 'Documento movido';
    }
    $stored = docstore_put(docstore_library_location($pdo, $libId), $src, (string)$doc['original_name'], false);
    if ($move) {
        portal_delete_document($pdo, (int)$doc['library_id'], $pid, (string)$doc['stored_name']);
        $pdo->prepare('UPDATE portal_documents SET library_id = ?, folder_id = ?, stored_name = ?, updated_at = NOW() WHERE id = ?')->execute([$libId, $folderId, $stored, $docId]);
        $ctx['library_id'] = $libId;
        $ctx['folder_id'] = $folderId ?? 0;
        return 'Documento movido para ' . $lib['name'];
    }
    $pdo->prepare('INSERT INTO portal_documents (library_id, folder_id, original_name, stored_name, file_size, mime_type, uploaded_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())')
        ->execute([$libId, $folderId, (string)$doc['original_name'], $stored, (int)$doc['file_size'], (string)$doc['mime_type'], $userId ?: ($doc['uploaded_by'] ?? null)]);
    return 'Documento copiado para ' . $lib['name'];
}

/** Chama outro sistema com os dados do evento em JSON. */
function portal_flow_http(array $step, array $ctx, string $url): string
{
    global $config;
    if (!preg_match('#^https?://#i', $url)) throw new RuntimeException('endereço inválido');
    $host = (string)parse_url($url, PHP_URL_HOST);
    $allowed = (array)($config['fluxos']['enderecos_permitidos'] ?? []);
    if ($allowed) {
        $ok = false;
        foreach ($allowed as $a) {
            $a = strtolower(trim((string)$a));
            if ($a !== '' && (strtolower($host) === $a || str_ends_with(strtolower($host), '.' . $a))) $ok = true;
        }
        if (!$ok) throw new RuntimeException('endereço fora da lista permitida em config.php (fluxos.enderecos_permitidos)');
    } else {
        // Sem lista: bloqueia a rede interna do servidor
        $ips = @gethostbynamel($host) ?: [];
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new RuntimeException('endereço da rede interna bloqueado; libere em config.php (fluxos.enderecos_permitidos)');
            }
        }
    }
    $payload = $ctx;
    unset($payload['link_arquivo']);
    $body = json_encode(['evento' => $ctx['evento'] ?? '', 'dados' => $payload], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $headers = "Content-Type: application/json\r\nUser-Agent: SalaReuniao-Fluxos\r\n";
    if ((string)($step['chave'] ?? '') !== '') {
        $headers .= 'X-Assinatura: ' . hash_hmac('sha256', (string)$body, (string)$step['chave']) . "\r\n";
    }
    $ctxHttp = stream_context_create(['http' => ['method' => 'POST', 'header' => $headers, 'content' => $body, 'timeout' => 15, 'ignore_errors' => true, 'follow_location' => 0]]);
    $resp = @file_get_contents($url, false, $ctxHttp);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $code = (int)$m[1];
    }
    if ($resp === false || $code < 200 || $code >= 300) {
        throw new RuntimeException($code ? 'o sistema respondeu com o código ' . $code : 'o sistema não respondeu');
    }
    return 'Sistema chamado (resposta ' . $code . ')';
}

/* =====================================================================
 * Eventos (gatilhos)
 * ===================================================================== */

function portal_flow_config(array $wf): array
{
    $c = json_decode((string)($wf['trigger_config_json'] ?? ''), true);
    return is_array($c) ? $c : [];
}

/** O fluxo aceita este evento (filtros de lista, biblioteca, pasta, fluxo de origem)? */
function portal_flow_matches(PDO $pdo, array $wf, array $ctx): bool
{
    $cfg = portal_flow_config($wf);
    $listId = (int)($wf['trigger_list_id'] ?? 0) ?: (int)($cfg['lista'] ?? 0);
    if ($listId > 0 && isset($ctx['list_id']) && (int)$ctx['list_id'] !== $listId) {
        return false;
    }
    if ((int)($cfg['biblioteca'] ?? 0) > 0 && isset($ctx['library_id']) && (int)$ctx['library_id'] !== (int)$cfg['biblioteca']) {
        return false;
    }
    if ((int)($cfg['pasta'] ?? 0) > 0 && isset($ctx['document_id'])) {
        // Pasta escolhida ou qualquer subpasta dela
        $f = (int)($ctx['folder_id'] ?? 0);
        $found = false;
        $guard = 0;
        while ($f > 0 && $guard++ < 60) {
            if ($f === (int)$cfg['pasta']) { $found = true; break; }
            $st = $pdo->prepare('SELECT parent_id FROM portal_folders WHERE id = ?');
            $st->execute([$f]);
            $f = (int)$st->fetchColumn();
        }
        if (!$found) return false;
    }
    if ((int)($cfg['fluxo_origem'] ?? 0) > 0 && (int)($ctx['fluxo_origem_id'] ?? 0) !== (int)$cfg['fluxo_origem']) {
        return false;
    }
    if ((string)($cfg['resultado'] ?? '') !== '' && isset($ctx['resultado_chave']) && $ctx['resultado_chave'] !== $cfg['resultado']) {
        return false;
    }
    return true;
}

/**
 * Um evento aconteceu no site: põe na fila os fluxos ativos com este gatilho e, para
 * documentos e listas, o aviso a quem segue o item.
 */
function portal_flow_event(PDO $pdo, array $portal, ?array $user, string $trigger, array $ctx): int
{
    portal_flows_ensure_schema($pdo);
    $ctx = array_merge(portal_flow_base_context($portal, $user, $trigger), $ctx);
    $st = $pdo->prepare('SELECT * FROM portal_workflows WHERE portal_id = ? AND active = 1 AND trigger_type = ? ORDER BY id');
    $st->execute([(int)$portal['id'], $trigger]);
    $n = 0;
    foreach ($st->fetchAll() as $wf) {
        if (!portal_flow_matches($pdo, $wf, $ctx)) continue;
        portal_flow_enqueue($pdo, (int)$portal['id'], (int)$wf['id'], 'workflow', ['ctx' => $ctx], $user ? (int)$user['id'] : null);
        $n++;
    }
    if (preg_match('/^(document_(created|updated|moved|deleted)|list_item_(created|updated|deleted))$/', $trigger)) {
        portal_flow_enqueue($pdo, (int)$portal['id'], 0, 'subscribers', ['ctx' => $ctx], $user ? (int)$user['id'] : null);
    }
    return $n;
}

/** Evento de reunião: dispara nos sites ligados à sala. */
function portal_flow_room_event(PDO $pdo, int $roomId, string $trigger, array $extra = [], ?array $user = null): void
{
    try {
        $st = $pdo->prepare('SELECT p.* FROM portal_rooms pr JOIN portals p ON p.id = pr.portal_id
                             WHERE pr.room_id = ? AND p.active = 1
                               AND EXISTS (SELECT 1 FROM portal_workflows w WHERE w.portal_id = p.id AND w.active = 1 AND w.trigger_type = ?)');
        $st->execute([$roomId, $trigger]);
        $portals = $st->fetchAll();
        if (!$portals) return;
        $rs = $pdo->prepare('SELECT * FROM rooms WHERE id = ?');
        $rs->execute([$roomId]);
        $room = $rs->fetch();
        if (!$room) return;
        foreach ($portals as $p) {
            $ctx = portal_flow_room_context($pdo, $room) + $extra + ['link' => portal_flow_abs_url(portal_url_for($p, 'rooms'))];
            portal_flow_event($pdo, $p, $user, $trigger, $ctx);
        }
    } catch (Throwable $e) {
        error_log('portal_flow_room_event: ' . $e->getMessage());
    }
}

/** Execução manual (botão "Executar" ou ⚡ num documento/item): roda na hora. */
function portal_flow_run_now(PDO $pdo, array $portal, array $user, array $wf, array $ctx = []): array
{
    portal_flows_ensure_schema($pdo);
    $ctx = array_merge(portal_flow_base_context($portal, $user, (string)$wf['trigger_type']), $ctx);
    $res = portal_flow_run_steps($pdo, $portal, $wf, portal_flow_steps($wf), $ctx, (int)$user['id']);
    portal_flow_log($pdo, $wf, $res['status'], $res['log'], (int)$user['id'], (string)$wf['trigger_type']);
    $summary = implode(' · ', array_map(static fn($l) => $l['msg'], $res['log']));
    return ['status' => $res['status'] === 'error' ? 'error' : 'ok', 'summary' => $summary ?: 'Nenhum passo executado.'];
}

/* =====================================================================
 * Quem segue (me avise quando mudar)
 * ===================================================================== */

function portal_flow_is_following(PDO $pdo, int $userId, string $type, int $id): bool
{
    portal_flows_ensure_schema($pdo);
    $st = $pdo->prepare('SELECT 1 FROM portal_subscriptions WHERE user_id = ? AND object_type = ? AND object_id = ?');
    $st->execute([$userId, $type, $id]);
    return (bool)$st->fetchColumn();
}

function portal_flow_follow(PDO $pdo, int $portalId, int $userId, string $type, int $id, bool $on): void
{
    portal_flows_ensure_schema($pdo);
    $pdo->prepare('DELETE FROM portal_subscriptions WHERE user_id = ? AND object_type = ? AND object_id = ?')->execute([$userId, $type, $id]);
    if ($on) {
        $pdo->prepare('INSERT INTO portal_subscriptions (portal_id, user_id, object_type, object_id) VALUES (?, ?, ?, ?)')->execute([$portalId, $userId, $type, $id]);
    }
}

/** Avisa quem segue o documento (ou a pasta, as pastas acima, a biblioteca) ou a lista. */
function portal_flow_notify_subscribers(PDO $pdo, array $portal, array $ctx, int $actorId): void
{
    $targets = [];
    if (!empty($ctx['document_id'])) {
        $targets[] = ['document', (int)$ctx['document_id']];
        $f = (int)($ctx['folder_id'] ?? 0);
        $guard = 0;
        while ($f > 0 && $guard++ < 60) {
            $targets[] = ['folder', $f];
            $st = $pdo->prepare('SELECT parent_id FROM portal_folders WHERE id = ?');
            $st->execute([$f]);
            $f = (int)$st->fetchColumn();
        }
        $targets[] = ['library', (int)($ctx['library_id'] ?? 0)];
    } elseif (!empty($ctx['list_id'])) {
        $targets[] = ['list', (int)$ctx['list_id']];
    }
    if (!$targets) return;
    $users = [];
    foreach ($targets as [$t, $id]) {
        $st = $pdo->prepare('SELECT user_id FROM portal_subscriptions WHERE portal_id = ? AND object_type = ? AND object_id = ?');
        $st->execute([(int)$portal['id'], $t, $id]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) $users[(int)$u] = true;
    }
    unset($users[$actorId]);
    $what = [
        'document_created' => 'Novo documento', 'document_updated' => 'Nova versão', 'document_moved' => 'Documento movido',
        'document_deleted' => 'Documento excluído', 'list_item_created' => 'Novo item', 'list_item_updated' => 'Item alterado',
        'list_item_deleted' => 'Item excluído',
    ][(string)($ctx['evento'] ?? '')] ?? 'Mudança';
    $name = (string)($ctx['documento'] ?? '') !== '' ? (string)$ctx['documento'] : (string)($ctx['lista'] ?? '');
    $title = $what . ': ' . $name;
    $body = trim(($ctx['usuario'] ?? '') . ' · ' . ($ctx['data'] ?? '') . ' ' . ($ctx['hora'] ?? '') . (($ctx['item'] ?? '') !== '' ? "\n" . $ctx['item'] : ''));
    foreach (array_keys($users) as $uid) {
        if (!portal_flow_user_can_read($pdo, $portal, $uid, $ctx)) continue; // respeita a permissão por pasta
        portal_flow_notify($pdo, (int)$portal['id'], $uid, $title, $body, (string)($ctx['link'] ?? ''));
        $u = portal_flow_user($pdo, $uid);
        if ($u && trim((string)$u['email']) !== '') {
            portal_flow_mail((string)$u['email'], '[' . $portal['name'] . '] ' . $title, $body, $portal, (string)($ctx['link'] ?? ''));
        }
    }
}

/* =====================================================================
 * Aprovações
 * ===================================================================== */

function portal_approval_start(PDO $pdo, array $portal, ?array $wf, array $step, array $ctx, int $userId): string
{
    $approvers = portal_flow_people($pdo, $portal, $ctx, (string)($step['aprovadores'] ?? 'proprietarios'));
    if (!$approvers) throw new RuntimeException('nenhum aprovador encontrado entre os membros do site');
    $obj = $ctx['object'] ?? ['type' => '', 'id' => 0];
    $title = portal_flow_render((string)($step['titulo'] ?? ''), $ctx);
    if ($title === '') {
        $title = 'Aprovar: ' . (($ctx['documento'] ?? '') ?: (($ctx['tarefa'] ?? '') ?: (($ctx['item'] ?? '') ?: ($wf['name'] ?? 'pedido'))));
    }
    $days = (int)($step['prazo_dias'] ?? 0);
    $due = $days > 0 ? date('Y-m-d H:i:s', strtotime('+' . $days . ' days')) : null;
    $cfg = [
        'ctx' => $ctx,
        'aprovado' => is_array($step['aprovado'] ?? null) ? $step['aprovado'] : [],
        'recusado' => is_array($step['recusado'] ?? null) ? $step['recusado'] : [],
    ];
    $pdo->prepare('INSERT INTO portal_approvals (portal_id, workflow_id, object_type, object_id, title, message, mode, requested_by, due_at, reminder_days, on_expire, config_json)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([(int)$portal['id'], $wf ? (int)$wf['id'] : null, (string)$obj['type'], (int)$obj['id'], mb_substr($title, 0, 255),
                   portal_flow_render((string)($step['texto'] ?? ''), $ctx), ($step['modo'] ?? 'primeiro') === 'todos' ? 'todos' : 'primeiro',
                   $userId ?: null, $due, max(0, (int)($step['lembrete_dias'] ?? 0)), ($step['ao_vencer'] ?? 'recusar') === 'manter' ? 'manter' : 'recusar',
                   json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    $apId = portal_last_id($pdo, 'portal_approvals');
    $link = portal_flow_abs_url(portal_url_for($portal, 'aprovacoes', ['id' => $apId]));
    foreach ($approvers as $u) {
        $pdo->prepare('INSERT INTO portal_approval_responses (approval_id, user_id) VALUES (?, ?)')->execute([$apId, (int)$u['id']]);
        portal_flow_notify($pdo, (int)$portal['id'], (int)$u['id'], 'Aprovação pedida: ' . $title, (string)($ctx['usuario'] ?? ''), $link);
        if (trim((string)$u['email']) !== '') {
            portal_flow_mail((string)$u['email'], '[' . $portal['name'] . '] Aprovação pedida: ' . $title,
                portal_flow_render((string)($step['texto'] ?? ''), $ctx) . ($due ? "\n\nPrazo: " . date('d/m/Y H:i', strtotime($due)) : ''), $portal, $link);
        }
    }
    audit_log('portal.approval_request', 'portal', (int)$portal['id'], ['approval_id' => $apId, 'title' => $title, 'approvers' => array_column($approvers, 'id')]);
    return 'Aprovação pedida a ' . count($approvers) . ' pessoa(s): ' . $title;
}

/** Registra a resposta de um aprovador e encerra a aprovação quando der. */
function portal_approval_respond(PDO $pdo, array $portal, int $approvalId, int $userId, string $decision, string $comment): string
{
    portal_flows_ensure_schema($pdo);
    $ap = portal_approval_get($pdo, $approvalId);
    if (!$ap || (int)$ap['portal_id'] !== (int)$portal['id']) throw new RuntimeException('Aprovação não encontrada.');
    if ($ap['status'] !== 'pendente') throw new RuntimeException('Esta aprovação já terminou.');
    $decision = $decision === 'aprovado' ? 'aprovado' : 'recusado';
    $up = $pdo->prepare("UPDATE portal_approval_responses SET decision = ?, comment = ?, responded_at = ? WHERE approval_id = ? AND user_id = ? AND decision = 'pendente'");
    $up->execute([$decision, mb_substr($comment, 0, 2000), portal_flow_now(), $approvalId, $userId]);
    if ($up->rowCount() !== 1) throw new RuntimeException('Você não é aprovador deste pedido ou já respondeu.');
    audit_log('portal.approval_response', 'portal', (int)$portal['id'], ['approval_id' => $approvalId, 'decision' => $decision]);
    $resp = portal_approval_responses($pdo, $approvalId);
    $pending = count(array_filter($resp, static fn($r) => $r['decision'] === 'pendente'));
    $rejected = count(array_filter($resp, static fn($r) => $r['decision'] === 'recusado'));
    $final = null;
    if ($ap['mode'] === 'primeiro') {
        $final = $decision;
    } elseif ($rejected > 0) {
        $final = 'recusado';
    } elseif ($pending === 0) {
        $final = 'aprovado';
    }
    if ($final !== null) {
        portal_approval_complete($pdo, $portal, $ap, $final, $comment, $userId);
        return $final === 'aprovado' ? 'Aprovação concluída: aprovado.' : 'Aprovação concluída: recusado.';
    }
    return 'Resposta registrada. Faltam ' . $pending . ' aprovador(es).';
}

function portal_approval_get(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM portal_approvals WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function portal_approval_responses(PDO $pdo, int $approvalId): array
{
    $st = $pdo->prepare('SELECT r.*, u.name, u.email FROM portal_approval_responses r LEFT JOIN users u ON u.id = r.user_id WHERE r.approval_id = ? ORDER BY r.id');
    $st->execute([$approvalId]);
    return $st->fetchAll();
}

/** Encerra a aprovação, avisa quem pediu e põe na fila os passos de "aprovado"/"recusado". */
function portal_approval_complete(PDO $pdo, array $portal, array $ap, string $status, string $comment, int $byUserId): void
{
    $pdo->prepare("UPDATE portal_approvals SET status = ?, completed_at = ?, result_comment = ? WHERE id = ? AND status = 'pendente'")
        ->execute([$status, portal_flow_now(), $comment !== '' ? mb_substr($comment, 0, 2000) : null, (int)$ap['id']]);
    $cfg = json_decode((string)$ap['config_json'], true) ?: [];
    $ctx = $cfg['ctx'] ?? [];
    $label = ['aprovado' => 'Aprovado', 'recusado' => 'Recusado', 'vencido' => 'Prazo vencido', 'cancelado' => 'Cancelado'][$status] ?? $status;
    $ctx['aprovacao'] = (string)$ap['title'];
    $ctx['resultado'] = $label;
    $ctx['resultado_chave'] = $status;
    $ctx['comentario_aprovacao'] = $comment;
    $by = portal_flow_user($pdo, $byUserId);
    $ctx['aprovador'] = (string)($by['name'] ?? '');
    $ctx['fluxo_origem_id'] = (int)($ap['workflow_id'] ?? 0);
    $requester = (int)($ap['requested_by'] ?? 0);
    if ($requester > 0) {
        portal_flow_notify($pdo, (int)$portal['id'], $requester, $label . ': ' . $ap['title'], $comment, portal_flow_abs_url(portal_url_for($portal, 'aprovacoes', ['id' => (int)$ap['id']])));
    }
    $branch = $status === 'aprovado' ? ($cfg['aprovado'] ?? []) : (in_array($status, ['recusado', 'vencido'], true) ? ($cfg['recusado'] ?? []) : []);
    if ($branch) {
        portal_flow_enqueue($pdo, (int)$portal['id'], (int)($ap['workflow_id'] ?? 0), 'steps', ['steps' => $branch, 'ctx' => $ctx], $requester ?: null);
    }
    audit_log('portal.approval_complete', 'portal', (int)$portal['id'], ['approval_id' => (int)$ap['id'], 'status' => $status]);
    portal_flow_event($pdo, $portal, $by, 'approval_completed', $ctx);
}

/** Estado da última aprovação de vários objetos: [id => linha]. */
function portal_approval_status_map(PDO $pdo, int $portalId, string $type, array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return [];
    try {
        $in = implode(',', $ids);
        $st = $pdo->prepare("SELECT * FROM portal_approvals WHERE portal_id = ? AND object_type = ? AND object_id IN ($in) ORDER BY id");
        $st->execute([$portalId, $type]);
        $out = [];
        foreach ($st->fetchAll() as $r) $out[(int)$r['object_id']] = $r; // a última fica
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/* =====================================================================
 * Agendador: agenda, datas, prazos de tarefa e de aprovação
 * ===================================================================== */

/** Próxima execução de um fluxo agendado, a partir de agora. */
function portal_flow_next_run(array $cfg, ?int $from = null): string
{
    $from = $from ?? time();
    [$h, $m] = array_map('intval', explode(':', preg_match('/^\d{1,2}:\d{2}$/', (string)($cfg['hora'] ?? '')) ? (string)$cfg['hora'] : '08:00'));
    $freq = (string)($cfg['frequencia'] ?? 'diario');
    if ($freq === 'horas') {
        $every = max(1, (int)($cfg['a_cada_horas'] ?? 1));
        return date('Y-m-d H:i:00', $from + $every * 3600);
    }
    $t = mktime($h, $m, 0, (int)date('n', $from), (int)date('j', $from), (int)date('Y', $from));
    for ($i = 0; $i < 400; $i++) {
        $cand = strtotime('+' . $i . ' days', $t);
        if ($cand <= $from) continue;
        if ($freq === 'semanal' && (int)date('N', $cand) !== max(1, min(7, (int)($cfg['dia_semana'] ?? 1)))) continue;
        if ($freq === 'mensal' && (int)date('j', $cand) !== min((int)date('t', $cand), max(1, (int)($cfg['dia_mes'] ?? 1)))) continue;
        return date('Y-m-d H:i:s', $cand);
    }
    return date('Y-m-d H:i:s', $from + 86400);
}

/** Marca que um evento de data já disparou (para não repetir). */
function portal_flow_fire_once(PDO $pdo, int $wfId, string $key): bool
{
    try {
        $pdo->prepare('INSERT INTO portal_flow_fired (workflow_id, fire_key) VALUES (?, ?)')->execute([$wfId, mb_substr($key, 0, 120)]);
        return true;
    } catch (Throwable $e) {
        return false; // já tinha disparado
    }
}

/** Roda tudo que depende do relógio. Chamado pelo cron a cada minuto. */
function portal_flow_tick(PDO $pdo): array
{
    portal_flows_ensure_schema($pdo);
    $now = time();
    $today = date('Y-m-d', $now);
    $stats = ['agendados' => 0, 'datas' => 0, 'tarefas' => 0, 'lembretes' => 0, 'vencidas' => 0];
    $wfs = $pdo->query("SELECT w.* FROM portal_workflows w JOIN portals p ON p.id = w.portal_id
                        WHERE w.active = 1 AND p.active = 1 AND w.trigger_type IN ('schedule', 'date_column', 'task_due_soon', 'task_overdue')")->fetchAll();
    foreach ($wfs as $wf) {
        $portal = portal_flow_portal($pdo, (int)$wf['portal_id']);
        if (!$portal) continue;
        $cfg = portal_flow_config($wf);
        if ($wf['trigger_type'] === 'schedule') {
            if (empty($wf['next_run_at'])) {
                $pdo->prepare('UPDATE portal_workflows SET next_run_at = ? WHERE id = ?')->execute([portal_flow_next_run($cfg, $now), (int)$wf['id']]);
                continue;
            }
            if (strtotime((string)$wf['next_run_at']) <= $now) {
                $pdo->prepare('UPDATE portal_workflows SET next_run_at = ? WHERE id = ?')->execute([portal_flow_next_run($cfg, $now), (int)$wf['id']]);
                $ctx = array_merge(portal_flow_base_context($portal, null, 'schedule'), []);
                portal_flow_enqueue($pdo, (int)$portal['id'], (int)$wf['id'], 'workflow', ['ctx' => $ctx], null);
                $stats['agendados']++;
            }
            continue;
        }
        // Os de data rodam uma vez por dia, a partir da hora escolhida
        $hour = preg_match('/^\d{1,2}:\d{2}$/', (string)($cfg['hora'] ?? '')) ? (string)$cfg['hora'] : '08:00';
        if (date('H:i', $now) < str_pad($hour, 5, '0', STR_PAD_LEFT)) continue;
        $days = (int)($cfg['dias'] ?? 0);
        if ($wf['trigger_type'] === 'date_column') {
            $listId = (int)($cfg['lista'] ?? 0) ?: (int)($wf['trigger_list_id'] ?? 0);
            $col = (string)($cfg['coluna'] ?? '');
            $st = $pdo->prepare('SELECT * FROM portal_lists WHERE id = ? AND portal_id = ?');
            $st->execute([$listId, (int)$portal['id']]);
            $list = $st->fetch();
            if (!$list || $col === '') continue;
            $st = $pdo->prepare('SELECT * FROM portal_list_items WHERE list_id = ?');
            $st->execute([$listId]);
            foreach ($st->fetchAll() as $item) {
                $data = json_decode((string)$item['data_json'], true) ?: [];
                $d = portal_flow_parse_date((string)($data[$col] ?? ''));
                if (!$d) continue;
                $fireDay = date('Y-m-d', strtotime($d . ' -' . $days . ' days'));
                if ($fireDay !== $today) continue;
                if (!portal_flow_fire_once($pdo, (int)$wf['id'], 'item:' . $item['id'] . ':' . $d)) continue;
                $ctx = array_merge(portal_flow_base_context($portal, null, 'date_column'), portal_flow_item_context($pdo, $portal, $list, $item),
                                   ['data_coluna' => date('d/m/Y', strtotime($d)), 'dias' => (string)$days]);
                portal_flow_enqueue($pdo, (int)$portal['id'], (int)$wf['id'], 'workflow', ['ctx' => $ctx], null);
                $stats['datas']++;
            }
            continue;
        }
        // Tarefas perto do prazo ou atrasadas
        $st = $pdo->prepare("SELECT * FROM portal_tasks WHERE portal_id = ? AND status <> 'concluida' AND due_date IS NOT NULL AND due_date <> ''");
        $st->execute([(int)$portal['id']]);
        foreach ($st->fetchAll() as $task) {
            $d = portal_flow_parse_date((string)$task['due_date']);
            if (!$d) continue;
            if ($wf['trigger_type'] === 'task_due_soon') {
                if (date('Y-m-d', strtotime($d . ' -' . max(0, $days) . ' days')) !== $today) continue;
                $key = 'task:' . $task['id'] . ':' . $d;
            } else {
                if ($d >= $today) continue;
                $key = 'late:' . $task['id'] . ':' . $d; // uma vez por prazo vencido
            }
            if (!portal_flow_fire_once($pdo, (int)$wf['id'], $key)) continue;
            $ctx = array_merge(portal_flow_base_context($portal, null, (string)$wf['trigger_type']), portal_flow_task_context($pdo, $portal, $task));
            portal_flow_enqueue($pdo, (int)$portal['id'], (int)$wf['id'], 'workflow', ['ctx' => $ctx], null);
            $stats['tarefas']++;
        }
    }

    // Aprovações: lembretes e prazo vencido
    $aps = $pdo->query("SELECT * FROM portal_approvals WHERE status = 'pendente'")->fetchAll();
    foreach ($aps as $ap) {
        $portal = portal_flow_portal($pdo, (int)$ap['portal_id']);
        if (!$portal) continue;
        if (!empty($ap['due_at']) && strtotime((string)$ap['due_at']) <= $now) {
            if ($ap['on_expire'] === 'recusar') {
                portal_approval_complete($pdo, $portal, $ap, 'vencido', 'Prazo da aprovação vencido sem resposta.', 0);
                $stats['vencidas']++;
                continue;
            }
        }
        $every = (int)$ap['reminder_days'];
        $last = strtotime((string)($ap['last_reminder_at'] ?: $ap['created_at']));
        if ($every > 0 && $now - $last >= $every * 86400) {
            $pdo->prepare('UPDATE portal_approvals SET last_reminder_at = ? WHERE id = ?')->execute([portal_flow_now(), (int)$ap['id']]);
            $link = portal_flow_abs_url(portal_url_for($portal, 'aprovacoes', ['id' => (int)$ap['id']]));
            foreach (portal_approval_responses($pdo, (int)$ap['id']) as $r) {
                if ($r['decision'] !== 'pendente') continue;
                portal_flow_notify($pdo, (int)$portal['id'], (int)$r['user_id'], 'Lembrete de aprovação: ' . $ap['title'], '', $link);
                if (trim((string)$r['email']) !== '') {
                    portal_flow_mail((string)$r['email'], '[' . $portal['name'] . '] Lembrete de aprovação: ' . $ap['title'], 'Este pedido ainda aguarda sua resposta.', $portal, $link);
                }
            }
            $stats['lembretes']++;
        }
    }
    return $stats;
}

/* =====================================================================
 * Modelos prontos
 * ===================================================================== */

function portal_flow_templates(): array
{
    return [
        'aprovacao_documento' => [
            'nome' => 'Aprovação de documento enviado',
            'descricao' => 'Todo documento enviado vai para os proprietários aprovarem (5 dias, lembrete a cada 2). Quem enviou recebe o resultado.',
            'gatilho' => 'document_created', 'config' => [],
            'passos' => [[
                'action' => 'aprovacao', 'aprovadores' => 'proprietarios', 'modo' => 'primeiro', 'prazo_dias' => 5, 'lembrete_dias' => 2, 'ao_vencer' => 'recusar',
                'titulo' => 'Aprovar documento: {{documento}}', 'texto' => '{{usuario}} enviou "{{documento}}" em {{biblioteca}}. Abra e responda.',
                'aprovado' => [['action' => 'aviso', 'quem' => 'criado_por', 'titulo' => 'Documento aprovado: {{documento}}', 'texto' => 'Aprovado por {{aprovador}}. {{comentario_aprovacao}}']],
                'recusado' => [['action' => 'aviso', 'quem' => 'criado_por', 'titulo' => 'Documento recusado: {{documento}}', 'texto' => '{{resultado}}. {{comentario_aprovacao}}'],
                               ['action' => 'email_pessoa', 'quem' => 'criado_por', 'assunto' => 'Documento recusado: {{documento}}', 'texto' => '{{resultado}} por {{aprovador}}. Comentário: {{comentario_aprovacao}}']],
            ]],
        ],
        'enviar_para_aprovacao' => [
            'nome' => 'Enviar documento para aprovação (botão ⚡)',
            'descricao' => 'Botão ⚡ no documento: pede aprovação de todos os proprietários e, se aprovado, avisa o site.',
            'gatilho' => 'document_selected', 'config' => [],
            'passos' => [[
                'action' => 'aprovacao', 'aprovadores' => 'proprietarios', 'modo' => 'todos', 'prazo_dias' => 7, 'lembrete_dias' => 2, 'ao_vencer' => 'recusar',
                'titulo' => 'Aprovar: {{documento}}', 'texto' => '{{usuario}} pediu aprovação de "{{documento}}".',
                'aprovado' => [['action' => 'aviso', 'quem' => 'grupo', 'titulo' => 'Documento aprovado: {{documento}}', 'texto' => 'Versão {{versao}} aprovada.']],
                'recusado' => [['action' => 'aviso', 'quem' => 'usuario', 'titulo' => 'Documento recusado: {{documento}}', 'texto' => '{{comentario_aprovacao}}']],
            ]],
        ],
        'novo_arquivo' => [
            'nome' => 'Aviso de novo arquivo',
            'descricao' => 'Avisa no sistema e por e-mail quem tem acesso quando chega documento novo.',
            'gatilho' => 'document_created', 'config' => [],
            'passos' => [
                ['action' => 'aviso', 'quem' => 'grupo', 'titulo' => 'Novo documento: {{documento}}', 'texto' => '{{usuario}} enviou em {{biblioteca}} {{pasta}}'],
                ['action' => 'email_grupo', 'quem' => 'grupo', 'assunto' => '[{{portal}}] Novo documento: {{documento}}', 'texto' => '{{usuario}} enviou "{{documento}}" em {{biblioteca}} {{pasta}}.'],
            ],
        ],
        'lembrete_vencimento' => [
            'nome' => 'Lembrete de vencimento',
            'descricao' => 'Escolha a lista e a coluna de data (ex.: validade do alvará, calibração). Avisa 15 dias antes.',
            'gatilho' => 'date_column', 'config' => ['dias' => 15, 'hora' => '08:00'],
            'passos' => [
                ['action' => 'aviso', 'quem' => 'proprietarios', 'titulo' => 'Vence em {{dias}} dias: {{item}}', 'texto' => 'Data: {{data_coluna}} ({{lista}})'],
                ['action' => 'email_grupo', 'quem' => 'membros', 'assunto' => '[{{portal}}] Vencimento em {{data_coluna}}', 'texto' => '{{item}} vence em {{data_coluna}}.'],
            ],
        ],
        'tarefa_atrasada' => [
            'nome' => 'Tarefa atrasada',
            'descricao' => 'Todo dia às 08:00, avisa o responsável (e os proprietários, se for alta prioridade) das tarefas atrasadas.',
            'gatilho' => 'task_overdue', 'config' => ['hora' => '08:00'],
            'passos' => [
                ['action' => 'email_pessoa', 'quem' => 'responsavel', 'assunto' => 'Tarefa atrasada: {{tarefa}}', 'texto' => 'O prazo era {{prazo}}.'],
                ['action' => 'aviso', 'quem' => 'responsavel', 'titulo' => 'Tarefa atrasada: {{tarefa}}', 'texto' => 'Prazo: {{prazo}}'],
                ['action' => 'aviso', 'quem' => 'proprietarios', 'titulo' => 'Tarefa de alta prioridade atrasada: {{tarefa}}', 'texto' => 'Responsável: {{responsavel}}', 'se' => ['field' => 'prioridade', 'op' => 'igual', 'value' => 'Alta']],
            ],
        ],
        'gravacao_pronta' => [
            'nome' => 'Gravação de reunião pronta',
            'descricao' => 'Avisa os membros quando a gravação de uma reunião do site fica pronta.',
            'gatilho' => 'recording_ready', 'config' => [],
            'passos' => [['action' => 'aviso', 'quem' => 'membros', 'titulo' => 'Gravação pronta: {{sala}}', 'texto' => 'A gravação está no histórico da sala.']],
        ],
        'resumo_semanal' => [
            'nome' => 'Lembrete semanal',
            'descricao' => 'Toda segunda às 08:00, publica uma mensagem no canal geral.',
            'gatilho' => 'schedule', 'config' => ['frequencia' => 'semanal', 'dia_semana' => 1, 'hora' => '08:00'],
            'passos' => [['action' => 'mensagem_canal', 'canal' => 0, 'texto' => 'Bom dia! Confiram as tarefas da semana em {{link}}']],
        ],
    ];
}

/** Variáveis disponíveis por gatilho (para a tela de edição). */
function portal_flow_variables(string $trigger): array
{
    $base = ['portal', 'usuario', 'usuario_email', 'data', 'hora', 'link'];
    $doc = ['documento', 'biblioteca', 'pasta', 'versao', 'comentario', 'tamanho', 'criado_por', 'criado_por_email', 'link_arquivo'];
    $item = ['lista', 'item', 'criado_por', 'alterado_por', 'campo:NomeDaColuna'];
    $task = ['tarefa', 'descricao', 'responsavel', 'responsavel_email', 'prazo', 'prioridade', 'status', 'criado_por'];
    $room = ['sala', 'inicio'];
    $ap = ['aprovacao', 'resultado', 'aprovador', 'comentario_aprovacao'];
    return array_values(array_unique(array_merge($base, match (true) {
        str_starts_with($trigger, 'document_') => $doc,
        in_array($trigger, ['list_item_created', 'list_item_updated', 'list_item_deleted', 'item_selected'], true) => $item,
        $trigger === 'date_column' => array_merge($item, ['data_coluna', 'dias']),
        str_starts_with($trigger, 'task_') => $task,
        $trigger === 'approval_completed' => array_merge($ap, $doc, ['item', 'tarefa']),
        in_array($trigger, ['room_scheduled', 'room_closed', 'recording_ready', 'participant_joined'], true) => array_merge($room, ['participante']),
        $trigger === 'member_added' => ['membro', 'membro_email', 'papel'],
        $trigger === 'webhook' => ['dados:chave'],
        default => [],
    })));
}

/** Limpa os passos vindos da tela: só ações conhecidas, campos esperados, até 3 níveis. */
function portal_flow_sanitize_steps($steps, int $depth = 0): array
{
    if (!is_array($steps) || $depth > 2) return [];
    $keys = ['quem', 'assunto', 'texto', 'para', 'titulo', 'canal', 'responsavel', 'prazo_dias', 'prioridade', 'status', 'coluna', 'valor',
             'lista', 'valores', 'biblioteca', 'pasta', 'modo', 'acesso', 'copiar_membros', 'aprovadores', 'lembrete_dias', 'ao_vencer', 'url', 'chave'];
    $out = [];
    foreach (array_slice(array_values($steps), 0, 30) as $st) {
        if (!is_array($st) || !isset(PORTAL_FLOW_ACTIONS[(string)($st['action'] ?? '')])) continue;
        $clean = ['action' => (string)$st['action']];
        foreach ($keys as $k) {
            if (!array_key_exists($k, $st)) continue;
            if ($k === 'valores') {
                $clean[$k] = [];
                foreach ((array)$st[$k] as $ck => $cv) $clean[$k][mb_substr((string)$ck, 0, 80)] = mb_substr((string)$cv, 0, 2000);
            } elseif (is_scalar($st[$k])) {
                $clean[$k] = mb_substr((string)$st[$k], 0, 4000);
            }
        }
        if (!empty($st['se']['field'])) {
            $op = (string)($st['se']['op'] ?? 'igual');
            $clean['se'] = ['field' => mb_substr((string)$st['se']['field'], 0, 120), 'op' => isset(PORTAL_FLOW_OPS[$op]) ? $op : 'igual', 'value' => mb_substr((string)($st['se']['value'] ?? ''), 0, 500)];
        }
        if ($clean['action'] === 'aprovacao') {
            $clean['aprovado'] = portal_flow_sanitize_steps($st['aprovado'] ?? [], $depth + 1);
            $clean['recusado'] = portal_flow_sanitize_steps($st['recusado'] ?? [], $depth + 1);
        }
        $out[] = $clean;
    }
    return $out;
}

/** Grava um fluxo (novo ou existente). Devolve o id. */
function portal_flow_save(PDO $pdo, int $portalId, ?int $id, string $name, string $trigger, array $cfg, array $steps, int $userId): int
{
    portal_flows_ensure_schema($pdo);
    if ($trigger === 'webhook' && empty($cfg['chave'])) {
        $cfg['chave'] = bin2hex(random_bytes(20));
    }
    $listId = (int)($cfg['lista'] ?? 0) ?: null;
    $cfgJson = json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $stepsJson = json_encode($steps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($id) {
        $pdo->prepare("UPDATE portal_workflows SET name = ?, trigger_type = ?, trigger_list_id = ?, action_type = 'passos', action_config_json = '{}', steps_json = ?, trigger_config_json = ?, next_run_at = NULL, fail_count = 0 WHERE id = ? AND portal_id = ?")
            ->execute([$name, $trigger, $listId, $stepsJson, $cfgJson, $id, $portalId]);
        return $id;
    }
    $pdo->prepare("INSERT INTO portal_workflows (portal_id, name, trigger_type, trigger_list_id, action_type, action_config_json, steps_json, trigger_config_json, active, created_by) VALUES (?, ?, ?, ?, 'passos', '{}', ?, ?, 1, ?)")
        ->execute([$portalId, $name, $trigger, $listId, $stepsJson, $cfgJson, $userId]);
    return portal_last_id($pdo, 'portal_workflows');
}
