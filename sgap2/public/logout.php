<?php
declare(strict_types=1);

require __DIR__ . '/../src/auth.php';

// Cerrar sesión es una acción con efecto: exige POST y token CSRF.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? null)) {
    header('Location: login.php');
    exit;
}

logoutUser();
header('Location: login.php');
exit;
