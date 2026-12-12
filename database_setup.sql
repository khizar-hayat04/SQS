CREATE DATABASE IF NOT EXISTS `web_programming_portal`
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE `web_programming_portal`;

CREATE TABLE IF NOT EXISTS `users` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(150) NOT NULL,
    `username` VARCHAR(80) NOT NULL,
    `email` VARCHAR(254) NULL,
    `sap` VARCHAR(32) NULL,
    `password` VARCHAR(255) NOT NULL,
    `role` ENUM('student', 'teacher') NOT NULL,
    `must_change_password` BOOLEAN NOT NULL DEFAULT FALSE,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_username` (`username`),
    UNIQUE KEY `uq_users_email` (`email`),
    UNIQUE KEY `uq_users_sap` (`sap`)
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `classes` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `class_name` VARCHAR(150) NOT NULL,
    `course_code` VARCHAR(32) NOT NULL,
    `description` TEXT NULL,
    `teacher_id` INT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_classes_teacher_id` (`teacher_id`),
    CONSTRAINT `fk_classes_teacher`
        FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `class_students` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `class_id` INT UNSIGNED NOT NULL,
    `student_user_id` INT UNSIGNED NOT NULL,
    `enrolled_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_class_students_class_student` (`class_id`, `student_user_id`),
    KEY `idx_class_students_student` (`student_user_id`),
    CONSTRAINT `fk_class_students_class`
        FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT `fk_class_students_user`
        FOREIGN KEY (`student_user_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lectures` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `class_id` INT UNSIGNED NOT NULL,
    `title` VARCHAR(150) NOT NULL,
    `description` TEXT NULL,
    `original_filename` VARCHAR(255) NOT NULL,
    `stored_filename` VARCHAR(64) NOT NULL,
    `file_extension` VARCHAR(10) NOT NULL,
    `mime_type` VARCHAR(127) NOT NULL,
    `file_size` BIGINT UNSIGNED NOT NULL,
    `file_path` VARCHAR(255) NOT NULL,
    `extracted_text` LONGTEXT NULL,
    `extraction_status` ENUM('pending', 'completed', 'failed') NOT NULL DEFAULT 'pending',
    `extraction_error` VARCHAR(500) NULL,
    `upload_date` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_lectures_class_upload_date` (`class_id`, `upload_date`),
    CONSTRAINT `fk_lectures_class`
        FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quizzes` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `class_id` INT UNSIGNED NOT NULL,
    `lecture_id` INT UNSIGNED NOT NULL,
    `created_by` INT UNSIGNED NOT NULL,
    `title` VARCHAR(150) NOT NULL,
    `difficulty` ENUM('Easy', 'Medium', 'Hard', 'Mixed') NOT NULL,
    `question_count` TINYINT UNSIGNED NOT NULL,
    `duration_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    `status` ENUM('draft', 'published') NOT NULL DEFAULT 'draft',
    `scheduled_start` DATETIME NULL,
    `scheduled_end` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_quizzes_class_created` (`class_id`, `created_at`),
    KEY `idx_quizzes_lecture` (`lecture_id`),
    KEY `idx_quizzes_created_by` (`created_by`),
    KEY `idx_quizzes_status_schedule` (`status`, `scheduled_start`, `scheduled_end`),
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

CREATE TABLE IF NOT EXISTS `exam_monitoring_events` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `attempt_id` INT UNSIGNED NOT NULL,
    `event_type` ENUM(
        'face_no_face',
        'face_one',
        'face_multiple',
        'camera_disconnected',
        'camera_reconnected',
        'camera_permission_lost',
        'camera_stream_ended',
        'face_detection_failed'
    ) NOT NULL,
    `occurred_at` DATETIME(3) NOT NULL,
    `received_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (`id`),
    KEY `idx_exam_monitoring_attempt_received` (`attempt_id`, `received_at`),
    CONSTRAINT `fk_exam_monitoring_attempt`
        FOREIGN KEY (`attempt_id`) REFERENCES `quiz_attempts` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
