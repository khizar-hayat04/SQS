<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/class_management.php';
require_once __DIR__ . '/../../includes/quiz_management.php';
require_once __DIR__ . '/../../includes/gemini_quiz.php';

$user = require_role('teacher', '../../index.php');
$teacherId = (int) $user['id'];
$pdo = require __DIR__ . '/../../config/database.php';
$token = $_GET['token'] ?? '';
$token = is_string($token) ? $token : '';
$review = quiz_load_review($token, $teacherId);

if ($review === null) {
    http_response_code(404);
    exit('This quiz review has expired or is unavailable. Generate the quiz again.');
}

$csrfToken = class_management_csrf_token();
$pageError = '';
$pageMessage = '';
$questions = $review['questions'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    class_management_require_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'regenerate') {
        $requestedDifficulty = $_POST['difficulty'] ?? $review['difficulty'];
        [$requestedTitle, $titleError] = quiz_validate_title($_POST['title'] ?? $review['title']);
        if (
            !is_string($requestedDifficulty)
            || !in_array($requestedDifficulty, ['Easy', 'Medium', 'Hard', 'Mixed'], true)
            || $titleError !== null
        ) {
            $pageError = $titleError ?? 'Choose a valid difficulty.';
        }

        $lecture = $pageError === ''
            ? quiz_fetch_owned_lecture($pdo, (int) $review['lecture_id'], $teacherId)
            : null;
        if ($pageError === '' && ($lecture === null || (int) $lecture['class_id'] !== (int) $review['class_id'])) {
            $pageError = 'The source lecture is no longer available to your account.';
        } elseif ($pageError === '') {
            try {
                $questions = gemini_quiz_generate(
                    (string) $lecture['extracted_text'],
                    (int) $review['question_count'],
                    $requestedDifficulty
                );
                $_SESSION['quiz_reviews'][$token]['questions'] = $questions;
                $_SESSION['quiz_reviews'][$token]['title'] = $requestedTitle;
                $_SESSION['quiz_reviews'][$token]['difficulty'] = $requestedDifficulty;
                $review['questions'] = $questions;
                $review['title'] = $requestedTitle;
                $review['difficulty'] = $requestedDifficulty;
                $pageMessage = 'Questions regenerated. Review them before saving the draft.';
            } catch (QuizGenerationException $exception) {
                $pageError = $exception->getMessage();
            } catch (Throwable $exception) {
                error_log('Quiz regeneration failed: ' . $exception->getMessage());
                $pageError = 'Questions could not be regenerated. Please try again.';
            }
        }
    } elseif ($action === 'save_review' || $action === 'save_draft' || isset($_POST['delete_question'])) {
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
                $_SESSION['quiz_reviews'][$token]['questions'] = $normalizedQuestions;
                $_SESSION['quiz_reviews'][$token]['title'] = $title;
                $_SESSION['quiz_reviews'][$token]['difficulty'] = $difficulty;
                $questions = $normalizedQuestions;
                $review['questions'] = $questions;
                $review['title'] = $title;
                $review['difficulty'] = $difficulty;
                $pageMessage = 'Question removed from this review.';
            }
        } elseif ($action === 'save_review') {
            $_SESSION['quiz_reviews'][$token]['questions'] = $normalizedQuestions;
            $_SESSION['quiz_reviews'][$token]['title'] = $title;
            $_SESSION['quiz_reviews'][$token]['difficulty'] = $difficulty;
            $questions = $normalizedQuestions;
            $review['questions'] = $questions;
            $review['title'] = $title;
            $review['difficulty'] = $difficulty;
            $pageMessage = 'Review changes saved for this session.';
        } else {
            $lecture = quiz_fetch_owned_lecture($pdo, (int) $review['lecture_id'], $teacherId);
            if ($lecture === null || (int) $lecture['class_id'] !== (int) $review['class_id']) {
                $pageError = 'The source lecture is no longer available to your account.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $insertQuiz = $pdo->prepare(
                        'INSERT INTO quizzes
                            (class_id, lecture_id, created_by, title, difficulty, question_count, status)
                         VALUES
                            (:class_id, :lecture_id, :created_by, :title, :difficulty, :question_count, \'draft\')'
                    );
                    $insertQuiz->execute([
                        'class_id' => (int) $lecture['class_id'],
                        'lecture_id' => (int) $lecture['id'],
                        'created_by' => $teacherId,
                        'title' => $title,
                        'difficulty' => $difficulty,
                        'question_count' => (int) $review['question_count'],
                    ]);
                    $quizId = (int) $pdo->lastInsertId();
                    quiz_insert_questions($pdo, $quizId, $normalizedQuestions);
                    $pdo->commit();
                    unset($_SESSION['quiz_reviews'][$token]);
                    $_SESSION['quiz_flash'] = 'Quiz draft saved.';
                    header('Location: view.php?quiz_id=' . $quizId);
                    exit;
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Quiz draft could not be saved: ' . $exception->getMessage());
                    $pageError = 'The quiz draft could not be saved. Please try again.';
                }
            }
        }
    } else {
        $pageError = 'Choose a valid quiz action.';
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Review Quiz | <?= class_management_escape($review['title']) ?></title>
    <link rel="stylesheet" href="../../assets/css/practice.css">
</head>
<body>
    <main class="class-management">
        <div class="manager-shell">
            <header class="manager-header">
                <div>
                    <p class="eyebrow">AI QUIZ REVIEW</p>
                    <h1>Review questions</h1>
                    <p class="manager-subtitle">
                        <?= class_management_escape($review['class_name']) ?> ·
                        <?= class_management_escape($review['lecture_title']) ?>
                    </p>
                </div>
                <a class="secondary-button" href="index.php">My Quizzes</a>
            </header>

            <?php if ($pageError !== ''): ?>
                <p class="class-notice class-notice-error" role="alert"><?= class_management_escape($pageError) ?></p>
            <?php endif; ?>
            <?php if ($pageMessage !== ''): ?>
                <p class="class-notice class-notice-success" role="status"><?= class_management_escape($pageMessage) ?></p>
            <?php endif; ?>
            <p class="detail-description">Review every question and answer. Generated content may need correction before use.</p>

            <form action="review.php?token=<?= rawurlencode($token) ?>" method="post" class="class-form">
                <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                <section class="manager-panel create-panel" aria-labelledby="quiz-details-heading">
                    <div class="panel-heading">
                        <div>
                            <p class="eyebrow">DRAFT DETAILS</p>
                            <h2 id="quiz-details-heading">Quiz information</h2>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="field">
                            <label for="quiz-title">Title</label>
                            <input id="quiz-title" name="title" type="text" maxlength="150"
                                   value="<?= class_management_escape($review['title']) ?>" required>
                        </div>
                        <div class="field">
                            <label for="quiz-difficulty">Difficulty</label>
                            <select id="quiz-difficulty" name="difficulty" required>
                                <?php foreach (['Easy', 'Medium', 'Hard', 'Mixed'] as $difficulty): ?>
                                    <option value="<?= class_management_escape($difficulty) ?>"
                                        <?= $review['difficulty'] === $difficulty ? 'selected' : '' ?>>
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
                    <button class="secondary-button" type="submit" name="action" value="save_review">Save review changes</button>
                    <button class="secondary-button" type="submit" name="action" value="regenerate"
                            formnovalidate data-confirm="Regenerate all questions? Unsaved edits will be discarded.">Regenerate all questions</button>
                    <button class="login-button" type="submit" name="action" value="save_draft">Save as draft</button>
                </div>
            </form>
        </div>
    </main>
</body>
</html>
