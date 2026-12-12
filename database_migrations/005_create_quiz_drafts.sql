USE `web_programming_portal`;

CREATE TABLE IF NOT EXISTS `quizzes` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `class_id` INT UNSIGNED NOT NULL,
    `lecture_id` INT UNSIGNED NOT NULL,
    `created_by` INT UNSIGNED NOT NULL,
    `title` VARCHAR(150) NOT NULL,
    `difficulty` ENUM('Easy', 'Medium', 'Hard', 'Mixed') NOT NULL,
    `status` ENUM('draft') NOT NULL DEFAULT 'draft',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_quizzes_class_created` (`class_id`, `created_at`),
    KEY `idx_quizzes_lecture` (`lecture_id`),
    KEY `idx_quizzes_created_by` (`created_by`),
    CONSTRAINT `fk_quizzes_class`
        FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT `fk_quizzes_lecture`
        FOREIGN KEY (`lecture_id`) REFERENCES `lectures` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT `fk_quizzes_creator`
        FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quiz_questions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `quiz_id` INT UNSIGNED NOT NULL,
    `question_order` SMALLINT UNSIGNED NOT NULL,
    `question_text` TEXT NOT NULL,
    `option_a` VARCHAR(500) NOT NULL,
    `option_b` VARCHAR(500) NOT NULL,
    `option_c` VARCHAR(500) NOT NULL,
    `option_d` VARCHAR(500) NOT NULL,
    `correct_option` ENUM('A', 'B', 'C', 'D') NOT NULL,
    `explanation` TEXT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_quiz_questions_order` (`quiz_id`, `question_order`),
    CONSTRAINT `fk_quiz_questions_quiz`
        FOREIGN KEY (`quiz_id`) REFERENCES `quizzes` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
