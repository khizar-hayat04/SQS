<?php

declare(strict_types=1);

function exam_start_or_resume(PDO $pdo, int $quizId, int $studentId): array
{
    try {
        $pdo->beginTransaction();

        $quizStatement = $pdo->prepare(
            'SELECT q.id, q.scheduled_start, q.scheduled_end, q.status,
                    UNIX_TIMESTAMP(CURRENT_TIMESTAMP) AS now_epoch,
                    CASE WHEN CURRENT_TIMESTAMP >= q.scheduled_end THEN 1 ELSE 0 END AS schedule_closed,
                    CASE
                        WHEN q.status = \'published\'
                          AND q.scheduled_start IS NOT NULL
                          AND q.scheduled_end IS NOT NULL
                          AND q.scheduled_end > q.scheduled_start
                          AND CURRENT_TIMESTAMP >= q.scheduled_start
                          AND CURRENT_TIMESTAMP < q.scheduled_end
                        THEN 1 ELSE 0
                    END AS is_available
             FROM quizzes q
             INNER JOIN class_students cs
                ON cs.class_id = q.class_id AND cs.student_user_id = :student_id
             WHERE q.id = :quiz_id
               AND EXISTS (
                   SELECT 1 FROM quiz_questions qq WHERE qq.quiz_id = q.id
               )
             LIMIT 1
             FOR UPDATE'
        );
        $quizStatement->execute([
            'student_id' => $studentId,
            'quiz_id' => $quizId,
        ]);
        $quiz = $quizStatement->fetch();
        if ($quiz === false) {
            $pdo->commit();
            return ['status' => 'unavailable'];
        }

        $attemptStatement = $pdo->prepare(
            'SELECT id, status, deadline_at,
                    UNIX_TIMESTAMP(deadline_at) AS deadline_epoch
             FROM quiz_attempts
             WHERE quiz_id = :quiz_id AND student_user_id = :student_id
             LIMIT 1
             FOR UPDATE'
        );
        $attemptStatement->execute([
            'quiz_id' => $quizId,
            'student_id' => $studentId,
        ]);
        $attempt = $attemptStatement->fetch();

        if ($attempt !== false) {
            $attemptId = (int) $attempt['id'];
            if ($attempt['status'] === 'in_progress') {
                if (
                    (int) $attempt['deadline_epoch'] <= (int) $quiz['now_epoch']
                    || (int) $quiz['schedule_closed'] === 1
                ) {
                    exam_finalize_locked_attempt($pdo, $attemptId, $quizId, 'expired');
                    $pdo->commit();
                    return ['status' => 'expired', 'attempt_id' => $attemptId];
                }

                if ((int) $quiz['is_available'] !== 1) {
                    $pdo->commit();
                    return ['status' => 'unavailable'];
                }

                $pdo->commit();
                return ['status' => 'in_progress', 'attempt_id' => $attemptId];
            }

            $pdo->commit();
            return [
                'status' => $attempt['status'],
                'attempt_id' => $attemptId,
            ];
        }

        if ((int) $quiz['is_available'] !== 1) {
            $pdo->commit();
            return ['status' => 'unavailable'];
        }

        $createAttempt = $pdo->prepare(
            'INSERT INTO quiz_attempts
                (quiz_id, student_user_id, started_at, deadline_at, status)
             SELECT q.id, :student_id, CURRENT_TIMESTAMP,
                    LEAST(
                        DATE_ADD(CURRENT_TIMESTAMP, INTERVAL q.duration_minutes MINUTE),
                        q.scheduled_end
                    ),
                    \'in_progress\'
             FROM quizzes q
             WHERE q.id = :quiz_id'
        );
        $createAttempt->execute([
            'student_id' => $studentId,
            'quiz_id' => $quizId,
        ]);
        $attemptId = (int) $pdo->lastInsertId();
        $pdo->commit();

        return ['status' => 'in_progress', 'attempt_id' => $attemptId];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function exam_fetch_attempt(PDO $pdo, int $attemptId, int $studentId): ?array
{
    $statement = $pdo->prepare(
        'SELECT a.id, a.quiz_id, a.student_user_id, a.started_at, a.deadline_at,
                UNIX_TIMESTAMP(a.deadline_at) AS deadline_epoch,
                UNIX_TIMESTAMP(CURRENT_TIMESTAMP) AS now_epoch,
                CASE WHEN CURRENT_TIMESTAMP >= q.scheduled_end THEN 1 ELSE 0 END AS schedule_closed,
                a.submitted_at, a.status, a.score, a.total_questions,
                q.title, q.duration_minutes, q.status AS quiz_status,
                q.scheduled_start, q.scheduled_end, c.class_name,
                CASE
                    WHEN q.status = \'published\'
                      AND q.scheduled_start IS NOT NULL
                      AND q.scheduled_end IS NOT NULL
                      AND q.scheduled_end > q.scheduled_start
                      AND CURRENT_TIMESTAMP >= q.scheduled_start
                      AND CURRENT_TIMESTAMP < q.scheduled_end
                    THEN 1 ELSE 0
                END AS is_available,
                EXISTS (
                    SELECT 1 FROM class_students cs
                    WHERE cs.class_id = q.class_id
                      AND cs.student_user_id = a.student_user_id
                ) AS is_enrolled
         FROM quiz_attempts a
         INNER JOIN quizzes q ON q.id = a.quiz_id
         INNER JOIN classes c ON c.id = q.class_id
         WHERE a.id = :attempt_id AND a.student_user_id = :student_id
         LIMIT 1'
    );
    $statement->execute([
        'attempt_id' => $attemptId,
        'student_id' => $studentId,
    ]);
    $attempt = $statement->fetch();
    if ($attempt === false) {
        return null;
    }

    if (
        $attempt['status'] === 'in_progress'
        && (
            (int) $attempt['deadline_epoch'] <= (int) $attempt['now_epoch']
            || (int) $attempt['schedule_closed'] === 1
        )
    ) {
        exam_finalize_attempt($pdo, $attemptId, 'expired');
        return exam_fetch_attempt($pdo, $attemptId, $studentId);
    }

    return $attempt;
}

function exam_fetch_questions(PDO $pdo, int $quizId, int $attemptId): array
{
    $statement = $pdo->prepare(
        'SELECT q.id, q.question_order, q.question_text,
                q.option_a, q.option_b, q.option_c, q.option_d,
                a.selected_option
         FROM quiz_questions q
         LEFT JOIN quiz_attempt_answers a
            ON a.question_id = q.id AND a.attempt_id = :attempt_id
         WHERE q.quiz_id = :quiz_id
         ORDER BY q.question_order, q.id'
    );
    $statement->execute([
        'attempt_id' => $attemptId,
        'quiz_id' => $quizId,
    ]);
    return $statement->fetchAll();
}

function exam_save_answers(
    PDO $pdo,
    int $attemptId,
    int $studentId,
    $submittedAnswers,
    bool $submit
): string {
    if (!is_array($submittedAnswers) || count($submittedAnswers) > 500) {
        throw new InvalidArgumentException('The submitted answers are invalid.');
    }

    try {
        $pdo->beginTransaction();
        $attemptStatement = $pdo->prepare(
            'SELECT a.quiz_id, a.status, a.deadline_at,
                    UNIX_TIMESTAMP(CURRENT_TIMESTAMP) AS now_epoch,
                    UNIX_TIMESTAMP(a.deadline_at) AS deadline_epoch,
                    q.scheduled_end, q.status AS quiz_status,
                    CASE WHEN CURRENT_TIMESTAMP >= q.scheduled_end THEN 1 ELSE 0 END AS schedule_closed,
                    CASE
                        WHEN q.status = \'published\'
                          AND q.scheduled_start IS NOT NULL
                          AND q.scheduled_end IS NOT NULL
                          AND q.scheduled_end > q.scheduled_start
                          AND CURRENT_TIMESTAMP >= q.scheduled_start
                          AND CURRENT_TIMESTAMP < q.scheduled_end
                        THEN 1 ELSE 0
                    END AS is_available,
                    EXISTS (
                        SELECT 1 FROM class_students cs
                        WHERE cs.class_id = q.class_id
                          AND cs.student_user_id = a.student_user_id
                    ) AS is_enrolled
             FROM quiz_attempts a
             INNER JOIN quizzes q ON q.id = a.quiz_id
             WHERE a.id = :attempt_id AND a.student_user_id = :student_id
             LIMIT 1
             FOR UPDATE'
        );
        $attemptStatement->execute([
            'attempt_id' => $attemptId,
            'student_id' => $studentId,
        ]);
        $attempt = $attemptStatement->fetch();
        if ($attempt === false || (int) $attempt['is_enrolled'] !== 1) {
            $pdo->commit();
            return 'unavailable';
        }
        if ($attempt['status'] !== 'in_progress') {
            $pdo->commit();
            return $attempt['status'];
        }

        if (
            (int) $attempt['deadline_epoch'] <= (int) $attempt['now_epoch']
            || (int) $attempt['schedule_closed'] === 1
        ) {
            exam_finalize_locked_attempt($pdo, $attemptId, (int) $attempt['quiz_id'], 'expired');
            $pdo->commit();
            return 'expired';
        }
        if ((int) $attempt['is_available'] !== 1) {
            $pdo->commit();
            return 'unavailable';
        }

        $questionsStatement = $pdo->prepare(
            'SELECT id FROM quiz_questions WHERE quiz_id = :quiz_id'
        );
        $questionsStatement->execute(['quiz_id' => (int) $attempt['quiz_id']]);
        $questionIds = array_fill_keys(
            array_map('intval', $questionsStatement->fetchAll(PDO::FETCH_COLUMN)),
            true
        );
        $validatedAnswers = [];
        foreach ($submittedAnswers as $questionId => $selectedOption) {
            $questionId = filter_var($questionId, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);
            if (!is_int($questionId) || !isset($questionIds[$questionId])) {
                throw new InvalidArgumentException('One or more submitted answers are not part of this quiz.');
            }
            if (!is_string($selectedOption) || !in_array($selectedOption, ['A', 'B', 'C', 'D'], true)) {
                throw new InvalidArgumentException('Select a valid answer for each answered question.');
            }
            $validatedAnswers[$questionId] = $selectedOption;
        }

        if ($validatedAnswers !== []) {
            $saveAnswer = $pdo->prepare(
                'INSERT INTO quiz_attempt_answers (attempt_id, question_id, selected_option)
                 VALUES (:attempt_id, :question_id, :selected_option)
                 ON DUPLICATE KEY UPDATE selected_option = VALUES(selected_option)'
            );
            foreach ($validatedAnswers as $questionId => $selectedOption) {
                $saveAnswer->execute([
                    'attempt_id' => $attemptId,
                    'question_id' => $questionId,
                    'selected_option' => $selectedOption,
                ]);
            }
        }

        if ($submit) {
            exam_finalize_locked_attempt($pdo, $attemptId, (int) $attempt['quiz_id'], 'submitted');
            $pdo->commit();
            return 'submitted';
        }

        $pdo->commit();
        return 'in_progress';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function exam_finalize_attempt(PDO $pdo, int $attemptId, string $status): void
{
    if (!in_array($status, ['submitted', 'expired'], true)) {
        throw new InvalidArgumentException('Invalid examination attempt status.');
    }

    try {
        $pdo->beginTransaction();
        $statement = $pdo->prepare(
            'SELECT quiz_id, status FROM quiz_attempts WHERE id = :attempt_id FOR UPDATE'
        );
        $statement->execute(['attempt_id' => $attemptId]);
        $attempt = $statement->fetch();
        if ($attempt !== false && $attempt['status'] === 'in_progress') {
            exam_finalize_locked_attempt($pdo, $attemptId, (int) $attempt['quiz_id'], $status);
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function exam_finalize_locked_attempt(PDO $pdo, int $attemptId, int $quizId, string $status): void
{
    if (!in_array($status, ['submitted', 'expired'], true)) {
        throw new InvalidArgumentException('Invalid examination attempt status.');
    }

    $gradeStatement = $pdo->prepare(
        'SELECT COUNT(*) AS total_questions,
                COALESCE(SUM(
                    CASE WHEN a.selected_option = q.correct_option THEN 1 ELSE 0 END
                ), 0) AS score
         FROM quiz_questions q
         LEFT JOIN quiz_attempt_answers a
            ON a.question_id = q.id AND a.attempt_id = :attempt_id
         WHERE q.quiz_id = :quiz_id'
    );
    $gradeStatement->execute([
        'attempt_id' => $attemptId,
        'quiz_id' => $quizId,
    ]);
    $grade = $gradeStatement->fetch();
    if ($grade === false) {
        throw new RuntimeException('The quiz attempt could not be graded.');
    }

    $update = $pdo->prepare(
        'UPDATE quiz_attempts
         SET status = :status,
             score = :score,
             total_questions = :total_questions,
             submitted_at = CURRENT_TIMESTAMP
         WHERE id = :attempt_id AND status = \'in_progress\''
    );
    $update->execute([
        'status' => $status,
        'score' => (int) $grade['score'],
        'total_questions' => (int) $grade['total_questions'],
        'attempt_id' => $attemptId,
    ]);
}
