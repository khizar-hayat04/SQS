USE `web_programming_portal`;

CREATE TABLE IF NOT EXISTS `quiz_attempts` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `quiz_id` INT UNSIGNED NOT NULL,
    `student_user_id` INT UNSIGNED NOT NULL,
    `started_at` DATETIME NOT NULL,
    `deadline_at` DATETIME NOT NULL,
    `submitted_at` DATETIME NULL,
    `status` ENUM('in_progress', 'submitted', 'expired') NOT NULL DEFAULT 'in_progress',
    `score` SMALLINT UNSIGNED NULL,
    `total_questions` SMALLINT UNSIGNED NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_quiz_attempt_student_quiz` (`quiz_id`, `student_user_id`),
    KEY `idx_quiz_attempt_student_status` (`student_user_id`, `status`),
    KEY `idx_quiz_attempt_deadline` (`status`, `deadline_at`),
    CONSTRAINT `fk_quiz_attempt_quiz`
        FOREIGN KEY (`quiz_id`) REFERENCES `quizzes` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT `fk_quiz_attempt_student`
        FOREIGN KEY (`student_user_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quiz_attempt_answers` (
    `attempt_id` INT UNSIGNED NOT NULL,
    `question_id` INT UNSIGNED NOT NULL,
    `selected_option` ENUM('A', 'B', 'C', 'D') NOT NULL,
    `answered_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`attempt_id`, `question_id`),
    KEY `idx_quiz_attempt_answers_question` (`question_id`),
    CONSTRAINT `fk_quiz_attempt_answers_attempt`
        FOREIGN KEY (`attempt_id`) REFERENCES `quiz_attempts` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT `fk_quiz_attempt_answers_question`
        FOREIGN KEY (`question_id`) REFERENCES `quiz_questions` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
