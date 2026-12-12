<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/class_management.php';
require_once __DIR__ . '/../includes/quiz_management.php';
require_once __DIR__ . '/../includes/exam_management.php';

$user = require_role('student');
if (($user['must_change_password'] ?? false) === true) {
    header('Location: change_password.php');
    exit;
}

$attemptId = filter_input(
    INPUT_GET,
    'attempt_id',
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
if ($attemptId === false || $attemptId === null) {
    http_response_code(404);
    exit('Examination result not found.');
}

$pdo = require __DIR__ . '/../config/database.php';
$attempt = exam_fetch_attempt($pdo, $attemptId, (int) $user['id']);
if ($attempt === null) {
    http_response_code(404);
    exit('Examination result not found.');
}
if ($attempt['status'] === 'in_progress') {
    if ((int) $attempt['is_enrolled'] === 1 && (int) $attempt['is_available'] === 1) {
        header('Location: exam.php?attempt_id=' . (int) $attempt['id']);
        exit;
    }
    http_response_code(403);
    exit('This examination is not available to your account right now.');
}

$questionStatement = $pdo->prepare(
    'SELECT q.question_order, q.question_text, q.option_a, q.option_b, q.option_c, q.option_d,
            q.correct_option, q.explanation, a.selected_option
     FROM quiz_questions q
     LEFT JOIN quiz_attempt_answers a
        ON a.question_id = q.id AND a.attempt_id = :attempt_id
     WHERE q.quiz_id = :quiz_id
     ORDER BY q.question_order, q.id'
);
$questionStatement->execute([
    'attempt_id' => (int) $attempt['id'],
    'quiz_id' => (int) $attempt['quiz_id'],
]);
$questions = $questionStatement->fetchAll();
$score = (int) ($attempt['score'] ?? 0);
$totalQuestions = (int) ($attempt['total_questions'] ?? count($questions));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= class_management_escape($attempt['title']) ?> | Examination Result</title>
    <link rel="stylesheet" href="../assets/css/practice.css">
</head>
<body>
    <main class="class-management">
        <div class="manager-shell">
            <header class="manager-header">
                <div>
                    <p class="eyebrow"><?= class_management_escape($attempt['class_name']) ?></p>
                    <h1>Examination result</h1>
                    <p class="manager-subtitle"><?= class_management_escape($attempt['title']) ?></p>
                </div>
                <a class="secondary-button" href="dashboard.php">Student dashboard</a>
            </header>

            <section class="manager-panel exam-result-summary" aria-labelledby="result-heading">
                <p class="eyebrow">ATTEMPT <?= $attempt['status'] === 'submitted' ? 'SUBMITTED' : 'EXPIRED' ?></p>
                <h2 id="result-heading"><?= $score ?> / <?= $totalQuestions ?></h2>
                <p class="detail-description">
                    <?= $attempt['status'] === 'submitted'
                        ? 'Your examination was submitted and graded.'
                        : 'The examination deadline passed. Saved answers have been graded.' ?>
                </p>
                <p class="lecture-meta">
                    Started <?= class_management_escape(quiz_format_schedule_time($attempt['started_at'])) ?>
                    <?php if ($attempt['submitted_at'] !== null): ?>
                        <span aria-hidden="true">·</span>
                        Finished <?= class_management_escape(quiz_format_schedule_time($attempt['submitted_at'])) ?>
                    <?php endif; ?>
                </p>
            </section>

            <?php foreach ($questions as $index => $question): ?>
                <?php
                $selectedOption = $question['selected_option'];
                $isCorrect = $selectedOption !== null && $selectedOption === $question['correct_option'];
                $optionColumns = [
                    'A' => 'option_a',
                    'B' => 'option_b',
                    'C' => 'option_c',
                    'D' => 'option_d',
                ];
                ?>
                <section class="manager-panel exam-question exam-result-question">
                    <p class="eyebrow">QUESTION <?= $index + 1 ?></p>
                    <h2><?= class_management_escape($question['question_text']) ?></h2>
                    <ul class="exam-result-options">
                        <?php foreach ($optionColumns as $label => $column): ?>
                            <li class="<?= $label === $question['correct_option'] ? 'answer-correct' : '' ?><?= $label === $selectedOption && !$isCorrect ? ' answer-incorrect' : '' ?>">
                                <strong><?= $label ?>.</strong> <?= class_management_escape($question[$column]) ?>
                                <?php if ($label === $question['correct_option']): ?>
                                    <span>Correct answer</span>
                                <?php elseif ($label === $selectedOption): ?>
                                    <span>Your answer</span>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($selectedOption === null): ?>
                        <p class="class-notice class-notice-error">No answer saved.</p>
                    <?php endif; ?>
                    <p class="detail-description"><strong>Explanation:</strong> <?= class_management_escape($question['explanation']) ?></p>
                </section>
            <?php endforeach; ?>
        </div>
    </main>
</body>
</html>
