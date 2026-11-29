<?php
declare(strict_types=1);

/**
 * Migra os arquivos antigos para o padrão do componente TAI_DOCFILESMANAGER.
 *
 *   antes:  storage/<sala>/<tempo_aleatorio_nome.ext>
 *           storage/portal/<site>/<hex>.ext.bin
 *   depois: storage/docs/salas/sala-<id>/<nome real>
 *           storage/docs/<grupo do site>/<subgrupo da biblioteca>/<nome real>
 *
 * O arquivo é movido (não copiado) e room_files.stored_name /
 * portal_documents.stored_name passam a ter o nome real final. Pode rodar mais
 * de uma vez: o que já está no padrão novo é ignorado.
 *
 *   php bin/migrate_docfiles.php            migra
 *   php bin/migrate_docfiles.php --simular  só mostra o que faria (não move arquivos
 *                                           nem muda stored_name; cria as pastas, o
 *                                           índice e os nomes de grupo/subgrupo)
 *
 * Capas de notícias do portal continuam em storage/portal/<site>/ (são imagens
 * da página, não documentos da biblioteca).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("somente linha de comando\n");
}
define('IS_API', true);
require __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/docstore.php';

$simular = in_array('--simular', $argv, true);
$web = dirname(__DIR__);
$stats = ['movidos' => 0, 'ja_no_padrao' => 0, 'ausentes' => 0, 'erros' => 0];

$log = static function (string $msg): void { echo '[' . date('c') . '] ' . $msg . "\n"; };

/** Move $legacy para $loc com o nome real e devolve o nome final. */
$migrar = static function (array $loc, string $legacy, string $original) use ($simular): string {
    if ($simular) {
        $n = DocFilesManager::sanitizeName(basename(str_replace('\\', '/', $original)), 195);
        return docstore()->uniqueFileName($loc[0], $loc[1], $n);
    }
    return docstore_put($loc, $legacy, $original, true);
};

docstore_ensure_schema($pdo);
$log('StoragePath: ' . docstore_root() . ($simular ? '  (simulação: nenhum arquivo será movido)' : ''));

/* ----- Arquivos das salas ----- */
$upd = $pdo->prepare('UPDATE room_files SET stored_name = ? WHERE id = ?');
foreach ($pdo->query('SELECT id, room_id, original_name, stored_name FROM room_files ORDER BY id')->fetchAll() as $f) {
    $roomId = (int)$f['room_id'];
    $stored = (string)$f['stored_name'];
    try {
        $loc = docstore_room_location($roomId);
        if (docstore_path($loc, $stored) !== '') { $stats['ja_no_padrao']++; continue; }
        $legacy = $web . '/storage/' . $roomId . '/' . basename($stored);
        if ($stored === '' || !is_file($legacy)) {
            $stats['ausentes']++;
            $log("sala {$roomId} arquivo #{$f['id']} ausente no disco: {$stored}");
            continue;
        }
        $final = $migrar($loc, $legacy, (string)$f['original_name']);
        if (!$simular) $upd->execute([$final, (int)$f['id']]);
        $stats['movidos']++;
        $log("sala {$roomId} #{$f['id']}: {$stored} -> {$loc[0]}/{$loc[1]}/{$final}");
    } catch (Throwable $e) {
        $stats['erros']++;
        $log("ERRO sala {$roomId} #{$f['id']}: " . $e->getMessage());
    }
}

/* ----- Documentos das bibliotecas do portal ----- */
$upd = $pdo->prepare('UPDATE portal_documents SET stored_name = ? WHERE id = ?');
$rows = $pdo->query('SELECT d.id, d.library_id, d.original_name, d.stored_name, l.portal_id
                     FROM portal_documents d JOIN portal_libraries l ON l.id = d.library_id ORDER BY d.id')->fetchAll();
foreach ($rows as $d) {
    $pid = (int)$d['portal_id'];
    $stored = (string)$d['stored_name'];
    try {
        $loc = docstore_library_location($pdo, (int)$d['library_id']);
        if (docstore_path($loc, $stored) !== '') { $stats['ja_no_padrao']++; continue; }
        $legacy = $web . '/storage/portal/' . $pid . '/' . basename($stored);
        if ($stored === '' || !is_file($legacy)) {
            $stats['ausentes']++;
            $log("site {$pid} documento #{$d['id']} ausente no disco: {$stored}");
            continue;
        }
        $final = $migrar($loc, $legacy, (string)$d['original_name']);
        if (!$simular) $upd->execute([$final, (int)$d['id']]);
        $stats['movidos']++;
        $log("site {$pid} #{$d['id']}: {$stored} -> {$loc[0]}/{$loc[1]}/{$final}");
    } catch (Throwable $e) {
        $stats['erros']++;
        $log("ERRO site {$pid} #{$d['id']}: " . $e->getMessage());
    }
}

$log(sprintf('%s: %d, já no padrão: %d, ausentes: %d, erros: %d',
    $simular ? 'seriam movidos' : 'movidos', $stats['movidos'], $stats['ja_no_padrao'], $stats['ausentes'], $stats['erros']));
exit($stats['erros'] > 0 ? 1 : 0);
