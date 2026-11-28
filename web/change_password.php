<?php
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';

$u = current_user();
if (!$u) {
    header('Location: login.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $p1 = (string)($_POST['new_password'] ?? '');
    $p2 = (string)($_POST['confirm_password'] ?? '');
    if (strlen($p1) < 8) {
        $error = 'A nova senha deve ter no mínimo 8 caracteres.';
    } elseif ($p1 !== $p2) {
        $error = 'A confirmação da senha não confere.';
    } else {
        $hash = password_hash($p1, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?')
            ->execute([$hash, (int)$u['id']]);
        audit_log('user.change_own_password', 'user', (int)$u['id']);
        header('Location: index.php');
        exit;
    }
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Alterar Senha Obrigatória - <?= e(site_name()) ?></title>
  <link rel="stylesheet" href="assets/css/salareuniao.css">
  <style>
    body { display: flex; align-items: center; justify-content: center; min-height: 100vh; padding: 24px; }
    .sr-login-card { background: var(--bg-card); backdrop-filter: blur(16px); border: 1px solid var(--border-glass); border-radius: var(--radius-lg); padding: 36px 32px; max-width: 440px; width: 100%; box-shadow: var(--shadow-md); }
  </style>
<?= site_head_tags() ?></head>
<body>
  <div class="sr-login-card">
    <div style="text-align: center; margin-bottom: 24px;">
      <?= site_logo_html('margin: 0 auto 12px; width: 44px; height: 44px; font-size: 20px;') ?>
      <h1 style="font-size: 1.4rem; margin-bottom: 6px;">Alteração de Senha Obrigatória</h1>
      <p style="color: var(--text-muted); font-size: 0.88rem;">Olá, <strong><?= e($u['name']) ?></strong>. Defina uma nova senha para continuar usando o sistema.</p>
    </div>
    <?php if ($error): ?>
      <div class="sr-alert sr-alert-error"><?= e($error) ?></div>
    <?php endif; ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <div class="sr-form-group">
        <label class="sr-label" for="new_password">Nova Senha (mínimo 8 caracteres)</label>
        <input type="password" id="new_password" name="new_password" class="sr-input" minlength="8" required autofocus>
      </div>
      <div class="sr-form-group">
        <label class="sr-label" for="confirm_password">Confirmar Nova Senha</label>
        <input type="password" id="confirm_password" name="confirm_password" class="sr-input" minlength="8" required>
      </div>
      <div style="display:flex;gap:10px;justify-content:space-between;align-items:center;margin-top:20px;">
        <a href="logout.php" class="sr-btn sr-btn-secondary">Sair</a>
        <button type="submit" class="sr-btn sr-btn-primary">Salvar Nova Senha</button>
      </div>
    </form>
  </div>
</body>
</html>
