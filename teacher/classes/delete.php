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
$classId = class_management_requested_id();
$teacherId = (int) $user['id'];
$pdo = require __DIR__ . '/../../config/database.php';
$class = class_management_fetch_owned($pdo, $classId, $teacherId);

if ($class === null) {
    http_response_code(404);
    exit('Class not found.');
}

$lectureStatement = $pdo->prepare(
    'SELECT stored_filename, file_extension, file_path
     FROM lectures WHERE class_id = :class_id'
);
$lectureStatement->execute(['class_id' => $classId]);
$lectures = $lectureStatement->fetchAll();
$stagedFiles = [];

foreach ($lectures as $lecture) {
    $path = lecture_storage_path($lecture);
    if ($path === null) {
        http_response_code(500);
        exit('Lecture file metadata is invalid.');
    }

    if (!is_file($path)) {
        continue;
    }

    $temporaryPath = $path . '.deleting-' . bin2hex(random_bytes(8));
    if (!@rename($path, $temporaryPath)) {
        foreach ($stagedFiles as $stagedFile) {
            if (is_file($stagedFile['temporary']) && !@rename($stagedFile['temporary'], $stagedFile['original'])) {
                error_log('Lecture file restore failed after class deletion could not be staged.');
            }
        }
        $_SESSION['class_flash'] = 'Class files could not be prepared for deletion. No class details were deleted.';
        header('Location: view.php?id=' . $classId);
        exit;
    }
    $stagedFiles[] = ['original' => $path, 'temporary' => $temporaryPath];
}

try {
    $pdo->beginTransaction();
    $statement = $pdo->prepare(
        'DELETE FROM classes WHERE id = :id AND teacher_id = :teacher_id'
    );
    $statement->execute([
        'id' => $classId,
        'teacher_id' => $teacherId,
    ]);
    if ($statement->rowCount() !== 1) {
        throw new RuntimeException('Class record was not found during deletion.');
    }
    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach ($stagedFiles as $stagedFile) {
        if (is_file($stagedFile['temporary']) && !@rename($stagedFile['temporary'], $stagedFile['original'])) {
            error_log('Lecture file restore failed after class deletion error.');
        }
    }
    error_log('Class deletion failed: ' . $exception->getMessage());
    $_SESSION['class_flash'] = 'The class could not be deleted. Please try again.';
    header('Location: view.php?id=' . $classId);
    exit;
}

$cleanupFailed = false;
foreach ($stagedFiles as $stagedFile) {
    if (is_file($stagedFile['temporary']) && !@unlink($stagedFile['temporary'])) {
        $cleanupFailed = true;
        error_log('Lecture file cleanup failed after its class was deleted.');
    }
}

$_SESSION['class_flash'] = $cleanupFailed
    ? 'Class deleted, but one or more lecture files could not be cleaned up. Contact the administrator.'
    : 'Class deleted successfully.';
header('Location: ../dashboard.php');
exit;
