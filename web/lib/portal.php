<?php
declare(strict_types=1);

/*
 * Portal: sites de trabalho no estilo SharePoint.
 *
 * Cada site (portals) tem membros em três grupos (proprietário, membro, visitante),
 * bibliotecas de documentos com pastas, notícias, canais de conversa e conferências
 * (salas de reunião vinculadas). O esquema é criado automaticamente na primeira
 * visita (MySQL e PostgreSQL); os mesmos comandos estão em sql/015_portals*.sql.
 *
 * Requer lib/bootstrap.php já carregado.
 */

require_once __DIR__ . '/portal_acl.php';
require_once __DIR__ . '/portal_versions.php';

/* Compatibilidade com lib/db.php (db_is_pgsql) quando lib/db_compat.php não existe */
if (!function_exists('db_driver')) {
    function db_driver(PDO $pdo): string {
        return db_is_pgsql($pdo) ? 'pgsql' : 'mysql';
    }
}
if (!function_exists('sql_upsert')) {
    /** Cláusula de upsert: ON CONFLICT (PostgreSQL) ou ON DUPLICATE KEY (MySQL). {new.col} = valor enviado. */
    function sql_upsert(PDO $pdo, array $conflictKeys, array $set): string {
        $pg = db_is_pgsql($pdo);
        $parts = [];
        foreach ($set as $col => $expr) {
            if (is_int($col)) { $col = $expr; $expr = '{new.' . $col . '}'; }
            $expr = preg_replace_callback('/\{new\.([A-Za-z0-9_]+)\}/', static fn($m) => $pg ? 'EXCLUDED.' . $m[1] : 'VALUES(' . $m[1] . ')', (string)$expr);
            $parts[] = $col . ' = ' . $expr;
        }
        return $pg
            ? ' ON CONFLICT (' . implode(', ', $conflictKeys) . ') DO UPDATE SET ' . implode(', ', $parts)
            : ' ON DUPLICATE KEY UPDATE ' . implode(', ', $parts);
    }
}

const PORTAL_ROLES = [
    'owner'   => 'Proprietário',
    'member'  => 'Membro',
    'visitor' => 'Visitante',
];

const PORTAL_HOME_BLOCKS = [
    'news'  => 'Notícias',
    'docs'  => 'Documentos recentes',
    'rooms' => 'Conferências',
    'chat'  => 'Conversa recente',
    'links' => 'Links rápidos',
];

/* ------------------------------------------------------------------ */
/* Esquema                                                             */
/* ------------------------------------------------------------------ */

/** Comandos DDL do portal para o driver informado ('mysql' ou 'pgsql'). */
function portal_schema_sql(string $driver): array {
    $pg = $driver === 'pgsql';
    $id  = $pg ? 'BIGSERIAL PRIMARY KEY' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
    $ref = $pg ? 'BIGINT' : 'BIGINT UNSIGNED';
    $end = $pg ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $ts  = 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP';
    $tsn = 'TIMESTAMP NULL';

    $tables = [
        "CREATE TABLE IF NOT EXISTS portals (
            id {$id},
            slug VARCHAR(80) NOT NULL UNIQUE,
            name VARCHAR(160) NOT NULL,
            description TEXT NULL,
            owner_user_id {$ref} NOT NULL,
            visibility VARCHAR(20) NOT NULL DEFAULT 'private',
            color VARCHAR(20) NOT NULL DEFAULT '#00d2ff',
            home_blocks VARCHAR(255) NOT NULL DEFAULT 'news,docs,rooms,chat,links',
            quick_links TEXT NULL,
            active SMALLINT NOT NULL DEFAULT 1,
            created_at {$ts},
            updated_at {$tsn}
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_members (
            id {$id},
            portal_id {$ref} NOT NULL,
            user_id {$ref} NOT NULL,
            role VARCHAR(20) NOT NULL DEFAULT 'member',
            created_at {$ts},
            UNIQUE (portal_id, user_id),
            FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_libraries (
            id {$id},
            portal_id {$ref} NOT NULL,
            name VARCHAR(160) NOT NULL,
            description VARCHAR(255) NULL,
            created_at {$ts},
            FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_folders (
            id {$id},
            library_id {$ref} NOT NULL,
            parent_id {$ref} NULL,
            name VARCHAR(160) NOT NULL,
            created_by {$ref} NULL,
            created_at {$ts},
            FOREIGN KEY (library_id) REFERENCES portal_libraries(id) ON DELETE CASCADE
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_documents (
            id {$id},
            library_id {$ref} NOT NULL,
            folder_id {$ref} NULL,
            original_name VARCHAR(255) NOT NULL,
            stored_name VARCHAR(255) NOT NULL,
            file_size {$ref} NOT NULL DEFAULT 0,
            mime_type VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
            uploaded_by {$ref} NULL,
            created_at {$ts},
            updated_at {$tsn},
            FOREIGN KEY (library_id) REFERENCES portal_libraries(id) ON DELETE CASCADE
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_news (
            id {$id},
            portal_id {$ref} NOT NULL,
            title VARCHAR(200) NOT NULL,
            body TEXT NOT NULL,
            cover_stored_name VARCHAR(255) NULL,
            cover_mime VARCHAR(120) NULL,
            author_id {$ref} NULL,
            created_at {$ts},
            updated_at {$tsn},
            FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_channels (
            id {$id},
            portal_id {$ref} NOT NULL,
            name VARCHAR(80) NOT NULL,
            description VARCHAR(255) NULL,
            is_general SMALLINT NOT NULL DEFAULT 1,
            created_by {$ref} NULL,
            created_at {$ts},
            FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_channel_members (
            channel_id {$ref} NOT NULL,
            user_id {$ref} NOT NULL,
            PRIMARY KEY (channel_id, user_id),
            FOREIGN KEY (channel_id) REFERENCES portal_channels(id) ON DELETE CASCADE
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_messages (
            id {$id},
            channel_id {$ref} NOT NULL,
            user_id {$ref} NULL,
            display_name VARCHAR(120) NOT NULL,
            message TEXT NOT NULL,
            created_at {$ts},
            FOREIGN KEY (channel_id) REFERENCES portal_channels(id) ON DELETE CASCADE
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_rooms (
            portal_id {$ref} NOT NULL,
            room_id {$ref} NOT NULL,
            linked_by {$ref} NULL,
            created_at {$ts},
            PRIMARY KEY (portal_id, room_id),
            FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_lists (
            id {$id},
            portal_id {$ref} NOT NULL,
            name VARCHAR(160) NOT NULL,
            description VARCHAR(255) NULL,
            columns_json TEXT NOT NULL,
            created_by {$ref} NULL,
            created_at {$ts},
            updated_at {$tsn},
            FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_list_items (
            id {$id},
            list_id {$ref} NOT NULL,
            data_json " . ($pg ? 'TEXT' : 'LONGTEXT') . " NOT NULL,
            created_by {$ref} NULL,
            updated_by {$ref} NULL,
            created_at {$ts},
            updated_at {$tsn},
            FOREIGN KEY (list_id) REFERENCES portal_lists(id) ON DELETE CASCADE
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_workflows (
            id {$id},
            portal_id {$ref} NOT NULL,
            name VARCHAR(160) NOT NULL,
            trigger_type VARCHAR(40) NOT NULL DEFAULT 'manual',
            trigger_list_id {$ref} NULL,
            action_type VARCHAR(40) NOT NULL DEFAULT 'send_email_group',
            action_config_json TEXT NOT NULL,
            active SMALLINT NOT NULL DEFAULT 1,
            last_run_at {$tsn},
            created_by {$ref} NULL,
            created_at {$ts},
            FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_workflow_logs (
            id {$id},
            workflow_id {$ref} NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'ok',
            summary VARCHAR(500) NULL,
            executed_by {$ref} NULL,
            created_at {$ts},
            FOREIGN KEY (workflow_id) REFERENCES portal_workflows(id) ON DELETE CASCADE
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_tasks (
            id {$id},
            portal_id {$ref} NOT NULL,
            title VARCHAR(200) NOT NULL,
            description TEXT NULL,
            assigned_to {$ref} NULL,
            workflow_id {$ref} NULL,
            depends_on_task_id {$ref} NULL,
            is_planned SMALLINT NOT NULL DEFAULT 1,
            priority VARCHAR(20) NOT NULL DEFAULT 'media',
            status VARCHAR(20) NOT NULL DEFAULT 'pendente',
            progress SMALLINT NOT NULL DEFAULT 0,
            start_date VARCHAR(20) NULL,
            due_date VARCHAR(20) NULL,
            estimated_hours DECIMAL(8,2) NOT NULL DEFAULT 0,
            estimated_cost DECIMAL(10,2) NOT NULL DEFAULT 0,
            created_by {$ref} NULL,
            created_at {$ts},
            updated_at {$tsn},
            FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
        ){$end}",
        "CREATE TABLE IF NOT EXISTS portal_task_documents (
            task_id {$ref} NOT NULL,
            document_id {$ref} NOT NULL,
            created_at {$ts},
            PRIMARY KEY (task_id, document_id),
            FOREIGN KEY (task_id) REFERENCES portal_tasks(id) ON DELETE CASCADE
        ){$end}",
    ];
    $indexes = [
        'CREATE INDEX idx_portal_members_user ON portal_members (user_id)',
        'CREATE INDEX idx_portal_libraries_portal ON portal_libraries (portal_id)',
        'CREATE INDEX idx_portal_folders_lib ON portal_folders (library_id, parent_id)',
        'CREATE INDEX idx_portal_docs_folder ON portal_documents (library_id, folder_id)',
        'CREATE INDEX idx_portal_news_portal ON portal_news (portal_id, created_at)',
        'CREATE INDEX idx_portal_channels_portal ON portal_channels (portal_id)',
        'CREATE INDEX idx_portal_messages_channel ON portal_messages (channel_id, id)',
        'CREATE INDEX idx_portal_rooms_room ON portal_rooms (room_id)',
        'CREATE INDEX idx_portal_lists_portal ON portal_lists (portal_id)',
        'CREATE INDEX idx_portal_list_items_list ON portal_list_items (list_id)',
        'CREATE INDEX idx_portal_workflows_portal ON portal_workflows (portal_id, active)',
        'CREATE INDEX idx_portal_workflow_logs_wf ON portal_workflow_logs (workflow_id, id)',
        'CREATE INDEX idx_portal_tasks_portal ON portal_tasks (portal_id, status)',
    ];
    return [$tables, $indexes];
}

/** Cria as tabelas do portal se ainda não existirem. */
function portal_ensure_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->query('SELECT 1 FROM portal_channel_members WHERE 1 = 0');
        return; // já existe
    } catch (Throwable $e) {}
    [$tables, $indexes] = portal_schema_sql(db_driver($pdo));
    foreach ($tables as $sql) {
        $pdo->exec($sql);
    }
    foreach ($indexes as $sql) {
        try { $pdo->exec($sql); } catch (Throwable $e) {}
    }
    try {
        $pdo->query('SELECT is_general FROM portal_channels WHERE 1 = 0');
    } catch (Throwable $e) {
        $refType = db_driver($pdo) === 'pgsql' ? 'BIGINT NULL' : 'BIGINT UNSIGNED NULL';
        try { $pdo->exec("ALTER TABLE portal_channels ADD COLUMN is_general SMALLINT NOT NULL DEFAULT 1"); } catch (Throwable $e2) {}
        try { $pdo->exec("ALTER TABLE portal_channels ADD COLUMN created_by {$refType}"); } catch (Throwable $e2) {}
    }
    try {
        $pdo->query('SELECT workflow_id FROM portal_tasks WHERE 1 = 0');
    } catch (Throwable $e) {
        $colType = db_driver($pdo) === 'pgsql' ? 'BIGINT NULL' : 'BIGINT UNSIGNED NULL';
        try { $pdo->exec("ALTER TABLE portal_tasks ADD COLUMN workflow_id {$colType}"); } catch (Throwable $e2) {}
    }
    try {
        $pdo->query('SELECT is_planned FROM portal_tasks WHERE 1 = 0');
    } catch (Throwable $e) {
        try { $pdo->exec("ALTER TABLE portal_tasks ADD COLUMN is_planned SMALLINT NOT NULL DEFAULT 1"); } catch (Throwable $e2) {}
    }
    $extraCols = [
        'depends_on_task_id' => (db_driver($pdo) === 'pgsql' ? 'BIGINT NULL' : 'BIGINT UNSIGNED NULL'),
        'progress'           => 'SMALLINT NOT NULL DEFAULT 0',
        'start_date'         => 'VARCHAR(20) NULL',
        'estimated_hours'    => 'DECIMAL(8,2) NOT NULL DEFAULT 0',
        'estimated_cost'     => 'DECIMAL(10,2) NOT NULL DEFAULT 0',
    ];
    foreach ($extraCols as $col => $def) {
        try {
            $pdo->query("SELECT {$col} FROM portal_tasks WHERE 1 = 0");
        } catch (Throwable $e) {
            try { $pdo->exec("ALTER TABLE portal_tasks ADD COLUMN {$col} {$def}"); } catch (Throwable $e2) {}
        }
    }
}

/* ------------------------------------------------------------------ */
/* Sites e permissões                                                  */
/* ------------------------------------------------------------------ */

function portal_slugify(string $text): string {
    $t = function_exists('iconv') ? (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) : $text;
    $t = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $t) ?? '');
    $t = trim($t, '-');
    return substr($t !== '' ? $t : 'site', 0, 60);
}

function portal_unique_slug(PDO $pdo, string $name): string {
    $base = portal_slugify($name);
    $slug = $base;
    $st = $pdo->prepare('SELECT 1 FROM portals WHERE slug = ?');
    for ($i = 2; $i < 1000; $i++) {
        $st->execute([$slug]);
        if (!$st->fetchColumn()) return $slug;
        $slug = $base . '-' . $i;
    }
    return $base . '-' . bin2hex(random_bytes(3));
}

/** Cria um site com biblioteca "Documentos", canal "Geral" e o criador como proprietário. */
function portal_create_site(PDO $pdo, array $user, string $name, string $description, string $visibility): array {
    $slug = portal_unique_slug($pdo, $name);
    $visibility = in_array($visibility, ['private', 'internal'], true) ? $visibility : 'private';
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO portals (slug, name, description, owner_user_id, visibility, updated_at) VALUES (?, ?, ?, ?, ?, NOW())')
            ->execute([$slug, $name, $description, (int)$user['id'], $visibility]);
        $portalId = portal_last_id($pdo, 'portals');
        $pdo->prepare("INSERT INTO portal_members (portal_id, user_id, role) VALUES (?, ?, 'owner')")
            ->execute([$portalId, (int)$user['id']]);
        $pdo->prepare("INSERT INTO portal_libraries (portal_id, name, description) VALUES (?, 'Documentos', 'Biblioteca padrão do site')")
            ->execute([$portalId]);
        $pdo->prepare("INSERT INTO portal_channels (portal_id, name, description) VALUES (?, 'Geral', 'Conversa geral do site')")
            ->execute([$portalId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    audit_log('portal.create', 'portal', $portalId, ['name' => $name, 'slug' => $slug]);
    return ['id' => $portalId, 'slug' => $slug];
}

/** lastInsertId portável (PostgreSQL usa a sequência <tabela>_id_seq). */
function portal_last_id(PDO $pdo, string $table): int {
    return (int)(db_is_pgsql($pdo) ? $pdo->lastInsertId($table . '_id_seq') : $pdo->lastInsertId());
}

function portal_find(PDO $pdo, string $slug): ?array {
    $st = $pdo->prepare('SELECT * FROM portals WHERE slug = ? AND active = 1');
    $st->execute([$slug]);
    $p = $st->fetch();
    return $p ?: null;
}

function portal_is_sysadmin(?array $user): bool {
    return $user && ($user['role'] ?? '') === 'admin';
}

/**
 * Papel efetivo do usuário no site: 'owner', 'member', 'visitor' ou null (sem acesso).
 * Admin do sistema é tratado como proprietário. Em sites "internos" qualquer
 * usuário logado entra como visitante.
 */
function portal_role(PDO $pdo, ?array $user, array $portal): ?string {
    if (!$user) return null;
    if (portal_is_sysadmin($user)) return 'owner';
    $st = $pdo->prepare('SELECT role FROM portal_members WHERE portal_id = ? AND user_id = ?');
    $st->execute([(int)$portal['id'], (int)$user['id']]);
    $role = $st->fetchColumn();
    if ($role && isset(PORTAL_ROLES[$role])) return (string)$role;
    if (($portal['visibility'] ?? '') === 'internal') return 'visitor';
    return null;
}

/** Proprietários e membros editam conteúdo. */
function portal_can_edit(?string $role): bool {
    return $role === 'owner' || $role === 'member';
}

function portal_can_manage(?string $role): bool {
    return $role === 'owner';
}

function portal_user_can_access_channel(PDO $pdo, array $channel, int $userId): bool {
    if (!isset($channel['is_general']) || (int)$channel['is_general'] === 1) {
        return true;
    }
    if ((int)($channel['created_by'] ?? 0) === $userId) {
        return true;
    }
    $st = $pdo->prepare('SELECT 1 FROM portal_channel_members WHERE channel_id = ? AND user_id = ?');
    $st->execute([(int)$channel['id'], $userId]);
    return (bool)$st->fetchColumn();
}

/** Sites que o usuário pode ver (admin vê todos). */
function portal_list_for_user(PDO $pdo, array $user): array {
    if (portal_is_sysadmin($user)) {
        $st = $pdo->prepare("SELECT p.*, COALESCE(m.role, 'owner') AS my_role,
                (SELECT COUNT(*) FROM portal_members x WHERE x.portal_id = p.id) AS member_count
            FROM portals p LEFT JOIN portal_members m ON m.portal_id = p.id AND m.user_id = ?
            WHERE p.active = 1 ORDER BY p.name");
        $st->execute([(int)$user['id']]);
        return $st->fetchAll();
    }
    $st = $pdo->prepare("SELECT p.*, COALESCE(m.role, 'visitor') AS my_role,
            (SELECT COUNT(*) FROM portal_members x WHERE x.portal_id = p.id) AS member_count
        FROM portals p LEFT JOIN portal_members m ON m.portal_id = p.id AND m.user_id = ?
        WHERE p.active = 1 AND (m.user_id IS NOT NULL OR p.visibility = 'internal')
        ORDER BY p.name");
    $st->execute([(int)$user['id']]);
    return $st->fetchAll();
}

/* ------------------------------------------------------------------ */
/* Arquivos                                                            */
/* ------------------------------------------------------------------ */

/** Pasta de arquivos do site (bloqueada para acesso direto via .htaccess). */
function portal_storage_dir(int $portalId): string {
    $root = dirname(__DIR__) . '/storage/portal';
    if (!is_dir($root)) @mkdir($root, 0775, true);
    if (!is_file($root . '/.htaccess')) {
        @file_put_contents($root . '/.htaccess', "Require all denied\nDeny from all\n");
    }
    if (!is_file($root . '/index.html')) @file_put_contents($root . '/index.html', '');
    $dir = $root . '/' . $portalId;
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir;
}

function portal_max_upload_bytes(): int {
    $mb = (int)get_system_parameter('portal.max_upload_mb', 50);
    return max(1, $mb) * 1024 * 1024;
}

/**
 * Normaliza $_FILES[campo] (simples ou múltiplo) numa lista de arquivos.
 * @return array<int, array{name:string,tmp_name:string,size:int,error:int,type:string}>
 */
function portal_uploaded_files(string $field): array {
    $f = $_FILES[$field] ?? null;
    if (!$f) return [];
    if (!is_array($f['name'])) return [$f];
    $out = [];
    foreach ($f['name'] as $i => $n) {
        $out[] = ['name' => $n, 'tmp_name' => $f['tmp_name'][$i], 'size' => (int)$f['size'][$i], 'error' => (int)$f['error'][$i], 'type' => (string)$f['type'][$i]];
    }
    return $out;
}

/** Salva um upload na pasta do site. Retorna [stored_name, mime, size] ou lança exceção com mensagem amigável. */
function portal_store_upload(int $portalId, array $file): array {
    if ((int)$file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Falha no envio de "' . $file['name'] . '" (código ' . (int)$file['error'] . ').');
    }
    if ((int)$file['size'] > portal_max_upload_bytes()) {
        throw new RuntimeException('"' . $file['name'] . '" excede o tamanho máximo permitido.');
    }
    $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    $ext = preg_match('/^[a-z0-9]{1,10}$/', $ext) ? '.' . $ext : '';
    $stored = bin2hex(random_bytes(16)) . $ext . '.bin';
    $dest = portal_storage_dir($portalId) . '/' . $stored;
    if (!move_uploaded_file((string)$file['tmp_name'], $dest)) {
        throw new RuntimeException('Não foi possível gravar "' . $file['name'] . '" no servidor.');
    }
    $mime = 'application/octet-stream';
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        $det = $fi ? finfo_file($fi, $dest) : false;
        if ($det) $mime = (string)$det;
    }
    return [$stored, substr($mime, 0, 120), (int)filesize($dest)];
}

/**
 * Grava um documento da biblioteca no padrão do componente TAI_DOCFILESMANAGER
 * (storage/docs/<grupo do site>/<subgrupo da biblioteca>/<nome real>).
 * Retorna [stored_name, mime, size]; stored_name é o nome real no subgrupo.
 */
function portal_store_document(PDO $pdo, int $libraryId, array $file): array {
    require_once __DIR__ . '/docstore.php';
    if ((int)$file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Falha no envio de "' . $file['name'] . '" (código ' . (int)$file['error'] . ').');
    }
    if ((int)$file['size'] > portal_max_upload_bytes()) {
        throw new RuntimeException('"' . $file['name'] . '" excede o tamanho máximo permitido.');
    }
    $loc = docstore_library_location($pdo, $libraryId);
    $stored = docstore_put($loc, (string)$file['tmp_name'], (string)$file['name'], true);
    $dest = docstore_path($loc, $stored);
    $mime = 'application/octet-stream';
    if ($dest !== '' && function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        $det = $fi ? finfo_file($fi, $dest) : false;
        if ($det) $mime = (string)$det;
    }
    return [$stored, substr($mime, 0, 120), $dest !== '' ? (int)filesize($dest) : 0];
}

/** Caminho do documento da biblioteca (padrão novo ou formato antigo); '' se não existir. */
function portal_document_path(PDO $pdo, int $libraryId, int $portalId, string $stored): string {
    require_once __DIR__ . '/docstore.php';
    try {
        return docstore_library_file_path($pdo, $libraryId, $portalId, $stored);
    } catch (Throwable $e) {
        return '';
    }
}

/** Apaga o documento da biblioteca do disco (padrão novo e formato antigo). */
function portal_delete_document(PDO $pdo, int $libraryId, int $portalId, string $stored): void {
    require_once __DIR__ . '/docstore.php';
    try { docstore_delete(docstore_library_location($pdo, $libraryId), $stored); } catch (Throwable $e) {}
    portal_delete_stored($portalId, $stored);
}

function portal_delete_stored(int $portalId, ?string $stored): void {
    if (!$stored || !preg_match('/^[a-f0-9]{32}(\.[a-z0-9]{1,10})?\.bin$/', $stored)) return;
    @unlink(portal_storage_dir($portalId) . '/' . $stored);
}

/** Nome de arquivo/pasta limpo (sem barras nem caracteres de controle). */
function portal_clean_name(string $name, int $max = 160): string {
    $name = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', $name) ?? '');
    return mb_substr($name, 0, $max);
}

function portal_human_size(int $bytes): string {
    if ($bytes < 1024) return $bytes . ' B';
    if ($bytes < 1048576) return number_format($bytes / 1024, 1, ',', '.') . ' KB';
    if ($bytes < 1073741824) return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    return number_format($bytes / 1073741824, 2, ',', '.') . ' GB';
}

function portal_file_icon(string $name): string {
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return match (true) {
        in_array($ext, ['pdf'], true) => '📕',
        in_array($ext, ['doc', 'docx', 'odt', 'rtf', 'txt', 'md'], true) => '📝',
        in_array($ext, ['xls', 'xlsx', 'ods', 'csv'], true) => '📊',
        in_array($ext, ['ppt', 'pptx', 'odp'], true) => '📽️',
        in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'bmp'], true) => '🖼️',
        in_array($ext, ['zip', 'rar', '7z', 'gz', 'tar'], true) => '🗜️',
        in_array($ext, ['mp4', 'webm', 'mov', 'avi', 'mkv', 'mp3', 'wav', 'ogg'], true) => '🎞️',
        default => '📄',
    };
}

/** Apaga uma pasta, subpastas e arquivos (registros e arquivos em disco). */
function portal_delete_folder_tree(PDO $pdo, int $portalId, int $folderId): void {
    $st = $pdo->prepare('SELECT id FROM portal_folders WHERE parent_id = ?');
    $st->execute([$folderId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $child) {
        portal_delete_folder_tree($pdo, $portalId, (int)$child);
    }
    $st = $pdo->prepare('SELECT id, library_id, stored_name FROM portal_documents WHERE folder_id = ?');
    $st->execute([$folderId]);
    $docIds = [];
    foreach ($st->fetchAll() as $d) {
        portal_delete_document($pdo, (int)$d['library_id'], $portalId, (string)$d['stored_name']);
        $docIds[] = (int)$d['id'];
    }
    $pdo->prepare('DELETE FROM portal_documents WHERE folder_id = ?')->execute([$folderId]);
    $pdo->prepare('DELETE FROM portal_folders WHERE id = ?')->execute([$folderId]);
    portal_acl_forget($pdo, 'document', $docIds);
    portal_acl_forget($pdo, 'folder', [$folderId]);
    portal_versions_forget($pdo, $portalId, $docIds);
}

/* ------------------------------------------------------------------ */
/* Conferências                                                        */
/* ------------------------------------------------------------------ */

/**
 * Convite aprovado do usuário na sala (cria se não existir) para entrar direto,
 * já que ser membro do site autoriza a entrada nas conferências do site.
 */
function portal_room_token_for_user(PDO $pdo, array $user, int $roomId): string {
    $st = $pdo->prepare("SELECT token, status FROM room_invites WHERE room_id = ? AND LOWER(email) = ? ORDER BY CASE WHEN status = 'approved' THEN 0 ELSE 1 END, id LIMIT 1");
    $st->execute([$roomId, strtolower((string)$user['email'])]);
    $row = $st->fetch();
    if ($row && $row['status'] === 'approved') return (string)$row['token'];
    if ($row && $row['status'] === 'rejected') return '';
    $token = bin2hex(random_bytes(32));
    $key = bin2hex(random_bytes(32));
    if ($row) {
        $pdo->prepare("UPDATE room_invites SET status = 'approved', display_name = COALESCE(display_name, ?), participant_key = COALESCE(participant_key, ?), approved_at = NOW() WHERE token = ?")
            ->execute([$user['name'], $key, $row['token']]);
        return (string)$row['token'];
    }
    $pdo->prepare("INSERT INTO room_invites (room_id, email, token, status, display_name, participant_key, requested_at, approved_at) VALUES (?, ?, ?, 'approved', ?, ?, NOW(), NOW())")
        ->execute([$roomId, strtolower((string)$user['email']), $token, $user['name'], $key]);
    return $token;
}

/* ------------------------------------------------------------------ */
/* Layout                                                              */
/* ------------------------------------------------------------------ */

function portal_nav_items(): array {
    return [
        'home'      => ['🏠', 'Início'],
        'busca'     => ['🔎', 'Buscar'],
        'docs'      => ['📁', 'Documentos'],
        'lists'     => ['📊', 'Listas'],
        'tasks'     => ['✅', 'Tarefas'],
        'workflows' => ['⚡', 'Fluxos'],
        'aprovacoes' => ['🗳️', 'Aprovações'],
        'avisos'    => ['🔔', 'Avisos'],
        'news'      => ['📰', 'Notícias'],
        'chat'      => ['💬', 'Conversas'],
        'rooms'     => ['🎥', 'Conferências'],
        'members'   => ['👥', 'Membros'],
        'settings'  => ['⚙️', 'Configurações'],
    ];
}

function portal_url_for(array $portal, string $page = 'home', array $params = []): string {
    $q = ['site' => $portal['slug']];
    if ($page !== 'home') $q['p'] = $page;
    return 'portal_view.php?' . http_build_query($q + $params);
}

function portal_layout_start(string $title, array $user, ?array $portal = null, string $page = '', ?string $role = null): void {
    $isAdmin = portal_is_sysadmin($user);
    $color = $portal && preg_match('/^#[0-9a-fA-F]{6}$/', (string)$portal['color']) ? $portal['color'] : '#00d2ff';
    ?>
<!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($title) ?> - Portal | <?= e(site_name()) ?></title>
  <link rel="stylesheet" href="assets/css/salareuniao.css">
  <link rel="stylesheet" href="assets/css/portal.css">
  <style>:root { --site-color: <?= e($color) ?>; }</style>
<?= site_head_tags() ?></head>
<body class="sr-body pt-body">
  <header class="sr-topbar">
    <div class="sr-topbar-inner">
      <div class="sr-brand">
        <?= site_logo_html() ?>
        <div class="sr-brand-title"><?= e(site_brand()) ?> <span style="font-weight: 400; color: var(--primary);">Portal</span></div>
      </div>
      <?php render_unified_nav($user, 'portal.php'); ?>
    </div>
  </header>
<?php if ($portal): ?>
  <div class="pt-site-header">
    <div class="sr-container pt-site-header-inner">
      <div class="pt-site-logo"><?= e(mb_strtoupper(mb_substr((string)$portal['name'], 0, 1))) ?></div>
      <div style="min-width: 0;">
        <div class="pt-site-name"><?= e($portal['name']) ?></div>
        <div class="pt-site-meta">
          <?= $portal['visibility'] === 'internal' ? '🌐 Site interno (todos os usuários)' : '🔒 Site privado' ?>
          · Você: <?= e(PORTAL_ROLES[$role] ?? '') ?>
        </div>
      </div>
    </div>
  </div>
  <div class="sr-container pt-layout">
    <nav class="pt-sidenav" aria-label="Navegação do site">
      <form method="get" action="portal_view.php" role="search" style="margin-bottom:10px">
        <input type="hidden" name="site" value="<?= e((string)$portal['slug']) ?>"><input type="hidden" name="p" value="busca">
        <input class="sr-input" type="search" name="q" placeholder="🔎 Buscar no site" value="<?= e($page === 'busca' ? (string)($_GET['q'] ?? '') : '') ?>" aria-label="Buscar no site">
      </form>
      <?php
        // Contadores: avisos não lidos e aprovações esperando a pessoa
        $navCount = ['avisos' => 0, 'aprovacoes' => 0];
        if (function_exists('portal_flow_unread_count')) {
            $navPdo = get_pdo();
            $navCount['avisos'] = portal_flow_unread_count($navPdo, (int)$portal['id'], (int)$user['id']);
            try {
                $stNav = $navPdo->prepare("SELECT COUNT(*) FROM portal_approval_responses r JOIN portal_approvals a ON a.id = r.approval_id WHERE a.portal_id = ? AND a.status = 'pendente' AND r.user_id = ? AND r.decision = 'pendente'");
                $stNav->execute([(int)$portal['id'], (int)$user['id']]);
                $navCount['aprovacoes'] = (int)$stNav->fetchColumn();
            } catch (Throwable $e) {}
        }
        foreach (portal_nav_items() as $key => [$icon, $label]):
          if ($key === 'settings' && !portal_can_manage($role)) continue; ?>
        <a href="<?= e(portal_url_for($portal, $key)) ?>" class="pt-sidenav-link<?= $key === $page ? ' on' : '' ?>"><span><?= $icon ?></span> <?= e($label) ?><?php if (!empty($navCount[$key])): ?> <span class="pt-count" style="background:#dc2626;color:#fff;"><?= (int)$navCount[$key] ?></span><?php endif; ?></a>
      <?php endforeach; ?>
    </nav>
    <main class="pt-main">
<?php else: ?>
  <div class="sr-container pt-layout pt-layout-single">
    <main class="pt-main">
<?php endif;
}

function portal_layout_end(): void {
    ?>
    </main>
  </div>
  <script>
    document.addEventListener('click', function (e) {
      var d = document.getElementById('adminDropdownContainer');
      if (d && !d.contains(e.target)) d.classList.remove('active');
    });
  </script>
</body>
</html>
<?php
}

/** Mensagens de retorno (?ok= / ?err=) após redirecionamentos. */
function portal_flash(): void {
    if (!empty($_GET['ok'])) echo '<div class="sr-alert sr-alert-success pt-alert">' . e((string)$_GET['ok']) . '</div>';
    if (!empty($_GET['err'])) echo '<div class="sr-alert sr-alert-error pt-alert">' . e((string)$_GET['err']) . '</div>';
}

function portal_redirect(string $url, string $ok = '', string $err = ''): never {
    if ($ok !== '') $url .= (str_contains($url, '?') ? '&' : '?') . 'ok=' . rawurlencode($ok);
    if ($err !== '') $url .= (str_contains($url, '?') ? '&' : '?') . 'err=' . rawurlencode($err);
    header('Location: ' . $url);
    exit;
}

function portal_fmt_date(?string $dt, bool $withTime = true): string {
    if (!$dt) return '';
    $t = strtotime($dt);
    return $t ? date($withTime ? 'd/m/Y H:i' : 'd/m/Y', $t) : '';
}

/** Limite real de upload: o menor entre o parâmetro do portal e os limites do PHP. */
function portal_effective_upload_limit(): int {
    $toBytes = static function (string $v): int {
        $v = trim($v);
        if ($v === '') return PHP_INT_MAX;
        $n = (int)$v;
        return match (strtolower(substr($v, -1))) {
            'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n,
        } ?: PHP_INT_MAX;
    };
    return min(portal_max_upload_bytes(), $toBytes((string)ini_get('upload_max_filesize')), $toBytes((string)ini_get('post_max_size')));
}
