
<?php
/**
 * Genera un código de recuperación simulado.
 * El código queda asociado a la sesión actual.
 */
function generateRecoveryCode(PDO $pdo, string $email): array
{
    $email = strtolower(trim($email));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return [
            'ok' => false,
            'error' => 'Ingresa un correo electrónico válido.'
        ];
    }

    // Comprobar que el correo está registrado.
    $stmt = $pdo->prepare(
        'SELECT id FROM users WHERE email = :email LIMIT 1'
    );

    $stmt->execute([
        ':email' => $email
    ]);

    $user = $stmt->fetch();

    if (!$user) {
        return [
            'ok' => false,
            'error' => 'No existe una cuenta registrada con ese correo.'
        ];
    }

    // Generar un código diferente al anterior en esta sesión.
    $previousCode = $_SESSION['recovery_previous_code'] ?? '';

    do {
        $code = (string)random_int(100000, 999999);
    } while ($code === $previousCode);

    $_SESSION['recovery_previous_code'] = $code;

    $_SESSION['password_recovery'] = [
        'user_id' => (int)$user['id'],
        'email' => $email,
        'code_hash' => hash('sha256', $code),
        'expires_at' => time() + 300,
        'attempts' => 0,
        'verified' => false
    ];

    return [
        'ok' => true,
        'code' => $code
    ];
}


/**
 * Verifica el código de recuperación.
 */
function verifyRecoveryCode(string $code): array
{
    $recovery = $_SESSION['password_recovery'] ?? null;

    if (!is_array($recovery)) {
        return [
            'ok' => false,
            'error' => 'Primero solicita un código de recuperación.'
        ];
    }

    // Comprobar si el código caducó.
    if (time() > (int)$recovery['expires_at']) {
        unset($_SESSION['password_recovery']);

        return [
            'ok' => false,
            'error' => 'El código ha caducado. Solicita uno nuevo.'
        ];
    }

    // Limitar los intentos.
    if ((int)$recovery['attempts'] >= 5) {
        unset($_SESSION['password_recovery']);

        return [
            'ok' => false,
            'error' => 'Se agotaron los intentos. Solicita un código nuevo.'
        ];
    }

    $code = trim($code);

    if (
        !preg_match('/^[0-9]{6}$/', $code)
        || !hash_equals(
            (string)$recovery['code_hash'],
            hash('sha256', $code)
        )
    ) {
        $_SESSION['password_recovery']['attempts']++;

        return [
            'ok' => false,
            'error' => 'El código de recuperación es incorrecto.'
        ];
    }

    $_SESSION['password_recovery']['verified'] = true;

    // El código ya fue verificado; no se necesita conservar su hash.
    unset($_SESSION['password_recovery']['code_hash']);

    return [
        'ok' => true
    ];
}


/**
 * Actualiza la contraseña de la cuenta.
 */
function updateRecoveredPassword(
    PDO $pdo,
    string $password,
    string $confirmPassword
): array {
    $recovery = $_SESSION['password_recovery'] ?? null;

    if (!is_array($recovery) || empty($recovery['verified'])) {
        return [
            'ok' => false,
            'error' => 'Primero debes verificar el código de recuperación.'
        ];
    }

    if (time() > (int)$recovery['expires_at']) {
        unset($_SESSION['password_recovery']);

        return [
            'ok' => false,
            'error' => 'El proceso de recuperación ha caducado. Solicita otro código.'
        ];
    }

    if ($password !== $confirmPassword) {
        return [
            'ok' => false,
            'error' => 'Las contraseñas no coinciden.'
        ];
    }

    // Reutiliza las reglas de contraseña de SGAP.
    $passwordError = validateStrongPassword($password);

    if ($passwordError !== null) {
        return [
            'ok' => false,
            'error' => $passwordError
        ];
    }

    $passwordHash = password_hash(
        $password,
        PASSWORD_DEFAULT
    );

    $stmt = $pdo->prepare(
        'UPDATE users
         SET password_hash = :password_hash
         WHERE id = :user_id'
    );

    $stmt->execute([
        ':password_hash' => $passwordHash,
        ':user_id' => (int)$recovery['user_id']
    ]);

    // Invalidar el proceso después de cambiar la contraseña.
    unset($_SESSION['password_recovery']);

    return [
        'ok' => true
    ];
}
