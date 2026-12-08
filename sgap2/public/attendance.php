<?php
declare(strict_types=1);

$config = require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/courses.php';
require __DIR__ . '/../src/attendance.php';

$user = requireAuth('student');

$pdo = getDbConnection($config);
initDatabase($pdo, $config['schema_path']);

$courseId = filter_input(INPUT_GET, 'course', FILTER_VALIDATE_INT);
$contextCourse = null;
if ($courseId !== null && $courseId !== false && $courseId > 0) {
    $foundCourse = findCourse($pdo, (int)$courseId);
    if ($foundCourse !== null && getStudentEnrollment($pdo, (int)$foundCourse['id'], (int)$user['id']) !== null) {
        $contextCourse = $foundCourse;
    }
}

$selfUrl = 'attendance.php' . ($contextCourse !== null ? '?course=' . (int)$contextCourse['id'] : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        flashSet('error', 'Sesión de formulario inválida. Recarga la página e inténtalo de nuevo.');
    } elseif ($action === 'token') {
        $result = recordAttendanceByToken($pdo, (int)$user['id'], (string)($_POST['token'] ?? ''));
        flashSet($result['ok'] ? 'success' : 'error', $result['ok'] ? (string)$result['message'] : (string)$result['error']);
    } elseif ($action === 'pin') {
        $result = recordAttendanceByPin($pdo, (int)$user['id'], (string)($_POST['pin'] ?? ''));
        flashSet($result['ok'] ? 'success' : 'error', $result['ok'] ? (string)$result['message'] : (string)$result['error']);
    } else {
        flashSet('error', 'Acción no reconocida.');
    }

    header('Location: ' . $selfUrl);
    exit;
}

$flash = flashTake();

$urlToken = '';
$rawToken = (string)($_GET['token'] ?? '');
if ($rawToken !== '' && preg_match('/^[a-f0-9]{32}$/i', $rawToken)) {
    $urlToken = strtolower($rawToken);
}
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>SGAP - Registrar asistencia</title>
  <link rel="stylesheet" href="css/styles.css">
</head>
<body>
  <?php renderTopbar('student', 'SGAP · Estudiante', 'attendance.php'); ?>

  <main class="content-wrapper">
    <section class="panel">
      <h1>Registrar asistencia</h1>
      <?php if ($contextCourse !== null): ?>
        <p>Curso: <strong><?= htmlspecialchars((string)$contextCourse['subject_name'], ENT_QUOTES, 'UTF-8') ?></strong>
          (<?= htmlspecialchars((string)$contextCourse['group_code'], ENT_QUOTES, 'UTF-8') ?>)
          · <a class="link-gold" href="course.php?id=<?= (int)$contextCourse['id'] ?>">Ver detalle del curso</a></p>
      <?php else: ?>
        <p>Escanea el código QR que proyecta tu maestro o escribe el PIN de 4 dígitos de la sesión activa.</p>
      <?php endif; ?>

      <?php if ($flash !== null): ?>
        <div class="alert alert-<?= $flash['type'] === 'success' ? 'success' : 'error' ?>">
          <?= htmlspecialchars($flash['message'], ENT_QUOTES, 'UTF-8') ?>
        </div>
      <?php endif; ?>

      <?php if ($urlToken !== ''): ?>
        <div class="card">
          <h2>Asistencia por código QR</h2>
          <p>Detectamos un código de sesión en el enlace. Confirma tu registro para enviar la asistencia.</p>
          <form method="post" id="token-auto-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="token">
            <input type="hidden" name="token" value="<?= htmlspecialchars($urlToken, ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit" class="btn-gold">Confirmar asistencia</button>
          </form>
        </div>
        <script>
          (function () {
            var form = document.getElementById('token-auto-form');
            if (form) { form.submit(); }
          }());
        </script>
      <?php endif; ?>

      <div class="card">
        <h2>Escanear el código QR</h2>
        <p>Usa la cámara del navegador. No necesitas instalar ninguna aplicación.</p>
        <div id="qr-reader" class="qr-reader"></div>
        <p id="qr-status" class="muted-note">Pulsa "Activar cámara" y apunta al código QR de la sesión.</p>
        <div class="button-row">
          <button type="button" id="qr-start" class="btn-gold">Activar cámara</button>
          <button type="button" id="qr-stop" class="btn-outline hidden">Detener cámara</button>
        </div>
        <form method="post" id="qr-form">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="action" value="token">
          <input type="hidden" name="token" value="">
        </form>
      </div>

      <div class="card">
        <h2>Ingresar el PIN</h2>
        <form method="post" class="form-grid" novalidate>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="action" value="pin">

          <div class="form-group">
            <label for="pin">PIN de 4 dígitos</label>
            <input id="pin" name="pin" type="text" inputmode="numeric" pattern="[0-9]{4}" maxlength="4"
                   autocomplete="one-time-code" placeholder="0000" required>
            <small>El PIN sirve durante la sesión y hasta 10 minutos después del cierre para registrar retardo.</small>
          </div>

          <button type="submit" class="btn-gold">Registrar asistencia</button>
        </form>
      </div>
    </section>
  </main>

  <script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
  <script>
    (function () {
      var startBtn = document.getElementById('qr-start');
      var stopBtn = document.getElementById('qr-stop');
      var status = document.getElementById('qr-status');
      var form = document.getElementById('qr-form');
      if (!startBtn || !stopBtn || !status || !form) { return; }

      var scanner = null;

      function extractToken(text) {
        var raw = String(text || '');
        try {
          var parsed = new URL(raw, window.location.href);
          var fromQuery = parsed.searchParams.get('token');
          if (fromQuery && /^[a-f0-9]{32}$/i.test(fromQuery)) { return fromQuery.toLowerCase(); }
        } catch (error) {
          // El texto escaneado no es una URL; se intenta con el token en crudo.
        }
        var match = raw.match(/[a-f0-9]{32}/i);
        return match ? match[0].toLowerCase() : '';
      }

      function submitToken(token) {
        form.querySelector('input[name="token"]').value = token;
        form.submit();
      }

      startBtn.addEventListener('click', function () {
        if (typeof Html5Qrcode === 'undefined') {
          status.textContent = 'No se pudo cargar el lector de QR. Recarga la página o usa el PIN.';
          return;
        }

        if (scanner === null) {
          scanner = new Html5Qrcode('qr-reader');
        }

        scanner.start(
          { facingMode: 'environment' },
          { fps: 10, qrbox: 240 },
          function (decodedText) {
            var token = extractToken(decodedText);
            if (token === '') {
              status.textContent = 'El código escaneado no es un QR de asistencia SGAP.';
              return;
            }
            status.textContent = 'Código detectado. Registrando asistencia...';
            scanner.stop().catch(function () { return null; }).then(function () {
              submitToken(token);
            });
          },
          function () { /* errores de lectura por fotograma: se ignoran */ }
        ).then(function () {
          status.textContent = 'Apunta la cámara al código QR de la sesión.';
          startBtn.classList.add('hidden');
          stopBtn.classList.remove('hidden');
        }).catch(function () {
          status.textContent = 'No se pudo abrir la cámara. Revisa los permisos del navegador o usa el PIN.';
        });
      });

      stopBtn.addEventListener('click', function () {
        if (scanner === null) { return; }
        scanner.stop().then(function () {
          status.textContent = 'Cámara detenida. Puedes usar el PIN como alternativa.';
          startBtn.classList.remove('hidden');
          stopBtn.classList.add('hidden');
        }).catch(function () {
          status.textContent = 'No se pudo detener la cámara.';
        });
      });
    }());
  </script>
</body>
</html>
