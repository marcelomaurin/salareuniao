<?php
declare(strict_types=1);

/**
 * Gravações da sala: assistir/baixar o MP4 e ações do histórico.
 *
 *   GET  recording_file.php?id=N              assiste (suporta Range, para o player)
 *   GET  recording_file.php?id=N&download=1   baixa o arquivo
 *   POST recording_file.php  action=convert|delete, id=N, csrf
 *
 * Acesso: administrador do sistema, dono da sala ou administrador da sala (room_admins).
 */

require __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/recordings.php';

$user = require_login();
recordings_ensure_table($pdo);

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$rec = $id > 0 ? recordings_get($pdo, $id) : null;
if (!$rec || !recordings_session_can_view($pdo, $user, (int)$rec['room_id'])) {
    http_response_code(404);
    exit('Gravação não encontrada.');
}
$roomId = (int)$rec['room_id'];
$dir = recordings_dir($roomId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'delete') {
        recordings_delete($pdo, $rec);
        audit_log('room.recording_delete', 'room', $roomId, ['recording_id' => $id]);
    } elseif ($action === 'convert') {
        if ($rec['status'] === 'recording') {
            // Gravação que ficou aberta (navegador fechou): finaliza com o que chegou.
            $pdo->prepare("UPDATE room_recordings SET ended_at = COALESCE(last_chunk_at, NOW()) WHERE id = ?")->execute([$id]);
        }
        recordings_convert($pdo, $id);
        audit_log('room.recording_convert', 'room', $roomId, ['recording_id' => $id]);
    }
    header('Location: room_history.php?id=' . $roomId . '#gravacoes');
    exit;
}

if ($rec['status'] !== 'ready' || empty($rec['file_name'])) {
    http_response_code(409);
    exit('A gravação ainda não está pronta (status: ' . e((string)$rec['status']) . ').');
}

$path = $dir . '/' . basename((string)$rec['file_name']);
if (!is_file($path)) {
    http_response_code(404);
    exit('Arquivo da gravação não encontrado no servidor.');
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
@set_time_limit(0);
while (ob_get_level() > 0) {
    @ob_end_clean();
}

$encrypted = recordings_is_encrypted_name((string)$rec['file_name']);
$size = $encrypted ? recordings_plain_size($path) : (int)filesize($path);
$start = 0;
$end = $size - 1;
$name = recordings_public_name(basename((string)$rec['file_name']));

header('Content-Type: video/mp4');
header('Accept-Ranges: bytes');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=0');
header('Content-Disposition: ' . (!empty($_GET['download']) ? 'attachment' : 'inline') . '; filename="' . $name . '"');

if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string)$_SERVER['HTTP_RANGE'], $m)) {
    if ($m[1] === '' && $m[2] !== '') {
        $start = max(0, $size - (int)$m[2]);
    } else {
        $start = (int)$m[1];
        if ($m[2] !== '') {
            $end = min((int)$m[2], $size - 1);
        }
    }
    if ($start > $end || $start >= $size) {
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
        exit;
    }
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}

$length = $end - $start + 1;
header('Content-Length: ' . $length);

if ($encrypted) {
    // Decifra só os blocos do trecho pedido (o player pede trechos ao avançar/retroceder).
    if (!empty($_GET['download']) && $start === 0) {
        audit_log('room.recording_download', 'room', $roomId, ['recording_id' => $id]);
    }
    if (!recordings_stream_encrypted($path, $start, $end)) {
        error_log('recording_file: falha ao decifrar gravação #' . $id);
    }
    exit;
}

$fh = fopen($path, 'rb');
fseek($fh, $start);
$left = $length;
while ($left > 0 && !feof($fh) && !connection_aborted()) {
    $buf = fread($fh, (int)min(1048576, $left));
    if ($buf === false) {
        break;
    }
    echo $buf;
    flush();
    $left -= strlen($buf);
}
fclose($fh);
