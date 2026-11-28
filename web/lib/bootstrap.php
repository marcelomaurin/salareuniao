<?php
declare(strict_types=1);

$configFile = __DIR__ . '/../config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('Crie salareuniao/config.php a partir de config.example.php');
}
$config = require $configFile;
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/branding.php';

$isApiRequest = defined('IS_API')
    || (isset($_SERVER['REQUEST_URI']) && (strpos($_SERVER['REQUEST_URI'], '/api/') !== false))
    || (isset($_SERVER['SCRIPT_NAME']) && (strpos($_SERVER['SCRIPT_NAME'], '/api/') !== false));

if (!$isApiRequest && session_status() !== PHP_SESSION_ACTIVE) {
    session_name($config['app']['session_name'] ?? 'MAURINSOFTSESSID');
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
        || (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    @session_start();
}

function get_pdo(): PDO {
    global $config, $pdo;
    if (isset($pdo) && $pdo instanceof PDO) {
        return $pdo;
    }
    $pdo = db_connect($config['db']);
    return $pdo;
}

try {
    $pdo = get_pdo();

    // Garante colunas de Pedir a Palavra, Limite de Vídeo e Permissões na tabela room_presence (apenas fora de APIs)
    if (!$isApiRequest) {
        if (db_is_pgsql($pdo)) {
            $cols = [
                'hand_raised SMALLINT NOT NULL DEFAULT 0',
                'hand_requested_at TIMESTAMP NULL',
                'video_granted SMALLINT NOT NULL DEFAULT 0',
                'granted_at TIMESTAMP NULL',
                'video_admin_allowed SMALLINT NOT NULL DEFAULT 1',
                'audio_admin_allowed SMALLINT NOT NULL DEFAULT 1',
                'screen_admin_allowed SMALLINT NOT NULL DEFAULT 0',
            ];
            foreach ($cols as $colDef) {
                try { $pdo->exec("ALTER TABLE room_presence ADD COLUMN IF NOT EXISTS $colDef"); } catch (Throwable $e) {}
            }
        } else {
            try { $pdo->exec("ALTER TABLE room_presence ADD COLUMN hand_raised TINYINT(1) NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
            try { $pdo->exec("ALTER TABLE room_presence ADD COLUMN hand_requested_at DATETIME NULL"); } catch (Throwable $e) {}
            try { $pdo->exec("ALTER TABLE room_presence ADD COLUMN video_granted TINYINT(1) NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
            try { $pdo->exec("ALTER TABLE room_presence ADD COLUMN granted_at DATETIME NULL"); } catch (Throwable $e) {}
            try { $pdo->exec("ALTER TABLE room_presence ADD COLUMN video_admin_allowed TINYINT(1) NOT NULL DEFAULT 1"); } catch (Throwable $e) {}
            try { $pdo->exec("ALTER TABLE room_presence ADD COLUMN audio_admin_allowed TINYINT(1) NOT NULL DEFAULT 1"); } catch (Throwable $e) {}
            try { $pdo->exec("ALTER TABLE room_presence ADD COLUMN screen_admin_allowed TINYINT(1) NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
        }
    }
} catch (Throwable $e) {
    http_response_code(500);
    if (!empty($isApiRequest)) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'error' => 'db_connection_error',
            'message' => $e->getMessage()
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    die('<div style="font-family: sans-serif; padding: 30px; background: #0b1120; color: #f1f5f9; min-height: 100vh;">'
        . '<h2 style="color: #ef4444;">Erro de Conexão com o Banco de Dados</h2>'
        . '<p>Não foi possível conectar ao MySQL para a Sala de Reunião: ' . htmlspecialchars($e->getMessage()) . '</p>'
        . '<p style="color: #94a3b8;">Verifique as credenciais em <code>salareuniao/config.php</code> ou <code>restrita/config.local.php</code>.</p>'
        . '</div>');
}

// Auto-provisioning de tabelas essenciais (executado apenas em páginas web, nunca em APIs de alta frequência)
// PostgreSQL: o esquema vem de sql/*_pgsql.sql (este bloco usa sintaxe MySQL)
if (!$isApiRequest && !db_is_pgsql($pdo)) {
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL,
            email VARCHAR(190) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role ENUM('admin','user') NOT NULL DEFAULT 'user',
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS rooms (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            owner_user_id BIGINT UNSIGNED NOT NULL,
            name VARCHAR(120) NOT NULL,
            description TEXT NULL,
            starts_at DATETIME NULL,
            ends_at DATETIME NULL,
            status ENUM('scheduled','open','closed','cancelled') NOT NULL DEFAULT 'scheduled',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_rooms_owner (owner_user_id),
            INDEX idx_rooms_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS room_admins (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            room_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_room_admin (room_id, user_id),
            INDEX idx_room_admins_room (room_id),
            INDEX idx_room_admins_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS room_invites (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            room_id BIGINT UNSIGNED NOT NULL,
            email VARCHAR(190) NOT NULL,
            token CHAR(64) NOT NULL UNIQUE,
            status ENUM('invited','waiting','approved','rejected','left') NOT NULL DEFAULT 'invited',
            display_name VARCHAR(120) NULL,
            participant_key CHAR(64) NULL,
            requested_at DATETIME NULL,
            approved_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_invite_room_status (room_id, status),
            INDEX idx_invite_participant (room_id, participant_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS room_presence (
            room_id BIGINT UNSIGNED NOT NULL,
            participant_key CHAR(64) NOT NULL,
            display_name VARCHAR(120) NOT NULL,
            ip_address VARCHAR(64) NULL,
            user_agent VARCHAR(255) NULL,
            mic_enabled TINYINT(1) NOT NULL DEFAULT 1,
            cam_enabled TINYINT(1) NOT NULL DEFAULT 1,
            screen_sharing TINYINT(1) NOT NULL DEFAULT 0,
            joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_seen_at DATETIME NOT NULL,
            PRIMARY KEY (room_id, participant_key),
            INDEX idx_presence_room (room_id, last_seen_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS room_attendance (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            room_id BIGINT UNSIGNED NOT NULL,
            participant_key CHAR(64) NOT NULL,
            display_name VARCHAR(120) NOT NULL,
            joined_at DATETIME NOT NULL,
            left_at DATETIME NULL,
            duration_seconds INT UNSIGNED NULL,
            INDEX idx_attendance_room (room_id, joined_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS room_files (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            room_id BIGINT UNSIGNED NOT NULL,
            participant_key CHAR(64) NOT NULL,
            display_name VARCHAR(120) NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            stored_name VARCHAR(255) NOT NULL,
            file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
            mime_type VARCHAR(100) NOT NULL DEFAULT 'application/octet-stream',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_room_files_room (room_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS room_messages (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            room_id BIGINT UNSIGNED NOT NULL,
            participant_key CHAR(64) NOT NULL,
            display_name VARCHAR(120) NOT NULL,
            message TEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_messages_room (room_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS signaling_messages (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            room_id BIGINT UNSIGNED NOT NULL,
            sender_key CHAR(64) NOT NULL,
            recipient_key CHAR(64) NULL,
            message_type VARCHAR(32) NOT NULL,
            payload MEDIUMTEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_signaling_to (room_id, recipient_key, id),
            INDEX idx_signaling_sender (room_id, sender_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS devices (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            device_uid VARCHAR(120) NOT NULL UNIQUE,
            name VARCHAR(120) NOT NULL,
            type VARCHAR(60) NOT NULL DEFAULT 'webcam',
            api_key VARCHAR(120) NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            last_seen_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS audit_log (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NULL,
            action VARCHAR(120) NOT NULL,
            target_type VARCHAR(80) NULL,
            target_id VARCHAR(120) NULL,
            details JSON NULL,
            ip_address VARCHAR(64) NULL,
            user_agent VARCHAR(255) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_audit_user (user_id),
            INDEX idx_audit_action (action)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS password_resets (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            token CHAR(64) NOT NULL UNIQUE,
            expires_at DATETIME NOT NULL,
            used TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_reset_token (token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS system_parameters (
            parameter_key VARCHAR(100) PRIMARY KEY,
            parameter_value TEXT NULL,
            parameter_type VARCHAR(30) NOT NULL DEFAULT 'string',
            description VARCHAR(255) NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            updated_by BIGINT UNSIGNED NULL,
            INDEX idx_sysparam_key (parameter_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS room_runtime_state (
            room_id BIGINT UNSIGNED PRIMARY KEY,
            room_mode ENUM('normal','presentation') NOT NULL DEFAULT 'normal',
            active_presenter_key CHAR(64) NULL,
            presentation_media_type ENUM('camera','screen') NULL,
            presentation_started_at DATETIME NULL,
            state_version INT UNSIGNED NOT NULL DEFAULT 1,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_rstate_mode (room_mode)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS room_control_audit (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            room_id BIGINT UNSIGNED NOT NULL,
            admin_user_id BIGINT UNSIGNED NULL,
            participant_key CHAR(64) NULL,
            command_id VARCHAR(64) NULL,
            command VARCHAR(80) NOT NULL,
            payload JSON NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'applied',
            result_ack JSON NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_rca_room (room_id),
            INDEX idx_rca_cmd (command_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE IF NOT EXISTS room_bans (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            room_id BIGINT UNSIGNED NOT NULL,
            ip_address VARCHAR(64) NOT NULL,
            display_name VARCHAR(120) NULL,
            original_invite_id BIGINT UNSIGNED NULL,
            reason VARCHAR(255) NULL,
            banned_by_user_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            UNIQUE KEY uq_room_ban_ip (room_id, ip_address),
            INDEX idx_room_ban_room (room_id),
            INDEX idx_room_ban_ip (ip_address),
            INDEX idx_room_ban_active (room_id, active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // Migrações seguras da tabela rooms (join_token - Tarefa 01)
    try {
        $rCols = $pdo->query("SHOW COLUMNS FROM rooms")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('join_token', $rCols, true)) {
            $pdo->exec("ALTER TABLE rooms ADD COLUMN join_token CHAR(64) NULL AFTER status");
            $pdo->exec("ALTER TABLE rooms ADD UNIQUE KEY uq_rooms_join_token (join_token)");
        }
        $stRooms = $pdo->query("SELECT id FROM rooms WHERE join_token IS NULL OR join_token = ''");
        while ($rRow = $stRooms->fetch(PDO::FETCH_ASSOC)) {
            $newTok = bin2hex(random_bytes(32));
            $pdo->prepare("UPDATE rooms SET join_token = ? WHERE id = ?")->execute([$newTok, $rRow['id']]);
        }
    } catch (Throwable $e) {}

    // Migrações seguras da tabela room_invites (request_ip, request_user_agent - Tarefa 05)
    try {
        $invCols = $pdo->query("SHOW COLUMNS FROM room_invites")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('request_ip', $invCols, true)) {
            $pdo->exec("ALTER TABLE room_invites ADD COLUMN request_ip VARCHAR(64) NULL AFTER participant_key");
            $pdo->exec("ALTER TABLE room_invites ADD INDEX idx_room_invites_ip (room_id, request_ip)");
        }
        if (!in_array('request_user_agent', $invCols, true)) {
            $pdo->exec("ALTER TABLE room_invites ADD COLUMN request_user_agent VARCHAR(255) NULL AFTER request_ip");
        }
    } catch (Throwable $e) {}

    // Migrações seguras de colunas em signaling_messages
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM signaling_messages")->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('from_key', $cols, true) && !in_array('sender_key', $cols, true)) {
            $pdo->exec("ALTER TABLE signaling_messages CHANGE COLUMN from_key sender_key CHAR(64) NOT NULL");
        }
        if (in_array('to_key', $cols, true) && !in_array('recipient_key', $cols, true)) {
            $pdo->exec("ALTER TABLE signaling_messages CHANGE COLUMN to_key recipient_key CHAR(64) NULL");
        }
        if (in_array('type', $cols, true) && !in_array('message_type', $cols, true)) {
            $pdo->exec("ALTER TABLE signaling_messages CHANGE COLUMN type message_type VARCHAR(32) NOT NULL");
        }
    } catch (Throwable $e) {}

    // Migrações seguras de colunas em room_presence
    try {
        $colsPresence = $pdo->query("SHOW COLUMNS FROM room_presence")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('mic_enabled', $colsPresence, true)) {
            $pdo->exec("ALTER TABLE room_presence ADD COLUMN mic_enabled TINYINT(1) NOT NULL DEFAULT 1");
        }
        if (!in_array('cam_enabled', $colsPresence, true)) {
            $pdo->exec("ALTER TABLE room_presence ADD COLUMN cam_enabled TINYINT(1) NOT NULL DEFAULT 1");
        }
        if (!in_array('screen_sharing', $colsPresence, true)) {
            $pdo->exec("ALTER TABLE room_presence ADD COLUMN screen_sharing TINYINT(1) NOT NULL DEFAULT 0");
        }
        if (!in_array('joined_at', $colsPresence, true)) {
            $pdo->exec("ALTER TABLE room_presence ADD COLUMN joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP");
        }
    } catch (Throwable $e) {}

    // Cria usuário admin padrão se não houver usuários cadastrados
    try {
        $userCount = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
        if ($userCount === 0) {
            $defaultPass = password_hash('Maurinsoft@2026', PASSWORD_DEFAULT);
            $st = $pdo->prepare("INSERT INTO users (name, email, password_hash, role, active) VALUES (?, ?, ?, 'admin', 1)");
            $st->execute(['Marcelo Maurin', 'marcelomaurinmartins@maurinsoft.com.br', $defaultPass]);
        }
    } catch (Throwable $e) {}

} catch (Throwable $e) {
    error_log('SalaReuniao auto-provisioning notice: ' . $e->getMessage());
}

    // Inicializa parâmetros essenciais do sistema
    try {
        if (db_is_pgsql($pdo)) {
            $stParam = $pdo->prepare("INSERT INTO system_parameters (parameter_key, parameter_value, parameter_type, description, updated_at)
                VALUES ('webrtc.max_mesh_participants', '4', 'integer', 'Quantidade máxima recomendada de participantes para operação WebRTC Mesh.', NOW())
                ON CONFLICT (parameter_key) DO UPDATE SET description = EXCLUDED.description");
        } else {
            $stParam = $pdo->prepare("INSERT INTO system_parameters (parameter_key, parameter_value, parameter_type, description, updated_at)
                VALUES ('webrtc.max_mesh_participants', '4', 'integer', 'Quantidade máxima recomendada de participantes para operação WebRTC Mesh.', NOW())
                ON DUPLICATE KEY UPDATE description = VALUES(description)");
        }
        $stParam->execute();
    } catch (Throwable $e) {}
}

function current_user(): ?array {
    global $pdo;
    
    // 1. Tenta sessão nativa do Sala Reunião
    if (!empty($_SESSION['user_id'])) {
        try {
            $st = $pdo->prepare('SELECT id,name,email,role,active FROM users WHERE id=? LIMIT 1');
            $st->execute([$_SESSION['user_id']]);
            $u = $st->fetch();
            if ($u && $u['active']) return $u;
        } catch (Throwable $e) {}
    }

    // 2. Ponte de SSO: Se logado na Área Restrita da Maurinsoft ($_SESSION['usuario_id'])
    if (!empty($_SESSION['usuario_id'])) {
        try {
            $st = $pdo->prepare('SELECT * FROM usuarios WHERE id=? LIMIT 1');
            $st->execute([$_SESSION['usuario_id']]);
            $uRestrita = $st->fetch();
            
            if ($uRestrita && !empty($uRestrita['email'])) {
                $st2 = $pdo->prepare('SELECT id,name,email,role,active FROM users WHERE email=? LIMIT 1');
                $st2->execute([$uRestrita['email']]);
                $uSala = $st2->fetch();
                if (!$uSala) {
                    $defPass = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
                    $ins = $pdo->prepare("INSERT INTO users(name,email,password_hash,role,active) VALUES(?,?,?,'admin',1)");
                    $ins->execute([$uRestrita['nome'] ?? $uRestrita['email'], $uRestrita['email'], $defPass]);
                    $newId = (int)$pdo->lastInsertId();
                    $_SESSION['user_id'] = $newId;
                    return ['id' => $newId, 'name' => $uRestrita['nome'] ?? $uRestrita['email'], 'email' => $uRestrita['email'], 'role' => 'admin', 'active' => 1];
                } else {
                    $_SESSION['user_id'] = (int)$uSala['id'];
                    return $uSala;
                }
            }
        } catch (Throwable $e) {}
    }

    return null;
}

function require_login(): array {
    $u = current_user();
    if (!$u) {
        $ret = urlencode($_SERVER['REQUEST_URI'] ?? 'index.php');
        header("Location: index.php?redirect={$ret}");
        exit;
    }
    return $u;
}

function require_admin(): array {
    $u = require_login();
    if (($u['role'] ?? '') !== 'admin') {
        http_response_code(403);
        die('<div style="font-family: sans-serif; padding: 40px; text-align: center; background: #0b1120; color: #f87171; min-height: 100vh;">'
            . '<h1>403 - Acesso Restrito</h1>'
            . '<p>Esta área requer privilégios de administrador do sistema.</p>'
            . '<a href="index.php" style="color: #60a5fa; text-decoration: underline;">Voltar ao Início</a>'
            . '</div>');
    }
    return $u;
}

function e(?string $v): string {
    return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8');
}

function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function check_csrf(?string $token): bool {
    return !empty($token) && hash_equals($_SESSION['csrf_token'] ?? '', $token);
}

function verify_csrf(): void {
    $token = $_POST['csrf'] ?? $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (!check_csrf($token)) {
        http_response_code(403);
        die('<div style="font-family: sans-serif; padding: 30px; background: #0b1120; color: #f87171; min-height: 100vh;">'
            . '<h2>Ação não autorizada (CSRF)</h2>'
            . '<p style="color: #cbd5e1;">A sessão expirou ou o token de segurança é inválido. Por favor, volte e tente novamente.</p>'
            . '<a href="javascript:history.back()" style="color: #60a5fa; text-decoration: underline;">Voltar</a>'
            . '</div>');
    }
}

function client_ip(): string {
    global $config;
    $remoteAddr = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    $trustedProxies = $config['security']['trusted_proxies'] ?? [];
    if (!is_array($trustedProxies)) {
        $trustedProxies = array_filter(array_map('trim', explode(',', (string)$trustedProxies)));
    }

    if (!empty($trustedProxies) && in_array($remoteAddr, $trustedProxies, true)) {
        $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($xff !== '') {
            $parts = explode(',', $xff);
            $candidate = trim(end($parts));
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                return substr($candidate, 0, 64);
            }
        }
    }

    if (filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
        return substr($remoteAddr, 0, 64);
    }
    return $remoteAddr !== '' ? substr($remoteAddr, 0, 64) : '127.0.0.1';
}

function is_ip_banned_in_room(PDO $pdo, int $roomId, string $ip): bool {
    if ($roomId <= 0 || $ip === '') return false;
    try {
        $st = $pdo->prepare("SELECT id FROM room_bans WHERE room_id = ? AND ip_address = ? AND active = 1 LIMIT 1");
        $st->execute([$roomId, $ip]);
        return (bool)$st->fetch();
    } catch (Throwable $e) {
        return false;
    }
}

function ban_ip_in_room(PDO $pdo, int $roomId, string $ip, ?string $displayName = null, ?int $inviteId = null, ?int $bannedByUserId = null, ?string $reason = null): bool {
    if ($roomId <= 0 || $ip === '') return false;
    try {
        if (db_is_pgsql($pdo)) {
            $chk = $pdo->prepare("SELECT id FROM room_bans WHERE room_id = ? AND ip_address = ? LIMIT 1");
            $chk->execute([$roomId, $ip]);
            $existingId = $chk->fetchColumn();
            if ($existingId) {
                $st = $pdo->prepare("UPDATE room_bans SET active = 1, display_name = ?, banned_by_user_id = ?, reason = ?, created_at = NOW() WHERE id = ?");
                return $st->execute([$displayName, $bannedByUserId, $reason, $existingId]);
            }
            $st = $pdo->prepare("INSERT INTO room_bans (room_id, ip_address, display_name, original_invite_id, banned_by_user_id, reason, active, created_at)
                                 VALUES (?, ?, ?, ?, ?, ?, 1, NOW())");
            return $st->execute([$roomId, $ip, $displayName, $inviteId, $bannedByUserId, $reason]);
        }
        $st = $pdo->prepare("INSERT INTO room_bans (room_id, ip_address, display_name, original_invite_id, banned_by_user_id, reason, active, created_at)
                             VALUES (?, ?, ?, ?, ?, ?, 1, NOW())
                             ON DUPLICATE KEY UPDATE active = 1, display_name = VALUES(display_name), banned_by_user_id = VALUES(banned_by_user_id), reason = VALUES(reason), created_at = NOW()");
        return $st->execute([$roomId, $ip, $displayName, $inviteId, $bannedByUserId, $reason]);
    } catch (Throwable $e) {
        error_log('ban_ip_in_room error: ' . $e->getMessage());
        return false;
    }
}

function unban_ip_in_room(PDO $pdo, int $roomId, int $banId): bool {
    if ($roomId <= 0 || $banId <= 0) return false;
    try {
        $st = $pdo->prepare("UPDATE room_bans SET active = 0 WHERE id = ? AND room_id = ?");
        return $st->execute([$banId, $roomId]);
    } catch (Throwable $e) {
        return false;
    }
}

function audit_log(string $action, ?string $targetType = null, $targetId = null, array $details = []): void {
    global $pdo;
    if (!$pdo) return;
    try {
        $u = current_user();
        $userId = $u['id'] ?? null;
        $json = !empty($details) ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        $ip = client_ip();
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $st = $pdo->prepare('INSERT INTO audit_log(user_id, action, target_type, target_id, details, ip_address, user_agent) VALUES(?,?,?,?,?,?,?)');
        $st->execute([
            $userId,
            substr($action, 0, 120),
            $targetType !== null ? substr($targetType, 0, 80) : null,
            $targetId !== null ? substr((string)$targetId, 0, 120) : null,
            $json,
            $ip ?: null,
            $ua ?: null,
        ]);
    } catch (Throwable $e) {
        error_log('audit_log error: ' . $e->getMessage());
    }
}

function is_room_admin(PDO $pdo, ?array $user, int $roomId, ?int $roomOwnerId = null): bool {
    if (!$user || empty($user['active'])) {
        return false;
    }
    // 1. Administrador global do sistema ("com excessão do usuario administrador")
    if (!empty($user['role']) && $user['role'] === 'admin') {
        return true;
    }
    // 2. Se o roomOwnerId não foi informado, busca da tabela rooms
    if ($roomOwnerId === null || $roomOwnerId <= 0) {
        try {
            $st = $pdo->prepare("SELECT owner_user_id FROM rooms WHERE id = ? LIMIT 1");
            $st->execute([$roomId]);
            $roomOwnerId = (int)$st->fetchColumn();
        } catch (Throwable $e) {
            $roomOwnerId = 0;
        }
    }
    if ((int)$user['id'] === (int)$roomOwnerId) {
        return true;
    }
    // 3. Verifica se está cadastrado na tabela room_admins para esta sala
    try {
        $st = $pdo->prepare("SELECT 1 FROM room_admins WHERE room_id = ? AND user_id = ? LIMIT 1");
        $st->execute([$roomId, $user['id']]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function get_room_storage_dir(int $roomId): string {
    $dir = __DIR__ . '/../storage/' . $roomId;
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function is_token_room_admin(PDO $pdo, string $token): bool {
    if ($token === '') {
        return false;
    }
    try {
        $st = $pdo->prepare("
            SELECT i.id, i.room_id, i.email, r.owner_user_id, u.id as user_id, u.role as user_role, u.active
            FROM room_invites i
            JOIN rooms r ON r.id = i.room_id
            LEFT JOIN users u ON LOWER(u.email) = LOWER(i.email)
            WHERE i.token = ?
            LIMIT 1
        ");
        $st->execute([$token]);
        $row = $st->fetch();
        if (!$row) {
            return false;
        }

        $roomId = (int)$row['room_id'];
        $ownerUserId = (int)$row['owner_user_id'];
        $userId = !empty($row['user_id']) ? (int)$row['user_id'] : 0;
        $userRole = (string)($row['user_role'] ?? '');

        // 1. Administrador global do sistema
        if ($userRole === 'admin' && !empty($row['active'])) {
            return true;
        }

        // 2. Proprietário da sala
        if ($userId > 0 && $userId === $ownerUserId) {
            return true;
        }

        // 3. Cadastrado na tabela room_admins para esta sala
        if ($userId > 0) {
            $stAdm = $pdo->prepare("SELECT 1 FROM room_admins WHERE room_id = ? AND user_id = ? LIMIT 1");
            $stAdm->execute([$roomId, $userId]);
            if ($stAdm->fetchColumn()) {
                return true;
            }
        }

        // 4. Se houver um usuário logado na sessão ativa que seja admin desta sala
        $sessionUser = current_user();
        if ($sessionUser && is_room_admin($pdo, $sessionUser, $roomId, $ownerUserId)) {
            return true;
        }

        // 5. Host padrão do sistema
        if (strtolower((string)$row['email']) === 'host@sala.local') {
            return true;
        }

        // 6. Host inicial da sala (primeiro convite aprovado criado com a sala)
        $firstInv = $pdo->prepare("SELECT id FROM room_invites WHERE room_id = ? AND status = 'approved' ORDER BY id ASC LIMIT 1");
        $firstInv->execute([$roomId]);
        $firstId = (int)$firstInv->fetchColumn();
        if ($firstId > 0 && (int)$row['id'] === $firstId) {
            return true;
        }

        return false;
    } catch (Throwable $e) {
        return false;
    }
}

function get_system_parameter(string $key, mixed $default = null): mixed {
    global $pdo, $config;
    if ($pdo) {
        try {
            $st = $pdo->prepare('SELECT parameter_value, parameter_type FROM system_parameters WHERE parameter_key = ? LIMIT 1');
            $st->execute([$key]);
            $row = $st->fetch();
            if ($row && $row['parameter_value'] !== null) {
                $val = $row['parameter_value'];
                return match (strtolower((string)$row['parameter_type'])) {
                    'int', 'integer' => (int)$val,
                    'bool', 'boolean' => filter_var($val, FILTER_VALIDATE_BOOLEAN),
                    'float', 'double' => (float)$val,
                    'json' => json_decode($val, true),
                    default => (string)$val,
                };
            }
        } catch (Throwable $e) {}
    }

    if ($key === 'webrtc.max_mesh_participants') {
        if (isset($config['webrtc']['max_mesh_participants'])) {
            return (int)$config['webrtc']['max_mesh_participants'];
        }
        return 4;
    }

    return $default;
}

function set_system_parameter(string $key, mixed $value, ?string $type = null, ?string $description = null, ?int $userId = null): bool {
    global $pdo;
    if (!$pdo) return false;
    try {
        if ($type === null) {
            $type = is_int($value) ? 'integer' : (is_bool($value) ? 'boolean' : (is_array($value) ? 'json' : 'string'));
        }
        $strValue = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : (string)$value;
        if (db_is_pgsql($pdo)) {
            $st = $pdo->prepare("
                INSERT INTO system_parameters (parameter_key, parameter_value, parameter_type, description, updated_at, updated_by)
                VALUES (?, ?, ?, ?, NOW(), ?)
                ON CONFLICT (parameter_key) DO UPDATE SET
                    parameter_value = EXCLUDED.parameter_value,
                    parameter_type = EXCLUDED.parameter_type,
                    description = COALESCE(EXCLUDED.description, system_parameters.description),
                    updated_at = NOW(),
                    updated_by = EXCLUDED.updated_by
            ");
        } else {
            $st = $pdo->prepare("
                INSERT INTO system_parameters (parameter_key, parameter_value, parameter_type, description, updated_at, updated_by)
                VALUES (?, ?, ?, ?, NOW(), ?)
                ON DUPLICATE KEY UPDATE 
                    parameter_value = VALUES(parameter_value),
                    parameter_type = VALUES(parameter_type),
                    description = COALESCE(VALUES(description), description),
                    updated_at = NOW(),
                    updated_by = VALUES(updated_by)
            ");
        }
        return $st->execute([$key, $strValue, $type, $description, $userId]);
    } catch (Throwable $e) {
        error_log('set_system_parameter error: ' . $e->getMessage());
        return false;
    }
}

function get_room_runtime_state(int $roomId): array {
    global $pdo;
    $default = [
        'room_id' => $roomId,
        'room_mode' => 'normal',
        'active_presenter_key' => null,
        'presentation_media_type' => null,
        'presentation_started_at' => null,
        'state_version' => 1,
    ];
    if (!$pdo) return $default;
    try {
        $st = $pdo->prepare("SELECT room_id, room_mode, active_presenter_key, presentation_media_type, presentation_started_at, state_version FROM room_runtime_state WHERE room_id = ? LIMIT 1");
        $st->execute([$roomId]);
        $row = $st->fetch();
        if ($row) {
            return [
                'room_id' => (int)$row['room_id'],
                'room_mode' => (string)($row['room_mode'] ?: 'normal'),
                'active_presenter_key' => $row['active_presenter_key'] ?: null,
                'presentation_media_type' => $row['presentation_media_type'] ?: null,
                'presentation_started_at' => $row['presentation_started_at'] ?: null,
                'state_version' => (int)($row['state_version'] ?? 1),
            ];
        }
        if (db_is_pgsql($pdo)) {
            $ins = $pdo->prepare("INSERT INTO room_runtime_state (room_id, room_mode, state_version, updated_at) VALUES (?, 'normal', 1, NOW()) ON CONFLICT (room_id) DO UPDATE SET updated_at = NOW()");
        } else {
            $ins = $pdo->prepare("INSERT INTO room_runtime_state (room_id, room_mode, state_version, updated_at) VALUES (?, 'normal', 1, NOW()) ON DUPLICATE KEY UPDATE updated_at = NOW()");
        }
        $ins->execute([$roomId]);
        return $default;
    } catch (Throwable $e) {
        return $default;
    }
}

function set_room_presentation(int $roomId, string $presenterKey, string $mediaType = 'camera'): array {
    global $pdo;
    if (!$pdo) return get_room_runtime_state($roomId);
    $mediaType = in_array($mediaType, ['camera', 'screen'], true) ? $mediaType : 'camera';
    try {
        if (db_is_pgsql($pdo)) {
            $st = $pdo->prepare("
                INSERT INTO room_runtime_state (room_id, room_mode, active_presenter_key, presentation_media_type, presentation_started_at, state_version, updated_at)
                VALUES (?, 'presentation', ?, ?, NOW(), 1, NOW())
                ON CONFLICT (room_id) DO UPDATE SET
                    room_mode = 'presentation',
                    active_presenter_key = EXCLUDED.active_presenter_key,
                    presentation_media_type = EXCLUDED.presentation_media_type,
                    presentation_started_at = NOW(),
                    state_version = room_runtime_state.state_version + 1,
                    updated_at = NOW()
            ");
        } else {
            $st = $pdo->prepare("
                INSERT INTO room_runtime_state (room_id, room_mode, active_presenter_key, presentation_media_type, presentation_started_at, state_version, updated_at)
                VALUES (?, 'presentation', ?, ?, NOW(), 1, NOW())
                ON DUPLICATE KEY UPDATE 
                    room_mode = 'presentation',
                    active_presenter_key = VALUES(active_presenter_key),
                    presentation_media_type = VALUES(presentation_media_type),
                    presentation_started_at = NOW(),
                    state_version = state_version + 1,
                    updated_at = NOW()
            ");
        }
        $st->execute([$roomId, $presenterKey, $mediaType]);
        return get_room_runtime_state($roomId);
    } catch (Throwable $e) {
        error_log('set_room_presentation error: ' . $e->getMessage());
        return get_room_runtime_state($roomId);
    }
}

function end_room_presentation(int $roomId): array {
    global $pdo;
    if (!$pdo) return get_room_runtime_state($roomId);
    try {
        $st = $pdo->prepare("
            UPDATE room_runtime_state 
            SET room_mode = 'normal',
                active_presenter_key = NULL,
                presentation_media_type = NULL,
                presentation_started_at = NULL,
                state_version = state_version + 1,
                updated_at = NOW()
            WHERE room_id = ?
        ");
        $st->execute([$roomId]);
        return get_room_runtime_state($roomId);
    } catch (Throwable $e) {
        error_log('end_room_presentation error: ' . $e->getMessage());
        return get_room_runtime_state($roomId);
    }
}

function log_control_command(int $roomId, ?int $adminUserId, ?string $participantKey, string $command, ?string $commandId = null, array $payload = [], string $status = 'applied', ?array $resultAck = null): void {
    global $pdo;
    if (!$pdo) return;
    try {
        $st = $pdo->prepare("
            INSERT INTO room_control_audit (room_id, admin_user_id, participant_key, command_id, command, payload, status, result_ack, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $st->execute([
            $roomId,
            $adminUserId,
            $participantKey,
            $commandId,
            substr($command, 0, 80),
            !empty($payload) ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
            substr($status, 0, 30),
            !empty($resultAck) ? json_encode($resultAck, JSON_UNESCAPED_UNICODE) : null
        ]);
    } catch (Throwable $e) {
        error_log('log_control_command error: ' . $e->getMessage());
    }
}

/**
 * URL raiz da aplicação (config app.root_url / env SALA_ROOT_URL), sempre com "/" no final.
 * Ex.: "http://172.17.241.200/salareuniao/". Se vazio, usa base_url.
 */
function root_url(): string {
    global $config;
    $url = trim((string)($config['app']['root_url'] ?? ''));
    if ($url === '') {
        $url = (string)($config['app']['base_url'] ?? '/salareuniao');
    }
    return rtrim($url, '/') . '/';
}

/**
 * URL do botão "Portal Principal".
 * Ordem: app.portal_url (env SALA_PORTAL_URL) > root_url() + "portal.php" (se existir) > root_url().
 */
function portal_url(): string {
    global $config;
    $url = trim((string)($config['app']['portal_url'] ?? ''));
    if ($url !== '') {
        return $url;
    }
    if (is_file(dirname(__DIR__) . '/portal.php')) {
        return root_url() . 'portal.php';
    }
    return root_url();
}
