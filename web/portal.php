<?php
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/portal.php';
header('Cache-Control: no-store');

$user = require_login();
portal_ensure_schema($pdo);
$error = '';

$canCreate = portal_is_sysadmin($user); // somente administradores criam portais
if ($canCreate && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_site') {
    verify_csrf();
    $name = portal_clean_name((string)($_POST['name'] ?? ''));
    $description = trim((string)($_POST['description'] ?? ''));
    $visibility = (string)($_POST['visibility'] ?? 'private');
    if ($name === '') {
        $error = 'Informe o nome do site.';
    } else {
        try {
            $site = portal_create_site($pdo, $user, $name, $description, $visibility);
            portal_redirect('portal_view.php?site=' . rawurlencode($site['slug']), 'Site criado.');
        } catch (Throwable $e) {
            $error = 'Não foi possível criar o site: ' . $e->getMessage();
        }
    }
}

$sites = portal_list_for_user($pdo, $user);
$membersByPortal = [];
try {
    $stPm = $pdo->query("SELECT m.portal_id, u.name, u.email FROM portal_members m JOIN users u ON u.id = m.user_id WHERE u.active = 1 ORDER BY u.name");
    foreach ($stPm->fetchAll() as $pm) {
        $pid = (int)$pm['portal_id'];
        $membersByPortal[$pid]['names'][] = (string)$pm['name'];
        $membersByPortal[$pid]['search'] = ($membersByPortal[$pid]['search'] ?? '') . ' ' . $pm['name'] . ' ' . $pm['email'];
    }
} catch (Throwable $e) {}

$q = trim((string)($_GET['q'] ?? ''));
if ($q !== '') {
    $sites = array_values(array_filter($sites, static function ($s) use ($q, $membersByPortal): bool {
        $pid = (int)$s['id'];
        $hay = $s['name'] . ' ' . ($s['description'] ?? '') . ' ' . ($membersByPortal[$pid]['search'] ?? '');
        return mb_stripos($hay, $q) !== false;
    }));
}

portal_layout_start('Sites', $user);
?>
<div class="pt-page-head">
  <div>
    <h1>Sites do Portal</h1>
    <p class="pt-muted">Espaços de trabalho com documentos, notícias, conversas e conferências.</p>
  </div>
  <div style="display: flex; gap: 10px; flex-wrap: wrap;">
    <form method="get" class="pt-search"><input class="sr-input" id="portalSearchInput" type="search" name="q" value="<?= e($q) ?>" placeholder="Buscar por nome ou participante…" oninput="filterPortalsLive(this.value)"></form>
    <?php if ($canCreate): ?>
    <button type="button" class="sr-btn sr-btn-primary" onclick="document.getElementById('newSite').showModal()">+ Criar site</button>
    <a href="admin_portals.php" class="sr-btn sr-btn-secondary">⚙️ Gerenciar portais</a>
    <?php endif; ?>
  </div>
</div>
<?php portal_flash(); if ($error): ?><div class="sr-alert sr-alert-error pt-alert"><?= e($error) ?></div><?php endif; ?>

<?php if (!$sites): ?>
  <div class="pt-empty">
    <div style="font-size: 2.5rem;">🏢</div>
    <h2><?= $q !== '' ? 'Nenhum site encontrado' : 'Você ainda não participa de nenhum site' ?></h2>
    <?php if ($canCreate): ?>
    <p class="pt-muted">Crie um site para reunir a equipe, os documentos e as reuniões de um projeto ou departamento.</p>
    <button type="button" class="sr-btn sr-btn-primary" onclick="document.getElementById('newSite').showModal()">Criar o primeiro site</button>
    <?php else: ?>
    <p class="pt-muted">Peça ao administrador para incluir você em um portal.</p>
    <?php endif; ?>
  </div>
<?php else: ?>
  <div style="max-height: calc(100vh - 200px); overflow-y: auto; padding-right: 6px;">
  <div class="pt-site-grid" id="portalSiteGrid">
    <?php foreach ($sites as $s):
        $pid = (int)$s['id'];
        $c = preg_match('/^#[0-9a-fA-F]{6}$/', (string)$s['color']) ? $s['color'] : '#00d2ff';
        $searchBlob = mb_strtolower($s['name'] . ' ' . ($s['description'] ?? '') . ' ' . ($membersByPortal[$pid]['search'] ?? ''));
    ?>
      <a class="pt-site-card" data-search="<?= e($searchBlob) ?>" href="portal_view.php?site=<?= e(rawurlencode($s['slug'])) ?>" style="--site-color: <?= e($c) ?>;">
        <div class="pt-site-card-band"></div>
        <div class="pt-site-card-body">
          <div class="pt-site-logo pt-site-logo-sm"><?= e(mb_strtoupper(mb_substr((string)$s['name'], 0, 1))) ?></div>
          <div class="pt-site-card-title"><?= e($s['name']) ?></div>
          <div class="pt-muted pt-clamp"><?= e((string)$s['description']) ?: '&nbsp;' ?></div>
          <div class="pt-site-card-foot">
            <span><?= $s['visibility'] === 'internal' ? '🌐 Interno' : '🔒 Privado' ?></span>
            <span>👥 <?= (int)$s['member_count'] ?></span>
            <span class="pt-role pt-role-<?= e($s['my_role']) ?>"><?= e(PORTAL_ROLES[$s['my_role']] ?? '') ?></span>
          </div>
        </div>
      </a>
    <?php endforeach; ?>
  </div>
  </div>
  <script>
  function filterPortalsLive(val) {
    var q = (val || '').toLowerCase().trim();
    document.querySelectorAll('#portalSiteGrid .pt-site-card').forEach(function (card) {
      card.style.display = (!q || card.dataset.search.indexOf(q) >= 0) ? '' : 'none';
    });
  }
  </script>
<?php endif; ?>

<dialog id="newSite" class="pt-dialog">
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="create_site">
    <h2>Criar site</h2>
    <div class="sr-form-group">
      <label class="sr-label">Nome do site</label>
      <input class="sr-input" name="name" required maxlength="160" placeholder="Ex.: Projeto Expansão, Financeiro, RH" autofocus>
    </div>
    <div class="sr-form-group">
      <label class="sr-label">Descrição</label>
      <textarea class="sr-input" name="description" rows="3" placeholder="Para que serve este site?"></textarea>
    </div>
    <div class="sr-form-group">
      <label class="sr-label">Privacidade</label>
      <label class="pt-radio"><input type="radio" name="visibility" value="private" checked> <span><strong>Privado</strong>, só membros adicionados acessam</span></label>
      <label class="pt-radio"><input type="radio" name="visibility" value="internal"> <span><strong>Interno</strong>, todos os usuários logados podem ver como visitantes</span></label>
    </div>
    <p class="pt-muted" style="font-size: .85rem;">O site já nasce com a biblioteca "Documentos" e o canal de conversa "Geral". Você será o proprietário.</p>
    <div class="pt-dialog-actions">
      <button type="button" class="sr-btn sr-btn-secondary" onclick="this.closest('dialog').close()">Cancelar</button>
      <button type="submit" class="sr-btn sr-btn-primary">Criar site</button>
    </div>
  </form>
</dialog>
<?php if ($error): ?><script>document.getElementById('newSite').showModal();</script><?php endif; ?>
<?php portal_layout_end();
