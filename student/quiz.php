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

$quizId = quiz_requested_id();
$pdo = require __DIR__ . '/../config/database.php';
$csrfToken = class_management_csrf_token();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    class_management_require_csrf();
    $action = $_POST['action'] ?? '';
    if (in_array($action, ['webcam_ready', 'webcam_not_ready'], true)) {
        header('Content-Type: application/json; charset=utf-8');
        if ($action === 'webcam_not_ready') {
            unset($_SESSION['webcam_preflight']);
            http_response_code(204);
            exit;
        }

        $preflightQuiz = quiz_fetch_student_access($pdo, $quizId, (int) $user['id']);
        if ($preflightQuiz === null) {
            http_response_code(403);
            echo json_encode(['error' => 'This examination is no longer available.']);
            exit;
        }
        $_SESSION['webcam_preflight'] = [
            'quiz_id' => $quizId,
            'user_id' => (int) $user['id'],
            'expires_at' => time() + 60,
        ];
        http_response_code(204);
        exit;
    }

    if ($action === 'start_exam') {
        $preflight = $_SESSION['webcam_preflight'] ?? null;
        unset($_SESSION['webcam_preflight']);
        if (
            !is_array($preflight)
            || (int) ($preflight['quiz_id'] ?? 0) !== $quizId
            || (int) ($preflight['user_id'] ?? 0) !== (int) $user['id']
            || (int) ($preflight['expires_at'] ?? 0) < time()
        ) {
            http_response_code(403);
            exit('Enable and verify your webcam before starting the examination.');
        }

        try {
            $attempt = exam_start_or_resume($pdo, $quizId, (int) $user['id']);
        } catch (Throwable $exception) {
            error_log('Student examination attempt could not be started: ' . $exception->getMessage());
            http_response_code(500);
            exit('The examination could not be started. Please try again or contact your teacher.');
        }

        if ($attempt['status'] === 'in_progress') {
            header('Location: exam.php?attempt_id=' . (int) $attempt['attempt_id']);
            exit;
        }
        if (in_array($attempt['status'], ['submitted', 'expired'], true)) {
            header('Location: result.php?attempt_id=' . (int) $attempt['attempt_id']);
            exit;
        }

        http_response_code(403);
        exit('This examination is not available to your account right now.');
    } else {
        http_response_code(400);
        exit('Invalid request.');
    }
}

$quiz = quiz_fetch_student_access($pdo, $quizId, (int) $user['id']);
if ($quiz === null) {
    http_response_code(404);
    exit('Quiz not found or is not available to your account.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= class_management_escape($quiz['title']) ?> | Examination Instructions</title>
    <link rel="stylesheet" href="../assets/css/practice.css">
</head>
<body>
    <main class="page">
        <section class="login-card student-dashboard-card" aria-labelledby="quiz-heading">
            <div class="brand-mark" aria-hidden="true">W</div>
            <p class="eyebrow">EXAMINATION INSTRUCTIONS</p>
            <h1 id="quiz-heading"><?= class_management_escape($quiz['title']) ?></h1>
            <p class="subtitle"><?= class_management_escape($quiz['class_name']) ?></p>
            <p>
                <span class="student-quiz-status student-quiz-status-<?= strtolower(class_management_escape($quiz['availability_status'])) ?>">
                    <?= class_management_escape($quiz['availability_status']) ?>
                </span>
            </p>
            <dl class="exam-details">
                <div>
                    <dt>Questions</dt>
                    <dd><?= (int) $quiz['actual_question_count'] ?></dd>
                </div>
                <div>
                    <dt>Your duration</dt>
                    <dd><?= class_management_escape(quiz_format_duration($quiz['duration_minutes'])) ?></dd>
                </div>
                <div>
                    <dt>Available from</dt>
                    <dd><?= class_management_escape(quiz_format_schedule_time($quiz['scheduled_start'])) ?></dd>
                </div>
                <div>
                    <dt>Available until</dt>
                    <dd><?= class_management_escape(quiz_format_schedule_time($quiz['scheduled_end'])) ?></dd>
                </div>
            </dl>
            <section class="exam-rules" aria-labelledby="exam-rules-heading">
                <h2 id="exam-rules-heading">Examination rules</h2>
                <ul>
                    <li>Start only when you are ready and have enough uninterrupted time.</li>
                    <li>Your individual timer will begin when you start the examination.</li>
                    <li>Your attempt cannot continue past the scheduled closing time.</li>
                    <li>Complete the examination independently and follow your teacher’s instructions.</li>
                    <li>If you leave or refresh the examination page, webcam supervision stops but your timer continues.</li>
                </ul>
            </section>
            <section class="webcam-consent" aria-labelledby="webcam-heading">
                <h2 id="webcam-heading">Mandatory webcam supervision</h2>
                <p>Your camera must remain on during the examination. SQS detects whether zero, one, or multiple faces are visible and records timestamped changes, camera disconnection, permission loss, and stream termination.</p>
                <p><strong>SQS does not upload, record, or store webcam images, video, or audio.</strong> Face detection runs in your browser. Its library and model are fetched from jsDelivr and Google static hosting; those requests do not include camera frames.</p>
                <video id="webcam-preview" class="webcam-preview" autoplay muted playsinline aria-label="Live webcam preview"></video>
                <p id="webcam-status" class="webcam-status" role="status">Webcam is required before you can start.</p>
                <p id="webcam-face-status" class="webcam-status">Face detection has not started.</p>
                <button id="webcam-enable" class="secondary-button" type="button">Enable webcam</button>
            </section>
            <form id="exam-start-form" action="quiz.php?quiz_id=<?= (int) $quiz['id'] ?>" method="post" class="exam-start-form"
                  data-quiz-id="<?= (int) $quiz['id'] ?>" data-csrf-token="<?= class_management_escape($csrfToken) ?>">
                <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                <button id="exam-start-button" class="login-button exam-start-button" type="submit" name="action" value="start_exam" disabled>
                    Start Examination
                </button>
                <p class="student-quiz-empty">Your timer begins when you start. The server saves your deadline so it will not reset if you refresh.</p>
            </form>
            <a class="secondary-button button-link" href="dashboard.php">Back to dashboard</a>
        </section>
    </main>
    <script type="module">
        import('../assets/js/webcam-preflight.js').catch((error) => {
            console.error('Webcam preflight could not be loaded.', error);
            const status = document.getElementById('webcam-status');
            if (status) {
                status.textContent = 'Webcam verification could not load. Check your internet connection and refresh this page.';
            }
        });
    </script>
</body>
</html>
