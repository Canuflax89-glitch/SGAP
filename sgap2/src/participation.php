<?php
declare(strict_types=1);

// SGAP-006 — Control de puntos de participación.
// Cada movimiento (+1 / -1) se guarda en `participations`, vinculado al curso,
// al alumno y a la sesión de asistencia activa si existe.
// RB-03: el acumulado nunca puede quedar por debajo de 0.

function teacherOwnsCourse(PDO $pdo, int $courseId, int $teacherId): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM courses WHERE id = :id AND teacher_id = :teacher_id');
    $stmt->execute([':id' => $courseId, ':teacher_id' => $teacherId]);

    return (int)$stmt->fetchColumn() > 0;
}

function isStudentEnrolled(PDO $pdo, int $courseId, int $studentId): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM enrollments WHERE course_id = :course_id AND student_id = :student_id');
    $stmt->execute([':course_id' => $courseId, ':student_id' => $studentId]);

    return (int)$stmt->fetchColumn() > 0;
}

function getActiveAttendanceSessionId(PDO $pdo, int $courseId): ?int
{
    $stmt = $pdo->prepare('SELECT id FROM attendance_sessions WHERE course_id = :course_id AND is_open = 1 ORDER BY id DESC LIMIT 1');
    $stmt->execute([':course_id' => $courseId]);
    $sessionId = $stmt->fetchColumn();

    return $sessionId === false ? null : (int)$sessionId;
}

function getParticipationPoints(PDO $pdo, int $courseId, int $studentId): int
{
    $stmt = $pdo->prepare(
        'SELECT COALESCE(SUM(delta), 0)
         FROM participations
         WHERE course_id = :course_id AND student_id = :student_id'
    );
    $stmt->execute([':course_id' => $courseId, ':student_id' => $studentId]);

    return (int)$stmt->fetchColumn();
}

function getCourseParticipationTotals(PDO $pdo, int $courseId): array
{
    $stmt = $pdo->prepare(
        'SELECT student_id, COALESCE(SUM(delta), 0) AS points
         FROM participations
         WHERE course_id = :course_id
         GROUP BY student_id'
    );
    $stmt->execute([':course_id' => $courseId]);

    $totals = [];
    foreach ($stmt->fetchAll() as $row) {
        $totals[(int)$row['student_id']] = (int)$row['points'];
    }

    return $totals;
}

function getStudentParticipationByCourse(PDO $pdo, int $studentId): array
{
    $stmt = $pdo->prepare(
        'SELECT course_id, COALESCE(SUM(delta), 0) AS points
         FROM participations
         WHERE student_id = :student_id
         GROUP BY course_id'
    );
    $stmt->execute([':student_id' => $studentId]);

    $totals = [];
    foreach ($stmt->fetchAll() as $row) {
        $totals[(int)$row['course_id']] = (int)$row['points'];
    }

    return $totals;
}

function addParticipationPoint(PDO $pdo, int $courseId, int $studentId, int $teacherId): array
{
    return changeParticipationPoints($pdo, $courseId, $studentId, $teacherId, 1);
}

function subtractParticipationPoint(PDO $pdo, int $courseId, int $studentId, int $teacherId): array
{
    return changeParticipationPoints($pdo, $courseId, $studentId, $teacherId, -1);
}

function changeParticipationPoints(PDO $pdo, int $courseId, int $studentId, int $teacherId, int $delta): array
{
    if (!in_array($delta, [1, -1], true)) {
        return ['ok' => false, 'error' => 'El ajuste de participación no es válido.'];
    }

    if (!teacherOwnsCourse($pdo, $courseId, $teacherId)) {
        return ['ok' => false, 'error' => 'El curso no existe o no pertenece a tu cuenta.'];
    }

    if (!isStudentEnrolled($pdo, $courseId, $studentId)) {
        return ['ok' => false, 'error' => 'El alumno no está inscrito en este curso.'];
    }

    $currentPoints = getParticipationPoints($pdo, $courseId, $studentId);
    if ($delta === -1 && $currentPoints < 1) {
        return ['ok' => false, 'error' => 'El acumulado de participación ya está en 0: no se puede restar más.'];
    }

    $sessionId = getActiveAttendanceSessionId($pdo, $courseId);

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO participations (course_id, student_id, session_id, delta)
             VALUES (:course_id, :student_id, :session_id, :delta)'
        );
        $stmt->execute([
            ':course_id' => $courseId,
            ':student_id' => $studentId,
            ':session_id' => $sessionId,
            ':delta' => $delta,
        ]);
    } catch (PDOException $e) {
        // El trigger participations_no_negative también protege el acumulado.
        if (str_contains($e->getMessage(), 'no puede ser negativo')) {
            return ['ok' => false, 'error' => 'El acumulado de participación ya está en 0: no se puede restar más.'];
        }

        return ['ok' => false, 'error' => 'No se pudo actualizar la participación.'];
    }

    return [
        'ok' => true,
        'points' => $currentPoints + $delta,
        'student_id' => $studentId,
        'delta' => $delta,
    ];
}
