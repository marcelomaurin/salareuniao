<?php
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/portal.php';
header('Cache-Control: no-store');

$user = require_login();
$myId = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'call_user') {
    verify_csrf();
    $targetId = (int)($_POST['target_user_id'] ?? 0);
    $callType = ($_POST['call_type'] ?? 'video') === 'audio' ? 'audio' : 'video';
    if ($targetId > 0 && $targetId !== $myId) {
        $stT = $pdo->prepare('SELECT id, name, email FROM users WHERE id = ? AND active = 1 LIMIT 1');
        $stT->execute([$targetId]);
        $target = $stT->fetch();
        if ($target) {
            $roomTitle = ($callType === 'audio' ? 'Ligação tel. · ' : 'Video Chamada · ') . $target['name'];
            $joinToken = bin2hex(random_bytes(32));
            $pdo->prepare("INSERT INTO rooms (owner_user_id, name, description, status, starts_at, join_token) VALUES (?, ?, ?, 'open', NOW(), ?)")
                ->execute([$myId, mb_substr($roomTitle, 0, 160), 'Chamada iniciada pela lista de Usuários', $joinToken]);
            $newRoomId = (int)$pdo->lastInsertId();

            $hostToken = bin2hex(random_bytes(24));
            $hostKey = bin2hex(random_bytes(32));
            $pdo->prepare("INSERT INTO room_invites (room_id, email, display_name, token, participant_key, status, approved_at) VALUES (?, ?, ?, ?, ?, 'approved', NOW())")
                ->execute([$newRoomId, $user['email'], $user['name'], $hostToken, $hostKey]);

            $guestToken = bin2hex(random_bytes(24));
            $guestKey = bin2hex(random_bytes(32));
            $pdo->prepare("INSERT INTO room_invites (room_id, email, display_name, token, participant_key, status, approved_at) VALUES (?, ?, ?, ?, ?, 'approved', NOW())")
                ->execute([$newRoomId, $target['email'], $target['name'], $guestToken, $guestKey]);

            try {
                $dmText = ($callType === 'audio' ? '📞 Ligação telefônica iniciada: ' : '📹 Videochamada iniciada: ')
                    . 'room.php?token=' . $guestToken . ($callType === 'audio' ? '&audio=1' : '');
                $pdo->prepare('INSERT INTO direct_messages (sender_id, recipient_id, message) VALUES (?, ?, ?)')
                    ->execute([$myId, $targetId, $dmText]);
            } catch (Throwable $e) {}

            header('Location: room.php?token=' . urlencode($hostToken) . ($callType === 'audio' ? '&audio=1' : ''));
            exit;
        }
    }
    header('Location: users.php');
    exit;
}

try {
    if (db_is_pgsql($pdo)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS last_seen_at TIMESTAMP NULL');
        $pdo->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS cargo VARCHAR(120) NULL');
        $pdo->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS sessao VARCHAR(120) NULL');
        $pdo->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS ramal VARCHAR(40) NULL');
        $pdo->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS telefone VARCHAR(40) NULL');
        $pdo->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS is_ai SMALLINT NOT NULL DEFAULT 0');
    } else {
        try { $pdo->exec('ALTER TABLE users ADD COLUMN last_seen_at DATETIME NULL'); } catch (Throwable $e) {}
        try { $pdo->exec('ALTER TABLE users ADD COLUMN cargo VARCHAR(120) NULL'); } catch (Throwable $e) {}
        try { $pdo->exec('ALTER TABLE users ADD COLUMN sessao VARCHAR(120) NULL'); } catch (Throwable $e) {}
        try { $pdo->exec('ALTER TABLE users ADD COLUMN ramal VARCHAR(40) NULL'); } catch (Throwable $e) {}
        try { $pdo->exec('ALTER TABLE users ADD COLUMN telefone VARCHAR(40) NULL'); } catch (Throwable $e) {}
        try { $pdo->exec('ALTER TABLE users ADD COLUMN is_ai TINYINT(1) NOT NULL DEFAULT 0'); } catch (Throwable $e) {}
    }
    $pdo->prepare('UPDATE users SET last_seen_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$myId]);
} catch (Throwable $e) {}

$hasUserCol = static function (string $col) use ($pdo): bool {
    try {
        $pdo->query("SELECT {$col} FROM users WHERE 1 = 0");
        return true;
    } catch (Throwable $e) {
        return false;
    }
};

$ago60 = db_ago_expr($pdo, 60, 'SECOND');
$selCargo = $hasUserCol('cargo') ? 'cargo' : 'NULL AS cargo';
$selSessao = $hasUserCol('sessao') ? 'sessao' : 'NULL AS sessao';
$selRamal = $hasUserCol('ramal') ? 'ramal' : 'NULL AS ramal';
$selTel = $hasUserCol('telefone') ? 'telefone' : 'NULL AS telefone';
$hasAi = $hasUserCol('is_ai');
$selAi = $hasAi ? 'is_ai' : '0 AS is_ai';
$selOnline = $hasUserCol('last_seen_at')
    ? "CASE WHEN last_seen_at IS NOT NULL AND last_seen_at >= {$ago60} THEN 1 ELSE 0 END AS is_online"
    : '0 AS is_online';
$orderAi = $hasAi ? 'is_ai DESC, ' : '';

$st = $pdo->query("
    SELECT id, name, email, role, {$selCargo}, {$selSessao}, {$selRamal}, {$selTel}, {$selAi},
           {$selOnline}
    FROM users
    WHERE active = 1
    ORDER BY {$orderAi}is_online DESC, name ASC
");
$users = $st->fetchAll() ?: [];

$cargos = [];
foreach ($users as $u) {
    $c = trim((string)($u['cargo'] ?? ''));
    if ($c !== '') $cargos[$c] = $c;
}
asort($cargos);

$sipHost = explode(':', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'))[0] . ':5060';
$sv = trim((string)get_system_parameter('sip.server_uri', ''));
if ($sv !== '') $sipHost = preg_replace('/^sip:/i', '', $sv);

portal_layout_start('Usuários do Sistema', $user);
?>
  <div class="sr-container" style="padding-top: 20px; padding-bottom: 50px;">
    <div class="pt-page-head">
      <div>
        <h1>👥 Usuários do Sistema</h1>
        <p class="pt-muted">Pesquise colaboradores por nome, cargo, status online/offline, ramal, telefone ou e-mail.</p>
      </div>
    </div>

    <section class="pt-panel" style="padding: 16px;">
      <div class="pt-inline-form" style="gap: 10px;">
        <input type="search" id="uSearch" class="sr-input" placeholder="🔍 Filtrar por nome, cargo, ramal, telefone ou e-mail..." style="flex: 2 1 280px;" oninput="filterDirUsers()">
        <select id="uStatus" class="sr-input" onchange="filterDirUsers()">
          <option value="">Online e Offline</option>
          <option value="1">🟢 Somente Online</option>
          <option value="0">⚪ Somente Offline</option>
        </select>
        <select id="uCargo" class="sr-input" onchange="filterDirUsers()">
          <option value="">Todos os Cargos</option>
          <?php foreach ($cargos as $c): ?>
            <option value="<?= e(mb_strtolower($c)) ?>"><?= e($c) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </section>

    <section class="pt-panel" style="padding: 0; overflow-x: auto;">
      <table class="pt-table" style="width:100%; border-collapse:collapse;">
        <thead>
          <tr>
            <th>Usuário</th>
            <th>Status</th>
            <th>Cargo / Sessão</th>
            <th>Ramal</th>
            <th>Telefone</th>
            <th>E-mail</th>
            <th style="text-align:right;">Ações</th>
          </tr>
        </thead>
        <tbody id="dirUsersBody">
          <?php foreach ($users as $u):
            $isOnline = !empty($u['is_ai']) || !empty($u['is_online']);
            $cargoStr = trim((string)($u['cargo'] ?? ''));
            $sessaoStr = trim((string)($u['sessao'] ?? ''));
            $ramalStr = trim((string)($u['ramal'] ?? ''));
            $telStr = trim((string)($u['telefone'] ?? ''));
            $searchBlob = mb_strtolower($u['name'] . ' ' . $u['email'] . ' ' . $cargoStr . ' ' . $sessaoStr . ' ' . $ramalStr . ' ' . $telStr);
          ?>
            <tr class="dir-user-row"
                <?= (int)$u['id'] !== $myId ? 'style="cursor:pointer;" onclick="window.location.href=\'chat.php?peer=' . (int)$u['id'] . '\'"' : '' ?>
                data-search="<?= e($searchBlob) ?>"
                data-online="<?= $isOnline ? '1' : '0' ?>"
                data-cargo="<?= e(mb_strtolower($cargoStr)) ?>">
              <td>
                <div style="display:flex;align-items:center;gap:10px;">
                  <div class="sr-user-avatar"><?= e(mb_strtoupper(mb_substr((string)$u['name'], 0, 1))) ?></div>
                  <div>
                    <div style="font-weight:600;"><?= e($u['name']) ?><?= !empty($u['is_ai']) ? ' <span class="sr-badge">🤖 IA</span>' : '' ?></div>
                  </div>
                </div>
              </td>
              <td>
                <?php if ($isOnline): ?>
                  <span class="sr-badge sr-badge-open">● Online</span>
                <?php else: ?>
                  <span class="sr-badge sr-badge-closed">● Offline</span>
                <?php endif; ?>
              </td>
              <td>
                <div><?= $cargoStr !== '' ? e($cargoStr) : '<span class="pt-muted">—</span>' ?></div>
                <?php if ($sessaoStr !== ''): ?><div class="pt-muted pt-small"><?= e($sessaoStr) ?></div><?php endif; ?>
              </td>
              <td><?= $ramalStr !== '' ? '<strong>' . e($ramalStr) . '</strong>' : '<span class="pt-muted">—</span>' ?></td>
              <td><?= $telStr !== '' ? e($telStr) : '<span class="pt-muted">—</span>' ?></td>
              <td><?= e($u['email']) ?></td>
              <td style="text-align:right;white-space:nowrap;" onclick="event.stopPropagation()">
                <?php if ((int)$u['id'] !== $myId): ?>
                  <?php if (empty($u['is_ai'])): ?>
                    <form method="post" style="display:inline;">
                      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                      <input type="hidden" name="action" value="call_user">
                      <input type="hidden" name="target_user_id" value="<?= (int)$u['id'] ?>">
                      <input type="hidden" name="call_type" value="video">
                      <button type="submit" class="sr-btn sr-btn-primary sr-btn-sm">📹 Video Chamada</button>
                    </form>
                    <?php $sipExt = $ramalStr !== '' ? $ramalStr : (string)(int)$u['id']; $sipUri = 'sip:' . rawurlencode($sipExt) . '@' . $sipHost; ?>
                    <a class="sr-btn sr-btn-secondary sr-btn-sm" href="<?= e($sipUri) ?>" title="Ligar via SIP (<?= e($sipUri) ?>)">📞 Ligação tel.</a>
                  <?php endif; ?>
                  <a class="sr-btn sr-btn-secondary sr-btn-sm" href="chat.php?peer=<?= (int)$u['id'] ?>">💬 Chat</a>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </section>
  </div>

  <script>
  function filterDirUsers() {
    var q = (document.getElementById('uSearch').value || '').toLowerCase().trim();
    var st = document.getElementById('uStatus').value;
    var cg = document.getElementById('uCargo').value;
    document.querySelectorAll('.dir-user-row').forEach(function (tr) {
      var matchQ = !q || tr.dataset.search.indexOf(q) >= 0;
      var matchSt = !st || tr.dataset.online === st;
      var matchCg = !cg || tr.dataset.cargo === cg;
      tr.style.display = (matchQ && matchSt && matchCg) ? '' : 'none';
    });
  }
  </script>
<?php
portal_layout_end();
