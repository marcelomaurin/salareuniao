<?php
declare(strict_types=1);

/*
 * Site do Portal (modelo SharePoint): Início, Documentos, Notícias, Conversas,
 * Conferências, Membros e Configurações.  portal_view.php?site=<slug>&p=<página>
 */

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/portal.php';
require __DIR__ . '/lib/portal_extensions.php';
require __DIR__ . '/lib/portal_task_charts.php';
header('Cache-Control: no-store');

$user = require_login();
portal_ensure_schema($pdo);
portal_versions_ensure_schema($pdo);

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
// Permissão por biblioteca, pasta e documento (lib/portal_acl.php)
$acl = portal_acl_context($pdo, $pid, $user, $role);
$docFolderId = static fn(array $d): ?int => isset($d['folder_id']) && $d['folder_id'] !== null ? (int)$d['folder_id'] : null;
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
$getList = static function (int $id) use ($pdo, $pid): ?array {
    $st = $pdo->prepare('SELECT * FROM portal_lists WHERE id = ? AND portal_id = ?');
    $st->execute([$id, $pid]);
    return $st->fetch() ?: null;
};
$getTask = static function (int $id) use ($pdo, $pid): ?array {
    $st = $pdo->prepare('SELECT * FROM portal_tasks WHERE id = ? AND portal_id = ?');
    $st->execute([$id, $pid]);
    return $st->fetch() ?: null;
};
$getWorkflow = static function (int $id) use ($pdo, $pid): ?array {
    $st = $pdo->prepare('SELECT * FROM portal_workflows WHERE id = ? AND portal_id = ?');
    $st->execute([$id, $pid]);
    return $st->fetch() ?: null;
};

/* ---------------- exportação direta (CSV / XLSX) ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $page === 'lists' && isset($_GET['export'])) {
    $expList = $getList((int)($_GET['list'] ?? 0));
    if ($expList) {
        $stIt = $pdo->prepare('SELECT * FROM portal_list_items WHERE list_id = ? ORDER BY id ASC');
        $stIt->execute([$expList['id']]);
        $expItems = $stIt->fetchAll();
        if ($_GET['export'] === 'xlsx') {
            portal_export_list_xlsx($expList, $expItems);
        }
        portal_export_list_csv($expList, $expItems);
    }
}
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
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $s) portal_delete_document($pdo, (int)$lib['id'], $pid, (string)$s);
                require_once __DIR__ . '/lib/docstore.php';
                try { docstore_delete_location(docstore_library_location($pdo, (int)$lib['id'])); } catch (Throwable $e) {}
                $stIds = $pdo->prepare('SELECT id FROM portal_documents WHERE library_id = ?');
                $stIds->execute([$lib['id']]);
                $libDocIds = $stIds->fetchAll(PDO::FETCH_COLUMN);
                portal_acl_forget($pdo, 'document', $libDocIds);
                portal_versions_forget($pdo, $pid, $libDocIds);
                $stIds = $pdo->prepare('SELECT id FROM portal_folders WHERE library_id = ?');
                $stIds->execute([$lib['id']]);
                portal_acl_forget($pdo, 'folder', $stIds->fetchAll(PDO::FETCH_COLUMN));
                portal_acl_forget($pdo, 'library', [(int)$lib['id']]);
                $pdo->prepare('DELETE FROM portal_documents WHERE library_id = ?')->execute([$lib['id']]);
                $pdo->prepare('DELETE FROM portal_folders WHERE library_id = ?')->execute([$lib['id']]);
                $pdo->prepare('DELETE FROM portal_libraries WHERE id = ?')->execute([$lib['id']]);
                audit_log('portal.library_delete', 'portal', $pid, ['library' => $lib['name']]);
                portal_redirect($url('docs'), 'Biblioteca excluída.');

            case 'create_folder':
                $lib = $getLibrary((int)($_POST['lib'] ?? 0));
                $parentId = (int)($_POST['folder'] ?? 0) ?: null;
                $parent = $parentId ? $getFolder($parentId) : null;
                $name = portal_clean_name((string)($_POST['name'] ?? ''));
                if (!$lib || $name === '' || ($parentId && (!$parent || (int)$parent['library_id'] !== (int)$lib['id']))) {
                    portal_redirect($back, '', 'Não foi possível criar a pasta.');
                }
                if (!portal_acl_can_edit($acl, (int)$lib['id'], $parentId)) portal_redirect($back, '', 'Você não tem permissão para editar este local.');
                $pdo->prepare('INSERT INTO portal_folders (library_id, parent_id, name, created_by) VALUES (?, ?, ?, ?)')
                    ->execute([$lib['id'], $parentId, $name, $user['id']]);
                portal_redirect($back, 'Pasta criada.');

            case 'rename_folder':
                $f = $getFolder((int)($_POST['target'] ?? 0));
                $name = portal_clean_name((string)($_POST['name'] ?? ''));
                if (!$f || $name === '') portal_redirect($back, '', 'Pasta inválida.');
                if (!portal_acl_can_edit($acl, (int)$f['library_id'], (int)$f['id'])) portal_redirect($back, '', 'Você não tem permissão para editar esta pasta.');
                $pdo->prepare('UPDATE portal_folders SET name = ? WHERE id = ?')->execute([$name, $f['id']]);
                portal_redirect($back, 'Pasta renomeada.');

            case 'delete_folder':
                $f = $getFolder((int)($_POST['target'] ?? 0));
                if (!$f) portal_redirect($back, '', 'Pasta inválida.');
                if (!portal_acl_can_delete_folder($pdo, $acl, (int)$f['library_id'], (int)$f['id'])) {
                    portal_redirect($back, '', 'Você não tem permissão para excluir esta pasta ou algo que está dentro dela.');
                }
                portal_delete_folder_tree($pdo, $pid, (int)$f['id']);
                audit_log('portal.folder_delete', 'portal', $pid, ['folder' => $f['name']]);
                portal_redirect($back, 'Pasta excluída com o seu conteúdo.');

            case 'upload':
                $lib = $getLibrary((int)($_POST['lib'] ?? 0));
                $folderId = (int)($_POST['folder'] ?? 0) ?: null;
                $folder = $folderId ? $getFolder($folderId) : null;
                if (!$lib || ($folderId && (!$folder || (int)$folder['library_id'] !== (int)$lib['id']))) {
                    portal_redirect($back, '', 'Biblioteca ou pasta inválida.');
                }
                if (!portal_acl_can_edit($acl, (int)$lib['id'], $folderId)) portal_redirect($back, '', 'Você não tem permissão para enviar arquivos para este local.');
                $files = array_filter(portal_uploaded_files('files'), static fn($f) => (int)$f['error'] !== UPLOAD_ERR_NO_FILE);
                if (!$files) portal_redirect($back, '', 'Selecione ao menos um arquivo (verifique também o limite de upload do PHP).');
                $ins = $pdo->prepare('INSERT INTO portal_documents (library_id, folder_id, original_name, stored_name, file_size, mime_type, uploaded_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())');
                $okCount = 0;
                $verCount = 0;
                $errors = [];
                // Arquivo com o mesmo nome na mesma pasta vira nova versão (como no SharePoint)
                $stSame = $pdo->prepare('SELECT * FROM portal_documents WHERE library_id = ? AND ' . ($folderId ? 'folder_id = ?' : 'folder_id IS NULL') . ' AND original_name = ? ORDER BY id LIMIT 1');
                foreach ($files as $f) {
                    try {
                        $cleanName = portal_clean_name((string)$f['name'], 255) ?: 'arquivo';
                        $stSame->execute($folderId ? [$lib['id'], $folderId, $cleanName] : [$lib['id'], $cleanName]);
                        $same = $stSame->fetch();
                        if ($same && portal_acl_can_edit_doc($acl, $same)) {
                            if ((int)$f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Falha no envio de "' . $f['name'] . '" (código ' . (int)$f['error'] . ').');
                            if ((int)$f['size'] > portal_max_upload_bytes()) throw new RuntimeException('"' . $f['name'] . '" excede o tamanho máximo permitido.');
                            $no = portal_versions_replace($pdo, $pid, $same, (string)$f['tmp_name'], true, (int)$user['id'], null);
                            audit_log('portal.doc_new_version', 'portal', $pid, ['document_id' => (int)$same['id'], 'name' => $same['original_name'], 'version' => $no]);
                            $verCount++;
                            continue;
                        }
                        [$stored, $mime, $size] = portal_store_document($pdo, (int)$lib['id'], $f);
                        $ins->execute([$lib['id'], $folderId, $cleanName, $stored, $size, $mime, $user['id']]);
                        $okCount++;
                    } catch (RuntimeException $ex) {
                        $errors[] = $ex->getMessage();
                    }
                }
                audit_log('portal.upload', 'portal', $pid, ['count' => $okCount, 'new_versions' => $verCount]);
                $msg = trim(($okCount ? $okCount . ' arquivo(s) enviado(s). ' : '') . ($verCount ? $verCount . ' arquivo(s) com o mesmo nome viraram nova versão.' : ''));
                portal_redirect($back, $msg, implode(' ', $errors));

            /* ----- Versões ----- */
            case 'new_version':
                $d = $getDoc((int)($_POST['target'] ?? 0));
                if (!$d) portal_redirect($back, '', 'Documento inválido.');
                if (!portal_acl_can_edit_doc($acl, $d)) portal_redirect($back, '', 'Você não tem permissão para editar este documento.');
                $verBack = $url('docs', array_filter(['lib' => (int)$d['library_id'], 'folder' => $docFolderId($d), 'versions' => (int)$d['id']]));
                $vf = portal_uploaded_files('file')[0] ?? null;
                if (!$vf || (int)$vf['error'] === UPLOAD_ERR_NO_FILE) portal_redirect($verBack, '', 'Selecione o arquivo da nova versão.');
                if ((int)$vf['error'] !== UPLOAD_ERR_OK) portal_redirect($verBack, '', 'Falha no envio do arquivo (código ' . (int)$vf['error'] . ').');
                if ((int)$vf['size'] > portal_max_upload_bytes()) portal_redirect($verBack, '', 'O arquivo excede o tamanho máximo permitido.');
                try {
                    $no = portal_versions_replace($pdo, $pid, $d, (string)$vf['tmp_name'], true, (int)$user['id'], trim((string)($_POST['comment'] ?? '')));
                } catch (Throwable $ex) {
                    portal_redirect($verBack, '', $ex->getMessage());
                }
                audit_log('portal.doc_new_version', 'portal', $pid, ['document_id' => (int)$d['id'], 'name' => $d['original_name'], 'version' => $no]);
                portal_redirect($verBack, 'Versão ' . $no . ' enviada. A anterior ficou no histórico.');

            case 'restore_version':
            case 'delete_version':
                $d = $getDoc((int)($_POST['target'] ?? 0));
                if (!$d) portal_redirect($back, '', 'Documento inválido.');
                $verNo = (int)($_POST['version'] ?? 0);
                $verBack = $url('docs', array_filter(['lib' => (int)$d['library_id'], 'folder' => $docFolderId($d), 'versions' => (int)$d['id']]));
                if ($action === 'delete_version') {
                    $needManage();
                    portal_versions_delete($pdo, $pid, (int)$d['id'], $verNo);
                    audit_log('portal.doc_version_delete', 'portal', $pid, ['document_id' => (int)$d['id'], 'name' => $d['original_name'], 'version' => $verNo]);
                    portal_redirect($verBack, 'Versão ' . $verNo . ' excluída do histórico.');
                }
                if (!portal_acl_can_edit_doc($acl, $d)) portal_redirect($verBack, '', 'Você não tem permissão para editar este documento.');
                try {
                    $no = portal_versions_restore($pdo, $pid, $d, $verNo, (int)$user['id']);
                } catch (Throwable $ex) {
                    portal_redirect($verBack, '', $ex->getMessage());
                }
                audit_log('portal.doc_version_restore', 'portal', $pid, ['document_id' => (int)$d['id'], 'name' => $d['original_name'], 'from_version' => $verNo, 'version' => $no]);
                portal_redirect($verBack, 'Versão ' . $verNo . ' restaurada como versão ' . $no . '.');

            case 'rename_doc':
                $d = $getDoc((int)($_POST['target'] ?? 0));
                $name = portal_clean_name((string)($_POST['name'] ?? ''), 255);
                if (!$d || $name === '') portal_redirect($back, '', 'Documento inválido.');
                if (!portal_acl_can_edit_doc($acl, $d)) portal_redirect($back, '', 'Você não tem permissão para editar este documento.');
                // Nome real no disco acompanha o nome exibido (padrão TAI_DOCFILESMANAGER)
                require_once __DIR__ . '/lib/docstore.php';
                $newStored = '';
                try { $newStored = docstore_rename(docstore_library_location($pdo, (int)$d['library_id']), (string)$d['stored_name'], $name); } catch (Throwable $e) {}
                $pdo->prepare('UPDATE portal_documents SET original_name = ?, stored_name = ?, updated_at = NOW() WHERE id = ?')
                    ->execute([$name, $newStored !== '' ? $newStored : (string)$d['stored_name'], $d['id']]);
                portal_redirect($back, 'Documento renomeado.');

            case 'move_doc':
                $d = $getDoc((int)($_POST['target'] ?? 0));
                $dest = (int)($_POST['dest'] ?? 0) ?: null;
                $destF = $dest ? $getFolder($dest) : null;
                if (!$d || ($dest && (!$destF || (int)$destF['library_id'] !== (int)$d['library_id']))) {
                    portal_redirect($back, '', 'Destino inválido.');
                }
                if (!portal_acl_can_edit_doc($acl, $d) || !portal_acl_can_edit($acl, (int)$d['library_id'], $dest)) {
                    portal_redirect($back, '', 'Você não tem permissão para mover este documento para esse local.');
                }
                $pdo->prepare('UPDATE portal_documents SET folder_id = ?, updated_at = NOW() WHERE id = ?')->execute([$dest, $d['id']]);
                portal_redirect($back, 'Documento movido.');

            case 'delete_doc':
                $d = $getDoc((int)($_POST['target'] ?? 0));
                if (!$d) portal_redirect($back, '', 'Documento inválido.');
                if (!portal_acl_can_edit_doc($acl, $d)) portal_redirect($back, '', 'Você não tem permissão para excluir este documento.');
                portal_delete_document($pdo, (int)$d['library_id'], $pid, (string)$d['stored_name']);
                $pdo->prepare('DELETE FROM portal_documents WHERE id = ?')->execute([$d['id']]);
                portal_acl_forget($pdo, 'document', [(int)$d['id']]);
                portal_versions_forget($pdo, $pid, [(int)$d['id']]);
                audit_log('portal.doc_delete', 'portal', $pid, ['name' => $d['original_name']]);
                portal_redirect($back, 'Documento excluído.');

            /* ----- Permissões de biblioteca, pasta e documento ----- */
            case 'acl_restrict':
            case 'acl_inherit':
            case 'acl_grant':
            case 'acl_revoke':
                $needManage();
                $aclType = (string)($_POST['acl_type'] ?? '');
                $aclId = (int)($_POST['acl_id'] ?? 0);
                $aclObj = match ($aclType) {
                    'library' => $getLibrary($aclId),
                    'folder' => $getFolder($aclId),
                    'document' => $getDoc($aclId),
                    default => null,
                };
                if (!$aclObj) portal_redirect($back, '', 'Item inválido.');
                $aclName = (string)($aclObj['name'] ?? $aclObj['original_name'] ?? '');
                $aclBack = $url('docs', array_filter([
                    'lib' => (int)($_POST['lib'] ?? 0) ?: null,
                    'folder' => (int)($_POST['folder'] ?? 0) ?: null,
                    'perm' => $aclType . ':' . $aclId,
                ]));
                if ($action === 'acl_restrict') {
                    portal_acl_restrict($pdo, $pid, $aclType, $aclId, (int)$user['id'], !empty($_POST['copy_members']));
                    audit_log('portal.acl_restrict', 'portal', $pid, ['type' => $aclType, 'id' => $aclId, 'name' => $aclName]);
                    portal_redirect($aclBack, 'Acesso restrito: agora só entram as pessoas listadas e os proprietários do site.');
                }
                if ($action === 'acl_inherit') {
                    portal_acl_inherit($pdo, $aclType, $aclId);
                    audit_log('portal.acl_inherit', 'portal', $pid, ['type' => $aclType, 'id' => $aclId, 'name' => $aclName]);
                    portal_redirect($aclBack, 'O item voltou a seguir as permissões de onde ele está.');
                }
                $grantUser = (int)($_POST['user_id'] ?? 0);
                $stMem = $pdo->prepare('SELECT 1 FROM portal_members WHERE portal_id = ? AND user_id = ?');
                $stMem->execute([$pid, $grantUser]);
                if (!$stMem->fetchColumn()) portal_redirect($aclBack, '', 'Escolha um membro do site. Para liberar outra pessoa, adicione-a antes ao site.');
                if (!portal_acl_is_restricted($acl, $aclType, $aclId)) portal_redirect($aclBack, '', 'Restrinja o acesso ao item antes de escolher as pessoas.');
                if ($action === 'acl_grant') {
                    $access = ($_POST['access'] ?? '') === 'edit' ? 'edit' : 'read';
                    portal_acl_grant($pdo, $pid, $aclType, $aclId, $grantUser, $access, (int)$user['id']);
                    audit_log('portal.acl_grant', 'portal', $pid, ['type' => $aclType, 'id' => $aclId, 'name' => $aclName, 'user_id' => $grantUser, 'access' => $access]);
                    portal_redirect($aclBack, 'Permissão salva.');
                }
                portal_acl_revoke($pdo, $aclType, $aclId, $grantUser);
                audit_log('portal.acl_revoke', 'portal', $pid, ['type' => $aclType, 'id' => $aclId, 'name' => $aclName, 'user_id' => $grantUser]);
                portal_redirect($aclBack, 'Acesso removido.');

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
                if ($name === '') portal_redirect($back, '', 'Informe o nome da conversa/canal.');
                $isGeneral = (($_POST['scope'] ?? 'general') === 'specific') ? 0 : 1;
                $memberIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['member_ids'] ?? [])), static fn($id) => $id > 0)));
                if ($isGeneral === 0 && !$memberIds) {
                    portal_redirect($back, '', 'Selecione ao menos uma pessoa do grupo para a conversa específica.');
                }
                $pdo->prepare('INSERT INTO portal_channels (portal_id, name, description, is_general, created_by) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$pid, $name, mb_substr(trim((string)($_POST['description'] ?? '')), 0, 255), $isGeneral, $user['id']]);
                $newChId = portal_last_id($pdo, 'portal_channels');
                if ($isGeneral === 0) {
                    $memberIds[] = (int)$user['id'];
                    $memberIds = array_values(array_unique($memberIds));
                    $stChM = $pdo->prepare('INSERT INTO portal_channel_members (channel_id, user_id) VALUES (?, ?)');
                    foreach ($memberIds as $mid) {
                        $stChM->execute([$newChId, $mid]);
                    }
                }
                portal_redirect($url('chat', ['channel' => $newChId]), $isGeneral ? 'Canal geral criado.' : 'Conversa específica criada.');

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
                if ($ch && $msg !== '' && portal_user_can_access_channel($pdo, $ch, (int)$user['id'])) {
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
                if (!portal_is_sysadmin($user)) portal_redirect($back, '', 'Somente o administrador do sistema pode adicionar membros.');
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
                if ($action !== 'leave' && !portal_is_sysadmin($user)) {
                    portal_redirect($back, '', 'Somente o administrador do sistema pode alterar ou remover membros.');
                }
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

            case 'call_member':
                $targetId = (int)($_POST['target_user_id'] ?? 0);
                $callType = ($_POST['call_type'] ?? 'video') === 'audio' ? 'audio' : 'video';
                if ($targetId <= 0 || $targetId === (int)$user['id']) {
                    portal_redirect($back, '', 'Membro inválido para chamada.');
                }
                $stTarget = $pdo->prepare('SELECT id, name, email FROM users WHERE id = ? AND active = 1 LIMIT 1');
                $stTarget->execute([$targetId]);
                $target = $stTarget->fetch();
                if (!$target) portal_redirect($back, '', 'Usuário não encontrado.');

                $roomTitle = ($callType === 'audio' ? 'Ligação tel. · ' : 'Video Chamada · ') . $target['name'];
                $joinToken = bin2hex(random_bytes(32));
                $pdo->prepare("INSERT INTO rooms (owner_user_id, name, description, status, starts_at, join_token) VALUES (?, ?, ?, 'open', NOW(), ?)")
                    ->execute([$user['id'], mb_substr($roomTitle, 0, 160), 'Chamada iniciada pelo Portal ' . $portal['name'], $joinToken]);
                $newRoomId = portal_last_id($pdo, 'rooms');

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
                        ->execute([$user['id'], $targetId, $dmText]);
                } catch (Throwable $e) {}

                header('Location: room.php?token=' . urlencode($hostToken) . ($callType === 'audio' ? '&audio=1' : ''));
                exit;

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

            /* ----- Listas (Excel / Autogerenciadas) ----- */
            case 'create_list':
                $needEdit();
                $name = portal_clean_name((string)($_POST['name'] ?? ''));
                $colsRaw = trim((string)($_POST['columns'] ?? ''));
                if ($name === '') portal_redirect($back, '', 'Informe o nome da lista.');
                $cols = array_values(array_filter(array_map('trim', explode(',', $colsRaw)), static fn($c) => $c !== ''));
                if (!$cols) $cols = ['Título', 'Descrição', 'Status'];
                $pdo->prepare('INSERT INTO portal_lists (portal_id, name, description, columns_json, created_by) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$pid, $name, mb_substr(trim((string)($_POST['description'] ?? '')), 0, 255), json_encode($cols, JSON_UNESCAPED_UNICODE), $user['id']]);
                portal_redirect($url('lists', ['list' => portal_last_id($pdo, 'portal_lists')]), 'Lista criada.');

            case 'import_excel':
                $needEdit();
                $files = portal_uploaded_files('spreadsheet');
                if (!$files || (int)($files[0]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    portal_redirect($back, '', 'Selecione um arquivo Excel (.xlsx) ou CSV (.csv).');
                }
                $sheetFilter = trim((string)($_POST['sheet_name'] ?? ''));
                $customName = portal_clean_name((string)($_POST['list_name'] ?? ''));
                $sheets = portal_parse_spreadsheet((string)$files[0]['tmp_name'], (string)$files[0]['name'], $sheetFilter);
                if (!$sheets) {
                    portal_redirect($back, '', 'Nenhuma aba com dados encontrada na planilha.');
                }
                $createdIds = [];
                $pdo->beginTransaction();
                foreach ($sheets as $idx => $sh) {
                    $listName = ($customName !== '' && count($sheets) === 1) ? $customName : portal_clean_name((string)$sh['name']);
                    if ($listName === '') $listName = 'Lista ' . ($idx + 1);
                    $pdo->prepare('INSERT INTO portal_lists (portal_id, name, description, columns_json, created_by) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$pid, $listName, 'Importada de ' . portal_clean_name((string)$files[0]['name']), json_encode($sh['headers'], JSON_UNESCAPED_UNICODE), $user['id']]);
                    $newListId = portal_last_id($pdo, 'portal_lists');
                    $createdIds[] = $newListId;
                    $stIns = $pdo->prepare('INSERT INTO portal_list_items (list_id, data_json, created_by) VALUES (?, ?, ?)');
                    foreach ($sh['rows'] as $row) {
                        $stIns->execute([$newListId, json_encode($row, JSON_UNESCAPED_UNICODE), $user['id']]);
                    }
                }
                $pdo->commit();
                portal_redirect($url('lists', ['list' => $createdIds[0]]), count($createdIds) . ' lista(s) criada(s) a partir da planilha.');

            case 'delete_list':
                $needManage();
                $lst = $getList((int)($_POST['list'] ?? 0));
                if (!$lst) portal_redirect($back, '', 'Lista inválida.');
                $pdo->prepare('DELETE FROM portal_lists WHERE id = ?')->execute([$lst['id']]);
                portal_redirect($url('lists'), 'Lista excluída.');

            case 'add_list_column':
                $needEdit();
                $lst = $getList((int)($_POST['list'] ?? 0));
                $col = trim((string)($_POST['column_name'] ?? ''));
                if (!$lst || $col === '') portal_redirect($back, '', 'Informe o nome da coluna.');
                $cols = json_decode((string)$lst['columns_json'], true);
                if (!is_array($cols)) $cols = [];
                if (!in_array($col, $cols, true)) {
                    $cols[] = mb_substr($col, 0, 80);
                    $pdo->prepare('UPDATE portal_lists SET columns_json = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                        ->execute([json_encode($cols, JSON_UNESCAPED_UNICODE), $lst['id']]);
                }
                portal_redirect($url('lists', ['list' => $lst['id']]), 'Coluna adicionada.');

            case 'add_list_item':
                $needEdit();
                $lst = $getList((int)($_POST['list'] ?? 0));
                if (!$lst) portal_redirect($back, '', 'Lista inválida.');
                $cols = json_decode((string)$lst['columns_json'], true) ?: [];
                $row = [];
                foreach ($cols as $idx => $c) {
                    $row[$c] = trim((string)($_POST['col_' . $idx] ?? ''));
                }
                $pdo->prepare('INSERT INTO portal_list_items (list_id, data_json, created_by) VALUES (?, ?, ?)')
                    ->execute([$lst['id'], json_encode($row, JSON_UNESCAPED_UNICODE), $user['id']]);
                portal_trigger_workflows($pdo, $config, $portal, $user, 'list_item_created', [
                    'list_id' => (int)$lst['id'],
                    'lista'   => (string)$lst['name'],
                    'item'    => implode(' | ', array_filter($row, static fn($v) => $v !== '')),
                ]);
                portal_redirect($url('lists', ['list' => $lst['id']]), 'Item adicionado.');

            case 'update_list_item':
                $needEdit();
                $lst = $getList((int)($_POST['list'] ?? 0));
                $itemId = (int)($_POST['item_id'] ?? 0);
                if (!$lst || $itemId <= 0) portal_redirect($back, '', 'Item inválido.');
                $cols = json_decode((string)$lst['columns_json'], true) ?: [];
                $row = [];
                foreach ($cols as $idx => $c) {
                    $row[$c] = trim((string)($_POST['col_' . $idx] ?? ''));
                }
                $pdo->prepare('UPDATE portal_list_items SET data_json = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND list_id = ?')
                    ->execute([json_encode($row, JSON_UNESCAPED_UNICODE), $user['id'], $itemId, $lst['id']]);
                portal_trigger_workflows($pdo, $config, $portal, $user, 'list_item_updated', [
                    'list_id' => (int)$lst['id'],
                    'lista'   => (string)$lst['name'],
                    'item'    => implode(' | ', array_filter($row, static fn($v) => $v !== '')),
                ]);
                portal_redirect($url('lists', ['list' => $lst['id']]), 'Item atualizado.');

            case 'delete_list_item':
                $needEdit();
                $lst = $getList((int)($_POST['list'] ?? 0));
                $itemId = (int)($_POST['item_id'] ?? 0);
                if ($lst && $itemId > 0) {
                    $pdo->prepare('DELETE FROM portal_list_items WHERE id = ? AND list_id = ?')->execute([$itemId, $lst['id']]);
                }
                portal_redirect($url('lists', ['list' => $lst['id'] ?? 0]), 'Item removido.');

            /* ----- Tarefas ----- */
            case 'create_task':
                $needEdit();
                $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 200);
                if ($title === '') portal_redirect($back, '', 'Informe o título da tarefa.');
                $assignedTo = (int)($_POST['assigned_to'] ?? 0) ?: null;
                $workflowId = (int)($_POST['workflow_id'] ?? 0) ?: null;
                if ($workflowId && !$getWorkflow($workflowId)) $workflowId = null;
                $dependsOn = (int)($_POST['depends_on_task_id'] ?? 0) ?: null;
                if ($dependsOn && !$getTask($dependsOn)) $dependsOn = null;
                $isPlanned = ((int)($_POST['is_planned'] ?? 1)) === 1 ? 1 : 0;
                $priority = array_key_exists((string)($_POST['priority'] ?? ''), PORTAL_TASK_PRIORITIES) ? (string)$_POST['priority'] : 'media';
                $progress = max(0, min(100, (int)($_POST['progress'] ?? 0)));
                $startDate = mb_substr(trim((string)($_POST['start_date'] ?? '')), 0, 20) ?: null;
                $dueDate = mb_substr(trim((string)($_POST['due_date'] ?? '')), 0, 20) ?: null;
                $estHours = max(0.0, (float)str_replace(',', '.', (string)($_POST['estimated_hours'] ?? 0)));
                $estCost = max(0.0, (float)str_replace(',', '.', (string)($_POST['estimated_cost'] ?? 0)));
                $desc = trim((string)($_POST['description'] ?? ''));
                $pdo->prepare('INSERT INTO portal_tasks (portal_id, title, description, assigned_to, workflow_id, depends_on_task_id, is_planned, priority, status, progress, start_date, due_date, estimated_hours, estimated_cost, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$pid, $title, $desc, $assignedTo, $workflowId, $dependsOn, $isPlanned, $priority, 'pendente', $progress, $startDate, $dueDate, $estHours, $estCost, $user['id']]);
                $newTaskId = portal_last_id($pdo, 'portal_tasks');
                $attachedCnt = portal_attach_files_to_task($pdo, $pid, $newTaskId, $user, portal_uploaded_files('task_docs'));
                portal_trigger_workflows($pdo, $config, $portal, $user, 'task_created', ['tarefa' => $title]);
                if ($workflowId) {
                    $linkedWf = $getWorkflow($workflowId);
                    if ($linkedWf && (string)$linkedWf['trigger_type'] !== 'task_created') {
                        portal_execute_workflow($pdo, $config, $portal, $user, $linkedWf, ['tarefa' => $title]);
                    }
                }
                $retTab = in_array((string)($_POST['tab'] ?? ''), ['list', 'day', 'board'], true) ? (string)$_POST['tab'] : 'list';
                portal_redirect($url('tasks', ['tab' => $retTab]), $attachedCnt > 0 ? "Tarefa criada com {$attachedCnt} documento(s) anexado(s) ao site." : 'Tarefa criada.');

            case 'attach_task_doc':
                $needEdit();
                $t = $getTask((int)($_POST['task_id'] ?? 0));
                if (!$t) portal_redirect($back, '', 'Tarefa inválida.');
                $attachedCnt = portal_attach_files_to_task($pdo, $pid, (int)$t['id'], $user, portal_uploaded_files('task_docs'));
                if ($attachedCnt === 0) portal_redirect($back, '', 'Selecione ao menos um arquivo para anexar.');
                $retTab = in_array((string)($_POST['tab'] ?? ''), ['list', 'day', 'board'], true) ? (string)$_POST['tab'] : 'list';
                portal_redirect($url('tasks', ['tab' => $retTab]), "{$attachedCnt} documento(s) anexado(s) à tarefa e salvos em Documentos do site.");

            case 'update_task_status':
                $needEdit();
                $t = $getTask((int)($_POST['task_id'] ?? 0));
                $status = (string)($_POST['status'] ?? 'pendente');
                if (!$t || !array_key_exists($status, PORTAL_TASK_STATUSES)) portal_redirect($back, '', 'Tarefa inválida.');
                $pdo->prepare('UPDATE portal_tasks SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$status, $t['id']]);
                if ($status === 'concluida' && $t['status'] !== 'concluida') {
                    portal_trigger_workflows($pdo, $config, $portal, $user, 'task_completed', ['tarefa' => (string)$t['title']]);
                    if (!empty($t['workflow_id'])) {
                        $linkedWf = $getWorkflow((int)$t['workflow_id']);
                        if ($linkedWf && (string)$linkedWf['trigger_type'] !== 'task_completed') {
                            portal_execute_workflow($pdo, $config, $portal, $user, $linkedWf, ['tarefa' => (string)$t['title']]);
                        }
                    }
                }
                $retTab = in_array((string)($_POST['tab'] ?? ''), ['list', 'day', 'board'], true) ? (string)$_POST['tab'] : 'list';
                portal_redirect($url('tasks', ['tab' => $retTab]), 'Status da tarefa atualizado.');

            case 'delete_task':
                $needEdit();
                $t = $getTask((int)($_POST['task_id'] ?? 0));
                if ($t) $pdo->prepare('DELETE FROM portal_tasks WHERE id = ?')->execute([$t['id']]);
                $retTab = in_array((string)($_POST['tab'] ?? ''), ['list', 'day', 'board', 'gantt', 'network', 'resources'], true) ? (string)$_POST['tab'] : 'list';
                portal_redirect($url('tasks', ['tab' => $retTab]), 'Tarefa excluída.');

            case 'update_task_dates':
                $needEdit();
                $t = $getTask((int)($_POST['task_id'] ?? 0));
                $sDate = mb_substr(trim((string)($_POST['start_date'] ?? '')), 0, 20) ?: null;
                $dDate = mb_substr(trim((string)($_POST['due_date'] ?? '')), 0, 20) ?: null;
                if ($t) {
                    $pdo->prepare('UPDATE portal_tasks SET start_date = ?, due_date = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                        ->execute([$sDate, $dDate, $t['id']]);
                }
                if (($_POST['ajax'] ?? '') === '1') {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['ok' => (bool)$t]);
                    exit;
                }
                portal_redirect($url('tasks', ['tab' => 'gantt']), 'Datas atualizadas.');

            case 'link_tasks':
                $needEdit();
                $t = $getTask((int)($_POST['task_id'] ?? 0));
                $depId = (int)($_POST['depends_on_task_id'] ?? 0) ?: null;
                if (!$t) portal_redirect($url('tasks', ['tab' => 'network']), '', 'Tarefa inválida.');
                if ($depId && ($depId === (int)$t['id'] || !$getTask($depId))) {
                    portal_redirect($url('tasks', ['tab' => 'network']), '', 'Dependência inválida.');
                }
                $pdo->prepare('UPDATE portal_tasks SET depends_on_task_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                    ->execute([$depId, $t['id']]);
                portal_redirect($url('tasks', ['tab' => 'network']), $depId ? 'Ligação entre tarefas criada.' : 'Ligação removida.');

            /* ----- Workflows ----- */
            case 'create_workflow':
                $needEdit();
                $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 160);
                $trigger = (string)($_POST['trigger_type'] ?? 'manual');
                $actionType = (string)($_POST['action_type'] ?? 'send_email_group');
                if ($name === '' || !isset(PORTAL_WORKFLOW_TRIGGERS[$trigger]) || !isset(PORTAL_WORKFLOW_ACTIONS[$actionType])) {
                    portal_redirect($back, '', 'Dados do workflow inválidos.');
                }
                $triggerListId = (int)($_POST['trigger_list_id'] ?? 0) ?: null;
                $cfg = [
                    'to'      => trim((string)($_POST['email_to'] ?? '')),
                    'subject' => trim((string)($_POST['subject'] ?? '')),
                    'body'    => trim((string)($_POST['body'] ?? '')),
                ];
                $pdo->prepare('INSERT INTO portal_workflows (portal_id, name, trigger_type, trigger_list_id, action_type, action_config_json, active, created_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?)')
                    ->execute([$pid, $name, $trigger, $triggerListId, $actionType, json_encode($cfg, JSON_UNESCAPED_UNICODE), $user['id']]);
                portal_redirect($url('workflows'), 'Workflow criado.');

            case 'toggle_workflow':
                $needEdit();
                $wf = $getWorkflow((int)($_POST['workflow_id'] ?? 0));
                if ($wf) {
                    $newActive = !empty($wf['active']) ? 0 : 1;
                    $pdo->prepare('UPDATE portal_workflows SET active = ? WHERE id = ?')->execute([$newActive, $wf['id']]);
                }
                portal_redirect($url('workflows'), 'Status do workflow atualizado.');

            case 'run_workflow':
                $needEdit();
                $wf = $getWorkflow((int)($_POST['workflow_id'] ?? 0));
                if (!$wf) portal_redirect($back, '', 'Workflow inválido.');
                $res = portal_execute_workflow($pdo, $config, $portal, $user, $wf);
                if ($res['status'] === 'ok') {
                    portal_redirect($url('workflows'), 'Workflow executado: ' . $res['summary']);
                }
                portal_redirect($url('workflows'), '', 'Falha no workflow: ' . $res['summary']);

            case 'delete_workflow':
                $needManage();
                $wf = $getWorkflow((int)($_POST['workflow_id'] ?? 0));
                if ($wf) $pdo->prepare('DELETE FROM portal_workflows WHERE id = ?')->execute([$wf['id']]);
                portal_redirect($url('workflows'), 'Workflow excluído.');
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
    $docs = $pdo->prepare('SELECT d.*, l.name AS library_name, u.name AS uploader FROM portal_documents d JOIN portal_libraries l ON l.id = d.library_id LEFT JOIN users u ON u.id = d.uploaded_by WHERE l.portal_id = ? ORDER BY d.created_at DESC, d.id DESC LIMIT 200');
    $docs->execute([$pid]);
    $docs = array_slice(array_values(array_filter($docs->fetchAll(), static fn($d) => portal_acl_can_read_doc($acl, $d))), 0, 6);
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
    $libs = $pdo->prepare('SELECT l.* FROM portal_libraries l WHERE l.portal_id = ? ORDER BY l.id');
    $libs->execute([$pid]);
    // Só as bibliotecas que a pessoa pode ver (ou por onde passa até algo liberado a ela)
    $libs = array_values(array_filter($libs->fetchAll(), static fn($l) => portal_acl_can_see_container($acl, (int)$l['id'], null)));
    // Contagem só dos documentos que a pessoa pode ler
    $stCnt = $pdo->prepare('SELECT d.id, d.library_id, d.folder_id FROM portal_documents d JOIN portal_libraries l ON l.id = d.library_id WHERE l.portal_id = ?');
    $stCnt->execute([$pid]);
    $libDocCount = [];
    foreach ($stCnt->fetchAll() as $dc) {
        if (portal_acl_can_read_doc($acl, $dc)) $libDocCount[(int)$dc['library_id']] = ($libDocCount[(int)$dc['library_id']] ?? 0) + 1;
    }
    $libVisible = array_column($libs, null, 'id');
    $lib = $getLibrary((int)($_GET['lib'] ?? 0));
    if (!$lib || !isset($libVisible[(int)$lib['id']])) $lib = $libs[0] ?? null;
    $folderId = (int)($_GET['folder'] ?? 0) ?: null;
    $folder = $folderId ? $getFolder($folderId) : null;
    if ($folder && $lib && (int)$folder['library_id'] !== (int)$lib['id']) $folder = null;
    if ($folder && !portal_acl_can_see_container($acl, (int)$folder['library_id'], (int)$folder['id'])) $folder = null;
    $folderId = $folder ? (int)$folder['id'] : null;
    $subfolders = $docs = $allFolders = [];
    // Pode ler/editar o local aberto (biblioteca ou pasta)?
    $hereRead = $lib ? portal_acl_can_read($acl, (int)$lib['id'], $folderId) : false;
    $hereEdit = $lib ? portal_acl_can_edit($acl, (int)$lib['id'], $folderId) : false;
    if ($lib) {
        $st = $pdo->prepare('SELECT * FROM portal_folders WHERE library_id = ? AND ' . ($folderId ? 'parent_id = ?' : 'parent_id IS NULL') . ' ORDER BY name');
        $st->execute($folderId ? [$lib['id'], $folderId] : [$lib['id']]);
        $subfolders = array_values(array_filter($st->fetchAll(), static fn($f) => portal_acl_can_see_container($acl, (int)$lib['id'], (int)$f['id'])));
        $st = $pdo->prepare('SELECT d.*, u.name AS uploader FROM portal_documents d LEFT JOIN users u ON u.id = d.uploaded_by WHERE d.library_id = ? AND ' . ($folderId ? 'd.folder_id = ?' : 'd.folder_id IS NULL') . ' ORDER BY d.original_name');
        $st->execute($folderId ? [$lib['id'], $folderId] : [$lib['id']]);
        $docs = array_values(array_filter($st->fetchAll(), static fn($d) => portal_acl_can_read_doc($acl, $d)));
        $st = $pdo->prepare('SELECT id, parent_id, name FROM portal_folders WHERE library_id = ? ORDER BY name');
        $st->execute([$lib['id']]);
        $allFolders = $st->fetchAll();
    }
    // Painel de permissões (?perm=tipo:id), só para proprietários
    $permType = $permId = null;
    $permObj = null;
    if ($canManage && preg_match('/^(library|folder|document):(\d+)$/', (string)($_GET['perm'] ?? ''), $pm)) {
        $permType = $pm[1];
        $permId = (int)$pm[2];
        $permObj = match ($permType) { 'library' => $getLibrary($permId), 'folder' => $getFolder($permId), default => $getDoc($permId) };
    }
    $permUrl = static fn(string $t, int $i) => $url('docs', array_filter(['lib' => $lib['id'] ?? null, 'folder' => $folderId, 'perm' => $t . ':' . $i]));
    // Painel de versões (?versions=id), para quem pode ler o documento
    $verDoc = null;
    if ((int)($_GET['versions'] ?? 0) > 0) {
        $verDoc = $getDoc((int)$_GET['versions']);
        if ($verDoc && !portal_acl_can_read_doc($acl, $verDoc)) $verDoc = null;
    }
    $verUrl = static fn(int $docId) => $url('docs', array_filter(['lib' => $lib['id'] ?? null, 'folder' => $folderId, 'versions' => $docId]));
    $lockIcon = static fn(string $t, int $i) => portal_acl_is_restricted($acl, $t, $i) ? ' <span title="Acesso restrito a pessoas escolhidas">🔒</span>' : '';
    // Caminhos completos das pastas (para "Mover para")
    $folderLabels = [];
    $byId = array_column($allFolders, null, 'id');
    foreach ($allFolders as $f) {
        if (!portal_acl_can_edit($acl, (int)$lib['id'], (int)$f['id'])) continue;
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
      <a class="pt-tab<?= $lib && (int)$lib['id'] === (int)$l['id'] ? ' on' : '' ?>" href="<?= e($url('docs', ['lib' => $l['id']])) ?>">📚 <?= e($l['name']) ?><?= $lockIcon('library', (int)$l['id']) ?> <span class="pt-count"><?= (int)($libDocCount[(int)$l['id']] ?? 0) ?></span></a>
    <?php endforeach; ?>
  </div>

  <?php if ($permObj):
    $permName = (string)($permObj['name'] ?? $permObj['original_name'] ?? '');
    $permRestricted = portal_acl_is_restricted($acl, $permType, $permId);
    $permGrants = portal_acl_grants_for($pdo, $permType, $permId);
    $permLabel = ['library' => 'biblioteca', 'folder' => 'pasta', 'document' => 'documento'][$permType];
    $permCtx = ['lib' => $lib['id'] ?? 0, 'folder' => $folderId ?? 0, 'acl_type' => $permType, 'acl_id' => $permId];
    $stPm = $pdo->prepare("SELECT u.id, u.name, u.email, m.role FROM portal_members m JOIN users u ON u.id = m.user_id WHERE m.portal_id = ? AND u.active = 1 ORDER BY u.name");
    $stPm->execute([$pid]);
    $permMembers = $stPm->fetchAll();
  ?>
  <section class="pt-panel" id="permissoes" style="margin-bottom: 18px;">
    <div class="pt-panel-head"><h2>🔐 Permissões da <?= e($permLabel) ?> "<?= e($permName) ?>"</h2><a href="<?= e($url('docs', array_filter(['lib' => $lib['id'] ?? null, 'folder' => $folderId]))) ?>">Fechar</a></div>
    <?php if (!$permRestricted): ?>
      <p class="pt-muted">Este item segue as permissões de onde ele está: proprietários e membros editam, visitantes só leem (ou o que a pasta ou biblioteca acima definir).</p>
      <form method="post"><?= $hidden('acl_restrict', $permCtx) ?>
        <label class="pt-small" style="display:block; margin-bottom: 8px;"><input type="checkbox" name="copy_members" value="1" checked> Começar com os membros atuais do site (membro edita, visitante lê); depois você tira quem não deve ter acesso.</label>
        <button class="sr-btn sr-btn-primary sr-btn-sm">🔒 Restringir o acesso a pessoas escolhidas</button>
      </form>
    <?php else: ?>
      <p class="pt-muted">Acesso restrito: só as pessoas abaixo e os proprietários do site entram neste item e no que está dentro dele (a não ser que algo dentro tenha restrição própria).</p>
      <div class="pt-table-wrap"><table class="pt-table">
        <thead><tr><th>Pessoa</th><th>Acesso</th><th></th></tr></thead>
        <tbody>
        <?php if (!$permGrants): ?><tr><td colspan="3" class="pt-muted">Ninguém além dos proprietários do site.</td></tr><?php endif; ?>
        <?php foreach ($permGrants as $g): ?>
          <tr>
            <td><?= e((string)($g['name'] ?: $g['email'])) ?></td>
            <td>
              <form method="post" style="display:inline;"><?= $hidden('acl_grant', $permCtx + ['user_id' => $g['user_id']]) ?>
                <select name="access" onchange="this.form.submit()"><option value="read"<?= $g['access'] === 'read' ? ' selected' : '' ?>>Ler</option><option value="edit"<?= $g['access'] === 'edit' ? ' selected' : '' ?>>Editar</option></select>
              </form>
            </td>
            <td class="pt-row-actions"><form method="post" onsubmit="return confirm('Remover o acesso desta pessoa?')"><?= $hidden('acl_revoke', $permCtx + ['user_id' => $g['user_id']]) ?><button title="Remover acesso">✕</button></form></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <form method="post" style="display:flex; gap:8px; flex-wrap:wrap; margin-top: 10px; align-items:center;"><?= $hidden('acl_grant', $permCtx) ?>
        <select name="user_id" class="sr-input" style="flex: 1 1 220px;" required>
          <option value="">Liberar para…</option>
          <?php foreach ($permMembers as $m): if ($m['role'] === 'owner') continue; ?><option value="<?= (int)$m['id'] ?>"><?= e((string)($m['name'] ?: $m['email'])) ?></option><?php endforeach; ?>
        </select>
        <select name="access" class="sr-input" style="flex: 0 0 120px;"><option value="read">Ler</option><option value="edit">Editar</option></select>
        <button class="sr-btn sr-btn-primary sr-btn-sm">Liberar</button>
      </form>
      <form method="post" style="margin-top: 12px;" onsubmit="return confirm('Voltar a seguir as permissões de onde o item está? A lista acima será apagada.')"><?= $hidden('acl_inherit', $permCtx) ?>
        <button class="sr-btn sr-btn-secondary sr-btn-sm">↩ Voltar a seguir as permissões de cima</button>
      </form>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($verDoc):
    $verList = portal_versions_list($pdo, (int)$verDoc['id']);
    $verEdit = portal_acl_can_edit_doc($acl, $verDoc);
    $verCtx = ['lib' => $lib['id'] ?? 0, 'folder' => $folderId ?? 0, 'target' => (int)$verDoc['id']];
    $stUp = $pdo->prepare('SELECT name FROM users WHERE id = ?');
    $stUp->execute([(int)($verDoc['uploaded_by'] ?? 0)]);
    $verCurUploader = (string)($stUp->fetchColumn() ?: '');
  ?>
  <section class="pt-panel" id="versoes" style="margin-bottom: 18px;">
    <div class="pt-panel-head"><h2>🕘 Versões de "<?= e($verDoc['original_name']) ?>"</h2><a href="<?= e($url('docs', array_filter(['lib' => $lib['id'] ?? null, 'folder' => $folderId]))) ?>">Fechar</a></div>
    <div class="pt-table-wrap"><table class="pt-table">
      <thead><tr><th>Versão</th><th>Data</th><th>Por</th><th>Tamanho</th><th>Comentário</th><th></th></tr></thead>
      <tbody>
        <tr>
          <td><strong><?= (int)($verDoc['version_no'] ?? 1) ?></strong> <span class="pt-muted pt-small">(atual)</span></td>
          <td><?= e(portal_fmt_date($verDoc['updated_at'] ?: $verDoc['created_at'])) ?></td>
          <td><?= e($verCurUploader) ?></td>
          <td><?= e(portal_human_size((int)$verDoc['file_size'])) ?></td>
          <td><?= e((string)($verDoc['version_comment'] ?? '')) ?></td>
          <td class="pt-row-actions"><a href="portal_file.php?doc=<?= (int)$verDoc['id'] ?>" title="Baixar">⬇</a></td>
        </tr>
        <?php foreach ($verList as $v): ?>
        <tr>
          <td><?= (int)$v['version_no'] ?></td>
          <td><?= e(portal_fmt_date($v['created_at'] ?: $v['archived_at'])) ?></td>
          <td><?= e((string)$v['uploader']) ?></td>
          <td><?= e(portal_human_size((int)$v['file_size'])) ?></td>
          <td><?= e((string)($v['version_comment'] ?? '')) ?></td>
          <td class="pt-row-actions">
            <a href="portal_file.php?doc=<?= (int)$verDoc['id'] ?>&amp;ver=<?= (int)$v['version_no'] ?>" title="Baixar esta versão">⬇</a>
            <?php if ($verEdit): ?><form method="post" onsubmit="return confirm('Restaurar a versão <?= (int)$v['version_no'] ?>? A versão atual fica guardada no histórico.')"><?= $hidden('restore_version', $verCtx + ['version' => $v['version_no']]) ?><button title="Restaurar esta versão">↺</button></form><?php endif; ?>
            <?php if ($canManage): ?><form method="post" onsubmit="return confirm('Excluir a versão <?= (int)$v['version_no'] ?> do histórico? Não dá para desfazer.')"><?= $hidden('delete_version', $verCtx + ['version' => $v['version_no']]) ?><button title="Excluir esta versão">🗑</button></form><?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$verList): ?><tr><td colspan="6" class="pt-muted">Ainda não há versões anteriores.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
    <?php if ($verEdit): ?>
    <form method="post" enctype="multipart/form-data" style="display:flex; gap:8px; flex-wrap:wrap; margin-top: 10px; align-items:center;"><?= $hidden('new_version', $verCtx) ?>
      <input type="file" name="file" required class="sr-input" style="flex: 1 1 220px;">
      <input type="text" name="comment" maxlength="255" class="sr-input" placeholder="O que mudou nesta versão (opcional)" style="flex: 2 1 260px;">
      <button class="sr-btn sr-btn-primary sr-btn-sm">⬆ Enviar nova versão</button>
    </form>
    <p class="pt-muted pt-small" style="margin-top: 6px;">Enviar para a pasta um arquivo com o mesmo nome também cria uma nova versão.</p>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($lib): ?>
  <section class="pt-panel">
    <div class="pt-toolbar">
      <div class="pt-breadcrumb">
        <a href="<?= e($url('docs', ['lib' => $lib['id']])) ?>"><?= e($lib['name']) ?></a>
        <?php foreach ($folderPath($folderId) as $f): ?> <span>›</span> <a href="<?= e($url('docs', ['lib' => $lib['id'], 'folder' => $f['id']])) ?>"><?= e($f['name']) ?></a><?php endforeach; ?>
      </div>
      <?php if ($hereEdit || $canManage): ?>
      <div class="pt-toolbar-actions">
        <?php if ($hereEdit): ?>
        <form method="post" enctype="multipart/form-data" class="pt-upload">
          <?= $hidden('upload', $ctx) ?>
          <label class="sr-btn sr-btn-primary sr-btn-sm">⬆ Enviar arquivos<input type="file" name="files[]" multiple hidden onchange="this.form.submit()"></label>
        </form>
        <button class="sr-btn sr-btn-secondary sr-btn-sm" onclick="ptPrompt('create_folder', 0, 'Nome da nova pasta', '')">📁 Nova pasta</button>
        <?php endif; ?>
        <?php if ($canManage): ?>
          <a class="sr-btn sr-btn-secondary sr-btn-sm" href="<?= e($permUrl($folderId ? 'folder' : 'library', $folderId ?: (int)$lib['id'])) ?>#permissoes">🔐 Permissões <?= $folderId ? 'da pasta' : 'da biblioteca' ?></a>
          <button class="sr-btn sr-btn-secondary sr-btn-sm" onclick="ptPrompt('rename_library', 0, 'Novo nome da biblioteca', <?= e(json_encode($lib['name'])) ?>)">✎ Renomear biblioteca</button>
          <?php if (count($libs) > 1): ?><form method="post" onsubmit="return confirm('Excluir a biblioteca e TODOS os seus documentos?')"><?= $hidden('delete_library', $ctx) ?><button class="sr-btn sr-btn-danger sr-btn-sm">Excluir biblioteca</button></form><?php endif; ?>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <div class="pt-table-wrap">
    <table class="pt-table">
      <thead><tr><th>Nome</th><th>Modificado</th><th>Por</th><th>Tamanho</th><th></th></tr></thead>
      <tbody>
      <?php if ($folder): ?>
        <tr><td colspan="5"><a href="<?= e($url('docs', ['lib' => $lib['id']] + ($folder['parent_id'] ? ['folder' => $folder['parent_id']] : []))) ?>">⬑ Voltar</a></td></tr>
      <?php endif; ?>
      <?php foreach ($subfolders as $f): ?>
        <tr>
          <td><a class="pt-file" href="<?= e($url('docs', ['lib' => $lib['id'], 'folder' => $f['id']])) ?>">📁 <?= e($f['name']) ?></a><?= $lockIcon('folder', (int)$f['id']) ?></td>
          <td><?= e(portal_fmt_date($f['created_at'])) ?></td><td></td><td></td>
          <td class="pt-row-actions">
            <?php if (portal_acl_can_edit($acl, (int)$lib['id'], (int)$f['id'])): ?>
            <button type="button" onclick="ptPrompt('rename_folder', <?= (int)$f['id'] ?>, 'Novo nome da pasta', <?= e(json_encode($f['name'])) ?>)" title="Renomear">✎</button>
            <form method="post" onsubmit="return confirm('Excluir a pasta e tudo que está dentro dela?')"><?= $hidden('delete_folder', $ctx + ['target' => $f['id']]) ?><button title="Excluir">🗑</button></form>
            <?php endif; ?>
            <?php if ($canManage): ?><a href="<?= e($permUrl('folder', (int)$f['id'])) ?>#permissoes" title="Permissões">🔐</a><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php foreach ($docs as $d): ?>
        <tr>
          <td><a class="pt-file" href="portal_file.php?doc=<?= (int)$d['id'] ?>"><?= portal_file_icon($d['original_name']) ?> <?= e($d['original_name']) ?></a><?= $lockIcon('document', (int)$d['id']) ?></td>
          <td><?= e(portal_fmt_date($d['updated_at'] ?: $d['created_at'])) ?></td>
          <td><?= e((string)$d['uploader']) ?></td>
          <td><?= e(portal_human_size((int)$d['file_size'])) ?></td>
          <td class="pt-row-actions">
            <a href="<?= e($verUrl((int)$d['id'])) ?>#versoes" title="Versões (atual: <?= (int)($d['version_no'] ?? 1) ?>)">🕘<?= (int)($d['version_no'] ?? 1) > 1 ? '<span class="pt-small">' . (int)$d['version_no'] . '</span>' : '' ?></a>
            <?php if ($canManage): ?><a href="<?= e($permUrl('document', (int)$d['id'])) ?>#permissoes" title="Permissões">🔐</a><?php endif; ?>
            <?php if (portal_acl_can_edit_doc($acl, $d)): ?>
            <button type="button" onclick="ptPrompt('rename_doc', <?= (int)$d['id'] ?>, 'Novo nome do arquivo', <?= e(json_encode($d['original_name'])) ?>)" title="Renomear">✎</button>
            <form method="post" class="pt-move"><?= $hidden('move_doc', $ctx + ['target' => $d['id']]) ?>
              <select name="dest" onchange="this.form.submit()" title="Mover para">
                <option value="">Mover para…</option>
                <option value="0">/ (raiz da biblioteca)</option>
                <?php foreach ($folderLabels as $fid => $fl): if ($fid === (int)($d['folder_id'] ?? 0)) continue; ?><option value="<?= $fid ?>"><?= e($fl) ?></option><?php endforeach; ?>
              </select>
            </form>
            <form method="post" onsubmit="return confirm('Excluir este documento?')"><?= $hidden('delete_doc', $ctx + ['target' => $d['id']]) ?><button title="Excluir">🗑</button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$subfolders && !$docs): ?>
        <tr><td colspan="5" class="pt-muted" style="text-align:center; padding: 30px;"><?= $hereRead ? 'Esta pasta está vazia.' : 'Nada liberado para você neste local.' ?><?= $hereEdit ? ' Arraste arquivos para cá ou use "Enviar arquivos".' : '' ?></td></tr>
      <?php endif; ?>
      </tbody>
    </table>
    </div>
    <?php if ($hereEdit): ?><p class="pt-muted pt-small" style="margin-top: 10px;">Tamanho máximo por arquivo: <?= e(portal_human_size(portal_effective_upload_limit())) ?>. Você também pode arrastar arquivos para esta área.</p><?php endif; ?>
  </section>

  <?php if ($canEdit || $acl['grants']): // formulários usados pelos botões de editar (o servidor confere a permissão) ?>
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
    $chs = array_values(array_filter($chs->fetchAll(), static fn($c) => portal_user_can_access_channel($pdo, $c, (int)$user['id'])));
    $reqCh = $getChannel((int)($_GET['channel'] ?? 0));
    if ($reqCh && !portal_user_can_access_channel($pdo, $reqCh, (int)$user['id'])) $reqCh = null;
    $ch = $reqCh ?? ($chs[0] ?? null);
    $chParticipants = [];
    if ($ch && isset($ch['is_general']) && (int)$ch['is_general'] === 0) {
        $stChP = $pdo->prepare('SELECT u.name FROM portal_channel_members cm JOIN users u ON u.id = cm.user_id WHERE cm.channel_id = ? ORDER BY u.name');
        $stChP->execute([$ch['id']]);
        $chParticipants = $stChP->fetchAll(PDO::FETCH_COLUMN);
    }
    $stChatMembers = $pdo->prepare('SELECT u.id, u.name FROM portal_members m JOIN users u ON u.id = m.user_id WHERE m.portal_id = ? AND u.active = 1 AND u.id <> ? ORDER BY u.name');
    $stChatMembers->execute([$pid, (int)$user['id']]);
    $chatMembers = $stChatMembers->fetchAll();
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
      <?php foreach ($chs as $c):
        $isGen = !isset($c['is_general']) || (int)$c['is_general'] === 1;
      ?>
        <a class="pt-channel<?= $ch && (int)$ch['id'] === (int)$c['id'] ? ' on' : '' ?>" href="<?= e($url('chat', ['channel' => $c['id']])) ?>"><?= $isGen ? '#' : '🔒' ?> <?= e($c['name']) ?></a>
      <?php endforeach; ?>
    </aside>
    <?php if ($ch):
      $chIsGen = !isset($ch['is_general']) || (int)$ch['is_general'] === 1;
    ?>
    <section class="pt-panel pt-chat">
      <div class="pt-panel-head">
        <div>
          <h2><?= $chIsGen ? '#' : '🔒' ?> <?= e($ch['name']) ?> <span class="sr-badge"><?= $chIsGen ? '🌐 Geral' : '🔒 Específica' ?></span></h2>
          <?php if ($ch['description']): ?><div class="pt-muted pt-small"><?= e($ch['description']) ?></div><?php endif; ?>
          <?php if (!$chIsGen && $chParticipants): ?><div class="pt-muted pt-small">Participantes: <?= e(implode(', ', $chParticipants)) ?></div><?php endif; ?>
        </div>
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
    <h2>Nova conversa / canal</h2>
    <div class="sr-form-group"><label class="sr-label">Nome</label><input class="sr-input" name="name" required maxlength="80" placeholder="Ex.: projetos, avisos, alinhamento"></div>
    <div class="sr-form-group"><label class="sr-label">Descrição</label><input class="sr-input" name="description" maxlength="255"></div>
    <div class="sr-form-group">
      <label class="sr-label">Visibilidade</label>
      <label class="pt-radio"><input type="radio" name="scope" value="general" checked onchange="document.getElementById('chMembersBox').style.display='none'"> <span><strong>🌐 Geral</strong> — visível para todo o grupo do site</span></label>
      <label class="pt-radio"><input type="radio" name="scope" value="specific" onchange="document.getElementById('chMembersBox').style.display='block'"> <span><strong>🔒 Específica</strong> — apenas para as pessoas selecionadas</span></label>
    </div>
    <div class="sr-form-group" id="chMembersBox" style="display:none;">
      <label class="sr-label">Pessoas do grupo</label>
      <?php if (!$chatMembers): ?>
        <p class="pt-muted pt-small">Nenhum outro membro no grupo do portal ainda.</p>
      <?php else: ?>
        <div style="max-height:160px;overflow-y:auto;border:1px solid var(--border-glass);border-radius:8px;padding:8px 12px;">
          <?php foreach ($chatMembers as $cm): ?>
            <label class="pt-radio"><input type="checkbox" name="member_ids[]" value="<?= (int)$cm['id'] ?>"> <span><?= e($cm['name']) ?></span></label>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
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
    $st = $pdo->prepare("SELECT m.user_id, m.role, m.created_at, u.name, u.email, u.ramal, u.is_ai FROM portal_members m JOIN users u ON u.id = m.user_id WHERE m.portal_id = ?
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
  <?php $isSysAdmin = portal_is_sysadmin($user); ?>
  <?php if ($isSysAdmin): ?>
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
        <div class="pt-item-actions">
          <?php if ((int)$m['user_id'] !== (int)$user['id']):
            $mSipHost = explode(':', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'))[0] . ':5060';
            $mSipExt = trim((string)($m['ramal'] ?? '')) !== '' ? trim((string)$m['ramal']) : (string)(int)$m['user_id'];
            $mSipUri = 'sip:' . rawurlencode($mSipExt) . '@' . $mSipHost;
          ?>
            <?php if (empty($m['is_ai'])): ?>
              <form method="post" style="display:inline;"><?= $hidden('call_member', ['target_user_id' => $m['user_id'], 'call_type' => 'video']) ?><button class="sr-btn sr-btn-primary sr-btn-sm" title="Iniciar Video Chamada">📹 Video Chamada</button></form>
              <a class="sr-btn sr-btn-secondary sr-btn-sm" href="<?= e($mSipUri) ?>" title="Ligar via SIP (<?= e($mSipUri) ?>)">📞 Ligação tel.</a>
            <?php endif; ?>
            <a class="sr-btn sr-btn-secondary sr-btn-sm" href="chat.php?peer=<?= (int)$m['user_id'] ?>" title="Abrir Chat direto">💬 Chat</a>
          <?php endif; ?>
          <?php if ($isSysAdmin): ?>
          <form method="post"><?= $hidden('set_role', ['user' => $m['user_id']]) ?>
            <select class="sr-input" name="role" onchange="this.form.submit()"><?php foreach (PORTAL_ROLES as $k => $v): ?><option value="<?= $k ?>"<?= $k === $m['role'] ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select>
          </form>
          <form method="post" onsubmit="return confirm('Remover este membro do site?')"><?= $hidden('remove_member', ['user' => $m['user_id']]) ?><button class="sr-btn sr-btn-secondary sr-btn-sm" title="Remover">✕</button></form>
          <?php endif; ?>
        </div>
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

<?php
/* =====================================================================
 * LISTAS (Excel / Autogerenciadas)
 * ===================================================================== */
elseif ($page === 'lists'):
    $stLists = $pdo->prepare('SELECT l.*, (SELECT COUNT(*) FROM portal_list_items i WHERE i.list_id = l.id) AS item_count FROM portal_lists l WHERE l.portal_id = ? ORDER BY l.id DESC');
    $stLists->execute([$pid]);
    $lists = $stLists->fetchAll();
    $selListId = (int)($_GET['list'] ?? 0);
    $selList = $selListId > 0 ? $getList($selListId) : null;
    $qList = trim((string)($_GET['q'] ?? ''));
    $pg = max(1, (int)($_GET['pg'] ?? 1));
    $perPage = 50;
    $cols = [];
    $items = [];
    $totalItems = 0;
    $totalPages = 1;
    if ($selList) {
        $cols = json_decode((string)$selList['columns_json'], true);
        if (!is_array($cols)) $cols = [];
        if ($qList !== '') {
            $stItems = $pdo->prepare('SELECT * FROM portal_list_items WHERE list_id = ? AND LOWER(data_json) LIKE ? ORDER BY id ASC');
            $stItems->execute([$selList['id'], '%' . mb_strtolower($qList) . '%']);
            $allMatched = $stItems->fetchAll();
            $totalItems = count($allMatched);
            $totalPages = max(1, (int)ceil($totalItems / $perPage));
            if ($pg > $totalPages) $pg = $totalPages;
            $items = array_slice($allMatched, ($pg - 1) * $perPage, $perPage);
        } else {
            $stCnt = $pdo->prepare('SELECT COUNT(*) FROM portal_list_items WHERE list_id = ?');
            $stCnt->execute([$selList['id']]);
            $totalItems = (int)$stCnt->fetchColumn();
            $totalPages = max(1, (int)ceil($totalItems / $perPage));
            if ($pg > $totalPages) $pg = $totalPages;
            $offset = ($pg - 1) * $perPage;
            $stItems = $pdo->prepare("SELECT * FROM portal_list_items WHERE list_id = ? ORDER BY id ASC LIMIT {$perPage} OFFSET {$offset}");
            $stItems->execute([$selList['id']]);
            $items = $stItems->fetchAll();
        }
    }
?>
  <div class="pt-page-head">
    <div>
      <h1>Listas</h1>
      <p class="pt-muted">Gerencie múltiplas listas, importe abas do Excel (.xlsx / .csv), edite localmente e exporte.</p>
    </div>
    <?php if ($canEdit): ?>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <button class="sr-btn sr-btn-primary" onclick="document.getElementById('dlgImportExcel').showModal()">📥 Importar Excel / CSV</button>
        <button class="sr-btn sr-btn-secondary" onclick="document.getElementById('dlgNewList').showModal()">+ Nova lista</button>
      </div>
    <?php endif; ?>
  </div>

  <?php if (!$selList): ?>
    <?php if (!$lists): ?>
      <div class="pt-empty"><div style="font-size:2.5rem">📊</div><h2>Nenhuma lista criada</h2><p class="pt-muted">Envie uma planilha Excel (.xlsx ou .csv) para gerar uma ou mais listas autogerenciadas, ou crie uma manualmente.</p></div>
    <?php else: ?>
      <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:16px;">
        <?php foreach ($lists as $l):
          $lCols = json_decode((string)$l['columns_json'], true);
          $colCount = is_array($lCols) ? count($lCols) : 0;
        ?>
          <section class="pt-panel" style="margin-bottom:0;display:flex;flex-direction:column;gap:12px;">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;">
              <div>
                <h2 style="font-size:1.1rem;margin-bottom:4px;">📊 <?= e($l['name']) ?></h2>
                <div class="pt-muted pt-small"><?= (int)$l['item_count'] ?> registro(s) · <?= $colCount ?> coluna(s)</div>
                <?php if (!empty($l['description'])): ?><div class="pt-muted pt-small" style="margin-top:4px;"><?= e($l['description']) ?></div><?php endif; ?>
              </div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:auto;">
              <a class="sr-btn sr-btn-primary sr-btn-sm" href="<?= e($url('lists', ['list' => $l['id']])) ?>">Abrir lista</a>
              <a class="sr-btn sr-btn-secondary sr-btn-sm" href="<?= e($url('lists', ['list' => $l['id'], 'export' => 'xlsx'])) ?>">⬇ Excel</a>
              <a class="sr-btn sr-btn-secondary sr-btn-sm" href="<?= e($url('lists', ['list' => $l['id'], 'export' => 'csv'])) ?>">⬇ CSV</a>
              <?php if ($canManage): ?>
                <form method="post" style="margin-left:auto;" onsubmit="return confirm('Excluir esta lista e todos os itens?')"><?= $hidden('delete_list', ['list' => $l['id']]) ?><button class="sr-btn sr-btn-danger sr-btn-sm" title="Excluir lista">🗑️</button></form>
              <?php endif; ?>
            </div>
          </section>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  <?php else: ?>
  <section class="pt-panel">
    <div class="pt-panel-head" style="flex-wrap:wrap;gap:10px;">
      <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <a class="sr-btn sr-btn-secondary sr-btn-sm" href="<?= e($url('lists')) ?>">← Todas as listas (<?= count($lists) ?>)</a>
        <div>
          <h2 style="display:inline;"><?= e($selList['name']) ?></h2>
          <span class="pt-count"><?= $totalItems ?></span>
          <?php if (!empty($selList['description'])): ?><div class="pt-muted pt-small"><?= e($selList['description']) ?></div><?php endif; ?>
        </div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <a class="sr-btn sr-btn-secondary sr-btn-sm" href="<?= e($url('lists', ['list' => $selList['id'], 'export' => 'xlsx'])) ?>">⬇ Exportar Excel (.xlsx)</a>
        <a class="sr-btn sr-btn-secondary sr-btn-sm" href="<?= e($url('lists', ['list' => $selList['id'], 'export' => 'csv'])) ?>">⬇ Exportar CSV</a>
        <?php if ($canEdit): ?>
          <button class="sr-btn sr-btn-secondary sr-btn-sm" onclick="document.getElementById('dlgAddCol').showModal()">+ Coluna</button>
        <?php endif; ?>
        <?php if ($canManage): ?>
          <form method="post" onsubmit="return confirm('Excluir esta lista e todos os itens?')"><?= $hidden('delete_list', ['list' => $selList['id']]) ?><button class="sr-btn sr-btn-danger sr-btn-sm">Excluir lista</button></form>
        <?php endif; ?>
      </div>
    </div>

    <form method="get" class="pt-inline-form" style="margin-bottom:14px;">
      <input type="hidden" name="site" value="<?= e($portal['slug']) ?>">
      <input type="hidden" name="p" value="lists">
      <input type="hidden" name="list" value="<?= (int)$selList['id'] ?>">
      <input class="sr-input" name="q" value="<?= e($qList) ?>" placeholder="🔍 Buscar nesta lista..." style="flex:1 1 240px;">
      <button class="sr-btn sr-btn-primary sr-btn-sm">Buscar</button>
      <?php if ($qList !== ''): ?>
        <a class="sr-btn sr-btn-secondary sr-btn-sm" href="<?= e($url('lists', ['list' => $selList['id']])) ?>">Limpar</a>
      <?php endif; ?>
    </form>

    <div style="overflow-x:auto;">
      <table class="pt-table" style="width:100%;border-collapse:collapse;font-size:0.86rem;">
        <thead>
          <tr>
            <?php foreach ($cols as $c): ?>
              <th style="white-space:nowrap;"><?= e((string)$c) ?></th>
            <?php endforeach; ?>
            <?php if ($canEdit): ?><th style="width:110px;text-align:right;">Ações</th><?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php if ($canEdit): ?>
            <tr style="background:rgba(0,210,255,0.05);">
              <form id="frmNewItem" method="post"><?= $hidden('add_list_item', ['list' => $selList['id']]) ?></form>
              <?php foreach ($cols as $cIdx => $c): ?>
                <td><input class="sr-input" form="frmNewItem" name="col_<?= $cIdx ?>" placeholder="<?= e((string)$c) ?>" style="padding:5px 8px;min-width:110px;"></td>
              <?php endforeach; ?>
              <td style="text-align:right;white-space:nowrap;">
                <button class="sr-btn sr-btn-success sr-btn-sm" form="frmNewItem">+ Adicionar</button>
              </td>
            </tr>
          <?php endif; ?>
          <?php foreach ($items as $it):
            $rowData = json_decode((string)$it['data_json'], true);
            if (!is_array($rowData)) $rowData = [];
            $iid = (int)$it['id'];
            $formId = 'frmItem_' . $iid;
          ?>
            <tr id="rowView_<?= $iid ?>">
              <?php foreach ($cols as $c): ?>
                <td><?= e((string)($rowData[$c] ?? '')) ?></td>
              <?php endforeach; ?>
              <?php if ($canEdit): ?>
                <td style="text-align:right;white-space:nowrap;">
                  <button type="button" class="sr-btn sr-btn-secondary sr-btn-sm" onclick="document.getElementById('rowView_<?= $iid ?>').style.display='none';document.getElementById('rowEdit_<?= $iid ?>').style.display='table-row';" title="Editar">✏️</button>
                  <form method="post" style="display:inline;" onsubmit="return confirm('Remover este item?')"><?= $hidden('delete_list_item', ['list' => $selList['id'], 'item_id' => $iid]) ?><button class="sr-btn sr-btn-secondary sr-btn-sm" title="Remover">✕</button></form>
                </td>
              <?php endif; ?>
            </tr>
            <?php if ($canEdit): ?>
            <tr id="rowEdit_<?= $iid ?>" style="display:none;background:rgba(255,255,255,0.04);">
              <form id="<?= $formId ?>" method="post"><?= $hidden('update_list_item', ['list' => $selList['id'], 'item_id' => $iid]) ?></form>
              <?php foreach ($cols as $cIdx => $c): ?>
                <td><input class="sr-input" form="<?= $formId ?>" name="col_<?= $cIdx ?>" value="<?= e((string)($rowData[$c] ?? '')) ?>" style="padding:5px 8px;min-width:110px;"></td>
              <?php endforeach; ?>
              <td style="text-align:right;white-space:nowrap;">
                <button class="sr-btn sr-btn-primary sr-btn-sm" form="<?= $formId ?>" title="Salvar">💾</button>
                <button type="button" class="sr-btn sr-btn-secondary sr-btn-sm" onclick="document.getElementById('rowEdit_<?= $iid ?>').style.display='none';document.getElementById('rowView_<?= $iid ?>').style.display='table-row';" title="Cancelar">✕</button>
              </td>
            </tr>
            <?php endif; ?>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($totalPages > 1): ?>
      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:14px;flex-wrap:wrap;">
        <div class="pt-muted pt-small">Página <?= $pg ?> de <?= $totalPages ?> (<?= $totalItems ?> registros)</div>
        <div style="display:flex;gap:8px;">
          <?php if ($pg > 1): ?>
            <a class="sr-btn sr-btn-secondary sr-btn-sm" href="<?= e($url('lists', ['list' => $selList['id'], 'q' => $qList, 'pg' => $pg - 1])) ?>">← Anterior</a>
          <?php endif; ?>
          <?php if ($pg < $totalPages): ?>
            <a class="sr-btn sr-btn-secondary sr-btn-sm" href="<?= e($url('lists', ['list' => $selList['id'], 'q' => $qList, 'pg' => $pg + 1])) ?>">Próxima →</a>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($canEdit): ?>
  <dialog id="dlgImportExcel" class="pt-dialog">
    <form method="post" enctype="multipart/form-data">
      <?= $hidden('import_excel') ?>
      <h3>Importar aba do Excel / CSV</h3>
      <div class="sr-form-group">
        <label class="sr-label">Arquivo (.xlsx ou .csv)</label>
        <input type="file" name="spreadsheet" accept=".xlsx,.csv,.tsv" required class="sr-input">
      </div>
      <div class="sr-form-group">
        <label class="sr-label">Nome exato da aba (opcional — em branco importa todas as abas)</label>
        <input class="sr-input" name="sheet_name" placeholder="Ex: Planilha1">
      </div>
      <div class="sr-form-group">
        <label class="sr-label">Nome da lista (opcional)</label>
        <input class="sr-input" name="list_name" placeholder="Usa o nome da aba se vazio">
      </div>
      <div class="pt-dialog-actions">
        <button type="button" class="sr-btn sr-btn-secondary" onclick="this.closest('dialog').close()">Cancelar</button>
        <button class="sr-btn sr-btn-primary">Importar</button>
      </div>
    </form>
  </dialog>

  <dialog id="dlgNewList" class="pt-dialog">
    <form method="post">
      <?= $hidden('create_list') ?>
      <h3>Nova Lista</h3>
      <div class="sr-form-group"><label class="sr-label">Nome da lista</label><input class="sr-input" name="name" required></div>
      <div class="sr-form-group"><label class="sr-label">Colunas (separadas por vírgula)</label><input class="sr-input" name="columns" value="Título, Responsável, Status"></div>
      <div class="sr-form-group"><label class="sr-label">Descrição</label><input class="sr-input" name="description"></div>
      <div class="pt-dialog-actions">
        <button type="button" class="sr-btn sr-btn-secondary" onclick="this.closest('dialog').close()">Cancelar</button>
        <button class="sr-btn sr-btn-primary">Criar</button>
      </div>
    </form>
  </dialog>

  <?php if ($selList): ?>
  <dialog id="dlgAddCol" class="pt-dialog">
    <form method="post">
      <?= $hidden('add_list_column', ['list' => $selList['id']]) ?>
      <h3>Adicionar coluna em "<?= e($selList['name']) ?>"</h3>
      <div class="sr-form-group"><label class="sr-label">Nome da coluna</label><input class="sr-input" name="column_name" required></div>
      <div class="pt-dialog-actions">
        <button type="button" class="sr-btn sr-btn-secondary" onclick="this.closest('dialog').close()">Cancelar</button>
        <button class="sr-btn sr-btn-primary">Adicionar</button>
      </div>
    </form>
  </dialog>
  <?php endif; ?>
  <?php endif; ?>

<?php
/* =====================================================================
 * TAREFAS
 * ===================================================================== */
elseif ($page === 'tasks'):
    $tab = (string)($_GET['tab'] ?? 'list');
    if (!in_array($tab, ['list', 'day', 'board', 'gantt', 'network', 'resources', 'new'], true)) $tab = 'list';
    if ($tab === 'new' && !$canEdit) $tab = 'list';

    $fQuery = trim((string)($_GET['q'] ?? ''));
    $fAssignee = (int)($_GET['assignee'] ?? 0);
    $fDate = trim((string)($_GET['date'] ?? ''));
    $fStatus = (string)($_GET['status'] ?? '');
    $fPlanned = (string)($_GET['planned'] ?? '');

    $stTasks = $pdo->prepare('SELECT t.*, u.name AS assignee_name, wf.name AS workflow_name FROM portal_tasks t LEFT JOIN users u ON u.id = t.assigned_to LEFT JOIN portal_workflows wf ON wf.id = t.workflow_id WHERE t.portal_id = ? ORDER BY CASE t.status WHEN \'pendente\' THEN 0 WHEN \'em_andamento\' THEN 1 ELSE 2 END, COALESCE(NULLIF(t.due_date, \'\'), \'9999-12-31\') ASC, t.id DESC');
    $stTasks->execute([$pid]);
    $allTasks = $stTasks->fetchAll();

    $tasks = array_values(array_filter($allTasks, static function (array $t) use ($fQuery, $fAssignee, $fDate, $fStatus, $fPlanned): bool {
        if ($fQuery !== '') {
            $hay = mb_strtolower((string)$t['title'] . ' ' . (string)($t['description'] ?? '') . ' ' . (string)($t['assignee_name'] ?? ''));
            if (!str_contains($hay, mb_strtolower($fQuery))) return false;
        }
        if ($fAssignee > 0 && (int)($t['assigned_to'] ?? 0) !== $fAssignee) return false;
        if ($fDate !== '' && (string)($t['due_date'] ?? '') !== $fDate) return false;
        if ($fStatus !== '' && (string)$t['status'] !== $fStatus) return false;
        $plannedVal = isset($t['is_planned']) ? (int)$t['is_planned'] : 1;
        if ($fPlanned === '1' && $plannedVal !== 1) return false;
        if ($fPlanned === '0' && $plannedVal !== 0) return false;
        return true;
    }));

    $stM = $pdo->prepare('SELECT u.id, u.name FROM portal_members m JOIN users u ON u.id = m.user_id WHERE m.portal_id = ? AND u.active = 1 ORDER BY u.name');
    $stM->execute([$pid]);
    $portalMembers = $stM->fetchAll();
    $stTaskWfs = $pdo->prepare('SELECT id, name FROM portal_workflows WHERE portal_id = ? ORDER BY name');
    $stTaskWfs->execute([$pid]);
    $taskWorkflows = $stTaskWfs->fetchAll();
    $taskDocsMap = [];
    if ($allTasks) {
        $stTD = $pdo->prepare('SELECT td.task_id, d.id, d.library_id, d.folder_id, d.original_name, d.file_size FROM portal_task_documents td JOIN portal_documents d ON d.id = td.document_id JOIN portal_tasks t ON t.id = td.task_id WHERE t.portal_id = ? ORDER BY d.id ASC');
        $stTD->execute([$pid]);
        foreach ($stTD->fetchAll() as $td) {
            if (!portal_acl_can_read_doc($acl, $td)) continue;
            $taskDocsMap[(int)$td['task_id']][] = $td;
        }
    }

    $renderTaskCard = static function (array $t, bool $compact = false) use ($hidden, $canEdit, $taskDocsMap, $tab): void {
        $tDocs = $taskDocsMap[(int)$t['id']] ?? [];
        $isPlanned = !isset($t['is_planned']) || (int)$t['is_planned'] === 1; ?>
      <div class="pt-item"<?= $compact ? ' style="flex-direction:column;align-items:stretch;gap:8px;padding:12px;background:rgba(255,255,255,0.03);border:1px solid var(--border-glass);border-radius:10px;margin-bottom:10px;"' : '' ?>>
        <div style="display:flex;align-items:flex-start;gap:10px;width:100%;">
          <div class="pt-item-icon"><?= $t['status'] === 'concluida' ? '✅' : ($t['status'] === 'em_andamento' ? '🔄' : '📝') ?></div>
          <div class="pt-item-main">
            <div class="pt-item-title">
              <?= e($t['title']) ?>
              <span class="sr-badge"><?= e(PORTAL_TASK_PRIORITIES[$t['priority']] ?? $t['priority']) ?></span>
              <span class="sr-badge" style="<?= $isPlanned ? 'color:#93c5fd;border-color:rgba(147,197,253,.35);' : 'color:#fca5a5;border-color:rgba(252,165,165,.35);' ?>"><?= $isPlanned ? '📅 Planejada' : '⚡ Não planejada' ?></span>
              <?php if (!empty($t['workflow_name'])): ?>
                <span class="sr-badge" style="color:#fcd34d;border-color:rgba(252,211,77,.35);">⚡ <?= e($t['workflow_name']) ?></span>
              <?php endif; ?>
            </div>
            <div class="pt-muted pt-small">
              <?= $t['assignee_name'] ? '👤 ' . e($t['assignee_name']) : 'Sem responsável' ?>
              <?= $t['due_date'] ? ' · 📅 Prazo: ' . e($t['due_date']) : '' ?>
              <?= $t['description'] ? ' · ' . e(mb_strimwidth((string)$t['description'], 0, 100, '…')) : '' ?>
            </div>
            <?php if ($tDocs): ?>
              <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:6px;">
                <?php foreach ($tDocs as $td): ?>
                  <a class="sr-btn sr-btn-secondary sr-btn-sm" href="portal_file.php?doc=<?= (int)$td['id'] ?>" target="_blank">📎 <?= e($td['original_name']) ?> (<?= e(portal_human_size((int)$td['file_size'])) ?>)</a>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        </div>
        <?php if ($canEdit): ?>
        <div class="pt-item-actions"<?= $compact ? ' style="margin-left:0;justify-content:flex-end;"' : '' ?>>
          <form method="post" enctype="multipart/form-data" style="display:inline;">
            <?= $hidden('attach_task_doc', ['task_id' => $t['id'], 'tab' => $tab]) ?>
            <label class="sr-btn sr-btn-secondary sr-btn-sm" style="cursor:pointer;" title="Anexar documento (salva também em Documentos do site)">
              📎 Anexar
              <input type="file" name="task_docs[]" multiple hidden onchange="this.form.submit()">
            </label>
          </form>
          <form method="post"><?= $hidden('update_task_status', ['task_id' => $t['id'], 'tab' => $tab]) ?>
            <select class="sr-input" name="status" onchange="this.form.submit()">
              <?php foreach (PORTAL_TASK_STATUSES as $sk => $sv): ?>
                <option value="<?= $sk ?>"<?= $sk === $t['status'] ? ' selected' : '' ?>><?= e($sv) ?></option>
              <?php endforeach; ?>
            </select>
          </form>
          <form method="post" onsubmit="return confirm('Excluir esta tarefa?')"><?= $hidden('delete_task', ['task_id' => $t['id'], 'tab' => $tab]) ?><button class="sr-btn sr-btn-secondary sr-btn-sm">✕</button></form>
        </div>
        <?php endif; ?>
      </div>
    <?php };

    $renderTaskFormFields = static function (string $defaultDate = '') use ($portalMembers, $taskWorkflows, $allTasks): void { ?>
      <div class="sr-form-group"><label class="sr-label">Título</label><input class="sr-input" name="title" required></div>
      <div class="sr-form-group"><label class="sr-label">Descrição</label><textarea class="sr-input" name="description" rows="2"></textarea></div>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;">
        <div class="sr-form-group"><label class="sr-label">Responsável (Grupo)</label>
          <select class="sr-input" name="assigned_to" style="width:100%;">
            <option value="0">— Sem responsável —</option>
            <?php foreach ($portalMembers as $pm): ?>
              <option value="<?= (int)$pm['id'] ?>"><?= e($pm['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="sr-form-group"><label class="sr-label">Tipo na Esteira</label>
          <select class="sr-input" name="is_planned" style="width:100%;">
            <option value="1" selected>📅 Planejada</option>
            <option value="0">⚡ Não planejada</option>
          </select>
        </div>
      </div>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;">
        <div class="sr-form-group"><label class="sr-label">Início (opcional)</label><input class="sr-input" type="date" name="start_date" value="<?= e($defaultDate ?: date('Y-m-d')) ?>"></div>
        <div class="sr-form-group"><label class="sr-label">Prazo / Fim (opcional)</label><input class="sr-input" type="date" name="due_date" value="<?= e($defaultDate) ?>"></div>
        <div class="sr-form-group"><label class="sr-label">Progresso (%)</label><input class="sr-input" type="number" name="progress" min="0" max="100" value="0"></div>
      </div>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;">
        <div class="sr-form-group"><label class="sr-label">Prioridade</label>
          <select class="sr-input" name="priority" style="width:100%;">
            <?php foreach (PORTAL_TASK_PRIORITIES as $pk => $pv): ?>
              <option value="<?= $pk ?>"<?= $pk === 'media' ? ' selected' : '' ?>><?= e($pv) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="sr-form-group"><label class="sr-label">Horas estimadas</label><input class="sr-input" type="number" step="0.5" min="0" name="estimated_hours" value="4"></div>
        <div class="sr-form-group"><label class="sr-label">Custo estimado (R$)</label><input class="sr-input" type="number" step="0.01" min="0" name="estimated_cost" value="0"></div>
      </div>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;">
        <div class="sr-form-group"><label class="sr-label">Depende da tarefa (opcional)</label>
          <select class="sr-input" name="depends_on_task_id" style="width:100%;">
            <option value="0">— Nenhuma —</option>
            <?php foreach ($allTasks as $at): ?>
              <option value="<?= (int)$at['id'] ?>">#<?= (int)$at['id'] ?> <?= e($at['title']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="sr-form-group"><label class="sr-label">Workflow (opcional)</label>
          <select class="sr-input" name="workflow_id" style="width:100%;">
            <option value="0">— Nenhum workflow —</option>
            <?php foreach ($taskWorkflows as $twf): ?>
              <option value="<?= (int)$twf['id'] ?>">⚡ <?= e($twf['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="sr-form-group">
        <label class="sr-label">Anexar documentos (opcional — salvos automaticamente em Documentos do site)</label>
        <input class="sr-input" type="file" name="task_docs[]" multiple>
      </div>
    <?php };
?>
  <div class="pt-page-head">
    <div><h1>Tarefas</h1><p class="pt-muted">Atividades por dia, pesquisa do grupo, esteira planejada/não planejada e criação de tarefas.</p></div>
    <?php if ($canEdit): ?><button class="sr-btn sr-btn-primary" onclick="document.getElementById('dlgNewTask').showModal()">+ Nova tarefa</button><?php endif; ?>
  </div>

  <div class="pt-tabs">
    <a class="pt-tab<?= $tab === 'list' ? ' on' : '' ?>" href="<?= e($url('tasks', ['tab' => 'list'])) ?>">📋 Lista <span class="pt-count"><?= count($allTasks) ?></span></a>
    <a class="pt-tab<?= $tab === 'day' ? ' on' : '' ?>" href="<?= e($url('tasks', ['tab' => 'day'])) ?>">📅 Por Dia</a>
    <a class="pt-tab<?= $tab === 'board' ? ' on' : '' ?>" href="<?= e($url('tasks', ['tab' => 'board'])) ?>">🚀 Esteira</a>
    <a class="pt-tab<?= $tab === 'gantt' ? ' on' : '' ?>" href="<?= e($url('tasks', ['tab' => 'gantt'])) ?>">📊 Gantt</a>
    <a class="pt-tab<?= $tab === 'network' ? ' on' : '' ?>" href="<?= e($url('tasks', ['tab' => 'network'])) ?>">🕸️ Rede</a>
    <a class="pt-tab<?= $tab === 'resources' ? ' on' : '' ?>" href="<?= e($url('tasks', ['tab' => 'resources'])) ?>">👥 Recursos</a>
    <?php if ($canEdit): ?>
      <a class="pt-tab<?= $tab === 'new' ? ' on' : '' ?>" href="<?= e($url('tasks', ['tab' => 'new'])) ?>">➕ Criar</a>
    <?php endif; ?>
  </div>

  <?php if ($tab !== 'new'): ?>
  <section class="pt-panel" style="padding:14px 18px;">
    <form method="get" class="pt-inline-form">
      <input type="hidden" name="site" value="<?= e($portal['slug']) ?>">
      <input type="hidden" name="p" value="tasks">
      <input type="hidden" name="tab" value="<?= e($tab) ?>">
      <input class="sr-input" name="q" value="<?= e($fQuery) ?>" placeholder="Pesquisar tarefa..." style="flex:1 1 180px;">
      <select class="sr-input" name="assignee">
        <option value="0">👥 Todo o grupo</option>
        <?php foreach ($portalMembers as $pm): ?>
          <option value="<?= (int)$pm['id'] ?>"<?= $fAssignee === (int)$pm['id'] ? ' selected' : '' ?>>👤 <?= e($pm['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <input class="sr-input" type="date" name="date" value="<?= e($fDate) ?>" title="Filtrar por data">
      <select class="sr-input" name="status">
        <option value="">Todos os status</option>
        <?php foreach (PORTAL_TASK_STATUSES as $sk => $sv): ?>
          <option value="<?= $sk ?>"<?= $fStatus === $sk ? ' selected' : '' ?>><?= e($sv) ?></option>
        <?php endforeach; ?>
      </select>
      <select class="sr-input" name="planned">
        <option value="">Planejadas e não planejadas</option>
        <option value="1"<?= $fPlanned === '1' ? ' selected' : '' ?>>📅 Somente Planejadas</option>
        <option value="0"<?= $fPlanned === '0' ? ' selected' : '' ?>>⚡ Somente Não Planejadas</option>
      </select>
      <button class="sr-btn sr-btn-primary sr-btn-sm">Filtrar</button>
      <?php if ($fQuery !== '' || $fAssignee > 0 || $fDate !== '' || $fStatus !== '' || $fPlanned !== ''): ?>
        <a class="sr-btn sr-btn-secondary sr-btn-sm" href="<?= e($url('tasks', ['tab' => $tab])) ?>">Limpar</a>
      <?php endif; ?>
    </form>
  </section>
  <?php endif; ?>

  <?php if ($tab === 'list'): ?>
    <section class="pt-panel">
      <?php if (!$tasks): ?><p class="pt-muted">Nenhuma tarefa encontrada com os filtros atuais.</p><?php endif; ?>
      <?php foreach ($tasks as $t) $renderTaskCard($t); ?>
    </section>

  <?php elseif ($tab === 'day'):
    $byDay = [];
    foreach ($tasks as $t) {
        $d = trim((string)($t['due_date'] ?? ''));
        $key = $d !== '' ? $d : 'sem_data';
        $byDay[$key][] = $t;
    }
    uksort($byDay, static function (string $a, string $b): int {
        if ($a === 'sem_data') return 1;
        if ($b === 'sem_data') return -1;
        return strcmp($a, $b);
    });
    $today = date('Y-m-d');
  ?>
    <?php if (!$byDay): ?>
      <section class="pt-panel"><p class="pt-muted">Nenhuma atividade encontrada para os filtros selecionados.</p></section>
    <?php else: ?>
      <?php foreach ($byDay as $dayKey => $dayTasks):
        $dayLabel = $dayKey === 'sem_data'
            ? 'Sem data definida'
            : (date('d/m/Y', strtotime($dayKey)) . ($dayKey === $today ? ' · Hoje' : ''));
      ?>
        <section class="pt-panel">
          <div class="pt-panel-head">
            <h2>📅 <?= e($dayLabel) ?> <span class="pt-count"><?= count($dayTasks) ?></span></h2>
          </div>
          <?php foreach ($dayTasks as $t) $renderTaskCard($t); ?>
        </section>
      <?php endforeach; ?>
    <?php endif; ?>

  <?php elseif ($tab === 'board'):
    $plannedTasks = array_values(array_filter($tasks, static fn($t) => !isset($t['is_planned']) || (int)$t['is_planned'] === 1));
    $unplannedTasks = array_values(array_filter($tasks, static fn($t) => isset($t['is_planned']) && (int)$t['is_planned'] === 0));
  ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:18px;align-items:start;">
      <section class="pt-panel">
        <div class="pt-panel-head">
          <h2>📅 Esteira · Planejadas <span class="pt-count"><?= count($plannedTasks) ?></span></h2>
        </div>
        <?php if (!$plannedTasks): ?><p class="pt-muted">Nenhuma tarefa planejada.</p><?php endif; ?>
        <?php foreach ($plannedTasks as $t) $renderTaskCard($t, true); ?>
      </section>
      <section class="pt-panel">
        <div class="pt-panel-head">
          <h2>⚡ Esteira · Não Planejadas <span class="pt-count"><?= count($unplannedTasks) ?></span></h2>
        </div>
        <?php if (!$unplannedTasks): ?><p class="pt-muted">Nenhuma tarefa não planejada.</p><?php endif; ?>
        <?php foreach ($unplannedTasks as $t) $renderTaskCard($t, true); ?>
      </section>
    </div>

  <?php elseif ($tab === 'gantt'):
    portal_render_gantt($tasks, $portal, $csrf, $canEdit);
  elseif ($tab === 'network'):
    portal_render_network($tasks, $allTasks, $portal, $csrf, $canEdit, $hidden);
  elseif ($tab === 'resources'):
    portal_render_resources($tasks, $portalMembers);
  elseif ($tab === 'new' && $canEdit): ?>
    <section class="pt-panel" style="max-width:760px;">
      <div class="pt-panel-head"><h2>➕ Criar Nova Tarefa</h2></div>
      <form method="post" enctype="multipart/form-data">
        <?= $hidden('create_task', ['tab' => 'list']) ?>
        <?php $renderTaskFormFields($fDate); ?>
        <div class="pt-dialog-actions" style="justify-content:flex-start;">
          <button class="sr-btn sr-btn-primary">Criar Tarefa</button>
        </div>
      </form>
    </section>
  <?php endif; ?>

  <?php if ($canEdit): ?>
  <dialog id="dlgNewTask" class="pt-dialog">
    <form method="post" enctype="multipart/form-data">
      <?= $hidden('create_task', ['tab' => $tab === 'new' ? 'list' : $tab]) ?>
      <h3>Nova Tarefa</h3>
      <?php $renderTaskFormFields($fDate); ?>
      <div class="pt-dialog-actions">
        <button type="button" class="sr-btn sr-btn-secondary" onclick="this.closest('dialog').close()">Cancelar</button>
        <button class="sr-btn sr-btn-primary">Criar</button>
      </div>
    </form>
  </dialog>
  <?php endif; ?>

<?php
/* =====================================================================
 * WORKFLOWS
 * ===================================================================== */
elseif ($page === 'workflows'):
    $stWf = $pdo->prepare('SELECT w.*, l.name AS list_name FROM portal_workflows w LEFT JOIN portal_lists l ON l.id = w.trigger_list_id WHERE w.portal_id = ? ORDER BY w.id DESC');
    $stWf->execute([$pid]);
    $workflows = $stWf->fetchAll();
    $stLists = $pdo->prepare('SELECT id, name FROM portal_lists WHERE portal_id = ? ORDER BY name');
    $stLists->execute([$pid]);
    $wfLists = $stLists->fetchAll();
    $stLogs = $pdo->prepare('SELECT lg.*, wf.name AS wf_name FROM portal_workflow_logs lg JOIN portal_workflows wf ON wf.id = lg.workflow_id WHERE wf.portal_id = ? ORDER BY lg.id DESC LIMIT 20');
    $stLogs->execute([$pid]);
    $wfLogs = $stLogs->fetchAll();
?>
  <div class="pt-page-head">
    <div><h1>Workflows</h1><p class="pt-muted">Automatize tarefas, notificações e envio de e-mails para o grupo do portal.</p></div>
    <?php if ($canEdit): ?><button class="sr-btn sr-btn-primary" onclick="document.getElementById('dlgNewWf').showModal()">+ Novo workflow</button><?php endif; ?>
  </div>

  <section class="pt-panel">
    <?php if (!$workflows): ?><p class="pt-muted">Nenhum workflow configurado ainda.</p><?php endif; ?>
    <?php foreach ($workflows as $wf):
      $cfg = json_decode((string)$wf['action_config_json'], true) ?: [];
    ?>
      <div class="pt-item">
        <div class="pt-item-icon"><?= !empty($wf['active']) ? '⚡' : '⏸️' ?></div>
        <div class="pt-item-main">
          <div class="pt-item-title">
            <?= e($wf['name']) ?>
            <span class="sr-badge"><?= !empty($wf['active']) ? 'Ativo' : 'Pausado' ?></span>
          </div>
          <div class="pt-muted pt-small">
            Gatilho: <strong><?= e(PORTAL_WORKFLOW_TRIGGERS[$wf['trigger_type']] ?? $wf['trigger_type']) ?></strong>
            <?= $wf['list_name'] ? ' (' . e($wf['list_name']) . ')' : '' ?>
            → Ação: <strong><?= e(PORTAL_WORKFLOW_ACTIONS[$wf['action_type']] ?? $wf['action_type']) ?></strong>
            <?= $wf['last_run_at'] ? ' · Última execução: ' . e(portal_fmt_date($wf['last_run_at'])) : '' ?>
          </div>
        </div>
        <?php if ($canEdit): ?>
        <div class="pt-item-actions">
          <form method="post"><?= $hidden('run_workflow', ['workflow_id' => $wf['id']]) ?><button class="sr-btn sr-btn-primary sr-btn-sm">▶ Executar</button></form>
          <form method="post"><?= $hidden('toggle_workflow', ['workflow_id' => $wf['id']]) ?><button class="sr-btn sr-btn-secondary sr-btn-sm"><?= !empty($wf['active']) ? 'Pausar' : 'Ativar' ?></button></form>
          <?php if ($canManage): ?>
            <form method="post" onsubmit="return confirm('Excluir este workflow?')"><?= $hidden('delete_workflow', ['workflow_id' => $wf['id']]) ?><button class="sr-btn sr-btn-danger sr-btn-sm">✕</button></form>
          <?php endif; ?>
        </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </section>

  <?php if ($wfLogs): ?>
  <section class="pt-panel">
    <div class="pt-panel-head"><h2>Histórico de execuções</h2></div>
    <?php foreach ($wfLogs as $lg): ?>
      <div class="pt-item">
        <div class="pt-item-icon"><?= $lg['status'] === 'ok' ? '✅' : '⚠️' ?></div>
        <div class="pt-item-main">
          <div class="pt-item-title"><?= e($lg['wf_name']) ?></div>
          <div class="pt-muted pt-small"><?= e((string)$lg['summary']) ?> · <?= e(portal_fmt_date($lg['created_at'])) ?></div>
        </div>
      </div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

  <?php if ($canEdit): ?>
  <dialog id="dlgNewWf" class="pt-dialog">
    <form method="post">
      <?= $hidden('create_workflow') ?>
      <h3>Novo Workflow</h3>
      <div class="sr-form-group"><label class="sr-label">Nome</label><input class="sr-input" name="name" required placeholder="Ex: Avisar grupo sobre novo item"></div>
      <div class="sr-form-group"><label class="sr-label">Gatilho</label>
        <select class="sr-input" name="trigger_type">
          <?php foreach (PORTAL_WORKFLOW_TRIGGERS as $tk => $tv): ?>
            <option value="<?= $tk ?>"><?= e($tv) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="sr-form-group"><label class="sr-label">Lista associada (opcional, para gatilhos de Lista)</label>
        <select class="sr-input" name="trigger_list_id">
          <option value="0">— Qualquer lista —</option>
          <?php foreach ($wfLists as $wl): ?>
            <option value="<?= (int)$wl['id'] ?>"><?= e($wl['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="sr-form-group"><label class="sr-label">Ação</label>
        <select class="sr-input" name="action_type">
          <?php foreach (PORTAL_WORKFLOW_ACTIONS as $ak => $av): ?>
            <option value="<?= $ak ?>"><?= e($av) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="sr-form-group"><label class="sr-label">E-mails (somente se escolher destinatários específicos)</label><input class="sr-input" name="email_to" placeholder="a@dominio.com, b@dominio.com"></div>
      <div class="sr-form-group"><label class="sr-label">Assunto / Título</label><input class="sr-input" name="subject" placeholder="[{{portal}}] Atualização em {{lista}}"></div>
      <div class="sr-form-group"><label class="sr-label">Mensagem (variáveis: {{portal}}, {{usuario}}, {{lista}}, {{item}}, {{tarefa}})</label><textarea class="sr-input" name="body" rows="3" placeholder="Olá grupo, {{usuario}} atualizou {{lista}}: {{item}}"></textarea></div>
      <div class="pt-dialog-actions">
        <button type="button" class="sr-btn sr-btn-secondary" onclick="this.closest('dialog').close()">Cancelar</button>
        <button class="sr-btn sr-btn-primary">Criar Workflow</button>
      </div>
    </form>
  </dialog>
  <?php endif; ?>

<?php endif;

portal_layout_end();
