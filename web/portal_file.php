<?php
declare(strict_types=1);

/* Download de documentos do Portal (?doc=id) e imagens de capa de notícias (?news=id). */

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/portal.php';

$user = require_login();
portal_ensure_schema($pdo);

$docId = (int)($_GET['doc'] ?? 0);
$newsId = (int)($_GET['news'] ?? 0);
$row = null;
if ($docId) {
    $st = $pdo->prepare('SELECT d.id, d.folder_id, d.original_name, d.stored_name, d.mime_type, d.library_id, l.portal_id FROM portal_documents d JOIN portal_libraries l ON l.id = d.library_id WHERE d.id = ?');
    $st->execute([$docId]);
    $row = $st->fetch();
} elseif ($newsId) {
    $st = $pdo->prepare('SELECT title AS original_name, cover_stored_name AS stored_name, cover_mime AS mime_type, portal_id FROM portal_news WHERE id = ? AND cover_stored_name IS NOT NULL');
    $st->execute([$newsId]);
    $row = $st->fetch();
}
if (!$row) { http_response_code(404); exit('Arquivo não encontrado.'); }

$st = $pdo->prepare('SELECT * FROM portals WHERE id = ? AND active = 1');
$st->execute([(int)$row['portal_id']]);
$portal = $st->fetch();
$fileRole = $portal ? portal_role($pdo, $user, $portal) : null;
if (!$portal || $fileRole === null) { http_response_code(403); exit('Acesso negado.'); }
// Permissão por biblioteca, pasta e documento
if ($docId && !portal_acl_can_read_doc(portal_acl_context($pdo, (int)$portal['id'], $user, $fileRole), $row)) {
    http_response_code(403);
    exit('Acesso negado.');
}

$path = $docId
    ? portal_document_path($pdo, (int)$row['library_id'], (int)$row['portal_id'], (string)$row['stored_name'])
    : portal_storage_dir((int)$row['portal_id']) . '/' . basename((string)$row['stored_name']);
// Versão anterior do documento (?ver=N), com a mesma permissão de leitura do documento
$verNo = (int)($_GET['ver'] ?? 0);
if ($docId && $verNo > 0) {
    $ver = portal_versions_get($pdo, $docId, $verNo);
    if (!$ver) { http_response_code(404); exit('Versão não encontrada.'); }
    $path = portal_versions_file_path((int)$row['portal_id'], $ver);
    $info = pathinfo((string)$ver['original_name']);
    $row['original_name'] = ($info['filename'] ?? 'arquivo') . ' (versão ' . $verNo . ')' . (isset($info['extension']) ? '.' . $info['extension'] : '');
    $row['mime_type'] = (string)$ver['mime_type'];
}
if ($path === '' || !is_file($path)) { http_response_code(404); exit('Arquivo não encontrado no servidor.'); }

$mime = (string)($row['mime_type'] ?: 'application/octet-stream');
$inlineTypes = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf'];
$inline = $newsId > 0 || (!empty($_GET['view']) && in_array($mime, $inlineTypes, true));
$name = (string)$row['original_name'];
$ascii = preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) ?: 'arquivo';

header('Content-Type: ' . ($inline ? $mime : 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
header('Cache-Control: private, max-age=300');
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
readfile($path);
