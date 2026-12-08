<?php
declare(strict_types=1);

$config = require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';

try {
    $pdo = getDbConnection($config);
    initDatabase($pdo, $config['schema_path']);
} catch (Throwable $e) {
    error_log('SGAP index init error: ' . $e->getMessage());
    http_response_code(500);
    echo 'No se pudo inicializar el sistema en este momento.';
    exit;
}

$user = currentUser();
if ($user !== null && isset($user['role'])) {
    redirectByRole((string)$user['role']);
}

header('Location: login.php');
exit;