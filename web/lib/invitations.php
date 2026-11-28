<?php
declare(strict_types=1);

require_once __DIR__ . '/mailer.php';

/**
 * URL absoluta para links em e-mails. Usa app.base_url quando já é absoluto
 * (http/https); senão monta com o host e o protocolo da requisição atual
 * (ou env SALA_PUBLIC_URL / app.public_url quando roda via CLI/cron).
 */
function app_absolute_url(array $config, string $path = ''): string {
    $baseUrl = (string)($config['app']['base_url'] ?? '/salareuniao');
    $public = getenv('SALA_PUBLIC_URL') ?: (string)($config['app']['public_url'] ?? '');
    if (str_starts_with($baseUrl, 'http://') || str_starts_with($baseUrl, 'https://')) {
        $base = rtrim($baseUrl, '/');
    } elseif ($public !== '') {
        $base = rtrim($public, '/');
    } else {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
            || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
        $host = (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? '');
        $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', explode(',', $host)[0]) ?: 'maurinsoft.com.br';
        $base = ($https ? 'https' : 'http') . '://' . $host . '/' . trim($baseUrl, '/');
    }
    return rtrim($base, '/') . '/' . ltrim($path, '/');
}

function room_invite_link(array $config, string $token): string {
    return app_absolute_url($config, 'room.php?token=' . urlencode($token));
}

function send_room_invite_mail(array $config, array $room, string $email, string $token, string $kind = 'invite'): bool {
    $link = room_invite_link($config, $token);
    $name = (string)$room['name'];
    $subject = $kind === 'resend' ? 'Reenvio de convite - ' . $name : 'Convite para ' . $name;
    $starts = !empty($room['starts_at']) ? (string)$room['starts_at'] : 'A definir / Imediato';
    $desc = trim((string)($room['description'] ?? ''));

    $content = '<p>Você foi convidado(a) para a reunião <strong>' . html_escape($name) . '</strong>.</p>'
        . '<p><strong>Data/Hora Prevista:</strong> ' . html_escape($starts) . '</p>'
        . ($desc !== '' ? '<p><strong>Pauta / Descrição:</strong><br>' . nl2br(html_escape($desc)) . '</p>' : '')
        . '<p style="margin:24px 0"><a href="' . html_escape($link) . '" style="background:#00d2ff;color:#070b14;padding:12px 22px;text-decoration:none;border-radius:8px;font-weight:bold;display:inline-block">Entrar na Sala de Reunião</a></p>'
        . '<p style="font-size:12px;color:#6b7280">Se o botão acima não funcionar, copie este endereço no seu navegador:<br>' . html_escape($link) . '</p>';

    $text = "Você foi convidado(a) para a reunião: {$name}\nData/hora: {$starts}\n";
    if ($desc !== '') $text .= "Descrição: {$desc}\n";
    $text .= "Acesse o link para entrar: {$link}\n";

    return send_app_mail($config, $email, $subject, mail_layout($subject, $content), $text);
}

function send_room_cancelled_mail(array $config, array $room, string $email): bool {
    $name = (string)$room['name'];
    $subject = 'Reunião cancelada - ' . $name;
    $content = '<p>A reunião <strong>' . html_escape($name) . '</strong> foi cancelada pelo anfitrião.</p>'
        . (!empty($room['starts_at']) ? '<p><strong>Horário previsto:</strong> ' . html_escape((string)$room['starts_at']) . '</p>' : '')
        . '<p>Não é mais necessário acessar o link do convite.</p>';
    $text = "A reunião {$name} foi cancelada.\n";
    return send_app_mail($config, $email, $subject, mail_layout($subject, $content), $text);
}

function send_password_reset_mail(array $config, array $user, string $token): bool {
    $url = app_absolute_url($config, 'reset_password.php?token=' . urlencode($token));
    $subject = 'Redefinição de senha - ' . ($config['app']['name'] ?? 'Sala Reunião Maurinsoft');
    $content = '<p>Olá, <strong>' . html_escape((string)$user['name']) . '</strong>.</p>'
        . '<p>Recebemos uma solicitação para redefinir a senha de acesso da sua conta.</p>'
        . '<p style="margin:24px 0"><a href="' . html_escape($url) . '" style="background:#00d2ff;color:#070b14;padding:12px 22px;text-decoration:none;border-radius:8px;font-weight:bold;display:inline-block">Redefinir Minha Senha</a></p>'
        . '<p>Este link expira em 60 minutos e só pode ser usado uma única vez.</p>'
        . '<p style="font-size:12px;color:#6b7280">Se você não solicitou esta alteração, desconsidere esta mensagem com segurança.</p>';
    $text = "Olá, {$user['name']}.\nRedefina sua senha em: {$url}\nO link expira em 60 minutos.\n";
    return send_app_mail($config, (string)$user['email'], $subject, mail_layout($subject, $content), $text);
}

function mail_button(string $url, string $label): string {
    return '<p style="margin:24px 0"><a href="' . html_escape($url) . '" style="background:#00d2ff;color:#070b14;padding:12px 22px;text-decoration:none;border-radius:8px;font-weight:bold;display:inline-block">' . html_escape($label) . '</a></p>';
}

/** Boas-vindas quando o administrador cria a conta. A senha não vai no e-mail. */
function send_account_created_mail(array $config, array $user, string $createdBy = ''): bool {
    $app = (string)($config['app']['name'] ?? 'Sala Reunião');
    $login = app_absolute_url($config, 'login.php');
    $forgot = app_absolute_url($config, 'forgot_password.php');
    $subject = 'Sua conta foi criada - ' . $app;
    $content = '<p>Olá, <strong>' . html_escape((string)$user['name']) . '</strong>.</p>'
        . '<p>Uma conta de acesso ao <strong>' . html_escape($app) . '</strong> foi criada para o e-mail <strong>' . html_escape((string)$user['email']) . '</strong>'
        . ($createdBy !== '' ? ' por ' . html_escape($createdBy) : '') . '.</p>'
        . '<p>Use a senha inicial que o administrador informou a você. Se não a recebeu, defina uma nova pelo link "Esqueci minha senha".</p>'
        . mail_button($login, 'Acessar o Sala Reunião')
        . '<p style="font-size:12px;color:#6b7280">Definir uma nova senha: ' . html_escape($forgot) . '</p>';
    $text = "Olá, {$user['name']}.\nSua conta no {$app} foi criada para {$user['email']}.\nAcesse: {$login}\nDefinir nova senha: {$forgot}\n";
    return send_app_mail($config, (string)$user['email'], $subject, mail_layout($subject, $content, $app), $text);
}

/** Aviso de segurança quando a senha é alterada por um administrador. */
function send_password_changed_mail(array $config, array $user): bool {
    $app = (string)($config['app']['name'] ?? 'Sala Reunião');
    $forgot = app_absolute_url($config, 'forgot_password.php');
    $subject = 'Sua senha foi alterada - ' . $app;
    $content = '<p>Olá, <strong>' . html_escape((string)$user['name']) . '</strong>.</p>'
        . '<p>A senha da sua conta no <strong>' . html_escape($app) . '</strong> foi alterada por um administrador em ' . html_escape(date('d/m/Y H:i')) . '.</p>'
        . '<p>Se você não esperava esta alteração, fale com o administrador ou defina uma nova senha:</p>'
        . mail_button($forgot, 'Definir nova senha');
    $text = "Olá, {$user['name']}.\nA senha da sua conta no {$app} foi alterada por um administrador.\nSe não esperava isso, defina uma nova senha em: {$forgot}\n";
    return send_app_mail($config, (string)$user['email'], $subject, mail_layout($subject, $content, $app), $text);
}
