<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$user = require_role('student');
header('Cache-Control: no-store, private');
header('Content-Type: application/json; charset=utf-8');

$respond = static function (int $status, ?string $message = null): void {
    http_response_code($status);
    if ($message !== null) {
        echo json_encode(['error' => $message]);
    }
    exit;
};

if (($user['must_change_password'] ?? false) === true) {
    $respond(403, 'Account password change is required.');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    $respond(405, 'Method not allowed.');
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
    $respond(415, 'Expected a JSON request.');
}
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 2048) {
    $respond(413, 'Request is too large.');
}

$sessionToken = $_SESSION['csrf_token'] ?? '';
$requestToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (
    !is_string($sessionToken)
    || $sessionToken === ''
    || !is_string($requestToken)
    || !hash_equals($sessionToken, $requestToken)
) {
    $respond(403, 'Invalid request token.');
}

$rawBody = file_get_contents('php://input');
if (!is_string($rawBody) || strlen($rawBody) > 2048) {
    $respond(400, 'Invalid monitoring event.');
}
try {
    $payload = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    $respond(400, 'Invalid JSON payload.');
}
if (
    !is_array($payload)
    || array_diff(array_keys($payload), ['attempt_id', 'event_type', 'occurred_at']) !== []
    || count($payload) !== 3
) {
    $respond(400, 'Invalid monitoring event.');
}

$attemptId = filter_var($payload['attempt_id'], FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
$allowedEventTypes = [
    'face_no_face',
    'face_one',
    'face_multiple',
    'camera_disconnected',
    'camera_reconnected',
    'camera_permission_lost',
    'camera_stream_ended',
    'face_detection_failed',
];
$eventType = $payload['event_type'];
$occurredAt = $payload['occurred_at'];
if (
    $attemptId === false
    || !is_string($eventType)
    || !in_array($eventType, $allowedEventTypes, true)
    || !is_string($occurredAt)
    || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\z/', $occurredAt)
) {
    $respond(400, 'Invalid monitoring event.');
}

$eventDate = DateTimeImmutable::createFromFormat(
    '!Y-m-d\TH:i:s.v\Z',
    $occurredAt,
    new DateTimeZone('UTC')
);
$dateErrors = DateTimeImmutable::getLastErrors();
$nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
if (
    $eventDate === false
    || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
    || $eventDate->format('Y-m-d\TH:i:s.v\Z') !== $occurredAt
    || $eventDate->getTimestamp() > $nowUtc->getTimestamp() + 300
    || $eventDate->getTimestamp() < $nowUtc->getTimestamp() - 86400
) {
    $respond(400, 'Invalid event timestamp.');
}

$pdo = require __DIR__ . '/../config/database.php';
try {
    $pdo->beginTransaction();
    $attemptStatement = $pdo->prepare(
        'SELECT a.id
         FROM quiz_attempts a
         INNER JOIN quizzes q ON q.id = a.quiz_id
         INNER JOIN class_students cs
            ON cs.class_id = q.class_id AND cs.student_user_id = a.student_user_id
         WHERE a.id = :attempt_id
           AND a.student_user_id = :student_id
           AND a.status = \'in_progress\'
           AND a.deadline_at > CURRENT_TIMESTAMP
           AND q.status = \'published\'
           AND q.scheduled_start IS NOT NULL
           AND q.scheduled_end IS NOT NULL
           AND q.scheduled_end > q.scheduled_start
           AND CURRENT_TIMESTAMP >= q.scheduled_start
           AND CURRENT_TIMESTAMP < q.scheduled_end
         LIMIT 1
         FOR UPDATE'
    );
    $attemptStatement->execute([
        'attempt_id' => $attemptId,
        'student_id' => (int) $user['id'],
    ]);
    if ($attemptStatement->fetchColumn() === false) {
        $pdo->rollBack();
        $respond(403, 'This attempt is not active or available.');
    }

    $rateLimit = $pdo->prepare(
        'SELECT COUNT(*)
         FROM exam_monitoring_events
         WHERE attempt_id = :attempt_id
           AND received_at >= DATE_SUB(CURRENT_TIMESTAMP(3), INTERVAL 1 MINUTE)'
    );
    $rateLimit->execute(['attempt_id' => $attemptId]);
    if ((int) $rateLimit->fetchColumn() >= 120) {
        $pdo->rollBack();
        $respond(429, 'Monitoring event limit reached. Retry shortly.');
    }

    $insert = $pdo->prepare(
        'INSERT INTO exam_monitoring_events (attempt_id, event_type, occurred_at)
         VALUES (:attempt_id, :event_type, :occurred_at)'
    );
    $insert->execute([
        'attempt_id' => $attemptId,
        'event_type' => $eventType,
        'occurred_at' => $eventDate->format('Y-m-d H:i:s.v'),
    ]);
    $pdo->commit();
    http_response_code(204);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Examination monitoring event could not be stored: ' . $exception->getMessage());
    $respond(500, 'The monitoring event could not be recorded.');
}
