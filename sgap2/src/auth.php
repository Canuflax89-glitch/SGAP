<?php
declare(strict_types=1);

if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    session_start();
}

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken(?string $token): bool
{
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '' || !is_string($token) || $token === '') {
        return false;
    }
    return hash_equals($sessionToken, $token);
}

function currentUser(): ?array
{
    return $_SESSION['user'] ?? null;
}

function dashboardUrlForRole(string $role): string
{
    return $role === 'teacher' ? 'teacher_dashboard.php' : 'student_dashboard.php';
}

function redirectByRole(string $role): never
{
    header('Location: ' . dashboardUrlForRole($role));
    exit;
}

function isSafeRelativeRedirect(string $target): bool
{
    if ($target === '') {
        return false;
    }
    if (str_starts_with($target, '//') || str_contains($target, '://') || str_contains($target, '\\')) {
        return false;
    }
    // Rechaza cualquier esquema (javascript:, data:, http:, ...) y rutas absolutas.
    if (str_starts_with($target, '/') || preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:/', $target) === 1) {
        return false;
    }
    return true;
}

function consumeIntendedRedirect(string $fallbackUrl): string
{
    $intended = (string)($_SESSION['redirect_after_login'] ?? '');
    unset($_SESSION['redirect_after_login']);

    if (isSafeRelativeRedirect($intended)) {
        return $intended;
    }

    return $fallbackUrl;
}

function requireAuth(?string $requiredRole = null): array
{
    $user = currentUser();
    if ($user === null) {
        $requestedUri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $basename = basename((string)parse_url($requestedUri, PHP_URL_PATH));
        if ($basename !== '' && !in_array($basename, ['login.php', 'register.php', 'logout.php'], true)) {
            $query = parse_url($requestedUri, PHP_URL_QUERY);
            $_SESSION['redirect_after_login'] = $basename . ($query ? '?' . $query : '');
        }
        header('Location: login.php');
        exit;
    }

    if ($requiredRole !== null && ($user['role'] ?? '') !== $requiredRole) {
        redirectByRole((string)$user['role']);
    }

    return $user;
}

function navItemsForRole(string $role): array
{
    if ($role === 'teacher') {
        return ['teacher_dashboard.php' => 'Mis cursos', 'reports.php' => 'Reportes', 'logout.php' => 'Cerrar sesión'];
    }
    if ($role === 'student') {
        return ['student_dashboard.php' => 'Mis clases', 'attendance.php' => 'Asistencia', 'logout.php' => 'Cerrar sesión'];
    }
    return ['login.php' => 'Iniciar sesión', 'register.php' => 'Registrarse'];
}

function renderTopbar(string $role, string $brandLabel, string $activeUrl = ''): void
{
    $items = navItemsForRole($role);
    $homeUrl = array_key_first($items) ?? 'index.php';

    echo '<header class="topbar">';
    echo '<a class="brand" href="' . htmlspecialchars($homeUrl, ENT_QUOTES, 'UTF-8') . '">'
        . htmlspecialchars($brandLabel, ENT_QUOTES, 'UTF-8') . '</a>';
    echo '<nav class="nav-links">';
    foreach ($items as $href => $label) {
        if ($href === 'logout.php') {
            // CSRF: cerrar sesión solo mediante POST con token.
            echo '<form class="nav-logout-form" method="post" action="logout.php">'
                . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">'
                . '<button type="submit" class="nav-logout">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</button>'
                . '</form>';
            continue;
        }
        $class = $href === $activeUrl ? ' class="active"' : '';
        echo '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"' . $class . '>'
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
    }
    echo '</nav>';
    echo '</header>';
}

function validateStrongPassword(string $password): ?string
{
    if (strlen($password) < 8) {
        return 'La contraseña debe tener al menos 8 caracteres.';
    }
    if (!preg_match('/[a-z]/', $password)) {
        return 'La contraseña debe incluir al menos una letra minúscula.';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        return 'La contraseña debe incluir al menos una letra mayúscula.';
    }
    if (!preg_match('/[0-9]/', $password)) {
        return 'La contraseña debe incluir al menos un número.';
    }
    if (!preg_match('/[^a-zA-Z0-9]/', $password)) {
        return 'La contraseña debe incluir al menos un carácter especial (por ejemplo: @, #, $, !, *, -).';
    }
    return null;
}

function registerUser(PDO $pdo, array $config, array $input): array
{
    $fullName = trim((string)($input['full_name'] ?? ''));
    $phone = trim((string)($input['phone'] ?? ''));
    $email = strtolower(trim((string)($input['email'] ?? '')));
    $password = (string)($input['password'] ?? '');
    $role = trim((string)($input['role'] ?? ''));
    $enrollmentCode = strtoupper(trim((string)($input['enrollment_code'] ?? '')));
    $teacherCode = (string)($input['teacher_code'] ?? '');

    if ($fullName === '' || $phone === '' || $email === '' || $password === '') {
        return ['ok' => false, 'error' => 'Rellena todos los campos obligatorios.'];
    }

    if (!preg_match('/^[0-9+\-\s()]{7,20}$/', $phone)) {
        return ['ok' => false, 'error' => 'Ingresa un número de teléfono válido.'];
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Ingresa un correo electrónico válido.'];
    }

    $passwordError = validateStrongPassword($password);
    if ($passwordError !== null) {
        return ['ok' => false, 'error' => $passwordError];
    }

    if (!in_array($role, ['student', 'teacher'], true)) {
        return ['ok' => false, 'error' => 'Selecciona si te registras como alumno o maestro.'];
    }

    if ($role === 'student' && $enrollmentCode === '') {
        return ['ok' => false, 'error' => 'Rellena la matrícula del alumno.'];
    }

    if ($role === 'teacher') {
        $expectedCode = (string)($config['teacher_auth_code'] ?? '');
        if ($expectedCode === '' || $teacherCode === '' || !hash_equals($expectedCode, $teacherCode)) {
            return ['ok' => false, 'error' => 'La contraseña especial de maestro es incorrecta o está vacía.'];
        }
        $enrollmentCodeToSave = null;
    } else {
        $enrollmentCodeToSave = $enrollmentCode;
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO users (full_name, phone, enrollment_code, email, password_hash, role)
             VALUES (:full_name, :phone, :enrollment_code, :email, :password_hash, :role)'
        );
        $stmt->execute([
            ':full_name' => $fullName,
            ':phone' => $phone,
            ':enrollment_code' => $enrollmentCodeToSave,
            ':email' => $email,
            ':password_hash' => $passwordHash,
            ':role' => $role,
        ]);

        return ['ok' => true];
    } catch (PDOException $e) {
        if (str_contains($e->getMessage(), 'UNIQUE')) {
            return ['ok' => false, 'error' => 'El correo electrónico o la matrícula ya están registrados.'];
        }
        return ['ok' => false, 'error' => 'No se pudo completar el registro.'];
    }
}

function loginUser(PDO $pdo, string $email, string $password): array
{
    $cleanEmail = strtolower(trim($email));
    if ($cleanEmail === '' || $password === '') {
        return ['ok' => false, 'error' => 'Rellena tu correo y contraseña.'];
    }

    $stmt = $pdo->prepare('SELECT id, full_name, phone, enrollment_code, email, password_hash, role FROM users WHERE email = :email LIMIT 1');
    $stmt->execute([':email' => $cleanEmail]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, (string)$user['password_hash'])) {
        return ['ok' => false, 'error' => 'Correo o contraseña incorrectos.'];
    }

    session_regenerate_id(true);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['user'] = [
        'id' => (int)$user['id'],
        'full_name' => (string)$user['full_name'],
        'phone' => (string)$user['phone'],
        'enrollment_code' => $user['enrollment_code'],
        'email' => (string)$user['email'],
        'role' => (string)$user['role'],
    ];

    return ['ok' => true, 'user' => $_SESSION['user']];
}

function logoutUser(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
}