<?php
require __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/admin_layout.php';
require_once __DIR__ . '/lib/text_fix.php';
$admin = require_admin();

function audit_format_bytes(int $bytes): string {
    if ($bytes <= 0) return '';
    if ($bytes < 1024) return $bytes . ' B';
    if ($bytes < 1048576) return number_format($bytes / 1024, 1, ',', '.') . ' KB';
    return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
}

/* ---------- Download de anexo de DM (admin) ---------- */
if (isset($_GET['download_dm'])) {
    $dmId = (int)$_GET['download_dm'];
    $st = $pdo->prepare("SELECT attachment_name, attachment_stored FROM direct_messages WHERE id = ? LIMIT 1");
    $st->execute([$dmId]);
    $row = $st->fetch();
    if (!$row || empty($row['attachment_stored'])) {
        http_response_code(404);
        exit('Arquivo não encontrado.');
    }
    $safe = basename((string)$row['attachment_stored']);
    $candidates = [
        __DIR__ . '/storage/dm/' . $safe,
        rtrim(sys_get_temp_dir(), '/\\') . '/salareuniao_dm/' . $safe,
    ];
    $fullPath = '';
    foreach ($candidates as $c) {
        if (is_file($c)) { $fullPath = $c; break; }
    }
    if ($fullPath === '') {
        http_response_code(404);
        exit('Arquivo ausente no disco.');
    }
    $origName = str_replace(['"', "\r", "\n"], '', (string)$row['attachment_name']);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $origName . '"');
    header('Content-Length: ' . filesize($fullPath));
    readfile($fullPath);
    exit;
}

/* ---------- Download de arquivo de sala (admin) ---------- */
if (isset($_GET['download_room_file'])) {
    $rfId = (int)$_GET['download_room_file'];
    $st = $pdo->prepare("SELECT room_id, original_name, stored_name, mime_type FROM room_files WHERE id = ? LIMIT 1");
    $st->execute([$rfId]);
    $row = $st->fetch();
    if (!$row || empty($row['stored_name'])) {
        http_response_code(404);
        exit('Arquivo não encontrado.');
    }
    $safe = basename((string)$row['stored_name']);
    $roomId = (int)$row['room_id'];
    $candidates = [
        __DIR__ . '/storage/rooms/' . $roomId . '/' . $safe,
        __DIR__ . '/storage/rooms/' . $safe,
        __DIR__ . '/storage/' . $safe,
    ];
    $fullPath = '';
    foreach ($candidates as $c) {
        if (is_file($c)) { $fullPath = $c; break; }
    }
    if ($fullPath === '') {
        http_response_code(404);
        exit('Arquivo ausente no disco.');
    }
    $origName = str_replace(['"', "\r", "\n"], '', (string)$row['original_name']);
    header('Content-Type: ' . ((string)($row['mime_type'] ?: 'application/octet-stream')));
    header('Content-Disposition: attachment; filename="' . $origName . '"');
    header('Content-Length: ' . filesize($fullPath));
    readfile($fullPath);
    exit;
}

$commType   = trim($_GET['comm_type'] ?? '');
$action     = trim($_GET['action'] ?? '');
$userId     = (int)($_GET['user_id'] ?? 0);
$targetType = trim($_GET['target_type'] ?? '');
$targetId   = trim($_GET['target_id'] ?? '');
$from       = trim($_GET['from'] ?? '');
$to         = trim($_GET['to'] ?? '');
$onlyFiles  = !empty($_GET['only_files']);

function pretty_audit_json($value): string {
    if ($value === null || $value === '') return '-';
    $d = json_decode((string)$value, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        $d = utf8_fix_mojibake_deep($d);
        return json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '-';
    }
    return utf8_fix_mojibake((string)$value);
}

function classify_audit_comm_type(string $act, string $details): string {
    $a = mb_strtolower($act);
    $d = mb_strtolower($details);
    if (str_contains($a, 'login') || str_contains($a, 'logout') || str_contains($a, 'auth') || str_contains($a, 'password')) {
        return 'login';
    }
    if (str_contains($a, 'sip') || str_contains($a, 'audio') || str_contains($d, 'chamada de áudio') || str_contains($d, 'ligação')) {
        return 'audio';
    }
    if (str_contains($a, 'room') || str_contains($a, 'meeting') || str_contains($a, 'video') || str_contains($a, 'join') || str_contains($a, 'invite')) {
        return 'video';
    }
    if (str_contains($a, 'chat') || str_contains($a, 'dm') || str_contains($a, 'message')) {
        return 'chat';
    }
    return 'audit';
}

function comm_type_badge(string $type): array {
    switch ($type) {
        case 'chat':  return ['💬 Chat', '#38bdf8', 'rgba(56,189,248,0.14)'];
        case 'video': return ['🎥 Videoconferência', '#a78bfa', 'rgba(167,139,250,0.16)'];
        case 'audio': return ['📞 Ligação tel.', '#34d399', 'rgba(52,211,153,0.16)'];
        case 'login': return ['🔐 Login', '#fbbf24', 'rgba(251,191,36,0.16)'];
        case 'file':  return ['📎 Arquivo', '#f472b6', 'rgba(244,114,182,0.16)'];
        default:      return ['⚙️ Auditoria', '#94a3b8', 'rgba(148,163,184,0.14)'];
    }
}

$events = [];

/* 1. Logs de Auditoria (audit_log) */
if (!$onlyFiles && ($commType === '' || in_array($commType, ['login', 'video', 'audio', 'chat', 'audit'], true))) {
    $where = [];
    $params = [];
    if ($action !== '') {
        $where[] = '(a.action LIKE ? OR a.details LIKE ?)';
        $params[] = '%' . $action . '%';
        $params[] = '%' . $action . '%';
    }
    if ($userId > 0) { $where[] = 'a.user_id = ?'; $params[] = $userId; }
    if ($targetType !== '') { $where[] = 'a.target_type = ?'; $params[] = $targetType; }
    if ($targetId !== '') { $where[] = 'a.target_id = ?'; $params[] = $targetId; }
    if ($from !== '') { $where[] = 'a.created_at >= ?'; $params[] = $from . ' 00:00:00'; }
    if ($to !== '') { $where[] = 'a.created_at <= ?'; $params[] = $to . ' 23:59:59'; }

    $sql = "SELECT a.*, u.name AS user_name, u.email AS user_email
            FROM audit_log a
            LEFT JOIN users u ON u.id = a.user_id";
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= ' ORDER BY a.id DESC LIMIT 400';

    try {
        $q = $pdo->prepare($sql);
        $q->execute($params);
        foreach ($q->fetchAll() as $r) {
            $type = classify_audit_comm_type((string)$r['action'], (string)($r['details'] ?? ''));
            if ($commType !== '' && $commType !== $type) continue;
            $events[] = [
                'created_at' => (string)$r['created_at'],
                'comm_type'  => $type,
                'who'        => (string)($r['user_name'] ?: 'sistema'),
                'who_sub'    => (string)($r['user_email'] ?: ''),
                'title'      => (string)$r['action'] . ($r['target_type'] ? ' · ' . $r['target_type'] . ($r['target_id'] !== null ? ' #' . $r['target_id'] : '') : ''),
                'message'    => '',
                'file_name'  => '',
                'file_size'  => 0,
                'file_url'   => '',
                'ip'         => (string)($r['ip_address'] ?: '-'),
                'details'    => pretty_audit_json($r['details']),
                'ua'         => (string)($r['user_agent'] ?: '-'),
            ];
        }
    } catch (Throwable $e) {}
}

/* 2. Mensagens Diretas / Chat / Chamadas / Anexos (direct_messages) */
if ($targetType === '' && $targetId === '' && ($commType === '' || in_array($commType, ['chat', 'video', 'audio', 'file'], true))) {
    $dmWhere = [];
    $dmParams = [];
    if ($userId > 0) {
        $dmWhere[] = '(dm.sender_id = ? OR dm.recipient_id = ?)';
        $dmParams[] = $userId;
        $dmParams[] = $userId;
    }
    if ($action !== '') {
        $dmWhere[] = '(dm.message LIKE ? OR dm.attachment_name LIKE ?)';
        $dmParams[] = '%' . $action . '%';
        $dmParams[] = '%' . $action . '%';
    }
    if ($from !== '') { $dmWhere[] = 'dm.created_at >= ?'; $dmParams[] = $from . ' 00:00:00'; }
    if ($to !== '') { $dmWhere[] = 'dm.created_at <= ?'; $dmParams[] = $to . ' 23:59:59'; }
    if ($onlyFiles || $commType === 'file') {
        $dmWhere[] = "dm.attachment_name IS NOT NULL AND dm.attachment_name <> ''";
    }

    $dmSql = "SELECT dm.id, dm.sender_id, dm.recipient_id, dm.message, dm.attachment_name, dm.attachment_size, dm.created_at,
                     s.name AS sender_name, s.email AS sender_email,
                     r.name AS recipient_name
              FROM direct_messages dm
              LEFT JOIN users s ON s.id = dm.sender_id
              LEFT JOIN users r ON r.id = dm.recipient_id";
    if ($dmWhere) $dmSql .= ' WHERE ' . implode(' AND ', $dmWhere);
    $dmSql .= ' ORDER BY dm.id DESC LIMIT 400';

    try {
        $q = $pdo->prepare($dmSql);
        $q->execute($dmParams);
        foreach ($q->fetchAll() as $dm) {
            $msg = (string)($dm['message'] ?? '');
            $att = (string)($dm['attachment_name'] ?? '');
            $mLower = mb_strtolower($msg);
            if (str_contains($msg, '📹') || str_contains($mLower, 'videochamada')) {
                $type = 'video';
            } elseif (str_contains($msg, '📞') || str_contains($mLower, 'chamada de áudio') || str_contains($mLower, 'ligação telefônica')) {
                $type = 'audio';
            } elseif ($att !== '' && $commType === 'file') {
                $type = 'file';
            } else {
                $type = 'chat';
            }
            if ($commType !== '' && $commType !== 'file' && $commType !== $type) continue;

            $events[] = [
                'created_at' => (string)$dm['created_at'],
                'comm_type'  => $type,
                'who'        => (string)($dm['sender_name'] ?: ('#' . $dm['sender_id'])) . ' → ' . (string)($dm['recipient_name'] ?: ('#' . $dm['recipient_id'])),
                'who_sub'    => (string)($dm['sender_email'] ?: ''),
                'title'      => 'Mensagem direta #' . (int)$dm['id'],
                'message'    => $msg,
                'file_name'  => $att,
                'file_size'  => (int)($dm['attachment_size'] ?? 0),
                'file_url'   => $att !== '' ? ('admin_audit.php?download_dm=' . (int)$dm['id']) : '',
                'ip'         => '-',
                'details'    => '-',
                'ua'         => '-',
            ];
        }
    } catch (Throwable $e) {}
}

/* 3. Mensagens de Sala de Videoconferência (room_messages) */
if (!$onlyFiles && $userId === 0 && $targetType === '' && $targetId === '' && ($commType === '' || in_array($commType, ['chat', 'video'], true))) {
    $rmWhere = [];
    $rmParams = [];
    if ($action !== '') {
        $rmWhere[] = '(rm.message LIKE ? OR rm.display_name LIKE ? OR r.name LIKE ?)';
        $rmParams[] = '%' . $action . '%';
        $rmParams[] = '%' . $action . '%';
        $rmParams[] = '%' . $action . '%';
    }
    if ($from !== '') { $rmWhere[] = 'rm.created_at >= ?'; $rmParams[] = $from . ' 00:00:00'; }
    if ($to !== '') { $rmWhere[] = 'rm.created_at <= ?'; $rmParams[] = $to . ' 23:59:59'; }

    $rmSql = "SELECT rm.id, rm.room_id, rm.display_name, rm.message, rm.created_at, r.name AS room_name
              FROM room_messages rm
              LEFT JOIN rooms r ON r.id = rm.room_id";
    if ($rmWhere) $rmSql .= ' WHERE ' . implode(' AND ', $rmWhere);
    $rmSql .= ' ORDER BY rm.id DESC LIMIT 200';

    try {
        $q = $pdo->prepare($rmSql);
        $q->execute($rmParams);
        foreach ($q->fetchAll() as $rm) {
            $events[] = [
                'created_at' => (string)$rm['created_at'],
                'comm_type'  => 'chat',
                'who'        => (string)$rm['display_name'],
                'who_sub'    => 'Sala: ' . (string)($rm['room_name'] ?: ('#' . $rm['room_id'])),
                'title'      => 'Chat da sala #' . (int)$rm['room_id'],
                'message'    => (string)$rm['message'],
                'file_name'  => '',
                'file_size'  => 0,
                'file_url'   => '',
                'ip'         => '-',
                'details'    => '-',
                'ua'         => '-',
            ];
        }
    } catch (Throwable $e) {}
}

/* 4. Arquivos compartilhados em Sala (room_files) */
if ($userId === 0 && $targetType === '' && $targetId === '' && ($commType === '' || in_array($commType, ['video', 'file'], true))) {
    $rfWhere = [];
    $rfParams = [];
    if ($action !== '') {
        $rfWhere[] = '(rf.original_name LIKE ? OR rf.display_name LIKE ? OR r.name LIKE ?)';
        $rfParams[] = '%' . $action . '%';
        $rfParams[] = '%' . $action . '%';
        $rfParams[] = '%' . $action . '%';
    }
    if ($from !== '') { $rfWhere[] = 'rf.created_at >= ?'; $rfParams[] = $from . ' 00:00:00'; }
    if ($to !== '') { $rfWhere[] = 'rf.created_at <= ?'; $rfParams[] = $to . ' 23:59:59'; }

    $rfSql = "SELECT rf.id, rf.room_id, rf.display_name, rf.original_name, rf.file_size, rf.created_at, r.name AS room_name
              FROM room_files rf
              LEFT JOIN rooms r ON r.id = rf.room_id";
    if ($rfWhere) $rfSql .= ' WHERE ' . implode(' AND ', $rfWhere);
    $rfSql .= ' ORDER BY rf.id DESC LIMIT 200';

    try {
        $q = $pdo->prepare($rfSql);
        $q->execute($rfParams);
        foreach ($q->fetchAll() as $rf) {
            $events[] = [
                'created_at' => (string)$rf['created_at'],
                'comm_type'  => 'file',
                'who'        => (string)$rf['display_name'],
                'who_sub'    => 'Sala: ' . (string)($rf['room_name'] ?: ('#' . $rf['room_id'])),
                'title'      => 'Arquivo na sala #' . (int)$rf['room_id'],
                'message'    => '',
                'file_name'  => (string)$rf['original_name'],
                'file_size'  => (int)$rf['file_size'],
                'file_url'   => 'admin_audit.php?download_room_file=' . (int)$rf['id'],
                'ip'         => '-',
                'details'    => '-',
                'ua'         => '-',
            ];
        }
    } catch (Throwable $e) {}
}

usort($events, static fn($a, $b) => strcmp($b['created_at'], $a['created_at']));
if (count($events) > 500) {
    $events = array_slice($events, 0, 500);
}

$users = $pdo->query('SELECT id, name, email FROM users ORDER BY name')->fetchAll();
$actions = $pdo->query('SELECT DISTINCT action FROM audit_log ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
?>
<?php admin_layout_start('Auditoria do Sistema', 'admin_audit.php', $admin, 'Logs de segurança, comunicações, conversas e arquivos.', ['admin.php' => '← Voltar à administração']); ?>

<style>
  .sr-admin-legacy {
    max-width: 100% !important;
    width: 100% !important;
    padding: 16px 12px 48px !important;
    box-sizing: border-box;
  }
  .sr-admin-legacy .panel {
    width: 100%;
    overflow-x: auto;
    box-sizing: border-box;
  }
  .audit-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: .76rem;
    font-weight: 700;
    white-space: nowrap;
  }
  .audit-msg {
    white-space: pre-wrap;
    word-break: break-word;
    max-width: 420px;
    font-size: .88rem;
  }
  .audit-file-link {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 10px;
    border-radius: 8px;
    background: rgba(56, 189, 248, 0.14);
    border: 1px solid rgba(56, 189, 248, 0.32);
    color: #38bdf8;
    font-size: .82rem;
    font-weight: 600;
    text-decoration: none;
  }
  .audit-file-link:hover {
    background: rgba(56, 189, 248, 0.24);
  }
</style>

<div class="panel">
  <form method="get" class="filters" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;">
    <label>Tipo de Comunicação
      <select name="comm_type">
        <option value="">Todos os tipos</option>
        <option value="chat" <?= $commType === 'chat' ? 'selected' : '' ?>>💬 Chat (Conversas)</option>
        <option value="video" <?= $commType === 'video' ? 'selected' : '' ?>>🎥 Videoconferência</option>
        <option value="audio" <?= $commType === 'audio' ? 'selected' : '' ?>>📞 Ligação tel. / SIP</option>
        <option value="login" <?= $commType === 'login' ? 'selected' : '' ?>>🔐 Login / Sessão</option>
        <option value="file" <?= $commType === 'file' ? 'selected' : '' ?>>📎 Arquivos anexos</option>
        <option value="audit" <?= $commType === 'audit' ? 'selected' : '' ?>>⚙️ Outros eventos</option>
      </select>
    </label>
    <label>Busca (Ação / Mensagem / Arquivo)
      <input name="action" list="actions" value="<?= e($action) ?>" placeholder="Ex: login, oi, pdf...">
      <datalist id="actions"><?php foreach ($actions as $a): ?><option value="<?= e($a) ?>"><?php endforeach; ?></datalist>
    </label>
    <label>Usuário
      <select name="user_id">
        <option value="">Todos</option>
        <?php foreach ($users as $u): ?>
          <option value="<?= $u['id'] ?>" <?= $userId === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['name'] . ' · ' . $u['email']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Tipo do alvo<input name="target_type" value="<?= e($targetType) ?>" placeholder="room/device/user"></label>
    <label>ID do alvo<input name="target_id" value="<?= e($targetId) ?>" style="width:90px;"></label>
    <label>De<input type="date" name="from" value="<?= e($from) ?>"></label>
    <label>Até<input type="date" name="to" value="<?= e($to) ?>"></label>
    <label style="display:flex;flex-direction:row;align-items:center;gap:6px;padding-bottom:6px;">
      <input type="checkbox" name="only_files" value="1" <?= $onlyFiles ? 'checked' : '' ?>>
      <span>Somente com anexo</span>
    </label>
    <div><button type="submit">Filtrar</button></div>
    <div><a href="admin_audit.php">Limpar filtros</a></div>
  </form>
</div>

<div class="panel">
  <p class="muted">Exibindo <?= count($events) ?> registro(s) mais recentes (limite de 500).</p>
  <table style="width:100%;">
    <thead>
      <tr>
        <th>Data / Hora</th>
        <th>Tipo</th>
        <th>Usuário / Participantes</th>
        <th>Ação / Conversa</th>
        <th>Arquivo Anexo</th>
        <th>IP</th>
        <th>Detalhes / User-Agent</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($events as $ev):
        [$badgeLabel, $badgeColor, $badgeBg] = comm_type_badge($ev['comm_type']);
      ?>
      <tr>
        <td style="white-space:nowrap;"><?= e($ev['created_at']) ?></td>
        <td><span class="audit-badge" style="color:<?= $badgeColor ?>;background:<?= $badgeBg ?>;"><?= e($badgeLabel) ?></span></td>
        <td>
          <strong><?= e($ev['who']) ?></strong>
          <?php if ($ev['who_sub'] !== ''): ?><div class="muted"><?= e($ev['who_sub']) ?></div><?php endif; ?>
        </td>
        <td>
          <strong><?= e($ev['title']) ?></strong>
          <?php if ($ev['message'] !== ''): ?><div class="audit-msg"><?= e($ev['message']) ?></div><?php endif; ?>
        </td>
        <td>
          <?php if ($ev['file_name'] !== ''): ?>
            <a class="audit-file-link" href="<?= e($ev['file_url']) ?>">📎 <?= e($ev['file_name']) ?><?= $ev['file_size'] > 0 ? ' (' . e(audit_format_bytes($ev['file_size'])) . ')' : '' ?></a>
          <?php else: ?>
            <span class="muted">-</span>
          <?php endif; ?>
        </td>
        <td style="white-space:nowrap;"><?= e($ev['ip']) ?></td>
        <td>
          <?php if ($ev['details'] !== '-'): ?><pre><?= e($ev['details']) ?></pre><?php endif; ?>
          <?php if ($ev['ua'] !== '-'): ?><div class="muted"><?= e($ev['ua']) ?></div><?php endif; ?>
          <?php if ($ev['details'] === '-' && $ev['ua'] === '-'): ?><span class="muted">-</span><?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$events): ?><tr><td colspan="7">Nenhum registro encontrado.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php admin_layout_end(); ?>
