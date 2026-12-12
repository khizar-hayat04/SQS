<?php

declare(strict_types=1);

const LECTURE_MAX_UPLOAD_BYTES = 20971520;

function lecture_storage_directory(): string
{
    return dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'lecture_materials';
}

function lecture_fetch_owned(PDO $pdo, int $lectureId, int $teacherId): ?array
{
    $statement = $pdo->prepare(
        'SELECT l.id, l.class_id, l.title, l.description, l.original_filename,
                l.stored_filename, l.file_extension, l.file_size, l.file_path,
                l.mime_type, l.upload_date, l.extraction_status,
                l.extraction_error, c.class_name
         FROM lectures l
         INNER JOIN classes c ON c.id = l.class_id
         WHERE l.id = :lecture_id AND c.teacher_id = :teacher_id
         LIMIT 1'
    );
    $statement->execute([
        'lecture_id' => $lectureId,
        'teacher_id' => $teacherId,
    ]);

    $lecture = $statement->fetch();
    return $lecture === false ? null : $lecture;
}

function lecture_requested_id(): int
{
    $lectureId = filter_input(
        INPUT_GET,
        'lecture_id',
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($lectureId === false || $lectureId === null) {
        http_response_code(404);
        exit('Lecture not found.');
    }

    return $lectureId;
}

function lecture_validate_details(array $input): array
{
    $title = $input['title'] ?? '';
    $description = $input['description'] ?? '';

    if (!is_string($title) || !is_string($description)) {
        return [null, 'Enter a valid lecture title and description.'];
    }

    $title = trim($title);
    $description = trim($description);

    if (preg_match('//u', $title) !== 1 || preg_match('//u', $description) !== 1) {
        return [null, 'Use valid text for the lecture details.'];
    }

    $titleLength = preg_match_all('/./us', $title);
    $descriptionLength = preg_match_all('/./us', $description);
    if ($title === '' || $titleLength > 150) {
        return [null, 'Lecture title is required and must be 150 characters or fewer.'];
    }

    if ($descriptionLength > 2000) {
        return [null, 'Description must be 2,000 characters or fewer.'];
    }

    return [[
        'title' => $title,
        'description' => $description === '' ? null : $description,
    ], null];
}

function lecture_validate_uploaded_file(array $upload): array
{
    $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
    if (!is_int($error)) {
        return [null, 'The uploaded file could not be validated.'];
    }

    if ($error !== UPLOAD_ERR_OK) {
        $message = $error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE
            ? 'The file exceeds the server upload limit.'
            : ($error === UPLOAD_ERR_NO_FILE
                ? 'Choose a lecture file to upload.'
                : 'The file upload did not complete. Please try again.');
        return [null, $message];
    }

    $temporaryPath = $upload['tmp_name'] ?? null;
    $originalName = $upload['name'] ?? null;
    $reportedSize = $upload['size'] ?? null;
    if (
        !is_string($temporaryPath)
        || !is_string($originalName)
        || !is_int($reportedSize)
        || !is_uploaded_file($temporaryPath)
    ) {
        return [null, 'The uploaded file could not be validated.'];
    }

    $size = filesize($temporaryPath);
    if ($size === false || $size < 1 || $size > LECTURE_MAX_UPLOAD_BYTES || $reportedSize !== $size) {
        return [null, 'Lecture files must be larger than 0 bytes and no more than 20 MB.'];
    }

    $safeOriginalName = basename(str_replace('\\', '/', $originalName));
    $safeOriginalName = preg_replace('/[\x00-\x1F\x7F]/', '', $safeOriginalName);
    if (!is_string($safeOriginalName) || $safeOriginalName === '' || preg_match('//u', $safeOriginalName) !== 1) {
        return [null, 'The original filename is invalid.'];
    }

    $extension = strtolower((string) pathinfo($safeOriginalName, PATHINFO_EXTENSION));
    $allowedMimeTypes = [
        'pdf' => ['application/pdf'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage', 'application/vnd.ms-office'],
        'pptx' => [
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/zip',
        ],
        'doc' => ['application/msword', 'application/x-ole-storage', 'application/vnd.ms-office'],
        'docx' => [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
        ],
        'txt' => ['text/plain'],
    ];

    if (!isset($allowedMimeTypes[$extension])) {
        return [null, 'Supported formats are PDF, PPT/PPTX, DOC/DOCX, and TXT.'];
    }

    $fileInfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($fileInfo === false) {
        return [null, 'File type validation is unavailable on this server.'];
    }

    $mimeType = finfo_file($fileInfo, $temporaryPath);
    finfo_close($fileInfo);
    if (!is_string($mimeType) || !in_array($mimeType, $allowedMimeTypes[$extension], true)) {
        return [null, 'The file contents do not match the selected file format.'];
    }

    if (in_array($extension, ['docx', 'pptx'], true) && $mimeType === 'application/zip') {
        if (!class_exists(ZipArchive::class)) {
            return [null, 'The server needs PHP ZIP support to validate DOCX and PPTX files.'];
        }

        $archive = new ZipArchive();
        if ($archive->open($temporaryPath, ZipArchive::CHECKCONS) !== true) {
            return [null, 'The Office document package is invalid.'];
        }
        $requiredPart = $extension === 'docx' ? 'word/document.xml' : 'ppt/presentation.xml';
        $hasOfficePart = $archive->locateName('[Content_Types].xml') !== false
            && $archive->locateName($requiredPart) !== false;
        $archive->close();
        if (!$hasOfficePart) {
            return [null, 'The file contents do not match the selected Office format.'];
        }
    }

    $nameLength = preg_match_all('/./us', $safeOriginalName);
    if ($nameLength === false || $nameLength > 255) {
        return [null, 'The filename must be 255 characters or fewer.'];
    }

    return [[
        'temporary_path' => $temporaryPath,
        'original_filename' => $safeOriginalName,
        'extension' => $extension,
        'mime_type' => $mimeType,
        'file_size' => $size,
    ], null];
}

function lecture_store_upload(
    PDO $pdo,
    int $classId,
    array $details,
    array $file
): array {
    $storageDirectory = lecture_storage_directory();
    if (!is_dir($storageDirectory) && !@mkdir($storageDirectory, 0700, true) && !is_dir($storageDirectory)) {
        throw new RuntimeException('Lecture storage could not be initialized.');
    }

    $storedFilename = bin2hex(random_bytes(16)) . '.' . $file['extension'];
    $absolutePath = $storageDirectory . DIRECTORY_SEPARATOR . $storedFilename;
    if (!@move_uploaded_file($file['temporary_path'], $absolutePath)) {
        throw new RuntimeException('The uploaded file could not be stored. Please try again.');
    }

    try {
        $statement = $pdo->prepare(
            'INSERT INTO lectures
                (class_id, title, description, original_filename, stored_filename,
                 file_extension, mime_type, file_size, file_path)
             VALUES
                (:class_id, :title, :description, :original_filename, :stored_filename,
                 :file_extension, :mime_type, :file_size, :file_path)'
        );
        $statement->execute([
            'class_id' => $classId,
            'title' => $details['title'],
            'description' => $details['description'],
            'original_filename' => $file['original_filename'],
            'stored_filename' => $storedFilename,
            'file_extension' => $file['extension'],
            'mime_type' => $file['mime_type'],
            'file_size' => $file['file_size'],
            'file_path' => $storedFilename,
        ]);
        $lectureId = (int) $pdo->lastInsertId();
        if ($lectureId < 1) {
            throw new RuntimeException('The lecture record could not be created.');
        }

        return [
            'id' => $lectureId,
            'class_id' => $classId,
            'stored_filename' => $storedFilename,
            'file_extension' => $file['extension'],
            'file_path' => $storedFilename,
        ];
    } catch (Throwable $exception) {
        if (is_file($absolutePath) && !unlink($absolutePath)) {
            error_log('Lecture upload cleanup failed after database error.');
        }
        throw $exception;
    }
}

function lecture_storage_path(array $lecture): ?string
{
    $storedFilename = $lecture['stored_filename'] ?? null;
    $extension = $lecture['file_extension'] ?? null;
    $filePath = $lecture['file_path'] ?? null;
    if (
        !is_string($storedFilename)
        || !is_string($extension)
        || !is_string($filePath)
        || basename($storedFilename) !== $storedFilename
        || $filePath !== $storedFilename
        || !preg_match('/\A[a-f0-9]{32}\.' . preg_quote($extension, '/') . '\z/', $storedFilename)
    ) {
        return null;
    }

    return lecture_storage_directory() . DIRECTORY_SEPARATOR . $storedFilename;
}

function lecture_content_type(string $extension): ?string
{
    $mimeTypes = [
        'pdf' => 'application/pdf',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'txt' => 'text/plain',
    ];

    return $mimeTypes[$extension] ?? null;
}

function lecture_format_size(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' bytes';
    }

    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }

    return number_format($bytes / 1024, 0) . ' KB';
}
