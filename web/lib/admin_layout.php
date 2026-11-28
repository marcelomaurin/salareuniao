<?php
/**
 * Layout padrão das telas de administração (barra superior, menu e tema).
 * Uso: admin_layout_start('Título', 'admin_x.php', $admin, 'Subtítulo', ['admin.php' => '← Voltar']);
 *      ... conteúdo ...
 *      admin_layout_end();
 */

function admin_layout_menu(): array {
    $portal = is_file(dirname(__DIR__) . '/portal.php') ? 'portal.php' : '';
    return [
        'Administração' => [
            'admin_users.php'    => ['👥', 'Usuários Cadastrados', 'Gerenciamento de contas e perfis'],
            'admin_portals.php'  => ['🏢', 'Portais', 'Criar portais e vincular usuários'],
            'admin.php'          => ['📊', 'Painel WebRTC & Salas', 'Telemetria ao vivo e monitoramento'],
            'admin_devices.php'  => ['📟', 'Dispositivos & Terminais', 'Controladores de sala ESP32'],
            'admin_firmware.php' => ['💾', 'Firmware ESP32', 'Publicação e ativação de releases'],
            'admin_audit.php'    => ['📜', 'Auditoria do Sistema', 'Logs de segurança e eventos'],
            'admin_system.php'   => ['⚙️', 'Configurações', 'Banco, e-mail, mídia, chat, sala e IA Doctor'],
            'admin_tests.php'    => ['🧪', 'Testes', 'Banco, e-mail, IA Doctor, WebRTC, broadcast e chamada de teste'],
        ],
        'Uso' => [
            'index.php'                   => ['🎥', 'Videoconferência', 'Central de salas e reuniões'],
            'chat.php'                    => ['💬', 'Chat', 'Conversas diretas e assistente de IA'],
            ($portal ?: '#portal')        => ['🏠', 'Portal', $portal ? 'Espaço dos usuários: documentos, conversas e conferências' : 'Em breve: documentos, conversas e conferências'],
        ],
    ];
}

/** Lista plana href => [ícone, título, descrição] (para achar o título da página atual). */
function admin_layout_flat_menu(): array {
    $flat = [];
    foreach (admin_layout_menu() as $items) $flat += $items;
    return $flat;
}

/** Itens do dropdown "Administração", separados em seções. Usado por todas as telas admin. */
function admin_layout_dropdown_items(string $active): void {
    foreach (admin_layout_menu() as $section => $items): ?>
            <div class="sr-dropdown-header"><?= e($section) ?></div>
            <?php foreach ($items as $href => [$icon, $label, $desc]):
                $on = ($href === $active);
                $disabled = str_starts_with($href, '#'); ?>
            <a href="<?= $disabled ? 'javascript:void(0)' : e($href) ?>" class="sr-dropdown-item"<?= $on ? ' style="background: rgba(0, 210, 255, 0.1);"' : ($disabled ? ' style="opacity: .5; cursor: default;" aria-disabled="true"' : '') ?>>
              <span class="sr-dropdown-icon"><?= $icon ?></span>
              <div>
                <div class="sr-dropdown-title"<?= $on ? ' style="color: var(--primary);"' : '' ?>><?= e($label) ?></div>
                <div class="sr-dropdown-desc"><?= e($desc) ?></div>
              </div>
            </a>
            <?php endforeach;
    endforeach;
}

function admin_layout_start(string $title, string $active, array $user, string $subtitle = '', array $actions = [], string $badge = ''): void {
    $menu = admin_layout_flat_menu();
    if ($badge === '') $badge = $menu[$active][1] ?? 'Administração';
    ?>
<!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($title) ?> - <?= e(site_name()) ?></title>
  <link rel="stylesheet" href="assets/css/salareuniao.css?v=20260919_3">
  <style>
    .sr-nav-links { flex-wrap: wrap; max-width: 100%; display: flex; align-items: center; gap: 10px; }
    .sr-brand { max-width: 100%; flex-wrap: wrap; display: flex; align-items: center; gap: 12px; }
    .sr-brand-logo, .sr-user-avatar { flex-shrink: 0; }
    @media (max-width: 640px) {
      .sr-topbar { position: static; padding: 14px 12px; }
      .sr-nav-links { width: 100%; gap: 8px; }
      .sr-nav-links .sr-btn { flex: 1 1 120px; min-height: 44px; }
      .sr-user-pill { width: 100%; order: -1; }
      .sr-brand-badge { display: none; }
    }
    /* Conteúdo das telas administrativas no tema do sistema */
    .sr-admin-legacy h2 { font-size: 1.15rem; font-weight: 600; margin: 0 0 16px; }
    .sr-admin-legacy p { line-height: 1.6; }
    .sr-admin-legacy a:not(.sr-btn) { color: var(--primary); }
    .sr-admin-legacy .panel, .sr-admin-legacy .sr-panel, .sr-admin-legacy .card {
      background: var(--bg-card); border: 1px solid var(--border-glass);
      border-radius: var(--radius-md); padding: 20px; backdrop-filter: blur(12px);
    }
    .sr-admin-legacy .panel, .sr-admin-legacy .sr-panel { margin-bottom: 24px; overflow-x: auto; }
    .sr-admin-legacy .cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 16px; margin: 0 0 24px; }
    .sr-admin-legacy .card { color: var(--text-muted) !important; font-size: 0.85rem; }
    .sr-admin-legacy a.card:hover { border-color: var(--border-accent); }
    .sr-admin-legacy .card strong { display: block; font-size: 1.5rem; color: var(--text-main); margin: 6px 0 4px; }
    .sr-admin-legacy table { border-collapse: collapse; width: 100%; min-width: 900px; font-size: 0.9rem; }
    .sr-admin-legacy th, .sr-admin-legacy td { padding: 10px; border-bottom: 1px solid var(--border-glass); text-align: left; vertical-align: top; }
    .sr-admin-legacy th { color: var(--text-muted); font-weight: 600; font-size: 0.8rem; text-transform: uppercase; letter-spacing: .04em; background: rgba(255,255,255,0.03); }
    .sr-admin-legacy tbody tr:hover { background: rgba(255,255,255,0.03); }
    .sr-admin-legacy input:not([type=checkbox]):not([type=radio]):not([type=hidden]),
    .sr-admin-legacy select, .sr-admin-legacy textarea {
      background: rgba(15, 23, 42, 0.6); border: 1px solid var(--border-glass); border-radius: var(--radius-sm);
      color: var(--text-main); padding: 8px 12px; font-family: var(--font-body); font-size: 0.9rem; max-width: 100%;
    }
    .sr-admin-legacy input:focus, .sr-admin-legacy select:focus, .sr-admin-legacy textarea:focus {
      outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px rgba(0, 210, 255, 0.15);
    }
    .sr-admin-legacy select option { background: var(--bg-base); color: var(--text-main); }
    .sr-admin-legacy button:not(.sr-btn) {
      background: rgba(0, 210, 255, 0.12); color: var(--primary); border: 1px solid rgba(0, 210, 255, 0.3);
      border-radius: var(--radius-sm); padding: 8px 14px; font-weight: 600; font-size: 0.85rem; cursor: pointer;
      font-family: var(--font-body); transition: all .2s ease;
    }
    .sr-admin-legacy button:not(.sr-btn):hover { background: rgba(0, 210, 255, 0.22); }
    .sr-admin-legacy label { font-size: 0.85rem; color: var(--text-muted); }
    .sr-admin-legacy pre { margin: 0; white-space: pre-wrap; word-break: break-word; font-size: 0.78rem; color: var(--text-muted); }
    .sr-admin-legacy code { font-size: 0.8rem; color: #93c5fd; word-break: break-all; }
    .sr-admin-legacy .muted { color: var(--text-dim); font-size: 0.8rem; }
    .sr-admin-legacy .ok, .sr-admin-legacy .err { padding: 12px 18px; border-radius: 10px; margin-bottom: 20px; }
    .sr-admin-legacy .ok { background: rgba(34, 197, 94, 0.15); border: 1px solid rgba(34, 197, 94, 0.3); color: #86efac; }
    .sr-admin-legacy .err { background: rgba(239, 68, 68, 0.15); border: 1px solid rgba(239, 68, 68, 0.3); color: #fca5a5; }
    .sr-admin-legacy .token { word-break: break-all; background: rgba(0,0,0,0.4); border: 1px solid var(--border-glass); color: #fff; padding: 12px; border-radius: 8px; font-family: monospace; }
    .sr-admin-legacy .online, .sr-admin-legacy td.active, .sr-admin-legacy .status-acked { color: #6ee7b7; font-weight: 700; }
    .sr-admin-legacy .offline, .sr-admin-legacy .oldfw, .sr-admin-legacy .status-failed { color: #fca5a5; font-weight: 700; }
    .sr-admin-legacy .fwok { color: #6ee7b7; }
    .sr-admin-legacy .status-pending { color: #fcd34d; }
    .sr-admin-legacy .status-delivered { color: #93c5fd; }
    .sr-admin-legacy form.inline { display: inline-flex; gap: 6px; align-items: center; flex-wrap: wrap; }
    .sr-admin-legacy .filters { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; align-items: end; }
    .sr-admin-legacy .filters label input, .sr-admin-legacy .filters label select { display: block; width: 100%; margin-top: 6px; }
    .sr-admin-legacy .filters button { width: 100%; }
    .sr-admin-legacy .sr-check-row { display: grid; grid-template-columns: minmax(160px, 1fr) 110px 2fr; gap: 12px; align-items: center; padding: 10px 4px; border-bottom: 1px solid var(--border-glass); font-size: 0.92rem; }
    .sr-admin-legacy .sr-check-row:last-child { border-bottom: none; }
    .sr-admin-legacy .sr-check-val { color: var(--text-muted); word-break: break-all; }
    .sr-status-ok, .sr-status-bad { display: inline-block; text-align: center; padding: 3px 10px; border-radius: var(--radius-full); font-size: 0.75rem; font-weight: 700; letter-spacing: .03em; }
    .sr-status-ok { background: rgba(16, 185, 129, 0.15); color: #6ee7b7; border: 1px solid rgba(16, 185, 129, 0.3); }
    .sr-status-bad { background: rgba(239, 68, 68, 0.15); color: #fca5a5; border: 1px solid rgba(239, 68, 68, 0.3); }
    .sr-admin-legacy .sr-hint { color: var(--text-dim); font-size: 0.82rem; margin-top: 6px; }
    .sr-admin-legacy .sr-field { margin-bottom: 18px; max-width: 560px; }
    .sr-admin-legacy .sr-field > label.sr-label { display: block; font-weight: 600; color: var(--text-main); margin-bottom: 6px; font-size: 0.9rem; }
    .sr-admin-legacy .sr-field input[type=number] { width: 160px; }
    .sr-admin-legacy .sr-field input[type=text], .sr-admin-legacy .sr-field input[type=url] { width: 100%; }
    .sr-admin-legacy .sr-switch { display: inline-flex; align-items: center; gap: 10px; color: var(--text-main); font-size: 0.9rem; cursor: pointer; }
    .sr-admin-legacy .sr-switch input { width: 18px; height: 18px; accent-color: var(--primary); }
    .sr-form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 4px 16px; }
    .sr-form-grid .sr-field { max-width: none; }
    .sr-admin-legacy .sr-form-grid .sr-field input, .sr-admin-legacy .sr-form-grid .sr-field select { width: 100%; box-sizing: border-box; }
    .sr-settings { display: grid; grid-template-columns: 250px 1fr; gap: 24px; align-items: start; }
    .sr-type-nav { position: sticky; top: 90px; }
    .sr-type-group { font-size: 0.72rem; text-transform: uppercase; letter-spacing: .08em; color: var(--text-dim); margin: 14px 8px 6px; font-weight: 700; }
    .sr-type-group:first-child { margin-top: 0; }
    .sr-type-link { display: flex; align-items: center; gap: 10px; padding: 10px 12px; border-radius: var(--radius-sm); color: var(--text-muted) !important; text-decoration: none; font-size: 0.92rem; border: 1px solid transparent; }
    .sr-type-link:hover { background: rgba(255,255,255,0.04); color: var(--text-main) !important; }
    .sr-type-link.on { background: rgba(0, 210, 255, 0.1); border-color: rgba(0, 210, 255, 0.3); color: var(--primary) !important; font-weight: 600; }
    .sr-type-select { display: none; width: 100%; margin-bottom: 16px; }
    @media (max-width: 860px) {
      .sr-settings { grid-template-columns: 1fr; }
      .sr-type-nav .panel { display: none; }
      .sr-type-select { display: block; }
      .sr-admin-legacy .sr-check-row { grid-template-columns: 1fr auto; }
      .sr-admin-legacy .sr-check-val { grid-column: 1 / -1; }
    }
  </style>
<?= site_head_tags() ?></head>
<body class="sr-body">
  <header class="sr-topbar">
    <div class="sr-topbar-inner">
      <div class="sr-brand">
        <?= site_logo_html() ?>
        <div>
          <div class="sr-brand-title"><?= e(site_brand()) ?> <span style="font-weight: 400; color: var(--primary);">Administração</span></div>
        </div>
        <span class="sr-brand-badge" style="background: rgba(0, 210, 255, 0.15); color: var(--primary); border: 1px solid rgba(0, 210, 255, 0.3);"><?= e($badge) ?></span>
      </div>

      <div class="sr-nav-links">
        <a href="<?= e(function_exists('portal_url') ? portal_url() : '../') ?>" class="sr-btn sr-btn-secondary sr-btn-sm">&larr; Portal Principal</a>
        <a href="index.php" class="sr-btn sr-btn-secondary sr-btn-sm">Central de Salas</a>
        <div class="sr-dropdown" id="adminDropdownContainer">
          <button type="button" class="sr-btn sr-btn-secondary sr-btn-sm" onclick="toggleAdminDropdown(event)">
            ⚙️ Administração <span style="font-size: 0.72rem; margin-left: 3px;">▼</span>
          </button>
          <div class="sr-dropdown-menu" id="adminDropdownMenu">
            <?php admin_layout_dropdown_items($active); ?>
          </div>
        </div>
        <div class="sr-user-pill">
          <div class="sr-user-avatar"><?= e(strtoupper(substr((string)($user['name'] ?? 'A'), 0, 1))) ?></div>
          <span><?= e((string)($user['name'] ?? 'Admin')) ?> (Admin)</span>
        </div>
        <a href="logout.php" class="sr-btn sr-btn-danger sr-btn-sm">Sair</a>
      </div>
    </div>
  </header>

  <main class="sr-container sr-admin-legacy" style="padding-top: 24px; padding-bottom: 60px;">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; flex-wrap: wrap; gap: 12px;">
      <div>
        <h1 style="font-size: 1.6rem; font-weight: 700; margin-bottom: 4px;"><?= e($title) ?></h1>
        <?php if ($subtitle !== ''): ?><p style="color: var(--text-muted); font-size: 0.9rem;"><?= e($subtitle) ?></p><?php endif; ?>
      </div>
      <?php if ($actions): ?>
      <div style="display: flex; gap: 10px; flex-wrap: wrap;">
        <?php foreach ($actions as $href => $label): ?>
          <a href="<?= e($href) ?>" class="sr-btn sr-btn-secondary"><?= e($label) ?></a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
<?php
}

function admin_layout_end(): void {
    ?>
  </main>
  <script>
    function toggleAdminDropdown(e) {
      e.stopPropagation();
      const dropdown = document.getElementById('adminDropdownContainer');
      if (dropdown) dropdown.classList.toggle('active');
    }
    document.addEventListener('click', function(e) {
      const dropdown = document.getElementById('adminDropdownContainer');
      if (dropdown && !dropdown.contains(e.target)) dropdown.classList.remove('active');
    });
  </script>
</body>
</html>
<?php
}
