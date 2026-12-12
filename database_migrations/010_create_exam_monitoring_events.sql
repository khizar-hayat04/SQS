USE `web_programming_portal`;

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
