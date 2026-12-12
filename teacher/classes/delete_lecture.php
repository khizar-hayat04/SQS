<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/class_management.php';
require_once __DIR__ . '/../../includes/lecture_management.php';

$user = require_role('teacher', '../../index.php');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

class_management_require_csrf();
$lectureId = lecture_requested_id();
$teacherId = (int) $user['id'];
$pdo = require __DIR__ . '/../../config/database.php';
$lecture = lecture_fetch_owned($pdo, $lectureId, $teacherId);

if ($lecture === null) {
    http_response_code(404);
    exit('Lecture not found.');
}

$classId = (int) $lecture['class_id'];
$path = lecture_storage_path($lecture);
if ($path === null) {
    http_response_code(500);
    exit('Lecture file metadata is invalid.');
}
$deletingPath = null;
if (is_file($path)) {
    $deletingPath = $path . '.deleting-' . bin2hex(random_bytes(8));
    if (!@rename($path, $deletingPath)) {
        $_SESSION['class_flash'] = 'The lecture file could not be removed. No lecture details were deleted.';
        header('Location: lectures.php?id=' . $classId);
        exit;
    }
}

try {
    $pdo->beginTransaction();
    $statement = $pdo->prepare(
        'DELETE FROM lectures WHERE id = :id AND class_id = :class_id'
    );
    $statement->execute([
        'id' => $lectureId,
        'class_id' => $classId,
    ]);
    if ($statement->rowCount() !== 1) {
        throw new RuntimeException('Lecture record was not found during deletion.');
    }
    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($deletingPath !== null && is_file($deletingPath) && !@rename($deletingPath, $path)) {
        error_log('Lecture file restore failed after database deletion error.');
    }
    error_log('Lecture deletion failed: ' . $exception->getMessage());
    $_SESSION['class_flash'] = 'The lecture could not be deleted. Please try again.';
    header('Location: lectures.php?id=' . $classId);
    exit;
}

if ($deletingPath !== null && is_file($deletingPath) && !@unlink($deletingPath)) {
    error_log('Lecture file cleanup failed after its database record was deleted.');
    $_SESSION['class_flash'] = 'Lecture details were deleted, but the file could not be cleaned up. Contact the administrator.';
} else {
    $_SESSION['class_flash'] = 'Lecture material and file deleted successfully.';
}
header('Location: lectures.php?id=' . $classId);
exit;
