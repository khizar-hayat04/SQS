<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

function quiz_available_lectures(PDO $pdo, int $teacherId): array
{
    $statement = $pdo->prepare(
        'SELECT l.id, l.class_id, l.title, c.class_name
         FROM lectures l
         INNER JOIN classes c ON c.id = l.class_id
         WHERE c.teacher_id = :teacher_id
           AND l.extraction_status = \'completed\'
           AND l.extracted_text IS NOT NULL
           AND TRIM(l.extracted_text) <> \'\'
         ORDER BY c.class_name, l.title, l.id'
    );
    $statement->execute(['teacher_id' => $teacherId]);
    return $statement->fetchAll();
}

function quiz_fetch_owned_lecture(PDO $pdo, int $lectureId, int $teacherId): ?array
{
    $statement = $pdo->prepare(
        'SELECT l.id, l.class_id, l.title, l.extracted_text, c.class_name
         FROM lectures l
         INNER JOIN classes c ON c.id = l.class_id
         WHERE l.id = :lecture_id
           AND c.teacher_id = :teacher_id
           AND l.extraction_status = \'completed\'
           AND l.extracted_text IS NOT NULL
           AND TRIM(l.extracted_text) <> \'\'
         LIMIT 1'
    );
    $statement->execute([
        'lecture_id' => $lectureId,
        'teacher_id' => $teacherId,
    ]);

    $lecture = $statement->fetch();
    return $lecture === false ? null : $lecture;
}

function quiz_fetch_owned(PDO $pdo, int $quizId, int $teacherId): ?array
{
    $statement = $pdo->prepare(
        'SELECT q.id, q.class_id, q.lecture_id, q.created_by, q.title,
                q.difficulty, q.question_count, q.duration_minutes, q.status, q.scheduled_start,
                q.scheduled_end, ' . quiz_availability_case_sql() . ' AS availability_status,
                q.created_at, q.updated_at, c.class_name, l.title AS lecture_title
         FROM quizzes q
         INNER JOIN classes c ON c.id = q.class_id
         INNER JOIN lectures l ON l.id = q.lecture_id AND l.class_id = q.class_id
         WHERE q.id = :quiz_id AND c.teacher_id = :teacher_id
         LIMIT 1'
    );
    $statement->execute([
        'quiz_id' => $quizId,
        'teacher_id' => $teacherId,
    ]);

    $quiz = $statement->fetch();
    return $quiz === false ? null : $quiz;
}

function quiz_lock_for_question_edit(PDO $pdo, int $quizId, int $teacherId): bool
{
    $lock = $pdo->prepare(
        'SELECT q.id
         FROM quizzes q
         INNER JOIN classes c ON c.id = q.class_id
         WHERE q.id = :quiz_id AND c.teacher_id = :teacher_id
         LIMIT 1
         FOR UPDATE'
    );
    $lock->execute([
        'quiz_id' => $quizId,
        'teacher_id' => $teacherId,
    ]);
    if ($lock->fetchColumn() === false) {
        return false;
    }

    $attempts = $pdo->prepare(
        'SELECT COUNT(*) FROM quiz_attempts WHERE quiz_id = :quiz_id'
    );
    $attempts->execute(['quiz_id' => $quizId]);
    return (int) $attempts->fetchColumn() === 0;
}

function quiz_availability_case_sql(): string
{
    return 'CASE
        WHEN q.status <> \'published\'
          OR q.scheduled_start IS NULL
          OR q.scheduled_end IS NULL
          OR q.scheduled_end <= q.scheduled_start THEN \'Draft\'
        WHEN CURRENT_TIMESTAMP < q.scheduled_start THEN \'Scheduled\'
        WHEN CURRENT_TIMESTAMP < q.scheduled_end THEN \'Available\'
        ELSE \'Closed\'
    END';
}

function quiz_student_available_list(PDO $pdo, int $studentId): array
{
    $statement = $pdo->prepare(
        'SELECT q.id, q.title, q.question_count, q.duration_minutes, q.scheduled_start, q.scheduled_end,
                (SELECT COUNT(*) FROM quiz_questions qq WHERE qq.quiz_id = q.id) AS actual_question_count,
                c.class_name,
                CASE WHEN q.scheduled_start > CURRENT_TIMESTAMP THEN \'Upcoming\'
                     WHEN q.scheduled_end <= CURRENT_TIMESTAMP THEN \'Closed\'
                     ELSE \'Available\' END AS availability_status
         FROM class_students cs
         INNER JOIN quizzes q ON q.class_id = cs.class_id
         INNER JOIN classes c ON c.id = q.class_id
         WHERE cs.student_user_id = :student_id
           AND q.status = \'published\'
           AND q.scheduled_start IS NOT NULL
           AND q.scheduled_end IS NOT NULL
           AND q.scheduled_end > q.scheduled_start
           AND EXISTS (
               SELECT 1 FROM quiz_questions available_question
               WHERE available_question.quiz_id = q.id
           )
         ORDER BY q.scheduled_start, q.id'
    );
    $statement->execute(['student_id' => $studentId]);
    return $statement->fetchAll();
}

function quiz_fetch_student_access(PDO $pdo, int $quizId, int $studentId): ?array
{
    $statement = $pdo->prepare(
        'SELECT q.id, q.title, q.question_count, q.duration_minutes, q.scheduled_start, q.scheduled_end,
                (SELECT COUNT(*) FROM quiz_questions qq WHERE qq.quiz_id = q.id) AS actual_question_count,
                c.class_name, ' . quiz_availability_case_sql() . ' AS availability_status
         FROM quizzes q
         INNER JOIN classes c ON c.id = q.class_id
         INNER JOIN class_students cs
            ON cs.class_id = q.class_id AND cs.student_user_id = :student_id
         WHERE q.id = :quiz_id
           AND q.status = \'published\'
           AND q.scheduled_start IS NOT NULL
           AND q.scheduled_end IS NOT NULL
           AND q.scheduled_end > q.scheduled_start
           AND CURRENT_TIMESTAMP >= q.scheduled_start
           AND CURRENT_TIMESTAMP < q.scheduled_end
           AND EXISTS (
               SELECT 1 FROM quiz_questions available_question
               WHERE available_question.quiz_id = q.id
           )
         LIMIT 1'
    );
    $statement->execute([
        'student_id' => $studentId,
        'quiz_id' => $quizId,
    ]);

    $quiz = $statement->fetch();
    return $quiz === false ? null : $quiz;
}

function quiz_validate_schedule($startInput, $endInput): array
{
    if (
        !is_string($startInput)
        || !is_string($endInput)
        || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/', $startInput)
        || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/', $endInput)
    ) {
        return [null, 'Enter both the examination start and end date and time.'];
    }

    $start = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $startInput);
    $startErrors = DateTimeImmutable::getLastErrors();
    $end = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $endInput);
    $endErrors = DateTimeImmutable::getLastErrors();
    if (
        $start === false
        || $end === false
        || ($startErrors !== false && ($startErrors['warning_count'] > 0 || $startErrors['error_count'] > 0))
        || ($endErrors !== false && ($endErrors['warning_count'] > 0 || $endErrors['error_count'] > 0))
        || $start->format('Y-m-d\TH:i') !== $startInput
        || $end->format('Y-m-d\TH:i') !== $endInput
        || $start->format('Y') < '1000'
        || $end->format('Y') < '1000'
    ) {
        return [null, 'Enter valid examination dates and times.'];
    }

    if ($end <= $start) {
        return [null, 'The examination end date and time must be later than the start.'];
    }

    return [[
        'start' => $start->format('Y-m-d H:i:s'),
        'end' => $end->format('Y-m-d H:i:s'),
    ], null];
}

function quiz_validate_duration($durationInput): array
{
    $duration = filter_var($durationInput, FILTER_VALIDATE_INT);
    if (!is_int($duration) || $duration < 1 || $duration > 1440) {
        return [null, 'Examination duration must be between 1 and 1,440 minutes.'];
    }

    return [$duration, null];
}

function quiz_format_duration($durationInput): string
{
    $duration = filter_var($durationInput, FILTER_VALIDATE_INT);
    if (!is_int($duration) || $duration < 1) {
        return 'Duration unavailable';
    }

    $hours = intdiv($duration, 60);
    $minutes = $duration % 60;
    $parts = [];
    if ($hours > 0) {
        $parts[] = $hours . ' ' . ($hours === 1 ? 'hour' : 'hours');
    }
    if ($minutes > 0) {
        $parts[] = $minutes . ' ' . ($minutes === 1 ? 'minute' : 'minutes');
    }

    return implode(' ', $parts);
}

function quiz_schedule_input_value($databaseValue): string
{
    if (!is_string($databaseValue) || !preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $databaseValue)) {
        return '';
    }
    return substr($databaseValue, 0, 10) . 'T' . substr($databaseValue, 11, 5);
}

function quiz_format_schedule_time($databaseValue): string
{
    if (!is_string($databaseValue)) {
        return '';
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $databaseValue);
    $errors = DateTimeImmutable::getLastErrors();
    if (
        $date === false
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $date->format('Y-m-d H:i:s') !== $databaseValue
    ) {
        return $databaseValue;
    }

    return $date->format('M j, Y g:i A');
}

function quiz_pending_schedule(int $quizId, int $teacherId): ?array
{
    $pending = $_SESSION['quiz_schedule_confirmations'][$quizId] ?? null;
    if (
        !is_array($pending)
        || !isset($pending['teacher_id'], $pending['created_at'], $pending['start'], $pending['end'], $pending['duration_minutes'])
        || (int) $pending['teacher_id'] !== $teacherId
        || !is_int($pending['created_at'])
        || time() - $pending['created_at'] > 900
        || !is_string($pending['start'])
        || !is_string($pending['end'])
        || !is_int($pending['duration_minutes'])
    ) {
        unset($_SESSION['quiz_schedule_confirmations'][$quizId]);
        return null;
    }

    return $pending;
}

function quiz_requested_id(): int
{
    $quizId = filter_input(
        INPUT_GET,
        'quiz_id',
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($quizId === false || $quizId === null) {
        http_response_code(404);
        exit('Quiz not found.');
    }

    return $quizId;
}

function quiz_fetch_questions(PDO $pdo, int $quizId): array
{
    $statement = $pdo->prepare(
        'SELECT id, question_order, question_text, option_a, option_b, option_c, option_d,
                correct_option, explanation
         FROM quiz_questions
         WHERE quiz_id = :quiz_id
         ORDER BY question_order, id'
    );
    $statement->execute(['quiz_id' => $quizId]);

    $questions = [];
    foreach ($statement->fetchAll() as $row) {
        $questions[] = [
            'id' => (int) $row['id'],
            'question' => $row['question_text'],
            'options' => [
                'A' => $row['option_a'],
                'B' => $row['option_b'],
                'C' => $row['option_c'],
                'D' => $row['option_d'],
            ],
            'correct_answer' => $row['correct_option'],
            'explanation' => $row['explanation'],
        ];
    }

    return $questions;
}

function quiz_normalize_questions($input, int $minimumCount = 1, int $maximumCount = 20): array
{
    if (!is_array($input) || count($input) < $minimumCount || count($input) > $maximumCount) {
        return [null, 'A quiz must contain between 1 and 20 questions.'];
    }

    $questions = [];
    foreach ($input as $question) {
        if (!is_array($question)) {
            return [null, 'One or more questions are invalid.'];
        }

        $questionText = $question['question'] ?? null;
        $options = $question['options'] ?? null;
        $correctAnswer = $question['correct_answer'] ?? null;
        $explanation = $question['explanation'] ?? null;
        if (
            !is_string($questionText)
            || !is_array($options)
            || !is_string($correctAnswer)
            || !is_string($explanation)
        ) {
            return [null, 'Every question needs text, four options, a correct answer, and an explanation.'];
        }

        $questionText = trim($questionText);
        $explanation = trim($explanation);
        if (
            $questionText === ''
            || $explanation === ''
            || preg_match('//u', $questionText) !== 1
            || preg_match('//u', $explanation) !== 1
            || mb_strlen($questionText, 'UTF-8') > 2000
            || mb_strlen($explanation, 'UTF-8') > 2000
        ) {
            return [null, 'Question text and explanations must be valid, non-empty text of 2,000 characters or fewer.'];
        }

        $normalizedOptions = [];
        foreach (['A', 'B', 'C', 'D'] as $label) {
            $option = $options[$label] ?? null;
            if (
                !is_string($option)
                || trim($option) === ''
                || preg_match('//u', $option) !== 1
                || mb_strlen(trim($option), 'UTF-8') > 500
            ) {
                return [null, 'Each question must have four valid, non-empty options of 500 characters or fewer.'];
            }
            $normalizedOptions[$label] = trim($option);
        }

        if (
            count($options) !== 4
            || !in_array($correctAnswer, ['A', 'B', 'C', 'D'], true)
        ) {
            return [null, 'Choose one correct answer from A, B, C, or D.'];
        }

        $questions[] = [
            'question' => $questionText,
            'options' => $normalizedOptions,
            'correct_answer' => $correctAnswer,
            'explanation' => $explanation,
        ];
    }

    return [$questions, null];
}

function quiz_validate_title($title): array
{
    if (!is_string($title)) {
        return [null, 'Enter a valid quiz title.'];
    }

    $title = trim($title);
    if (
        $title === ''
        || preg_match('//u', $title) !== 1
        || mb_strlen($title, 'UTF-8') > 150
    ) {
        return [null, 'Quiz title is required and must be 150 characters or fewer.'];
    }

    return [$title, null];
}

function quiz_insert_questions(PDO $pdo, int $quizId, array $questions): void
{
    $statement = $pdo->prepare(
        'INSERT INTO quiz_questions
            (quiz_id, question_order, question_text, option_a, option_b, option_c, option_d,
             correct_option, explanation)
         VALUES
            (:quiz_id, :question_order, :question_text, :option_a, :option_b, :option_c, :option_d,
             :correct_option, :explanation)'
    );

    foreach (array_values($questions) as $index => $question) {
        $statement->execute([
            'quiz_id' => $quizId,
            'question_order' => $index + 1,
            'question_text' => $question['question'],
            'option_a' => $question['options']['A'],
            'option_b' => $question['options']['B'],
            'option_c' => $question['options']['C'],
            'option_d' => $question['options']['D'],
            'correct_option' => $question['correct_answer'],
            'explanation' => $question['explanation'],
        ]);
    }
}

function quiz_replace_questions(PDO $pdo, int $quizId, array $questions): void
{
    $delete = $pdo->prepare('DELETE FROM quiz_questions WHERE quiz_id = :quiz_id');
    $delete->execute(['quiz_id' => $quizId]);
    quiz_insert_questions($pdo, $quizId, $questions);
}

function quiz_load_review(string $token, int $teacherId): ?array
{
    if (!preg_match('/\A[a-f0-9]{64}\z/', $token)) {
        return null;
    }

    $reviews = $_SESSION['quiz_reviews'] ?? [];
    if (!is_array($reviews)) {
        unset($_SESSION['quiz_reviews']);
        return null;
    }

    $review = $reviews[$token] ?? null;
    if (
        !is_array($review)
        || !isset(
            $review['teacher_id'],
            $review['created_at'],
            $review['class_id'],
            $review['lecture_id'],
            $review['questions'],
            $review['question_count'],
            $review['difficulty'],
            $review['title']
        )
        || (int) $review['teacher_id'] !== $teacherId
        || !is_array($review['questions'])
        || !is_int($review['created_at'])
        || time() - $review['created_at'] > 7200
    ) {
        unset($_SESSION['quiz_reviews'][$token]);
        return null;
    }

    return $review;
}
