<?php
declare(strict_types=1);

$config = require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/courses.php';
require __DIR__ . '/../src/attendance.php';
require __DIR__ . '/../src/participation.php';
require __DIR__ . '/../src/reports.php';

$user = requireAuth();

$pdo = getDbConnection($config);
initDatabase($pdo, $config['schema_path']);

$courseId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$course = $courseId !== null && $courseId !== false && $courseId > 0
    ? findCourse($pdo, (int)$courseId)
    : null;

$role = (string)$user['role'];
$dashboardUrl = dashboardUrlForRole($role);
$brandLabel = $role === 'teacher' ? 'SGAP · Maestro' : 'SGAP · Estudiante';

$unavailable = false;

if ($course === null) {
    http_response_code(404);
    $unavailable = true;
} elseif (!userCanAccessCourse($pdo, $course, $user)) {
    http_response_code(403);
    $course = null;
    $unavailable = true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $course !== null) {
    $redirectUrl = 'course.php?id=' . (int)$course['id'];

    if ($role !== 'teacher') {
        flashSet('error', 'Solo el maestro del curso puede gestionar la asistencia y la participación.');
        header('Location: ' . $redirectUrl);
        exit;
    }

    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        flashSet('error', 'Sesión de formulario inválida. Recarga la página e inténtalo de nuevo.');
    } elseif ($action === 'open_session') {
        $result = openAttendanceSession($pdo, (int)$course['id'], (int)$user['id']);
        if ($result['ok']) {
            flashSet('success', 'Sesión de asistencia abierta. Proyecta el código QR o comparte el PIN con tus alumnos.');
        } else {
            flashSet('error', (string)$result['error']);
        }
    } elseif ($action === 'close_session') {
        $result = closeAttendanceSession($pdo, (int)($_POST['session_id'] ?? 0), (int)$user['id']);
        if ($result['ok']) {
            flashSet('success', 'Sesión cerrada. Las faltas quedaron registradas; los alumnos tienen 10 minutos para registrar retardo por QR o PIN.');
        } else {
            flashSet('error', (string)$result['error']);
        }
    } elseif ($action === 'mark') {
        $status = (string)($_POST['status'] ?? '');
        $result = setAttendanceStatus(
            $pdo,
            (int)($_POST['session_id'] ?? 0),
            (int)($_POST['student_id'] ?? 0),
            $status,
            (int)$user['id']
        );
        if ($result['ok']) {
            $labels = attendanceStatuses();
            flashSet('success', 'Asistencia actualizada a "' . $labels[$status] . '".');
        } else {
            flashSet('error', (string)$result['error']);
        }
    } elseif ($action === 'participation') {
        $delta = (int)($_POST['delta'] ?? 0);
        $studentId = (int)($_POST['student_id'] ?? 0);
        $result = changeParticipationPoints($pdo, (int)$course['id'], $studentId, (int)$user['id'], $delta);
        if ($result['ok']) {
            flashSet('success', 'Participación actualizada (' . ($delta > 0 ? '+1' : '-1') . '). Total del alumno: ' . (int)$result['points'] . ' punto(s).');
        } else {
            flashSet('error', (string)$result['error']);
        }
    } else {
        flashSet('error', 'Acción no reconocida.');
    }

    header('Location: ' . $redirectUrl);
    exit;
}

$flash = flashTake();

$students = ($course !== null && $role === 'teacher')
    ? listCourseStudents($pdo, (int)$course['id'])
    : [];
$enrollment = ($course !== null && $role === 'student')
    ? getStudentEnrollment($pdo, (int)$course['id'], (int)$user['id'])
    : null;

$openSession = ($course !== null && $role === 'teacher')
    ? getOpenAttendanceSession($pdo, (int)$course['id'])
    : null;
$sessionAttendance = $openSession !== null ? listSessionAttendance($pdo, (int)$openSession['id']) : [];
$summaries = ($course !== null && $role === 'teacher')
    ? listCourseAttendanceSummaries($pdo, (int)$course['id'])
    : [];
$participationPoints = ($course !== null && $role === 'teacher')
    ? getCourseParticipationTotals($pdo, (int)$course['id'])
    : [];
$myMetrics = ($course !== null && $role === 'student')
    ? reportStudentMetrics($pdo, (int)$course['id'], (int)$user['id'])
    : null;
$myHistory = ($course !== null && $role === 'student')
    ? reportStudentSessionHistory($pdo, (int)$course['id'], (int)$user['id'])
    : [];
$attendanceUrl = '';
if ($openSession !== null) {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[A-Za-z0-9.\-]+(:[0-9]{1,5})?$/', $host)) {
        $host = 'localhost';
    }
    $basePath = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/course.php'))), '/');
    $attendanceUrl = $scheme . '://' . $host . $basePath . '/attendance.php?token=' . rawurlencode((string)$openSession['qr_token']);
}
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>SGAP - Detalle del curso</title>
  <link rel="stylesheet" href="css/styles.css">
</head>
<body>
  <?php renderTopbar($role, $brandLabel, $dashboardUrl); ?>

  <main class="content-wrapper">
    <section class="panel">
      <p><a class="link-gold" href="<?= htmlspecialchars($dashboardUrl, ENT_QUOTES, 'UTF-8') ?>">&larr; Volver al directorio</a></p>

      <?php if ($flash !== null): ?>
        <div class="alert alert-<?= $flash['type'] === 'success' ? 'success' : 'error' ?>">
          <?= htmlspecialchars($flash['message'], ENT_QUOTES, 'UTF-8') ?>
        </div>
      <?php endif; ?>

      <?php if ($course === null): ?>
        <h1>Curso no disponible</h1>
        <p>El curso solicitado no existe o no tienes acceso a él.</p>
      <?php else: ?>
        <h1><?= htmlspecialchars((string)$course['subject_name'], ENT_QUOTES, 'UTF-8') ?></h1>

        <div class="card">
          <h2>Datos del curso</h2>
          <dl class="detail-list">
            <dt>Código de grupo</dt>
            <dd><?= htmlspecialchars((string)$course['group_code'], ENT_QUOTES, 'UTF-8') ?></dd>

            <dt>Periodo lectivo</dt>
            <dd><?= htmlspecialchars((string)$course['term'], ENT_QUOTES, 'UTF-8') ?></dd>

            <dt>Maestro</dt>
            <dd><?= htmlspecialchars((string)$course['teacher_name'], ENT_QUOTES, 'UTF-8') ?>
              (<?= htmlspecialchars((string)$course['teacher_email'], ENT_QUOTES, 'UTF-8') ?>)</dd>

            <?php if ($role === 'teacher'): ?>
              <dt>Clave de inscripción</dt>
              <dd><strong><?= htmlspecialchars((string)$course['join_code'], ENT_QUOTES, 'UTF-8') ?></strong></dd>
            <?php endif; ?>

            <?php if ($enrollment !== null): ?>
              <dt>Inscrito desde</dt>
              <dd><?= htmlspecialchars((string)$enrollment['enrolled_at'], ENT_QUOTES, 'UTF-8') ?></dd>
            <?php endif; ?>
          </dl>
        </div>

        <?php if ($role === 'student'): ?>
          <div class="card">
            <h2>Mi asistencia y participación</h2>
            <?php if ($myMetrics === null): ?>
              <p>No hay métricas disponibles para este curso.</p>
            <?php else: ?>
              <dl class="detail-list">
                <dt>Porcentaje de asistencia</dt>
                <dd><?= number_format((float)$myMetrics['porcentaje_asistencia'], 1) ?> %</dd>

                <dt>Asistencias</dt>
                <dd><?= (int)$myMetrics['asistencias'] ?></dd>

                <dt>Faltas efectivas</dt>
                <dd><?= (int)$myMetrics['faltas_efectivas'] ?></dd>

                <dt>Retardos brutos</dt>
                <dd><?= (int)$myMetrics['retardos'] ?></dd>

                <dt>Puntos de participación</dt>
                <dd><?= (int)$myMetrics['puntos_participacion'] ?></dd>
              </dl>
              <p class="muted-note">Sesiones consideradas: <?= (int)$myMetrics['sesiones_consideradas'] ?> · Cada 3 retardos equivalen a 1 falta.</p>
            <?php endif; ?>
            <p>Registra tu asistencia escaneando el código QR que proyecta tu maestro o escribiendo el PIN de 4 dígitos de la sesión.</p>
            <p><a class="btn-gold btn-link" href="attendance.php?course=<?= (int)$course['id'] ?>">Registrar mi asistencia</a></p>
          </div>

          <div class="card">
            <h2>Desglose de sesiones</h2>
            <?php if (count($myHistory) === 0): ?>
              <p>Tu maestro todavía no ha abierto sesiones de asistencia en este curso.</p>
            <?php else: ?>
              <?php $statusLabels = attendanceStatuses(); ?>
              <div class="table-scroll">
                <table class="data-table data-table--narrow">
                  <thead>
                    <tr>
                      <th>Fecha y hora de la sesión</th>
                      <th>Estado registrado</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($myHistory as $entry): ?>
                      <?php $entryStatus = $entry['status'] === null ? '' : (string)$entry['status']; ?>
                      <tr>
                        <td><?= htmlspecialchars((string)$entry['session_datetime'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td>
                          <?php if ($entryStatus === ''): ?>
                            <span class="status-pill is-none">Sin registro</span>
                          <?php else: ?>
                            <span class="status-pill is-<?= htmlspecialchars($entryStatus, ENT_QUOTES, 'UTF-8') ?>">
                              <?= htmlspecialchars($statusLabels[$entryStatus] ?? $entryStatus, ENT_QUOTES, 'UTF-8') ?>
                            </span>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <?php if ($role === 'teacher'): ?>
          <div class="card">
            <h2>Reportes</h2>
            <p>Consulta las métricas de asistencia y participación de este grupo o descarga el resumen en Excel.</p>
            <div class="button-row">
              <a class="btn-gold btn-link" href="reports.php?course_id=<?= (int)$course['id'] ?>">Ver estadísticas del grupo</a>
              <a class="btn-outline btn-link" href="export_excel.php?course_id=<?= (int)$course['id'] ?>">Exportar Excel (.xlsx)</a>
            </div>
          </div>

          <div class="card">
            <h2>Sesión de asistencia</h2>

            <?php if ($openSession === null): ?>
              <p>No hay una sesión de asistencia abierta. Al abrirla se genera un PIN de 4 dígitos y un código QR para registrar la asistencia de hoy.</p>
              <form method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="open_session">
                <button type="submit" class="btn-gold">Abrir sesión de asistencia</button>
              </form>
            <?php else: ?>
              <div class="session-live">
                <p class="status-pill is-open">Sesión activa desde <?= htmlspecialchars((string)$openSession['session_datetime'], ENT_QUOTES, 'UTF-8') ?></p>

                <div class="session-codes">
                  <div class="pin-block">
                    <span class="field-label">PIN de la sesión</span>
                    <span class="pin-display"><?= htmlspecialchars((string)$openSession['pin_code'], ENT_QUOTES, 'UTF-8') ?></span>
                  </div>

                  <div class="qr-box">
                    <span class="field-label">Código QR</span>
                    <div id="qr-code" data-url="<?= htmlspecialchars($attendanceUrl, ENT_QUOTES, 'UTF-8') ?>"></div>
                    <p class="qr-fallback">Enlace de registro: <span class="token-text"><?= htmlspecialchars($attendanceUrl, ENT_QUOTES, 'UTF-8') ?></span></p>
                  </div>
                </div>

                <form method="post" class="session-close-form">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                  <input type="hidden" name="action" value="close_session">
                  <input type="hidden" name="session_id" value="<?= (int)$openSession['id'] ?>">
                  <button type="submit" class="btn-outline">Cerrar sesión de asistencia</button>
                </form>
              </div>
            <?php endif; ?>
          </div>

          <div class="card">
            <h2>Lista nominal (<?= count($students) ?>)</h2>
            <?php if (count($students) === 0): ?>
              <p>Ningún alumno se ha inscrito todavía. Comparte la clave de inscripción del curso.</p>
            <?php else: ?>
              <?php if ($openSession === null): ?>
                <p>No hay una sesión de asistencia abierta: puedes ajustar los puntos de participación. Abre una sesión para marcar la asistencia del día.</p>
              <?php endif; ?>
              <div class="table-scroll">
                <table class="data-table data-table--nominal data-table--cards">
                  <thead>
                    <tr>
                      <th>Nombre</th>
                      <th>Matrícula</th>
                      <th>Asistencia</th>
                      <th>Participación</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($students as $student): ?>
                      <?php
                        $studentId = (int)$student['id'];
                        $currentStatus = $sessionAttendance[$studentId] ?? '';
                        $studentPoints = $participationPoints[$studentId] ?? 0;
                      ?>
                      <tr>
                        <td data-label="Nombre"><?= htmlspecialchars((string)$student['full_name'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td data-label="Matrícula"><?= htmlspecialchars((string)$student['enrollment_code'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td data-label="Asistencia">
                          <?php if ($openSession === null): ?>
                            <span class="muted-note">Sin sesión activa</span>
                          <?php else: ?>
                            <form method="post" class="attendance-actions">
                              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                              <input type="hidden" name="action" value="mark">
                              <input type="hidden" name="session_id" value="<?= (int)$openSession['id'] ?>">
                              <input type="hidden" name="student_id" value="<?= $studentId ?>">
                              <button type="submit" name="status" value="present" class="btn-status<?= $currentStatus === 'present' ? ' is-active' : '' ?>">Presente</button>
                              <button type="submit" name="status" value="absent" class="btn-status<?= $currentStatus === 'absent' ? ' is-active' : '' ?>">Falta</button>
                              <button type="submit" name="status" value="late" class="btn-status<?= $currentStatus === 'late' ? ' is-active' : '' ?>">Retardo</button>
                            </form>
                          <?php endif; ?>
                        </td>
                        <td data-label="Participación">
                          <div class="points-cell">
                            <span class="points-display"><?= $studentPoints ?></span>
                            <form method="post" class="attendance-actions">
                              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                              <input type="hidden" name="action" value="participation">
                              <input type="hidden" name="student_id" value="<?= $studentId ?>">
                              <button type="submit" name="delta" value="1" class="btn-status" title="Sumar 1 punto de participación">+1</button>
                              <button type="submit" name="delta" value="-1" class="btn-status" title="Restar 1 punto de participación"<?= $studentPoints <= 0 ? ' disabled' : '' ?>>-1</button>
                            </form>
                          </div>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </div>

          <div class="card">
            <h2>Resumen de asistencia</h2>
            <p>Cada 3 retardos equivalen a una falta: <strong>faltas efectivas = faltas + (retardos ÷ 3)</strong>. El conteo bruto de retardos se conserva sin alterarlo.</p>
            <?php if (count($summaries) === 0): ?>
              <p>Todavía no hay alumnos inscritos en este curso.</p>
            <?php else: ?>
              <div class="table-scroll">
                <table class="data-table data-table--cards">
                  <thead>
                    <tr>
                      <th>Nombre</th>
                      <th>Matrícula</th>
                      <th>Faltas</th>
                      <th>Retardos</th>
                      <th>Faltas efectivas</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($summaries as $summary): ?>
                      <tr>
                        <td data-label="Nombre"><?= htmlspecialchars($summary['full_name'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td data-label="Matrícula"><?= htmlspecialchars($summary['enrollment_code'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td data-label="Faltas"><?= (int)$summary['faltas_manuales'] ?></td>
                        <td data-label="Retardos"><?= (int)$summary['retardos_brutos'] ?></td>
                        <td data-label="Faltas efectivas"><strong><?= (int)$summary['faltas_efectivas'] ?></strong></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </section>
  </main>

  <?php if ($openSession !== null && $attendanceUrl !== ''): ?>
    <script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.js"></script>
    <script>
      (function () {
        var box = document.getElementById('qr-code');
        if (!box || typeof qrcode === 'undefined') { return; }
        var url = box.getAttribute('data-url');
        if (!url) { return; }
        try {
          var qr = qrcode(0, 'M');
          qr.addData(url);
          qr.make();
          box.innerHTML = qr.createImgTag(6, 8);
          var img = box.querySelector('img');
          if (img) { img.alt = 'Código QR para registrar asistencia'; }
        } catch (error) {
          box.textContent = 'No se pudo dibujar el QR. Comparte el enlace de registro.';
        }
      }());
    </script>
  <?php endif; ?>
</body>
</html>
