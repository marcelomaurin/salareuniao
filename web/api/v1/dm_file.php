<?php
require __DIR__ . '/_bootstrap.php';
api_require_method('GET', 'POST');
$u = api_user($pdo);
$myId = (int)$u['id'];

$primaryDir = __DIR__ . '/../../storage/dm';
$fallbackDir = rtrim(sys_get_temp_dir(), '/\\') . '/salareuniao_dm';

if (!is_dir($primaryDir)) {
    @mkdir($primaryDir, 0775, true);
}
if (is_dir($primaryDir) && is_writable($primaryDir)) {
    $storageDir = $primaryDir;
} else {
    if (!is_dir($fallbackDir)) {
        @mkdir($fallbackDir, 0775, true);
    }
    $storageDir = $fallbackDir;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $msgId = (int)($_GET['id'] ?? 0);
    if ($msgId <= 0) {
        api_json(['ok' => false, 'error' => 'id_required'], 422);
    }

    $q = $pdo->prepare("
        SELECT id, sender_id, recipient_id, attachment_name, attachment_stored, attachment_size
        FROM direct_messages
        WHERE id = ? LIMIT 1
    ");
    $q->execute([$msgId]);
    $row = $q->fetch();
    if (!$row || empty($row['attachment_stored'])) {
        api_json(['ok' => false, 'error' => 'file_not_found'], 404);
    }
    if ((int)$row['sender_id'] !== $myId && (int)$row['recipient_id'] !== $myId) {
        api_json(['ok' => false, 'error' => 'forbidden'], 403);
    }

    $safeStored = basename((string)$row['attachment_stored']);
    $fullPath = $storageDir . '/' . $safeStored;
    if (!is_file($fullPath)) {
        $altPath = $primaryDir . '/' . $safeStored;
        $altPath2 = $fallbackDir . '/' . $safeStored;
        if (is_file($altPath)) {
            $fullPath = $altPath;
        } elseif (is_file($altPath2)) {
            $fullPath = $altPath2;
        }
    }
    if (!is_file($fullPath)) {
        api_json(['ok' => false, 'error' => 'file_missing_on_disk'], 404);
    }

    $origName = str_replace(['"', "\r", "\n"], '', (string)$row['attachment_name']);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $origName . '"');
    header('Content-Length: ' . filesize($fullPath));
    readfile($fullPath);
    exit;
}

// POST: aceita multipart/form-data ou JSON base64
$peerId = 0;
$origName = '';
$rawData = '';
$caption = '';

if (!empty($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
    $peerId = (int)($_POST['peer_id'] ?? 0);
    $origName = basename((string)$_FILES['file']['name']);
    $rawData = (string)file_get_contents((string)$_FILES['file']['tmp_name']);
    $caption = trim((string)($_POST['message'] ?? ''));
} else {
    $in = api_input();
    $peerId = (int)($in['peer_id'] ?? 0);
    $origName = basename((string)($in['file_name'] ?? ''));
    $b64 = (string)($in['file_data_base64'] ?? '');
    $caption = trim((string)($in['message'] ?? ''));
    if ($b64 !== '') {
        $decoded = base64_decode($b64, true);
        if ($decoded === false) {
            api_json(['ok' => false, 'error' => 'invalid_base64'], 422);
        }
        $rawData = $decoded;
    }
}

if ($peerId <= 0) {
    api_json(['ok' => false, 'error' => 'peer_id_required'], 422);
}
if ($origName === '' || $rawData === '') {
    api_json(['ok' => false, 'error' => 'file_required'], 422);
}
if (strlen($rawData) > 15 * 1024 * 1024) {
    api_json(['ok' => false, 'error' => 'file_too_large'], 422);
}

$chk = $pdo->prepare("SELECT id FROM users WHERE id = ? AND active = 1 LIMIT 1");
$chk->execute([$peerId]);
if (!$chk->fetch()) {
    api_json(['ok' => false, 'error' => 'user_not_found'], 404);
}

$ext = pathinfo($origName, PATHINFO_EXTENSION);
$storedName = bin2hex(random_bytes(16)) . ($ext !== '' ? '.' . preg_replace('/[^a-zA-Z0-9]/', '', $ext) : '');
$destPath = $storageDir . '/' . $storedName;

if (file_put_contents($destPath, $rawData) === false) {
    api_json(['ok' => false, 'error' => 'file_save_failed'], 500);
}

$size = strlen($rawData);
$msgText = $caption !== '' ? $caption : sprintf('[Arquivo] %s (%d KB)', $origName, max(1, (int)round($size / 1024)));

$ins = $pdo->prepare("
    INSERT INTO direct_messages (sender_id, recipient_id, message, attachment_name, attachment_stored, attachment_size)
    VALUES (?, ?, ?, ?, ?, ?)
");
$ins->execute([$myId, $peerId, $msgText, mb_substr($origName, 0, 255), $storedName, $size]);
$newId = (int)$pdo->lastInsertId();

api_json([
    'ok' => true,
    'message' => [
        'id' => $newId,
        'sender_id' => $myId,
        'recipient_id' => $peerId,
        'sender_name' => (string)$u['name'],
        'message' => $msgText,
        'attachment_name' => $origName,
        'attachment_size' => $size,
        'created_at' => date('Y-m-d H:i:s'),
    ],
], 201);
