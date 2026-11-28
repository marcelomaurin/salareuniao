<?php
declare(strict_types=1);

/*
 * Site do Portal (modelo SharePoint): Início, Documentos, Notícias, Conversas,
 * Conferências, Membros e Configurações.  portal_view.php?site=<slug>&p=<página>
 */

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/portal.php';
header('Cache-Control: no-store');

$user = require_login();
portal_ensure_schema($pdo);

$portal = portal_find($pdo, (string)($_GET['site'] ?? $_POST['site'] ?? ''));
if (!$portal) {
    http_response_code(404);
    portal_layout_start('Site não encontrado', $user);
    echo '<div class="pt-empty"><div style="font-size:2.5rem">🔎</div><h2>Site não encontrado</h2><p class="pt-muted">O endereço pode estar errado ou o site foi arquivado.</p><a class="sr-btn sr-btn-primary" href="portal.php">Ver sites</a></div>';
    portal_layout_end();
    exit;
}
$role = portal_role($pdo, $user, $portal);
if ($role === null) {
    http_response_code(403);
    portal_layout_start('Acesso restrito', $user);
    echo '<div class="pt-empty"><div style="font-size:2.5rem">🔒</div><h2>Você não tem acesso a este site</h2><p class="pt-muted">Peça a um proprietário do site "' . e($portal['name']) . '" para adicionar você como membro.</p><a class="sr-btn sr-btn-primary" href="portal.php">Ver meus sites</a></div>';
    portal_layout_end();
    exit;
}
$pid = (int)$portal['id'];
$canEdit = portal_can_edit($role);
$canManage = portal_can_manage($role);
$page = (string)($_GET['p'] ?? 'home');
if (!isset(portal_nav_items()[$page]) || ($page === 'settings' && !$canManage)) $page = 'home';

/* ---------------- consultas auxiliares (sempre restritas a este site) ---------------- */

$getLibrary = static function (int $id) use ($pdo, $pid): ?array {
    $st = $pdo->prepare('SELECT * FROM portal_libraries WHERE id = ? AND portal_id = ?');
    $st->execute([$id, $pid]);
    return $st->fetch() ?: null;
};
$getFolder = static function (int $id) use ($pdo, $pid): ?array {
    $st = $pdo->prepare('SELECT f.* FROM portal_folders f JOIN portal_libraries l ON l.id = f.library_id WHERE f.id = ? AND l.portal_id = ?');
    $st->execute([$id, $pid]);
    return $st->fetch() ?: null;
};
$getDoc = static function (int $id) use ($pdo, $pid): ?array {
    $st = $pdo->prepare('SELECT d.* FROM portal_documents d JOIN portal_libraries l ON l.id = d.library_id WHERE d.id = ? AND l.portal_id = ?');
    $st->execute([$id, $pid]);
    return $st->fetch() ?: null;
};
$getChannel = static function (int $id) use ($pdo, $pid): ?array {
    $st = $pdo->prepare('SELECT * FROM portal_channels WHERE id = ? AND portal_id = ?');
    $st->execute([$id, $pid]);
    return $st->fetch() ?: null;
};
$getNews = static function (int $id) use ($pdo, $pid): ?array {
    $st = $pdo->prepare('SELECT n.*, u.name AS author_name FROM portal_news n LEFT JOIN users u ON u.id = n.author_id WHERE n.id = ? AND n.portal_id = ?');
    $st->execute([$id, $pid]);
    return $st->fetch() ?: null;
};
$isLinkedRoom = static function (int $roomId) use ($pdo, $pid): bool {
    $st = $pdo->prepare('SELECT 1 FROM portal_rooms WHERE portal_id = ? AND room_id = ?');
    $st->execute([$pid, $roomId]);
    return (bool)$st->fetchColumn();
};
$folderPath = static function (?int $folderId) use ($getFolder): array {
    $path = [];
    $guard = 0;
    while ($folderId && $guard++ < 50) {
        $f = $getFolder($folderId);
        if (!$f) break;
        array_unshift($path, $f);
        $folderId = $f['parent_id'] !== null ? (int)$f['parent_id'] : null;
    }
    return $path;
};
$url = static fn(string $p = 'home', array $params = []): string => portal_url_for($portal, $p, $params);

/* ---------------- ações (POST) ---------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $back = $url($page, array_filter([
        'lib' => (int)($_POST['lib'] ?? 0) ?: null,
        'folder' => (int)($_POST['folder'] ?? 0) ?: null,
        'channel' => (int)($_POST['channel'] ?? 0) ?: null,
    ]));
    $needEdit = static function () use ($canEdit, $back) { if (!$canEdit) portal_redirect($back, '', 'Visitantes só podem ler o conteúdo do site.'); };
    $needManage = static function () use ($canManage, $back) { if (!$canManage) portal_redirect($back, '', 'Apenas proprietários do site podem fazer isso.'); };

    try {
        switch ($action) {
            /* ----- Documentos ----- */
            case 'create_library':
                $needManage();
                $name = portal_clean_name((string)($_POST['name'] ?? ''));
                if ($name === '') portal_redirect($back, '', 'Informe o nome da biblioteca.');
                $pdo->prepare('INSERT INTO portal_libraries (portal_id, name, description) VALUES (?, ?, ?)')
                    ->execute([$pid, $name, mb_substr(trim((string)($_POST['description'] ?? '')), 0, 255)]);
                portal_redirect($url('docs', ['lib' => portal_last_id($pdo, 'portal_libraries')]), 'Biblioteca criada.');

            case 'rename_library':
                $needManage();
                $lib = $getLibrary((int)($_POST['lib'] ?? 0));
                $name = portal_clean_name((string)($_POST['name'] ?? ''));
                if (!$lib || $name === '') portal_redirect($back, '', 'Biblioteca inválida.');
                $pdo->prepare('UPDATE portal_libraries SET name = ? WHERE id = ?')->execute([$name, $lib['id']]);
                portal_redirect($back, 'Biblioteca renomeada.');

            case 'delete_library':
                $needManage();
                $lib = $getLibrary((int)($_POST['lib'] ?? 0));
                if (!$lib) portal_redirect($back, '', 'Biblioteca inválida.');
                $cnt = $pdo->prepare('SELECT COUNT(*) FROM portal_libraries WHERE portal_id = ?');
                $cnt->execute([$pid]);
                if ((int)$cnt->fetchColumn() <= 1) portal_redirect($back, '', 'O site precisa ter ao menos uma biblioteca.');
                $st = $pdo->prepare('SELECT stored_name FROM portal_documents WHERE library_id = ?');
                $st->execute([$lib['id']]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $s) portal_delete_stored($pid, (string)$s);
                $pdo->prepare('DELETE FROM portal_documents WHERE library_id = ?')->execute([$lib['id']]);
                $pdo->prepare('DELETE FROM portal_folders WHERE library_id = ?')->execute([$lib['id']]);
                $pdo->prepare('DELETE FROM portal_libraries WHERE id = ?')->execute([$lib['id']]);
                audit_log('portal.library_delete', 'portal', $pid, ['library' => $lib['name']]);
                portal_redirect($url('docs'), 'Biblioteca excluída.');

            case 'create_folder':
                $needEdit();
                $lib = $getLibrary((int)($_POST['lib'] ?? 0));
                $parentId = (int)($_POST['folder'] ?? 0) ?: null;
                $parent = $parentId ? $getFolder($parentId) : null;
                $name = portal_clean_name((string)($_POST['name'] ?? ''));
                if (!$lib || $name === '' || ($parentId && (!$parent || (int)$parent['library_id'] !== (int)$lib['id']))) {
                    portal_redirect($back, '', 'Não foi possível criar a pasta.');
                }
                $pdo->prepare('INSERT INTO portal_folders (library_id, parent_id, name, created_by) VALUES (?, ?, ?, ?)')
                    ->execute([$lib['id'], $parentId, $name, $user['id']]);
                portal_redirect($back, 'Pasta criada.');

            case 'rename_folder':
                $needEdit();
                $f = $getFolder((int)($_POST['target'] ?? 0));
                $name = portal_clean_name((string)($_POST['name'] ?? ''));
                if (!$f || $name === '') portal_redirect($back, '', 'Pasta inválida.');
                $pdo->prepare('UPDATE portal_folders SET name = ? WHERE id = ?')->execute([$name, $f['id']]);
                portal_redirect($back, 'Pasta renomeada.');

            case 'delete_folder':
                $needEdit();
                $f = $getFolder((int)($_POST['target'] ?? 0));
                if (!$f) portal_redirect($back, '', 'Pasta inválida.');
                portal_delete_folder_tree($pdo, $pid, (int)$f['id']);
                audit_log('portal.folder_delete', 'portal', $pid, ['folder' => $f['name']]);
                portal_redirect($back, 'Pasta excluída com o seu conteúdo.');

            case 'upload':
                $needEdit();
                $lib = $getLibrary((int)($_POST['lib'] ?? 0));
                $folderId = (int)($_POST['folder'] ?? 0) ?: null;
                $folder = $folderId ? $getFolder($folderId) : null;
                if (!$lib || ($folderId && (!$folder || (int)$folder['library_id'] !== (int)$lib['id']))) {
                    portal_redirect($back, '', 'Biblioteca ou pasta inválida.');
                }
                $files = array_filter(portal_uploaded_files('files'), static fn($f) => (int)$f['error'] !== UPLOAD_ERR_NO_FILE);
                if (!$files) portal_redirect($back, '', 'Selecione ao menos um arquivo (verifique também o limite de upload do PHP).');
                $ins = $pdo->prepare('INSERT INTO portal_documents (library_id, folder_id, original_name, stored_name, file_size, mime_type, uploaded_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())');
                $okCount = 0;
                $errors = [];
                foreach ($files as $f) {
                    try {
                        [$stored, $mime, $size] = portal_store_upload($pid, $f);
                        $ins->execute([$lib['id'], $folderId, portal_clean_name((string)$f['name'], 255) ?: 'arquivo', $stored, $size, $mime, $user['id']]);
                        $okCount++;
                    } catch (RuntimeException $ex) {
                        $errors[] = $ex->getMessage();
                    }
                }
                audit_log('portal.upload', 'portal', $pid, ['count' => $okCount]);
                portal_redirect($back, $okCount ? $okCount . ' arquivo(s) enviado(s).' : '', implode(' ', $errors));

            case 'rename_doc':
                $needEdit();
                $d = $getDoc((int)($_POST['target'] ?? 0));
                $name = portal_clean_name((string)($_POST['name'] ?? ''), 255);
                if (!$d || $name === '') portal_redirect($back, '', 'Documento inválido.');
                $pdo->prepare('UPDATE portal_documents SET original_name = ?, updated_at = NOW() WHERE id = ?')->execute([$name, $d['id']]);
                portal_redirect($back, 'Documento renomeado.');

            case 'move_doc':
                $needEdit();
                $d = $getDoc((int)($_POST['target'] ?? 0));
                $dest = (int)($_POST['dest'] ?? 0) ?: null;
                $destF = $dest ? $getFolder($dest) : null;
                if (!$d || ($dest && (!$destF || (int)$destF['library_id'] !== (int)$d['library_id']))) {
                    portal_redirect($back, '', 'Destino inválido.');
                }
                $pdo->prepare('UPDATE portal_documents SET folder_id = ?, updated_at = NOW() WHERE id = ?')->execute([$dest, $d['id']]);
                portal_redirect($back, 'Documento movido.');

            case 'delete_doc':
                $needEdit();
                $d = $getDoc((int)($_POST['target'] ?? 0));
                if (!$d) portal_redirect($back, '', 'Documento inválido.');
                portal_delete_stored($pid, (string)$d['stored_name']);
                $pdo->prepare('DELETE FROM portal_documents WHERE id = ?')->execute([$d['id']]);
                audit_log('portal.doc_delete', 'portal', $pid, ['name' => $d['original_name']]);
                portal_redirect($back, 'Documento excluído.');

            /* ----- Notícias ----- */
            case 'save_news':
                $needEdit();
                $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 200);
                $body = trim((string)($_POST['body'] ?? ''));
                if ($title === '' || $body === '') portal_redirect($url('news', ['edit' => (int)($_POST['news'] ?? 0) ?: 'new']), '', 'Informe título e texto.');
                $existing = (int)($_POST['news'] ?? 0) ? $getNews((int)$_POST['news']) : null;
                if ($existing && !$canManage && (int)$existing['author_id'] !== (int)$user['id']) {
                    portal_redirect($url('news'), '', 'Só o autor ou um proprietário pode editar esta notícia.');
                }
                $cover = null;
                $coverFile = $_FILES['cover'] ?? null;
                if ($coverFile && (int)$coverFile['error'] !== UPLOAD_ERR_NO_FILE) {
                    [$stored, $mime] = portal_store_upload($pid, $coverFile);
                    if (!str_starts_with($mime, 'image/') || $mime === 'image/svg+xml') {
                        portal_delete_stored($pid, $stored);
                        portal_redirect($url('news'), '', 'A capa precisa ser uma imagem (PNG, JPG, GIF ou WEBP).');
                    }
                    $cover = [$stored, $mime];
                }
                if ($existing) {
                    $pdo->prepare('UPDATE portal_news SET title = ?, body = ?, updated_at = NOW() WHERE id = ?')->execute([$title, $body, $existing['id']]);
                    if ($cover || !empty($_POST['remove_cover'])) {
                        portal_delete_stored($pid, $existing['cover_stored_name']);
                        $pdo->prepare('UPDATE portal_news SET cover_stored_name = ?, cover_mime = ? WHERE id = ?')->execute([$cover[0] ?? null, $cover[1] ?? null, $existing['id']]);
                    }
                    $newsId = (int)$existing['id'];
                } else {
                    $pdo->prepare('INSERT INTO portal_news (portal_id, title, body, cover_stored_name, cover_mime, author_id) VALUES (?, ?, ?, ?, ?, ?)')
                        ->execute([$pid, $title, $body, $cover[0] ?? null, $cover[1] ?? null, $user['id']]);
                    $newsId = portal_last_id($pdo, 'portal_news');
                }
                portal_redirect($url('news', ['id' => $newsId]), 'Notícia publicada.');

            case 'delete_news':
                $needEdit();
                $n = $getNews((int)($_POST['news'] ?? 0));
                if (!$n || (!$canManage && (int)$n['author_id'] !== (int)$user['id'])) portal_redirect($url('news'), '', 'Não foi possível excluir.');
                portal_delete_stored($pid, $n['cover_stored_name']);
                $pdo->prepare('DELETE FROM portal_news WHERE id = ?')->execute([$n['id']]);
                portal_redirect($url('news'), 'Notícia excluída.');

            /* ----- Conversas ----- */
            case 'create_channel':
                $needEdit();
                $name = portal_clean_name((string)($_POST['name'] ?? ''), 80);
                if ($name === '') portal_redirect($back, '', 'Informe o nome do canal.');
                $pdo->prepare('INSERT INTO portal_channels (portal_id, name, description) VALUES (?, ?, ?)')
                    ->execute([$pid, $name, mb_substr(trim((string)($_POST['description'] ?? '')), 0, 255)]);
                portal_redirect($url('chat', ['channel' => portal_last_id($pdo, 'portal_channels')]), 'Canal criado.');

            case 'delete_channel':
                $needManage();
                $ch = $getChannel((int)($_POST['channel'] ?? 0));
                $cnt = $pdo->prepare('SELECT COUNT(*) FROM portal_channels WHERE portal_id = ?');
                $cnt->execute([$pid]);
                if (!$ch || (int)$cnt->fetchColumn() <= 1) portal_redirect($back, '', 'O site precisa ter ao menos um canal.');
                $pdo->prepare('DELETE FROM portal_messages WHERE channel_id = ?')->execute([$ch['id']]);
                $pdo->prepare('DELETE FROM portal_channels WHERE id = ?')->execute([$ch['id']]);
                portal_redirect($url('chat'), 'Canal excluído.');

            case 'send_message': // envio sem JavaScript
                $ch = $getChannel((int)($_POST['channel'] ?? 0));
                $msg = trim((string)($_POST['message'] ?? ''));
                if ($ch && $msg !== '') {
                    $pdo->prepare('INSERT INTO portal_messages (channel_id, user_id, display_name, message) VALUES (?, ?, ?, ?)')
                        ->execute([$ch['id'], $user['id'], $user['name'], mb_substr($msg, 0, 4000)]);
                }
                portal_redirect($back);

            /* ----- Conferências ----- */
            case 'create_room':
                $needEdit();
                $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120);
                if ($name === '') portal_redirect($back, '', 'Informe o nome da conferência.');
                $startNow = !empty($_POST['start_now']);
                $startsRaw = trim((string)($_POST['starts_at'] ?? ''));
                $startsTs = $startsRaw !== '' ? strtotime($startsRaw) : false;
                $starts = $startNow ? date('Y-m-d H:i:s') : ($startsTs ? date('Y-m-d H:i:s', $startsTs) : null);
                $pdo->beginTransaction();
                $pdo->prepare('INSERT INTO rooms (owner_user_id, name, description, starts_at, status, join_token) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$user['id'], $name, trim((string)($_POST['description'] ?? '')) ?: ('Conferência do site ' . $portal['name']), $starts, $startNow ? 'open' : 'scheduled', bin2hex(random_bytes(32))]);
                $roomId = portal_last_id($pdo, 'rooms');
                $hostToken = bin2hex(random_bytes(32));
                $pdo->prepare("INSERT INTO room_invites (room_id, email, token, status, display_name, participant_key, requested_at, approved_at) VALUES (?, ?, ?, 'approved', ?, ?, NOW(), NOW())")
                    ->execute([$roomId, strtolower((string)$user['email']), $hostToken, $user['name'], bin2hex(random_bytes(32))]);
                $pdo->prepare('INSERT INTO portal_rooms (portal_id, room_id, linked_by) VALUES (?, ?, ?)')->execute([$pid, $roomId, $user['id']]);
                $pdo->commit();
                audit_log('room.create', 'room', $roomId, ['name' => $name, 'portal' => $portal['slug']]);
                if ($startNow) portal_redirect('room.php?token=' . rawurlencode($hostToken));
                portal_redirect($url('rooms'), 'Conferência agendada.');

            case 'link_room':
                $needEdit();
                $roomId = (int)($_POST['room'] ?? 0);
                $st = $pdo->prepare('SELECT id, owner_user_id FROM rooms WHERE id = ?');
                $st->execute([$roomId]);
                $room = $st->fetch();
                if (!$room || !is_room_admin($pdo, $user, $roomId, (int)$room['owner_user_id'])) portal_redirect($back, '', 'Você só pode vincular salas que administra.');
                if (!$isLinkedRoom($roomId)) {
                    $pdo->prepare('INSERT INTO portal_rooms (portal_id, room_id, linked_by) VALUES (?, ?, ?)')->execute([$pid, $roomId, $user['id']]);
                }
                portal_redirect($back, 'Sala vinculada ao site.');

            case 'unlink_room':
                $needEdit();
                $pdo->prepare('DELETE FROM portal_rooms WHERE portal_id = ? AND room_id = ?')->execute([$pid, (int)($_POST['room'] ?? 0)]);
                portal_redirect($back, 'Sala desvinculada (a sala continua existindo na Central de Salas).');

            case 'enter_room':
                $roomId = (int)($_POST['room'] ?? 0);
                if (!$isLinkedRoom($roomId)) portal_redirect($back, '', 'Conferência não pertence a este site.');
                $st = $pdo->prepare('SELECT status FROM rooms WHERE id = ?');
                $st->execute([$roomId]);
                if ($st->fetchColumn() !== 'open') portal_redirect($back, '', 'A conferência ainda não foi aberta ou já foi encerrada.');
                if (is_ip_banned_in_room($pdo, $roomId, client_ip())) portal_redirect($back, '', 'Não foi possível entrar nesta conferência.');
                $tok = portal_room_token_for_user($pdo, $user, $roomId);
                if ($tok === '') portal_redirect($back, '', 'Seu acesso a esta conferência foi recusado pelo organizador.');
                portal_redirect('room.php?token=' . rawurlencode($tok));

            /* ----- Membros ----- */
            case 'add_member':
                $needManage();
                $email = strtolower(trim((string)($_POST['email'] ?? '')));
                if (preg_match('/<([^>]+)>/', $email, $m)) $email = strtolower(trim($m[1]));
                $newRole = (string)($_POST['role'] ?? 'member');
                if (!isset(PORTAL_ROLES[$newRole])) $newRole = 'member';
                $st = $pdo->prepare('SELECT id, name FROM users WHERE LOWER(email) = ? AND active = 1');
                $st->execute([$email]);
                $u = $st->fetch();
                if (!$u) portal_redirect($back, '', 'Nenhum usuário ativo com o e-mail ' . $email . '. Cadastre-o primeiro em Usuários.');
                $pdo->prepare('INSERT INTO portal_members (portal_id, user_id, role) VALUES (?, ?, ?)' . sql_upsert($pdo, ['portal_id', 'user_id'], ['role']))
                    ->execute([$pid, $u['id'], $newRole]);
                audit_log('portal.member_add', 'portal', $pid, ['user_id' => (int)$u['id'], 'role' => $newRole]);
                portal_redirect($back, $u['name'] . ' agora é ' . mb_strtolower(PORTAL_ROLES[$newRole]) . ' do site.');

            case 'set_role':
            case 'remove_member':
            case 'leave':
                $targetId = $action === 'leave' ? (int)$user['id'] : (int)($_POST['user'] ?? 0);
                if ($action !== 'leave') $needManage();
                $st = $pdo->prepare('SELECT role FROM portal_members WHERE portal_id = ? AND user_id = ?');
                $st->execute([$pid, $targetId]);
                $current = $st->fetchColumn();
                if (!$current) portal_redirect($back, '', 'Usuário não é membro do site.');
                $newRole = (string)($_POST['role'] ?? '');
                $removesOwner = $current === 'owner' && ($action !== 'set_role' || $newRole !== 'owner');
                if ($removesOwner) {
                    $c = $pdo->prepare("SELECT COUNT(*) FROM portal_members WHERE portal_id = ? AND role = 'owner'");
                    $c->execute([$pid]);
                    if ((int)$c->fetchColumn() <= 1) portal_redirect($back, '', 'O site precisa ter ao menos um proprietário.');
                }
                if ($action === 'set_role') {
                    if (!isset(PORTAL_ROLES[$newRole])) portal_redirect($back, '', 'Papel inválido.');
                    $pdo->prepare('UPDATE portal_members SET role = ? WHERE portal_id = ? AND user_id = ?')->execute([$newRole, $pid, $targetId]);
                    portal_redirect($back, 'Papel atualizado.');
                }
                $pdo->prepare('DELETE FROM portal_members WHERE portal_id = ? AND user_id = ?')->execute([$pid, $targetId]);
                audit_log('portal.member_remove', 'portal', $pid, ['user_id' => $targetId]);
                if ($action === 'leave') portal_redirect('portal.php', 'Você saiu do site ' . $portal['name'] . '.');
                portal_redirect($back, 'Membro removido.');

            /* ----- Configurações ----- */
            case 'save_settings':
                $needManage();
                $name = portal_clean_name((string)($_POST['name'] ?? ''));
                if ($name === '') portal_redirect($back, '', 'Informe o nome do site.');
                $vis = ($_POST['visibility'] ?? '') === 'internal' ? 'internal' : 'private';
                $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string)($_POST['color'] ?? '')) ? (string)$_POST['color'] : '#00d2ff';
                $blocks = array_values(array_intersect(array_keys(PORTAL_HOME_BLOCKS), (array)($_POST['blocks'] ?? [])));
                $links = [];
                foreach (preg_split('/\R/', (string)($_POST['quick_links'] ?? '')) as $line) {
                    $parts = array_map('trim', explode('|', $line, 2));
                    if (count($parts) === 2 && $parts[0] !== '' && preg_match('#^(https?://|/|[A-Za-z0-9_.-]+\.php)#i', $parts[1])) {
                        $links[] = mb_substr($parts[0], 0, 80) . ' | ' . mb_substr($parts[1], 0, 500);
                    }
                }
                $pdo->prepare('UPDATE portals SET name = ?, description = ?, visibility = ?, color = ?, home_blocks = ?, quick_links = ?, updated_at = NOW() WHERE id = ?')
                    ->execute([$name, trim((string)($_POST['description'] ?? '')), $vis, $color, implode(',', $blocks), implode("\n", $links), $pid]);
                audit_log('portal.settings', 'portal', $pid, ['visibility' => $vis]);
                portal_redirect($url('settings'), 'Configurações salvas.');

            case 'archive_site':
                $needManage();
                if (trim((string)($_POST['confirm'] ?? '')) !== $portal['name']) portal_redirect($back, '', 'Digite o nome do site exatamente para confirmar.');
                $pdo->prepare('UPDATE portals SET active = 0, updated_at = NOW() WHERE id = ?')->execute([$pid]);
                audit_log('portal.archive', 'portal', $pid, ['name' => $portal['name']]);
                portal_redirect('portal.php', 'Site "' . $portal['name'] . '" arquivado.');
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('portal action ' . $action . ': ' . $ex->getMessage());
        portal_redirect($back, '', $ex instanceof RuntimeException ? $ex->getMessage() : 'Erro ao processar a ação: ' . $ex->getMessage());
    }
    portal_redirect($back, '', 'Ação desconhecida.');
}

/* ---------------- dados comuns ---------------- */

$csrf = csrf_token();
$hidden = static function (string $action, array $extra = []) use ($csrf, $portal): string {
    $h = '<input type="hidden" name="csrf" value="' . e($csrf) . '"><input type="hidden" name="site" value="' . e($portal['slug']) . '"><input type="hidden" name="action" value="' . e($action) . '">';
    foreach ($extra as $k => $v) $h .= '<input type="hidden" name="' . e((string)$k) . '" value="' . e((string)$v) . '">';
    return $h;
};
$roomsQuery = static function (int $limit = 0) use ($pdo, $pid): array {
    $sql = "SELECT r.* FROM portal_rooms pr JOIN rooms r ON r.id = pr.room_id WHERE pr.portal_id = ?
            ORDER BY CASE r.status WHEN 'open' THEN 0 WHEN 'scheduled' THEN 1 ELSE 2 END, r.starts_at DESC, r.id DESC";
    if ($limit > 0) $sql .= ' LIMIT ' . $limit;
    $st = $pdo->prepare($sql);
    $st->execute([$pid]);
    return $st->fetchAll();
};
$roomStatus = static fn(string $s): array => match ($s) {
    'open' => ['sr-badge-open', 'Aberta agora'],
    'scheduled' => ['sr-badge-scheduled', 'Agendada'],
    'cancelled' => ['sr-badge-closed', 'Cancelada'],
    default => ['sr-badge-closed', 'Encerrada'],
};
$renderRoomCard = static function (array $r) use ($hidden, $roomStatus, $pdo, $user, $canEdit, $page): void {
    [$cls, $label] = $roomStatus((string)$r['status']);
    $admin = is_room_admin($pdo, $user, (int)$r['id'], (int)$r['owner_user_id']); ?>
    <div class="pt-item">
      <div class="pt-item-icon">🎥</div>
      <div class="pt-item-main">
        <div class="pt-item-title"><?= e($r['name']) ?> <span class="sr-badge <?= $cls ?>"><?= $label ?></span></div>
        <div class="pt-muted pt-small"><?= $r['starts_at'] ? '📅 ' . e(portal_fmt_date($r['starts_at'])) : 'Sem horário definido' ?><?= $r['description'] ? ' · ' . e(mb_strimwidth((string)$r['description'], 0, 90, '…')) : '' ?></div>
      </div>
      <div class="pt-item-actions">
        <?php if ($r['status'] === 'open'): ?>
          <form method="post"><?= $hidden('enter_room', ['room' => $r['id']]) ?><button class="sr-btn sr-btn-success sr-btn-sm">Entrar</button></form>
        <?php endif; ?>
        <?php if ($admin): ?><a class="sr-btn sr-btn-secondary sr-btn-sm" href="room_manage.php?id=<?= (int)$r['id'] ?>">Gerenciar</a><?php endif; ?>
        <?php if ($canEdit && $page === 'rooms'): ?>
          <form method="post" onsubmit="return confirm('Desvincular esta sala do site?')"><?= $hidden('unlink_room', ['room' => $r['id']]) ?><button class="sr-btn sr-btn-secondary sr-btn-sm" title="Desvincular do site">✕</button></form>
        <?php endif; ?>
      </div>
    </div>
<?php };

portal_layout_start(portal_nav_items()[$page][1] . ' · ' . $portal['name'], $user, $portal, $page, $role);
portal_flash();

/* =====================================================================
 * INÍCIO
 * ===================================================================== */
if ($page === 'home'):
    $blocks = array_filter(explode(',', (string)$portal['home_blocks']));
    $news = $pdo->prepare('SELECT n.*, u.name AS author_name FROM portal_news n LEFT JOIN users u ON u.id = n.author_id WHERE n.portal_id = ? ORDER BY n.created_at DESC, n.id DESC LIMIT 3');
    $news->execute([$pid]);
    $news = $news->fetchAll();
    $docs = $pdo->prepare('SELECT d.*, l.name AS library_name, u.name AS uploader FROM portal_documents d JOIN portal_libraries l ON l.id = d.library_id LEFT JOIN users u ON u.id = d.uploaded_by WHERE l.portal_id = ? ORDER BY d.created_at DESC, d.id DESC LIMIT 6');
    $docs->execute([$pid]);
    $docs = $docs->fetchAll();
    $chat = $pdo->prepare('SELECT m.*, c.name AS channel_name FROM portal_messages m JOIN portal_channels c ON c.id = m.channel_id WHERE c.portal_id = ? ORDER BY m.id DESC LIMIT 6');
    $chat->execute([$pid]);
    $chat = array_reverse($chat->fetchAll());
    $links = array_filter(array_map(static function ($l) { $p = array_map('trim', explode('|', $l, 2)); return count($p) === 2 ? $p : null; }, preg_split('/\R/', (string)$portal['quick_links'])));
?>
  <section class="pt-hero">
    <h1><?= e($portal['name']) ?></h1>
    <?php if ($portal['description']): ?><p><?= nl2br(e((string)$portal['description'])) ?></p><?php endif; ?>
  </section>

  <div class="pt-home-grid">
    <div class="pt-col">
      <?php if (in_array('news', $blocks, true)): ?>
      <section class="pt-panel">
        <div class="pt-panel-head"><h2>📰 Notícias</h2><a href="<?= e($url('news')) ?>">Ver todas</a></div>
        <?php if (!$news): ?>
          <p class="pt-muted">Nenhuma notícia publicada.<?php if ($canEdit): ?> <a href="<?= e($url('news', ['edit' => 'new'])) ?>">Publicar a primeira</a>.<?php endif; ?></p>
        <?php else: ?>
          <div class="pt-news-grid">
          <?php foreach ($news as $n): ?>
            <a class="pt-news-card" href="<?= e($url('news', ['id' => $n['id']])) ?>">
              <?php if ($n['cover_stored_name']): ?><img src="portal_file.php?news=<?= (int)$n['id'] ?>" alt="" loading="lazy"><?php else: ?><div class="pt-news-nocover">📰</div><?php endif; ?>
              <div class="pt-news-card-body">
                <div class="pt-item-title"><?= e($n['title']) ?></div>
                <div class="pt-muted pt-small"><?= e((string)$n['author_name']) ?> · <?= e(portal_fmt_date($n['created_at'], false)) ?></div>
              </div>
            </a>
          <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>
      <?php endif; ?>

      <?php if (in_array('docs', $blocks, true)): ?>
      <section class="pt-panel">
        <div class="pt-panel-head"><h2>📁 Documentos recentes</h2><a href="<?= e($url('docs')) ?>">Abrir bibliotecas</a></div>
        <?php if (!$docs): ?><p class="pt-muted">Nenhum documento enviado ainda.</p><?php endif; ?>
        <?php foreach ($docs as $d): ?>
          <div class="pt-item">
            <div class="pt-item-icon"><?= portal_file_icon($d['original_name']) ?></div>
            <div class="pt-item-main">
              <a class="pt-item-title" href="portal_file.php?doc=<?= (int)$d['id'] ?>"><?= e($d['original_name']) ?></a>
              <div class="pt-muted pt-small"><?= e($d['library_name']) ?> · <?= e((string)$d['uploader']) ?> · <?= e(portal_fmt_date($d['created_at'])) ?></div>
            </div>
          </div>
        <?php endforeach; ?>
      </section>
      <?php endif; ?>
    </div>

    <div class="pt-col">
      <?php if (in_array('links', $blocks, true) && $links): ?>
      <section class="pt-panel">
        <div class="pt-panel-head"><h2>🔗 Links rápidos</h2></div>
        <div class="pt-links">
          <?php foreach ($links as [$t, $h]): ?><a href="<?= e($h) ?>" target="_blank" rel="noopener"><?= e($t) ?></a><?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>

      <?php if (in_array('rooms', $blocks, true)): $rooms = $roomsQuery(4); ?>
      <section class="pt-panel">
        <div class="pt-panel-head"><h2>🎥 Conferências</h2><a href="<?= e($url('rooms')) ?>">Ver todas</a></div>
        <?php if (!$rooms): ?><p class="pt-muted">Nenhuma conferência vinculada.</p><?php endif; ?>
        <?php foreach ($rooms as $r) $renderRoomCard($r); ?>
      </section>
      <?php endif; ?>

      <?php if (in_array('chat', $blocks, true)): ?>
      <section class="pt-panel">
        <div class="pt-panel-head"><h2>💬 Conversa recente</h2><a href="<?= e($url('chat')) ?>">Abrir conversas</a></div>
        <?php if (!$chat): ?><p class="pt-muted">Ninguém escreveu ainda.</p><?php endif; ?>
        <?php foreach ($chat as $m): ?>
          <div class="pt-chat-mini"><strong><?= e($m['display_name']) ?></strong> <span class="pt-muted pt-small">#<?= e($m['channel_name']) ?> · <?= e(portal_fmt_date($m['created_at'])) ?></span><div><?= e(mb_strimwidth((string)$m['message'], 0, 160, '…')) ?></div></div>
        <?php endforeach; ?>
      </section>
      <?php endif; ?>
    </div>
  </div>

<?php
/* =====================================================================
 * DOCUMENTOS
 * ===================================================================== */
elseif ($page === 'docs'):
    $libs = $pdo->prepare('SELECT l.*, (SELECT COUNT(*) FROM portal_documents d WHERE d.library_id = l.id) AS doc_count FROM portal_libraries l WHERE l.portal_id = ? ORDER BY l.id');
    $libs->execute([$pid]);
    $libs = $libs->fetchAll();
    $lib = $getLibrary((int)($_GET['lib'] ?? 0)) ?? ($libs[0] ?? null);
    $folderId = (int)($_GET['folder'] ?? 0) ?: null;
    $folder = $folderId ? $getFolder($folderId) : null;
    if ($folder && $lib && (int)$folder['library_id'] !== (int)$lib['id']) $folder = null;
    $folderId = $folder ? (int)$folder['id'] : null;
    $subfolders = $docs = $allFolders = [];
    if ($lib) {
        $st = $pdo->prepare('SELECT * FROM portal_folders WHERE library_id = ? AND ' . ($folderId ? 'parent_id = ?' : 'parent_id IS NULL') . ' ORDER BY name');
        $st->execute($folderId ? [$lib['id'], $folderId] : [$lib['id']]);
        $subfolders = $st->fetchAll();
        $st = $pdo->prepare('SELECT d.*, u.name AS uploader FROM portal_documents d LEFT JOIN users u ON u.id = d.uploaded_by WHERE d.library_id = ? AND ' . ($folderId ? 'd.folder_id = ?' : 'd.folder_id IS NULL') . ' ORDER BY d.original_name');
        $st->execute($folderId ? [$lib['id'], $folderId] : [$lib['id']]);
        $docs = $st->fetchAll();
        $st = $pdo->prepare('SELECT id, parent_id, name FROM portal_folders WHERE library_id = ? ORDER BY name');
        $st->execute([$lib['id']]);
        $allFolders = $st->fetchAll();
    }
    // Caminhos completos das pastas (para "Mover para")
    $folderLabels = [];
    $byId = array_column($allFolders, null, 'id');
    foreach ($allFolders as $f) {
        $parts = [$f['name']]; $p = $f['parent_id']; $g = 0;
        while ($p !== null && isset($byId[$p]) && $g++ < 50) { array_unshift($parts, $byId[$p]['name']); $p = $byId[$p]['parent_id']; }
        $folderLabels[(int)$f['id']] = implode(' / ', $parts);
    }
    asort($folderLabels, SORT_NATURAL | SORT_FLAG_CASE);
    $ctx = ['lib' => $lib['id'] ?? 0, 'folder' => $folderId ?? 0];
?>
  <div class="pt-page-head">
    <div><h1>Documentos</h1><p class="pt-muted">Bibliotecas de documentos do site, com pastas.</p></div>
    <?php if ($canManage): ?><button class="sr-btn sr-btn-secondary" onclick="document.getElementById('dlgLib').showModal()">+ Nova biblioteca</button><?php endif; ?>
  </div>

  <div class="pt-tabs">
    <?php foreach ($libs as $l): ?>
      <a class="pt-tab<?= $lib && (int)$lib['id'] === (int)$l['id'] ? ' on' : '' ?>" href="<?= e($url('docs', ['lib' => $l['id']])) ?>">📚 <?= e($l['name']) ?> <span class="pt-count"><?= (int)$l['doc_count'] ?></span></a>
    <?php endforeach; ?>
  </div>

  <?php if ($lib): ?>
  <section class="pt-panel">
    <div class="pt-toolbar">
      <div class="pt-breadcrumb">
        <a href="<?= e($url('docs', ['lib' => $lib['id']])) ?>"><?= e($lib['name']) ?></a>
        <?php foreach ($folderPath($folderId) as $f): ?> <span>›</span> <a href="<?= e($url('docs', ['lib' => $lib['id'], 'folder' => $f['id']])) ?>"><?= e($f['name']) ?></a><?php endforeach; ?>
      </div>
      <?php if ($canEdit): ?>
      <div class="pt-toolbar-actions">
        <form method="post" enctype="multipart/form-data" class="pt-upload">
          <?= $hidden('upload', $ctx) ?>
          <label class="sr-btn sr-btn-primary sr-btn-sm">⬆ Enviar arquivos<input type="file" name="files[]" multiple hidden onchange="this.form.submit()"></label>
        </form>
        <button class="sr-btn sr-btn-secondary sr-btn-sm" onclick="ptPrompt('create_folder', 0, 'Nome da nova pasta', '')">📁 Nova pasta</button>
        <?php if ($canManage): ?>
          <button class="sr-btn sr-btn-secondary sr-btn-sm" onclick="ptPrompt('rename_library', 0, 'Novo nome da biblioteca', <?= e(json_encode($lib['name'])) ?>)">✎ Renomear biblioteca</button>
          <?php if (count($libs) > 1): ?><form method="post" onsubmit="return confirm('Excluir a biblioteca e TODOS os seus documentos?')"><?= $hidden('delete_library', $ctx) ?><button class="sr-btn sr-btn-danger sr-btn-sm">Excluir biblioteca</button></form><?php endif; ?>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <div class="pt-table-wrap">
    <table class="pt-table">
      <thead><tr><th>Nome</th><th>Modificado</th><th>Por</th><th>Tamanho</th><?php if ($canEdit): ?><th></th><?php endif; ?></tr></thead>
      <tbody>
      <?php if ($folder): ?>
        <tr><td colspan="5"><a href="<?= e($url('docs', ['lib' => $lib['id']] + ($folder['parent_id'] ? ['folder' => $folder['parent_id']] : []))) ?>">⬑ Voltar</a></td></tr>
      <?php endif; ?>
      <?php foreach ($subfolders as $f): ?>
        <tr>
          <td><a class="pt-file" href="<?= e($url('docs', ['lib' => $lib['id'], 'folder' => $f['id']])) ?>">📁 <?= e($f['name']) ?></a></td>
          <td><?= e(portal_fmt_date($f['created_at'])) ?></td><td></td><td></td>
          <?php if ($canEdit): ?><td class="pt-row-actions">
            <button type="button" onclick="ptPrompt('rename_folder', <?= (int)$f['id'] ?>, 'Novo nome da pasta', <?= e(json_encode($f['name'])) ?>)" title="Renomear">✎</button>
            <form method="post" onsubmit="return confirm('Excluir a pasta e tudo que está dentro dela?')"><?= $hidden('delete_folder', $ctx + ['target' => $f['id']]) ?><button title="Excluir">🗑</button></form>
          </td><?php endif; ?>
        </tr>
      <?php endforeach; ?>
      <?php foreach ($docs as $d): ?>
        <tr>
          <td><a class="pt-file" href="portal_file.php?doc=<?= (int)$d['id'] ?>"><?= portal_file_icon($d['original_name']) ?> <?= e($d['original_name']) ?></a></td>
          <td><?= e(portal_fmt_date($d['updated_at'] ?: $d['created_at'])) ?></td>
          <td><?= e((string)$d['uploader']) ?></td>
          <td><?= e(portal_human_size((int)$d['file_size'])) ?></td>
          <?php if ($canEdit): ?><td class="pt-row-actions">
            <button type="button" onclick="ptPrompt('rename_doc', <?= (int)$d['id'] ?>, 'Novo nome do arquivo', <?= e(json_encode($d['original_name'])) ?>)" title="Renomear">✎</button>
            <form method="post" class="pt-move"><?= $hidden('move_doc', $ctx + ['target' => $d['id']]) ?>
              <select name="dest" onchange="this.form.submit()" title="Mover para">
                <option value="">Mover para…</option>
                <option value="0">/ (raiz da biblioteca)</option>
                <?php foreach ($folderLabels as $fid => $fl): if ($fid === (int)($d['folder_id'] ?? 0)) continue; ?><option value="<?= $fid ?>"><?= e($fl) ?></option><?php endforeach; ?>
              </select>
            </form>
            <form method="post" onsubmit="return confirm('Excluir este documento?')"><?= $hidden('delete_doc', $ctx + ['target' => $d['id']]) ?><button title="Excluir">🗑</button></form>
          </td><?php endif; ?>
        </tr>
      <?php endforeach; ?>
      <?php if (!$subfolders && !$docs): ?>
        <tr><td colspan="5" class="pt-muted" style="text-align:center; padding: 30px;">Esta pasta está vazia.<?= $canEdit ? ' Arraste arquivos para cá ou use "Enviar arquivos".' : '' ?></td></tr>
      <?php endif; ?>
      </tbody>
    </table>
    </div>
    <?php if ($canEdit): ?><p class="pt-muted pt-small" style="margin-top: 10px;">Tamanho máximo por arquivo: <?= e(portal_human_size(portal_effective_upload_limit())) ?>. Você também pode arrastar arquivos para esta área.</p><?php endif; ?>
  </section>

  <?php if ($canEdit): ?>
  <form method="post" id="ptPromptForm" hidden><?= $hidden('', $ctx) ?><input type="hidden" name="target"><input type="hidden" name="name"></form>
  <form method="post" enctype="multipart/form-data" id="ptDropForm" hidden><?= $hidden('upload', $ctx) ?><input type="file" name="files[]" multiple></form>
  <script>
    function ptPrompt(action, target, label, value) {
      var v = prompt(label, value || '');
      if (v === null || !v.trim()) return;
      var f = document.getElementById('ptPromptForm');
      f.elements['action'].value = action; f.elements['target'].value = target; f.elements['name'].value = v.trim();
      f.submit();
    }
    (function () {
      var panel = document.querySelector('.pt-panel'), form = document.getElementById('ptDropForm');
      ['dragover', 'dragenter'].forEach(function (ev) { panel.addEventListener(ev, function (e) { e.preventDefault(); panel.classList.add('pt-drop'); }); });
      ['dragleave', 'drop'].forEach(function (ev) { panel.addEventListener(ev, function () { panel.classList.remove('pt-drop'); }); });
      panel.addEventListener('drop', function (e) {
        e.preventDefault();
        if (!e.dataTransfer.files.length) return;
        form.querySelector('input[type=file]').files = e.dataTransfer.files;
        form.submit();
      });
    })();
  </script>
  <?php endif; ?>
  <?php else: ?>
    <div class="pt-empty"><p>Este site ainda não tem bibliotecas.</p></div>
  <?php endif; ?>

  <?php if ($canManage): ?>
  <dialog id="dlgLib" class="pt-dialog"><form method="post"><?= $hidden('create_library') ?>
    <h2>Nova biblioteca de documentos</h2>
    <div class="sr-form-group"><label class="sr-label">Nome</label><input class="sr-input" name="name" required maxlength="160" placeholder="Ex.: Contratos, Atas, Projetos"></div>
    <div class="sr-form-group"><label class="sr-label">Descrição</label><input class="sr-input" name="description" maxlength="255"></div>
    <div class="pt-dialog-actions"><button type="button" class="sr-btn sr-btn-secondary" onclick="this.closest('dialog').close()">Cancelar</button><button class="sr-btn sr-btn-primary">Criar</button></div>
  </form></dialog>
  <?php endif; ?>

<?php
/* =====================================================================
 * NOTÍCIAS
 * ===================================================================== */
elseif ($page === 'news'):
    $editParam = (string)($_GET['edit'] ?? '');
    $viewId = (int)($_GET['id'] ?? 0);
    if ($editParam !== '' && $canEdit):
        $n = $editParam === 'new' ? null : $getNews((int)$editParam);
        if ($n && !$canManage && (int)$n['author_id'] !== (int)$user['id']) $n = null; ?>
  <div class="pt-page-head"><div><h1><?= $n ? 'Editar notícia' : 'Nova notícia' ?></h1></div></div>
  <section class="pt-panel" style="max-width: 820px;">
    <form method="post" enctype="multipart/form-data">
      <?= $hidden('save_news', ['news' => $n['id'] ?? 0]) ?>
      <div class="sr-form-group"><label class="sr-label">Título</label><input class="sr-input" name="title" required maxlength="200" value="<?= e($n['title'] ?? '') ?>"></div>
      <div class="sr-form-group"><label class="sr-label">Texto</label><textarea class="sr-input" name="body" rows="12" required><?= e($n['body'] ?? '') ?></textarea><div class="pt-muted pt-small">Texto simples; quebras de linha são mantidas e links http(s) viram clicáveis.</div></div>
      <div class="sr-form-group"><label class="sr-label">Imagem de capa (opcional)</label><input class="sr-input" type="file" name="cover" accept="image/png,image/jpeg,image/gif,image/webp">
        <?php if (!empty($n['cover_stored_name'])): ?><label class="pt-radio"><input type="checkbox" name="remove_cover" value="1"> Remover capa atual</label><?php endif; ?></div>
      <div class="pt-dialog-actions"><a class="sr-btn sr-btn-secondary" href="<?= e($url('news')) ?>">Cancelar</a><button class="sr-btn sr-btn-primary">Publicar</button></div>
    </form>
  </section>
<?php
    elseif ($viewId && ($n = $getNews($viewId))):
        $bodyHtml = preg_replace('#(https?://[^\s<]+)#', '<a href="$1" target="_blank" rel="noopener">$1</a>', nl2br(e((string)$n['body']))); ?>
  <article class="pt-panel pt-article">
    <a href="<?= e($url('news')) ?>" class="pt-small">← Todas as notícias</a>
    <?php if ($n['cover_stored_name']): ?><img class="pt-article-cover" src="portal_file.php?news=<?= (int)$n['id'] ?>" alt=""><?php endif; ?>
    <h1><?= e($n['title']) ?></h1>
    <div class="pt-muted pt-small"><?= e((string)$n['author_name']) ?> · <?= e(portal_fmt_date($n['created_at'])) ?><?= $n['updated_at'] && $n['updated_at'] !== $n['created_at'] ? ' · editada' : '' ?></div>
    <div class="pt-article-body"><?= $bodyHtml ?></div>
    <?php if ($canManage || ($canEdit && (int)$n['author_id'] === (int)$user['id'])): ?>
      <div class="pt-dialog-actions" style="justify-content: flex-start;">
        <a class="sr-btn sr-btn-secondary sr-btn-sm" href="<?= e($url('news', ['edit' => $n['id']])) ?>">✎ Editar</a>
        <form method="post" onsubmit="return confirm('Excluir esta notícia?')"><?= $hidden('delete_news', ['news' => $n['id']]) ?><button class="sr-btn sr-btn-danger sr-btn-sm">Excluir</button></form>
      </div>
    <?php endif; ?>
  </article>
<?php
    else:
        $all = $pdo->prepare('SELECT n.*, u.name AS author_name FROM portal_news n LEFT JOIN users u ON u.id = n.author_id WHERE n.portal_id = ? ORDER BY n.created_at DESC, n.id DESC');
        $all->execute([$pid]);
        $all = $all->fetchAll(); ?>
  <div class="pt-page-head">
    <div><h1>Notícias</h1><p class="pt-muted">Comunicados e novidades do site.</p></div>
    <?php if ($canEdit): ?><a class="sr-btn sr-btn-primary" href="<?= e($url('news', ['edit' => 'new'])) ?>">+ Nova notícia</a><?php endif; ?>
  </div>
  <?php if (!$all): ?><div class="pt-empty"><div style="font-size:2.5rem">📰</div><p class="pt-muted">Nenhuma notícia publicada.</p></div><?php endif; ?>
  <div class="pt-news-list">
  <?php foreach ($all as $n): ?>
    <a class="pt-news-row" href="<?= e($url('news', ['id' => $n['id']])) ?>">
      <?php if ($n['cover_stored_name']): ?><img src="portal_file.php?news=<?= (int)$n['id'] ?>" alt="" loading="lazy"><?php else: ?><div class="pt-news-nocover">📰</div><?php endif; ?>
      <div>
        <div class="pt-item-title"><?= e($n['title']) ?></div>
        <div class="pt-muted pt-small"><?= e((string)$n['author_name']) ?> · <?= e(portal_fmt_date($n['created_at'])) ?></div>
        <div class="pt-muted pt-clamp"><?= e(mb_strimwidth((string)$n['body'], 0, 220, '…')) ?></div>
      </div>
    </a>
  <?php endforeach; ?>
  </div>
<?php
    endif;

/* =====================================================================
 * CONVERSAS
 * ===================================================================== */
elseif ($page === 'chat'):
    $chs = $pdo->prepare('SELECT * FROM portal_channels WHERE portal_id = ? ORDER BY id');
    $chs->execute([$pid]);
    $chs = $chs->fetchAll();
    $ch = $getChannel((int)($_GET['channel'] ?? 0)) ?? ($chs[0] ?? null);
    $msgs = [];
    if ($ch) {
        $st = $pdo->prepare('SELECT id, user_id, display_name, message, created_at FROM portal_messages WHERE channel_id = ? ORDER BY id DESC LIMIT 100');
        $st->execute([$ch['id']]);
        $msgs = array_reverse($st->fetchAll());
    }
?>
  <div class="pt-chat-layout">
    <aside class="pt-panel pt-channels">
      <div class="pt-panel-head"><h2>Canais</h2><?php if ($canEdit): ?><button class="sr-btn sr-btn-secondary sr-btn-sm" onclick="document.getElementById('dlgCh').showModal()">+</button><?php endif; ?></div>
      <?php foreach ($chs as $c): ?>
        <a class="pt-channel<?= $ch && (int)$ch['id'] === (int)$c['id'] ? ' on' : '' ?>" href="<?= e($url('chat', ['channel' => $c['id']])) ?>"># <?= e($c['name']) ?></a>
      <?php endforeach; ?>
    </aside>
    <?php if ($ch): ?>
    <section class="pt-panel pt-chat">
      <div class="pt-panel-head">
        <div><h2># <?= e($ch['name']) ?></h2><?php if ($ch['description']): ?><div class="pt-muted pt-small"><?= e($ch['description']) ?></div><?php endif; ?></div>
        <?php if ($canManage && count($chs) > 1): ?><form method="post" onsubmit="return confirm('Excluir o canal e todas as mensagens?')"><?= $hidden('delete_channel', ['channel' => $ch['id']]) ?><button class="sr-btn sr-btn-danger sr-btn-sm">Excluir canal</button></form><?php endif; ?>
      </div>
      <div class="pt-chat-messages" id="ptMsgs">
        <?php foreach ($msgs as $m): ?>
          <div class="pt-msg<?= (int)$m['user_id'] === (int)$user['id'] ? ' mine' : '' ?>" data-id="<?= (int)$m['id'] ?>">
            <div class="pt-msg-meta"><strong><?= e($m['display_name']) ?></strong> <span><?= e(portal_fmt_date($m['created_at'])) ?></span></div>
            <div class="pt-msg-text"><?= nl2br(e($m['message'])) ?></div>
          </div>
        <?php endforeach; ?>
        <?php if (!$msgs): ?><p class="pt-muted" id="ptNoMsgs" style="text-align:center;">Nenhuma mensagem neste canal. Comece a conversa!</p><?php endif; ?>
      </div>
      <form method="post" class="pt-chat-form" id="ptChatForm">
        <?= $hidden('send_message', ['channel' => $ch['id']]) ?>
        <textarea class="sr-input" name="message" rows="2" placeholder="Escreva uma mensagem em #<?= e($ch['name']) ?> (Enter envia, Shift+Enter quebra linha)" required maxlength="4000"></textarea>
        <button class="sr-btn sr-btn-primary">Enviar</button>
      </form>
    </section>
    <script>
    (function () {
      var box = document.getElementById('ptMsgs'), form = document.getElementById('ptChatForm');
      var ta = form.querySelector('textarea'), me = <?= (int)$user['id'] ?>;
      var api = 'portal_chat.php?site=<?= e(rawurlencode($portal['slug'])) ?>&channel=<?= (int)$ch['id'] ?>';
      var csrf = <?= json_encode($csrf) ?>;
      function lastId() { var els = box.querySelectorAll('.pt-msg'); return els.length ? els[els.length - 1].dataset.id : 0; }
      function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML.replace(/\n/g, '<br>'); }
      function add(m) {
        if (box.querySelector('.pt-msg[data-id="' + m.id + '"]')) return;
        var n = document.getElementById('ptNoMsgs'); if (n) n.remove();
        var near = box.scrollHeight - box.scrollTop - box.clientHeight < 80;
        var el = document.createElement('div');
        el.className = 'pt-msg' + (m.user_id == me ? ' mine' : '');
        el.dataset.id = m.id;
        el.innerHTML = '<div class="pt-msg-meta"><strong>' + esc(m.display_name) + '</strong> <span>' + esc(m.created_at_fmt) + '</span></div><div class="pt-msg-text">' + esc(m.message) + '</div>';
        box.appendChild(el);
        if (near || m.user_id == me) box.scrollTop = box.scrollHeight;
      }
      function poll() {
        fetch(api + '&after=' + lastId(), { credentials: 'same-origin' }).then(function (r) { return r.json(); })
          .then(function (j) { (j.messages || []).forEach(add); }).catch(function () {});
      }
      box.scrollTop = box.scrollHeight;
      setInterval(poll, 3000);
      ta.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); } });
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = ta.value.trim(); if (!text) return;
        ta.value = '';
        var fd = new FormData(); fd.append('message', text); fd.append('csrf', csrf);
        fetch(api, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); })
          .then(function (j) { if (j.message) add(j.message); else if (j.error) { alert(j.error); ta.value = text; } })
          .catch(function () { ta.value = text; });
      });
    })();
    </script>
    <?php endif; ?>
  </div>
  <?php if ($canEdit): ?>
  <dialog id="dlgCh" class="pt-dialog"><form method="post"><?= $hidden('create_channel') ?>
    <h2>Novo canal</h2>
    <div class="sr-form-group"><label class="sr-label">Nome</label><input class="sr-input" name="name" required maxlength="80" placeholder="Ex.: projetos, avisos, suporte"></div>
    <div class="sr-form-group"><label class="sr-label">Descrição</label><input class="sr-input" name="description" maxlength="255"></div>
    <div class="pt-dialog-actions"><button type="button" class="sr-btn sr-btn-secondary" onclick="this.closest('dialog').close()">Cancelar</button><button class="sr-btn sr-btn-primary">Criar</button></div>
  </form></dialog>
  <?php endif; ?>

<?php
/* =====================================================================
 * CONFERÊNCIAS
 * ===================================================================== */
elseif ($page === 'rooms'):
    $rooms = $roomsQuery();
    $linkable = [];
    if ($canEdit) {
        $sql = "SELECT r.id, r.name, r.status FROM rooms r WHERE r.status IN ('open', 'scheduled')
                AND NOT EXISTS (SELECT 1 FROM portal_rooms pr WHERE pr.portal_id = ? AND pr.room_id = r.id)";
        $params = [$pid];
        if (!portal_is_sysadmin($user)) {
            $sql .= ' AND (r.owner_user_id = ? OR EXISTS (SELECT 1 FROM room_admins ra WHERE ra.room_id = r.id AND ra.user_id = ?))';
            $params[] = $user['id'];
            $params[] = $user['id'];
        }
        $st = $pdo->prepare($sql . ' ORDER BY r.id DESC LIMIT 200');
        $st->execute($params);
        $linkable = $st->fetchAll();
    }
?>
  <div class="pt-page-head">
    <div><h1>Conferências</h1><p class="pt-muted">Salas de reunião do site. Todos os membros entram direto, sem sala de espera.</p></div>
    <?php if ($canEdit): ?>
    <div style="display:flex; gap:10px; flex-wrap:wrap;">
      <?php if ($linkable): ?><button class="sr-btn sr-btn-secondary" onclick="document.getElementById('dlgLink').showModal()">🔗 Vincular sala existente</button><?php endif; ?>
      <button class="sr-btn sr-btn-primary" onclick="document.getElementById('dlgRoom').showModal()">+ Nova conferência</button>
    </div>
    <?php endif; ?>
  </div>
  <section class="pt-panel">
    <?php if (!$rooms): ?><p class="pt-muted">Nenhuma conferência neste site ainda.</p><?php endif; ?>
    <?php foreach ($rooms as $r) $renderRoomCard($r); ?>
  </section>
  <?php if ($canEdit): ?>
  <dialog id="dlgRoom" class="pt-dialog"><form method="post"><?= $hidden('create_room') ?>
    <h2>Nova conferência</h2>
    <div class="sr-form-group"><label class="sr-label">Nome</label><input class="sr-input" name="name" required maxlength="120" placeholder="Ex.: Reunião semanal"></div>
    <div class="sr-form-group"><label class="sr-label">Descrição / pauta</label><textarea class="sr-input" name="description" rows="3"></textarea></div>
    <div class="sr-form-group"><label class="sr-label">Data e hora</label><input class="sr-input" type="datetime-local" name="starts_at"></div>
    <label class="pt-radio"><input type="checkbox" name="start_now" value="1"> Abrir a sala agora e entrar</label>
    <div class="pt-dialog-actions"><button type="button" class="sr-btn sr-btn-secondary" onclick="this.closest('dialog').close()">Cancelar</button><button class="sr-btn sr-btn-primary">Criar</button></div>
  </form></dialog>
  <?php if ($linkable): ?>
  <dialog id="dlgLink" class="pt-dialog"><form method="post"><?= $hidden('link_room') ?>
    <h2>Vincular sala existente</h2>
    <p class="pt-muted pt-small">Salas abertas ou agendadas que você administra.</p>
    <div class="sr-form-group"><select class="sr-input" name="room" required>
      <?php foreach ($linkable as $lr): ?><option value="<?= (int)$lr['id'] ?>"><?= e($lr['name']) ?> (<?= $lr['status'] === 'open' ? 'aberta' : 'agendada' ?>)</option><?php endforeach; ?>
    </select></div>
    <div class="pt-dialog-actions"><button type="button" class="sr-btn sr-btn-secondary" onclick="this.closest('dialog').close()">Cancelar</button><button class="sr-btn sr-btn-primary">Vincular</button></div>
  </form></dialog>
  <?php endif; endif; ?>

<?php
/* =====================================================================
 * MEMBROS
 * ===================================================================== */
elseif ($page === 'members'):
    $st = $pdo->prepare("SELECT m.user_id, m.role, m.created_at, u.name, u.email FROM portal_members m JOIN users u ON u.id = m.user_id WHERE m.portal_id = ?
                         ORDER BY CASE m.role WHEN 'owner' THEN 0 WHEN 'member' THEN 1 ELSE 2 END, u.name");
    $st->execute([$pid]);
    $members = $st->fetchAll();
    $groups = ['owner' => [], 'member' => [], 'visitor' => []];
    foreach ($members as $m) $groups[$m['role']][] = $m;
    $isMember = in_array((int)$user['id'], array_map('intval', array_column($members, 'user_id')), true);
    $candidates = [];
    if ($canManage) {
        $st = $pdo->prepare('SELECT name, email FROM users u WHERE active = 1 AND NOT EXISTS (SELECT 1 FROM portal_members m WHERE m.portal_id = ? AND m.user_id = u.id) ORDER BY name LIMIT 500');
        $st->execute([$pid]);
        $candidates = $st->fetchAll();
    }
    $groupDesc = [
        'owner' => 'Controle total: configurações, membros e conteúdo.',
        'member' => 'Editam documentos, notícias e conferências e participam das conversas.',
        'visitor' => 'Leem e baixam conteúdo, conversam e entram nas conferências.',
    ];
?>
  <div class="pt-page-head">
    <div><h1>Membros</h1><p class="pt-muted"><?= count($members) ?> pessoa(s) neste site<?= $portal['visibility'] === 'internal' ? '. Como o site é interno, qualquer usuário logado também pode entrar como visitante.' : '.' ?></p></div>
    <?php if ($isMember): ?><form method="post" onsubmit="return confirm('Sair deste site?')"><?= $hidden('leave') ?><button class="sr-btn sr-btn-secondary">Sair do site</button></form><?php endif; ?>
  </div>
  <?php if ($canManage): ?>
  <section class="pt-panel">
    <form method="post" class="pt-inline-form"><?= $hidden('add_member') ?>
      <input class="sr-input" name="email" list="ptUsers" placeholder="E-mail do usuário" required style="flex: 2 1 240px;">
      <datalist id="ptUsers"><?php foreach ($candidates as $c): ?><option value="<?= e($c['email']) ?>"><?= e($c['name']) ?></option><?php endforeach; ?></datalist>
      <select class="sr-input" name="role" style="flex: 1 1 140px;"><?php foreach (PORTAL_ROLES as $k => $v): ?><option value="<?= $k ?>"<?= $k === 'member' ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select>
      <button class="sr-btn sr-btn-primary">Adicionar</button>
    </form>
  </section>
  <?php endif; ?>
  <?php foreach ($groups as $g => $list): ?>
  <section class="pt-panel">
    <div class="pt-panel-head"><div><h2><?= e(PORTAL_ROLES[$g]) ?>s <span class="pt-count"><?= count($list) ?></span></h2><div class="pt-muted pt-small"><?= e($groupDesc[$g]) ?></div></div></div>
    <?php if (!$list): ?><p class="pt-muted pt-small">Ninguém neste grupo.</p><?php endif; ?>
    <?php foreach ($list as $m): ?>
      <div class="pt-item">
        <div class="sr-user-avatar"><?= e(mb_strtoupper(mb_substr((string)$m['name'], 0, 1))) ?></div>
        <div class="pt-item-main"><div class="pt-item-title"><?= e($m['name']) ?><?= (int)$m['user_id'] === (int)$user['id'] ? ' (você)' : '' ?></div><div class="pt-muted pt-small"><?= e($m['email']) ?></div></div>
        <?php if ($canManage): ?>
        <div class="pt-item-actions">
          <form method="post"><?= $hidden('set_role', ['user' => $m['user_id']]) ?>
            <select class="sr-input" name="role" onchange="this.form.submit()"><?php foreach (PORTAL_ROLES as $k => $v): ?><option value="<?= $k ?>"<?= $k === $m['role'] ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select>
          </form>
          <form method="post" onsubmit="return confirm('Remover este membro do site?')"><?= $hidden('remove_member', ['user' => $m['user_id']]) ?><button class="sr-btn sr-btn-secondary sr-btn-sm" title="Remover">✕</button></form>
        </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </section>
  <?php endforeach; ?>

<?php
/* =====================================================================
 * CONFIGURAÇÕES
 * ===================================================================== */
elseif ($page === 'settings'):
    $blocks = array_filter(explode(',', (string)$portal['home_blocks']));
?>
  <div class="pt-page-head"><div><h1>Configurações do site</h1><p class="pt-muted">Endereço: <code>portal_view.php?site=<?= e($portal['slug']) ?></code></p></div></div>
  <section class="pt-panel" style="max-width: 820px;">
    <form method="post"><?= $hidden('save_settings') ?>
      <div class="sr-form-group"><label class="sr-label">Nome do site</label><input class="sr-input" name="name" required maxlength="160" value="<?= e($portal['name']) ?>"></div>
      <div class="sr-form-group"><label class="sr-label">Descrição (aparece na página inicial)</label><textarea class="sr-input" name="description" rows="3"><?= e((string)$portal['description']) ?></textarea></div>
      <div class="sr-form-group"><label class="sr-label">Privacidade</label>
        <label class="pt-radio"><input type="radio" name="visibility" value="private"<?= $portal['visibility'] !== 'internal' ? ' checked' : '' ?>> <span><strong>Privado</strong>, só membros acessam</span></label>
        <label class="pt-radio"><input type="radio" name="visibility" value="internal"<?= $portal['visibility'] === 'internal' ? ' checked' : '' ?>> <span><strong>Interno</strong>, todos os usuários logados podem ver como visitantes</span></label>
      </div>
      <div class="sr-form-group"><label class="sr-label">Cor do site</label><input type="color" name="color" value="<?= e($portal['color']) ?>"></div>
      <div class="sr-form-group"><label class="sr-label">Blocos da página inicial</label>
        <?php foreach (PORTAL_HOME_BLOCKS as $k => $v): ?><label class="pt-radio"><input type="checkbox" name="blocks[]" value="<?= $k ?>"<?= in_array($k, $blocks, true) ? ' checked' : '' ?>> <?= e($v) ?></label><?php endforeach; ?>
      </div>
      <div class="sr-form-group"><label class="sr-label">Links rápidos</label>
        <textarea class="sr-input" name="quick_links" rows="4" placeholder="Um por linha:  Título | https://endereco"><?= e((string)$portal['quick_links']) ?></textarea>
        <div class="pt-muted pt-small">Formato: <code>Título | https://…</code>. Aceita endereços http(s) ou caminhos do próprio servidor.</div>
      </div>
      <div class="pt-dialog-actions" style="justify-content:flex-start;"><button class="sr-btn sr-btn-primary">Salvar</button></div>
    </form>
  </section>
  <section class="pt-panel pt-danger" style="max-width: 820px;">
    <h2>Arquivar site</h2>
    <p class="pt-muted">O site some da lista e deixa de ser acessível. Documentos e mensagens são mantidos no banco e podem ser restaurados por um administrador (portals.active = 1).</p>
    <form method="post" class="pt-inline-form" onsubmit="return confirm('Arquivar o site?')"><?= $hidden('archive_site') ?>
      <input class="sr-input" name="confirm" placeholder="Digite: <?= e($portal['name']) ?>" required style="flex: 1 1 260px;">
      <button class="sr-btn sr-btn-danger">Arquivar site</button>
    </form>
  </section>
<?php endif;

portal_layout_end();
