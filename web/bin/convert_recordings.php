<?php
declare(strict_types=1);

/**
 * Converte para MP4 as gravações que ficaram pendentes.
 *
 * - gravações "recording" sem pedaços novos há mais de 3 minutos (navegador fechou);
 * - gravações "pending" (o ffmpeg não estava disponível na hora);
 * - ou uma gravação específica: php bin/convert_recordings.php <id>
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
