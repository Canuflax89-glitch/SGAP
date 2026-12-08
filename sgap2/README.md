# SGAP — Sistema de Gestión de Asistencia y Participación

Aplicación web en PHP puro + SQLite (sin frameworks ni Composer) para que los maestros
administren cursos, sesiones de asistencia y participación, y los alumnos registren su
asistencia por QR o PIN y consulten su rendimiento.

## Requisitos previos

- PHP **8.1 o superior**.
- Extensiones de PHP habilitadas: **`pdo_sqlite`** y **`zip`**.
  - La extensión `zip` es necesaria para exportar los reportes a `.xlsx`.
  - La base de datos es un archivo SQLite; no hace falta instalar un servidor de BD.
- Un navegador moderno. La lectura del código QR con cámara requiere **HTTPS o localhost**.

Verifica las extensiones con:

```bash
php -m | grep -E "pdo_sqlite|zip"
```

### PHP incluido en el proyecto (Windows)

Este repositorio incluye una copia portable de PHP 8.4 con las extensiones necesarias en
`.tools/php/` (ignorada por Git). Si no tienes PHP en el `PATH`, usa esa copia:

```bash
./.tools/php/php.exe -v
./.tools/php/php.exe -S localhost:8000 -t public
```

## Configuración

1. Copia la plantilla de configuración:

   ```bash
   cp .env.example .env
   ```

2. Edita `.env` y define los valores:

   ```ini
   # Ruta de la base de datos (absoluta o relativa a la raíz del proyecto).
   SGAP_DB_PATH=sgap.db

   # Contraseña especial que autoriza el registro de maestros.
   SGAP_TEACHER_CODE=tu-clave-secreta-de-administracion
   ```

   - **`SGAP_TEACHER_CODE`**: obligatoria. Es la contraseña que se pide al crear una
     cuenta de maestro; sin ella la aplicación no arranca. Elige un valor propio y no lo
     compartas con los alumnos.
   - **`SGAP_DB_PATH`**: ruta del archivo SQLite. Si es relativa, se resuelve desde la
     raíz del proyecto. El archivo y el esquema se crean automáticamente en el primer
     arranque, por lo que no hay que ejecutar migraciones a mano.

3. El archivo `.env` está en `.gitignore`: no se versiona.

## Levantar el servidor local

Desde la raíz del proyecto ejecuta el comando exacto:

```bash
php -S localhost:8000 -t public
```

Abre <http://localhost:8000> en el navegador. La aplicación redirige al inicio de sesión.

## Guía rápida de uso

### Flujo del Maestro

1. En **Registrarse**, elige el tipo de cuenta **Maestro**, completa los datos y escribe la
   contraseña especial definida en `SGAP_TEACHER_CODE`.
2. Inicia sesión: llegas al panel con tu directorio de cursos.
3. Crea un curso indicando materia, código de grupo y periodo lectivo. El sistema genera
   una **clave de inscripción** única; compártela con tus alumnos (aparece en el panel y en
   el detalle del curso).
4. Entra al detalle del curso y pulsa **Abrir sesión de asistencia**: se generan un **PIN de
   4 dígitos** y un **código QR** proyectable. Al terminar, pulsa **Cerrar sesión de
   asistencia**. Quienes no hayan registrado asistencia quedan como falta; pueden usar el
   QR o el PIN durante los 10 minutos siguientes para que su registro cambie a retardo.
   Después de ese plazo no se aceptan registros.
5. En la **lista nominal**, marca a cada alumno como Presente, Falta o Retardo con un clic,
   y ajusta su participación con **+1 / −1** (el total nunca baja de 0).
6. En **Reportes** consulta las métricas del grupo y descarga el resumen en **Excel
   (.xlsx)**, con una fila por alumno.

### Flujo del Estudiante

1. En **Registrarse**, elige **Alumno** e indica tu matrícula.
2. Inicia sesión e inscríbete a un curso con la clave que te dio tu maestro. No puedes
   inscribirte dos veces al mismo curso.
3. Para registrar tu asistencia, abre **Asistencia** y escanea el QR de la sesión con la
   cámara, o escribe el PIN de 4 dígitos. Solo se acepta mientras la sesión esté abierta y
   si estás inscrito en ese curso.
4. En **Mis clases** y en el detalle de cada curso consulta tu porcentaje de asistencia,
   asistencias, faltas efectivas, retardos y puntos de participación, además del desglose
   por sesión.

## Reglas de cálculo

- **Faltas efectivas** = faltas + (retardos ÷ 3), con división entera. Ejemplos:
  2 retardos → 0 faltas equivalentes; 3 → 1; 5 → 1; 6 → 2. El contador bruto de retardos
  se conserva sin alterarlo.
- Al cerrar una sesión, los alumnos inscritos que no hayan registrado asistencia quedan
  automáticamente como falta. Durante los 10 minutos posteriores al cierre pueden registrar
  con QR o PIN y la falta cambia a retardo; vencido el plazo, no se acepta el registro.
- **Asistencias** = registros *Presente* + *Retardo*.
- **Porcentaje de asistencia** = (sesiones − faltas efectivas) ÷ sesiones × 100, acotado
  entre 0 y 100; si el curso aún no tiene sesiones, se muestra 0 %.
- **Participación**: cada +1/−1 queda registrado en la tabla `participations`; el acumulado
  por curso y alumno nunca puede ser negativo (se bloquea en la interfaz, en PHP y en la
  base de datos).
