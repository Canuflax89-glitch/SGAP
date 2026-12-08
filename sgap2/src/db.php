<?php
declare(strict_types=1);

function getDbConnection(array $config): PDO
{
    $pdo = new PDO('sqlite:' . $config['db_path'], null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON;');
    return $pdo;
}

function initDatabase(PDO $pdo, string $schemaPath): void
{
    $sql = file_get_contents($schemaPath);
    if ($sql === false) {
        throw new RuntimeException('No se pudo leer el archivo schema.sql');
    }
    $pdo->exec($sql);

    $columns = $pdo->query('PRAGMA table_info(attendance_sessions)')->fetchAll();
    foreach ($columns as $column) {
        if ((string)$column['name'] === 'closed_at') {
            return;
        }
    }

    $pdo->exec('ALTER TABLE attendance_sessions ADD COLUMN closed_at TEXT');
}