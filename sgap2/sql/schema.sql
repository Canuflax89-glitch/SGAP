PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    full_name TEXT NOT NULL,
    phone TEXT NOT NULL,
    enrollment_code TEXT UNIQUE,
    email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('teacher', 'student')),
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

-- SGAP-001: entidades diferenciadas por rol sobre la misma tabla base,
-- sin romper las consultas existentes (vistas de solo lectura).
CREATE VIEW IF NOT EXISTS teachers AS
SELECT id, full_name, phone, email, created_at
FROM users
WHERE role = 'teacher';

CREATE VIEW IF NOT EXISTS students AS
SELECT id, full_name, phone, enrollment_code, email, created_at
FROM users
WHERE role = 'student';

-- Integridad del modelo diferenciado: el alumno siempre tiene matrícula
-- y el maestro nunca la tiene.
CREATE TRIGGER IF NOT EXISTS users_student_requires_enrollment
BEFORE INSERT ON users
WHEN NEW.role = 'student' AND (NEW.enrollment_code IS NULL OR TRIM(NEW.enrollment_code) = '')
BEGIN
    SELECT RAISE(ABORT, 'Un estudiante requiere matricula.');
END;

CREATE TRIGGER IF NOT EXISTS users_teacher_without_enrollment
BEFORE INSERT ON users
WHEN NEW.role = 'teacher' AND NEW.enrollment_code IS NOT NULL
BEGIN
    SELECT RAISE(ABORT, 'Un maestro no debe tener matricula.');
END;

CREATE TABLE IF NOT EXISTS courses (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    teacher_id INTEGER NOT NULL,
    subject_name TEXT NOT NULL,
    group_code TEXT NOT NULL,
    term TEXT NOT NULL,
    join_code TEXT NOT NULL UNIQUE,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS enrollments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id INTEGER NOT NULL,
    student_id INTEGER NOT NULL,
    enrolled_at TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE (course_id, student_id),
    FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS attendance_sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id INTEGER NOT NULL,
    session_datetime TEXT NOT NULL,
    qr_token TEXT NOT NULL UNIQUE,
    pin_code TEXT NOT NULL,
    is_open INTEGER NOT NULL DEFAULT 1 CHECK (is_open IN (0, 1)),
    closed_at TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS attendance_records (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id INTEGER NOT NULL,
    student_id INTEGER NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('present', 'absent', 'late')),
    recorded_at TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE (session_id, student_id),
    FOREIGN KEY (session_id) REFERENCES attendance_sessions(id) ON DELETE CASCADE,
    FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE
);

-- SGAP-005: una sola sesión de asistencia abierta por curso y búsqueda rápida por PIN.
CREATE UNIQUE INDEX IF NOT EXISTS attendance_sessions_one_open
ON attendance_sessions (course_id)
WHERE is_open = 1;

CREATE INDEX IF NOT EXISTS attendance_sessions_pin_open
ON attendance_sessions (pin_code, is_open);

-- SGAP-006: movimientos de participación (+1 / -1) por curso, alumno y sesión activa.
CREATE TABLE IF NOT EXISTS participations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id INTEGER NOT NULL,
    student_id INTEGER NOT NULL,
    session_id INTEGER,
    delta INTEGER NOT NULL CHECK (delta IN (1, -1)),
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (session_id) REFERENCES attendance_sessions(id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS participations_course_student
ON participations (course_id, student_id);

-- RB-03: el acumulado de participación nunca puede quedar por debajo de 0.
CREATE TRIGGER IF NOT EXISTS participations_no_negative
BEFORE INSERT ON participations
WHEN NEW.delta = -1
 AND (SELECT COALESCE(SUM(delta), 0) FROM participations
      WHERE course_id = NEW.course_id AND student_id = NEW.student_id) < 1
BEGIN
    SELECT RAISE(ABORT, 'El acumulado de participacion no puede ser negativo.');
END;

CREATE TABLE IF NOT EXISTS participation_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id INTEGER NOT NULL,
    student_id INTEGER NOT NULL,
    delta INTEGER NOT NULL CHECK (delta IN (1, -1)),
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE
);