<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/lecture_management.php';

$user = require_role('teacher', '../../index.php');
$lectureId = lecture_requested_id();
$pdo = require __DIR__ . '/../../config/database.php';
$lecture = lecture_fetch_owned($pdo, $lectureId, (int) $user['id']);

if ($lecture === null) {
    http_response_code(404);
    exit('Lecture not found.');
}

$path = lecture_storage_path($lecture);
$contentType = lecture_content_type($lecture['file_extension']);
if ($path === null || $contentType === null || !is_file($path) || !is_readable($path)) {
    http_response_code(404);
    exit('Lecture file not found.');
}

$openInline = ($_GET['open'] ?? '') === '1'
    && in_array($lecture['file_extension'], ['pdf', 'txt'], true);
$disposition = $openInline ? 'inline' : 'attachment';
$fallbackName = 'lecture.' . $lecture['file_extension'];
$originalName = str_replace(["\r", "\n", '"', '\\'], '_', $lecture['original_filename']);

header('Content-Type: ' . $contentType);
header('Content-Length: ' . (string) filesize($path));
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: sandbox');
header(
    'Content-Disposition: ' . $disposition . '; filename="' . $fallbackName
    . '"; filename*=UTF-8\'\'' . rawurlencode($originalName)
);
$bytesSent = @readfile($path);
if ($bytesSent === false) {
    error_log('Lecture file read failed for an authorized request.');
}
exit;
