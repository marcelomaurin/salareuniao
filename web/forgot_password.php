<?php
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/invitations.php';

$msg = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $email = strtolower(trim($_POST['email'] ?? ''));
    if ($email === '') {
        $error = 'Informe o seu e-mail.';
    } else {
        $st = $pdo->prepare('SELECT * FROM users WHERE email=? AND active=1 LIMIT 1');
        $st->execute([$email]);
        $u = $st->fetch();
        if ($u) {
            try {
                if (db_is_pgsql($pdo)) {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS password_reset_tokens (
                        id BIGSERIAL PRIMARY KEY,
                        user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                        token_hash CHAR(64) NOT NULL UNIQUE,
                        expires_at TIMESTAMP NOT NULL,
                        used_at TIMESTAMP NULL,
                        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                    )");
                } else {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS password_reset_tokens (
                        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        user_id BIGINT UNSIGNED NOT NULL,
                        token_hash CHAR(64) NOT NULL UNIQUE,
                        expires_at DATETIME NOT NULL,
                        used_at DATETIME NULL,
                        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                }
            } catch (Throwable $e) {}
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            $ahead1h = db_ahead_expr($pdo, 1, 'HOUR');
            $pdo->prepare("INSERT INTO password_reset_tokens(user_id, token_hash, expires_at) VALUES (?, ?, $ahead1h)")->execute([$u['id'], $tokenHash]);
            try {
                send_password_reset_mail($config, $u, $token);
            } catch (Throwable $e) {
                error_log('forgot_password mail error: ' . $e->getMessage());
            }
            audit_log('auth.forgot_password', 'user', $u['id'], ['email' => $email]);
        }
        $msg = 'Se o e-mail estiver cadastrado em nosso sistema, as instruções para redefinição foram enviadas com sucesso.';
    }
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Recuperar Senha - <?= e(site_name()) ?></title>
  <link rel="stylesheet" href="assets/css/salareuniao.css">
  <style>
    body {
      display: flex;
      align-items: center;
      justify-content: center;
      min-height: 100vh;
      padding: 24px;
    }
    .sr-login-card {
      background: var(--bg-card);
      backdrop-filter: blur(16px);
      border: 1px solid var(--border-glass);
      border-radius: var(--radius-lg);
      padding: 36px 32px;
      max-width: 440px;
      width: 100%;
      box-shadow: var(--shadow-md);
    }
  </style>
<?= site_head_tags() ?></head>
<body>

  <div class="sr-login-card">
    <div style="text-align: center; margin-bottom: 24px;">
      <?= site_logo_html('margin: 0 auto 12px; width: 44px; height: 44px; font-size: 20px;') ?>
      <h1 style="font-size: 1.5rem; margin-bottom: 4px;">Recuperar Acesso</h1>
      <p style="color: var(--text-muted); font-size: 0.88rem;">Informe seu e-mail para receber um link de redefinição de senha.</p>
    </div>

    <?php if ($msg): ?>
      <div class="sr-alert sr-alert-success"><?=e($msg)?></div>
    <?php endif; ?>
    <?php if ($error): ?>
      <div class="sr-alert sr-alert-error"><?=e($error)?></div>
    <?php endif; ?>

    <form method="post">
      <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">

      <div class="sr-form-group">
        <label class="sr-label" for="email">E-mail Cadastrado</label>
        <input type="email" id="email" name="email" class="sr-input" placeholder="seu.email@empresa.com" required autofocus>
      </div>

      <button type="submit" class="sr-btn sr-btn-primary sr-btn-lg" style="width: 100%; margin-top: 10px;">
        Enviar Link de Redefinição &rarr;
      </button>
    </form>

    <div style="margin-top: 24px; padding-top: 18px; border-top: 1px solid var(--border-glass); text-align: center; font-size: 0.85rem;">
      <a href="login.php" style="color: var(--text-muted);">&larr; Voltar para o Login</a>
    </div>
  </div>

</body>
</html>
