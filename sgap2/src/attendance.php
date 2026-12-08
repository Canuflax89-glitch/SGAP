<?php
declare(strict_types=1);

// SGAP-005 — Registro de asistencia por QR, PIN y lista manual.
// Módulo 3 del documento de requerimientos del cliente:
// apertura/cierre de sesión de clase, QR + PIN de 4 dígitos,
// registro autónomo del alumno y lista nominal con regla de retardos.

function attendanceStatuses(): array
{
    return [
        'present' => 'Presente',
        'absent' => 'Falta',
        'late' => 'Retardo',
    ];
}

function flashSet(string $type, string $message): void
{
    $_SESSION['attendance_flash'] = ['type' => $type, 'message' => $message];
}

function flashTake(): ?array
{
    $flash = $_SESSION['attendance_flash'] ?? null;
    unset($_SESSION['attendance_flash']);

    if (!is_array($flash) || !isset($flash['type'], $flash['message'])) {
        return null;
    }

    return ['type' => (string)$flash['type'], 'message' => (string)$flash['message']];
}

function getOpenAttendanceSession(PDO $pdo, int $courseId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT id, course_id, session_datetime, qr_token, pin_code, is_open, closed_at, created_at
         FROM attendance_sessions
         WHERE course_id = :course_id AND is_open = 1
         ORDER BY id DESC
         LIMIT 1'
    );
    $stmt->execute([':course_id' => $courseId]);
    $session = $stmt->fetch();

    return $session ?: null;
}

function findAttendanceSession(PDO $pdo, int $sessionId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT s.id, s.course_id, s.session_datetime, s.qr_token, s.pin_code, s.is_open, s.closed_at, s.created_at,
                c.teacher_id, c.subject_name, c.group_code
         FROM attendance_sessions s
         JOIN courses c ON c.id = s.course_id
         WHERE s.id = :id
         LIMIT 1'
    );
    $stmt->execute([':id' => $sessionId]);
    $session = $stmt->fetch();

    return $session ?: null;
}

function openAttendanceSession(PDO $pdo, int $courseId, int $teacherId): array
{
    $owner = $pdo->prepare('SELECT id FROM courses WHERE id = :id AND teacher_id = :teacher_id LIMIT 1');
    $owner->execute([':id' => $courseId, ':teacher_id' => $teacherId]);
    if ($owner->fetchColumn() === false) {
        return ['ok' => false, 'error' => 'El curso no existe o no pertenece a tu cuenta.'];
    }

    if (getOpenAttendanceSession($pdo, $courseId) !== null) {
        return ['ok' => false, 'error' => 'Ya hay una sesión de asistencia abierta para este curso. Ciérrala antes de abrir otra.'];
    }

    $pinCode = '';
    $qrToken = '';
    $sessionDatetime = date('Y-m-d H:i:s');
    $maxAttempts = 10;

    for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
        // PIN de exactamente 4 dígitos, con ceros a la izquierda conservados como string.
        $pinCode = str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $qrToken = bin2hex(random_bytes(16));

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO attendance_sessions (course_id, session_datetime, qr_token, pin_code, is_open)
                 VALUES (:course_id, :session_datetime, :qr_token, :pin_code, 1)'
            );
            $stmt->execute([
                ':course_id' => $courseId,
                ':session_datetime' => $sessionDatetime,
                ':qr_token' => $qrToken,
                ':pin_code' => $pinCode,
            ]);

            return [
                'ok' => true,
                'session' => [
                    'id' => (int)$pdo->lastInsertId(),
                    'course_id' => $courseId,
                    'session_datetime' => $sessionDatetime,
                    'qr_token' => $qrToken,
                    'pin_code' => $pinCode,
                    'is_open' => 1,
                ],
            ];
        } catch (PDOException $e) {
            $message = $e->getMessage();

            // El índice único parcial garantiza una sola sesión abierta por curso.
            if (str_contains($message, 'attendance_sessions.course_id')
                || str_contains($message, 'attendance_sessions_one_open')) {
                return ['ok' => false, 'error' => 'Ya hay una sesión de asistencia abierta para este curso. Ciérrala antes de abrir otra.'];
            }

            // Colisión de token QR: se reintenta con otro token (el PIN sí puede repetirse).
            if (str_contains($message, 'UNIQUE')) {
                continue;
            }

            return ['ok' => false, 'error' => 'No se pudo abrir la sesión de asistencia.'];
        }
    }

    return ['ok' => false, 'error' => 'No se pudo generar un token de sesión único. Inténtalo de nuevo.'];
}

function closeAttendanceSession(PDO $pdo, int $sessionId, int $teacherId): array
{
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'SELECT s.id, s.is_open, s.course_id
         FROM attendance_sessions s
         JOIN courses c ON c.id = s.course_id
         WHERE s.id = :id AND c.teacher_id = :teacher_id
         LIMIT 1'
    );
    $stmt->execute([':id' => $sessionId, ':teacher_id' => $teacherId]);
    $session = $stmt->fetch();

    if (!$session) {
        $pdo->rollBack();
        return ['ok' => false, 'error' => 'La sesión de asistencia no existe o no pertenece a tus cursos.'];
    }

    if ((int)$session['is_open'] !== 1) {
        $pdo->rollBack();
        return ['ok' => false, 'error' => 'La sesión de asistencia ya estaba cerrada.'];
    }

    $update = $pdo->prepare("UPDATE attendance_sessions SET is_open = 0, closed_at = datetime('now') WHERE id = :id");
    $update->execute([':id' => (int)$session['id']]);

    $absences = $pdo->prepare(
        "INSERT INTO attendance_records (session_id, student_id, status)
         SELECT :session_id, e.student_id, 'absent'
         FROM enrollments e
         WHERE e.course_id = :course_id
           AND NOT EXISTS (
               SELECT 1 FROM attendance_records ar
               WHERE ar.session_id = :session_id_check AND ar.student_id = e.student_id
           )"
    );
    $absences->execute([
        ':session_id' => (int)$session['id'],
        ':course_id' => (int)$session['course_id'],
        ':session_id_check' => (int)$session['id'],
    ]);

    $pdo->commit();
    return ['ok' => true];
}

function setAttendanceStatus(PDO $pdo, int $sessionId, int $studentId, string $status, int $teacherId): array
{
    if (!array_key_exists($status, attendanceStatuses())) {
        return ['ok' => false, 'error' => 'El estado de asistencia no es válido.'];
    }

    $stmt = $pdo->prepare(
        'SELECT s.id, s.is_open, s.course_id
         FROM attendance_sessions s
         JOIN courses c ON c.id = s.course_id
         WHERE s.id = :id AND c.teacher_id = :teacher_id
         LIMIT 1'
    );
    $stmt->execute([':id' => $sessionId, ':teacher_id' => $teacherId]);
    $session = $stmt->fetch();

    if (!$session) {
        return ['ok' => false, 'error' => 'La sesión de asistencia no existe o no pertenece a tus cursos.'];
    }

    if ((int)$session['is_open'] !== 1) {
        return ['ok' => false, 'error' => 'La sesión está cerrada: ya no admite cambios de asistencia.'];
    }

    $enrolled = $pdo->prepare('SELECT COUNT(*) FROM enrollments WHERE course_id = :course_id AND student_id = :student_id');
    $enrolled->execute([':course_id' => (int)$session['course_id'], ':student_id' => $studentId]);
    if ((int)$enrolled->fetchColumn() === 0) {
        return ['ok' => false, 'error' => 'El alumno no está inscrito en este curso.'];
    }

    $existing = $pdo->prepare('SELECT id FROM attendance_records WHERE session_id = :session_id AND student_id = :student_id LIMIT 1');
    $existing->execute([':session_id' => (int)$session['id'], ':student_id' => $studentId]);
    $recordId = $existing->fetchColumn();

    if ($recordId !== false) {
        $update = $pdo->prepare("UPDATE attendance_records SET status = :status, recorded_at = datetime('now') WHERE id = :id");
        $update->execute([':status' => $status, ':id' => (int)$recordId]);
    } else {
        $insert = $pdo->prepare(
            'INSERT INTO attendance_records (session_id, student_id, status)
             VALUES (:session_id, :student_id, :status)'
        );
        $insert->execute([
            ':session_id' => (int)$session['id'],
            ':student_id' => $studentId,
            ':status' => $status,
        ]);
    }

    return ['ok' => true];
}

function listSessionAttendance(PDO $pdo, int $sessionId): array
{
    $stmt = $pdo->prepare('SELECT student_id, status FROM attendance_records WHERE session_id = :session_id');
    $stmt->execute([':session_id' => $sessionId]);

    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int)$row['student_id']] = (string)$row['status'];
    }

    return $map;
}

function recordAttendanceByToken(PDO $pdo, int $studentId, string $token): array
{
    $cleanToken = strtolower(trim($token));
    if ($cleanToken === '' || !preg_match('/^[a-f0-9]{32}$/', $cleanToken)) {
        return ['ok' => false, 'error' => 'El código QR no es válido. Vuelve a escanearlo.'];
    }

    $stmt = $pdo->prepare(
        'SELECT s.id, s.course_id, s.is_open, s.closed_at, c.subject_name, c.group_code
         FROM attendance_sessions s
         JOIN courses c ON c.id = s.course_id
         WHERE s.qr_token = :token
         LIMIT 1'
    );
    $stmt->execute([':token' => $cleanToken]);
    $session = $stmt->fetch();

    if (!$session) {
        return ['ok' => false, 'error' => 'El código QR no corresponde a ninguna sesión de asistencia.'];
    }

    return saveStudentAttendance($pdo, $session, $studentId);
}

function recordAttendanceByPin(PDO $pdo, int $studentId, string $pin): array
{
    $cleanPin = trim($pin);
    if (!preg_match('/^[0-9]{4}$/', $cleanPin)) {
        return ['ok' => false, 'error' => 'El PIN debe tener exactamente 4 dígitos.'];
    }

    // Sesiones abiertas y sesiones cerradas dentro del plazo de retardo.
    $stmt = $pdo->prepare(
        "SELECT s.id, s.course_id, s.is_open, s.closed_at, c.subject_name, c.group_code
         FROM attendance_sessions s
         JOIN courses c ON c.id = s.course_id
         JOIN enrollments e ON e.course_id = s.course_id AND e.student_id = :student_id
         WHERE s.pin_code = :pin
           AND (
               s.is_open = 1
               OR (s.closed_at IS NOT NULL AND datetime('now') <= datetime(s.closed_at, '+10 minutes'))
           )
         ORDER BY s.id DESC"
    );
    $stmt->execute([':pin' => $cleanPin, ':student_id' => $studentId]);
    $sessions = $stmt->fetchAll();

    if (count($sessions) === 0) {
        $closed = $pdo->prepare(
            'SELECT COUNT(*)
             FROM attendance_sessions s
             JOIN enrollments e ON e.course_id = s.course_id AND e.student_id = :student_id
             WHERE s.pin_code = :pin AND s.is_open = 0'
        );
        $closed->execute([':pin' => $cleanPin, ':student_id' => $studentId]);
        if ((int)$closed->fetchColumn() > 0) {
            return ['ok' => false, 'error' => 'El plazo de 10 minutos para registrar retardo ya terminó.'];
        }

        return ['ok' => false, 'error' => 'PIN incorrecto o no hay una sesión de asistencia abierta en tus cursos.'];
    }

    if (count($sessions) > 1) {
        return ['ok' => false, 'error' => 'Ese PIN coincide con más de una sesión vigente. Usa el código QR.'];
    }

    return saveStudentAttendance($pdo, $sessions[0], $studentId);
}

function saveStudentAttendance(PDO $pdo, array $session, int $studentId): array
{
    $courseLabel = (string)$session['subject_name'] . ' (' . (string)$session['group_code'] . ')';

    $isOpen = (int)$session['is_open'] === 1;
    if (!$isOpen) {
        if (empty($session['closed_at'])) {
            return ['ok' => false, 'error' => 'La sesión de asistencia ya fue cerrada y no admite registros.'];
        }

        $withinLateWindow = $pdo->prepare(
            "SELECT CASE WHEN datetime('now') <= datetime(:closed_at, '+10 minutes') THEN 1 ELSE 0 END"
        );
        $withinLateWindow->execute([':closed_at' => (string)$session['closed_at']]);
        if ((int)$withinLateWindow->fetchColumn() !== 1) {
            return ['ok' => false, 'error' => 'El plazo de 10 minutos para registrar retardo ya terminó.'];
        }
    }

    $enrolled = $pdo->prepare('SELECT COUNT(*) FROM enrollments WHERE course_id = :course_id AND student_id = :student_id');
    $enrolled->execute([':course_id' => (int)$session['course_id'], ':student_id' => $studentId]);
    if ((int)$enrolled->fetchColumn() === 0) {
        return ['ok' => false, 'error' => 'No estás inscrito en el curso de esta sesión.'];
    }

    $existing = $pdo->prepare(
        'SELECT id, status FROM attendance_records WHERE session_id = :session_id AND student_id = :student_id LIMIT 1'
    );
    $existing->execute([':session_id' => (int)$session['id'], ':student_id' => $studentId]);
    $record = $existing->fetch();
    if ($record && (!$isOpen && (string)$record['status'] === 'absent')) {
        $update = $pdo->prepare(
            "UPDATE attendance_records SET status = 'late', recorded_at = datetime('now') WHERE id = :id"
        );
        $update->execute([':id' => (int)$record['id']]);
        return ['ok' => true, 'message' => 'Asistencia registrada como retardo en ' . $courseLabel . '.'];
    }
    if ($record) {
        return ['ok' => false, 'error' => 'Ya registraste tu asistencia en esta sesión.'];
    }

    try {
        $insert = $pdo->prepare(
            "INSERT INTO attendance_records (session_id, student_id, status)
             VALUES (:session_id, :student_id, :status)"
        );
        $insert->execute([
            ':session_id' => (int)$session['id'],
            ':student_id' => $studentId,
            ':status' => $isOpen ? 'present' : 'late',
        ]);
    } catch (PDOException $e) {
        return ['ok' => false, 'error' => 'No se pudo registrar tu asistencia. Inténtalo de nuevo.'];
    }

    return [
        'ok' => true,
        'message' => 'Asistencia registrada ' . ($isOpen ? 'en ' : 'como retardo en ') . $courseLabel . '.',
    ];
}

function listCourseAttendanceSummaries(PDO $pdo, int $courseId): array
{
    $stmt = $pdo->prepare(
        "SELECT u.id, u.full_name, u.enrollment_code,
                COALESCE(SUM(CASE WHEN ar.status = 'absent' THEN 1 ELSE 0 END), 0) AS faltas_manuales,
                COALESCE(SUM(CASE WHEN ar.status = 'late' THEN 1 ELSE 0 END), 0) AS retardos_brutos,
                COALESCE(SUM(CASE WHEN ar.status = 'present' THEN 1 ELSE 0 END), 0) AS presentes
         FROM enrollments e
         JOIN users u ON u.id = e.student_id
         LEFT JOIN attendance_sessions s ON s.course_id = e.course_id
         LEFT JOIN attendance_records ar ON ar.session_id = s.id AND ar.student_id = u.id
         WHERE e.course_id = :course_id
         GROUP BY u.id, u.full_name, u.enrollment_code
         ORDER BY u.full_name ASC"
    );
    $stmt->execute([':course_id' => $courseId]);

    $summaries = [];
    foreach ($stmt->fetchAll() as $row) {
        $faltasManuales = (int)$row['faltas_manuales'];
        $retardosBrutos = (int)$row['retardos_brutos'];
        $summaries[] = [
            'id' => (int)$row['id'],
            'full_name' => (string)$row['full_name'],
            'enrollment_code' => (string)$row['enrollment_code'],
            'faltas_manuales' => $faltasManuales,
            'retardos_brutos' => $retardosBrutos,
            'faltas_efectivas' => $faltasManuales + intdiv($retardosBrutos, 3),
            'presentes' => (int)$row['presentes'],
        ];
    }

    return $summaries;
}

function studentAttendanceSummary(PDO $pdo, int $courseId, int $studentId): array
{
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(CASE WHEN ar.status = 'absent' THEN 1 ELSE 0 END), 0) AS faltas_manuales,
                COALESCE(SUM(CASE WHEN ar.status = 'late' THEN 1 ELSE 0 END), 0) AS retardos_brutos
         FROM attendance_sessions s
         LEFT JOIN attendance_records ar ON ar.session_id = s.id AND ar.student_id = :student_id
         WHERE s.course_id = :course_id"
    );
    $stmt->execute([':course_id' => $courseId, ':student_id' => $studentId]);
    $row = $stmt->fetch();

    $faltasManuales = (int)($row['faltas_manuales'] ?? 0);
    $retardosBrutos = (int)($row['retardos_brutos'] ?? 0);

    return [
        'faltas_manuales' => $faltasManuales,
        'retardos_brutos' => $retardosBrutos,
        'faltas_efectivas' => $faltasManuales + intdiv($retardosBrutos, 3),
    ];
}
