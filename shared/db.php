<?php
// One shared PostgreSQL connection.
//   Locally:  DB_HOST=db (the pgvector container in docker-compose)
//   Cloud:    DB_SOCKET=/cloudsql/PROJECT:REGION:INSTANCE (the Cloud SQL socket Cloud Run mounts for us)
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $socketDir = cfg('DB_SOCKET');
    $host = $socketDir !== '' ? $socketDir : cfg('DB_HOST', 'db');
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, cfg('DB_PORT', '5432'), cfg('DB_NAME', 'listinglab'));

    $pdo = new PDO($dsn, cfg('DB_USER', 'listinglab'), cfg('DB_PASSWORD'), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec("SET TIME ZONE 'UTC'");
    return $pdo;
}

/** Turn a list of floats into pgvector's text format: [0.1,0.2,...]. Null stays null. */
function vector_literal(?array $values): ?string
{
    if ($values === null || $values === []) {
        return null;
    }
    return '[' . implode(',', array_map(fn($v) => rtrim(rtrim(sprintf('%.7F', (float) $v), '0'), '.') ?: '0', $values)) . ']';
}
