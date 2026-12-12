USE `web_programming_portal`;

SET @must_change_password_exists = (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'must_change_password'
);

SET @must_change_password_sql = IF(
    @must_change_password_exists = 0,
    'ALTER TABLE `users` ADD COLUMN `must_change_password` BOOLEAN NOT NULL DEFAULT FALSE',
    'SELECT 1'
);
PREPARE add_password_change_column FROM @must_change_password_sql;
EXECUTE add_password_change_column;
DEALLOCATE PREPARE add_password_change_column;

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
