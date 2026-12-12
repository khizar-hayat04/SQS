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
$isAjaxRequest = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';

$attemptId = filter_input(
    INPUT_GET,
    'attempt_id',
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
if ($attemptId === false || $attemptId === null) {
    http_response_code(404);
    exit('Examination not found.');
}

$pdo = require __DIR__ . '/../config/database.php';
$attempt = exam_fetch_attempt($pdo, $attemptId, (int) $user['id']);
if ($attempt === null) {
    http_response_code(404);
    if ($isAjaxRequest) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Examination not found.']);
        exit;
    }
    exit('Examination not found.');
}
if (in_array($attempt['status'], ['submitted', 'expired'], true)) {
    if ($isAjaxRequest) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'status' => $attempt['status'],
            'redirect' => 'result.php?attempt_id=' . (int) $attempt['id'],
        ]);
        exit;
    }
    header('Location: result.php?attempt_id=' . (int) $attempt['id']);
    exit;
}
if ((int) $attempt['is_enrolled'] !== 1 || (int) $attempt['is_available'] !== 1) {
    http_response_code(403);
    if ($isAjaxRequest) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'This examination is not available to your account right now.']);
        exit;
    }
    exit('This examination is not available to your account right now.');
}

$csrfToken = class_management_csrf_token();
$pageError = '';
$pageMessage = $_SESSION['exam_flash'] ?? '';
unset($_SESSION['exam_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    class_management_require_csrf();
    $action = $_POST['action'] ?? '';
    if (!in_array($action, ['save_answers', 'submit_attempt'], true)) {
        http_response_code(400);
        exit('Invalid examination action.');
    }

    try {
        $status = exam_save_answers(
            $pdo,
            (int) $attempt['id'],
            (int) $user['id'],
            $_POST['answers'] ?? [],
            $action === 'submit_attempt'
        );
        if ($isAjaxRequest) {
            header('Content-Type: application/json; charset=utf-8');
            if ($status === 'in_progress') {
                echo json_encode(['status' => 'saved']);
                exit;
            }
            if (in_array($status, ['submitted', 'expired'], true)) {
                echo json_encode([
                    'status' => $status,
                    'redirect' => 'result.php?attempt_id=' . (int) $attempt['id'],
                ]);
                exit;
            }
            http_response_code(403);
            echo json_encode(['error' => 'This examination is no longer available.']);
            exit;
        }
        if (in_array($status, ['submitted', 'expired'], true)) {
            header('Location: result.php?attempt_id=' . (int) $attempt['id']);
            exit;
        }
        if ($status === 'in_progress') {
            $_SESSION['exam_flash'] = 'Your answers have been saved.';
            header('Location: exam.php?attempt_id=' . (int) $attempt['id']);
            exit;
        }
        http_response_code(403);
        exit('This examination is no longer available to your account.');
    } catch (InvalidArgumentException $exception) {
        if ($isAjaxRequest) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => $exception->getMessage()]);
            exit;
        }
        $pageError = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('Examination answers could not be saved: ' . $exception->getMessage());
        if ($isAjaxRequest) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Your answers could not be saved. Please try again.']);
            exit;
        }
        $pageError = 'Your answers could not be saved. Please try again.';
    }
}

$questions = exam_fetch_questions($pdo, (int) $attempt['quiz_id'], (int) $attempt['id']);
if ($questions === []) {
    http_response_code(409);
    exit('This quiz currently has no questions. Contact your teacher for assistance.');
}

$remainingSeconds = max(0, (int) $attempt['deadline_epoch'] - (int) $attempt['now_epoch']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= class_management_escape($attempt['title']) ?> | Examination</title>
    <link rel="stylesheet" href="../assets/css/practice.css">
</head>
<body>
    <main class="class-management exam-page">
        <div class="manager-shell">
            <header class="manager-header exam-header">
                <div>
                    <p class="eyebrow"><?= class_management_escape($attempt['class_name']) ?></p>
                    <h1><?= class_management_escape($attempt['title']) ?></h1>
                    <p class="manager-subtitle"><?= count($questions) ?> questions · <?= class_management_escape(quiz_format_duration($attempt['duration_minutes'])) ?></p>
                </div>
                <div class="exam-timer-panel" role="timer" aria-live="polite">
                    <span>Time remaining</span>
                    <strong id="exam-countdown"
                            data-remaining-seconds="<?= $remainingSeconds ?>"
                            data-server-now-epoch="<?= (int) $attempt['now_epoch'] ?>"
                            data-deadline-epoch="<?= (int) $attempt['deadline_epoch'] ?>">--:--</strong>
                </div>
            </header>

            <?php if ($pageError !== ''): ?>
                <p class="class-notice class-notice-error" role="alert"><?= class_management_escape($pageError) ?></p>
            <?php endif; ?>
            <?php if (is_string($pageMessage) && $pageMessage !== ''): ?>
                <p class="class-notice class-notice-success" role="status"><?= class_management_escape($pageMessage) ?></p>
            <?php endif; ?>

            <aside class="exam-webcam-panel" aria-labelledby="exam-webcam-heading">
                <header class="exam-webcam-heading">
                    <div>
                        <p class="eyebrow">LIVE SUPERVISION</p>
                        <h2 id="exam-webcam-heading">Webcam</h2>
                    </div>
                    <span id="ai-monitoring-indicator" class="exam-monitoring-indicator" data-state="starting" role="status">
                        AI Monitoring Starting
                    </span>
                </header>
                <video id="exam-webcam-preview" class="webcam-preview" autoplay muted playsinline aria-label="Live webcam preview"></video>
                <p id="exam-webcam-status" class="webcam-status" role="status">Connecting to your camera and starting face detection…</p>
                <p id="exam-face-status" class="webcam-status">Face detection is starting.</p>
                <p id="exam-webcam-warning" class="exam-webcam-warning" role="alert" hidden></p>
                <button id="exam-webcam-retry" class="secondary-button" type="button" hidden>Reconnect webcam</button>
                <p id="monitoring-connection-status" class="exam-webcam-warning" role="alert" hidden>Monitoring events could not be sent. The examination is paused until the connection is restored.</p>
            </aside>

            <p id="answer-save-status" class="webcam-status" role="status" aria-live="polite"></p>
            <div id="exam-content" hidden>
            <form id="exam-answer-form"
                  action="exam.php?attempt_id=<?= (int) $attempt['id'] ?>"
                  method="post"
                  data-attempt-id="<?= (int) $attempt['id'] ?>"
                  data-csrf-token="<?= class_management_escape($csrfToken) ?>">
                <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                <?php foreach ($questions as $index => $question): ?>
                    <section class="manager-panel exam-question" aria-labelledby="question-<?= (int) $question['id'] ?>">
                        <div class="panel-heading">
                            <div>
                                <p class="eyebrow">QUESTION <?= $index + 1 ?> OF <?= count($questions) ?></p>
                                <h2 id="question-<?= (int) $question['id'] ?>"><?= class_management_escape($question['question_text']) ?></h2>
                            </div>
                        </div>
                        <fieldset class="exam-options">
                            <legend class="visually-hidden">Choose one answer</legend>
                            <?php foreach (['A' => 'option_a', 'B' => 'option_b', 'C' => 'option_c', 'D' => 'option_d'] as $label => $optionColumn): ?>
                                <label class="exam-option">
                                    <input type="radio" name="answers[<?= (int) $question['id'] ?>]"
                                           value="<?= $label ?>"
                                           <?= $question['selected_option'] === $label ? 'checked' : '' ?>>
                                    <span><strong><?= $label ?>.</strong> <?= class_management_escape($question[$optionColumn]) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </fieldset>
                    </section>
                <?php endforeach; ?>
                <div class="exam-actions">
                    <button class="secondary-button" type="submit" name="action" value="save_answers">Save answers</button>
                    <button id="submit-exam" class="danger-button" type="submit" name="action" value="submit_attempt" formnovalidate>
                        Submit Examination
                    </button>
                </div>
            </form>
            </div>
            <noscript><p class="class-notice class-notice-error">JavaScript is required for mandatory webcam supervision and face detection.</p></noscript>
        </div>
    </main>
    <script type="module">
        import('../assets/js/exam.js').catch((error) => {
            console.error('Examination webcam supervision could not be loaded.', error);
            const status = document.getElementById('exam-webcam-status');
            const timer = document.getElementById('exam-countdown');
            if (status) {
                status.textContent = 'Webcam supervision could not load. Check your internet connection and refresh to resume.';
            }
            if (timer) {
                timer.textContent = 'Unavailable';
            }
        });
    </script>
</body>
</html>
