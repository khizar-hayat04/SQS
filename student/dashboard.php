<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/class_management.php';
require_once __DIR__ . '/../includes/quiz_management.php';

$user = require_role('student');
if (($user['must_change_password'] ?? false) === true) {
    header('Location: change_password.php');
    exit;
}

$pdo = require __DIR__ . '/../config/database.php';
$studentQuizzes = quiz_student_available_list($pdo, (int) $user['id']);
$quizzesByStatus = [
    'Available' => [],
    'Upcoming' => [],
    'Closed' => [],
];
foreach ($studentQuizzes as $quiz) {
    if (isset($quizzesByStatus[$quiz['availability_status']])) {
        $quizzesByStatus[$quiz['availability_status']][] = $quiz;
    }
}
$csrfToken = $_SESSION['csrf_token'] ?? '';
$displayName = class_management_escape($user['name']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Dashboard</title>
    <link rel="stylesheet" href="../assets/css/practice.css">
</head>
<body>
    <main class="page">
        <section class="login-card student-dashboard-card" aria-labelledby="dashboard-heading">
            <div class="brand-mark" aria-hidden="true">W</div>
            <p class="eyebrow">STUDENT PORTAL</p>
            <h1 id="dashboard-heading">Student dashboard</h1>
            <p class="subtitle">Welcome, <?= $displayName ?>.</p>
            <p>Your role: Student</p>
            <section class="student-quiz-section" aria-label="Scheduled quizzes">
                <?php foreach (['Available', 'Upcoming', 'Closed'] as $status): ?>
                    <section class="student-quiz-group" aria-labelledby="quizzes-<?= strtolower($status) ?>-heading">
                        <div class="student-quiz-group-heading">
                            <h2 id="quizzes-<?= strtolower($status) ?>-heading"><?= class_management_escape($status) ?> Quizzes</h2>
                            <span class="student-quiz-count"><?= count($quizzesByStatus[$status]) ?></span>
                        </div>
                        <?php if ($quizzesByStatus[$status] === []): ?>
                            <p class="student-quiz-empty">No <?= strtolower($status) ?> quizzes.</p>
                        <?php else: ?>
                            <div class="student-quiz-list">
                                <?php foreach ($quizzesByStatus[$status] as $quiz): ?>
                                    <article class="student-quiz-card">
                                        <div class="student-quiz-heading">
                                            <h3><?= class_management_escape($quiz['title']) ?></h3>
                                            <span class="student-quiz-status student-quiz-status-<?= strtolower(class_management_escape($quiz['availability_status'])) ?>">
                                                <?= class_management_escape($quiz['availability_status']) ?>
                                            </span>
                                        </div>
                                        <p class="student-quiz-class"><?= class_management_escape($quiz['class_name']) ?></p>
                                        <p class="student-quiz-detail">
                                            <?= (int) $quiz['actual_question_count'] ?> questions
                                            <span aria-hidden="true">·</span>
                                            <?= class_management_escape(quiz_format_duration($quiz['duration_minutes'])) ?>
                                        </p>
                                        <p class="student-quiz-detail">
                                            Starts: <?= class_management_escape(quiz_format_schedule_time($quiz['scheduled_start'])) ?>
                                        </p>
                                        <p class="student-quiz-detail">
                                            Ends: <?= class_management_escape(quiz_format_schedule_time($quiz['scheduled_end'])) ?>
                                        </p>
                                        <?php if ($status === 'Available'): ?>
                                            <a class="login-button button-link student-quiz-open"
                                               href="quiz.php?quiz_id=<?= (int) $quiz['id'] ?>">Open Examination</a>
                                        <?php endif; ?>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endforeach; ?>
            </section>
            <form action="../auth/logout.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                <button class="login-button" type="submit">Log out</button>
            </form>
        </section>
    </main>
</body>
</html>
