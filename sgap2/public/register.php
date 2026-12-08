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
$selectedRole = $_POST['role'] ?? 'student';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Sesión de formulario inválida. Recarga la página e inténtalo de nuevo.';
    } else {
        $result = registerUser($pdo, $config, $_POST);
        if ($result['ok']) {
            header('Location: login.php?registered=1');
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
  <title>SGAP - Registro</title>
  <link rel="stylesheet" href="css/styles.css">
</head>
<body>
  <?php renderTopbar('guest', 'SGAP', 'register.php'); ?>

  <main class="content-wrapper">
    <section class="panel">
      <div class="panel-header-center">
        <h1>Crear cuenta en SGAP</h1>
        <p>Rellena todos los campos para registrarte como alumno o maestro.</p>
      </div>

      <?php if ($error !== ''): ?>
        <div class="alert alert-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>

      <div class="card card-centered">
        <form method="post" class="form-grid" novalidate>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">

          <div class="form-group">
            <label for="role">Tipo de cuenta (Alumno o Maestro)</label>
            <select id="role" name="role" onchange="toggleRoleFields()">
              <option value="student" <?= $selectedRole === 'student' ? 'selected' : '' ?>>Alumno</option>
              <option value="teacher" <?= $selectedRole === 'teacher' ? 'selected' : '' ?>>Maestro</option>
            </select>
          </div>

          <div class="form-group">
            <label for="full_name">Nombre completo</label>
            <input id="full_name" name="full_name" type="text" required value="<?= htmlspecialchars((string)($_POST['full_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
          </div>

          <div class="form-group">
            <label for="phone">Teléfono</label>
            <input id="phone" name="phone" type="tel" required value="<?= htmlspecialchars((string)($_POST['phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
          </div>

          <div class="form-group" id="enrollment_group">
            <label for="enrollment_code">Matrícula (Alumno)</label>
            <input id="enrollment_code" name="enrollment_code" type="text" value="<?= htmlspecialchars((string)($_POST['enrollment_code'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
          </div>

          <div class="form-group">
            <label for="email">Correo electrónico</label>
            <input id="email" name="email" type="email" required value="<?= htmlspecialchars((string)($_POST['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
          </div>

          <div class="form-group">
            <label for="password">Contraseña</label>
            <input id="password" name="password" type="password" required>
            <small>Leyenda: debe tener al menos 8 caracteres, incluyendo una minúscula, una mayúscula, un número y un carácter especial.</small>
          </div>

          <div class="form-group hidden" id="teacher_code_group">
            <label for="teacher_code">Contraseña especial de maestro</label>
            <input id="teacher_code" name="teacher_code" type="password" autocomplete="off">
            <small>Leyenda: contraseña especial proporcionada por el área de administración para autorizar el registro de maestros.</small>
          </div>

          <button type="submit" class="btn-gold">Crear cuenta</button>
        </form>
      </div>
    </section>
  </main>

  <script>
    function toggleRoleFields() {
      const role = document.getElementById('role').value;
      const enrollmentGroup = document.getElementById('enrollment_group');
      const teacherGroup = document.getElementById('teacher_code_group');

      if (role === 'teacher') {
        enrollmentGroup.classList.add('hidden');
        teacherGroup.classList.remove('hidden');
      } else {
        enrollmentGroup.classList.remove('hidden');
        teacherGroup.classList.add('hidden');
      }
    }
    toggleRoleFields();
  </script>
</body>
</html>