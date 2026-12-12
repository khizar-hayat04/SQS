<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/class_management.php';
require_once __DIR__ . '/../../includes/quiz_management.php';
require_once __DIR__ . '/../../includes/gemini_quiz.php';

$user = require_role('teacher', '../../index.php');
$teacherId = (int) $user['id'];
$pdo = require __DIR__ . '/../../config/database.php';
$csrfToken = class_management_csrf_token();
$lectures = quiz_available_lectures($pdo, $teacherId);
$errorMessage = '';
$selectedLectureId = filter_input(
    INPUT_GET,
    'lecture_id',
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$selectedLectureId = is_int($selectedLectureId) ? $selectedLectureId : 0;
$selectedCount = '5';
$selectedDifficulty = 'Mixed';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    class_management_require_csrf();
    $lectureId = filter_var($_POST['lecture_id'] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    $questionCount = filter_var($_POST['question_count'] ?? null, FILTER_VALIDATE_INT);
    $difficulty = $_POST['difficulty'] ?? null;
    $selectedLectureId = is_int($lectureId) ? $lectureId : 0;
    $selectedCount = is_int($questionCount) ? (string) $questionCount : '';
    $selectedDifficulty = is_string($difficulty) ? $difficulty : '';

    if (!is_int($lectureId)) {
        $errorMessage = 'Select one of your lectures with completed text extraction.';
    } elseif (!is_int($questionCount) || !in_array($questionCount, [5, 10, 15, 20], true)) {
        $errorMessage = 'Choose 5, 10, 15, or 20 questions.';
    } elseif (!is_string($difficulty) || !in_array($difficulty, ['Easy', 'Medium', 'Hard', 'Mixed'], true)) {
        $errorMessage = 'Choose a valid difficulty.';
    } else {
        $lecture = quiz_fetch_owned_lecture($pdo, $lectureId, $teacherId);
        if ($lecture === null) {
            $errorMessage = 'That lecture is unavailable or does not have completed extracted text.';
        } else {
            try {
                $questions = gemini_quiz_generate(
                    (string) $lecture['extracted_text'],
                    $questionCount,
                    $difficulty
                );
                $token = bin2hex(random_bytes(32));
                if (!isset($_SESSION['quiz_reviews']) || !is_array($_SESSION['quiz_reviews'])) {
                    $_SESSION['quiz_reviews'] = [];
                }
                foreach ($_SESSION['quiz_reviews'] as $oldToken => $oldReview) {
                    if (
                        !is_array($oldReview)
                        || !is_int($oldReview['created_at'] ?? null)
                        || time() - $oldReview['created_at'] > 7200
                    ) {
                        unset($_SESSION['quiz_reviews'][$oldToken]);
                    }
                }
                $_SESSION['quiz_reviews'][$token] = [
                    'teacher_id' => $teacherId,
                    'created_at' => time(),
                    'class_id' => (int) $lecture['class_id'],
                    'class_name' => (string) $lecture['class_name'],
                    'lecture_id' => (int) $lecture['id'],
                    'lecture_title' => (string) $lecture['title'],
                    'title' => mb_substr((string) $lecture['title'], 0, 144, 'UTF-8') . ' Quiz',
                    'question_count' => $questionCount,
                    'difficulty' => $difficulty,
                    'questions' => $questions,
                ];
                header('Location: review.php?token=' . rawurlencode($token));
                exit;
            } catch (QuizGenerationException $exception) {
                $errorMessage = $exception->getMessage();
            } catch (Throwable $exception) {
                error_log('Quiz generation failed: ' . $exception->getMessage());
                $errorMessage = 'The quiz could not be generated. Please try again.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Generate AI Quiz</title>
    <link rel="stylesheet" href="../../assets/css/practice.css">
</head>
<body>
    <main class="class-management">
        <div class="manager-shell narrow-shell">
            <header class="manager-header">
                <div>
                    <p class="eyebrow">TEACHER PORTAL</p>
                    <h1>Generate AI Quiz</h1>
                    <p class="manager-subtitle">Create editable draft questions from your lecture text.</p>
                </div>
                <a class="secondary-button" href="index.php">My Quizzes</a>
            </header>

            <?php if ($errorMessage !== ''): ?>
                <p class="class-notice class-notice-error" role="alert"><?= class_management_escape($errorMessage) ?></p>
            <?php endif; ?>

            <section class="manager-panel create-panel" aria-labelledby="generate-heading">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">SOURCE MATERIAL</p>
                        <h2 id="generate-heading">Quiz settings</h2>
                    </div>
                </div>
                <?php if ($lectures === []): ?>
                    <p class="empty-state">No lectures with completed text extraction are available. Upload a lecture and complete extraction first.</p>
                    <a class="secondary-button" href="../dashboard.php">Back to dashboard</a>
                <?php else: ?>
                    <form action="create.php" method="post" class="class-form">
                        <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                        <div class="field">
                            <label for="lecture-id">Lecture</label>
                            <select id="lecture-id" name="lecture_id" required>
                                <option value="">Select a lecture</option>
                                <?php foreach ($lectures as $lecture): ?>
                                    <option value="<?= (int) $lecture['id'] ?>"
                                        <?= $selectedLectureId === (int) $lecture['id'] ? 'selected' : '' ?>>
                                        <?= class_management_escape($lecture['class_name'] . ' — ' . $lecture['title']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-row">
                            <div class="field">
                                <label for="question-count">Number of questions</label>
                                <select id="question-count" name="question_count" required>
                                    <?php foreach (['5', '10', '15', '20'] as $count): ?>
                                        <option value="<?= $count ?>" <?= $selectedCount === $count ? 'selected' : '' ?>>
                                            <?= $count ?> questions
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field">
                                <label for="difficulty">Difficulty</label>
                                <select id="difficulty" name="difficulty" required>
                                    <?php foreach (['Easy', 'Medium', 'Hard', 'Mixed'] as $difficulty): ?>
                                        <option value="<?= class_management_escape($difficulty) ?>"
                                            <?= $selectedDifficulty === $difficulty ? 'selected' : '' ?>>
                                            <?= class_management_escape($difficulty) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <p class="detail-description">Lecture text is sent from the server to Google Gemini for generation. A source over 400 KB is rejected rather than silently shortened.</p>
                        <button class="login-button" type="submit">Generate questions</button>
                    </form>
                <?php endif; ?>
            </section>
        </div>
    </main>
</body>
</html>
