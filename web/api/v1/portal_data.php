<?php
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../lib/portal.php';

api_require_method('GET');
$u = api_user($pdo);
portal_ensure_schema($pdo);

$slug = trim((string)($_GET['site'] ?? ''));
$type = trim((string)($_GET['type'] ?? 'docs'));
if ($slug === '') {
    api_json(['ok' => false, 'error' => 'site_required'], 422);
}

$st = $pdo->prepare('SELECT * FROM portals WHERE slug = ? AND active = 1 LIMIT 1');
$st->execute([$slug]);
$portal = $st->fetch();
$apiRole = $portal ? portal_role($pdo, $u, $portal) : null;
if (!$portal || $apiRole === null) {
    api_json(['ok' => false, 'error' => 'forbidden'], 403);
}
$portalId = (int)$portal['id'];
$acl = portal_acl_context($pdo, $portalId, $u, $apiRole);

if ($type === 'download_doc') {
    $docId = (int)($_GET['doc_id'] ?? 0);
    if ($docId <= 0) {
        api_json(['ok' => false, 'error' => 'doc_id_required'], 422);
    }
    $q = $pdo->prepare('
        SELECT d.id, d.folder_id, d.original_name, d.stored_name, d.mime_type, d.library_id, l.portal_id
        FROM portal_documents d
        JOIN portal_libraries l ON l.id = d.library_id
        WHERE d.id = ? AND l.portal_id = ?
        LIMIT 1
    ');
    $q->execute([$docId, $portalId]);
    $row = $q->fetch();
    if (!$row || !portal_acl_can_read_doc($acl, $row)) {
        api_json(['ok' => false, 'error' => 'doc_not_found'], 404);
    }
    $path = portal_document_path($pdo, (int)$row['library_id'], $portalId, (string)$row['stored_name']);
    if ($path === '' || !is_file($path)) {
        api_json(['ok' => false, 'error' => 'file_missing_on_disk'], 404);
    }
    $name = str_replace(['"', "\r", "\n"], '', (string)$row['original_name']);
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . $name . '"');
    readfile($path);
    exit;
}

if ($type === 'lists') {
    $listsOut = [];
    try {
        $stL = $pdo->prepare('SELECT id, name, description, columns_json FROM portal_lists WHERE portal_id = ? ORDER BY id DESC');
        $stL->execute([$portalId]);
        foreach ($stL->fetchAll() as $l) {
            $cols = json_decode((string)$l['columns_json'], true);
            if (!is_array($cols)) $cols = [];
            $colNames = [];
            foreach ($cols as $c) {
                $colNames[] = is_array($c) ? (string)($c['name'] ?? $c['label'] ?? '') : (string)$c;
            }
            $stI = $pdo->prepare('SELECT id, data_json, created_at FROM portal_list_items WHERE list_id = ? ORDER BY id ASC LIMIT 500');
            $stI->execute([(int)$l['id']]);
            $itemsOut = [];
            foreach ($stI->fetchAll() as $it) {
                $data = json_decode((string)$it['data_json'], true);
                if (!is_array($data)) $data = [];
                $cells = [];
                foreach ($colNames as $idx => $cn) {
                    $val = $data[$cn] ?? ($data[(string)$idx] ?? '');
                    $cells[] = is_scalar($val) ? (string)$val : json_encode($val, JSON_UNESCAPED_UNICODE);
                }
                $itemsOut[] = [
                    'id'         => (int)$it['id'],
                    'cells'      => $cells,
                    'created_at' => (string)$it['created_at'],
                ];
            }
            $listsOut[] = [
                'id'          => (int)$l['id'],
                'name'        => (string)$l['name'],
                'description' => (string)($l['description'] ?? ''),
                'columns'     => $colNames,
                'items'       => $itemsOut,
            ];
        }
    } catch (Throwable $e) {
    }
    api_json([
        'ok'     => true,
        'portal' => ['id' => $portalId, 'name' => (string)$portal['name'], 'slug' => (string)$portal['slug']],
        'lists'  => $listsOut,
    ]);
}

/* Padrão: docs (bibliotecas, pastas e documentos) */
$libs = [];
$folders = [];
$docs = [];
try {
    $stLib = $pdo->prepare('SELECT id, name, description FROM portal_libraries WHERE portal_id = ? ORDER BY id ASC');
    $stLib->execute([$portalId]);
    foreach ($stLib->fetchAll() as $r) {
        if (!portal_acl_can_see_container($acl, (int)$r['id'], null)) {
            continue;
        }
        $libs[] = [
            'id'          => (int)$r['id'],
            'name'        => (string)$r['name'],
            'description' => (string)($r['description'] ?? ''),
        ];
    }

    $stFld = $pdo->prepare('
        SELECT f.id, f.library_id, f.parent_id, f.name
        FROM portal_folders f
        JOIN portal_libraries l ON l.id = f.library_id
        WHERE l.portal_id = ?
        ORDER BY f.name ASC
    ');
    $stFld->execute([$portalId]);
    foreach ($stFld->fetchAll() as $r) {
        if (!portal_acl_can_see_container($acl, (int)$r['library_id'], (int)$r['id'])) {
            continue;
        }
        $folders[] = [
            'id'         => (int)$r['id'],
            'library_id' => (int)$r['library_id'],
            'parent_id'  => (int)($r['parent_id'] ?? 0),
            'name'       => (string)$r['name'],
        ];
    }

    $stDoc = $pdo->prepare('
        SELECT d.id, d.library_id, d.folder_id, d.original_name, d.file_size, d.mime_type, d.created_at
        FROM portal_documents d
        JOIN portal_libraries l ON l.id = d.library_id
        WHERE l.portal_id = ?
        ORDER BY d.original_name ASC
    ');
    $stDoc->execute([$portalId]);
    foreach ($stDoc->fetchAll() as $r) {
        if (!portal_acl_can_read_doc($acl, $r)) {
            continue;
        }
        $docs[] = [
            'id'            => (int)$r['id'],
            'library_id'    => (int)$r['library_id'],
            'folder_id'     => (int)($r['folder_id'] ?? 0),
            'original_name' => (string)$r['original_name'],
            'file_size'     => (int)$r['file_size'],
            'mime_type'     => (string)($r['mime_type'] ?? ''),
            'created_at'    => (string)$r['created_at'],
        ];
    }
} catch (Throwable $e) {
}

api_json([
    'ok'        => true,
    'portal'    => ['id' => $portalId, 'name' => (string)$portal['name'], 'slug' => (string)$portal['slug']],
    'libraries' => $libs,
    'folders'   => $folders,
    'documents' => $docs,
]);
