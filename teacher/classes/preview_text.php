<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/class_management.php';
require_once __DIR__ . '/../../includes/lecture_management.php';

$user = require_role('teacher', '../../index.php');
$lectureId = lecture_requested_id();
$pdo = require __DIR__ . '/../../config/database.php';
$lecture = lecture_fetch_owned($pdo, $lectureId, (int) $user['id']);
if ($lecture === null) {
    http_response_code(404);
    exit('Lecture not found.');
}

$classId = (int) $lecture['class_id'];
if ($lecture['extraction_status'] !== 'completed') {
    $_SESSION['class_flash'] = 'Text preview is unavailable until extraction completes.';
    header('Location: lectures.php?id=' . $classId);
    exit;
}

$statement = $pdo->prepare(
    'SELECT extracted_text
     FROM lectures
     WHERE id = :lecture_id AND class_id = :class_id'
);
$statement->execute([
    'lecture_id' => $lectureId,
    'class_id' => $classId,
]);
$text = $statement->fetchColumn();
if (!is_string($text) || $text === '') {
    http_response_code(404);
    exit('Extracted text is not available.');
}

$previewLimit = 12000;
$textLength = mb_strlen($text, 'UTF-8');
$wasTruncated = $textLength > $previewLimit;
$previewText = $wasTruncated ? mb_substr($text, 0, $previewLimit, 'UTF-8') : $text;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Extracted text | <?= class_management_escape($lecture['title']) ?></title>
    <link rel="stylesheet" href="../../assets/css/practice.css">
</head>
<body>
    <main class="class-management">
        <div class="manager-shell">
            <header class="manager-header">
                <div>
                    <p class="eyebrow">EXTRACTED DOCUMENT TEXT</p>
                    <h1><?= class_management_escape($lecture['title']) ?></h1>
                    <p class="manager-subtitle"><?= class_management_escape($lecture['class_name']) ?> · <?= class_management_escape($lecture['original_filename']) ?></p>
                </div>
                <a class="secondary-button" href="lectures.php?id=<?= $classId ?>">Back to materials</a>
            </header>
            <section class="manager-panel" aria-labelledby="preview-heading">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">TEXT PREVIEW</p>
                        <h2 id="preview-heading">Extracted content</h2>
                    </div>
                    <span class="class-count"><?= number_format($textLength) ?> characters</span>
                </div>
                <?php if ($wasTruncated): ?>
                    <p class="class-notice class-notice-success" role="status">
                        Showing the first <?= number_format($previewLimit) ?> characters. Download the original file to view the full document.
                    </p>
                <?php endif; ?>
                <pre class="extracted-text"><?= class_management_escape($previewText) ?></pre>
            </section>
        </div>
    </main>
</body>
</html>
