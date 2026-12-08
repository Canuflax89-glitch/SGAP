<?php
declare(strict_types=1);

$config = require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/courses.php';
require __DIR__ . '/../src/participation.php';
require __DIR__ . '/../src/reports.php';

$user = requireAuth('student');

$pdo = getDbConnection($config);
initDatabase($pdo, $config['schema_path']);

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Sesión de formulario inválida. Recarga la página e inténtalo de nuevo.';
    } else {
        $result = enrollStudentByCode($pdo, (int)$user['id'], (string)($_POST['join_code'] ?? ''));
        if ($result['ok']) {
            $course = $result['course'];
            $success = 'Te inscribiste correctamente a ' . $course['subject_name'] . ' (' . $course['group_code'] . ').';
        } else {
            $error = (string)$result['error'];
        }
    }
}

$courses = listStudentCourses($pdo, (int)$user['id']);
$participationByCourse = getStudentParticipationByCourse($pdo, (int)$user['id']);
$metricsByCourse = reportStudentMetricsByCourse($pdo, (int)$user['id']);
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>SGAP - Panel de Estudiante</title>
  <link rel="stylesheet" href="css/styles.css">
</head>
<body>
  <?php renderTopbar('student', 'SGAP · Estudiante', 'student_dashboard.php'); ?>

  <main class="content-wrapper">
    <section class="panel">
      <h1>Hola, <?= htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8') ?></h1>
      <p>Rol activo: <strong>Alumno</strong> · Matrícula: <strong><?= htmlspecialchars((string)$user['enrollment_code'], ENT_QUOTES, 'UTF-8') ?></strong></p>

      <?php if ($success !== ''): ?>
        <div class="alert alert-success"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>

      <?php if ($error !== ''): ?>
        <div class="alert alert-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>

      <div class="card">
        <h2>Inscribirme a un curso</h2>
        <p>Ingresa la clave de inscripción que te compartió tu maestro para vincularte automáticamente a la lista del grupo.</p>
        <form method="post" class="form-grid" novalidate>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">

          <div class="form-group">
            <label for="join_code">Clave del curso</label>
            <input id="join_code" name="join_code" type="text" required maxlength="20" value="<?= htmlspecialchars((string)($_POST['join_code'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
          </div>

          <button type="submit" class="btn-gold">Inscribirme</button>
        </form>
      </div>

      <div class="card">
        <h2>Directorio de clases</h2>
        <?php if (count($courses) === 0): ?>
          <p>Todavía no estás inscrito en ningún curso. Usa la clave que te dio tu maestro en el formulario de arriba.</p>
        <?php else: ?>
          <div class="table-scroll">
            <table class="data-table data-table--cards">
              <thead>
                <tr>
                  <th>Materia</th>
                  <th>Código de grupo</th>
                  <th>Periodo lectivo</th>
                  <th>Maestro</th>
                  <th>Participación</th>
                  <th>Detalle</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($courses as $course): ?>
                  <tr>
                    <td data-label="Materia"><?= htmlspecialchars((string)$course['subject_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td data-label="Código de grupo"><?= htmlspecialchars((string)$course['group_code'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td data-label="Periodo lectivo"><?= htmlspecialchars((string)$course['term'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td data-label="Maestro"><?= htmlspecialchars((string)$course['teacher_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td data-label="Participación"><?= (int)($participationByCourse[(int)$course['id']] ?? 0) ?> punto(s)</td>
                    <td data-label="Detalle"><a class="link-gold" href="course.php?id=<?= (int)$course['id'] ?>">Ver detalle</a></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>

      <div class="card">
        <h2>Mi rendimiento por materia</h2>
        <?php if (count($courses) === 0): ?>
          <p>Inscríbete a un curso para ver tus estadísticas de asistencia y participación.</p>
        <?php else: ?>
          <div class="table-scroll">
            <table class="data-table data-table--cards">
              <thead>
                <tr>
                  <th>Materia</th>
                  <th>Grupo</th>
                  <th>Asistencias</th>
                  <th>Faltas efectivas</th>
                  <th>Retardos brutos</th>
                  <th>% de asistencia</th>
                  <th>Participación</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($courses as $course): ?>
                  <?php $metric = $metricsByCourse[(int)$course['id']] ?? null; ?>
                  <tr>
                    <td data-label="Materia"><?= htmlspecialchars((string)$course['subject_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td data-label="Grupo"><?= htmlspecialchars((string)$course['group_code'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td data-label="Asistencias"><?= $metric !== null ? (int)$metric['asistencias'] : 0 ?></td>
                    <td data-label="Faltas efectivas"><?= $metric !== null ? (int)$metric['faltas_efectivas'] : 0 ?></td>
                    <td data-label="Retardos brutos"><?= $metric !== null ? (int)$metric['retardos'] : 0 ?></td>
                    <td data-label="% de asistencia"><?= number_format($metric !== null ? (float)$metric['porcentaje_asistencia'] : 0.0, 1) ?> %</td>
                    <td data-label="Participación"><?= $metric !== null ? (int)$metric['puntos_participacion'] : 0 ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <p class="muted-note">Cada 3 retardos equivalen a 1 falta: faltas efectivas = faltas + (retardos ÷ 3).</p>
        <?php endif; ?>
      </div>
    </section>
  </main>
</body>
</html>
