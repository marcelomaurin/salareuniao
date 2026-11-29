<?php
declare(strict_types=1);

/**
 * Arquivamento de documentos do Sala Reunião no padrão do componente
 * TAI_DOCFILESMANAGER do CHATGPT (ver lib/docfilesmanager.php).
 *
 *   storage/docs/                         StoragePath do componente
 *     docfilesmanager.json                índice
 *     salas/sala-<id>/<arquivo>           arquivos enviados na sala de reunião
 *     <grupo do portal>/<subgrupo>/<arq>  biblioteca de documentos do portal
 *
 * Grupo = portal (portals.doc_group, até 18 caracteres) ou "salas".
 * SubGrupo = biblioteca do portal (portal_libraries.doc_subgroup) ou "sala-<id>".
 * Os nomes são escolhidos uma vez e guardados no banco: renomear o portal ou a
 * biblioteca não move arquivos (o componente também não renomeia grupos).
 *
 * No banco, stored_name passa a ser o nome real do arquivo dentro do subgrupo.
 * As pastas do portal (portal_folders) continuam só no banco, porque o
 * componente tem apenas dois níveis; os arquivos delas ficam no subgrupo da
 * biblioteca.
 */

require_once __DIR__ . '/docfilesmanager.php';

const DOCSTORE_ROOMS_GROUP = 'salas';

function docstore_root(): string {
    return dirname(__DIR__) . '/storage/docs';
}

/** Gerenciador já inicializado (um por requisição). */
function docstore(): DocFilesManager {
    static $dm = null;
    if ($dm instanceof DocFilesManager && $dm->isActive()) return $dm;
    $root = docstore_root();
    if (!is_dir($root)) @mkdir($root, 0775, true);
    // Nome real no disco: a pasta não pode ser servida diretamente pelo Apache.
    if (!is_file($root . '/.htaccess')) @file_put_contents($root . '/.htaccess', "Require all denied\nDeny from all\n");
    if (!is_file($root . '/index.html')) @file_put_contents($root . '/index.html', '');
    $dm = new DocFilesManager($root);
    $dm->groups = [DOCSTORE_ROOMS_GROUP];
    if (!$dm->initialize()) {
        throw new RuntimeException('Armazenamento de documentos indisponível: ' . $dm->lastError());
    }
    return $dm;
}

/** Colunas doc_group / doc_subgroup (criadas uma vez se faltarem). */
function docstore_ensure_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    foreach ([['portals', 'doc_group', 'VARCHAR(18) NULL'], ['portal_libraries', 'doc_subgroup', 'VARCHAR(160) NULL']] as [$t, $c, $def]) {
        try {
            $pdo->query("SELECT {$c} FROM {$t} WHERE 1 = 0");
        } catch (Throwable $e) {
            try { $pdo->exec("ALTER TABLE {$t} ADD COLUMN {$c} {$def}"); } catch (Throwable $e2) {}
        }
    }
}

/* ------------------------------------------------------------------ */
/* Grupo e subgrupo                                                    */
/* ------------------------------------------------------------------ */

function docstore_room_location(int $roomId): array {
    $dm = docstore();
    $sub = 'sala-' . $roomId;
    if (!$dm->subGrupoExists(DOCSTORE_ROOMS_GROUP, $sub) && $dm->addSubGrupo(DOCSTORE_ROOMS_GROUP, $sub) < 0
        && !$dm->subGrupoExists(DOCSTORE_ROOMS_GROUP, $sub)) {
        throw new RuntimeException('Não foi possível criar a pasta da sala: ' . $dm->lastError());
    }
    return [DOCSTORE_ROOMS_GROUP, $sub];
}

/** Grupo do portal: definido na primeira vez a partir do slug e guardado em portals.doc_group. */
function docstore_portal_group(PDO $pdo, int $portalId): string {
    docstore_ensure_schema($pdo);
    $dm = docstore();
    $st = $pdo->prepare('SELECT slug, name, doc_group FROM portals WHERE id = ?');
    $st->execute([$portalId]);
    $p = $st->fetch();
    if (!$p) throw new RuntimeException('Site não encontrado.');
    $g = (string)($p['doc_group'] ?? '');
    if ($g === '') {
        $base = DocFilesManager::sanitizeName((string)($p['slug'] ?: $p['name']), $dm->maxGroupNameLength, 'site');
        $g = $base;
        for ($i = 2; strcasecmp($g, DOCSTORE_ROOMS_GROUP) === 0 || $dm->grupoExists($g) || docstore_group_taken($pdo, $g, $portalId); $i++) {
            $suf = '-' . $i;
            $g = rtrim(mb_substr($base, 0, $dm->maxGroupNameLength - strlen($suf)), ' .-') . $suf;
        }
        $pdo->prepare('UPDATE portals SET doc_group = ? WHERE id = ?')->execute([$g, $portalId]);
    }
    if (!$dm->grupoExists($g) && $dm->addGrupo($g) < 0 && !$dm->grupoExists($g)) {
        throw new RuntimeException('Não foi possível criar o grupo do site: ' . $dm->lastError());
    }
    return $g;
}

function docstore_group_taken(PDO $pdo, string $g, int $exceptPortal): bool {
    $st = $pdo->prepare('SELECT 1 FROM portals WHERE LOWER(doc_group) = LOWER(?) AND id <> ?');
    $st->execute([$g, $exceptPortal]);
    return (bool)$st->fetchColumn();
}

/** [grupo, subgrupo] da biblioteca: definido na primeira vez e guardado em portal_libraries.doc_subgroup. */
function docstore_library_location(PDO $pdo, int $libraryId): array {
    docstore_ensure_schema($pdo);
    $dm = docstore();
    $st = $pdo->prepare('SELECT id, portal_id, name, doc_subgroup FROM portal_libraries WHERE id = ?');
    $st->execute([$libraryId]);
    $lib = $st->fetch();
    if (!$lib) throw new RuntimeException('Biblioteca não encontrada.');
    $g = docstore_portal_group($pdo, (int)$lib['portal_id']);
    $s = (string)($lib['doc_subgroup'] ?? '');
    if ($s === '') {
        $base = DocFilesManager::sanitizeName((string)$lib['name'], 60, 'biblioteca');
        $s = $base;
        $chk = $pdo->prepare('SELECT 1 FROM portal_libraries WHERE portal_id = ? AND LOWER(doc_subgroup) = LOWER(?) AND id <> ?');
        for ($i = 2; ; $i++) {
            $chk->execute([(int)$lib['portal_id'], $s, $libraryId]);
            if (!$dm->subGrupoExists($g, $s) && !$chk->fetchColumn()) break;
            $s = $base . ' (' . $i . ')';
        }
        $pdo->prepare('UPDATE portal_libraries SET doc_subgroup = ? WHERE id = ?')->execute([$s, $libraryId]);
    }
    if (!$dm->subGrupoExists($g, $s) && $dm->addSubGrupo($g, $s) < 0 && !$dm->subGrupoExists($g, $s)) {
        throw new RuntimeException('Não foi possível criar a pasta da biblioteca: ' . $dm->lastError());
    }
    return [$g, $s];
}

/* ------------------------------------------------------------------ */
/* Arquivos                                                            */
/* ------------------------------------------------------------------ */

/**
 * Grava o arquivo com o nome real (saneado) no subgrupo. Se o nome já existir,
 * usa "nome (2).ext". Devolve o nome final, que vai para stored_name.
 * $move = true para arquivo de upload (move_uploaded_file) ou temporário.
 */
function docstore_put(array $loc, string $sourceFile, string $originalName, bool $move = true): string {
    $dm = docstore();
    [$g, $s] = $loc;
    $name = DocFilesManager::sanitizeName(basename(str_replace('\\', '/', $originalName)), 195);
    // Mesmo com o .htaccess negando acesso, script do servidor nunca fica executável pelo nome.
    if (preg_match('/\.(php\d?|phtml|phps|phar|pl|py|cgi|sh|asp|aspx|jsp)$/i', $name)) $name .= '.bin';
    for ($try = 0; $try < 5; $try++) {
        $final = $dm->uniqueFileName($g, $s, $name);
        if ($dm->uploadSubGrupo($g, $s, $sourceFile, $final, $move)) return $final;
        if (!str_contains($dm->lastError(), 'already exists')) break; // outro envio pegou o nome: tenta o próximo
    }
    throw new RuntimeException('Não foi possível gravar "' . $originalName . '": ' . $dm->lastError());
}

/**
 * Renomeia o arquivo dentro do subgrupo para o nome real novo (saneado e sem
 * colisão). Devolve o nome final, ou '' se o arquivo não estiver no padrão novo.
 */
function docstore_rename(array $loc, string $storedName, string $newName): string {
    $dm = docstore();
    $from = $dm->getFullDocument($loc[0], $loc[1], $storedName);
    if ($from === '') return '';
    $name = DocFilesManager::sanitizeName(basename(str_replace('\\', '/', $newName)), 195);
    if (preg_match('/\.(php\d?|phtml|phps|phar|pl|py|cgi|sh|asp|aspx|jsp)$/i', $name)) $name .= '.bin';
    if (strcasecmp($name, $storedName) === 0) {
        if ($name === $storedName) return $storedName;
        $tmp = $from . '.ren' . bin2hex(random_bytes(3));
        if (!@rename($from, $tmp)) return '';
        $from = $tmp;
    } else {
        $name = $dm->uniqueFileName($loc[0], $loc[1], $name);
    }
    return @rename($from, dirname($from) . '/' . $name) ? $name : '';
}

/** Caminho completo do arquivo, ou '' se não existir. */
function docstore_path(array $loc, string $storedName): string {
    try {
        return docstore()->getFullDocument($loc[0], $loc[1], $storedName);
    } catch (Throwable $e) {
        return '';
    }
}

function docstore_delete(array $loc, string $storedName): void {
    try {
        docstore()->delFileSubGrupo($loc[0], $loc[1], $storedName);
    } catch (Throwable $e) {}
}

/** Apaga o subgrupo inteiro (biblioteca ou sala) com os arquivos. */
function docstore_delete_location(array $loc): void {
    try {
        $dm = docstore();
        if ($dm->subGrupoExists($loc[0], $loc[1])) $dm->delSubGrupo($loc[0], $loc[1], true);
    } catch (Throwable $e) {}
}

/** Apaga o grupo inteiro do portal com os arquivos. */
function docstore_delete_portal(PDO $pdo, int $portalId): void {
    try {
        docstore_ensure_schema($pdo);
        $st = $pdo->prepare('SELECT doc_group FROM portals WHERE id = ?');
        $st->execute([$portalId]);
        $g = (string)($st->fetchColumn() ?: '');
        $dm = docstore();
        if ($g !== '' && $dm->grupoExists($g)) $dm->delGrupo($g, true);
    } catch (Throwable $e) {}
}

/* ------------------------------------------------------------------ */
/* Localização com os nomes antigos (antes do script de migração)      */
/* ------------------------------------------------------------------ */

/** Arquivo da sala: primeiro no padrão novo, depois em storage/<sala>/ (formato antigo). */
function docstore_room_file_path(int $roomId, string $storedName): string {
    try {
        $p = docstore_path(docstore_room_location($roomId), $storedName);
    } catch (Throwable $e) {
        $p = '';
    }
    if ($p !== '') return $p;
    $legacy = dirname(__DIR__) . '/storage/' . $roomId . '/' . basename($storedName);
    return ($storedName !== '' && is_file($legacy)) ? $legacy : '';
}

/** Documento do portal: primeiro no padrão novo, depois em storage/portal/<site>/ (formato antigo). */
function docstore_library_file_path(PDO $pdo, int $libraryId, int $portalId, string $storedName): string {
    $p = docstore_path(docstore_library_location($pdo, $libraryId), $storedName);
    if ($p !== '') return $p;
    $legacy = dirname(__DIR__) . '/storage/portal/' . $portalId . '/' . basename($storedName);
    return ($storedName !== '' && is_file($legacy)) ? $legacy : '';
}
