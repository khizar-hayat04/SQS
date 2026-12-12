<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/class_management.php';
require_once __DIR__ . '/../../includes/student_management.php';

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
$studentNameInput = '';
$sapInput = '';
$pendingCredentials = $_SESSION['pending_student_credentials'] ?? null;

if (
    is_array($pendingCredentials)
    && (!isset($pendingCredentials['teacher_id'], $pendingCredentials['class_id'], $pendingCredentials['token'], $pendingCredentials['rows'])
        || (int) $pendingCredentials['teacher_id'] !== $teacherId
        || !is_string($pendingCredentials['token'])
        || !is_array($pendingCredentials['rows'])
        || $pendingCredentials['rows'] === [])
) {
    unset($_SESSION['pending_student_credentials']);
    $pendingCredentials = null;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    class_management_require_csrf();
    $action = $_POST['action'] ?? '';

    if (!is_string($action)) {
        $pageError = 'Invalid student-management request.';
    } elseif ($action === 'add_student') {
        $studentNameInput = is_string($_POST['student_name'] ?? null)
            ? trim($_POST['student_name'])
            : '';
        $sapInput = is_string($_POST['sap'] ?? null) ? trim($_POST['sap']) : '';

        if (is_array($pendingCredentials)) {
            $pageError = 'Download the pending credentials file before creating more student accounts.';
        } else {
            [$studentDetails, $pageError] = student_management_validate_student($_POST);

            if ($studentDetails !== null) {
                $existingStudent = student_management_find_sap($pdo, $classId, $studentDetails['sap']);
                if ($existingStudent !== null) {
                    $pageError = $existingStudent['enrollment_id'] !== null
                        ? 'This SAP ID is already enrolled in this class.'
                        : 'This SAP ID already exists. No account was changed or enrolled.';
                } else {
                    try {
                        $downloadToken = bin2hex(random_bytes(32));
                        $pdo->beginTransaction();
                        $credentials = student_management_create_account(
                            $pdo,
                            $classId,
                            $studentDetails['name'],
                            $studentDetails['sap']
                        );
                        $pdo->commit();
                        student_management_store_credentials(
                            $teacherId,
                            $classId,
                            [$credentials],
                            $downloadToken
                        );
                        $_SESSION['student_flash'] = 'Student added. Download the temporary credentials before leaving this page.';
                        header('Location: students.php?id=' . $classId);
                        exit;
                    } catch (Throwable $exception) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        $pageError = 'The student could not be added. No account details were changed; verify the SAP ID and try again.';
                    }
                }
            }
        }
    } elseif ($action === 'preview_import') {
        if (!isset($_FILES['roster']) || !is_array($_FILES['roster'])) {
            $pageError = 'Choose an Excel roster file to upload.';
        } else {
            [$rows, $fileError] = student_management_read_roster($_FILES['roster']);
            if ($rows === null) {
                $pageError = $fileError ?? 'The roster file could not be read.';
            } else {
                $rows = student_management_annotate_roster($pdo, $classId, $rows);
                $_SESSION['student_import_preview'] = [
                    'token' => bin2hex(random_bytes(32)),
                    'teacher_id' => $teacherId,
                    'class_id' => $classId,
                    'created_at' => time(),
                    'confirmed' => false,
                    'rows' => $rows,
                ];
                $_SESSION['student_flash'] = 'Roster preview ready. Review each row before confirming the import.';
                header('Location: students.php?id=' . $classId);
                exit;
            }
        }
    } elseif ($action === 'confirm_import') {
        $preview = $_SESSION['student_import_preview'] ?? null;
        $previewToken = $_POST['preview_token'] ?? '';

        if (
            !is_array($preview)
            || !isset($preview['token'], $preview['teacher_id'], $preview['class_id'], $preview['rows'], $preview['confirmed'])
            || (int) $preview['teacher_id'] !== $teacherId
            || (int) $preview['class_id'] !== $classId
            || !is_string($preview['token'])
            || !is_string($previewToken)
            || !hash_equals($preview['token'], $previewToken)
            || !is_array($preview['rows'])
            || $preview['confirmed'] === true
        ) {
            $pageError = 'This roster preview is no longer available. Upload the file again.';
        } elseif (is_array($pendingCredentials)) {
            $pageError = 'Download the pending credentials file before importing another roster.';
        } else {
            $resultRows = $preview['rows'];
            $newCredentials = [];

            try {
                $downloadToken = bin2hex(random_bytes(32));
                $pdo->beginTransaction();
                foreach ($resultRows as &$row) {
                    if ($row['status'] !== 'ready') {
                        continue;
                    }

                    $existingStudent = student_management_find_sap($pdo, $classId, $row['sap']);
                    if ($existingStudent !== null) {
                        if ($existingStudent['enrollment_id'] !== null) {
                            $row['status'] = 'already_enrolled';
                            $row['message'] = 'Student was enrolled while you reviewed the preview';
                        } else {
                            $row['status'] = 'existing_account';
                            $row['message'] = 'SAP ID was registered while you reviewed the preview';
                        }
                        continue;
                    }

                    $newCredentials[] = student_management_create_account(
                        $pdo,
                        $classId,
                        $row['name'],
                        $row['sap']
                    );
                    $row['status'] = 'imported';
                    $row['message'] = 'Student account created and enrolled';
                }
                unset($row);
                $pdo->commit();

                $preview['rows'] = $resultRows;
                $preview['confirmed'] = true;
                $_SESSION['student_import_preview'] = $preview;
                student_management_store_credentials(
                    $teacherId,
                    $classId,
                    $newCredentials,
                    $downloadToken
                );

                $importedCount = count($newCredentials);
                $_SESSION['student_flash'] = $importedCount . ' student' . ($importedCount === 1 ? '' : 's')
                    . ' imported. ' . ($importedCount > 0
                        ? 'Download the temporary credentials before leaving this page.'
                        : 'No new accounts were created; review the row statuses below.');
                header('Location: students.php?id=' . $classId);
                exit;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $pageError = 'The import could not be completed. No roster rows were imported. Refresh the preview and try again.';
            }
        }
    } elseif ($action === 'remove_student') {
        $studentIdValue = $_POST['student_user_id'] ?? '';
        $studentId = is_string($studentIdValue) && ctype_digit($studentIdValue)
            ? (int) $studentIdValue
            : 0;

        if ($studentId < 1) {
            $pageError = 'Select a valid student to remove.';
        } else {
            $statement = $pdo->prepare(
                'DELETE FROM class_students
                 WHERE class_id = :class_id AND student_user_id = :student_user_id'
            );
            $statement->execute([
                'class_id' => $classId,
                'student_user_id' => $studentId,
            ]);
            $_SESSION['student_flash'] = $statement->rowCount() === 1
                ? 'Student removed from this class.'
                : 'That student is no longer enrolled in this class.';
            header('Location: students.php?id=' . $classId);
            exit;
        }
    } else {
        $pageError = 'Invalid student-management request.';
    }
}

$search = $_GET['q'] ?? '';
if (!is_string($search)) {
    $search = '';
}
$search = trim($search);
if (preg_match('//u', $search) !== 1) {
    $search = '';
    $pageError = 'Search text must be valid UTF-8.';
} elseif (preg_match_all('/./us', $search) > 100) {
    $search = '';
    $pageError = 'Search text must be 100 characters or fewer.';
}

$studentSql = 'SELECT u.id, u.name, u.sap, cs.enrolled_at
               FROM class_students cs
               INNER JOIN users u ON u.id = cs.student_user_id
               WHERE cs.class_id = :class_id AND u.role = \'student\'';
$studentParameters = ['class_id' => $classId];
if ($search !== '') {
    $studentSql .= ' AND (u.name LIKE :name_search OR u.sap LIKE :sap_search)';
    $studentParameters['name_search'] = '%' . $search . '%';
    $studentParameters['sap_search'] = '%' . $search . '%';
}
$studentSql .= ' ORDER BY u.name ASC, u.id ASC';
$studentStatement = $pdo->prepare($studentSql);
$studentStatement->execute($studentParameters);
$students = $studentStatement->fetchAll();

$countStatement = $pdo->prepare(
    'SELECT COUNT(*)
     FROM class_students cs
     INNER JOIN users u ON u.id = cs.student_user_id
     WHERE cs.class_id = :class_id AND u.role = \'student\''
);
$countStatement->execute(['class_id' => $classId]);
$studentCount = (int) $countStatement->fetchColumn();

$preview = $_SESSION['student_import_preview'] ?? null;
$previewForClass = is_array($preview)
    && isset($preview['teacher_id'], $preview['class_id'], $preview['rows'], $preview['token'])
    && (int) $preview['teacher_id'] === $teacherId
    && (int) $preview['class_id'] === $classId
    && is_array($preview['rows'])
    && is_string($preview['token']);
$pendingMatchesClass = is_array($pendingCredentials)
    && (int) $pendingCredentials['class_id'] === $classId;
$pendingClass = null;
if (is_array($pendingCredentials) && !$pendingMatchesClass) {
    $pendingClass = class_management_fetch_owned(
        $pdo,
        (int) $pendingCredentials['class_id'],
        $teacherId
    );
}

$flashMessage = $_SESSION['student_flash'] ?? '';
unset($_SESSION['student_flash']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Students | <?= class_management_escape($class['class_name']) ?></title>
    <link rel="stylesheet" href="../../assets/css/practice.css">
    <script src="../../assets/js/classes.js" defer></script>
</head>
<body>
    <main class="class-management">
        <div class="manager-shell">
            <header class="manager-header">
                <div>
                    <p class="eyebrow">CLASS ROSTER</p>
                    <h1>Students</h1>
                    <p class="manager-subtitle">
                        <?= class_management_escape($class['class_name']) ?>
                        <span class="role-badge"><?= class_management_escape($class['course_code']) ?></span>
                    </p>
                </div>
                <a class="secondary-button" href="view.php?id=<?= $classId ?>">Back to class</a>
            </header>

            <?php if (is_string($flashMessage) && $flashMessage !== ''): ?>
                <p class="class-notice class-notice-success" role="status"><?= class_management_escape($flashMessage) ?></p>
            <?php endif; ?>
            <?php if ($pageError !== ''): ?>
                <p class="class-notice class-notice-error" role="alert"><?= class_management_escape($pageError) ?></p>
            <?php endif; ?>

            <?php if ($pendingMatchesClass): ?>
                <section class="manager-panel credentials-panel" aria-labelledby="credentials-heading">
                    <p class="eyebrow">ONE-TIME DOWNLOAD</p>
                    <h2 id="credentials-heading">Temporary student credentials</h2>
                    <p class="detail-description">Download and securely share this CSV now. It is available only once and will not be stored in the database.</p>
                    <form action="download_credentials.php?id=<?= $classId ?>" method="post">
                        <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                        <input type="hidden" name="download_token" value="<?= class_management_escape($pendingCredentials['token']) ?>">
                        <button class="login-button" type="submit">Download credentials CSV</button>
                    </form>
                </section>
            <?php elseif (is_array($pendingCredentials) && $pendingClass !== null): ?>
                <p class="class-notice class-notice-error" role="status">
                    Download the pending credentials for
                    <a class="text-link" href="students.php?id=<?= (int) $pendingCredentials['class_id'] ?>">
                        <?= class_management_escape($pendingClass['class_name']) ?>
                    </a>
                    before creating or importing more student accounts.
                </p>
            <?php endif; ?>

            <section class="manager-panel" aria-labelledby="roster-heading">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">ENROLLED STUDENTS</p>
                        <h2 id="roster-heading">Class roster</h2>
                    </div>
                    <span class="class-count"><?= $studentCount ?> <?= $studentCount === 1 ? 'student' : 'students' ?></span>
                </div>

                <form action="students.php" method="get" class="roster-search">
                    <input type="hidden" name="id" value="<?= $classId ?>">
                    <label class="visually-hidden" for="student-search">Search students by name or SAP ID</label>
                    <input id="student-search" name="q" type="search" maxlength="100"
                           value="<?= class_management_escape($search) ?>"
                           placeholder="Search by student name or SAP ID">
                    <button class="secondary-button" type="submit">Search</button>
                    <?php if ($search !== ''): ?>
                        <a class="text-link" href="students.php?id=<?= $classId ?>">Clear</a>
                    <?php endif; ?>
                </form>

                <?php if ($students === []): ?>
                    <p class="empty-state">
                        <?= $search === '' ? 'No students are enrolled in this class yet.' : 'No students match this search.' ?>
                    </p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="roster-table">
                            <thead>
                                <tr>
                                    <th scope="col">Student name</th>
                                    <th scope="col">SAP ID</th>
                                    <th scope="col">Enrolled</th>
                                    <th scope="col"><span class="visually-hidden">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($students as $student): ?>
                                    <tr>
                                        <td><?= class_management_escape($student['name']) ?></td>
                                        <td><?= class_management_escape($student['sap']) ?></td>
                                        <td><?= class_management_escape($student['enrolled_at']) ?></td>
                                        <td>
                                            <form action="students.php?id=<?= $classId ?>" method="post"
                                                  data-confirm="Remove <?= class_management_escape($student['name']) ?> from this class?">
                                                <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                                                <input type="hidden" name="action" value="remove_student">
                                                <input type="hidden" name="student_user_id" value="<?= (int) $student['id'] ?>">
                                                <button class="danger-button" type="submit">Remove</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <div class="student-tools-grid">
                <section class="manager-panel" aria-labelledby="add-student-heading">
                    <p class="eyebrow">INDIVIDUAL ENROLLMENT</p>
                    <h2 id="add-student-heading">Add a student</h2>
                    <p class="detail-description">A new student account will be created with a temporary password.</p>
                    <form action="students.php?id=<?= $classId ?>" method="post" class="class-form">
                        <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                        <input type="hidden" name="action" value="add_student">
                        <div class="field">
                            <label for="student-name">Student name</label>
                            <input id="student-name" name="student_name" type="text" maxlength="150"
                                   value="<?= class_management_escape($studentNameInput) ?>" required>
                        </div>
                        <div class="field">
                            <label for="student-sap">SAP ID</label>
                            <input id="student-sap" name="sap" type="text" maxlength="32"
                                   value="<?= class_management_escape($sapInput) ?>" required>
                        </div>
                        <button class="login-button" type="submit" <?= is_array($pendingCredentials) ? 'disabled' : '' ?>>Add student</button>
                    </form>
                </section>

                <section class="manager-panel" aria-labelledby="import-heading">
                    <p class="eyebrow">BULK ENROLLMENT</p>
                    <h2 id="import-heading">Import Excel roster</h2>
                    <p class="detail-description">Upload an .xlsx or .xls file with <strong>Student Name</strong> and <strong>SAP ID</strong> headers in the first row. Maximum 5 MB and 1,000 student rows.</p>
                    <form action="students.php?id=<?= $classId ?>" method="post" enctype="multipart/form-data" class="class-form">
                        <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                        <input type="hidden" name="action" value="preview_import">
                        <div class="field">
                            <label for="roster">Excel file</label>
                            <input id="roster" name="roster" type="file" accept=".xlsx,.xls" required>
                        </div>
                        <button class="login-button" type="submit">Upload and preview</button>
                    </form>
                </section>
            </div>

            <?php if ($previewForClass): ?>
                <?php
                $readyCount = 0;
                foreach ($preview['rows'] as $previewRow) {
                    if ($previewRow['status'] === ($preview['confirmed'] ? 'imported' : 'ready')) {
                        $readyCount++;
                    }
                }
                ?>
                <section class="manager-panel" aria-labelledby="preview-heading">
                    <div class="panel-heading">
                        <div>
                            <p class="eyebrow"><?= $preview['confirmed'] ? 'IMPORT RESULTS' : 'CHECK BEFORE IMPORTING' ?></p>
                            <h2 id="preview-heading"><?= $preview['confirmed'] ? 'Roster results' : 'Import preview' ?></h2>
                        </div>
                        <span class="class-count"><?= $readyCount ?> <?= $preview['confirmed'] ? 'imported' : 'ready' ?></span>
                    </div>
                    <div class="table-wrap">
                        <table class="roster-table preview-table">
                            <thead>
                                <tr>
                                    <th scope="col">Row</th>
                                    <th scope="col">Student name</th>
                                    <th scope="col">SAP ID</th>
                                    <th scope="col">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($preview['rows'] as $previewRow): ?>
                                    <tr>
                                        <td><?= (int) $previewRow['row_number'] ?></td>
                                        <td><?= class_management_escape($previewRow['name']) ?></td>
                                        <td><?= class_management_escape($previewRow['sap']) ?></td>
                                        <td><span class="roster-status status-<?= class_management_escape($previewRow['status']) ?>"><?= class_management_escape($previewRow['message']) ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($preview['confirmed'] !== true && $readyCount > 0): ?>
                        <form action="students.php?id=<?= $classId ?>" method="post" class="confirm-import-form"
                              data-confirm="Create accounts and enroll the <?= $readyCount ?> eligible student(s)?">
                            <input type="hidden" name="csrf_token" value="<?= class_management_escape($csrfToken) ?>">
                            <input type="hidden" name="action" value="confirm_import">
                            <input type="hidden" name="preview_token" value="<?= class_management_escape($preview['token']) ?>">
                            <button class="login-button" type="submit" <?= is_array($pendingCredentials) ? 'disabled' : '' ?>>Confirm import</button>
                        </form>
                    <?php elseif ($preview['confirmed'] !== true): ?>
                        <p class="empty-state">There are no eligible new students to import. Correct the file and upload it again if needed.</p>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </div>
    </main>
</body>
</html>
