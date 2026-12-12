<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/class_management.php';
require_once __DIR__ . '/../../includes/lecture_management.php';

$user = require_role('teacher', '../../index.php');
$teacherId = (int) $user['id'];
$lectureId = lecture_requested_id();
$pdo = require __DIR__ . '/../../config/database.php';
$lecture = lecture_fetch_owned($pdo, $lectureId, $teacherId);

if ($lecture === null) {
    http_response_code(404);
    exit('Lecture not found.');
}

$classId = (int) $lecture['class_id'];
$csrfToken = class_management_csrf_token();
$titleInput = $lecture['title'];
$descriptionInput = $lecture['description'] ?? '';
$formError = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    class_management_require_csrf();
    [$details, $formError] = lecture_validate_details($_POST);
    if ($details !== null) {
        $statement = $pdo->prepare(
            'UPDATE lectures
             SET title = :title, description = :description
             WHERE id = :id AND class_id = :class_id'
        );
        $statement->execute([
            'title' => $details['title'],
            'description' => $details['description'],
            'id' => $lectureId,
            'class_id' => $classId,
        ]);
        $_SESSION['class_flash'] = 'Lecture details updated successfully.';
        header('Location: lectures.php?id=' . $classId);
        exit;
    }
    $titleInput = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
    $descriptionInput = is_string($_POST['description'] ?? null) ? trim($_POST['description']) : '';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit lecture | <?= class_management_escape($lecture['class_name']) ?></title>
    <link rel="stylesheet" href="../../assets/css/practice.css">
</head>
<body>
    <main class="class-management">
        <div class="manager-shell narrow-shell">
            <header class="manager-header">
                <div>
                    <p class="eyebrow">LECTURE MATERIALS</p>
                    <h1>Edit lecture</h1>
                    <p class="manager-subtitle"><?= class_management_escape($lecture['original_filename']) ?></p>
                </div>
                <a class="secondary-button" href="lectures.php?id=<?= $classId ?>">Cancel</a>
            </header>
            <section class="manager-panel">
                <?php if ($formError !== ''): ?>
                    <p class="class-notice class-notice-error" role="alert"><?= class_management_escape($formError) ?></p>
                <?php endif; ?>
                <form action="edit_lecture.php?lecture_id=<?= $lectureId ?>" method="post" class="class-form">
                    <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                    <div class="field">
                        <label for="lecture-title">Lecture title</label>
                        <input id="lecture-title" name="title" type="text" maxlength="150"
                               value="<?= class_management_escape($titleInput) ?>" required>
                    </div>
                    <div class="field">
                        <label for="lecture-description">Description <span class="optional-label">Optional</span></label>
                        <textarea id="lecture-description" name="description" rows="5" maxlength="2000"><?= class_management_escape($descriptionInput) ?></textarea>
                    </div>
                    <button class="login-button" type="submit">Save changes</button>
                </form>
            </section>
        </div>
    </main>
</body>
</html>
