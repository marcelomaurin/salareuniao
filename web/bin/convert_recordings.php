<?php
declare(strict_types=1);

/**
 * Converte para MP4 as gravações que ficaram pendentes.
 *
 * - gravações "recording" sem pedaços novos há mais de 3 minutos (navegador fechou);
 * - gravações "pending" (o ffmpeg não estava disponível na hora);
 * - ou uma gravação específica: php bin/convert_recordings.php <id>
 * - cifra gravações antigas que ficaram em claro, cancela pedidos de autorização
 *   abandonados e exclui as gravações vencidas pelo prazo de guarda.
 *
 * Agende no cron (a cada 5 minutos):
 *   0-59/5 * * * * php /var/www/salareuniao/bin/convert_recordings.php >> /var/log/salareuniao-recordings.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("somente linha de comando\n");
}
define('IS_API', true);
require __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/recordings.php';

recordings_ensure_table($pdo);

if (!recordings_ffmpeg_available()) {
    fwrite(STDERR, '[' . date('c') . "] ffmpeg não encontrado (" . recordings_ffmpeg_path() . ")\n");
}

$ids = [];
if (isset($argv[1]) && ctype_digit($argv[1])) {
    $ids[] = (int)$argv[1];
} else {
    $stale = db_ago_expr($pdo, 3, 'MINUTE');
    $st = $pdo->query("SELECT id FROM room_recordings
                       WHERE status = 'pending'
                          OR (status = 'recording' AND COALESCE(last_chunk_at, started_at) < $stale)
                       ORDER BY id");
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

foreach ($ids as $id) {
    $rec = recordings_get($pdo, $id);
    if (!$rec) {
        continue;
    }
    if ($rec['status'] === 'recording') {
        $pdo->prepare("UPDATE room_recordings SET ended_at = COALESCE(last_chunk_at, NOW()) WHERE id = ?")->execute([$id]);
    }
    $ok = recordings_convert($pdo, $id);
    echo '[' . date('c') . "] gravação #$id: " . ($ok ? 'MP4 pronto' : 'falhou/pendente') . "\n";
}

// Cifra gravações prontas que ainda estão em claro (feitas antes de ligar a criptografia).
if (recordings_encryption_enabled() && !isset($argv[1])) {
    $st = $pdo->query("SELECT * FROM room_recordings WHERE status = 'ready' AND file_name IS NOT NULL AND file_name NOT LIKE '%.enc' ORDER BY id");
    foreach ($st->fetchAll() as $rec) {
        $ok = recordings_encrypt_ready($pdo, $rec);
        echo '[' . date('c') . "] gravação #{$rec['id']}: " . ($ok ? 'cifrada' : 'não foi possível cifrar') . "\n";
    }
}

// Pedidos de autorização abandonados há mais de 30 minutos.
$abandonado = db_ago_expr($pdo, 30, 'MINUTE');
$pdo->exec("UPDATE room_recordings SET status = 'cancelled', ended_at = NOW() WHERE status = 'awaiting_consent' AND started_at < $abandonado");

// Prazo de guarda ('seguranca' => ['dias_guarda_gravacoes' => N]).
$excluidas = recordings_purge_expired($pdo);
if ($excluidas > 0) {
    echo '[' . date('c') . "] $excluidas gravação(ões) excluída(s) pelo prazo de guarda\n";
}
