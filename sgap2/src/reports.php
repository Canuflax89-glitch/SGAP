<?php
declare(strict_types=1);

// SGAP-007 — Métricas de asistencia y participación por curso y alumno.
// Fuente única de datos para el panel del maestro, el panel del alumno
// y la exportación a Excel, de modo que los tres muestren el mismo valor.

function reportPercentage(int $sessionsConsidered, int $effectiveAbsences): float
{
    if ($sessionsConsidered <= 0) {
        return 0.0;
    }

    $raw = (($sessionsConsidered - $effectiveAbsences) / $sessionsConsidered) * 100;

    return round(max(0, min(100, $raw)), 1);
}

function reportCourseSessionCount(PDO $pdo, int $courseId): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM attendance_sessions WHERE course_id = :course_id');
    $stmt->execute([':course_id' => $courseId]);

    return (int)$stmt->fetchColumn();
}

function reportMetricsQuery(PDO $pdo, int $courseId, ?int $studentId = null): array
{
    $sql = "SELECT u.id AS student_id, u.enrollment_code, u.full_name,
                   COALESCE(SUM(CASE WHEN ar.status IN ('present', 'late') THEN 1 ELSE 0 END), 0) AS asistencias,
                   COALESCE(SUM(CASE WHEN ar.status = 'absent' THEN 1 ELSE 0 END), 0) AS faltas_manuales,
                   COALESCE(SUM(CASE WHEN ar.status = 'late' THEN 1 ELSE 0 END), 0) AS retardos,
                   (SELECT COUNT(*) FROM attendance_sessions s2 WHERE s2.course_id = e.course_id) AS sesiones_consideradas,
                   (SELECT COALESCE(SUM(p.delta), 0) FROM participations p
                     WHERE p.course_id = e.course_id AND p.student_id = u.id) AS puntos_participacion
            FROM enrollments e
            JOIN users u ON u.id = e.student_id
            LEFT JOIN attendance_sessions s ON s.course_id = e.course_id
            LEFT JOIN attendance_records ar ON ar.session_id = s.id AND ar.student_id = u.id
            WHERE e.course_id = :course_id";

    $params = [':course_id' => $courseId];

    if ($studentId !== null) {
        $sql .= ' AND u.id = :student_id';
        $params[':student_id'] = $studentId;
    }

    $sql .= ' GROUP BY u.id, u.enrollment_code, u.full_name, e.course_id
              ORDER BY u.full_name COLLATE NOCASE ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $rows = [];
    foreach ($stmt->fetchAll() as $row) {
        $sessionsConsidered = (int)$row['sesiones_consideradas'];
        $faltasManuales = (int)$row['faltas_manuales'];
        $retardos = (int)$row['retardos'];
        $faltasEfectivas = $faltasManuales + intdiv($retardos, 3);

        $rows[] = [
            'student_id' => (int)$row['student_id'],
            'enrollment_code' => (string)$row['enrollment_code'],
            'full_name' => (string)$row['full_name'],
            'asistencias' => (int)$row['asistencias'],
            'faltas_manuales' => $faltasManuales,
            'retardos' => $retardos,
            'faltas_efectivas' => $faltasEfectivas,
            'sesiones_consideradas' => $sessionsConsidered,
            'porcentaje_asistencia' => reportPercentage($sessionsConsidered, $faltasEfectivas),
            'puntos_participacion' => (int)$row['puntos_participacion'],
        ];
    }

    return $rows;
}

function reportCourseMetrics(PDO $pdo, int $courseId): array
{
    return reportMetricsQuery($pdo, $courseId);
}

function reportStudentMetrics(PDO $pdo, int $courseId, int $studentId): ?array
{
    $rows = reportMetricsQuery($pdo, $courseId, $studentId);

    return $rows[0] ?? null;
}

function reportStudentMetricsByCourse(PDO $pdo, int $studentId): array
{
    $stmt = $pdo->prepare(
        "SELECT c.id AS course_id, c.subject_name, c.group_code, c.term,
                COALESCE(SUM(CASE WHEN ar.status IN ('present', 'late') THEN 1 ELSE 0 END), 0) AS asistencias,
                COALESCE(SUM(CASE WHEN ar.status = 'absent' THEN 1 ELSE 0 END), 0) AS faltas_manuales,
                COALESCE(SUM(CASE WHEN ar.status = 'late' THEN 1 ELSE 0 END), 0) AS retardos,
                (SELECT COUNT(*) FROM attendance_sessions s2 WHERE s2.course_id = c.id) AS sesiones_consideradas,
                (SELECT COALESCE(SUM(p.delta), 0) FROM participations p
                  WHERE p.course_id = c.id AND p.student_id = e.student_id) AS puntos_participacion
         FROM enrollments e
         JOIN courses c ON c.id = e.course_id
         LEFT JOIN attendance_sessions s ON s.course_id = c.id
         LEFT JOIN attendance_records ar ON ar.session_id = s.id AND ar.student_id = e.student_id
         WHERE e.student_id = :student_id
         GROUP BY c.id, c.subject_name, c.group_code, c.term, e.student_id
         ORDER BY c.subject_name COLLATE NOCASE ASC"
    );
    $stmt->execute([':student_id' => $studentId]);

    $metrics = [];
    foreach ($stmt->fetchAll() as $row) {
        $sessionsConsidered = (int)$row['sesiones_consideradas'];
        $faltasManuales = (int)$row['faltas_manuales'];
        $retardos = (int)$row['retardos'];
        $faltasEfectivas = $faltasManuales + intdiv($retardos, 3);

        $metrics[(int)$row['course_id']] = [
            'course_id' => (int)$row['course_id'],
            'subject_name' => (string)$row['subject_name'],
            'group_code' => (string)$row['group_code'],
            'term' => (string)$row['term'],
            'asistencias' => (int)$row['asistencias'],
            'faltas_manuales' => $faltasManuales,
            'retardos' => $retardos,
            'faltas_efectivas' => $faltasEfectivas,
            'sesiones_consideradas' => $sessionsConsidered,
            'porcentaje_asistencia' => reportPercentage($sessionsConsidered, $faltasEfectivas),
            'puntos_participacion' => (int)$row['puntos_participacion'],
        ];
    }

    return $metrics;
}

function reportStudentSessionHistory(PDO $pdo, int $courseId, int $studentId): array
{
    $stmt = $pdo->prepare(
        'SELECT s.id, s.session_datetime, s.is_open, ar.status, ar.recorded_at
         FROM attendance_sessions s
         LEFT JOIN attendance_records ar ON ar.session_id = s.id AND ar.student_id = :student_id
         WHERE s.course_id = :course_id
         ORDER BY s.session_datetime DESC, s.id DESC'
    );
    $stmt->execute([':course_id' => $courseId, ':student_id' => $studentId]);

    return $stmt->fetchAll();
}
