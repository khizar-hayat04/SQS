USE `web_programming_portal`;

ALTER TABLE `quizzes`
    MODIFY COLUMN `status` ENUM('draft', 'published') NOT NULL DEFAULT 'draft',
    ADD COLUMN `scheduled_start` DATETIME NULL AFTER `question_count`,
    ADD COLUMN `scheduled_end` DATETIME NULL AFTER `scheduled_start`,
    ADD KEY `idx_quizzes_status_schedule` (`status`, `scheduled_start`, `scheduled_end`);
