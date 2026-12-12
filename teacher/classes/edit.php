<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/class_management.php';

$user = require_role('teacher', '../../index.php');
$classId = class_management_requested_id();
$teacherId = (int) $user['id'];
$pdo = require __DIR__ . '/../../config/database.php';
$class = class_management_fetch_owned($pdo, $classId, $teacherId);

if ($class === null) {
    http_response_code(404);
    exit('Class not found.');
}

$csrfToken = class_management_csrf_token();
$formError = '';
$classNameInput = $class['class_name'];
$courseCodeInput = $class['course_code'];
$descriptionInput = $class['description'] ?? '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    class_management_require_csrf();
    [$classDetails, $formError] = class_management_validate_fields($_POST);

    if ($classDetails !== null) {
        $statement = $pdo->prepare(
            'UPDATE classes
             SET class_name = :class_name,
                 course_code = :course_code,
                 description = :description
             WHERE id = :id AND teacher_id = :teacher_id'
        );
        $statement->execute([
            'class_name' => $classDetails['class_name'],
            'course_code' => $classDetails['course_code'],
            'description' => $classDetails['description'],
            'id' => $classId,
            'teacher_id' => $teacherId,
        ]);
        $_SESSION['class_flash'] = 'Class updated successfully.';
        header('Location: view.php?id=' . $classId);
        exit;
    }

    $classNameInput = is_string($_POST['class_name'] ?? null) ? trim($_POST['class_name']) : '';
    $courseCodeInput = is_string($_POST['course_code'] ?? null) ? trim($_POST['course_code']) : '';
    $descriptionInput = is_string($_POST['description'] ?? null) ? trim($_POST['description']) : '';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit <?= class_management_escape($class['class_name']) ?></title>
    <link rel="stylesheet" href="../../assets/css/practice.css">
</head>
<body>
    <main class="class-management">
        <div class="manager-shell narrow-shell">
            <header class="manager-header">
                <div>
                    <p class="eyebrow">MY CLASSES</p>
                    <h1>Edit class</h1>
                    <p class="manager-subtitle"><?= class_management_escape($class['class_name']) ?></p>
                </div>
                <a class="secondary-button" href="view.php?id=<?= $classId ?>">Cancel</a>
            </header>

            <section class="manager-panel">
                <?php if ($formError !== ''): ?>
                    <p class="class-notice class-notice-error" role="alert"><?= class_management_escape($formError) ?></p>
                <?php endif; ?>
                <form action="edit.php?id=<?= $classId ?>" method="post" class="class-form">
                    <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                    <div class="field">
                        <label for="class-name">Class name</label>
                        <input id="class-name" name="class_name" type="text" maxlength="150"
                               value="<?= class_management_escape($classNameInput) ?>" required>
                    </div>
                    <div class="field">
                        <label for="course-code">Course code</label>
                        <input id="course-code" name="course_code" type="text" maxlength="32"
                               value="<?= class_management_escape($courseCodeInput) ?>" required>
                    </div>
                    <div class="field">
                        <label for="description">Description <span class="optional-label">Optional</span></label>
                        <textarea id="description" name="description" rows="5" maxlength="2000"><?= class_management_escape($descriptionInput) ?></textarea>
                    </div>
                    <button class="login-button" type="submit">Save changes</button>
                </form>
            </section>
        </div>
    </main>
</body>
</html>
