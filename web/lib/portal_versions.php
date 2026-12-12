<?php
declare(strict_types=1);

/*
 * Histórico de versões dos documentos do Portal (modelo SharePoint).
 *
 * O arquivo atual continua na biblioteca (docstore, com o nome real). Ao enviar uma nova
 * versão ou restaurar uma antiga, o arquivo atual vai para storage/portal/<site>/versoes/
 * <documento>/ e ganha uma linha em portal_document_versions. Nada é apagado sozinho:
 * só o proprietário do site exclui versões, e cada exclusão vai para a auditoria.
 *
 * portal_documents.version_no guarda o número da versão atual (1 na primeira).
 */

function portal_versions_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $pg = db_is_pgsql($pdo);
    $id = $pg ? 'BIGSERIAL PRIMARY KEY' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
    $ref = $pg ? 'BIGINT' : 'BIGINT UNSIGNED';
    $ts = $pg ? 'TIMESTAMP' : 'DATETIME';
    $end = $pg ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS portal_document_versions (
            id {$id},
            document_id {$ref} NOT NULL,
            portal_id {$ref} NOT NULL,
            version_no INT NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            version_file VARCHAR(255) NOT NULL,
            file_size {$ref} NOT NULL DEFAULT 0,
            mime_type VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
            uploaded_by {$ref} NULL,
            version_comment VARCHAR(255) NULL,
            created_at {$ts} NULL,
            archived_at {$ts} NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (document_id, version_no)
        ){$end}");
    } catch (Throwable $e) {
        error_log('portal_document_versions: ' . $e->getMessage());
    }
    // Número e comentário da versão atual
    if ($pg) {
        foreach (['version_no INT NOT NULL DEFAULT 1', 'version_comment VARCHAR(255) NULL'] as $col) {
            try { $pdo->exec("ALTER TABLE portal_documents ADD COLUMN IF NOT EXISTS $col"); } catch (Throwable $e) {}
        }
    } else {
        try { $pdo->exec('ALTER TABLE portal_documents ADD COLUMN version_no INT NOT NULL DEFAULT 1'); } catch (Throwable $e) {}
        try { $pdo->exec('ALTER TABLE portal_documents ADD COLUMN version_comment VARCHAR(255) NULL'); } catch (Throwable $e) {}
    }
}

/** Pasta das versões antigas de um documento (dentro de storage/portal, já protegida). */
function portal_versions_dir(int $portalId, int $documentId): string
{
    $dir = portal_storage_dir($portalId) . '/versoes/' . $documentId;
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function portal_versions_list(PDO $pdo, int $documentId): array
{
    portal_versions_ensure_schema($pdo);
    $st = $pdo->prepare('SELECT v.*, u.name AS uploader FROM portal_document_versions v LEFT JOIN users u ON u.id = v.uploaded_by
                         WHERE v.document_id = ? ORDER BY v.version_no DESC');
    $st->execute([$documentId]);
    return $st->fetchAll();
}

function portal_versions_get(PDO $pdo, int $documentId, int $versionNo): ?array
{
    portal_versions_ensure_schema($pdo);
    $st = $pdo->prepare('SELECT * FROM portal_document_versions WHERE document_id = ? AND version_no = ? LIMIT 1');
    $st->execute([$documentId, $versionNo]);
    return $st->fetch() ?: null;
}

function portal_versions_file_path(int $portalId, array $version): string
{
    $f = basename((string)$version['version_file']);
    $p = portal_versions_dir($portalId, (int)$version['document_id']) . '/' . $f;
    return ($f !== '' && is_file($p)) ? $p : '';
}

/** Leva o arquivo atual do documento para o histórico. Retorna o número da versão guardada. */
function portal_versions_archive_current(PDO $pdo, int $portalId, array $doc): int
{
    portal_versions_ensure_schema($pdo);
    $current = portal_document_path($pdo, (int)$doc['library_id'], $portalId, (string)$doc['stored_name']);
    if ($current === '') {
        throw new RuntimeException('O arquivo atual de "' . $doc['original_name'] . '" não foi encontrado no servidor.');
    }
    $no = max(1, (int)($doc['version_no'] ?? 1));
    $ext = strtolower(pathinfo((string)$doc['original_name'], PATHINFO_EXTENSION));
    $ext = preg_match('/^[a-z0-9]{1,10}$/', $ext) ? '.' . $ext : '';
    $file = 'v' . $no . '_' . bin2hex(random_bytes(6)) . $ext . '.bin';
    $dest = portal_versions_dir($portalId, (int)$doc['id']) . '/' . $file;
    if (!@rename($current, $dest)) {
        if (!@copy($current, $dest)) {
            throw new RuntimeException('Não foi possível guardar a versão atual de "' . $doc['original_name'] . '".');
        }
        @unlink($current);
    }
    $pdo->prepare('INSERT INTO portal_document_versions (document_id, portal_id, version_no, original_name, version_file, file_size, mime_type, uploaded_by, version_comment, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([(int)$doc['id'], $portalId, $no, (string)$doc['original_name'], $file, (int)$doc['file_size'],
                   (string)$doc['mime_type'], $doc['uploaded_by'] !== null ? (int)$doc['uploaded_by'] : null,
                   $doc['version_comment'] ?? null, (string)($doc['updated_at'] ?: $doc['created_at'])]);
    return $no;
}

/**
 * Troca o arquivo do documento por um novo, guardando o atual no histórico.
 * $source: ['tmp_name' => ..., 'move' => bool] (envio) ou um arquivo de versão (cópia).
 */
function portal_versions_replace(PDO $pdo, int $portalId, array $doc, string $sourceFile, bool $move, int $userId, ?string $comment): int
{
    require_once __DIR__ . '/docstore.php';
    $archived = portal_versions_archive_current($pdo, $portalId, $doc);
    try {
        // Mesmo nome exibido no disco (padrão TAI_DOCFILESMANAGER)
        $loc = docstore_library_location($pdo, (int)$doc['library_id']);
        $stored = docstore_put($loc, $sourceFile, (string)$doc['original_name'], $move);
    } catch (Throwable $e) {
        // Desfaz: devolve a versão guardada como atual
        portal_versions_bring_back($pdo, $portalId, $doc, $archived);
        throw $e;
    }
    $path = docstore_path($loc, $stored);
    $mime = 'application/octet-stream';
    if ($path !== '' && function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        $det = $fi ? finfo_file($fi, $path) : false;
        if ($det) $mime = (string)$det;
    }
    $newNo = $archived + 1;
    $pdo->prepare('UPDATE portal_documents SET stored_name = ?, file_size = ?, mime_type = ?, uploaded_by = ?, updated_at = NOW(), version_no = ?, version_comment = ? WHERE id = ?')
        ->execute([$stored, $path !== '' ? (int)filesize($path) : 0, substr($mime, 0, 120), $userId ?: null, $newNo,
                   $comment !== null && $comment !== '' ? mb_substr($comment, 0, 255) : null, (int)$doc['id']]);
    return $newNo;
}

/** Usado só para desfazer uma troca que falhou no meio. */
function portal_versions_bring_back(PDO $pdo, int $portalId, array $doc, int $versionNo): void
{
    $v = portal_versions_get($pdo, (int)$doc['id'], $versionNo);
    if (!$v) {
        return;
    }
    $src = portal_versions_file_path($portalId, $v);
    $dest = portal_document_path($pdo, (int)$doc['library_id'], $portalId, (string)$doc['stored_name']);
    if ($src !== '' && $dest === '') {
        require_once __DIR__ . '/docstore.php';
        try {
            docstore_put(docstore_library_location($pdo, (int)$doc['library_id']), $src, (string)$doc['stored_name'], true);
        } catch (Throwable $e) {
            return;
        }
    }
    $pdo->prepare('DELETE FROM portal_document_versions WHERE document_id = ? AND version_no = ?')->execute([(int)$doc['id'], $versionNo]);
}

/** Restaura uma versão antiga como nova versão atual (o atual vai para o histórico). */
function portal_versions_restore(PDO $pdo, int $portalId, array $doc, int $versionNo, int $userId): int
{
    $v = portal_versions_get($pdo, (int)$doc['id'], $versionNo);
    if (!$v) {
        throw new RuntimeException('Versão não encontrada.');
    }
    $src = portal_versions_file_path($portalId, $v);
    if ($src === '') {
        throw new RuntimeException('O arquivo da versão ' . $versionNo . ' não foi encontrado no servidor.');
    }
    // Copia para um temporário: a versão antiga continua no histórico
    $tmp = tempnam(portal_versions_dir($portalId, (int)$doc['id']), 'rest');
    if ($tmp === false || !@copy($src, $tmp)) {
        throw new RuntimeException('Não foi possível copiar a versão ' . $versionNo . '.');
    }
    try {
        return portal_versions_replace($pdo, $portalId, $doc, $tmp, true, $userId, 'Restaurada da versão ' . $versionNo);
    } finally {
        if (is_file($tmp)) {
            @unlink($tmp);
        }
    }
}

function portal_versions_delete(PDO $pdo, int $portalId, int $documentId, int $versionNo): void
{
    $v = portal_versions_get($pdo, $documentId, $versionNo);
    if (!$v) {
        return;
    }
    $p = portal_versions_file_path($portalId, $v);
    if ($p !== '') {
        @unlink($p);
    }
    $pdo->prepare('DELETE FROM portal_document_versions WHERE document_id = ? AND version_no = ?')->execute([$documentId, $versionNo]);
}

/** Apaga todo o histórico de documentos excluídos. */
function portal_versions_forget(PDO $pdo, int $portalId, array $documentIds): void
{
    $ids = array_values(array_filter(array_map('intval', $documentIds)));
    if (!$ids) {
        return;
    }
    portal_versions_ensure_schema($pdo);
    foreach ($ids as $docId) {
        $dir = portal_storage_dir($portalId) . '/versoes/' . $docId;
        if (is_dir($dir)) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }
    $in = implode(',', $ids);
    $pdo->exec("DELETE FROM portal_document_versions WHERE document_id IN ($in)");
}
