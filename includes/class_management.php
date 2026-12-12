<?php

declare(strict_types=1);

function class_management_csrf_token(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function class_management_require_csrf(): void
{
    $postedToken = $_POST['csrf_token'] ?? '';
    $sessionToken = $_SESSION['csrf_token'] ?? '';

    if (
        !is_string($postedToken)
        || !is_string($sessionToken)
        || $sessionToken === ''
        || !hash_equals($sessionToken, $postedToken)
    ) {
        http_response_code(403);
        exit('Invalid request. Please return to the dashboard and try again.');
    }
}

function class_management_fetch_owned(
    PDO $pdo,
    int $classId,
    int $teacherId
): ?array {
    $statement = $pdo->prepare(
        'SELECT id, class_name, course_code, description, created_at, updated_at
         FROM classes
         WHERE id = :id AND teacher_id = :teacher_id
         LIMIT 1'
    );
    $statement->execute([
        'id' => $classId,
        'teacher_id' => $teacherId,
    ]);

    $class = $statement->fetch();
    return $class === false ? null : $class;
}

function class_management_requested_id(): int
{
    $classId = filter_input(
        INPUT_GET,
        'id',
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($classId === false || $classId === null) {
        http_response_code(404);
        exit('Class not found.');
    }

    return $classId;
}

function class_management_validate_fields(array $input): array
{
    $className = $input['class_name'] ?? '';
    $courseCode = $input['course_code'] ?? '';
    $description = $input['description'] ?? '';

    if (!is_string($className) || !is_string($courseCode) || !is_string($description)) {
        return [null, 'Please enter valid class details.'];
    }

    $className = trim($className);
    $courseCode = trim($courseCode);
    $description = trim($description);

    foreach ([$className, $courseCode, $description] as $value) {
        if (preg_match('//u', $value) !== 1) {
            return [null, 'Please use valid text for the class details.'];
        }
    }

    $classNameLength = preg_match_all('/./us', $className);
    $courseCodeLength = preg_match_all('/./us', $courseCode);
    $descriptionLength = preg_match_all('/./us', $description);

    if ($className === '' || $courseCode === '') {
        return [null, 'Class name and course code are required.'];
    }

    if ($classNameLength > 150) {
        return [null, 'Class name must be 150 characters or fewer.'];
    }

    if ($courseCodeLength > 32) {
        return [null, 'Course code must be 32 characters or fewer.'];
    }

    if ($descriptionLength > 2000) {
        return [null, 'Description must be 2,000 characters or fewer.'];
    }

    return [[
        'class_name' => $className,
        'course_code' => $courseCode,
        'description' => $description === '' ? null : $description,
    ], null];
}

function class_management_escape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
