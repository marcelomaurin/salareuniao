<?php
declare(strict_types=1);

/**
 * API de gravação da reunião (somente administradores da sala).
 *
 *   POST api/recording.php?action=start&token=...        body: mime=video/webm...
 *   POST api/recording.php?action=chunk&token=...&id=N&seq=K   body: bytes do pedaço (raw)
 *   POST api/recording.php?action=stop&token=...&id=N&duration=S
 *   GET  api/recording.php?action=status&token=...&id=N
 *
 * Consentimento (config 'seguranca' => ['exigir_consentimento_gravacao' => true], o padrão):
 *   POST action=consent_request   (admin) pede autorização a quem está na sala; devolve id
 *   GET  action=consent_status&id=N (admin) respostas de cada participante
 *   POST action=consent_cancel&id=N (admin) desiste do pedido
 *   POST action=start&id=N        (admin) só grava se todos os presentes aceitaram
 *   GET  action=consent_pending   (participante) há pedido aguardando minha resposta?
 *   POST action=consent_answer&id=N  body: decision=accepted|declined  (participante)
 */

require __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/recordings.php';
header('Content-Type: application/json; charset=utf-8');

function rec_out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');
$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
if ($token === '') {
    rec_out(['ok' => false, 'error' => 'missing_token'], 400);
}

$st = $pdo->prepare("SELECT i.*, r.status room_status FROM room_invites i JOIN rooms r ON r.id = i.room_id WHERE i.token = ? AND i.status = 'approved' LIMIT 1");
$st->execute([$token]);
$me = $st->fetch();
if (!$me || empty($me['participant_key'])) {
    rec_out(['ok' => false, 'error' => 'forbidden'], 403);
}
$roomId = (int)$me['room_id'];
$myKey = (string)$me['participant_key'];
$myName = trim((string)($me['display_name'] ?: $me['email']));
recordings_ensure_table($pdo);

/* ---------- Ações de qualquer participante aprovado (consentimento) ---------- */

if ($action === 'consent_pending') {
    // Pedido em aberto, ou gravação já em andamento para quem entrou depois.
    $st = $pdo->prepare("SELECT id, status, display_name FROM room_recordings
                         WHERE room_id = ? AND status IN ('awaiting_consent', 'recording') ORDER BY id DESC LIMIT 1");
    $st->execute([$roomId]);
    $rec = $st->fetch();
    if (!$rec) {
        rec_out(['ok' => true, 'pending' => false]);
    }
    recordings_consent_add($pdo, (int)$rec['id'], $roomId, $myKey, $myName);
    $st = $pdo->prepare('SELECT decision FROM room_recording_consents WHERE recording_id = ? AND participant_key = ? LIMIT 1');
    $st->execute([(int)$rec['id'], $myKey]);
    $decision = (string)$st->fetchColumn();
    rec_out(['ok' => true, 'pending' => $decision === 'pending', 'id' => (int)$rec['id'],
             'recording' => $rec['status'] === 'recording', 'decision' => $decision,
             'requested_by' => (string)$rec['display_name']]);
}

if ($action === 'consent_answer') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        rec_out(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }
    $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    $decision = (string)($_POST['decision'] ?? '');
    if (!in_array($decision, ['accepted', 'declined'], true)) {
        rec_out(['ok' => false, 'error' => 'invalid_decision'], 400);
    }
    $rec = $id > 0 ? recordings_get($pdo, $id) : null;
    if (!$rec || (int)$rec['room_id'] !== $roomId) {
        rec_out(['ok' => false, 'error' => 'recording_not_found'], 404);
    }
    recordings_consent_add($pdo, $id, $roomId, $myKey, $myName);
    $pdo->prepare("UPDATE room_recording_consents SET decision = ?, decided_at = CURRENT_TIMESTAMP, ip_address = ?, user_agent = ?
                   WHERE recording_id = ? AND participant_key = ? AND decision = 'pending'")
        ->execute([$decision, client_ip(), substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), $id, $myKey]);
    audit_log('room.recording_consent', 'room', $roomId, ['recording_id' => $id, 'participant_key' => $myKey,
              'display_name' => $myName, 'decision' => $decision]);
    rec_out(['ok' => true, 'decision' => $decision]);
}

/* ---------- Ações do administrador da sala ---------- */

if (!is_token_room_admin($pdo, $token)) {
    rec_out(['ok' => false, 'error' => 'only_room_admin'], 403);
}

if ($action === 'consent_request') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        rec_out(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }
    if ($me['room_status'] !== 'open') {
        rec_out(['ok' => false, 'error' => 'room_closed'], 409);
    }
    $ins = $pdo->prepare("INSERT INTO room_recordings (room_id, participant_key, display_name, status, source_mime, source_name, started_at)
                          VALUES (?, ?, ?, 'awaiting_consent', '', '', NOW())");
    $ins->execute([$roomId, $myKey, $myName]);
    $id = db_is_pgsql($pdo) ? (int)$pdo->lastInsertId('room_recordings_id_seq') : (int)$pdo->lastInsertId();

    // Quem pede a gravação já concorda; os demais presentes (último sinal há menos de 1 minuto) são consultados.
    recordings_consent_add($pdo, $id, $roomId, $myKey, $myName, 'accepted');
    $recent = db_ago_expr($pdo, 1, 'MINUTE');
    $st = $pdo->prepare("SELECT participant_key, display_name FROM room_presence WHERE room_id = ? AND last_seen_at >= $recent");
    $st->execute([$roomId]);
    foreach ($st->fetchAll() as $p) {
        if ((string)$p['participant_key'] !== $myKey) {
            recordings_consent_add($pdo, $id, $roomId, (string)$p['participant_key'], (string)$p['display_name']);
        }
    }
    audit_log('room.recording_consent_request', 'room', $roomId, ['recording_id' => $id]);
    $list = recordings_consent_list($pdo, $id);
    rec_out(['ok' => true, 'id' => $id, 'consents' => $list, 'summary' => recordings_consent_summary($list)]);
}

if ($action === 'consent_status' || $action === 'consent_cancel') {
    $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    $rec = $id > 0 ? recordings_get($pdo, $id) : null;
    if (!$rec || (int)$rec['room_id'] !== $roomId) {
        rec_out(['ok' => false, 'error' => 'recording_not_found'], 404);
    }
    if ($action === 'consent_cancel' && $rec['status'] === 'awaiting_consent') {
        $pdo->prepare("UPDATE room_recordings SET status = 'cancelled', ended_at = NOW() WHERE id = ?")->execute([$id]);
        audit_log('room.recording_consent_cancel', 'room', $roomId, ['recording_id' => $id]);
        $rec['status'] = 'cancelled';
    }
    $list = recordings_consent_list($pdo, $id);
    rec_out(['ok' => true, 'id' => $id, 'status' => $rec['status'], 'consents' => $list, 'summary' => recordings_consent_summary($list)]);
}

/** Gravação desta sala, aberta por este participante. */
function rec_load(PDO $pdo, int $roomId): array
{
    $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    $rec = $id > 0 ? recordings_get($pdo, $id) : null;
    if (!$rec || (int)$rec['room_id'] !== $roomId) {
        rec_out(['ok' => false, 'error' => 'recording_not_found'], 404);
    }
    return $rec;
}

if ($action === 'start') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        rec_out(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }
    if ($me['room_status'] !== 'open') {
        rec_out(['ok' => false, 'error' => 'room_closed'], 409);
    }
    $mime = substr(preg_replace('/[^a-zA-Z0-9\/;=,.\-]/', '', (string)($_POST['mime'] ?? '')), 0, 100);
    $isMp4 = stripos($mime, 'mp4') !== false;
    $displayName = $myName;

    $consentId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    if (recordings_consent_required() || $consentId > 0) {
        // Só grava a partir de um pedido de autorização em que todos os consultados aceitaram.
        $req = $consentId > 0 ? recordings_get($pdo, $consentId) : null;
        if (!$req || (int)$req['room_id'] !== $roomId || $req['status'] !== 'awaiting_consent') {
            rec_out(['ok' => false, 'error' => 'consent_required'], 409);
        }
        $sum = recordings_consent_summary(recordings_consent_list($pdo, $consentId));
        if ($sum['declined'] > 0 || $sum['pending'] > 0) {
            rec_out(['ok' => false, 'error' => $sum['declined'] > 0 ? 'consent_declined' : 'consent_pending', 'summary' => $sum], 409);
        }
        $id = $consentId;
        $pdo->prepare("UPDATE room_recordings SET status = 'recording', source_mime = ?, started_at = NOW(), last_chunk_at = NOW() WHERE id = ?")
            ->execute([$mime, $id]);
    } else {
        $ins = $pdo->prepare("INSERT INTO room_recordings (room_id, participant_key, display_name, status, source_mime, source_name, started_at, last_chunk_at)
                              VALUES (?, ?, ?, 'recording', ?, '', NOW(), NOW())");
        $ins->execute([$roomId, $me['participant_key'], $displayName, $mime]);
        $id = db_is_pgsql($pdo) ? (int)$pdo->lastInsertId('room_recordings_id_seq') : (int)$pdo->lastInsertId();
    }

    $sourceName = 'rec_' . $id . '_' . bin2hex(random_bytes(6)) . ($isMp4 ? '.mp4.part' : '.webm.part');
    $pdo->prepare('UPDATE room_recordings SET source_name = ? WHERE id = ?')->execute([$sourceName, $id]);
    @touch(recordings_dir($roomId) . '/' . $sourceName);

    audit_log('room.recording_start', 'room', $roomId, ['recording_id' => $id, 'mime' => $mime]);
    rec_out(['ok' => true, 'id' => $id, 'chunk_ms' => 4000]);
}

if ($action === 'chunk') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        rec_out(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }
    $rec = rec_load($pdo, $roomId);
    if ($rec['status'] !== 'recording') {
        rec_out(['ok' => false, 'error' => 'recording_not_active'], 409);
    }
    $seq = (int)($_GET['seq'] ?? -1);
    $expected = (int)$rec['chunks'];
    if ($seq < $expected) {
        rec_out(['ok' => true, 'duplicate' => true, 'next' => $expected]);
    }
    if ($seq > $expected) {
        rec_out(['ok' => false, 'error' => 'out_of_order', 'next' => $expected], 409);
    }

    $data = file_get_contents('php://input');
    if ($data === false || $data === '') {
        rec_out(['ok' => false, 'error' => 'empty_chunk'], 400);
    }
    $path = recordings_dir($roomId) . '/' . $rec['source_name'];
    clearstatcache(true, $path);
    $current = is_file($path) ? (int)filesize($path) : 0;
    if ($current + strlen($data) > recordings_max_bytes()) {
        rec_out(['ok' => false, 'error' => 'recording_too_large'], 413);
    }

    $fh = @fopen($path, 'ab');
    if (!$fh) {
        rec_out(['ok' => false, 'error' => 'save_failed'], 500);
    }
    flock($fh, LOCK_EX);
    fwrite($fh, $data);
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);

    $pdo->prepare('UPDATE room_recordings SET chunks = chunks + 1, file_size = ?, last_chunk_at = NOW() WHERE id = ?')
        ->execute([$current + strlen($data), (int)$rec['id']]);
    rec_out(['ok' => true, 'next' => $expected + 1]);
}

if ($action === 'stop') {
    $rec = rec_load($pdo, $roomId);
    $duration = max(0, (int)($_GET['duration'] ?? $_POST['duration'] ?? 0));
    if ($rec['status'] === 'recording') {
        $pdo->prepare("UPDATE room_recordings SET status = 'processing', ended_at = NOW(), duration_seconds = ? WHERE id = ?")
            ->execute([$duration, (int)$rec['id']]);
        audit_log('room.recording_stop', 'room', $roomId, ['recording_id' => (int)$rec['id'], 'duration' => $duration]);
    } elseif ($rec['status'] !== 'processing') {
        rec_out(['ok' => true, 'id' => (int)$rec['id'], 'status' => $rec['status']]);
    }
    // Responde já e converte em seguida, sem prender o navegador.
    recordings_finish_response(['ok' => true, 'id' => (int)$rec['id'], 'status' => 'processing']);
    recordings_convert($pdo, (int)$rec['id']);
    exit;
}

if ($action === 'status') {
    $rec = rec_load($pdo, $roomId);
    rec_out(['ok' => true, 'id' => (int)$rec['id'], 'status' => $rec['status'],
             'file_size' => (int)$rec['file_size'], 'error' => $rec['error_message']]);
}

rec_out(['ok' => false, 'error' => 'unknown_action'], 400);
