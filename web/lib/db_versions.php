<?php
declare(strict_types=1);

/**
 * Controle de versão do banco de dados pela versão da aplicação.
 *
 * - A versão em que o banco está fica em system_parameters, chave "versao".
 *   Banco sem essa chave é considerado na versão 1.0 (anterior ao controle).
 * - A versão da aplicação é APP_VERSION (lib/version.php).
 * - Os patches de cada versão ficam em sql/versoes/<versão>/mysql/*.sql e
 *   sql/versoes/<versão>/pgsql/*.sql.
 * - Quando a aplicação é mais nova que o banco, cada versão intermediária é
 *   aplicada em ordem e o parâmetro "versao" avança a cada versão concluída.
 *   Uma trava no banco impede duas requisições de aplicar ao mesmo tempo.
 * - Comando que já estava aplicado (coluna, índice ou tabela já existente) é
 *   ignorado, para que um banco atualizado à mão não trave a atualização.
 *   Qualquer outro erro para a atualização naquela versão; o motivo fica no
 *   parâmetro "versao_erro" e no log do PHP, e a próxima requisição tenta de novo.
 */

require_once __DIR__ . '/version.php';

const DB_VERSION_KEY = 'versao';
const DB_VERSION_ERROR_KEY = 'versao_erro';
const DB_VERSION_BASELINE = '1.0';

function db_versions_dir(): string {
    return dirname(__DIR__, 2) . '/sql/versoes';
}

/** Versão em que o banco está (1.0 se o controle ainda não foi gravado). */
function db_current_version(PDO $pdo): string {
    try {
        $st = $pdo->prepare('SELECT parameter_value FROM system_parameters WHERE parameter_key = ?');
        $st->execute([DB_VERSION_KEY]);
        $v = $st->fetchColumn();
        return ($v !== false && $v !== null && trim((string)$v) !== '') ? trim((string)$v) : DB_VERSION_BASELINE;
    } catch (Throwable $e) {
        return DB_VERSION_BASELINE;
    }
}

/** Versões com patches que faltam aplicar, em ordem. */
function db_pending_versions(PDO $pdo): array {
    $current = db_current_version($pdo);
    $out = [];
    foreach (glob(db_versions_dir() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $v = basename($dir);
        if (!preg_match('/^\d+(\.\d+)*$/', $v)) continue;
        if (version_compare($v, $current, '>') && version_compare($v, APP_VERSION, '<=')) $out[] = $v;
    }
    usort($out, 'version_compare');
    return $out;
}

/**
 * Leva o banco até APP_VERSION. Chamado pelo bootstrap a cada requisição; só
 * trabalha quando a versão do banco é menor que a da aplicação.
 * @return array{ok:bool, from:string, to:string, applied:string[], error:string}
 */
function db_apply_pending_versions(PDO $pdo, bool $force = false): array {
    $from = db_current_version($pdo);
    $res = ['ok' => true, 'from' => $from, 'to' => $from, 'applied' => [], 'error' => ''];
    if (!$force && version_compare($from, APP_VERSION, '>=')) return $res;

    $pg = function_exists('db_is_pgsql') ? db_is_pgsql($pdo) : $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    if (!db_version_lock($pdo, $pg)) return $res; // outra requisição está aplicando
    try {
        db_version_ensure_table($pdo, $pg);
        foreach (db_pending_versions($pdo) as $v) {
            $dir = db_versions_dir() . '/' . $v . '/' . ($pg ? 'pgsql' : 'mysql');
            $files = glob($dir . '/*.sql') ?: [];
            sort($files, SORT_STRING);
            foreach ($files as $file) {
                foreach (db_split_sql((string)file_get_contents($file)) as $i => $sql) {
                    try {
                        $pdo->exec($sql);
                    } catch (PDOException $e) {
                        if (db_version_already_applied($e, $pg)) continue;
                        if (db_version_missing_table($e, $pg) && preg_match('/^ALTER\s+TABLE\s+\S+\s+ADD\b/i', $sql)) {
                            // Tabela criada sob demanda (ex.: portal ainda não usado): quem cria a tabela cria a coluna.
                            error_log('[db_versions] versão ' . $v . ': tabela ainda não existe, pulado: ' . substr($sql, 0, 120));
                            continue;
                        }
                        throw new RuntimeException('versão ' . $v . ', ' . basename($file) . ', comando ' . ($i + 1) . ': ' . $e->getMessage(), 0, $e);
                    }
                }
            }
            db_version_set($pdo, $pg, DB_VERSION_KEY, $v, 'Versão do banco de dados (atualizada automaticamente pela aplicação)');
            $res['applied'][] = $v;
            $res['to'] = $v;
            error_log('[db_versions] banco atualizado para a versão ' . $v);
        }
        // Versão sem patches também é registrada, para não procurar de novo a cada requisição.
        if (version_compare($res['to'], APP_VERSION, '<')) {
            db_version_set($pdo, $pg, DB_VERSION_KEY, APP_VERSION, 'Versão do banco de dados (atualizada automaticamente pela aplicação)');
            $res['to'] = APP_VERSION;
        }
        db_version_set($pdo, $pg, DB_VERSION_ERROR_KEY, '', 'Último erro da atualização automática do banco');
    } catch (Throwable $e) {
        $res['ok'] = false;
        $res['error'] = $e->getMessage();
        error_log('[db_versions] atualização parou: ' . $e->getMessage());
        try { db_version_set($pdo, $pg, DB_VERSION_ERROR_KEY, date('c') . ' ' . $e->getMessage(), 'Último erro da atualização automática do banco'); } catch (Throwable $e2) {}
    } finally {
        db_version_unlock($pdo, $pg);
    }
    return $res;
}

/** Erros que significam "isto já está no banco": coluna, índice, tabela ou objeto existente. */
function db_version_already_applied(PDOException $e, bool $pg): bool {
    if ($pg) {
        return in_array((string)$e->getCode(), ['42701', '42P07', '42710', '42P16'], true);
    }
    $native = (int)($e->errorInfo[1] ?? 0);
    // 1050 tabela existe · 1060 coluna existe · 1061 índice existe · 1062 linha já inserida
    // 1068 chave primária já definida · 1091 coluna/índice já removido · 1826 chave estrangeira existe
    return in_array($native, [1050, 1060, 1061, 1062, 1068, 1091, 1826], true);
}

function db_version_missing_table(PDOException $e, bool $pg): bool {
    return $pg ? (string)$e->getCode() === '42P01' : (int)($e->errorInfo[1] ?? 0) === 1146;
}

/**
 * Divide um arquivo SQL em comandos separados por ";" (respeita aspas e os
 * comentários de linha "--" e de bloco "/* ... *" + "/"). Não trata blocos $$ do PostgreSQL nem DELIMITER do
 * MySQL: patches com funções ou gatilhos precisam de um comando por arquivo.
 */
function db_split_sql(string $sql): array {
    if (str_starts_with($sql, "\xEF\xBB\xBF")) $sql = substr($sql, 3);
    $out = [];
    $cur = '';
    $len = strlen($sql);
    $q = null;
    for ($i = 0; $i < $len; $i++) {
        $c = $sql[$i];
        $n = $i + 1 < $len ? $sql[$i + 1] : '';
        if ($q !== null) {
            $cur .= $c;
            if ($c === '\\' && $q !== '`' && $n !== '') { $cur .= $n; $i++; continue; }
            if ($c === $q) {
                if ($n === $q) { $cur .= $n; $i++; continue; }
                $q = null;
            }
            continue;
        }
        if ($c === '-' && $n === '-') { $e = strpos($sql, "\n", $i); $i = $e === false ? $len : $e; $cur .= "\n"; continue; }
        if ($c === '/' && $n === '*') { $e = strpos($sql, '*/', $i + 2); $i = $e === false ? $len : $e + 1; continue; }
        if ($c === "'" || $c === '"' || $c === '`') { $q = $c; $cur .= $c; continue; }
        if ($c === ';') {
            if (trim($cur) !== '') $out[] = trim($cur);
            $cur = '';
            continue;
        }
        $cur .= $c;
    }
    if (trim($cur) !== '') $out[] = trim($cur);
    return $out;
}

function db_version_ensure_table(PDO $pdo, bool $pg): void {
    $pdo->exec($pg
        ? "CREATE TABLE IF NOT EXISTS system_parameters (
               parameter_key VARCHAR(100) PRIMARY KEY, parameter_value TEXT NULL,
               parameter_type VARCHAR(30) NOT NULL DEFAULT 'string', description VARCHAR(255) NULL,
               updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_by BIGINT NULL)"
        : "CREATE TABLE IF NOT EXISTS system_parameters (
               parameter_key VARCHAR(100) PRIMARY KEY, parameter_value TEXT NULL,
               parameter_type VARCHAR(30) NOT NULL DEFAULT 'string', description VARCHAR(255) NULL,
               updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
               updated_by BIGINT UNSIGNED NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function db_version_set(PDO $pdo, bool $pg, string $key, string $value, string $desc): void {
    $sql = $pg
        ? "INSERT INTO system_parameters (parameter_key, parameter_value, parameter_type, description, updated_at)
           VALUES (?, ?, 'string', ?, NOW())
           ON CONFLICT (parameter_key) DO UPDATE SET parameter_value = EXCLUDED.parameter_value, updated_at = NOW()"
        : "INSERT INTO system_parameters (parameter_key, parameter_value, parameter_type, description, updated_at)
           VALUES (?, ?, 'string', ?, NOW())
           ON DUPLICATE KEY UPDATE parameter_value = VALUES(parameter_value), updated_at = NOW()";
    $pdo->prepare($sql)->execute([$key, $value, $desc]);
}

function db_version_lock(PDO $pdo, bool $pg): bool {
    try {
        if ($pg) return (bool)$pdo->query("SELECT pg_try_advisory_lock(hashtext('salareuniao.versao'))")->fetchColumn();
        return (int)$pdo->query("SELECT GET_LOCK('salareuniao.versao', 0)")->fetchColumn() === 1;
    } catch (Throwable $e) {
        return true; // sem suporte a trava: segue sem ela
    }
}

function db_version_unlock(PDO $pdo, bool $pg): void {
    try {
        $pdo->query($pg ? "SELECT pg_advisory_unlock(hashtext('salareuniao.versao'))" : "SELECT RELEASE_LOCK('salareuniao.versao')");
    } catch (Throwable $e) {}
}
