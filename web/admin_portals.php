<?php
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/portal.php';
require_once __DIR__ . '/lib/admin_layout.php';
$admin = require_admin();
portal_ensure_schema($pdo);

$msg = '';
$error = '';
$selId = (int)($_GET['id'] ?? $_POST['portal_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'create') {
            $name = portal_clean_name((string)($_POST['name'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $visibility = (string)($_POST['visibility'] ?? 'private');
            $ownerId = (int)($_POST['owner_id'] ?? $admin['id']);
            if ($name === '') throw new RuntimeException('Informe o nome do portal.');
            $st = $pdo->prepare('SELECT id, name, email FROM users WHERE id = ? AND active = 1');
            $st->execute([$ownerId]);
            $owner = $st->fetch() ?: $admin;
            $site = portal_create_site($pdo, $owner, $name, $description, $visibility);
            $selId = (int)$site['id'];
            $msg = 'Portal "' . $name . '" criado. Agora vincule os usuários abaixo.';
        } elseif ($action === 'toggle') {
            $pdo->prepare('UPDATE portals SET active = CASE WHEN active = 1 THEN 0 ELSE 1 END, updated_at = NOW() WHERE id = ?')->execute([$selId]);
            audit_log('portal.toggle_active', 'portal', $selId);
            $msg = 'Situação do portal alterada.';
        } elseif ($action === 'add_members') {
            $role = (string)($_POST['role'] ?? 'member');
            if (!isset(PORTAL_ROLES[$role])) $role = 'member';
            $ids = array_values(array_filter(array_map('intval', (array)($_POST['user_ids'] ?? []))));
            if (!$ids) throw new RuntimeException('Selecione ao menos um usuário.');
            $ins = $pdo->prepare('INSERT INTO portal_members (portal_id, user_id, role) VALUES (?, ?, ?)' . sql_upsert($pdo, ['portal_id', 'user_id'], ['role']));
            foreach ($ids as $uid) $ins->execute([$selId, $uid, $role]);
            audit_log('portal.member_add', 'portal', $selId, ['user_ids' => $ids, 'role' => $role]);
            $msg = count($ids) . ' usuário(s) vinculado(s) como ' . mb_strtolower(PORTAL_ROLES[$role]) . '.';
        } elseif ($action === 'set_role') {
            $role = (string)($_POST['role'] ?? 'member');
            if (!isset(PORTAL_ROLES[$role])) throw new RuntimeException('Papel inválido.');
            $uid = (int)($_POST['user_id'] ?? 0);
            $pdo->prepare('UPDATE portal_members SET role = ? WHERE portal_id = ? AND user_id = ?')->execute([$role, $selId, $uid]);
            audit_log('portal.member_role', 'portal', $selId, ['user_id' => $uid, 'role' => $role]);
            $msg = 'Papel atualizado.';
        } elseif ($action === 'remove_member') {
            $uid = (int)($_POST['user_id'] ?? 0);
            $pdo->prepare('DELETE FROM portal_members WHERE portal_id = ? AND user_id = ?')->execute([$selId, $uid]);
            audit_log('portal.member_remove', 'portal', $selId, ['user_id' => $uid]);
            $msg = 'Usuário desvinculado do portal.';
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$portals = $pdo->query("SELECT p.*, u.name AS owner_name,
        (SELECT COUNT(*) FROM portal_members m WHERE m.portal_id = p.id) AS member_count
    FROM portals p LEFT JOIN users u ON u.id = p.owner_user_id
    ORDER BY p.active DESC, p.name")->fetchAll();
$users = $pdo->query('SELECT id, name, email FROM users WHERE active = 1 ORDER BY name')->fetchAll();

$sel = null;
$members = [];
foreach ($portals as $p) if ((int)$p['id'] === $selId) $sel = $p;
if ($sel) {
    $st = $pdo->prepare('SELECT m.user_id, m.role, m.created_at, u.name, u.email FROM portal_members m JOIN users u ON u.id = m.user_id WHERE m.portal_id = ? ORDER BY CASE m.role WHEN \'owner\' THEN 0 WHEN \'member\' THEN 1 ELSE 2 END, u.name');
    $st->execute([$selId]);
    $members = $st->fetchAll();
}
$memberIds = array_map(fn($m) => (int)$m['user_id'], $members);

admin_layout_start('Portais', 'admin_portals.php', $admin,
    'Crie portais (espaços com documentos, conversas e conferências) e vincule os usuários.',
    ['portal.php' => '🏠 Abrir Portal', 'admin.php' => '← Voltar à administração']);
?>
<?php if ($msg): ?><p class="ok"><?= e($msg) ?></p><?php endif; ?>
<?php if ($error): ?><p class="err"><?= e($error) ?></p><?php endif; ?>

<div class="sr-settings" style="grid-template-columns: minmax(280px, 360px) 1fr;">
  <section>
    <div class="panel">
      <h2>Novo portal</h2>
      <form method="post" action="admin_portals.php">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="create">
        <div class="sr-field"><label class="sr-label" for="p_name">Nome</label>
          <input type="text" id="p_name" name="name" required maxlength="160" placeholder="Ex.: Projeto Expansão, RH" style="width: 100%;"></div>
        <div class="sr-field"><label class="sr-label" for="p_desc">Descrição</label>
          <textarea id="p_desc" name="description" rows="2" style="width: 100%;"></textarea></div>
        <div class="sr-field"><label class="sr-label" for="p_owner">Proprietário</label>
          <select id="p_owner" name="owner_id" style="width: 100%;">
            <?php foreach ($users as $u): ?><option value="<?= (int)$u['id'] ?>" <?= (int)$u['id'] === (int)$admin['id'] ? 'selected' : '' ?>><?= e($u['name'] . ' · ' . $u['email']) ?></option><?php endforeach; ?>
          </select></div>
        <div class="sr-field">
          <label class="sr-switch"><input type="radio" name="visibility" value="private" checked> Privado: só usuários vinculados acessam</label><br>
          <label class="sr-switch" style="margin-top: 6px;"><input type="radio" name="visibility" value="internal"> Interno: todos os usuários veem como visitantes</label>
        </div>
        <button type="submit" class="sr-btn sr-btn-primary">Criar portal</button>
      </form>
    </div>

    <div class="panel" style="padding: 14px;">
      <div class="sr-type-group">Portais (<?= count($portals) ?>)</div>
      <?php if (!$portals): ?><p class="muted" style="margin: 8px;">Nenhum portal criado ainda.</p><?php endif; ?>
      <?php foreach ($portals as $p): ?>
        <a class="sr-type-link<?= (int)$p['id'] === $selId ? ' on' : '' ?>" href="admin_portals.php?id=<?= (int)$p['id'] ?>" style="<?= $p['active'] ? '' : 'opacity:.55' ?>">
          <span>🏢</span><span style="flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis;"><?= e($p['name']) ?></span>
          <span class="muted">👥 <?= (int)$p['member_count'] ?></span>
        </a>
      <?php endforeach; ?>
    </div>
  </section>

  <section>
    <?php if (!$sel): ?>
      <div class="panel"><h2>Usuários do portal</h2><p class="muted">Selecione um portal à esquerda (ou crie um) para vincular usuários.</p></div>
    <?php else: ?>
      <div class="panel">
        <div style="display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; align-items: flex-start;">
          <div>
            <h2 style="margin-bottom: 4px;">🏢 <?= e($sel['name']) ?></h2>
            <p class="muted" style="margin: 0;">
              <?= $sel['visibility'] === 'internal' ? '🌐 Interno' : '🔒 Privado' ?> · Proprietário: <?= e((string)($sel['owner_name'] ?? '-')) ?>
              · <?= $sel['active'] ? 'Ativo' : 'Desativado' ?>
            </p>
            <?php if (!empty($sel['description'])): ?><p class="muted"><?= e($sel['description']) ?></p><?php endif; ?>
          </div>
          <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <?php if ($sel['active']): ?><a class="sr-btn sr-btn-secondary sr-btn-sm" href="<?= e(portal_url_for($sel)) ?>">Abrir</a><?php endif; ?>
            <form method="post" action="admin_portals.php?id=<?= (int)$sel['id'] ?>" onsubmit="return confirm('Alterar a situação deste portal?')">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="portal_id" value="<?= (int)$sel['id'] ?>">
              <button type="submit" class="sr-btn <?= $sel['active'] ? 'sr-btn-danger' : 'sr-btn-success' ?> sr-btn-sm"><?= $sel['active'] ? 'Desativar' : 'Reativar' ?></button>
            </form>
          </div>
        </div>
      </div>

      <div class="panel">
        <h2>Vincular usuários</h2>
        <form method="post" action="admin_portals.php?id=<?= (int)$sel['id'] ?>">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_members"><input type="hidden" name="portal_id" value="<?= (int)$sel['id'] ?>">
          <input type="search" placeholder="🔍 Filtrar usuários…" oninput="var q=this.value.toLowerCase();document.querySelectorAll('.pm-user').forEach(function(l){l.style.display=l.dataset.k.indexOf(q)>=0?'':'none';});" style="width: 100%; margin-bottom: 10px;">
          <div style="max-height: 260px; overflow: auto; border: 1px solid var(--border-glass); border-radius: var(--radius-sm); padding: 6px 10px; margin-bottom: 12px;">
            <?php $avail = 0; foreach ($users as $u): if (in_array((int)$u['id'], $memberIds, true)) continue; $avail++; ?>
              <label class="sr-switch pm-user" data-k="<?= e(mb_strtolower($u['name'] . ' ' . $u['email'])) ?>" style="display: flex; padding: 6px 0;">
                <input type="checkbox" name="user_ids[]" value="<?= (int)$u['id'] ?>"> <?= e($u['name']) ?> <span class="muted">· <?= e($u['email']) ?></span>
              </label>
            <?php endforeach; ?>
            <?php if (!$avail): ?><p class="muted">Todos os usuários ativos já estão vinculados.</p><?php endif; ?>
          </div>
          <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
            <label class="sr-label" for="add_role" style="margin: 0;">Como</label>
            <select id="add_role" name="role">
              <?php foreach (PORTAL_ROLES as $k => $label): ?><option value="<?= e($k) ?>" <?= $k === 'member' ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select>
            <button type="submit" class="sr-btn sr-btn-primary">Vincular selecionados</button>
          </div>
          <p class="sr-hint">Proprietário gerencia o portal; membro cria e edita conteúdo; visitante só lê.</p>
        </form>
      </div>

      <div class="panel">
        <h2>Usuários vinculados (<?= count($members) ?>)</h2>
        <table style="min-width: 600px;">
          <thead><tr><th>Usuário</th><th>Papel</th><th>Desde</th><th style="text-align: right;">Ações</th></tr></thead>
          <tbody>
          <?php foreach ($members as $m): ?>
            <tr>
              <td><?= e($m['name']) ?><div class="muted"><?= e($m['email']) ?></div></td>
              <td>
                <form method="post" action="admin_portals.php?id=<?= (int)$sel['id'] ?>" class="inline">
                  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="set_role"><input type="hidden" name="portal_id" value="<?= (int)$sel['id'] ?>"><input type="hidden" name="user_id" value="<?= (int)$m['user_id'] ?>">
                  <select name="role" onchange="this.form.submit()">
                    <?php foreach (PORTAL_ROLES as $k => $label): ?><option value="<?= e($k) ?>" <?= $k === $m['role'] ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                  </select>
                </form>
              </td>
              <td class="muted"><?= e(substr((string)$m['created_at'], 0, 16)) ?></td>
              <td style="text-align: right;">
                <form method="post" action="admin_portals.php?id=<?= (int)$sel['id'] ?>" class="inline" onsubmit="return confirm('Desvincular este usuário do portal?')">
                  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="remove_member"><input type="hidden" name="portal_id" value="<?= (int)$sel['id'] ?>"><input type="hidden" name="user_id" value="<?= (int)$m['user_id'] ?>">
                  <button type="submit" class="sr-btn sr-btn-danger sr-btn-sm">Desvincular</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$members): ?><tr><td colspan="4" class="muted">Nenhum usuário vinculado.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</div>
<?php admin_layout_end(); ?>
