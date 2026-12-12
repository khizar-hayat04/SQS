USE `web_programming_portal`;

ALTER TABLE `quizzes`
    ADD COLUMN `duration_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 30
    AFTER `question_count`;
