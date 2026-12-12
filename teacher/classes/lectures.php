<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/class_management.php';
require_once __DIR__ . '/../../includes/lecture_management.php';
require_once __DIR__ . '/../../includes/lecture_text_extraction.php';

$user = require_role('teacher', '../../index.php');
$teacherId = (int) $user['id'];
$classId = class_management_requested_id();
$pdo = require __DIR__ . '/../../config/database.php';
$class = class_management_fetch_owned($pdo, $classId, $teacherId);

if ($class === null) {
    http_response_code(404);
    exit('Class not found.');
}

$csrfToken = class_management_csrf_token();
$pageError = '';
$titleInput = '';
$descriptionInput = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    class_management_require_csrf();
    [$details, $pageError] = lecture_validate_details($_POST);
    $titleInput = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
    $descriptionInput = is_string($_POST['description'] ?? null) ? trim($_POST['description']) : '';

    if ($details !== null) {
        $upload = $_FILES['lecture_file'] ?? null;
        if (!is_array($upload)) {
            $pageError = 'Choose a lecture file to upload.';
        } else {
            [$file, $pageError] = lecture_validate_uploaded_file($upload);
            if ($file !== null) {
                try {
                    $lecture = lecture_store_upload($pdo, $classId, $details, $file);
                    try {
                        $extraction = lecture_process_and_save_extraction($pdo, $lecture);
                        $_SESSION['class_flash'] = $extraction['status'] === 'completed'
                            ? 'Lecture uploaded and text extracted successfully.'
                                . ($extraction['error'] !== null ? ' ' . $extraction['error'] : '')
                            : 'Lecture uploaded, but text extraction failed: ' . $extraction['error']
                                . ' Use Retry extraction after correcting the issue.';
                    } catch (Throwable $exception) {
                        error_log('Lecture extraction result could not be saved: ' . $exception->getMessage());
                        $_SESSION['class_flash'] = 'Lecture uploaded. Extraction remains pending because its status could not be saved; retry it from the materials list.';
                    }
                    header('Location: lectures.php?id=' . $classId);
                    exit;
                } catch (PDOException $exception) {
                    error_log('Lecture upload database operation failed: ' . $exception->getMessage());
                    $pageError = 'The lecture material could not be saved. Please try again.';
                } catch (RuntimeException $exception) {
                    $pageError = $exception->getMessage();
                } catch (Throwable $exception) {
                    error_log('Lecture upload database operation failed: ' . $exception->getMessage());
                    $pageError = 'The lecture material could not be saved. Please try again.';
                }
            }
        }
    }
}

$statement = $pdo->prepare(
    'SELECT id, title, description, original_filename, file_extension, file_size, upload_date,
            extraction_status, extraction_error
     FROM lectures
     WHERE class_id = :class_id
     ORDER BY upload_date DESC, id DESC'
);
$statement->execute(['class_id' => $classId]);
$lectures = $statement->fetchAll();
$flashMessage = $_SESSION['class_flash'] ?? '';
unset($_SESSION['class_flash']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Lecture Materials | <?= class_management_escape($class['class_name']) ?></title>
    <link rel="stylesheet" href="../../assets/css/practice.css">
    <script src="../../assets/js/classes.js" defer></script>
</head>
<body>
    <main class="class-management">
        <div class="manager-shell">
            <header class="manager-header">
                <div>
                    <p class="eyebrow">CLASS MATERIALS</p>
                    <h1>Lecture Materials</h1>
                    <p class="manager-subtitle"><?= class_management_escape($class['class_name']) ?> · <?= class_management_escape($class['course_code']) ?></p>
                </div>
                <a class="secondary-button" href="view.php?id=<?= $classId ?>">Back to class</a>
            </header>

            <?php if (is_string($flashMessage) && $flashMessage !== ''): ?>
                <p class="class-notice class-notice-success" role="status"><?= class_management_escape($flashMessage) ?></p>
            <?php endif; ?>
            <?php if ($pageError !== ''): ?>
                <p class="class-notice class-notice-error" role="alert"><?= class_management_escape($pageError) ?></p>
            <?php endif; ?>

            <section class="manager-panel" aria-labelledby="lectures-heading">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">TEACHING RESOURCES</p>
                        <h2 id="lectures-heading">Uploaded materials</h2>
                    </div>
                    <span class="class-count"><?= count($lectures) ?> <?= count($lectures) === 1 ? 'file' : 'files' ?></span>
                </div>
                <?php if ($lectures === []): ?>
                    <p class="empty-state">No lecture materials have been uploaded to this class.</p>
                <?php else: ?>
                    <div class="lecture-list">
                        <?php foreach ($lectures as $lecture): ?>
                            <article class="lecture-card">
                                <div class="lecture-card-content">
                                    <span class="course-code"><?= class_management_escape(strtoupper($lecture['file_extension'])) ?></span>
                                    <h3><?= class_management_escape($lecture['title']) ?></h3>
                                    <p class="lecture-filename"><?= class_management_escape($lecture['original_filename']) ?></p>
                                    <?php if ($lecture['description'] !== null && $lecture['description'] !== ''): ?>
                                        <p class="class-description"><?= nl2br(class_management_escape($lecture['description'])) ?></p>
                                    <?php endif; ?>
                                    <p class="lecture-meta">
                                        <?= class_management_escape(lecture_format_size((int) $lecture['file_size'])) ?>
                                        <span aria-hidden="true">·</span>
                                        Uploaded <?= class_management_escape($lecture['upload_date']) ?>
                                    </p>
                                    <p class="extraction-status extraction-status-<?= class_management_escape($lecture['extraction_status']) ?>">
                                        Text extraction: <?= class_management_escape(ucfirst($lecture['extraction_status'])) ?>
                                    </p>
                                    <?php if ($lecture['extraction_error'] !== null && $lecture['extraction_error'] !== ''): ?>
                                        <p class="extraction-message"><?= class_management_escape($lecture['extraction_error']) ?></p>
                                    <?php endif; ?>
                                </div>
                                <div class="class-actions lecture-actions">
                                    <a class="secondary-button" href="download_lecture.php?lecture_id=<?= (int) $lecture['id'] ?>">Download</a>
                                    <?php if (in_array($lecture['file_extension'], ['pdf', 'txt'], true)): ?>
                                        <a class="secondary-button" href="download_lecture.php?lecture_id=<?= (int) $lecture['id'] ?>&amp;open=1" target="_blank" rel="noopener">Open</a>
                                    <?php endif; ?>
                                    <a class="secondary-button" href="edit_lecture.php?lecture_id=<?= (int) $lecture['id'] ?>">Edit</a>
                                    <?php if ($lecture['extraction_status'] === 'completed'): ?>
                                        <a class="secondary-button" href="preview_text.php?lecture_id=<?= (int) $lecture['id'] ?>">Preview text</a>
                                        <a class="secondary-button" href="../quizzes/create.php?lecture_id=<?= (int) $lecture['id'] ?>">Generate AI Quiz</a>
                                    <?php endif; ?>
                                    <?php if (in_array($lecture['extraction_status'], ['pending', 'failed'], true)): ?>
                                        <form action="retry_extraction.php?lecture_id=<?= (int) $lecture['id'] ?>" method="post">
                                            <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                                            <button class="secondary-button" type="submit">Retry extraction</button>
                                        </form>
                                    <?php endif; ?>
                                    <form action="delete_lecture.php?lecture_id=<?= (int) $lecture['id'] ?>" method="post"
                                          data-confirm="Delete this lecture and its uploaded file? This cannot be undone.">
                                        <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                                        <input type="hidden" name="class_id" value="<?= $classId ?>">
                                        <button class="danger-button" type="submit">Delete</button>
                                    </form>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>

            <section class="manager-panel create-panel" aria-labelledby="upload-heading">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">ADD A RESOURCE</p>
                        <h2 id="upload-heading">Upload lecture material</h2>
                    </div>
                </div>
                <p class="detail-description upload-help">PDF, PPT/PPTX, DOC/DOCX, or TXT · Maximum 20 MB.</p>
                <form action="lectures.php?id=<?= $classId ?>" method="post" class="class-form" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                    <div class="field">
                        <label for="lecture-title">Lecture title</label>
                        <input id="lecture-title" name="title" type="text" maxlength="150"
                               value="<?= class_management_escape($titleInput) ?>" required>
                    </div>
                    <div class="field">
                        <label for="lecture-description">Description <span class="optional-label">Optional</span></label>
                        <textarea id="lecture-description" name="description" rows="4" maxlength="2000"><?= class_management_escape($descriptionInput) ?></textarea>
                    </div>
                    <div class="field">
                        <label for="lecture-file">File</label>
                        <input id="lecture-file" name="lecture_file" type="file"
                               accept=".pdf,.ppt,.pptx,.doc,.docx,.txt" required>
                    </div>
                    <button class="login-button" type="submit">Upload material</button>
                </form>
            </section>
        </div>
    </main>
</body>
</html>
