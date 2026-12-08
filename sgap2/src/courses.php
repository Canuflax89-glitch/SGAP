<?php
declare(strict_types=1);

// SGAP-004 — Administración e inscripción a cursos.
// Módulo 2 del documento de requerimientos del cliente:
// alta de asignaturas, clave única de inscripción por curso,
// inscripción autónoma del alumno y directorio de clases.

function generateJoinCode(PDO $pdo, int $length = 6): string
{
    // Clave alfanumérica (A-Z, 0-9). Longitud 6 por defecto técnico:
    // el cliente pidió "clave alfanumérica única" sin fijar longitud,
    // confirmar con el cliente si quiere otra longitud.
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    $alphabetLength = strlen($alphabet);
    $maxAttempts = 10;

    for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= $alphabet[random_int(0, $alphabetLength - 1)];
        }

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM courses WHERE join_code = :code');
        $stmt->execute([':code' => $code]);
        if ((int)$stmt->fetchColumn() === 0) {
            return $code;
        }
    }

    throw new RuntimeException('No se pudo generar una clave única de inscripción.');
}

function createCourse(PDO $pdo, int $teacherId, array $input): array
{
    $subjectName = trim((string)($input['subject_name'] ?? ''));
    $groupCode = trim((string)($input['group_code'] ?? ''));
    $term = trim((string)($input['term'] ?? ''));

    if ($subjectName === '' || $groupCode === '' || $term === '') {
        return ['ok' => false, 'error' => 'Rellena el nombre de la materia, el código de grupo y el periodo lectivo.'];
    }

    if (strlen($subjectName) > 120 || strlen($groupCode) > 20 || strlen($term) > 40) {
        return ['ok' => false, 'error' => 'Revisa la longitud de los campos del curso.'];
    }

    try {
        $joinCode = generateJoinCode($pdo);

        $stmt = $pdo->prepare(
            'INSERT INTO courses (teacher_id, subject_name, group_code, term, join_code)
             VALUES (:teacher_id, :subject_name, :group_code, :term, :join_code)'
        );
        $stmt->execute([
            ':teacher_id' => $teacherId,
            ':subject_name' => $subjectName,
            ':group_code' => $groupCode,
            ':term' => $term,
            ':join_code' => $joinCode,
        ]);

        return ['ok' => true, 'course_id' => (int)$pdo->lastInsertId(), 'join_code' => $joinCode];
    } catch (PDOException $e) {
        return ['ok' => false, 'error' => 'No se pudo crear el curso.'];
    } catch (RuntimeException $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function listTeacherCourses(PDO $pdo, int $teacherId): array
{
    $stmt = $pdo->prepare(
        'SELECT c.id, c.subject_name, c.group_code, c.term, c.join_code, c.created_at,
                (SELECT COUNT(*) FROM enrollments e WHERE e.course_id = c.id) AS student_count
         FROM courses c
         WHERE c.teacher_id = :teacher_id
         ORDER BY c.created_at DESC, c.id DESC'
    );
    $stmt->execute([':teacher_id' => $teacherId]);
    return $stmt->fetchAll();
}

function listStudentCourses(PDO $pdo, int $studentId): array
{
    $stmt = $pdo->prepare(
        'SELECT c.id, c.subject_name, c.group_code, c.term, c.join_code,
                u.full_name AS teacher_name, e.enrolled_at
         FROM enrollments e
         JOIN courses c ON c.id = e.course_id
         JOIN users u ON u.id = c.teacher_id
         WHERE e.student_id = :student_id
         ORDER BY e.enrolled_at DESC, c.id DESC'
    );
    $stmt->execute([':student_id' => $studentId]);
    return $stmt->fetchAll();
}

function findCourse(PDO $pdo, int $courseId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT c.id, c.teacher_id, c.subject_name, c.group_code, c.term, c.join_code, c.created_at,
                u.full_name AS teacher_name, u.email AS teacher_email
         FROM courses c
         JOIN users u ON u.id = c.teacher_id
         WHERE c.id = :id
         LIMIT 1'
    );
    $stmt->execute([':id' => $courseId]);
    $course = $stmt->fetch();
    return $course ?: null;
}

function userCanAccessCourse(PDO $pdo, array $course, array $user): bool
{
    $role = (string)($user['role'] ?? '');

    if ($role === 'teacher') {
        return (int)$course['teacher_id'] === (int)$user['id'];
    }

    if ($role === 'student') {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM enrollments WHERE course_id = :course_id AND student_id = :student_id');
        $stmt->execute([':course_id' => (int)$course['id'], ':student_id' => (int)$user['id']]);
        return (int)$stmt->fetchColumn() > 0;
    }

    return false;
}

function listCourseStudents(PDO $pdo, int $courseId): array
{
    $stmt = $pdo->prepare(
        'SELECT u.id, u.full_name, u.enrollment_code, u.email, e.enrolled_at
         FROM enrollments e
         JOIN users u ON u.id = e.student_id
         WHERE e.course_id = :course_id
         ORDER BY u.full_name ASC'
    );
    $stmt->execute([':course_id' => $courseId]);
    return $stmt->fetchAll();
}

function getStudentEnrollment(PDO $pdo, int $courseId, int $studentId): ?array
{
    $stmt = $pdo->prepare('SELECT enrolled_at FROM enrollments WHERE course_id = :course_id AND student_id = :student_id LIMIT 1');
    $stmt->execute([':course_id' => $courseId, ':student_id' => $studentId]);
    $enrollment = $stmt->fetch();
    return $enrollment ?: null;
}

function enrollStudentByCode(PDO $pdo, int $studentId, string $joinCode): array
{
    $code = strtoupper(trim($joinCode));
    if ($code === '') {
        return ['ok' => false, 'error' => 'Ingresa la clave del curso.'];
    }

    $stmt = $pdo->prepare('SELECT id, subject_name, group_code, term FROM courses WHERE join_code = :code LIMIT 1');
    $stmt->execute([':code' => $code]);
    $course = $stmt->fetch();
    if (!$course) {
        return ['ok' => false, 'error' => 'La clave del curso no es válida. Revisa la clave con tu maestro.'];
    }

    $check = $pdo->prepare('SELECT COUNT(*) FROM enrollments WHERE course_id = :course_id AND student_id = :student_id');
    $check->execute([':course_id' => (int)$course['id'], ':student_id' => $studentId]);
    if ((int)$check->fetchColumn() > 0) {
        return ['ok' => false, 'error' => 'Ya estás inscrito en este curso.'];
    }

    try {
        $insert = $pdo->prepare('INSERT INTO enrollments (course_id, student_id) VALUES (:course_id, :student_id)');
        $insert->execute([':course_id' => (int)$course['id'], ':student_id' => $studentId]);
        return ['ok' => true, 'course' => $course];
    } catch (PDOException $e) {
        return ['ok' => false, 'error' => 'No se pudo completar la inscripción.'];
    }
}
