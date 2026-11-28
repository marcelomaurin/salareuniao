<?php
declare(strict_types=1);

/**
 * Gravação das reuniões da sala (histórico em MP4).
 *
 * Fluxo:
 *  1. O administrador da sala clica em "Gravar reunião" (assets/js/meeting/recording.js).
 *  2. O navegador compõe os vídeos da sala num canvas, mistura os áudios e grava
 *     com MediaRecorder (MP4 quando o navegador suporta, senão WebM).
 *  3. Os pedaços são enviados a cada poucos segundos para api/recording.php e
 *     anexados em storage/recordings/<sala>/rec_<id>.part.
 *  4. Ao parar, o servidor converte/ajusta com ffmpeg para .mp4 (H.264 + AAC,
 *     faststart) e a gravação aparece em room_history.php.
 *
 * Parâmetros (system_parameters):
 *  - recording.ffmpeg_path  caminho do ffmpeg (padrão "ffmpeg")
 *  - recording.max_mb       tamanho máximo de uma gravação (padrão 4096)
 */

function recordings_ensure_table(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        if (db_is_pgsql($pdo)) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS room_recordings (
                    id BIGSERIAL PRIMARY KEY,
                    room_id BIGINT NOT NULL,
                    participant_key VARCHAR(64) NOT NULL,
                    display_name VARCHAR(120) NOT NULL DEFAULT '',
                    status VARCHAR(20) NOT NULL DEFAULT 'recording',
                    source_mime VARCHAR(100) NOT NULL DEFAULT '',
                    source_name VARCHAR(255) NOT NULL DEFAULT '',
                    file_name VARCHAR(255) NULL,
                    file_size BIGINT NOT NULL DEFAULT 0,
                    duration_seconds INT NOT NULL DEFAULT 0,
                    chunks INT NOT NULL DEFAULT 0,
                    error_message VARCHAR(500) NULL,
                    started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    last_chunk_at TIMESTAMP NULL,
                    ended_at TIMESTAMP NULL,
                    converted_at TIMESTAMP NULL
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_room_recordings_room ON room_recordings (room_id, id)");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS room_recordings (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    room_id BIGINT UNSIGNED NOT NULL,
                    participant_key VARCHAR(64) NOT NULL,
                    display_name VARCHAR(120) NOT NULL DEFAULT '',
                    status VARCHAR(20) NOT NULL DEFAULT 'recording',
                    source_mime VARCHAR(100) NOT NULL DEFAULT '',
                    source_name VARCHAR(255) NOT NULL DEFAULT '',
                    file_name VARCHAR(255) NULL,
                    file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    duration_seconds INT UNSIGNED NOT NULL DEFAULT 0,
                    chunks INT UNSIGNED NOT NULL DEFAULT 0,
                    error_message VARCHAR(500) NULL,
                    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    last_chunk_at DATETIME NULL,
                    ended_at DATETIME NULL,
                    converted_at DATETIME NULL,
                    INDEX idx_room_recordings_room (room_id, id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        }
    } catch (Throwable $e) {
        error_log('room_recordings ensure: ' . $e->getMessage());
    }
}

/** Pasta protegida das gravações (fora do acesso direto pelo navegador). */
function recordings_dir(int $roomId): string
{
    $base = __DIR__ . '/../storage/recordings';
    if (!is_dir($base)) {
        @mkdir($base, 0775, true);
    }
    $ht = $base . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Options -Indexes\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order Deny,Allow\n    Deny from all\n</IfModule>\n");
    }
    $dir = $base . '/' . $roomId;
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function recordings_get(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM room_recordings WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ?: null;
}

function recordings_list(PDO $pdo, int $roomId): array
{
    recordings_ensure_table($pdo);
    try {
        $st = $pdo->prepare('SELECT * FROM room_recordings WHERE room_id = ? ORDER BY id DESC');
        $st->execute([$roomId]);
        return $st->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

function recordings_ffmpeg_path(): string
{
    $p = trim((string)get_system_parameter('recording.ffmpeg_path', ''));
    if ($p === '') {
        $p = getenv('SALA_FFMPEG') ?: 'ffmpeg';
    }
    return $p;
}

function recordings_max_bytes(): int
{
    return max(50, (int)get_system_parameter('recording.max_mb', 4096)) * 1024 * 1024;
}

function recordings_ffmpeg_available(): bool
{
    if (!function_exists('exec')) {
        return false;
    }
    $out = [];
    $code = 1;
    @exec(escapeshellarg(recordings_ffmpeg_path()) . ' -version 2>&1', $out, $code);
    return $code === 0;
}

/** Lê a duração (segundos) de um arquivo usando a saída do ffmpeg. */
function recordings_probe_duration(string $file): int
{
    $out = [];
    $code = 0;
    @exec(escapeshellarg(recordings_ffmpeg_path()) . ' -hide_banner -i ' . escapeshellarg($file) . ' 2>&1', $out, $code);
    foreach ($out as $line) {
        if (preg_match('/Duration:\s*(\d+):(\d+):(\d+)/', $line, $m)) {
            return ((int)$m[1]) * 3600 + ((int)$m[2]) * 60 + (int)$m[3];
        }
    }
    return 0;
}

/** O arquivo já tem vídeo H.264 e áudio AAC (dá para copiar sem recodificar)? */
function recordings_is_h264_aac(string $file): bool
{
    $out = [];
    $code = 0;
    @exec(escapeshellarg(recordings_ffmpeg_path()) . ' -hide_banner -i ' . escapeshellarg($file) . ' 2>&1', $out, $code);
    $txt = implode("\n", $out);
    return (bool)preg_match('/Video:\s*h264/i', $txt) && (bool)preg_match('/Audio:\s*aac/i', $txt);
}

/**
 * Converte a gravação bruta (WebM ou MP4 fragmentado) para MP4 final.
 * Retorna true quando o MP4 ficou pronto.
 */
function recordings_convert(PDO $pdo, int $id): bool
{
    $rec = recordings_get($pdo, $id);
    if (!$rec) {
        return false;
    }
    $roomId = (int)$rec['room_id'];
    $dir = recordings_dir($roomId);
    $src = $dir . '/' . $rec['source_name'];
    $mp4Name = 'reuniao_' . $roomId . '_' . $id . '_' . date('Ymd_His', strtotime((string)$rec['started_at']) ?: time()) . '.mp4';
    $dst = $dir . '/' . $mp4Name;

    $fail = function (string $msg) use ($pdo, $id): bool {
        $pdo->prepare("UPDATE room_recordings SET status = 'failed', error_message = ? WHERE id = ?")
            ->execute([mb_substr($msg, 0, 500), $id]);
        return false;
    };

    if (!is_file($src) || filesize($src) === 0) {
        return $fail('Arquivo de gravação vazio ou inexistente.');
    }

    $pdo->prepare("UPDATE room_recordings SET status = 'processing', error_message = NULL WHERE id = ?")->execute([$id]);

    if (!recordings_ffmpeg_available()) {
        // Sem ffmpeg: se o navegador já gravou em MP4, publica como está.
        if (stripos((string)$rec['source_mime'], 'mp4') !== false) {
            @rename($src, $dst);
            $pdo->prepare("UPDATE room_recordings SET status = 'ready', file_name = ?, file_size = ?, converted_at = NOW(),
                           error_message = 'Publicado sem ffmpeg (MP4 fragmentado do navegador).' WHERE id = ?")
                ->execute([$mp4Name, (int)@filesize($dst), $id]);
            return true;
        }
        $pdo->prepare("UPDATE room_recordings SET status = 'pending', error_message = ? WHERE id = ?")
            ->execute(['ffmpeg não encontrado no servidor. Instale o ffmpeg e use "Converter para MP4".', $id]);
        return false;
    }

    @set_time_limit(0);
    $ff = escapeshellarg(recordings_ffmpeg_path());
    $tmp = $dst . '.tmp.mp4';
    $log = [];
    $code = 1;

    if (recordings_is_h264_aac($src)) {
        // Já é H.264/AAC: só reorganiza o container (rápido, sem perda).
        @exec("$ff -y -hide_banner -loglevel error -fflags +genpts -i " . escapeshellarg($src)
            . " -c copy -movflags +faststart " . escapeshellarg($tmp) . ' 2>&1', $log, $code);
    }
    if ($code !== 0) {
        $log = [];
        @exec("$ff -y -hide_banner -loglevel error -fflags +genpts -i " . escapeshellarg($src)
            . " -c:v libx264 -preset veryfast -crf 26 -pix_fmt yuv420p -r 25"
            . " -c:a aac -b:a 128k -ar 48000 -movflags +faststart " . escapeshellarg($tmp) . ' 2>&1', $log, $code);
    }

    if ($code !== 0 || !is_file($tmp) || filesize($tmp) === 0) {
        @unlink($tmp);
        return $fail('Falha na conversão ffmpeg: ' . implode(' ', array_slice($log, -5)));
    }

    @rename($tmp, $dst);
    $duration = recordings_probe_duration($dst);
    $pdo->prepare("UPDATE room_recordings SET status = 'ready', file_name = ?, file_size = ?, converted_at = NOW(),
                   duration_seconds = CASE WHEN ? > 0 THEN ? ELSE duration_seconds END, error_message = NULL WHERE id = ?")
        ->execute([$mp4Name, (int)filesize($dst), $duration, $duration, $id]);
    @unlink($src);
    return true;
}

/** Usuário logado (sessão) pode ver as gravações desta sala? */
function recordings_session_can_view(PDO $pdo, ?array $user, int $roomId): bool
{
    return $user !== null && is_room_admin($pdo, $user, $roomId);
}

/** Envia a resposta JSON ao cliente e continua executando (para converter depois). */
function recordings_finish_response(array $payload): void
{
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    ignore_user_abort(true);
    @set_time_limit(0);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Connection: close');
    header('Content-Length: ' . strlen($body));
    echo $body;
    while (ob_get_level() > 0) {
        @ob_end_flush();
    }
    @flush();
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
}

function recordings_duration_text(int $seconds): string
{
    $h = intdiv($seconds, 3600);
    $m = intdiv($seconds % 3600, 60);
    $s = $seconds % 60;
    return ($h > 0 ? $h . 'h ' : '') . $m . 'm ' . $s . 's';
}

function recordings_size_text(int $bytes): string
{
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2, ',', '.') . ' GB';
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    if ($bytes >= 1024) return number_format($bytes / 1024, 0, ',', '.') . ' KB';
    return $bytes . ' B';
}
