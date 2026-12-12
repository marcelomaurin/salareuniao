<?php
declare(strict_types=1);

/*
 * Permissão por biblioteca, pasta e documento (modelo SharePoint).
 *
 * Por padrão tudo herda o acesso do site: proprietário e membro editam, visitante só lê.
 * Um proprietário pode marcar uma biblioteca, pasta ou documento como RESTRITO: a partir
 * dali a herança é quebrada e só entram as pessoas listadas, com "ler" ou "editar".
 * O que fica dentro de um item restrito segue a restrição dele, a não ser que também
 * tenha restrição própria (a restrição mais próxima do item é a que vale).
 *
 * Proprietários do site (e administradores do sistema) sempre têm acesso total,
 * para não perderem o controle do conteúdo.
 */

function portal_acl_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $pg = db_is_pgsql($pdo);
    $id = $pg ? 'BIGSERIAL PRIMARY KEY' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
    $ref = $pg ? 'BIGINT' : 'BIGINT UNSIGNED';
    $ts = $pg ? 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP' : 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP';
    $end = $pg ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS portal_acl_restricted (
            object_type VARCHAR(12) NOT NULL,
            object_id {$ref} NOT NULL,
            portal_id {$ref} NOT NULL,
            restricted_by {$ref} NULL,
            restricted_at {$ts},
            PRIMARY KEY (object_type, object_id)
        ){$end}");
        $pdo->exec("CREATE TABLE IF NOT EXISTS portal_acl_grants (
            id {$id},
            portal_id {$ref} NOT NULL,
            object_type VARCHAR(12) NOT NULL,
            object_id {$ref} NOT NULL,
            user_id {$ref} NOT NULL,
            access VARCHAR(8) NOT NULL DEFAULT 'read',
            granted_by {$ref} NULL,
            granted_at {$ts},
            UNIQUE (object_type, object_id, user_id)
        ){$end}");
    } catch (Throwable $e) {
        error_log('portal_acl schema: ' . $e->getMessage());
    }
}

/**
 * Carrega de uma vez, para o site e o usuário, tudo o que o cálculo de acesso precisa.
 * $role é o papel do usuário no site (owner, member, visitor).
 */
function portal_acl_context(PDO $pdo, int $portalId, ?array $user, ?string $role): array
{
    portal_acl_ensure_schema($pdo);
    $ctx = [
        'portal_id' => $portalId,
        'user_id' => (int)($user['id'] ?? 0),
        'role' => $role,
        'restricted' => [],
        'grants' => [],
        'folders' => [],
        'doc_place' => [],
        'navigable' => [],
    ];
    $st = $pdo->prepare('SELECT object_type, object_id FROM portal_acl_restricted WHERE portal_id = ?');
    $st->execute([$portalId]);
    foreach ($st->fetchAll() as $r) {
        $ctx['restricted'][$r['object_type'] . ':' . $r['object_id']] = true;
    }
    if ($ctx['user_id'] > 0) {
        $st = $pdo->prepare('SELECT object_type, object_id, access FROM portal_acl_grants WHERE portal_id = ? AND user_id = ?');
        $st->execute([$portalId, $ctx['user_id']]);
        foreach ($st->fetchAll() as $r) {
            $ctx['grants'][$r['object_type'] . ':' . $r['object_id']] = $r['access'] === 'edit' ? 'edit' : 'read';
        }
    }
    $st = $pdo->prepare('SELECT f.id, f.parent_id, f.library_id FROM portal_folders f JOIN portal_libraries l ON l.id = f.library_id WHERE l.portal_id = ?');
    $st->execute([$portalId]);
    foreach ($st->fetchAll() as $f) {
        $ctx['folders'][(int)$f['id']] = ['parent' => $f['parent_id'] !== null ? (int)$f['parent_id'] : null, 'lib' => (int)$f['library_id']];
    }
    // Pastas e bibliotecas acima de um item restrito liberado ao usuário: ele pode navegar
    // por elas até chegar ao item, mesmo sem ver o resto do conteúdo.
    if ($ctx['grants']) {
        $docIds = [];
        foreach (array_keys($ctx['grants']) as $k) {
            [$t, $oid] = explode(':', $k);
            if ($t === 'document') {
                $docIds[] = (int)$oid;
            }
        }
        if ($docIds) {
            $in = implode(',', array_map('intval', $docIds));
            foreach ($pdo->query("SELECT id, library_id, folder_id FROM portal_documents WHERE id IN ($in)")->fetchAll() as $d) {
                $ctx['doc_place'][(int)$d['id']] = ['lib' => (int)$d['library_id'], 'folder' => $d['folder_id'] !== null ? (int)$d['folder_id'] : null];
            }
        }
        foreach (array_keys($ctx['grants']) as $k) {
            [$t, $oid] = explode(':', $k);
            $oid = (int)$oid;
            if ($t === 'document' && isset($ctx['doc_place'][$oid])) {
                $ctx['navigable']['library:' . $ctx['doc_place'][$oid]['lib']] = true;
                $f = $ctx['doc_place'][$oid]['folder'];
            } elseif ($t === 'folder' && isset($ctx['folders'][$oid])) {
                $ctx['navigable']['library:' . $ctx['folders'][$oid]['lib']] = true;
                $f = $ctx['folders'][$oid]['parent'];
            } else {
                continue;
            }
            $guard = 0;
            while ($f !== null && isset($ctx['folders'][$f]) && $guard++ < 60) {
                $ctx['navigable']['folder:' . $f] = true;
                $f = $ctx['folders'][$f]['parent'];
            }
        }
    }
    return $ctx;
}

/** Cadeia do item até a biblioteca: [['document', id], ['folder', id], ..., ['library', id]]. */
function portal_acl_chain(array $ctx, int $libraryId, ?int $folderId, ?int $documentId = null): array
{
    $chain = [];
    if ($documentId) {
        $chain[] = ['document', $documentId];
    }
    $guard = 0;
    while ($folderId !== null && $folderId > 0 && $guard++ < 60) {
        $chain[] = ['folder', $folderId];
        $folderId = $ctx['folders'][$folderId]['parent'] ?? null;
    }
    $chain[] = ['library', $libraryId];
    return $chain;
}

/** Acesso de quem não está sob restrição, pelo papel no site. */
function portal_acl_role_access(?string $role): ?string
{
    if ($role === 'owner' || $role === 'member') {
        return 'edit';
    }
    return $role === 'visitor' ? 'read' : null;
}

/** 'edit', 'read' ou null (sem acesso). */
function portal_acl_access(array $ctx, int $libraryId, ?int $folderId, ?int $documentId = null): ?string
{
    if ($ctx['role'] === 'owner') {
        return 'edit';
    }
    foreach (portal_acl_chain($ctx, $libraryId, $folderId, $documentId) as [$t, $oid]) {
        $k = $t . ':' . $oid;
        if (isset($ctx['restricted'][$k])) {
            return $ctx['grants'][$k] ?? null;
        }
    }
    return portal_acl_role_access($ctx['role']);
}

function portal_acl_can_read(array $ctx, int $libraryId, ?int $folderId, ?int $documentId = null): bool
{
    return portal_acl_access($ctx, $libraryId, $folderId, $documentId) !== null;
}

function portal_acl_can_edit(array $ctx, int $libraryId, ?int $folderId, ?int $documentId = null): bool
{
    return portal_acl_access($ctx, $libraryId, $folderId, $documentId) === 'edit';
}

/** Mostra a pasta/biblioteca na navegação: tem acesso a ela ou a algo liberado dentro dela. */
function portal_acl_can_see_container(array $ctx, int $libraryId, ?int $folderId): bool
{
    if (portal_acl_can_read($ctx, $libraryId, $folderId)) {
        return true;
    }
    return isset($ctx['navigable'][$folderId ? 'folder:' . $folderId : 'library:' . $libraryId]);
}

function portal_acl_can_read_doc(array $ctx, array $doc): bool
{
    return portal_acl_can_read($ctx, (int)$doc['library_id'], isset($doc['folder_id']) && $doc['folder_id'] !== null ? (int)$doc['folder_id'] : null, (int)$doc['id']);
}

function portal_acl_can_edit_doc(array $ctx, array $doc): bool
{
    return portal_acl_can_edit($ctx, (int)$doc['library_id'], isset($doc['folder_id']) && $doc['folder_id'] !== null ? (int)$doc['folder_id'] : null, (int)$doc['id']);
}

function portal_acl_is_restricted(array $ctx, string $type, int $id): bool
{
    return isset($ctx['restricted'][$type . ':' . $id]);
}

/**
 * Pode excluir a pasta com tudo dentro? Precisa poder editar a pasta e cada subpasta
 * e documento restritos que ela contém (senão apagaria o que não pode ver).
 */
function portal_acl_can_delete_folder(PDO $pdo, array $ctx, int $libraryId, int $folderId): bool
{
    if (!portal_acl_can_edit($ctx, $libraryId, $folderId)) {
        return false;
    }
    if ($ctx['role'] === 'owner') {
        return true;
    }
    $ids = [$folderId];
    for ($i = 0; $i < count($ids) && $i < 5000; $i++) {
        foreach ($ctx['folders'] as $fid => $f) {
            if ($f['parent'] === $ids[$i]) {
                $ids[] = $fid;
            }
        }
    }
    foreach ($ids as $fid) {
        if (!portal_acl_can_edit($ctx, $libraryId, $fid)) {
            return false;
        }
    }
    $in = implode(',', array_map('intval', $ids));
    foreach ($pdo->query("SELECT id, library_id, folder_id FROM portal_documents WHERE folder_id IN ($in)")->fetchAll() as $d) {
        if (!portal_acl_can_edit_doc($ctx, $d)) {
            return false;
        }
    }
    return true;
}

/* ---------- Gestão (somente proprietários do site) ---------- */

function portal_acl_valid_type(string $type): bool
{
    return in_array($type, ['library', 'folder', 'document'], true);
}

/** Quebra a herança. Copia o acesso atual dos membros para não trancar ninguém sem querer. */
function portal_acl_restrict(PDO $pdo, int $portalId, string $type, int $objectId, int $byUserId, bool $copyMembers = true): void
{
    portal_acl_ensure_schema($pdo);
    $st = $pdo->prepare('SELECT 1 FROM portal_acl_restricted WHERE object_type = ? AND object_id = ?');
    $st->execute([$type, $objectId]);
    if ($st->fetchColumn()) {
        return;
    }
    $pdo->prepare('INSERT INTO portal_acl_restricted (object_type, object_id, portal_id, restricted_by) VALUES (?, ?, ?, ?)')
        ->execute([$type, $objectId, $portalId, $byUserId ?: null]);
    if ($copyMembers) {
        $st = $pdo->prepare("SELECT user_id, role FROM portal_members WHERE portal_id = ? AND role IN ('member', 'visitor')");
        $st->execute([$portalId]);
        foreach ($st->fetchAll() as $m) {
            portal_acl_grant($pdo, $portalId, $type, $objectId, (int)$m['user_id'], $m['role'] === 'member' ? 'edit' : 'read', $byUserId);
        }
    }
}

/** Volta a herdar do site (remove a restrição e as pessoas liberadas neste item). */
function portal_acl_inherit(PDO $pdo, string $type, int $objectId): void
{
    portal_acl_ensure_schema($pdo);
    $pdo->prepare('DELETE FROM portal_acl_restricted WHERE object_type = ? AND object_id = ?')->execute([$type, $objectId]);
    $pdo->prepare('DELETE FROM portal_acl_grants WHERE object_type = ? AND object_id = ?')->execute([$type, $objectId]);
}

function portal_acl_grant(PDO $pdo, int $portalId, string $type, int $objectId, int $userId, string $access, int $byUserId): void
{
    portal_acl_ensure_schema($pdo);
    $access = $access === 'edit' ? 'edit' : 'read';
    $pdo->prepare('DELETE FROM portal_acl_grants WHERE object_type = ? AND object_id = ? AND user_id = ?')->execute([$type, $objectId, $userId]);
    $pdo->prepare('INSERT INTO portal_acl_grants (portal_id, object_type, object_id, user_id, access, granted_by) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$portalId, $type, $objectId, $userId, $access, $byUserId ?: null]);
}

function portal_acl_revoke(PDO $pdo, string $type, int $objectId, int $userId): void
{
    portal_acl_ensure_schema($pdo);
    $pdo->prepare('DELETE FROM portal_acl_grants WHERE object_type = ? AND object_id = ? AND user_id = ?')->execute([$type, $objectId, $userId]);
}

/** Pessoas liberadas num item, com nome e e-mail. */
function portal_acl_grants_for(PDO $pdo, string $type, int $objectId): array
{
    portal_acl_ensure_schema($pdo);
    $st = $pdo->prepare('SELECT g.user_id, g.access, g.granted_at, u.name, u.email FROM portal_acl_grants g LEFT JOIN users u ON u.id = g.user_id
                         WHERE g.object_type = ? AND g.object_id = ? ORDER BY u.name');
    $st->execute([$type, $objectId]);
    return $st->fetchAll();
}

/** Remove restrição e liberações de itens apagados. */
function portal_acl_forget(PDO $pdo, string $type, array $ids): void
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) {
        return;
    }
    portal_acl_ensure_schema($pdo);
    $in = implode(',', $ids);
    $pdo->prepare("DELETE FROM portal_acl_restricted WHERE object_type = ? AND object_id IN ($in)")->execute([$type]);
    $pdo->prepare("DELETE FROM portal_acl_grants WHERE object_type = ? AND object_id IN ($in)")->execute([$type]);
}
