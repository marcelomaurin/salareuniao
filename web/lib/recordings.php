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
 * Segurança (config.php, chave 'seguranca'):
 *  - exigir_consentimento_gravacao  cada participante autoriza antes de a gravação começar
 *  - cifrar_gravacoes / chave_gravacoes  MP4 final cifrado no disco (AES-256-GCM)
 *  - dias_guarda_gravacoes  exclusão automática pelo bin/convert_recordings.php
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
        if (db_is_pgsql($pdo)) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS room_recording_consents (
                    id BIGSERIAL PRIMARY KEY,
                    recording_id BIGINT NOT NULL,
                    room_id BIGINT NOT NULL,
                    participant_key VARCHAR(64) NOT NULL,
                    display_name VARCHAR(120) NOT NULL DEFAULT '',
                    decision VARCHAR(20) NOT NULL DEFAULT 'pending',
                    requested_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    decided_at TIMESTAMP NULL,
                    ip_address VARCHAR(64) NULL,
                    user_agent VARCHAR(255) NULL,
                    UNIQUE (recording_id, participant_key)
                )
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS room_recording_consents (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    recording_id BIGINT UNSIGNED NOT NULL,
                    room_id BIGINT UNSIGNED NOT NULL,
                    participant_key VARCHAR(64) NOT NULL,
                    display_name VARCHAR(120) NOT NULL DEFAULT '',
                    decision VARCHAR(20) NOT NULL DEFAULT 'pending',
                    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    decided_at DATETIME NULL,
                    ip_address VARCHAR(64) NULL,
                    user_agent VARCHAR(255) NULL,
                    UNIQUE KEY uq_rec_consent (recording_id, participant_key),
                    INDEX idx_rec_consent_room (room_id, participant_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        }
    } catch (Throwable $e) {
        error_log('room_recordings ensure: ' . $e->getMessage());
    }
}

/* ---------- Consentimento dos participantes ---------- */

function recordings_consent_required(): bool
{
    return (bool)seguranca_opcao('exigir_consentimento_gravacao');
}

/** Pede autorização a um participante (não muda uma resposta já dada). */
function recordings_consent_add(PDO $pdo, int $recId, int $roomId, string $key, string $name, string $decision = 'pending'): void
{
    $st = $pdo->prepare('SELECT id FROM room_recording_consents WHERE recording_id = ? AND participant_key = ? LIMIT 1');
    $st->execute([$recId, $key]);
    if ($st->fetchColumn()) {
        return;
    }
    $decidedAt = $decision === 'pending' ? 'NULL' : 'CURRENT_TIMESTAMP';
    $pdo->prepare("INSERT INTO room_recording_consents (recording_id, room_id, participant_key, display_name, decision, decided_at, ip_address, user_agent)
                   VALUES (?, ?, ?, ?, ?, $decidedAt, ?, ?)")
        ->execute([$recId, $roomId, $key, mb_substr($name, 0, 120), $decision,
                   $decision === 'pending' ? null : client_ip(),
                   $decision === 'pending' ? null : substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
}

function recordings_consent_list(PDO $pdo, int $recId): array
{
    try {
        $st = $pdo->prepare('SELECT participant_key, display_name, decision, requested_at, decided_at, ip_address
                             FROM room_recording_consents WHERE recording_id = ? ORDER BY id');
        $st->execute([$recId]);
        return $st->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/** Resumo: quantos aceitaram, recusaram e ainda não responderam. */
function recordings_consent_summary(array $list): array
{
    $sum = ['accepted' => 0, 'declined' => 0, 'pending' => 0, 'total' => count($list)];
    foreach ($list as $c) {
        $d = (string)$c['decision'];
        if (isset($sum[$d])) {
            $sum[$d]++;
        }
    }
    return $sum;
}

/* ---------- Criptografia das gravações no disco ---------- */

const RECORDINGS_ENC_MAGIC = 'SRENC1';
const RECORDINGS_ENC_BLOCK = 1048576; // 1 MiB de vídeo por bloco
const RECORDINGS_ENC_OVERHEAD = 28;    // 12 bytes de nonce + 16 de etiqueta GCM

function recordings_encryption_enabled(): bool
{
    return (bool)seguranca_opcao('cifrar_gravacoes') && function_exists('openssl_encrypt')
        && in_array('aes-256-gcm', openssl_get_cipher_methods(), true);
}

/**
 * Chave de 32 bytes. Vem de config.php ('seguranca' => ['chave_gravacoes' => base64 ou hex])
 * ou de storage/.chave_gravacoes, criada na primeira gravação.
 */
function recordings_key(): string
{
    static $key = null;
    if ($key !== null) {
        return $key;
    }
    $cfg = trim((string)seguranca_opcao('chave_gravacoes', ''));
    if ($cfg !== '') {
        $raw = ctype_xdigit($cfg) && strlen($cfg) === 64 ? hex2bin($cfg) : base64_decode($cfg, true);
        if (!is_string($raw) || strlen($raw) !== 32) {
            throw new RuntimeException('chave_gravacoes inválida: use 32 bytes em base64 ou 64 caracteres hexadecimais.');
        }
        return $key = $raw;
    }
    $file = __DIR__ . '/../storage/.chave_gravacoes';
    if (!is_file($file)) {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fh = @fopen($file, 'x');
        if ($fh) {
            fwrite($fh, base64_encode(random_bytes(32)) . "\n");
            fclose($fh);
            @chmod($file, 0600);
        }
    }
    $raw = base64_decode(trim((string)@file_get_contents($file)), true);
    if (!is_string($raw) || strlen($raw) !== 32) {
        throw new RuntimeException('Não foi possível ler a chave das gravações em storage/.chave_gravacoes.');
    }
    return $key = $raw;
}

function recordings_is_encrypted_name(string $name): bool
{
    return substr($name, -4) === '.enc';
}

/** Nome do arquivo para quem baixa (sem o .enc). */
function recordings_public_name(string $name): string
{
    return recordings_is_encrypted_name($name) ? substr($name, 0, -4) : $name;
}

/**
 * Cifra $src em $dst em blocos de 1 MiB com AES-256-GCM (cada bloco com nonce próprio e o
 * número do bloco como dado autenticado), o que permite assistir com avanço/retrocesso.
 */
function recordings_encrypt_file(string $src, string $dst): bool
{
    $key = recordings_key();
    $in = @fopen($src, 'rb');
    $out = @fopen($dst, 'wb');
    if (!$in || !$out) {
        if ($in) fclose($in);
        if ($out) fclose($out);
        return false;
    }
    fwrite($out, RECORDINGS_ENC_MAGIC . pack('N', RECORDINGS_ENC_BLOCK));
    $i = 0;
    $ok = true;
    while (!feof($in)) {
        $buf = '';
        while (strlen($buf) < RECORDINGS_ENC_BLOCK && !feof($in)) {
            $part = fread($in, RECORDINGS_ENC_BLOCK - strlen($buf));
            if ($part === false) {
                break;
            }
            $buf .= $part;
        }
        if ($buf === '') {
            break;
        }
        $nonce = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($buf, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, pack('J', $i));
        if ($ct === false || fwrite($out, $nonce . $ct . $tag) === false) {
            $ok = false;
            break;
        }
        $i++;
    }
    fclose($in);
    fclose($out);
    if (!$ok) {
        @unlink($dst);
    }
    return $ok;
}

/** Tamanho do vídeo original guardado num arquivo cifrado. */
function recordings_plain_size(string $path): int
{
    clearstatcache(true, $path);
    $total = (int)filesize($path);
    $body = $total - 10;
    if ($body <= 0) {
        return 0;
    }
    $full = RECORDINGS_ENC_BLOCK + RECORDINGS_ENC_OVERHEAD;
    $blocks = intdiv($body, $full);
    $rest = $body % $full;
    return $blocks * RECORDINGS_ENC_BLOCK + ($rest > 0 ? $rest - RECORDINGS_ENC_OVERHEAD : 0);
}

/** Envia ao navegador os bytes $start..$end do vídeo, decifrando só os blocos necessários. */
function recordings_stream_encrypted(string $path, int $start, int $end): bool
{
    $key = recordings_key();
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return false;
    }
    $head = fread($fh, 10);
    if ($head === false || substr($head, 0, 6) !== RECORDINGS_ENC_MAGIC) {
        fclose($fh);
        return false;
    }
    $bs = unpack('N', substr($head, 6, 4))[1];
    $full = $bs + RECORDINGS_ENC_OVERHEAD;
    for ($i = intdiv($start, $bs); $i <= intdiv($end, $bs) && !connection_aborted(); $i++) {
        fseek($fh, 10 + $i * $full);
        $raw = fread($fh, $full);
        if ($raw === false || strlen($raw) <= RECORDINGS_ENC_OVERHEAD) {
            break;
        }
        $nonce = substr($raw, 0, 12);
        $tag = substr($raw, -16);
        $plain = openssl_decrypt(substr($raw, 12, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, pack('J', $i));
        if ($plain === false) {
            fclose($fh);
            return false; // arquivo alterado ou chave errada
        }
        $blockStart = $i * $bs;
        $from = max($start, $blockStart) - $blockStart;
        $to = min($end, $blockStart + strlen($plain) - 1) - $blockStart;
        echo substr($plain, $from, $to - $from + 1);
        flush();
    }
    fclose($fh);
    return true;
}

/** Cifra uma gravação pronta que ainda está em claro. */
function recordings_encrypt_ready(PDO $pdo, array $rec): bool
{
    if (empty($rec['id'])) {
        return false;
    }
    $name = (string)$rec['file_name'];
    if ($rec['status'] !== 'ready' || $name === '' || recordings_is_encrypted_name($name) || !recordings_encryption_enabled()) {
        return false;
    }
    $dir = recordings_dir((int)$rec['room_id']);
    $src = $dir . '/' . basename($name);
    if (!is_file($src)) {
        return false;
    }
    $dst = $src . '.enc';
    if (!recordings_encrypt_file($src, $dst)) {
        return false;
    }
    $pdo->prepare('UPDATE room_recordings SET file_name = ? WHERE id = ?')->execute([basename($dst), (int)$rec['id']]);
    @unlink($src);
    return true;
}

/* ---------- Prazo de guarda ---------- */

/** Apaga arquivos e registro de uma gravação. */
function recordings_delete(PDO $pdo, array $rec): void
{
    $dir = recordings_dir((int)$rec['room_id']);
    foreach ([(string)$rec['file_name'], (string)$rec['source_name']] as $f) {
        if ($f !== '' && is_file($dir . '/' . basename($f))) {
            @unlink($dir . '/' . basename($f));
        }
    }
    $pdo->prepare('DELETE FROM room_recording_consents WHERE recording_id = ?')->execute([(int)$rec['id']]);
    $pdo->prepare('DELETE FROM room_recordings WHERE id = ?')->execute([(int)$rec['id']]);
}

/** Exclui as gravações mais antigas que o prazo de guarda. Retorna quantas foram excluídas. */
function recordings_purge_expired(PDO $pdo): int
{
    $dias = (int)seguranca_opcao('dias_guarda_gravacoes');
    if ($dias <= 0) {
        return 0;
    }
    $limite = db_ago_expr($pdo, $dias, 'DAY');
    $st = $pdo->query("SELECT * FROM room_recordings WHERE started_at < $limite AND status <> 'recording' ORDER BY id");
    $n = 0;
    foreach ($st->fetchAll() as $rec) {
        recordings_delete($pdo, $rec);
        audit_log('room.recording_expired', 'room', (int)$rec['room_id'], ['recording_id' => (int)$rec['id'], 'dias_guarda' => $dias]);
        $n++;
    }
    return $n;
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
            recordings_encrypt_ready($pdo, recordings_get($pdo, $id) ?? []);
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
    recordings_encrypt_ready($pdo, recordings_get($pdo, $id) ?? []);
    portal_room_flow_hook($pdo, $roomId, 'recording_ready', ['gravacao' => $mp4Name]);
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
