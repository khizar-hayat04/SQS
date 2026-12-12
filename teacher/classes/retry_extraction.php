<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/class_management.php';
require_once __DIR__ . '/../../includes/lecture_management.php';
require_once __DIR__ . '/../../includes/lecture_text_extraction.php';

$user = require_role('teacher', '../../index.php');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

class_management_require_csrf();
$lectureId = lecture_requested_id();
$pdo = require __DIR__ . '/../../config/database.php';
$lecture = lecture_fetch_owned($pdo, $lectureId, (int) $user['id']);
if ($lecture === null) {
    http_response_code(404);
    exit('Lecture not found.');
}

$classId = (int) $lecture['class_id'];
if (!in_array($lecture['extraction_status'], ['pending', 'failed'], true)) {
    $_SESSION['class_flash'] = 'Text extraction is already complete for this lecture.';
    header('Location: lectures.php?id=' . $classId);
    exit;
}

try {
    $result = lecture_process_and_save_extraction($pdo, $lecture);
    $_SESSION['class_flash'] = $result['status'] === 'completed'
        ? 'Text extraction completed successfully.'
            . ($result['error'] !== null ? ' ' . $result['error'] : '')
        : 'Text extraction failed: ' . $result['error'];
} catch (Throwable $exception) {
    error_log('Lecture extraction retry failed: ' . $exception->getMessage());
    $_SESSION['class_flash'] = 'The extraction result could not be saved. Check the database connection and retry.';
}

header('Location: lectures.php?id=' . $classId);
exit;
