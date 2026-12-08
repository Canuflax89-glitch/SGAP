<?php
declare(strict_types=1);

$config = require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/courses.php';
require __DIR__ . '/../src/reports.php';

$user = requireAuth('teacher');

$pdo = getDbConnection($config);
initDatabase($pdo, $config['schema_path']);

$courses = listTeacherCourses($pdo, (int)$user['id']);

$requestedId = filter_input(INPUT_GET, 'course_id', FILTER_VALIDATE_INT);
$selectedCourse = null;
foreach ($courses as $courseRow) {
    if ($requestedId !== null && $requestedId !== false && (int)$courseRow['id'] === (int)$requestedId) {
        $selectedCourse = $courseRow;
        break;
    }
}
if ($selectedCourse === null && count($courses) > 0) {
    $selectedCourse = $courses[0];
}

$metrics = $selectedCourse !== null ? reportCourseMetrics($pdo, (int)$selectedCourse['id']) : [];
$sessionsConsidered = $selectedCourse !== null ? reportCourseSessionCount($pdo, (int)$selectedCourse['id']) : 0;
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>SGAP - Reportes del grupo</title>
  <link rel="stylesheet" href="css/styles.css">
</head>
<body>
  <?php renderTopbar('teacher', 'SGAP · Maestro', 'reports.php'); ?>

  <main class="content-wrapper">
    <section class="panel">
      <p><a class="link-gold" href="teacher_dashboard.php">&larr; Volver a mis cursos</a></p>
      <h1>Estadísticas por grupo</h1>
      <p>Métricas calculadas desde los registros reales de asistencia y participación del curso.</p>

      <?php if (count($courses) === 0): ?>
        <div class="card">
          <p>Todavía no tienes cursos. Crea el primero desde tu panel.</p>
        </div>
      <?php else: ?>
        <div class="card">
          <form method="get" class="form-grid">
            <div class="form-group">
              <label for="course_id">Grupo / curso</label>
              <select id="course_id" name="course_id">
                <?php foreach ($courses as $courseRow): ?>
                  <option value="<?= (int)$courseRow['id'] ?>"<?= $selectedCourse !== null && (int)$selectedCourse['id'] === (int)$courseRow['id'] ? ' selected' : '' ?>>
                    <?= htmlspecialchars((string)$courseRow['subject_name'], ENT_QUOTES, 'UTF-8') ?>
                    · <?= htmlspecialchars((string)$courseRow['group_code'], ENT_QUOTES, 'UTF-8') ?>
                    · <?= htmlspecialchars((string)$courseRow['term'], ENT_QUOTES, 'UTF-8') ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <button type="submit" class="btn-gold">Ver reporte</button>
          </form>
        </div>

        <?php if ($selectedCourse !== null): ?>
          <div class="card">
            <h2><?= htmlspecialchars((string)$selectedCourse['subject_name'], ENT_QUOTES, 'UTF-8') ?>
              (<?= htmlspecialchars((string)$selectedCourse['group_code'], ENT_QUOTES, 'UTF-8') ?>)</h2>
            <p>Sesiones consideradas: <strong><?= $sessionsConsidered ?></strong> · Alumnos inscritos: <strong><?= count($metrics) ?></strong></p>
            <p><a class="btn-gold btn-link" href="export_excel.php?course_id=<?= (int)$selectedCourse['id'] ?>">Exportar Excel (.xlsx)</a></p>

            <?php if (count($metrics) === 0): ?>
              <p>Ningún alumno se ha inscrito todavía en este curso.</p>
            <?php else: ?>
              <div class="table-scroll">
                <table class="data-table data-table--cards">
                  <thead>
                    <tr>
                      <th>Matrícula</th>
                      <th>Nombre completo</th>
                      <th>Asistencias</th>
                      <th>Faltas (efectivas)</th>
                      <th>Retardos (brutos)</th>
                      <th>% de asistencia</th>
                      <th>Puntos de participación</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($metrics as $metric): ?>
                      <tr>
                        <td data-label="Matrícula"><?= htmlspecialchars($metric['enrollment_code'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td data-label="Nombre completo"><?= htmlspecialchars($metric['full_name'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td data-label="Asistencias"><?= (int)$metric['asistencias'] ?></td>
                        <td data-label="Faltas (efectivas)"><?= (int)$metric['faltas_efectivas'] ?></td>
                        <td data-label="Retardos (brutos)"><?= (int)$metric['retardos'] ?></td>
                        <td data-label="% de asistencia"><?= number_format((float)$metric['porcentaje_asistencia'], 1) ?> %</td>
                        <td data-label="Puntos de participación"><?= (int)$metric['puntos_participacion'] ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
              <p class="muted-note">Cada 3 retardos equivalen a 1 falta: faltas efectivas = faltas + (retardos ÷ 3).</p>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </section>
  </main>
</body>
</html>
