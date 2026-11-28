<?php
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/room_access.php';
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

$user = current_user();
if (!$user) {
    header('Location: login.php');
    exit;
}

// Ação de Criar Reunião Instantânea
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'quick_meeting') {
    verify_csrf();
    $name = 'Reunião Instantânea - ' . date('d/m H:i');
    $joinToken = bin2hex(random_bytes(32));
    $st = $pdo->prepare("INSERT INTO rooms (owner_user_id, name, description, status, starts_at, join_token) VALUES (?, ?, 'Reunião rápida criada diretamente pelo painel', 'open', NOW(), ?)");
    $st->execute([$user['id'], $name, $joinToken]);
    $roomId = (int)$pdo->lastInsertId();

    $token = bin2hex(random_bytes(24));
    $participantKey = bin2hex(random_bytes(32));
    $st = $pdo->prepare("INSERT INTO room_invites (room_id, email, display_name, token, participant_key, status, approved_at) VALUES (?, ?, ?, ?, ?, 'approved', NOW())");
    $st->execute([$roomId, $user['email'], $user['name'], $token, $participantKey]);

    audit_log('room.quick_create', 'room', $roomId, ['name' => $name]);
    header('Location: room.php?token=' . urlencode($token));
    exit;
}

// Ação de Excluir Sala de Reunião
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_room') {
    $token = $_POST['csrf'] ?? null;
    if (!check_csrf($token)) {
        header('Location: index.php?err=' . urlencode('Sua sessão expirou ou token inválido. Por favor, tente novamente.'));
        exit;
    }

    $delRoomId = (int)($_POST['room_id'] ?? 0);
    if ($delRoomId <= 0) {
        header('Location: index.php?err=' . urlencode('Identificador da sala inválido.'));
        exit;
    }

    try {
        // Busca a sala para validar existência e permissão
        $stCheck = $pdo->prepare("SELECT id, name, owner_user_id FROM rooms WHERE id = ? LIMIT 1");
        $stCheck->execute([$delRoomId]);
        $roomToDelete = $stCheck->fetch();

        if (!$roomToDelete) {
            header('Location: index.php?err=' . urlencode('A sala de reunião selecionada não foi encontrada.'));
            exit;
        }

        $isAdmin = (!empty($user['role']) && $user['role'] === 'admin');
        $isOwner = ((int)$roomToDelete['owner_user_id'] === (int)$user['id']);

        if (!$isAdmin && !$isOwner) {
            header('Location: index.php?err=' . urlencode('Você não tem permissão para excluir esta sala de reunião.'));
            exit;
        }

        // Exclusão em cascata segura de todos os vínculos da sala
        try {
            $pdo->beginTransaction();

            $pdo->prepare("DELETE FROM room_presence WHERE room_id = ?")->execute([$delRoomId]);
            $pdo->prepare("DELETE FROM signaling_messages WHERE room_id = ?")->execute([$delRoomId]);

            try {
                $pdo->prepare("DELETE FROM room_messages WHERE room_id = ?")->execute([$delRoomId]);
            } catch (Throwable $e) {}

            try {
                $pdo->prepare("DELETE FROM room_attendance WHERE room_id = ?")->execute([$delRoomId]);
            } catch (Throwable $e) {}

            $pdo->prepare("DELETE FROM room_invites WHERE room_id = ?")->execute([$delRoomId]);

            try {
                $pdo->prepare("UPDATE devices SET room_id = NULL WHERE room_id = ?")->execute([$delRoomId]);
            } catch (Throwable $e) {}

            $stDel = $pdo->prepare("DELETE FROM rooms WHERE id = ?");
            $stDel->execute([$delRoomId]);

            $pdo->commit();
        } catch (Throwable $eCascade) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            // Fallback caso restrições de Foreign Key rígidas estejam presentes no banco
            $pdo->exec("SET FOREIGN_KEY_CHECKS=0");
            $pdo->prepare("DELETE FROM room_presence WHERE room_id = ?")->execute([$delRoomId]);
            $pdo->prepare("DELETE FROM signaling_messages WHERE room_id = ?")->execute([$delRoomId]);
            try { $pdo->prepare("DELETE FROM room_admins WHERE room_id = ?")->execute([$delRoomId]); } catch (Throwable $e) {}
            try { $pdo->prepare("DELETE FROM room_files WHERE room_id = ?")->execute([$delRoomId]); } catch (Throwable $e) {}
            try { $pdo->prepare("DELETE FROM room_messages WHERE room_id = ?")->execute([$delRoomId]); } catch (Throwable $e) {}
            try { $pdo->prepare("DELETE FROM room_attendance WHERE room_id = ?")->execute([$delRoomId]); } catch (Throwable $e) {}
            $pdo->prepare("DELETE FROM room_invites WHERE room_id = ?")->execute([$delRoomId]);
            try { $pdo->prepare("UPDATE devices SET room_id = NULL WHERE room_id = ?")->execute([$delRoomId]); } catch (Throwable $e) {}
            $pdo->prepare("DELETE FROM rooms WHERE id = ?")->execute([$delRoomId]);
            $pdo->exec("SET FOREIGN_KEY_CHECKS=1");
        }

        audit_log('room.delete', 'room', $delRoomId, ['name' => $roomToDelete['name']]);
        header('Location: index.php?msg=deleted');
        exit;

    } catch (Throwable $e) {
        try { $pdo->exec("SET FOREIGN_KEY_CHECKS=1"); } catch (Throwable $eRest) {}
        error_log('Erro ao excluir sala ' . $delRoomId . ': ' . $e->getMessage());
        header('Location: index.php?err=' . urlencode('Não foi possível excluir a sala: ' . $e->getMessage()));
        exit;
    }
}

// Limpa todos os arquivos vinculados a uma sala de reunião no storage e banco
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'clear_room_files') {
    verify_csrf();
    $targetRoomId = (int)($_POST['room_id'] ?? 0);

    try {
        if ($targetRoomId <= 0) {
            throw new RuntimeException('ID de sala inválido.');
        }

        $stCheck = $pdo->prepare("SELECT id, name, owner_user_id FROM rooms WHERE id = ? LIMIT 1");
        $stCheck->execute([$targetRoomId]);
        $targetRoom = $stCheck->fetch();

        if (!$targetRoom) {
            header('Location: index.php?err=' . urlencode('A sala de reunião selecionada não foi encontrada.'));
            exit;
        }

        // Permissão: administrador do sistema, proprietário da sala ou administrador da sala
        $isAdmin = (!empty($user['role']) && $user['role'] === 'admin');
        $isOwner = ((int)$targetRoom['owner_user_id'] === (int)$user['id']);
        $isRoomAdm = is_room_admin($pdo, $user, $targetRoomId, (int)$targetRoom['owner_user_id']);

        if (!$isAdmin && !$isOwner && !$isRoomAdm) {
            header('Location: index.php?err=' . urlencode('Você não tem permissão para limpar os arquivos desta sala.'));
            exit;
        }

        // 1. Apaga os arquivos físicos armazenados na subpasta dinâmica storage/<room_id>/
        $roomStorageDir = get_room_storage_dir($targetRoomId);
        $deletedCount = 0;
        if (is_dir($roomStorageDir)) {
            $files = glob($roomStorageDir . '/*');
            if ($files) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                        $deletedCount++;
                    }
                }
            }
        }

        // 2. Remove registros da tabela room_files
        try {
            $pdo->prepare("DELETE FROM room_files WHERE room_id = ?")->execute([$targetRoomId]);
        } catch (Throwable $e) {}

        // 3. Remove TODAS as conversas e mensagens do chat desta sala
        try {
            $pdo->prepare("DELETE FROM room_messages WHERE room_id = ?")->execute([$targetRoomId]);
        } catch (Throwable $e) {}

        audit_log('room.clear_files', 'room', $targetRoomId, [
            'name' => $targetRoom['name'],
            'deleted_files_count' => $deletedCount
        ]);

        header('Location: index.php?msg=cleared');
        exit;

    } catch (Throwable $e) {
        error_log('Erro ao limpar arquivos da sala ' . $targetRoomId . ': ' . $e->getMessage());
        header('Location: index.php?err=' . urlencode('Não foi possível limpar os arquivos da sala: ' . $e->getMessage()));
        exit;
    }
}

// Busca salas do usuário (compatível com schema sem coluna role em room_invites)
try {
    $ago20s = db_ago_expr($pdo, 20, 'SECOND');
    $st = $pdo->prepare("
        SELECT r.*,
         (SELECT COUNT(*) FROM room_invites i WHERE i.room_id=r.id) invited,
         (SELECT COUNT(*) FROM room_presence p WHERE p.room_id=r.id AND p.last_seen_at>=$ago20s) online,
         (SELECT token FROM room_invites i WHERE i.room_id=r.id AND i.status='approved' AND i.email=? ORDER BY i.id ASC LIMIT 1) host_token
        FROM rooms r
        WHERE r.owner_user_id=? OR EXISTS (SELECT 1 FROM room_admins ra WHERE ra.room_id=r.id AND ra.user_id=?)
        ORDER BY CASE WHEN r.status='open' THEN 1 WHEN r.status='scheduled' THEN 2 ELSE 3 END, COALESCE(r.starts_at, r.created_at) DESC
    ");
    $st->execute([$user['email'], $user['id'], $user['id']]);
    $rooms = $st->fetchAll();

    $stats = $pdo->prepare("
        SELECT
         COUNT(*) total_rooms,
         SUM(CASE WHEN status='open' THEN 1 ELSE 0 END) open_rooms,
         SUM(CASE WHEN status='scheduled' THEN 1 ELSE 0 END) scheduled_rooms
        FROM rooms WHERE owner_user_id=? OR EXISTS (SELECT 1 FROM room_admins ra WHERE ra.room_id=rooms.id AND ra.user_id=?)
    ");
    $stats->execute([$user['id'], $user['id']]);
    $my = $stats->fetch();

    // Determina a URL base completa com protocolo e domínio para links de convite
    $rawBaseUrl = (string)($config['app']['base_url'] ?? '/salareuniao');
    if (str_starts_with($rawBaseUrl, 'http://') || str_starts_with($rawBaseUrl, 'https://')) {
        $fullBaseUrl = rtrim($rawBaseUrl, '/');
    } else {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'https';
        $host = !empty($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'maurinsoft.com.br';
        $fullBaseUrl = $scheme . '://' . $host . '/' . ltrim($rawBaseUrl, '/');
    }
    $fullBaseUrl = rtrim($fullBaseUrl, '/');
} catch (Throwable $e) {
    http_response_code(500);
    die('<div style="font-family: sans-serif; padding: 30px; background: #0b1120; color: #f1f5f9; min-height: 100vh;">'
        . '<h2 style="color: #ef4444;">Erro ao carregar salas de reunião</h2>'
        . '<p style="color: #94a3b8;">Ocorreu uma falha na consulta ao banco de dados:</p>'
        . '<pre style="background: #1e293b; padding: 15px; border-radius: 8px; color: #fca5a5;">' . htmlspecialchars($e->getMessage()) . '</pre>'
        . '<p><a href="' . e(portal_url()) . '" style="color: #38bdf8;">&larr; Voltar ao Portal</a></p>'
        . '</div>');
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Central de Videoconferências - <?= e(site_name()) ?></title>
  <link rel="stylesheet" href="assets/css/salareuniao.css?v=20260919_3">
  <style>
    .sr-rooms-grid {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(min(100%, 360px), 1fr));
      gap: 20px;
      margin-top: 20px;
    }
    .sr-room-card {
      background: var(--bg-card);
      border: 1px solid var(--border-glass);
      border-radius: var(--radius-md);
      padding: 22px;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      gap: 16px;
      transition: all 0.25s ease;
      position: relative;
    }
    .sr-room-card:hover {
      border-color: rgba(0, 210, 255, 0.4);
      transform: translateY(-2px);
      box-shadow: 0 12px 30px rgba(0, 0, 0, 0.4);
    }
    .sr-room-header {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      gap: 12px;
    }
    .sr-room-title {
      font-size: 1.15rem;
      font-weight: 700;
      color: #fff;
    }
    .sr-room-meta {
      display: flex;
      flex-wrap: wrap;
      gap: 12px;
      font-size: 0.82rem;
      color: var(--text-muted);
      margin-top: 8px;
    }
    .sr-room-actions {
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
      padding-top: 14px;
      border-top: 1px solid var(--border-glass);
    }
    .sr-room-actions form {
      display: inline-flex;
      margin: 0;
    }
    .sr-hero {
      background: linear-gradient(135deg, rgba(13, 20, 36, 0.95), rgba(7, 11, 20, 0.95));
      border: 1px solid var(--border-glass);
      border-radius: var(--radius-lg);
      padding: 32px 28px;
      margin-bottom: 28px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 24px;
      flex-wrap: wrap;
    }
    .sr-hero-actions {
      display: flex;
      gap: 12px;
      flex-wrap: wrap;
    }

    .sr-room-card, .sr-room-header > *, .sr-hero > *, .sr-brand > *, .sr-user-pill { min-width: 0; }
    .sr-room-card, .sr-brand-title, .sr-user-pill { overflow-wrap: anywhere; }
    .sr-room-header { flex-wrap: wrap; }
    .sr-nav-links { flex-wrap: wrap; max-width: 100%; }
    .sr-brand { max-width: 100%; flex-wrap: wrap; }
    .sr-brand-logo, .sr-user-avatar { flex-shrink: 0; }
    .sr-section-heading { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 12px; }
    .sr-section-heading h2 { flex: 1 1 240px; }
    .sr-btn { white-space: normal; text-align: center; max-width: 100%; }
    @media (max-width: 640px) {
      .sr-topbar { position: static; padding: 14px 12px; }
      .sr-container { padding: 20px 12px; }
      .sr-nav-links { width: 100%; gap: 8px; }
      .sr-nav-links .sr-btn { flex: 1 1 120px; min-height: 44px; }
      .sr-user-pill { width: 100%; order: -1; }
      .sr-brand-badge { display: none; }
      .sr-brand-title { font-size: 1.1rem; }
      .sr-hero { padding: 22px 16px; gap: 20px; }
      .sr-hero h1 { font-size: 1.5rem !important; }
      .sr-hero-actions, .sr-hero-actions form, .sr-hero-actions .sr-btn { width: 100%; }
      .sr-hero-actions .sr-btn { min-height: 48px; }
      .sr-stats-grid { grid-template-columns: 1fr; gap: 10px; }
      .sr-stat-card { padding: 14px 18px; }
      .sr-room-card { padding: 18px 14px; }
      .sr-room-actions .sr-btn { flex: 1 1 120px !important; min-height: 44px; }
      .sr-room-actions form { flex: 1 1 120px; }
      .sr-room-actions form .sr-btn { width: 100%; }
      .sr-section-heading h2 { font-size: 1.25rem; }
      #sr-toast { max-width: calc(100% - 24px); white-space: normal; text-align: center; }
    }
  </style>
<?= site_head_tags() ?></head>
<body>

  <!-- Topbar -->
  <header class="sr-topbar">
    <div class="sr-topbar-inner">
      <div class="sr-brand">
        <?= site_logo_html() ?>
        <div>
          <div class="sr-brand-title"><?= e(site_brand()) ?> <span style="font-weight: 400; color: var(--primary);"><?= e(site_product()) ?></span></div>
        </div>
        <span class="sr-brand-badge">WebRTC Pro</span>
      </div>

      <div class="sr-nav-links">
        <a href="<?= e(portal_url()) ?>" class="sr-btn sr-btn-secondary sr-btn-sm">&larr; Portal Principal</a>
        <?php if (!empty($user['role']) && $user['role'] === 'admin'): ?>
          <div class="sr-dropdown" id="adminDropdownContainer">
            <button type="button" class="sr-btn sr-btn-secondary sr-btn-sm" id="adminDropdownBtn" onclick="toggleAdminDropdown(event)">
              ⚙️ Administração <span style="font-size: 0.72rem; margin-left: 3px;">▼</span>
            </button>
            <div class="sr-dropdown-menu" id="adminDropdownMenu">
              <?php require_once __DIR__ . '/lib/admin_layout.php'; admin_layout_dropdown_items('index.php'); ?>
            </div>
          </div>
        <?php endif; ?>
        <div class="sr-user-pill">
          <div class="sr-user-avatar"><?=strtoupper(substr($user['name'], 0, 1))?></div>
          <span><?=e($user['name'])?></span>
        </div>
        <a href="logout.php" class="sr-btn sr-btn-danger sr-btn-sm">Sair</a>
      </div>
    </div>
  </header>

  <!-- Container -->
  <main class="sr-container">

    <?php if (($_GET['msg'] ?? '') === 'deleted'): ?>
      <div style="margin-bottom: 20px; background: rgba(34, 197, 94, 0.15); border: 1px solid rgba(34, 197, 94, 0.3); color: #86efac; padding: 12px 18px; border-radius: 10px; font-size: 0.95rem; display: flex; align-items: center; gap: 8px;">
        <span>🗑️</span> Sala de reunião excluída com sucesso.
      </div>
    <?php endif; ?>

    <?php if (($_GET['msg'] ?? '') === 'cleared'): ?>
      <div style="margin-bottom: 20px; background: rgba(34, 197, 94, 0.15); border: 1px solid rgba(34, 197, 94, 0.3); color: #86efac; padding: 12px 18px; border-radius: 10px; font-size: 0.95rem; display: flex; align-items: center; gap: 8px;">
        <span>🧹</span> A sala foi limpa com sucesso: todos os arquivos e conversas do chat foram excluídos.
      </div>
    <?php endif; ?>

    <?php if (!empty($_GET['err'])): ?>
      <div style="margin-bottom: 20px; background: rgba(239, 68, 68, 0.15); border: 1px solid rgba(239, 68, 68, 0.3); color: #fca5a5; padding: 12px 18px; border-radius: 10px; font-size: 0.95rem; display: flex; align-items: center; gap: 8px;">
        <span>⚠️</span> <?=e($_GET['err'])?>
      </div>
    <?php endif; ?>

    <?php
    // Início do site: atalhos para as áreas (Videoconferência, Portal, Chat, Administração)
    $hubPortals = null; $hubUnread = null;
    try { $hq = $pdo->prepare('SELECT COUNT(*) FROM portal_members m JOIN portals p ON p.id = m.portal_id WHERE m.user_id = ? AND p.active = 1'); $hq->execute([(int)$user['id']]); $hubPortals = (int)$hq->fetchColumn(); } catch (Throwable $e) {}
    try { $hq = $pdo->prepare('SELECT COUNT(*) FROM direct_messages WHERE recipient_id = ? AND read_at IS NULL'); $hq->execute([(int)$user['id']]); $hubUnread = (int)$hq->fetchColumn(); } catch (Throwable $e) {}
    $hubIsAdmin = ($user['role'] ?? '') === 'admin';
    ?>
    <style>
      .sr-hub-title { font-size: 1.5rem; font-weight: 700; margin-bottom: 4px; }
      .sr-hub { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 16px; margin: 16px 0 32px; }
      .sr-hub-card { display: flex; flex-direction: column; gap: 6px; padding: 22px; border-radius: var(--radius-md); background: var(--bg-card); border: 1px solid var(--border-glass); color: var(--text-main); text-decoration: none; transition: transform .15s ease, border-color .15s ease, box-shadow .15s ease; backdrop-filter: blur(12px); }
      .sr-hub-card:hover { transform: translateY(-2px); border-color: var(--border-accent); box-shadow: var(--shadow-glow); }
      .sr-hub-icon { font-size: 1.9rem; line-height: 1; margin-bottom: 6px; }
      .sr-hub-name { font-size: 1.1rem; font-weight: 700; }
      .sr-hub-desc { color: var(--text-muted); font-size: .86rem; line-height: 1.5; }
      .sr-hub-meta { margin-top: auto; padding-top: 10px; color: var(--primary); font-size: .8rem; font-weight: 600; }
    </style>
    <section aria-label="Áreas do site">
      <div class="sr-hub-title">Olá, <?= e(explode(' ', trim((string)$user['name']))[0] ?: (string)$user['name']) ?> 👋</div>
      <p style="color: var(--text-muted);">Escolha por onde começar.</p>
      <div class="sr-hub">
        <a class="sr-hub-card" href="#videoconferencia">
          <span class="sr-hub-icon">🎥</span><span class="sr-hub-name">Videoconferência</span>
          <span class="sr-hub-desc">Inicie uma reunião agora, agende ou entre nas suas salas.</span>
          <span class="sr-hub-meta">Minhas salas ↓</span>
        </a>
        <a class="sr-hub-card" href="portal.php">
          <span class="sr-hub-icon">🏢</span><span class="sr-hub-name">Portal</span>
          <span class="sr-hub-desc">Espaços de trabalho com documentos, notícias, conversas e conferências.</span>
          <span class="sr-hub-meta"><?= $hubPortals === null ? 'Abrir' : ($hubPortals === 1 ? '1 portal' : $hubPortals . ' portais') ?> →</span>
        </a>
        <a class="sr-hub-card" href="chat.php">
          <span class="sr-hub-icon">💬</span><span class="sr-hub-name">Chat</span>
          <span class="sr-hub-desc">Conversas diretas com colegas e com o assistente de IA.</span>
          <span class="sr-hub-meta"><?= $hubUnread ? $hubUnread . ' não lida(s)' : 'Abrir' ?> →</span>
        </a>
        <?php if ($hubIsAdmin): ?>
        <a class="sr-hub-card" href="admin.php">
          <span class="sr-hub-icon">⚙️</span><span class="sr-hub-name">Administração</span>
          <span class="sr-hub-desc">Usuários, portais, dispositivos, configurações e testes.</span>
          <span class="sr-hub-meta">Painel →</span>
        </a>
        <?php endif; ?>
      </div>
    </section>

    <!-- Hero Banner -->
    <section class="sr-hero" id="videoconferencia" style="scroll-margin-top: 90px;">
      <div>
        <h1 style="font-size: 1.85rem; margin-bottom: 8px;">Videoconferências Criptografadas em Tempo Real</h1>
        <p style="color: var(--text-muted); max-width: 650px;">
          Crie uma reunião e compartilhe o convite. O convidado não precisa de conta: informa o nome e aguarda sua autorização na sala de espera.
        </p>
      </div>
      <div class="sr-hero-actions">
        <form method="post" style="display: inline;">
          <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
          <input type="hidden" name="action" value="quick_meeting">
          <button type="submit" class="sr-btn sr-btn-primary sr-btn-lg">
            <span style="font-size: 1.2rem;">⚡</span> Iniciar Reunião Imediata
          </button>
        </form>
        <a href="room_create.php" class="sr-btn sr-btn-secondary sr-btn-lg">
          <span>📅</span> Agendar Reunião
        </a>
      </div>
    </section>

    <!-- KPI Stats Cards -->
    <section class="sr-stats-grid">
      <div class="sr-stat-card">
        <div class="sr-stat-label">Minhas Salas Criadas</div>
        <div class="sr-stat-value"><?=(int)($my['total_rooms'] ?? 0)?></div>
      </div>
      <div class="sr-stat-card">
        <div class="sr-stat-label">Abertas Agora</div>
        <div class="sr-stat-value" style="color: var(--accent-green);">
          <?=(int)($my['open_rooms'] ?? 0)?>
        </div>
      </div>
      <div class="sr-stat-card">
        <div class="sr-stat-label">Reuniões Agendadas</div>
        <div class="sr-stat-value" style="color: var(--accent-amber);">
          <?=(int)($my['scheduled_rooms'] ?? 0)?>
        </div>
      </div>
    </section>

    <!-- Rooms List Section -->
    <section>
      <div class="sr-section-heading">
        <h2>Suas Salas de Videoconferência</h2>
        <a href="room_create.php" class="sr-btn sr-btn-primary sr-btn-sm">+ Nova Sala</a>
      </div>

      <?php if (empty($rooms)): ?>
        <div class="sr-card" style="text-align: center; padding: 48px 24px;">
          <div style="font-size: 3rem; margin-bottom: 16px;">🎙️</div>
          <h3 style="margin-bottom: 8px;">Você ainda não possui salas criadas</h3>
          <p style="color: var(--text-muted); margin-bottom: 24px;">
            Inicie uma reunião agora mesmo ou agende uma videoconferência com seus clientes e parceiros.
          </p>
          <form method="post" style="display: inline;">
            <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
            <input type="hidden" name="action" value="quick_meeting">
            <button type="submit" class="sr-btn sr-btn-primary">Iniciar Primeira Reunião</button>
          </form>
        </div>
      <?php else: ?>
        <div class="sr-rooms-grid">
          <?php foreach ($rooms as $r): ?>
            <?php
              $isOpen = ($r['status'] === 'open');
              $isScheduled = ($r['status'] === 'scheduled');
              $badgeClass = $isOpen ? 'sr-badge-open' : ($isScheduled ? 'sr-badge-scheduled' : 'sr-badge-closed');
              $statusLabel = $isOpen ? 'Aberta Agora' : ($isScheduled ? 'Agendada' : 'Encerrada');
              $hostToken = $r['host_token'] ?? '';
              $enterUrl = $hostToken ? 'room.php?token=' . urlencode($hostToken) : 'room_manage.php?id=' . (int)$r['id'];
              $roomToken = !empty($r['join_token']) ? $r['join_token'] : '';
              if ($roomToken === '') {
                  $roomToken = bin2hex(random_bytes(32));
                  $pdo->prepare("UPDATE rooms SET join_token = ? WHERE id = ?")->execute([$roomToken, $r['id']]);
              }
              $inviteLink = $fullBaseUrl . '/join.php?room_token=' . urlencode($roomToken);
            ?>
            <div class="sr-room-card">
              <div>
                <div class="sr-room-header">
                  <div class="sr-room-title"><?=e($r['name'])?></div>
                  <span class="sr-badge <?=$badgeClass?>">
                    <?php if ($isOpen): ?><span class="sr-pulse-dot"></span><?php endif; ?>
                    <?=$statusLabel?>
                  </span>
                </div>

                <?php if (!empty($r['description'])): ?>
                  <p style="font-size: 0.88rem; color: var(--text-muted); margin-top: 8px;">
                    <?=e($r['description'])?>
                  </p>
                <?php endif; ?>

                <div class="sr-room-meta">
                  <div>
                    📅 <?=!empty($r['starts_at']) ? date('d/m/Y H:i', strtotime($r['starts_at'])) : 'Sem data fixa'?>
                  </div>
                  <div>
                    👥 <strong><?=(int)$r['online']?></strong> online
                  </div>
                  <div>
                    ✉️ <strong><?=(int)$r['invited']?></strong> convidados
                  </div>
                </div>
              </div>

              <div class="sr-room-actions">
                <?php if ($isOpen && $hostToken): ?>
                  <a href="<?=e($enterUrl)?>" class="sr-btn sr-btn-primary sr-btn-sm" style="flex: 1;">
                    🚀 Entrar na Sala
                  </a>
                <?php else: ?>
                  <a href="room_manage.php?id=<?=(int)$r['id']?>" class="sr-btn sr-btn-success sr-btn-sm" style="flex: 1;">
                    ⚙️ Gerenciar / Abrir
                  </a>
                <?php endif; ?>

                <a href="room_manage.php?id=<?=(int)$r['id']?>" class="sr-btn sr-btn-secondary sr-btn-sm" title="Gerenciar convites e configurações">
                  Gerenciar
                </a>

                <?php if ($isOpen || $isScheduled): ?>
                  <button type="button" class="sr-btn sr-btn-secondary sr-btn-sm" data-invite-url="<?=e($inviteLink)?>" onclick="copyInvite(this.dataset.inviteUrl)" title="Copiar Link de Convite">
                    📋 Copiar convite
                  </button>
                  <a href="https://api.whatsapp.com/send?text=<?=urlencode('Convite para videoconferência ' . site_brand() . ' (' . $r['name'] . '): ' . $inviteLink)?>" target="_blank" class="sr-btn sr-btn-secondary sr-btn-sm" title="Enviar no WhatsApp">
                    💬 WhatsApp
                  </a>
                <?php endif; ?>

                <a href="room_history.php?id=<?=(int)$r['id']?>" class="sr-btn sr-btn-secondary sr-btn-sm" title="Histórico de presenças">
                  Histórico
                </a>

                <form method="post" style="display: inline-flex; margin: 0;" onsubmit="return confirm('Tem certeza que deseja excluir esta sala de reunião? Todos os convites, presenças e mensagens associados serão removidos.');">
                  <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
                  <input type="hidden" name="action" value="delete_room">
                  <input type="hidden" name="room_id" value="<?=(int)$r['id']?>">
                  <button type="submit" class="sr-btn sr-btn-danger sr-btn-sm" title="Excluir sala de reunião permanentemente">
                    🗑️ Excluir
                  </button>
                </form>

                <form method="post" style="display: inline-flex; margin: 0;" onsubmit="return confirm('Tem certeza que deseja limpar esta sala de reunião? Todos os arquivos e todas as conversas do chat serão excluídos permanentemente.');">
                  <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
                  <input type="hidden" name="action" value="clear_room_files">
                  <input type="hidden" name="room_id" value="<?=(int)$r['id']?>">
                  <button type="submit" class="sr-btn sr-btn-secondary sr-btn-sm" style="border-color: rgba(245, 158, 11, 0.4); color: #fcd34d;" title="Limpar todos os arquivos transferidos nesta sala">
                    🧹 Limpar Sala
                  </button>
                </form>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <?php
      $siteRooms = [];
      try { $siteRooms = room_list_site_rooms($pdo, $user); } catch (Throwable $e) { error_log('site rooms: ' . $e->getMessage()); }
    ?>
    <?php if ($siteRooms): ?>
    <section style="margin-top: 40px;">
      <div class="sr-section-heading">
        <h2>Salas do Site</h2>
        <span style="color: var(--text-muted); font-size: .85rem;">🌐 Pública: entre direto · 🔒 Privada: só com convite</span>
      </div>
      <div class="sr-rooms-grid">
        <?php foreach ($siteRooms as $sr):
          $srOpen = $sr['status'] === 'open';
          $srPublic = ($sr['visibility'] ?? 'private') === 'public';
        ?>
          <div class="sr-room-card">
            <div>
              <div class="sr-room-header">
                <div class="sr-room-title"><?=e($sr['name'])?></div>
                <span class="sr-badge <?=$srOpen ? 'sr-badge-open' : 'sr-badge-scheduled'?>">
                  <?php if ($srOpen): ?><span class="sr-pulse-dot"></span><?php endif; ?>
                  <?=$srOpen ? 'Aberta Agora' : 'Agendada'?>
                </span>
              </div>
              <?php if (!empty($sr['description'])): ?>
                <p style="font-size: 0.88rem; color: var(--text-muted); margin-top: 8px;"><?=e($sr['description'])?></p>
              <?php endif; ?>
              <div class="sr-room-meta">
                <div><?=$srPublic ? '🌐 Pública' : '🔒 Privada'?></div>
                <div>👤 <?=e($sr['owner_name'])?></div>
                <div>📅 <?=!empty($sr['starts_at']) ? date('d/m/Y H:i', strtotime($sr['starts_at'])) : 'Sem data fixa'?></div>
              </div>
            </div>
            <div class="sr-room-actions">
              <?php if (!$srOpen): ?>
                <span class="sr-btn sr-btn-secondary sr-btn-sm" style="flex: 1; opacity: .7; cursor: default;">⏳ Ainda não aberta</span>
              <?php elseif ($srPublic || !empty($sr['my_token'])): ?>
                <a href="room_enter.php?id=<?=(int)$sr['id']?>" class="sr-btn sr-btn-primary sr-btn-sm" style="flex: 1;">🚀 <?=$srPublic ? 'Entrar na Sala' : 'Entrar com meu convite'?></a>
              <?php else: ?>
                <span class="sr-btn sr-btn-secondary sr-btn-sm" style="flex: 1; opacity: .7; cursor: default;" title="Peça um convite ao organizador">🔒 Somente por convite</span>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

  </main>

  <!-- Toast Notification -->
  <div id="sr-toast">📋 Link de convite copiado com sucesso!</div>

  <script>
    function copyInvite(url) {
      let fullUrl = url;
      try {
        fullUrl = new URL(url, window.location.href).href;
      } catch (e) {
        fullUrl = window.location.origin + (url.startsWith('/') ? url : '/' + url);
      }
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(fullUrl).then(showToast);
      } else {
        const input = document.createElement('input');
        input.value = fullUrl;
        document.body.appendChild(input);
        input.select();
        document.execCommand('copy');
        document.body.removeChild(input);
        showToast();
      }
    }

    function showToast() {
      const toast = document.getElementById('sr-toast');
      toast.classList.add('show');
      setTimeout(() => toast.classList.remove('show'), 3000);
    }

    function toggleAdminDropdown(e) {
      e.stopPropagation();
      const dropdown = document.getElementById('adminDropdownContainer');
      if (dropdown) dropdown.classList.toggle('active');
    }

    document.addEventListener('click', function(e) {
      const dropdown = document.getElementById('adminDropdownContainer');
      if (dropdown && !dropdown.contains(e.target)) {
        dropdown.classList.remove('active');
      }
    });
  </script>
</body>
</html>
