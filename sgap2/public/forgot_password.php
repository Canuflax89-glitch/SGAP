<?php
declare(strict_types=1);

$config = require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/password_recovery.php';

$pdo = getDbConnection($config);
initDatabase($pdo, $config['schema_path']);

$error = '';
$success = '';
$simulatedCode = '';

$recovery = $_SESSION['password_recovery'] ?? null;
$emailValue = is_array($recovery)
    ? (string)($recovery['email'] ?? '')
    : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Formulario inválido. Recarga la página e inténtalo de nuevo.';
    } else {

        $action = (string)($_POST['action'] ?? '');

        // PASO 1: Solicitar código.
        if ($action === 'request_code') {

            $email = (string)($_POST['email'] ?? '');
            $emailValue = trim($email);

            $result = generateRecoveryCode($pdo, $email);

            if ($result['ok']) {
                $simulatedCode = (string)$result['code'];

                $success = 'Código de recuperación generado. '
                    . 'Como es una simulación, aparece abajo.';
            } else {
                $error = (string)$result['error'];
            }
        }

        // PASO 2: Verificar código.
        elseif ($action === 'verify_code') {

            $result = verifyRecoveryCode(
                (string)($_POST['recovery_code'] ?? '')
            );

            if ($result['ok']) {
                $success = 'Código verificado correctamente. '
                    . 'Ahora puedes establecer tu nueva contraseña.';
            } else {
                $error = (string)$result['error'];
            }
        }

        // PASO 3: Cambiar contraseña.
        elseif ($action === 'change_password') {

            $result = updateRecoveredPassword(
                $pdo,
                (string)($_POST['new_password'] ?? ''),
                (string)($_POST['confirm_password'] ?? '')
            );

            if ($result['ok']) {
                $success = 'Tu contraseña se cambió correctamente. '
                    . 'Ya puedes iniciar sesión con la nueva contraseña.';
                $emailValue = '';
            } else {
                $error = (string)$result['error'];
            }
        }

        // Solicitar otro código.
        elseif ($action === 'new_code') {

            unset($_SESSION['password_recovery']);

            $email = (string)($_POST['email'] ?? '');
            $emailValue = trim($email);

            $result = generateRecoveryCode($pdo, $email);

            if ($result['ok']) {
                $simulatedCode = (string)$result['code'];

                $success = 'Se generó un nuevo código. '
                    . 'El código anterior ya no es válido.';
            } else {
                $error = (string)$result['error'];
            }
        }
    }
}

$recovery = $_SESSION['password_recovery'] ?? null;

$codeRequested = is_array($recovery);
$passwordVerified = is_array($recovery)
    && !empty($recovery['verified']);

$expired = is_array($recovery)
    && time() > (int)$recovery['expires_at'];

if ($expired) {
    unset($_SESSION['password_recovery']);
    $codeRequested = false;
    $passwordVerified = false;
}
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">

  <title>SGAP - Recuperar contraseña</title>

  <link rel="stylesheet" href="css/styles.css">
</head>

<body>

  <?php renderTopbar('guest', 'SGAP', 'login.php'); ?>

  <main class="content-wrapper">
    <section class="panel">

      <div class="panel-header-center">
        <h1>Recuperar contraseña</h1>
        <p>Recupera el acceso a tu cuenta de SGAP.</p>
      </div>

      <?php if ($error !== ''): ?>
        <div class="alert alert-error">
          <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
      <?php endif; ?>

      <?php if ($success !== ''): ?>
        <div class="alert alert-success">
          <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
        </div>
      <?php endif; ?>

      <div class="card card-centered">

        <h2>1. Solicitar código</h2>

        <p>
          Introduce el correo electrónico con el que registraste
          tu cuenta de maestro o alumno.
        </p>

        <form method="post" class="form-grid" novalidate>

          <input
            type="hidden"
            name="csrf_token"
            value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>"
          >

          <input
            type="hidden"
            name="action"
            value="request_code"
          >

          <div class="form-group">
            <label for="email">Correo electrónico</label>

            <input
              id="email"
              name="email"
              type="email"
              required
              value="<?= htmlspecialchars($emailValue, ENT_QUOTES, 'UTF-8') ?>"
            >
          </div>

          <button type="submit" class="btn-gold">
            Generar código
          </button>

        </form>

        <?php if ($simulatedCode !== ''): ?>
          <div class="recovery-code-box">
            <p>Código de recuperación simulado:</p>

            <strong class="recovery-code">
              <?= htmlspecialchars($simulatedCode, ENT_QUOTES, 'UTF-8') ?>
            </strong>

            <p class="muted-note">
              Este código es válido durante 5 minutos.
            </p>
          </div>
        <?php endif; ?>

      </div>

      <?php if ($codeRequested && !$passwordVerified): ?>

        <div class="card card-centered">

          <h2>2. Verificar código</h2>

          <p>
            Introduce el código de 6 dígitos que se generó
            para tu cuenta.
          </p>

          <form method="post" class="form-grid" novalidate>

            <input
              type="hidden"
              name="csrf_token"
              value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>"
            >

            <input
              type="hidden"
              name="action"
              value="verify_code"
            >

            <div class="form-group">
              <label for="recovery_code">Código de recuperación</label>

              <input
                id="recovery_code"
                name="recovery_code"
                type="text"
                inputmode="numeric"
                maxlength="6"
                pattern="[0-9]{6}"
                required
                autocomplete="one-time-code"
              >
            </div>

            <button type="submit" class="btn-gold">
              Verificar código
            </button>

          </form>

          <form method="post" class="form-grid recovery-new-code">

            <input
              type="hidden"
              name="csrf_token"
              value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>"
            >

            <input
              type="hidden"
              name="action"
              value="new_code"
            >

            <input
              type="hidden"
              name="email"
              value="<?= htmlspecialchars($emailValue, ENT_QUOTES, 'UTF-8') ?>"
            >

            <button type="submit" class="btn-outline">
              Solicitar otro código
            </button>

          </form>

        </div>

      <?php endif; ?>

      <?php if ($passwordVerified): ?>

        <div class="card card-centered">

          <h2>3. Nueva contraseña</h2>

          <p>
            Escribe y confirma tu nueva contraseña.
          </p>

          <form method="post" class="form-grid" novalidate>

            <input
              type="hidden"
              name="csrf_token"
              value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>"
            >

            <input
              type="hidden"
              name="action"
              value="change_password"
            >

            <div class="form-group">
              <label for="new_password">Nueva contraseña</label>

              <input
                id="new_password"
                name="new_password"
                type="password"
                minlength="8"
                required
                autocomplete="new-password"
              >

              <small>
                Mínimo 8 caracteres, una mayúscula,
                una minúscula, un número y un carácter especial.
              </small>
            </div>

            <div class="form-group">
              <label for="confirm_password">
                Confirmar nueva contraseña
              </label>

              <input
                id="confirm_password"
                name="confirm_password"
                type="password"
                minlength="8"
                required
                autocomplete="new-password"
              >
            </div>

            <button type="submit" class="btn-gold">
              Guardar contraseña
            </button>

          </form>

        </div>

      <?php endif; ?>

      <div class="card card-centered">
        <p>
          <a class="link-gold" href="login.php">
            Volver al inicio de sesión
          </a>
        </p>
      </div>

    </section>
  </main>

</body>
</html>
