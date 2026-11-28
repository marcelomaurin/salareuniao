<?php
require __DIR__ . '/../_bootstrap.php';
api_require_method('POST');
$u = api_user($pdo);
$in = api_input();

$newPass = (string)($in['new_password'] ?? '');
if (strlen($newPass) < 8) {
    api_json(['ok' => false, 'error' => 'A nova senha deve ter no mínimo 8 caracteres.'], 400);
}

try {
    if (db_is_pgsql($pdo)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS must_change_password SMALLINT NOT NULL DEFAULT 0');
    } else {
        try { $pdo->exec('ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0'); } catch (Throwable $e) {}
    }
} catch (Throwable $e) {}

$hash = password_hash($newPass, PASSWORD_DEFAULT);
$pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?')
    ->execute([$hash, (int)$u['id']]);
api_audit($pdo, $u, 'auth.change_password', 'user', (int)$u['id']);

api_json(['ok' => true]);
