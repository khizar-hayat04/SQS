<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lecture_management.php';

final class LectureTextExtractionException extends RuntimeException
{
}

const LECTURE_MAX_EXTRACTED_TEXT_BYTES = 1048576;
const LECTURE_MAX_OFFICE_XML_BYTES = 8388608;

function lecture_extract_document_text(string $path, string $extension): array
{
    try {
        if (!is_file($path) || !is_readable($path)) {
            throw new LectureTextExtractionException('The stored lecture file is missing or unreadable.');
        }

        if ($extension === 'pdf') {
            $text = lecture_extract_pdf_text($path);
        } elseif ($extension === 'docx' || $extension === 'pptx') {
            $text = lecture_extract_ooxml_text($path, $extension);
        } elseif ($extension === 'txt') {
            $text = lecture_extract_plain_text($path);
        } elseif ($extension === 'doc' || $extension === 'ppt') {
            $text = lecture_extract_legacy_office_text($path);
        } else {
            throw new LectureTextExtractionException('Text extraction is not supported for this file type.');
        }

        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+\n/u', "\n", $text);
        $text = is_string($text) ? trim($text) : '';
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        if ($text === '') {
            $message = $extension === 'pdf'
                ? 'No embedded text was found. This may be a scanned PDF; OCR is not available.'
                : 'No readable text was found in the document.';
            throw new LectureTextExtractionException($message);
        }

        $notice = null;
        if (strlen($text) >= LECTURE_MAX_EXTRACTED_TEXT_BYTES) {
            $text = mb_strcut($text, 0, LECTURE_MAX_EXTRACTED_TEXT_BYTES, 'UTF-8');
            $notice = 'Extracted text was limited to the first 1 MB to keep previews manageable.';
        }

        return ['text' => $text, 'error' => $notice];
    } catch (LectureTextExtractionException $exception) {
        return ['text' => null, 'error' => $exception->getMessage()];
    } catch (Throwable $exception) {
        error_log('Lecture text extraction failed: ' . $exception->getMessage());
        return [
            'text' => null,
            'error' => 'The document could not be processed. Check that the file is valid, then retry.',
        ];
    }
}

function lecture_extract_pdf_text(string $path): string
{
    if (!class_exists(\Smalot\PdfParser\Parser::class)) {
        throw new LectureTextExtractionException('PDF extraction is unavailable. Run Composer install and retry.');
    }

    $parser = new \Smalot\PdfParser\Parser();
    $document = $parser->parseFile($path);
    return $document->getText();
}

function lecture_extract_plain_text(string $path): string
{
    $contents = @file_get_contents($path, false, null, 0, LECTURE_MAX_EXTRACTED_TEXT_BYTES * 2 + 4);
    if (!is_string($contents)) {
        throw new LectureTextExtractionException('The text file could not be read.');
    }

    if (substr($contents, 0, 3) === "\xEF\xBB\xBF") {
        return substr($contents, 3);
    }
    if (substr($contents, 0, 2) === "\xFF\xFE") {
        return mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16LE');
    }
    if (substr($contents, 0, 2) === "\xFE\xFF") {
        return mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16BE');
    }

    return mb_convert_encoding($contents, 'UTF-8', 'UTF-8');
}

function lecture_extract_ooxml_text(string $path, string $extension): string
{
    if (!class_exists(ZipArchive::class) || !class_exists(DOMDocument::class)) {
        throw new LectureTextExtractionException('DOCX/PPTX extraction requires PHP ZIP and DOM extensions.');
    }

    $archive = new ZipArchive();
    if ($archive->open($path, ZipArchive::CHECKCONS) !== true) {
        throw new LectureTextExtractionException('The Office document package is invalid.');
    }

    try {
        if ($archive->numFiles > 5000) {
            throw new LectureTextExtractionException('The Office document contains too many internal parts.');
        }

        if ($extension === 'docx') {
            $xmlParts = ['word/document.xml'];
        } else {
            $xmlParts = [];
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $name = $archive->getNameIndex($index);
                if (is_string($name) && preg_match('~\Appt/slides/slide[0-9]+\.xml\z~', $name)) {
                    $xmlParts[] = $name;
                }
            }
            natsort($xmlParts);
            $xmlParts = array_values($xmlParts);
        }

        if ($xmlParts === []) {
            throw new LectureTextExtractionException('No readable document or slide text was found.');
        }

        $totalXmlBytes = 0;
        foreach ($xmlParts as $part) {
            $statistics = $archive->statName($part);
            if (!is_array($statistics) || !isset($statistics['size'])) {
                throw new LectureTextExtractionException('An Office document part could not be inspected.');
            }
            $totalXmlBytes += (int) $statistics['size'];
            if ($totalXmlBytes > LECTURE_MAX_OFFICE_XML_BYTES) {
                throw new LectureTextExtractionException('Office document text parts exceed the safe processing limit.');
            }
        }

        $namespace = $extension === 'docx'
            ? 'http://schemas.openxmlformats.org/wordprocessingml/2006/main'
            : 'http://schemas.openxmlformats.org/drawingml/2006/main';
        $prefix = $extension === 'docx' ? 'w' : 'a';
        $paragraphQuery = $extension === 'docx' ? '//w:p' : '//a:p';
        $textQuery = $extension === 'docx'
            ? './/w:t | .//w:tab | .//w:br'
            : './/a:t | .//a:br';

        $text = '';
        foreach ($xmlParts as $part) {
            $xml = $archive->getFromName($part);
            if (!is_string($xml) || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
                throw new LectureTextExtractionException('An Office document part contains invalid or unsupported XML.');
            }

            $document = new DOMDocument();
            $previousErrorMode = libxml_use_internal_errors(true);
            $loaded = @$document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorMode);
            if (!$loaded) {
                throw new LectureTextExtractionException('An Office document part contains invalid XML.');
            }

            $xpath = new DOMXPath($document);
            $xpath->registerNamespace($prefix, $namespace);
            $paragraphs = $xpath->query($paragraphQuery);
            if ($paragraphs === false) {
                throw new LectureTextExtractionException('Text could not be read from the Office document.');
            }

            foreach ($paragraphs as $paragraph) {
                $parts = $xpath->query($textQuery, $paragraph);
                if ($parts === false) {
                    continue;
                }

                $line = '';
                foreach ($parts as $partNode) {
                    if ($partNode->localName === 'tab') {
                        $line .= "\t";
                    } elseif ($partNode->localName === 'br') {
                        $line .= "\n";
                    } else {
                        $line .= $partNode->textContent;
                    }
                }
                $text .= $line . "\n";
            }

            if (strlen($text) >= LECTURE_MAX_EXTRACTED_TEXT_BYTES) {
                break;
            }
        }

        return $text;
    } finally {
        $archive->close();
    }
}

function lecture_extract_legacy_office_text(string $path): string
{
    if (!function_exists('proc_open')) {
        throw new LectureTextExtractionException('Legacy DOC/PPT extraction requires PHP proc_open and LibreOffice.');
    }

    $executable = lecture_find_libreoffice();
    if ($executable === null) {
        throw new LectureTextExtractionException(
            'Legacy DOC/PPT extraction needs LibreOffice. Install it and configure LIBREOFFICE_PATH, then retry.'
        );
    }

    $temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR
        . 'lecture-extraction-' . bin2hex(random_bytes(16));
    if (!@mkdir($temporaryDirectory, 0700, true)) {
        throw new LectureTextExtractionException('A temporary extraction workspace could not be created.');
    }

    try {
        $profileDirectory = $temporaryDirectory . DIRECTORY_SEPARATOR . 'profile';
        $outputDirectory = $temporaryDirectory . DIRECTORY_SEPARATOR . 'output';
        if (!@mkdir($profileDirectory) || !@mkdir($outputDirectory)) {
            throw new LectureTextExtractionException('A temporary extraction workspace could not be initialized.');
        }

        $profilePath = str_replace('\\', '/', $profileDirectory);
        $profilePath = preg_replace_callback(
            '/[^A-Za-z0-9\/:._~-]/',
            static function (array $matches): string {
                return rawurlencode($matches[0]);
            },
            $profilePath
        );
        if (!is_string($profilePath)) {
            throw new LectureTextExtractionException('The temporary extraction workspace is invalid.');
        }

        $command = [
            $executable,
            '--headless',
            '-env:UserInstallation=file:///' . ltrim($profilePath, '/'),
            '--convert-to',
            'txt:Text',
            '--outdir',
            $outputDirectory,
            $path,
        ];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new LectureTextExtractionException('LibreOffice could not be started for legacy Office conversion.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $startedAt = microtime(true);
        $exitCode = null;
        $timedOut = false;
        do {
            $status = proc_get_status($process);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            if (!$status['running']) {
                $exitCode = $status['exitcode'];
                break;
            }
            if (microtime(true) - $startedAt > 20) {
                $timedOut = true;
                proc_terminate($process);
                break;
            }
            usleep(100000);
        } while (true);

        fclose($pipes[1]);
        fclose($pipes[2]);
        $closeCode = proc_close($process);
        if ($timedOut) {
            throw new LectureTextExtractionException('LibreOffice took too long to convert this file. Retry later.');
        }
        if ($exitCode === -1) {
            $exitCode = $closeCode;
        }

        $outputPath = $outputDirectory . DIRECTORY_SEPARATOR
            . pathinfo($path, PATHINFO_FILENAME) . '.txt';
        if ($exitCode !== 0 || !is_file($outputPath) || !is_readable($outputPath)) {
            throw new LectureTextExtractionException('LibreOffice could not extract text from this legacy Office file.');
        }

        $text = @file_get_contents(
            $outputPath,
            false,
            null,
            0,
            LECTURE_MAX_EXTRACTED_TEXT_BYTES + 4
        );
        if (!is_string($text)) {
            throw new LectureTextExtractionException('Converted text could not be read.');
        }

        return mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    } finally {
        lecture_remove_extraction_directory($temporaryDirectory);
    }
}

function lecture_find_libreoffice(): ?string
{
    $configuredPath = getenv('LIBREOFFICE_PATH');
    if (is_string($configuredPath) && trim($configuredPath) !== '') {
        $configuredPath = trim($configuredPath);
        if (is_file($configuredPath) || in_array(strtolower($configuredPath), ['soffice', 'soffice.exe'], true)) {
            return $configuredPath;
        }
        return null;
    }

    foreach ([
        'C:\\Program Files\\LibreOffice\\program\\soffice.exe',
        'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.exe',
    ] as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    $pathEnvironment = getenv('PATH');
    if (is_string($pathEnvironment)) {
        $executableName = PHP_OS_FAMILY === 'Windows' ? 'soffice.exe' : 'soffice';
        foreach (explode(PATH_SEPARATOR, $pathEnvironment) as $directory) {
            $directory = trim($directory, " \t\n\r\0\x0B\"");
            if ($directory !== '' && is_file($directory . DIRECTORY_SEPARATOR . $executableName)) {
                return $directory . DIRECTORY_SEPARATOR . $executableName;
            }
        }
    }

    return null;
}

function lecture_remove_extraction_directory(string $directory): void
{
    $temporaryRoot = realpath(sys_get_temp_dir());
    $target = realpath($directory);
    if (
        $temporaryRoot === false
        || $target === false
        || strpos(strtolower($target), strtolower($temporaryRoot . DIRECTORY_SEPARATOR . 'lecture-extraction-')) !== 0
    ) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $entryPath = $entry->getPathname();
        if ($entry->isDir() && !$entry->isLink()) {
            if (!@rmdir($entryPath)) {
                error_log('Temporary Office extraction directory cleanup failed.');
            }
        } elseif (!@unlink($entryPath)) {
            error_log('Temporary Office extraction file cleanup failed.');
        }
    }
    if (!@rmdir($target)) {
        error_log('Temporary Office extraction workspace cleanup failed.');
    }
}

function lecture_save_extraction_result(
    PDO $pdo,
    int $lectureId,
    int $classId,
    array $result
): array {
    $status = is_string($result['text'] ?? null) ? 'completed' : 'failed';
    $error = is_string($result['error'] ?? null) ? $result['error'] : null;
    if ($error !== null) {
        $error = mb_strcut($error, 0, 500, 'UTF-8');
    }

    if ($status === 'completed') {
        $statement = $pdo->prepare(
            'UPDATE lectures
             SET extracted_text = :extracted_text,
                 extraction_status = :extraction_status,
                 extraction_error = :extraction_error
             WHERE id = :id AND class_id = :class_id'
        );
        $statement->execute([
            'extracted_text' => $result['text'],
            'extraction_status' => $status,
            'extraction_error' => $error,
            'id' => $lectureId,
            'class_id' => $classId,
        ]);
    } else {
        $statement = $pdo->prepare(
            'UPDATE lectures
             SET extraction_status = :extraction_status,
                 extraction_error = :extraction_error
             WHERE id = :id AND class_id = :class_id'
        );
        $statement->execute([
            'extraction_status' => $status,
            'extraction_error' => $error,
            'id' => $lectureId,
            'class_id' => $classId,
        ]);
    }

    if ($statement->rowCount() === 0) {
        $check = $pdo->prepare('SELECT id FROM lectures WHERE id = :id AND class_id = :class_id');
        $check->execute(['id' => $lectureId, 'class_id' => $classId]);
        if ($check->fetchColumn() === false) {
            throw new RuntimeException('Lecture record is no longer available for text extraction.');
        }
    }

    return ['status' => $status, 'error' => $error];
}

function lecture_process_and_save_extraction(PDO $pdo, array $lecture): array
{
    $lectureId = (int) $lecture['id'];
    $classId = (int) $lecture['class_id'];
    $path = lecture_storage_path($lecture);
    if ($path === null) {
        $result = ['text' => null, 'error' => 'The stored file metadata is invalid.'];
    } else {
        $result = lecture_extract_document_text($path, (string) $lecture['file_extension']);
    }

    return lecture_save_extraction_result($pdo, $lectureId, $classId, $result);
}
