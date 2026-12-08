<?php
declare(strict_types=1);

/**
 * Carga un archivo .env sin dependencias externas.
 * Las variables ya presentes en el entorno tienen prioridad.
 */
function loadEnvFile(string $path): void
{
    if (!is_file($path) || !is_readable($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);

        if ($key === '') {
            continue;
        }

        $length = strlen($value);
        if ($length > 1 && ($value[0] === '"' || $value[0] === "'") && $value[$length - 1] === $value[0]) {
            $value = substr($value, 1, -1);
        }

        if (getenv($key) === false) {
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }
}

loadEnvFile(__DIR__ . '/../.env');

$teacherAuthCode = trim((string)(getenv('SGAP_TEACHER_CODE') ?: ''));
if ($teacherAuthCode === '') {
    throw new RuntimeException('Configuración incompleta: falta SGAP_TEACHER_CODE en el archivo .env');
}

$dbPath = trim((string)(getenv('SGAP_DB_PATH') ?: 'sgap.db'));
$isAbsolutePath = str_starts_with($dbPath, '/')
    || str_starts_with($dbPath, '\\')
    || (strlen($dbPath) > 1 && ctype_alpha($dbPath[0]) && $dbPath[1] === ':');
if (!$isAbsolutePath) {
    $dbPath = __DIR__ . '/../' . $dbPath;
}

return [
    'db_path' => $dbPath,
    'schema_path' => __DIR__ . '/../sql/schema.sql',
    'teacher_auth_code' => $teacherAuthCode,
];
