<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Uso exclusivo via CLI.\n");
}

require __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/attachment_cleanup.php';

$days = isset($argv[1]) ? max(1, (int)$argv[1]) : 30;
$stats = salareuniao_cleanup_old_attachments($pdo, $days, true);
echo sprintf(
    "Limpeza de anexos (> %d dias): DM=%d, Sala=%d, Órfãos=%d\n",
    $days,
    $stats['dm_removed'],
    $stats['room_removed'],
    $stats['orphan_removed']
);
