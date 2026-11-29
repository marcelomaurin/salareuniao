<?php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';
api_require_method('GET', 'POST');
$user = api_user($pdo);
$me = (int)($user['id'] ?? 0);
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

function ensure_portals_tables(PDO $pdo): void {
    if (db_is_pgsql($pdo)) {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS portals (
                id SERIAL PRIMARY KEY,
                slug VARCHAR(100) NOT NULL UNIQUE,
                name VARCHAR(160) NOT NULL,
                description TEXT NULL,
                owner_user_id INT NOT NULL,
                visibility VARCHAR(32) NOT NULL DEFAULT 'private',
                active SMALLINT NOT NULL DEFAULT 1,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS portal_members (
                id SERIAL PRIMARY KEY,
                portal_id INT NOT NULL,
                user_id INT NOT NULL,
                role VARCHAR(32) NOT NULL DEFAULT 'member',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (portal_id, user_id)
            )
        ");
    } else {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS portals (
                id INT AUTO_INCREMENT PRIMARY KEY,
                slug VARCHAR(100) NOT NULL UNIQUE,
                name VARCHAR(160) NOT NULL,
                description TEXT NULL,
                owner_user_id INT NOT NULL,
                visibility VARCHAR(32) NOT NULL DEFAULT 'private',
                active TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS portal_members (
                id INT AUTO_INCREMENT PRIMARY KEY,
                portal_id INT NOT NULL,
                user_id INT NOT NULL,
                role VARCHAR(32) NOT NULL DEFAULT 'member',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_portal_user (portal_id, user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }
}

function portal_slugify(string $name): string {
    $s = strtolower(trim($name));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
    $s = trim($s, '-');
    return $s !== '' ? substr($s, 0, 80) : ('portal-' . time());
}

function format_participant_row(array $u, int $unread): array {
    return [
        'id'           => (int)$u['id'],
        'name'         => (string)$u['name'],
        'email'        => (string)$u['email'],
        'role'         => (string)$u['role'],
        'cargo'        => (string)($u['cargo'] ?? ''),
        'sessao'       => (string)($u['sessao'] ?? ''),
        'ramal'        => (string)($u['ramal'] ?? ''),
        'is_ai'        => !empty($u['is_ai']),
        'unread_count' => $unread,
    ];
}

try {
    ensure_portals_tables($pdo);
} catch (Throwable $e) {
    // ignore if already exists or lacks DDL perms
}

if ($method === 'GET') {
    // Active portals (sub-sites)
    $stPortals = $pdo->query("SELECT id, slug, name, owner_user_id, visibility FROM portals WHERE active = 1 ORDER BY name ASC, id ASC");
    $portals = $stPortals->fetchAll() ?: [];

    // Active users except current user
    $stUsers = $pdo->prepare("
        SELECT id, name, email, role, cargo, sessao, ramal, is_ai
        FROM users
        WHERE active = 1 AND id <> :me
        ORDER BY is_ai DESC, name ASC
    ");
    $stUsers->execute([':me' => $me]);
    $allUsers = $stUsers->fetchAll() ?: [];
    $usersById = [];
    foreach ($allUsers as $u) {
        $usersById[(int)$u['id']] = $u;
    }

    // Unread counts per sender
    $unreadMap = [];
    try {
        $stUnread = $pdo->prepare("
            SELECT sender_id, COUNT(*) AS cnt
            FROM direct_messages
            WHERE recipient_id = :me AND read_at IS NULL
            GROUP BY sender_id
        ");
        $stUnread->execute([':me' => $me]);
        foreach ($stUnread->fetchAll() ?: [] as $row) {
            $unreadMap[(int)$row['sender_id']] = (int)$row['cnt'];
        }
    } catch (Throwable $e) {
        // direct_messages may not exist yet
    }

    // Portal memberships
    $stMembers = $pdo->query("SELECT portal_id, user_id FROM portal_members ORDER BY portal_id ASC, id ASC");
    $memberships = $stMembers->fetchAll() ?: [];
    $portalUserIds = [];
    $myPortalIds = [];
    $assignedUserIds = [];
    foreach ($memberships as $m) {
        $pid = (int)$m['portal_id'];
        $uid = (int)$m['user_id'];
        if ($uid === $me) {
            $myPortalIds[$pid] = true;
        }
        if (!isset($portalUserIds[$pid])) {
            $portalUserIds[$pid] = [];
        }
        if (isset($usersById[$uid])) {
            $portalUserIds[$pid][$uid] = true;
        }
    }

    $result = [];
    foreach ($portals as $p) {
        $pid = (int)$p['id'];
        $vis = strtolower(trim((string)($p['visibility'] ?? 'private')));
        $isPublic = in_array($vis, ['internal', 'public'], true);
        $isMember = isset($myPortalIds[$pid]) || ((int)($p['owner_user_id'] ?? 0) === $me);
        if (!$isPublic && !$isMember) {
            continue;
        }

        $participants = [];
        foreach (array_keys($portalUserIds[$pid] ?? []) as $uid) {
            $assignedUserIds[$uid] = true;
            $u = $usersById[$uid];
            $participants[] = format_participant_row($u, (int)($unreadMap[$uid] ?? 0));
        }
        $result[] = [
            'id'           => $pid,
            'name'         => (string)$p['name'],
            'slug'         => (string)$p['slug'],
            'visibility'   => $vis,
            'url'          => 'portal.php?slug=' . rawurlencode((string)$p['slug']),
            'participants' => $participants,
        ];
    }

    // Unassigned AI assistants / general users so no active contact disappears
    $unassignedAi = [];
    $unassignedHuman = [];
    foreach ($allUsers as $u) {
        $uid = (int)$u['id'];
        if (isset($assignedUserIds[$uid])) {
            continue;
        }
        $row = format_participant_row($u, (int)($unreadMap[$uid] ?? 0));
        if (!empty($u['is_ai'])) {
            $unassignedAi[] = $row;
        } else {
            $unassignedHuman[] = $row;
        }
    }

    if ($unassignedAi) {
        $result[] = [
            'id'           => 0,
            'name'         => 'Assistentes IA',
            'slug'         => 'assistentes-ia',
            'url'          => '',
            'participants' => $unassignedAi,
        ];
    }
    if ($unassignedHuman) {
        $result[] = [
            'id'           => 0,
            'name'         => 'Sem Portal',
            'slug'         => 'sem-portal',
            'url'          => '',
            'participants' => $unassignedHuman,
        ];
    }

    api_json(['ok' => true, 'sites' => $result]);
}

// POST: admin creates or deletes a portal
if (($user['role'] ?? '') !== 'admin') {
    api_json(['ok' => false, 'error' => 'Acesso restrito a administradores'], 403);
}

$body = api_input();
$action = trim((string)($body['action'] ?? 'create'));

if ($action === 'delete') {
    $id = (int)($body['id'] ?? 0);
    if ($id <= 0) {
        api_json(['ok' => false, 'error' => 'ID invalido'], 400);
    }
    require_once __DIR__ . '/../../lib/docstore.php';
    docstore_delete_portal($pdo, $id);
    $pdo->prepare("DELETE FROM portal_members WHERE portal_id = :id")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM portals WHERE id = :id")->execute([':id' => $id]);
    api_json(['ok' => true]);
}

$name = trim((string)($body['name'] ?? ''));
$slug = trim((string)($body['slug'] ?? ''));
if ($name === '') {
    api_json(['ok' => false, 'error' => 'Nome do portal obrigatorio'], 400);
}
if ($slug === '') {
    $slug = portal_slugify($name);
}

$st = $pdo->prepare("INSERT INTO portals (slug, name, owner_user_id, visibility, active) VALUES (:slug, :name, :owner, 'private', 1)");
$st->execute([':slug' => $slug, ':name' => $name, ':owner' => $me]);
$newId = (int)$pdo->lastInsertId();
if ($newId > 0) {
    $pdo->prepare("INSERT INTO portal_members (portal_id, user_id, role) VALUES (:pid, :uid, 'owner')")
        ->execute([':pid' => $newId, ':uid' => $me]);
}
api_json(['ok' => true, 'id' => $newId, 'name' => $name, 'slug' => $slug]);
