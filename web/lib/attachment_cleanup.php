<?php
declare(strict_types=1);

/**
 * Remove anexos de mensagens diretas (storage/dm) e arquivos de salas de reunião (room_files)
 * com mais de $days dias (padrão: 30 dias).
 *
 * Arquivos dos sites/portais (portal_documents, portal_news, storage/branding) NUNCA são removidos.
 */
function salareuniao_cleanup_old_attachments(PDO $pdo, int $days = 30, bool $force = false): array
{
    $stats = ['dm_removed' => 0, 'room_removed' => 0, 'orphan_removed' => 0, 'skipped' => false];
    $days = max(1, $days);
    $lockFile = rtrim(sys_get_temp_dir(), '/\\') . '/salareuniao_cleanup_last.txt';

    if (!$force && is_file($lockFile)) {
        $last = (int)@file_get_contents($lockFile);
        if ($last > 0 && (time() - $last) < 21600) { // no máximo 1x a cada 6 horas
            $stats['skipped'] = true;
            return $stats;
        }
    }
    @file_put_contents($lockFile, (string)time());

    $cutoffTs = time() - ($days * 86400);
    $cutoffSql = date('Y-m-d H:i:s', $cutoffTs);
    $dmPrimaryDir = dirname(__DIR__) . '/storage/dm';
    $dmFallbackDir = rtrim(sys_get_temp_dir(), '/\\') . '/salareuniao_dm';

    // 1. Anexos de mensagens diretas (chat 1:1 / desktop)
    try {
        $st = $pdo->prepare("
            SELECT id, attachment_stored
            FROM direct_messages
            WHERE attachment_stored IS NOT NULL AND attachment_stored <> ''
              AND created_at < ?
            LIMIT 500
        ");
        $st->execute([$cutoffSql]);
        $rows = $st->fetchAll();
        $upd = $pdo->prepare("UPDATE direct_messages SET attachment_stored = NULL WHERE id = ?");
        foreach ($rows as $r) {
            $safe = basename((string)$r['attachment_stored']);
            if ($safe !== '') {
                foreach ([$dmPrimaryDir . '/' . $safe, $dmFallbackDir . '/' . $safe] as $p) {
                    if (is_file($p) && @unlink($p)) {
                        $stats['dm_removed']++;
                    }
                }
            }
            $upd->execute([(int)$r['id']]);
        }
    } catch (Throwable $e) {
    }

    // 2. Arquivos de salas de videoconferência (room_files) - nunca toca em arquivos de portal/site
    try {
        $docstoreFile = __DIR__ . '/docstore.php';
        if (is_file($docstoreFile)) {
            require_once $docstoreFile;
        }
        $st = $pdo->prepare("
            SELECT id, room_id, stored_name
            FROM room_files
            WHERE created_at < ?
            LIMIT 500
        ");
        $st->execute([$cutoffSql]);
        $rows = $st->fetchAll();
        $del = $pdo->prepare("DELETE FROM room_files WHERE id = ?");
        foreach ($rows as $r) {
            $roomId = (int)$r['room_id'];
            $safe = basename((string)$r['stored_name']);
            if ($safe !== '') {
                $candidates = [
                    dirname(__DIR__) . '/storage/rooms/' . $roomId . '/' . $safe,
                    dirname(__DIR__) . '/storage/rooms/' . $safe,
                    dirname(__DIR__) . '/storage/docs/salas/sala-' . $roomId . '/' . $safe,
                ];
                foreach ($candidates as $p) {
                    if (is_file($p) && @unlink($p)) {
                        $stats['room_removed']++;
                    }
                }
            }
            $del->execute([(int)$r['id']]);
        }
    } catch (Throwable $e) {
    }

    // 3. Órfãos antigos apenas nas pastas de anexos de chat (dm)
    foreach ([$dmPrimaryDir, $dmFallbackDir] as $dir) {
        if (!is_dir($dir)) continue;
        $files = @scandir($dir);
        if (!is_array($files)) continue;
        foreach ($files as $f) {
            if ($f === '.' || $f === '..' || $f === '.htaccess') continue;
            $full = $dir . '/' . $f;
            if (is_file($full) && @filemtime($full) < $cutoffTs) {
                if (@unlink($full)) {
                    $stats['orphan_removed']++;
                }
            }
        }
    }

    return $stats;
}
