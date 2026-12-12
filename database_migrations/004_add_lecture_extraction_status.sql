USE `web_programming_portal`;

SET @extraction_status_exists = (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'lectures'
      AND COLUMN_NAME = 'extraction_status'
);

SET @extraction_status_sql = IF(
    @extraction_status_exists = 0,
    'ALTER TABLE `lectures` ADD COLUMN `extraction_status` ENUM(''pending'', ''completed'', ''failed'') NOT NULL DEFAULT ''pending''',
    'SELECT 1'
);
PREPARE add_extraction_status FROM @extraction_status_sql;
EXECUTE add_extraction_status;
DEALLOCATE PREPARE add_extraction_status;

SET @extraction_error_exists = (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'lectures'
      AND COLUMN_NAME = 'extraction_error'
);

SET @extraction_error_sql = IF(
    @extraction_error_exists = 0,
    'ALTER TABLE `lectures` ADD COLUMN `extraction_error` VARCHAR(500) NULL',
    'SELECT 1'
);
PREPARE add_extraction_error FROM @extraction_error_sql;
EXECUTE add_extraction_error;
DEALLOCATE PREPARE add_extraction_error;

UPDATE `lectures`
SET `extraction_status` = 'completed',
    `extraction_error` = NULL
WHERE `extracted_text` IS NOT NULL
  AND TRIM(`extracted_text`) <> '';
