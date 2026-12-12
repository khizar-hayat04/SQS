<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/class_management.php';

$user = require_role('teacher', '../../index.php');
$classId = class_management_requested_id();
$pdo = require __DIR__ . '/../../config/database.php';
$class = class_management_fetch_owned($pdo, $classId, (int) $user['id']);

if ($class === null) {
    http_response_code(404);
    exit('Class not found.');
}

$csrfToken = class_management_csrf_token();
$flashMessage = $_SESSION['class_flash'] ?? '';
unset($_SESSION['class_flash']);
$studentCountStatement = $pdo->prepare(
    'SELECT COUNT(*) FROM class_students WHERE class_id = :class_id'
);
$studentCountStatement->execute(['class_id' => $classId]);
$studentCount = (int) $studentCountStatement->fetchColumn();
$lectureCountStatement = $pdo->prepare(
    'SELECT COUNT(*) FROM lectures WHERE class_id = :class_id'
);
$lectureCountStatement->execute(['class_id' => $classId]);
$lectureCount = (int) $lectureCountStatement->fetchColumn();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= class_management_escape($class['class_name']) ?> | Class Details</title>
    <link rel="stylesheet" href="../../assets/css/practice.css">
    <script src="../../assets/js/classes.js" defer></script>
</head>
<body>
    <main class="class-management">
        <div class="manager-shell narrow-shell">
            <header class="manager-header">
                <div>
                    <p class="eyebrow">CLASS DETAILS</p>
                    <h1><?= class_management_escape($class['class_name']) ?></h1>
                    <p class="manager-subtitle"><?= class_management_escape($class['course_code']) ?></p>
                </div>
                <a class="secondary-button" href="../dashboard.php">Back to My Classes</a>
            </header>

            <section class="manager-panel detail-panel">
                <?php if (is_string($flashMessage) && $flashMessage !== ''): ?>
                    <p class="class-notice class-notice-success" role="status"><?= class_management_escape($flashMessage) ?></p>
                <?php endif; ?>
                <p class="eyebrow">DESCRIPTION</p>
                <?php if ($class['description'] !== null && $class['description'] !== ''): ?>
                    <p class="detail-description"><?= nl2br(class_management_escape($class['description'])) ?></p>
                <?php else: ?>
                    <p class="detail-description muted">No description provided.</p>
                <?php endif; ?>
                <dl class="class-metadata">
                    <div>
                        <dt>Created</dt>
                        <dd><?= class_management_escape($class['created_at']) ?></dd>
                    </div>
                    <div>
                        <dt>Last updated</dt>
                        <dd><?= class_management_escape($class['updated_at']) ?></dd>
                    </div>
                </dl>
                <div class="class-actions">
                    <a class="login-button button-link" href="edit.php?id=<?= (int) $class['id'] ?>">Edit class</a>
                    <form action="delete.php?id=<?= (int) $class['id'] ?>" method="post"
                          data-confirm="Delete &quot;<?= class_management_escape($class['class_name']) ?>&quot;? This cannot be undone.">
                        <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                        <button class="danger-button" type="submit">Delete class</button>
                    </form>
                </div>
            </section>

            <section class="manager-panel students-summary" aria-labelledby="students-heading">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">CLASS ROSTER</p>
                        <h2 id="students-heading">Students</h2>
                    </div>
                    <span class="class-count"><?= $studentCount ?> <?= $studentCount === 1 ? 'student' : 'students' ?></span>
                </div>
                <p class="detail-description">View the roster, add students, and import an Excel file.</p>
                <a class="login-button button-link" href="students.php?id=<?= $classId ?>">Manage students</a>
            </section>

            <section class="manager-panel students-summary" aria-labelledby="lectures-heading">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">TEACHING RESOURCES</p>
                        <h2 id="lectures-heading">Lecture Materials</h2>
                    </div>
                    <span class="class-count"><?= $lectureCount ?> <?= $lectureCount === 1 ? 'file' : 'files' ?></span>
                </div>
                <p class="detail-description">Upload, download, edit, and organize resources for this class.</p>
                <a class="login-button button-link" href="lectures.php?id=<?= $classId ?>">Manage lecture materials</a>
            </section>

            <section class="manager-panel students-summary" aria-labelledby="quiz-heading">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">LECTURE-BASED ASSESSMENT</p>
                        <h2 id="quiz-heading">AI Quiz Generation</h2>
                    </div>
                </div>
                <p class="detail-description">Create and review quiz drafts using the extracted text from your lectures.</p>
                <div class="class-actions">
                    <a class="login-button button-link" href="../quizzes/create.php">Generate AI Quiz</a>
                    <a class="secondary-button" href="../quizzes/index.php">My Quizzes</a>
                </div>
            </section>
        </div>
    </main>
</body>
</html>
