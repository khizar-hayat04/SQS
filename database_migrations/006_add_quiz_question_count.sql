USE `web_programming_portal`;

ALTER TABLE `quizzes`
    ADD COLUMN `question_count` TINYINT UNSIGNED NOT NULL DEFAULT 5
    AFTER `difficulty`;

UPDATE `quizzes` q
SET `question_count` = (
    SELECT COUNT(*)
    FROM `quiz_questions` qq
    WHERE qq.`quiz_id` = q.`id`
)
WHERE EXISTS (
    SELECT 1
    FROM `quiz_questions` qq
    WHERE qq.`quiz_id` = q.`id`
);

ALTER TABLE `quizzes`
    ALTER COLUMN `question_count` DROP DEFAULT;
