<?php
declare(strict_types=1);

/**
 * Normaliza o driver de banco de dados suportado ('mysql' ou 'pgsql').
 */
function db_normalize_driver(?string $driver): string
{
    $d = strtolower(trim((string)$driver));
    if ($d === 'postgres' || $d === 'postgresql' || $d === 'pgsql') {
        return 'pgsql';
    }
    return 'mysql';
}

/**
 * Cria uma instância PDO compatível com MySQL ou PostgreSQL.
 */
function db_connect(array $dbConfig): PDO
{
    $driver = db_normalize_driver((string)($dbConfig['driver'] ?? 'mysql'));
    $host = (string)($dbConfig['host'] ?? 'localhost');
    $port = (int)($dbConfig['port'] ?? ($driver === 'pgsql' ? 5432 : 3306));
    if ($port <= 0) {
        $port = ($driver === 'pgsql') ? 5432 : 3306;
    }
    $name = (string)($dbConfig['name'] ?? '');
    $user = (string)($dbConfig['user'] ?? '');
    $pass = (string)($dbConfig['pass'] ?? '');

    if ($driver === 'pgsql') {
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $name);
    } else {
        $charset = (string)($dbConfig['charset'] ?? 'utf8mb4');
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $name, $charset);
    }

    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    if ($driver === 'pgsql') {
        $pdo->exec("SET client_encoding TO 'UTF8'");
    }

    return $pdo;
}

function db_is_pgsql(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
}

/**
 * Retorna expressão SQL portável para "agora menos N unidades".
 */
function db_ago_expr(PDO $pdo, int $amount, string $unit): string
{
    $u = strtoupper(trim($unit));
    if (db_is_pgsql($pdo)) {
        return sprintf("(CURRENT_TIMESTAMP - INTERVAL '%d %s')", $amount, strtolower($u));
    }
    return sprintf('DATE_SUB(NOW(), INTERVAL %d %s)', $amount, $u);
}

/**
 * Retorna expressão SQL portável para "agora mais N unidades".
 */
function db_ahead_expr(PDO $pdo, int $amount, string $unit): string
{
    $u = strtoupper(trim($unit));
    if (db_is_pgsql($pdo)) {
        return sprintf("(CURRENT_TIMESTAMP + INTERVAL '%d %s')", $amount, strtolower($u));
    }
    return sprintf('DATE_ADD(NOW(), INTERVAL %d %s)', $amount, $u);
}
