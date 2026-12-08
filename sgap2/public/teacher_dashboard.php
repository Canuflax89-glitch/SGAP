<?php
declare(strict_types=1);

$config = require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/courses.php';

$user = requireAuth('teacher');

$pdo = getDbConnection($config);
initDatabase($pdo, $config['schema_path']);

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Sesión de formulario inválida. Recarga la página e inténtalo de nuevo.';
    } else {
        $result = createCourse($pdo, (int)$user['id'], $_POST);
        if ($result['ok']) {
            $success = 'Curso creado correctamente. Comparte esta clave de inscripción con tus alumnos: ' . $result['join_code'];
        } else {
            $error = (string)$result['error'];
        }
    }
}

$courses = listTeacherCourses($pdo, (int)$user['id']);
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>SGAP - Panel de Maestro</title>
  <link rel="stylesheet" href="css/styles.css">
</head>
<body>
  <?php renderTopbar('teacher', 'SGAP · Maestro', 'teacher_dashboard.php'); ?>

  <main class="content-wrapper">
    <section class="panel">
      <h1>Bienvenido, <?= htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8') ?></h1>
      <p>Rol activo: <strong>Maestro</strong> (<?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?>)</p>

      <?php if ($success !== ''): ?>
        <div class="alert alert-success"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>

      <?php if ($error !== ''): ?>
        <div class="alert alert-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>

      <div class="card">
        <h2>Crear un curso nuevo</h2>
        <p>Alta de asignaturas: especifica el nombre de la materia, el código de grupo y el periodo lectivo vigente. Al crear el curso se genera automáticamente su clave única de inscripción.</p>
        <form method="post" class="form-grid" novalidate>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">

          <div class="form-group">
            <label for="subject_name">Nombre de la materia</label>
            <input id="subject_name" name="subject_name" type="text" required maxlength="120" value="<?= htmlspecialchars((string)($_POST['subject_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
          </div>

          <div class="form-group">
            <label for="group_code">Código de grupo</label>
            <input id="group_code" name="group_code" type="text" required maxlength="20" value="<?= htmlspecialchars((string)($_POST['group_code'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
          </div>

          <div class="form-group">
            <label for="term">Periodo lectivo</label>
            <input id="term" name="term" type="text" required maxlength="40" placeholder="Ejemplo: 2026-1" value="<?= htmlspecialchars((string)($_POST['term'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
          </div>

          <button type="submit" class="btn-gold">Crear curso</button>
        </form>
      </div>

      <div class="card">
        <h2>Directorio de clases</h2>
        <?php if (count($courses) === 0): ?>
          <p>Todavía no tienes cursos. Crea el primero con el formulario de arriba.</p>
        <?php else: ?>
          <div class="table-scroll">
            <table class="data-table data-table--cards">
              <thead>
                <tr>
                  <th>Materia</th>
                  <th>Código de grupo</th>
                  <th>Periodo lectivo</th>
                  <th>Clave de inscripción</th>
                  <th>Alumnos inscritos</th>
                  <th>Detalle</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($courses as $course): ?>
                  <tr>
                    <td data-label="Materia"><?= htmlspecialchars((string)$course['subject_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td data-label="Código de grupo"><?= htmlspecialchars((string)$course['group_code'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td data-label="Periodo lectivo"><?= htmlspecialchars((string)$course['term'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td data-label="Clave de inscripción"><strong><?= htmlspecialchars((string)$course['join_code'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                    <td data-label="Alumnos inscritos"><?= (int)$course['student_count'] ?></td>
                    <td data-label="Detalle"><a class="link-gold" href="course.php?id=<?= (int)$course['id'] ?>">Ver detalle</a></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </section>
  </main>
</body>
</html>
