<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/class_management.php';

$user = require_role('teacher', '../../index.php');
$classId = class_management_requested_id();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

class_management_require_csrf();
$pdo = require __DIR__ . '/../../config/database.php';
$class = class_management_fetch_owned($pdo, $classId, (int) $user['id']);
if ($class === null) {
    http_response_code(404);
    exit('Class not found.');
}

$pending = $_SESSION['pending_student_credentials'] ?? null;
$postedToken = $_POST['download_token'] ?? '';
if (
    !is_array($pending)
    || !isset($pending['token'], $pending['teacher_id'], $pending['class_id'], $pending['rows'])
    || (int) $pending['teacher_id'] !== (int) $user['id']
    || (int) $pending['class_id'] !== $classId
    || !is_string($pending['token'])
    || !is_string($postedToken)
    || !hash_equals($pending['token'], $postedToken)
    || !is_array($pending['rows'])
    || $pending['rows'] === []
) {
    http_response_code(404);
    exit('This credentials download is no longer available.');
}

$output = fopen('php://output', 'wb');
if ($output === false) {
    http_response_code(500);
    exit('The credentials file could not be generated.');
}

unset($_SESSION['pending_student_credentials']);
session_write_close();
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="student-credentials-class-' . $classId . '.csv"');
header('Cache-Control: no-store, private');
header('Pragma: no-cache');

fwrite($output, "\xEF\xBB\xBF");
fputcsv($output, ['Student Name', 'SAP ID', 'Temporary Password']);
foreach ($pending['rows'] as $credential) {
    if (
        !is_array($credential)
        || !isset($credential['name'], $credential['sap'], $credential['password'])
        || !is_string($credential['name'])
        || !is_string($credential['sap'])
        || !is_string($credential['password'])
    ) {
        continue;
    }

    $name = preg_match('/^[=+\-@]/', $credential['name']) === 1
        ? "'" . $credential['name']
        : $credential['name'];
    fputcsv($output, [$name, $credential['sap'], $credential['password']]);
}
fclose($output);
exit;
