USE `web_programming_portal`;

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
