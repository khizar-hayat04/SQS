<?php

declare(strict_types=1);

function student_management_validate_student(array $input): array
{
    $name = $input['student_name'] ?? '';
    $sap = $input['sap'] ?? '';

    if (!is_string($name) || !is_string($sap)) {
        return [null, 'Enter a valid student name and SAP ID.'];
    }

    $name = trim($name);
    $sap = trim($sap);

    if (
        $name === ''
        || preg_match('//u', $name) !== 1
        || preg_match('/[\x00-\x1F\x7F]/u', $name) === 1
    ) {
        return [null, 'Student name is required and must contain valid text.'];
    }

    $nameLength = preg_match_all('/./us', $name);
    if ($nameLength === false || $nameLength > 150) {
        return [null, 'Student name must be 150 characters or fewer.'];
    }

    if (!preg_match('/^[A-Za-z0-9._\/-]{1,32}$/D', $sap)) {
        return [null, 'SAP ID must be 1–32 letters, numbers, dots, underscores, slashes, or hyphens.'];
    }

    return [[
        'name' => $name,
        'sap' => $sap,
    ], null];
}

function student_management_find_sap(PDO $pdo, int $classId, string $sap): ?array
{
    $statement = $pdo->prepare(
        'SELECT u.id, u.name, u.role, cs.id AS enrollment_id
         FROM users u
         LEFT JOIN class_students cs
           ON cs.student_user_id = u.id AND cs.class_id = :class_id
         WHERE u.sap = :sap
         LIMIT 1'
    );
    $statement->execute([
        'class_id' => $classId,
        'sap' => $sap,
    ]);

    $student = $statement->fetch();
    return $student === false ? null : $student;
}

function student_management_annotate_roster(PDO $pdo, int $classId, array $rows): array
{
    $saps = [];
    foreach ($rows as $row) {
        if ($row['status'] === 'ready') {
            $saps[] = $row['sap'];
        }
    }

    if ($saps === []) {
        return $rows;
    }

    $placeholders = implode(', ', array_fill(0, count($saps), '?'));
    $statement = $pdo->prepare(
        'SELECT u.sap, u.role, cs.id AS enrollment_id
         FROM users u
         LEFT JOIN class_students cs
           ON cs.student_user_id = u.id AND cs.class_id = ?
         WHERE u.sap IN (' . $placeholders . ')'
    );
    $statement->execute(array_merge([$classId], $saps));

    $existingAccounts = [];
    foreach ($statement->fetchAll() as $account) {
        $existingAccounts[strtolower($account['sap'])] = $account;
    }

    foreach ($rows as &$row) {
        if ($row['status'] !== 'ready') {
            continue;
        }
        $account = $existingAccounts[strtolower($row['sap'])] ?? null;
        if ($account === null) {
            continue;
        }

        if ($account['enrollment_id'] !== null) {
            $row['status'] = 'already_enrolled';
            $row['message'] = 'Student is already enrolled in this class';
        } else {
            $row['status'] = 'existing_account';
            $row['message'] = 'SAP ID already exists; account was not changed';
        }
    }
    unset($row);

    return $rows;
}

function student_management_create_account(
    PDO $pdo,
    int $classId,
    string $name,
    string $sap
): array {
    $temporaryPassword = bin2hex(random_bytes(16));
    $passwordHash = password_hash($temporaryPassword, PASSWORD_DEFAULT);
    if ($passwordHash === false) {
        throw new RuntimeException('Unable to secure the temporary password.');
    }

    $statement = $pdo->prepare(
        'INSERT INTO users (name, username, email, sap, password, role, must_change_password)
         VALUES (:name, :username, NULL, :sap, :password, \'student\', 1)'
    );
    $statement->execute([
        'name' => $name,
        'username' => 'student_' . bin2hex(random_bytes(16)),
        'sap' => $sap,
        'password' => $passwordHash,
    ]);
    $studentId = (int) $pdo->lastInsertId();

    $enrollment = $pdo->prepare(
        'INSERT INTO class_students (class_id, student_user_id)
         VALUES (:class_id, :student_user_id)'
    );
    $enrollment->execute([
        'class_id' => $classId,
        'student_user_id' => $studentId,
    ]);

    return [
        'name' => $name,
        'sap' => $sap,
        'password' => $temporaryPassword,
    ];
}

function student_management_store_credentials(
    int $teacherId,
    int $classId,
    array $credentials,
    ?string $downloadToken
): void {
    if ($credentials === []) {
        unset($_SESSION['pending_student_credentials']);
        return;
    }

    if ($downloadToken === null) {
        throw new RuntimeException('Unable to prepare the credentials download.');
    }

    $_SESSION['pending_student_credentials'] = [
        'token' => $downloadToken,
        'teacher_id' => $teacherId,
        'class_id' => $classId,
        'created_at' => time(),
        'rows' => $credentials,
    ];
}

function student_management_read_roster(array $file): array
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if (!is_int($error) || $error !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'The uploaded file exceeds the server upload limit.',
            UPLOAD_ERR_FORM_SIZE => 'The uploaded file is too large.',
            UPLOAD_ERR_PARTIAL => 'The file upload was incomplete. Please try again.',
            UPLOAD_ERR_NO_FILE => 'Choose an Excel roster file to upload.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server upload directory is unavailable.',
            UPLOAD_ERR_CANT_WRITE => 'The server could not save the uploaded file.',
            UPLOAD_ERR_EXTENSION => 'The upload was stopped by a server extension.',
        ];
        return [null, $messages[$error] ?? 'The file could not be uploaded.'];
    }

    $path = $file['tmp_name'] ?? '';
    $size = $file['size'] ?? 0;
    $originalName = $file['name'] ?? '';
    if (
        !is_string($path)
        || !is_string($originalName)
        || !is_int($size)
        || $size < 1
        || $size > 5 * 1024 * 1024
        || !is_uploaded_file($path)
    ) {
        return [null, 'Choose a valid Excel file no larger than 5 MB.'];
    }

    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!in_array($extension, ['xlsx', 'xls'], true)) {
        return [null, 'Only .xlsx and .xls Excel files are supported.'];
    }

    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!is_file($autoload)) {
        return [null, 'Excel import is not installed yet. Run Composer install in the project folder.'];
    }
    require_once $autoload;

    if (!class_exists(\PhpOffice\PhpSpreadsheet\IOFactory::class)) {
        return [null, 'Excel import is unavailable. Reinstall the project Composer dependencies.'];
    }
    require_once __DIR__ . '/StudentRosterReadFilter.php';

    try {
        $readerType = \PhpOffice\PhpSpreadsheet\IOFactory::identify($path);
        $expectedType = $extension === 'xlsx' ? 'Xlsx' : 'Xls';
        if ($readerType !== $expectedType) {
            return [null, 'The file contents do not match its Excel file extension.'];
        }

        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader($readerType);
        $reader->setReadDataOnly(true);
        $reader->setReadFilter(new StudentRosterReadFilter());
        $spreadsheet = $reader->load($path);
        $sheet = $spreadsheet->getActiveSheet();

        if ($sheet->getHighestDataRow() > 1001) {
            $spreadsheet->disconnectWorksheets();
            return [null, 'A roster can contain no more than 1,000 student rows.'];
        }

        $data = $sheet->toArray(null, true, true, false);
        $spreadsheet->disconnectWorksheets();
    } catch (Throwable $exception) {
        return [null, 'The Excel file could not be read. Check that it is a valid, unprotected workbook.'];
    }

    if (!isset($data[0]) || !is_array($data[0])) {
        return [null, 'The first row must contain Student Name and SAP ID headers.'];
    }

    $nameColumn = null;
    $sapColumn = null;
    foreach ($data[0] as $column => $header) {
        $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $header));
        if ($normalized === 'studentname') {
            if ($nameColumn !== null) {
                return [null, 'The first row contains more than one Student Name column.'];
            }
            $nameColumn = $column;
        } elseif ($normalized === 'sapid') {
            if ($sapColumn !== null) {
                return [null, 'The first row contains more than one SAP ID column.'];
            }
            $sapColumn = $column;
        }
    }

    if ($nameColumn === null || $sapColumn === null || $nameColumn === $sapColumn) {
        return [null, 'The first row must include distinct Student Name and SAP ID columns.'];
    }

    $rows = [];
    $sapCounts = [];
    foreach (array_slice($data, 1, null, true) as $index => $row) {
        $nameValue = $row[$nameColumn] ?? '';
        $sapValue = $row[$sapColumn] ?? '';
        if (!is_scalar($nameValue) || !is_scalar($sapValue)) {
            $nameValue = '';
            $sapValue = '';
        }

        $name = trim((string) $nameValue);
        $sap = trim((string) $sapValue);
        if ($name === '' && $sap === '') {
            continue;
        }

        $rowData = [
            'row_number' => (int) $index + 1,
            'name' => $name,
            'sap' => $sap,
            'status' => 'ready',
            'message' => 'Ready to import',
        ];

        $validSap = preg_match('/^[A-Za-z0-9._\/-]{1,32}$/D', $sap) === 1;
        if ($validSap) {
            $key = strtolower($sap);
            $sapCounts[$key] = ($sapCounts[$key] ?? 0) + 1;
        }

        if ($name === '') {
            $rowData['status'] = 'invalid';
            $rowData['message'] = 'Student name is missing';
        } elseif (preg_match('//u', $name) !== 1 || preg_match('/[\x00-\x1F\x7F]/u', $name) === 1) {
            $rowData['status'] = 'invalid';
            $rowData['message'] = 'Student name contains invalid text';
        } elseif (preg_match_all('/./us', $name) > 150) {
            $rowData['status'] = 'invalid';
            $rowData['message'] = 'Student name exceeds 150 characters';
        } elseif ($sap === '') {
            $rowData['status'] = 'invalid';
            $rowData['message'] = 'SAP ID is missing';
        } elseif (!$validSap) {
            $rowData['status'] = 'invalid';
            $rowData['message'] = 'SAP ID is invalid';
        }

        $rowData['valid_sap'] = $validSap;
        $rows[] = $rowData;
    }

    if ($rows === []) {
        return [null, 'The spreadsheet has no student rows to import.'];
    }

    foreach ($rows as &$row) {
        if ($row['valid_sap'] && $sapCounts[strtolower($row['sap'])] > 1) {
            if ($row['status'] === 'ready') {
                $row['status'] = 'duplicate';
                $row['message'] = 'SAP ID appears more than once in this file';
            } else {
                $row['message'] .= '; SAP ID also appears more than once in this file';
            }
        }
        unset($row['valid_sap']);
    }
    unset($row);

    return [$rows, null];
}
