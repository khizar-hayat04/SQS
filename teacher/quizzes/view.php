<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/class_management.php';
require_once __DIR__ . '/../../includes/quiz_management.php';
require_once __DIR__ . '/../../includes/gemini_quiz.php';

$user = require_role('teacher', '../../index.php');
$teacherId = (int) $user['id'];
$quizId = quiz_requested_id();
$pdo = require __DIR__ . '/../../config/database.php';
$quiz = quiz_fetch_owned($pdo, $quizId, $teacherId);
if ($quiz === null) {
    http_response_code(404);
    exit('Quiz not found.');
}

$csrfToken = class_management_csrf_token();
$questions = quiz_fetch_questions($pdo, $quizId);
$pageError = '';
$pageMessage = '';
$pendingSchedule = quiz_pending_schedule($quizId, $teacherId);
$scheduleStartInput = quiz_schedule_input_value($quiz['scheduled_start']);
$scheduleEndInput = quiz_schedule_input_value($quiz['scheduled_end']);
$durationInput = (string) $quiz['duration_minutes'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    class_management_require_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'review_schedule') {
        unset($_SESSION['quiz_schedule_confirmations'][$quizId]);
        $pendingSchedule = null;
        $scheduleStartInput = is_string($_POST['scheduled_start'] ?? null)
            ? $_POST['scheduled_start']
            : '';
        $scheduleEndInput = is_string($_POST['scheduled_end'] ?? null)
            ? $_POST['scheduled_end']
            : '';
        [$schedule, $scheduleError] = quiz_validate_schedule($scheduleStartInput, $scheduleEndInput);
        $durationInput = is_string($_POST['duration_minutes'] ?? null)
            ? $_POST['duration_minutes']
            : '';
        [$durationMinutes, $durationError] = quiz_validate_duration($durationInput);
        $freshQuiz = quiz_fetch_owned($pdo, $quizId, $teacherId);
        if ($freshQuiz === null) {
            http_response_code(404);
            exit('Quiz not found.');
        }
        $questionCountStatement = $pdo->prepare(
            'SELECT COUNT(*) FROM quiz_questions WHERE quiz_id = :quiz_id'
        );
        $questionCountStatement->execute(['quiz_id' => $quizId]);
        if ($scheduleError !== null || $durationError !== null) {
            $pageError = $scheduleError ?? $durationError;
        } elseif ((int) $questionCountStatement->fetchColumn() < 1) {
            $pageError = 'Add at least one question before publishing this quiz.';
        } else {
            $_SESSION['quiz_schedule_confirmations'][$quizId] = [
                'teacher_id' => $teacherId,
                'created_at' => time(),
                'start' => $schedule['start'],
                'end' => $schedule['end'],
                'duration_minutes' => $durationMinutes,
            ];
            $pendingSchedule = quiz_pending_schedule($quizId, $teacherId);
            $pageMessage = 'Review the schedule below, then confirm publishing.';
        }
    } elseif ($action === 'publish') {
        [$schedule, $scheduleError] = quiz_validate_schedule(
            $_POST['scheduled_start'] ?? null,
            $_POST['scheduled_end'] ?? null
        );
        [$durationMinutes, $durationError] = quiz_validate_duration(
            $_POST['duration_minutes'] ?? null
        );
        $durationInput = is_string($_POST['duration_minutes'] ?? null)
            ? $_POST['duration_minutes']
            : '';
        $pendingSchedule = quiz_pending_schedule($quizId, $teacherId);
        $freshQuiz = quiz_fetch_owned($pdo, $quizId, $teacherId);
        if ($freshQuiz === null) {
            http_response_code(404);
            exit('Quiz not found.');
        }
        $questionCountStatement = $pdo->prepare(
            'SELECT COUNT(*) FROM quiz_questions WHERE quiz_id = :quiz_id'
        );
        $questionCountStatement->execute(['quiz_id' => $quizId]);
        if (
            $scheduleError !== null
            || $durationError !== null
            || $pendingSchedule === null
            || !hash_equals((string) ($pendingSchedule['start'] ?? ''), (string) ($schedule['start'] ?? ''))
            || !hash_equals((string) ($pendingSchedule['end'] ?? ''), (string) ($schedule['end'] ?? ''))
            || (int) ($pendingSchedule['duration_minutes'] ?? 0) !== $durationMinutes
        ) {
            $pageError = $scheduleError ?? $durationError ?? 'Review and confirm this schedule before publishing.';
        } elseif ((int) $questionCountStatement->fetchColumn() < 1) {
            $pageError = 'Add at least one question before publishing this quiz.';
        } else {
            try {
                $publish = $pdo->prepare(
                    'UPDATE quizzes q
                     INNER JOIN classes c ON c.id = q.class_id
                     SET q.status = \'published\',
                         q.scheduled_start = :scheduled_start,
                         q.scheduled_end = :scheduled_end,
                         q.duration_minutes = :duration_minutes
                     WHERE q.id = :quiz_id AND c.teacher_id = :teacher_id'
                );
                $publish->execute([
                    'scheduled_start' => $schedule['start'],
                    'scheduled_end' => $schedule['end'],
                    'duration_minutes' => $durationMinutes,
                    'quiz_id' => $quizId,
                    'teacher_id' => $teacherId,
                ]);
                unset($_SESSION['quiz_schedule_confirmations'][$quizId]);
                $_SESSION['quiz_flash'] = 'Quiz published with the selected schedule.';
                header('Location: view.php?quiz_id=' . $quizId);
                exit;
            } catch (PDOException $exception) {
                error_log('Quiz publishing failed: ' . $exception->getMessage());
                $pageError = 'The quiz could not be published. Please try again.';
            }
        }
    } elseif ($action === 'unpublish') {
        $freshQuiz = quiz_fetch_owned($pdo, $quizId, $teacherId);
        if ($freshQuiz === null) {
            http_response_code(404);
            exit('Quiz not found.');
        }
        try {
            $unpublish = $pdo->prepare(
                'UPDATE quizzes q
                 INNER JOIN classes c ON c.id = q.class_id
                 SET q.status = \'draft\', q.scheduled_start = NULL, q.scheduled_end = NULL
                 WHERE q.id = :quiz_id AND c.teacher_id = :teacher_id'
            );
            $unpublish->execute([
                'quiz_id' => $quizId,
                'teacher_id' => $teacherId,
            ]);
            unset($_SESSION['quiz_schedule_confirmations'][$quizId]);
            $_SESSION['quiz_flash'] = 'Quiz unpublished and returned to draft.';
            header('Location: view.php?quiz_id=' . $quizId);
            exit;
        } catch (PDOException $exception) {
            error_log('Quiz unpublishing failed: ' . $exception->getMessage());
            $pageError = 'The quiz could not be unpublished. Please try again.';
        }
    } elseif ($action === 'cancel_schedule') {
        unset($_SESSION['quiz_schedule_confirmations'][$quizId]);
        header('Location: view.php?quiz_id=' . $quizId);
        exit;
    } elseif ($action === 'regenerate') {
        $lecture = quiz_fetch_owned_lecture($pdo, (int) $quiz['lecture_id'], $teacherId);
        if ($lecture === null || (int) $lecture['class_id'] !== (int) $quiz['class_id']) {
            $pageError = 'The source lecture is no longer available to your account.';
        } else {
            try {
                $generatedQuestions = gemini_quiz_generate(
                    (string) $lecture['extracted_text'],
                    (int) $quiz['question_count'],
                    (string) $quiz['difficulty']
                );
                $pdo->beginTransaction();
                if (!quiz_lock_for_question_edit($pdo, $quizId, $teacherId)) {
                    $pdo->rollBack();
                    $pageError = 'Questions cannot be changed after a student has started this quiz.';
                } else {
                    quiz_replace_questions($pdo, $quizId, $generatedQuestions);
                    $pdo->commit();
                    $_SESSION['quiz_flash'] = 'Questions regenerated. Review the saved draft.';
                    header('Location: view.php?quiz_id=' . $quizId);
                    exit;
                }
            } catch (QuizGenerationException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $pageError = $exception->getMessage();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Saved quiz regeneration failed: ' . $exception->getMessage());
                $pageError = 'Questions could not be regenerated. Please try again.';
            }
        }
    } elseif ($action === 'save' || isset($_POST['delete_question'])) {
        [$normalizedQuestions, $validationError] = quiz_normalize_questions($_POST['questions'] ?? null);
        [$title, $titleError] = quiz_validate_title($_POST['title'] ?? null);
        $difficulty = $_POST['difficulty'] ?? null;
        if (
            $validationError !== null
            || $titleError !== null
            || !is_string($difficulty)
            || !in_array($difficulty, ['Easy', 'Medium', 'Hard', 'Mixed'], true)
        ) {
            $pageError = $validationError ?? $titleError ?? 'Choose a valid difficulty.';
        } elseif (isset($_POST['delete_question'])) {
            $deleteIndex = filter_var($_POST['delete_question'], FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0],
            ]);
            if (!is_int($deleteIndex) || !isset($normalizedQuestions[$deleteIndex])) {
                $pageError = 'The selected question could not be removed.';
            } elseif (count($normalizedQuestions) <= 1) {
                $pageError = 'A quiz must contain at least one question.';
            } else {
                unset($normalizedQuestions[$deleteIndex]);
                $normalizedQuestions = array_values($normalizedQuestions);
            }
        } else {
            $normalizedQuestions = array_values($normalizedQuestions);
        }

        if ($pageError === '') {
            try {
                $pdo->beginTransaction();
                if (!quiz_lock_for_question_edit($pdo, $quizId, $teacherId)) {
                    $pdo->rollBack();
                    $pageError = 'Quiz questions cannot be changed after a student has started this quiz.';
                } else {
                    $updateQuiz = $pdo->prepare(
                        'UPDATE quizzes
                         SET title = :title, difficulty = :difficulty
                         WHERE id = :quiz_id'
                    );
                    $updateQuiz->execute([
                        'title' => $title,
                        'difficulty' => $difficulty,
                        'quiz_id' => $quizId,
                    ]);
                    quiz_replace_questions($pdo, $quizId, $normalizedQuestions);
                    $pdo->commit();
                    $_SESSION['quiz_flash'] = isset($_POST['delete_question'])
                        ? 'Question removed from the draft.'
                        : 'Quiz draft updated.';
                    header('Location: view.php?quiz_id=' . $quizId);
                    exit;
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Quiz draft update failed: ' . $exception->getMessage());
                $pageError = 'The quiz draft could not be updated. Please try again.';
            }
        }
    } else {
        $pageError = 'Choose a valid quiz action.';
    }
}

if ($pageError === '') {
    $quiz = quiz_fetch_owned($pdo, $quizId, $teacherId);
    $questions = quiz_fetch_questions($pdo, $quizId);
}
$flashMessage = $_SESSION['quiz_flash'] ?? '';
unset($_SESSION['quiz_flash']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= class_management_escape($quiz['title']) ?> | Manage Quiz</title>
    <link rel="stylesheet" href="../../assets/css/practice.css">
    <script src="../../assets/js/classes.js" defer></script>
</head>
<body>
    <main class="class-management">
        <div class="manager-shell">
            <header class="manager-header">
                <div>
                    <p class="eyebrow">QUIZ · <?= class_management_escape($quiz['class_name']) ?></p>
                    <h1><?= class_management_escape($quiz['title']) ?></h1>
                    <p class="manager-subtitle">Source lecture: <?= class_management_escape($quiz['lecture_title']) ?></p>
                </div>
                <a class="secondary-button" href="index.php">Back to quizzes</a>
            </header>

            <?php if (is_string($flashMessage) && $flashMessage !== ''): ?>
                <p class="class-notice class-notice-success" role="status"><?= class_management_escape($flashMessage) ?></p>
            <?php endif; ?>
            <?php if ($pageError !== ''): ?>
                <p class="class-notice class-notice-error" role="alert"><?= class_management_escape($pageError) ?></p>
            <?php endif; ?>

            <section class="manager-panel create-panel" aria-labelledby="schedule-heading">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">PUBLISHING</p>
                        <h2 id="schedule-heading">Quiz availability</h2>
                    </div>
                    <span class="quiz-status quiz-status-<?= strtolower(class_management_escape($quiz['availability_status'])) ?>">
                        <?= class_management_escape($quiz['availability_status']) ?>
                    </span>
                </div>
                <?php if ($quiz['status'] === 'published' && $quiz['scheduled_start'] !== null && $quiz['scheduled_end'] !== null): ?>
                    <p class="detail-description">
                        Scheduled from <?= class_management_escape(quiz_format_schedule_time($quiz['scheduled_start'])) ?>
                        until <?= class_management_escape(quiz_format_schedule_time($quiz['scheduled_end'])) ?>.
                    </p>
                <?php else: ?>
                    <p class="detail-description">This quiz is a draft and is not visible to students.</p>
                <?php endif; ?>

                <?php if ($pendingSchedule !== null): ?>
                    <div class="schedule-confirmation">
                        <p class="eyebrow">CONFIRM SCHEDULE</p>
                        <p>
                            Students will be able to open this quiz from
                            <strong><?= class_management_escape(quiz_format_schedule_time($pendingSchedule['start'])) ?></strong>
                            until
                            <strong><?= class_management_escape(quiz_format_schedule_time($pendingSchedule['end'])) ?></strong>.
                        </p>
                        <p>Each student will have <strong><?= (int) $pendingSchedule['duration_minutes'] ?> minutes</strong> after starting. Their attempt must still end by the scheduled closing time.</p>
                        <p class="detail-description">Confirming makes the quiz available only to students enrolled in this class during that time.</p>
                        <div class="class-actions">
                            <form action="view.php?quiz_id=<?= $quizId ?>" method="post">
                                <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                                <input type="hidden" name="scheduled_start" value="<?= class_management_escape(str_replace(' ', 'T', substr($pendingSchedule['start'], 0, 16))) ?>">
                                <input type="hidden" name="scheduled_end" value="<?= class_management_escape(str_replace(' ', 'T', substr($pendingSchedule['end'], 0, 16))) ?>">
                                <input type="hidden" name="duration_minutes" value="<?= (int) $pendingSchedule['duration_minutes'] ?>">
                                <button class="login-button" type="submit" name="action" value="publish">Confirm and publish</button>
                            </form>
                            <form action="view.php?quiz_id=<?= $quizId ?>" method="post">
                                <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                                <button class="secondary-button" type="submit" name="action" value="cancel_schedule">Cancel confirmation</button>
                            </form>
                        </div>
                    </div>
                <?php endif; ?>

                <form action="view.php?quiz_id=<?= $quizId ?>" method="post" class="class-form schedule-form">
                    <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                    <div class="form-row">
                        <div class="field">
                            <label for="scheduled-start">Examination start</label>
                            <input id="scheduled-start" name="scheduled_start" type="datetime-local"
                                   value="<?= class_management_escape($scheduleStartInput) ?>" required>
                        </div>
                        <div class="field">
                            <label for="scheduled-end">Examination end</label>
                            <input id="scheduled-end" name="scheduled_end" type="datetime-local"
                                   value="<?= class_management_escape($scheduleEndInput) ?>" required>
                        </div>
                    </div>
                    <div class="field">
                        <label for="duration-minutes">Individual examination duration (minutes)</label>
                        <input id="duration-minutes" name="duration_minutes" type="number" min="1" max="1440"
                               value="<?= class_management_escape($durationInput) ?>" required>
                        <p class="detail-description">Each student's timer will start when they begin. A student's attempt will not extend past the scheduled end time. Enter 1–1,440 minutes.</p>
                    </div>
                    <button class="secondary-button" type="submit" name="action" value="review_schedule">
                        <?= $quiz['status'] === 'published' ? 'Review schedule change' : 'Review schedule and publish' ?>
                    </button>
                </form>

                <?php if ($quiz['status'] === 'published'): ?>
                    <form action="view.php?quiz_id=<?= $quizId ?>" method="post" class="schedule-unpublish-form"
                          data-confirm="Unpublish this quiz? Students will no longer be able to open it.">
                        <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                        <button class="danger-button" type="submit" name="action" value="unpublish">Unpublish quiz</button>
                    </form>
                <?php endif; ?>
            </section>

            <form action="view.php?quiz_id=<?= $quizId ?>" method="post" class="class-form">
                <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                <section class="manager-panel create-panel" aria-labelledby="quiz-details-heading">
                    <div class="panel-heading">
                        <div>
                            <p class="eyebrow">DRAFT DETAILS</p>
                            <h2 id="quiz-details-heading">Quiz information</h2>
                        </div>
                        <span class="class-count"><?= count($questions) ?> questions</span>
                    </div>
                    <div class="form-row">
                        <div class="field">
                            <label for="quiz-title">Title</label>
                            <input id="quiz-title" name="title" type="text" maxlength="150"
                                   value="<?= class_management_escape($quiz['title']) ?>" required>
                        </div>
                        <div class="field">
                            <label for="quiz-difficulty">Difficulty</label>
                            <select id="quiz-difficulty" name="difficulty" required>
                                <?php foreach (['Easy', 'Medium', 'Hard', 'Mixed'] as $difficulty): ?>
                                    <option value="<?= class_management_escape($difficulty) ?>"
                                        <?= $quiz['difficulty'] === $difficulty ? 'selected' : '' ?>>
                                        <?= class_management_escape($difficulty) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </section>

                <?php foreach ($questions as $index => $question): ?>
                    <section class="manager-panel create-panel quiz-question" aria-labelledby="question-<?= $index + 1 ?>">
                        <div class="panel-heading">
                            <div>
                                <p class="eyebrow">QUESTION <?= $index + 1 ?></p>
                                <h2 id="question-<?= $index + 1 ?>">Question details</h2>
                            </div>
                            <button class="danger-button" type="submit" name="delete_question" value="<?= (int) $index ?>"
                                    formnovalidate>Remove question</button>
                        </div>
                        <div class="field">
                            <label for="question-<?= $index ?>">Question</label>
                            <textarea id="question-<?= $index ?>" name="questions[<?= (int) $index ?>][question]"
                                      rows="3" maxlength="2000" required><?= class_management_escape($question['question']) ?></textarea>
                        </div>
                        <div class="form-row">
                            <?php foreach (['A', 'B', 'C', 'D'] as $option): ?>
                                <div class="field">
                                    <label for="question-<?= $index ?>-option-<?= $option ?>">Option <?= $option ?></label>
                                    <input id="question-<?= $index ?>-option-<?= $option ?>"
                                           name="questions[<?= (int) $index ?>][options][<?= $option ?>]"
                                           type="text" maxlength="500"
                                           value="<?= class_management_escape($question['options'][$option]) ?>" required>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="form-row">
                            <div class="field">
                                <label for="question-<?= $index ?>-correct">Correct answer</label>
                                <select id="question-<?= $index ?>-correct"
                                        name="questions[<?= (int) $index ?>][correct_answer]" required>
                                    <?php foreach (['A', 'B', 'C', 'D'] as $option): ?>
                                        <option value="<?= $option ?>"
                                            <?= $question['correct_answer'] === $option ? 'selected' : '' ?>>
                                            <?= $option ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field">
                                <label for="question-<?= $index ?>-explanation">Explanation</label>
                                <textarea id="question-<?= $index ?>-explanation"
                                          name="questions[<?= (int) $index ?>][explanation]"
                                          rows="3" maxlength="2000" required><?= class_management_escape($question['explanation']) ?></textarea>
                            </div>
                        </div>
                    </section>
                <?php endforeach; ?>

                <div class="class-actions quiz-page-actions">
                    <button class="secondary-button" type="submit" name="action" value="regenerate"
                            formnovalidate data-confirm="Regenerate all questions? Existing question edits will be replaced.">Regenerate questions</button>
                    <button class="login-button" type="submit" name="action" value="save">Save draft changes</button>
                </div>
            </form>
        </div>
    </main>
</body>
</html>
