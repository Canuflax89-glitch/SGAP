<?php
declare(strict_types=1);

// SGAP-007-4 / RF-21 / RB-04 — Exportación real a .xlsx con ZipArchive (OpenXML).
// Una fila por alumno inscrito, ordenado alfabéticamente, 6 columnas fijas.

$config = require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/courses.php';
require __DIR__ . '/../src/reports.php';

function exportAbort(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="es"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>SGAP - Exportación no disponible</title>'
        . '<link rel="stylesheet" href="css/styles.css"></head><body>'
        . '<main class="content-wrapper"><section class="panel">'
        . '<h1>Exportación no disponible</h1>'
        . '<div class="alert alert-error">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div>'
        . '<p><a class="link-gold" href="reports.php">&larr; Volver a reportes</a></p>'
        . '</section></main></body></html>';
    exit;
}

function xlsxTextCell(string $reference, string $value): string
{
    return '<c r="' . $reference . '" t="inlineStr"><is><t xml:space="preserve">'
        . htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8')
        . '</t></is></c>';
}

function xlsxNumberCell(string $reference, int $value): string
{
    return '<c r="' . $reference . '"><v>' . $value . '</v></c>';
}

$user = requireAuth('teacher');

$pdo = getDbConnection($config);
initDatabase($pdo, $config['schema_path']);

$courseId = filter_input(INPUT_GET, 'course_id', FILTER_VALIDATE_INT);
if ($courseId === null || $courseId === false || $courseId <= 0) {
    exportAbort(400, 'Falta el parámetro course_id o no es un identificador válido.');
}

$course = findCourse($pdo, (int)$courseId);
if ($course === null) {
    exportAbort(404, 'El curso solicitado no existe.');
}

if ((int)$course['teacher_id'] !== (int)$user['id']) {
    exportAbort(403, 'El curso solicitado no pertenece a tu cuenta.');
}

if (!class_exists('ZipArchive')) {
    exportAbort(500, 'La extensión ZipArchive de PHP no está habilitada en este servidor, por lo que no se puede generar el archivo .xlsx. Habilítala o contacta al administrador.');
}

$metrics = reportCourseMetrics($pdo, (int)$course['id']);

$headers = ['Matriculas', 'nombre completo', 'asistencias', 'faltas', 'retardos', 'puntos de participación'];
$columnLetters = ['A', 'B', 'C', 'D', 'E', 'F'];

$sheetRows = [];
$headerCells = '';
foreach ($headers as $index => $header) {
    $headerCells .= xlsxTextCell($columnLetters[$index] . '1', $header);
}
$sheetRows[] = '<row r="1">' . $headerCells . '</row>';

$rowNumber = 1;
foreach ($metrics as $metric) {
    $rowNumber++;
    $sheetRows[] = '<row r="' . $rowNumber . '">'
        . xlsxTextCell('A' . $rowNumber, $metric['enrollment_code'])
        . xlsxTextCell('B' . $rowNumber, $metric['full_name'])
        . xlsxNumberCell('C' . $rowNumber, (int)$metric['asistencias'])
        . xlsxNumberCell('D' . $rowNumber, (int)$metric['faltas_efectivas'])
        . xlsxNumberCell('E' . $rowNumber, (int)$metric['retardos'])
        . xlsxNumberCell('F' . $rowNumber, (int)$metric['puntos_participacion'])
        . '</row>';
}

$contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
    . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
    . '<Default Extension="xml" ContentType="application/xml"/>'
    . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
    . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
    . '</Types>';

$rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
    . '</Relationships>';

$workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
    . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
    . '<sheets><sheet name="Asistencias" sheetId="1" r:id="rId1"/></sheets>'
    . '</workbook>';

$workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
    . '</Relationships>';

$worksheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
    . '<sheetData>' . implode('', $sheetRows) . '</sheetData>'
    . '</worksheet>';

$tmpPath = tempnam(sys_get_temp_dir(), 'sgap_xlsx_');
if ($tmpPath === false) {
    exportAbort(500, 'No se pudo crear el archivo temporal para el Excel.');
}
@unlink($tmpPath);

$zip = new ZipArchive();
if ($zip->open($tmpPath, ZipArchive::CREATE) !== true) {
    @unlink($tmpPath);
    exportAbort(500, 'No se pudo generar el archivo Excel.');
}

$zip->addFromString('[Content_Types].xml', $contentTypes);
$zip->addFromString('_rels/.rels', $rootRels);
$zip->addFromString('xl/workbook.xml', $workbook);
$zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
$zip->addFromString('xl/worksheets/sheet1.xml', $worksheet);

if (!$zip->close()) {
    @unlink($tmpPath);
    exportAbort(500, 'No se pudo cerrar el archivo Excel generado.');
}

$fileBase = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)$course['subject_name'] . '-' . (string)$course['group_code']);
$fileBase = trim((string)$fileBase, '-');
if ($fileBase === '') {
    $fileBase = 'curso-' . (int)$course['id'];
}
$filename = 'asistencias-' . $fileBase . '-' . date('Ymd') . '.xlsx';

clearstatcache(true, $tmpPath);

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0, must-revalidate');
header('Content-Length: ' . (string)filesize($tmpPath));

readfile($tmpPath);
@unlink($tmpPath);
exit;
