<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/class_management.php';
require_once __DIR__ . '/../../includes/quiz_management.php';

$user = require_role('teacher', '../../index.php');
$pdo = require __DIR__ . '/../../config/database.php';
$statement = $pdo->prepare(
    'SELECT q.id, q.title, q.difficulty, q.question_count, q.status,
            q.scheduled_start, q.scheduled_end, q.created_at, q.updated_at,
            c.class_name, l.title AS lecture_title,
            ' . quiz_availability_case_sql() . ' AS availability_status,
            (SELECT COUNT(*) FROM quiz_questions qq WHERE qq.quiz_id = q.id) AS actual_question_count
     FROM quizzes q
     INNER JOIN classes c ON c.id = q.class_id
     INNER JOIN lectures l ON l.id = q.lecture_id AND l.class_id = q.class_id
     WHERE c.teacher_id = :teacher_id
     ORDER BY q.updated_at DESC, q.id DESC'
);
$statement->execute(['teacher_id' => (int) $user['id']]);
$quizzes = $statement->fetchAll();
$flashMessage = $_SESSION['quiz_flash'] ?? '';
unset($_SESSION['quiz_flash']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Quizzes</title>
    <link rel="stylesheet" href="../../assets/css/practice.css">
</head>
<body>
    <main class="class-management">
        <div class="manager-shell">
            <header class="manager-header">
                <div>
                    <p class="eyebrow">TEACHER PORTAL</p>
                    <h1>My Quizzes</h1>
                    <p class="manager-subtitle">Manage quiz drafts and published schedules for your classes.</p>
                </div>
                <div class="class-actions">
                    <a class="secondary-button" href="../dashboard.php">Dashboard</a>
                    <a class="login-button button-link" href="create.php">Generate AI Quiz</a>
                </div>
            </header>

            <?php if (is_string($flashMessage) && $flashMessage !== ''): ?>
                <p class="class-notice class-notice-success" role="status"><?= class_management_escape($flashMessage) ?></p>
            <?php endif; ?>

            <section class="manager-panel" aria-labelledby="drafts-heading">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">YOUR CONTENT</p>
                        <h2 id="drafts-heading">Saved quizzes</h2>
                    </div>
                    <span class="class-count"><?= count($quizzes) ?> <?= count($quizzes) === 1 ? 'quiz' : 'quizzes' ?></span>
                </div>
                <?php if ($quizzes === []): ?>
                    <p class="empty-state">You have no saved quizzes yet. Generate one from a lecture with completed text extraction.</p>
                <?php else: ?>
                    <div class="class-grid">
                        <?php foreach ($quizzes as $quiz): ?>
                            <article class="class-card">
                                <div class="class-card-heading">
                                    <div>
                                        <span class="course-code"><?= class_management_escape($quiz['class_name']) ?></span>
                                        <h3><?= class_management_escape($quiz['title']) ?></h3>
                                    </div>
                                    <a class="text-link" href="view.php?quiz_id=<?= (int) $quiz['id'] ?>">Manage quiz</a>
                                </div>
                                <p class="class-description"><?= class_management_escape($quiz['lecture_title']) ?></p>
                                <span class="quiz-status quiz-status-<?= strtolower(class_management_escape($quiz['availability_status'])) ?>">
                                    <?= class_management_escape($quiz['availability_status']) ?>
                                </span>
                                <p class="lecture-meta">
                                    <?= class_management_escape($quiz['difficulty']) ?> difficulty
                                    <span aria-hidden="true">·</span>
                                    <?= (int) $quiz['actual_question_count'] ?> questions
                                </p>
                                <?php if ($quiz['status'] === 'published' && $quiz['scheduled_start'] !== null && $quiz['scheduled_end'] !== null): ?>
                                    <p class="lecture-meta">
                                        <?= class_management_escape(quiz_format_schedule_time($quiz['scheduled_start'])) ?>
                                        <span aria-hidden="true">→</span>
                                        <?= class_management_escape(quiz_format_schedule_time($quiz['scheduled_end'])) ?>
                                    </p>
                                <?php endif; ?>
                                <p class="lecture-meta">Updated <?= class_management_escape($quiz['updated_at']) ?></p>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>
    </main>
</body>
</html>
