<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/class_management.php';

$user = require_role('teacher');
$pdo = require __DIR__ . '/../config/database.php';
$teacherId = (int) $user['id'];
$csrfToken = class_management_csrf_token();
$displayName = htmlspecialchars($user['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$classNameInput = '';
$courseCodeInput = '';
$descriptionInput = '';
$formError = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    class_management_require_csrf();
    [$classDetails, $formError] = class_management_validate_fields($_POST);

    if ($classDetails !== null) {
        $statement = $pdo->prepare(
            'INSERT INTO classes (class_name, course_code, description, teacher_id)
             VALUES (:class_name, :course_code, :description, :teacher_id)'
        );
        $statement->execute([
            'class_name' => $classDetails['class_name'],
            'course_code' => $classDetails['course_code'],
            'description' => $classDetails['description'],
            'teacher_id' => $teacherId,
        ]);
        $_SESSION['class_flash'] = 'Class created successfully.';
        header('Location: dashboard.php');
        exit;
    }

    $classNameInput = is_string($_POST['class_name'] ?? null) ? trim($_POST['class_name']) : '';
    $courseCodeInput = is_string($_POST['course_code'] ?? null) ? trim($_POST['course_code']) : '';
    $descriptionInput = is_string($_POST['description'] ?? null) ? trim($_POST['description']) : '';
}

$statement = $pdo->prepare(
    'SELECT id, class_name, course_code, description, created_at
     FROM classes
     WHERE teacher_id = :teacher_id
     ORDER BY created_at DESC, id DESC'
);
$statement->execute(['teacher_id' => $teacherId]);
$classes = $statement->fetchAll();
$flashMessage = $_SESSION['class_flash'] ?? '';
unset($_SESSION['class_flash']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Teacher Dashboard | My Classes</title>
    <link rel="stylesheet" href="../assets/css/practice.css">
    <script src="../assets/js/classes.js" defer></script>
</head>
<body>
    <main class="class-management">
        <div class="manager-shell">
            <header class="manager-header">
                <div>
                    <p class="eyebrow">TEACHER PORTAL</p>
                    <h1 id="dashboard-heading">Teacher dashboard</h1>
                    <p class="manager-subtitle">Welcome, <?= $displayName ?> <span class="role-badge">Teacher</span></p>
                </div>
                <form action="../auth/logout.php" method="post">
                    <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                    <button class="secondary-button" type="submit">Log out</button>
                </form>
            </header>

            <?php if (is_string($flashMessage) && $flashMessage !== ''): ?>
                <p class="class-notice class-notice-success" role="status"><?= class_management_escape($flashMessage) ?></p>
            <?php endif; ?>

            <section class="manager-panel" aria-labelledby="classes-heading">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">YOUR TEACHING SPACE</p>
                        <h2 id="classes-heading">My Classes</h2>
                    </div>
                    <span class="class-count"><?= count($classes) ?> <?= count($classes) === 1 ? 'class' : 'classes' ?></span>
                </div>

                <?php if ($classes === []): ?>
                    <p class="empty-state">You haven’t created any classes yet. Use the form to add your first class.</p>
                <?php else: ?>
                    <div class="class-grid">
                        <?php foreach ($classes as $class): ?>
                            <article class="class-card">
                                <div class="class-card-heading">
                                    <div>
                                        <span class="course-code"><?= class_management_escape($class['course_code']) ?></span>
                                        <h3><?= class_management_escape($class['class_name']) ?></h3>
                                    </div>
                                    <a class="text-link" href="classes/view.php?id=<?= (int) $class['id'] ?>">Open class</a>
                                </div>
                                <?php if ($class['description'] !== null && $class['description'] !== ''): ?>
                                    <p class="class-description"><?= nl2br(class_management_escape($class['description'])) ?></p>
                                <?php else: ?>
                                    <p class="class-description muted">No description provided.</p>
                                <?php endif; ?>
                                <div class="class-actions">
                                    <a class="secondary-button" href="classes/edit.php?id=<?= (int) $class['id'] ?>">Edit</a>
                                    <form action="classes/delete.php?id=<?= (int) $class['id'] ?>" method="post"
                                          data-confirm="Delete &quot;<?= class_management_escape($class['class_name']) ?>&quot;? This cannot be undone.">
                                        <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                                        <button class="danger-button" type="submit">Delete</button>
                                    </form>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>

            <section class="manager-panel students-summary" aria-labelledby="quiz-heading">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">LECTURE-BASED ASSESSMENT</p>
                        <h2 id="quiz-heading">AI Quiz Generation</h2>
                    </div>
                </div>
                <p class="detail-description">Generate multiple-choice questions from lecture text, review and edit them, then save private drafts.</p>
                <div class="class-actions">
                    <a class="login-button button-link" href="quizzes/create.php">Generate AI Quiz</a>
                    <a class="secondary-button" href="quizzes/index.php">My Quizzes</a>
                </div>
            </section>

            <section class="manager-panel create-panel" aria-labelledby="create-heading">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">GET STARTED</p>
                        <h2 id="create-heading">Create a class</h2>
                    </div>
                </div>
                <?php if ($formError !== ''): ?>
                    <p class="class-notice class-notice-error" role="alert"><?= class_management_escape($formError) ?></p>
                <?php endif; ?>
                <form action="dashboard.php" method="post" class="class-form">
                    <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                    <div class="form-row">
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
                    </div>
                    <div class="field">
                        <label for="description">Description <span class="optional-label">Optional</span></label>
                        <textarea id="description" name="description" rows="4" maxlength="2000"><?= class_management_escape($descriptionInput) ?></textarea>
                    </div>
                    <button class="login-button" type="submit">Create class</button>
                </form>
            </section>

        </div>
    </main>
</body>
</html>
