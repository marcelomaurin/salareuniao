<?php
require __DIR__ . '/_bootstrap.php';
api_require_method('GET', 'POST');
$u = api_user($pdo);
$me = (int)($u['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = api_input();
    $action = trim((string)($in['action'] ?? ''));
    if ($action === 'status') {
        $taskId = (int)($in['task_id'] ?? 0);
        $status = trim((string)($in['status'] ?? ''));
        if ($taskId <= 0 || !in_array($status, ['pendente', 'em_andamento', 'concluida'], true)) {
            api_json(['ok' => false, 'error' => 'invalid_params'], 400);
        }
        $stChk = $pdo->prepare("
            SELECT t.id
            FROM portal_tasks t
            JOIN portals p ON p.id = t.portal_id
            LEFT JOIN portal_members m ON m.portal_id = p.id AND m.user_id = ?
            WHERE t.id = ? AND p.active = 1
              AND (t.assigned_to = ? OR p.owner_user_id = ? OR m.user_id IS NOT NULL)
            LIMIT 1
        ");
        $stChk->execute([$me, $taskId, $me, $me]);
        if (!$stChk->fetchColumn()) {
            api_json(['ok' => false, 'error' => 'forbidden'], 403);
        }
        $pdo->prepare("UPDATE portal_tasks SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
            ->execute([$status, $taskId]);
        api_json(['ok' => true]);
    }
    api_json(['ok' => false, 'error' => 'unknown_action'], 400);
}

$tasks = [];
try {
    $st = $pdo->prepare("
        SELECT t.id, t.portal_id, t.title, t.description, t.status, t.priority, t.progress, t.start_date, t.due_date, t.assigned_to,
               p.name AS portal_name, p.slug AS portal_slug,
               au.name AS assignee_name
        FROM portal_tasks t
        JOIN portals p ON p.id = t.portal_id
        LEFT JOIN portal_members m ON m.portal_id = p.id AND m.user_id = ?
        LEFT JOIN users au ON au.id = t.assigned_to
        WHERE p.active = 1
          AND (t.assigned_to = ? OR p.owner_user_id = ? OR m.user_id IS NOT NULL OR p.visibility IN ('internal', 'public'))
        ORDER BY CASE t.status WHEN 'pendente' THEN 0 WHEN 'em_andamento' THEN 1 ELSE 2 END,
                 COALESCE(NULLIF(t.due_date, ''), '9999-12-31') ASC,
                 t.id DESC
        LIMIT 200
    ");
    $st->execute([$me, $me, $me]);
    foreach ($st->fetchAll() as $row) {
        $tasks[] = [
            'id'            => (int)$row['id'],
            'portal_id'     => (int)$row['portal_id'],
            'portal_name'   => (string)$row['portal_name'],
            'portal_slug'   => (string)$row['portal_slug'],
            'title'         => (string)$row['title'],
            'description'   => (string)($row['description'] ?? ''),
            'status'        => (string)$row['status'],
            'priority'      => (string)$row['priority'],
            'progress'      => (int)($row['progress'] ?? 0),
            'start_date'    => (string)($row['start_date'] ?? ''),
            'due_date'      => (string)($row['due_date'] ?? ''),
            'assigned_to'   => (int)($row['assigned_to'] ?? 0),
            'assignee_name' => (string)($row['assignee_name'] ?? ''),
        ];
    }
} catch (Throwable $e) {
    // portal_tasks pode ainda não existir
}

api_json(['ok' => true, 'tasks' => $tasks]);
