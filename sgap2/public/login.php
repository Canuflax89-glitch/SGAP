<?php
declare(strict_types=1);

$config = require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';

if (currentUser() !== null) {
    redirectByRole((string)currentUser()['role']);
}

$pdo = getDbConnection($config);
initDatabase($pdo, $config['schema_path']);

$error = '';
$success = isset($_GET['registered'])
    ? 'Cuenta creada correctamente. Ahora inicia sesión.'
    : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Sesión de formulario inválida. Recarga la página e inténtalo de nuevo.';
    } else {
        $result = loginUser(
            $pdo,
            (string)($_POST['email'] ?? ''),
            (string)($_POST['password'] ?? '')
        );

        if ($result['ok']) {
            $role = (string)$result['user']['role'];

            $target = consumeIntendedRedirect(
                dashboardUrlForRole($role)
            );

            header('Location: ' . $target);
            exit;
        }

        $error = (string)$result['error'];
    }
}
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">

  <title>SGAP - Iniciar Sesión</title>

  <link rel="stylesheet" href="css/styles.css">
</head>

<body>

  <?php renderTopbar('guest', 'SGAP', 'login.php'); ?>

  <main class="content-wrapper">
    <section class="panel">

      <div class="panel-header-center">
        <h1>Iniciar sesión</h1>
        <p>Ingresa tu correo y contraseña para acceder a tu panel.</p>
      </div>

      <?php if ($success !== ''): ?>
        <div class="alert alert-success">
          <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
        </div>
      <?php endif; ?>

      <?php if ($error !== ''): ?>
        <div class="alert alert-error">
          <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
      <?php endif; ?>

      <div class="card card-centered">

        <form method="post" class="form-grid" novalidate>

          <input
            type="hidden"
            name="csrf_token"
            value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>"
          >

          <div class="form-group">
            <label for="email">Correo electrónico</label>

            <input
              id="email"
              name="email"
              type="email"
              required
              value="<?= htmlspecialchars((string)($_POST['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
            >
          </div>

          <div class="form-group">
            <label for="password">Contraseña</label>

            <input
              id="password"
              name="password"
              type="password"
              required
            >
          </div>

          <button type="submit" class="btn-gold">
            Entrar
          </button>

          <div class="forgot-password">
            <a href="forgot_password.php">
              ¿Olvidaste tu contraseña?
            </a>
          </div>

        </form>

      </div>
    </section>
  </main>

</body>
</html>
