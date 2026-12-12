<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

try {
    $pdo = require __DIR__ . '/../config/database.php';
    $pdo->query('SELECT 1');

    fwrite(STDOUT, "Database connection successful.\n");
} catch (RuntimeException $exception) {
    error_log('Database check failed: ' . $exception->getMessage());
    fwrite(
        STDERR,
        "Database connection failed. Check that MySQL is running and the database is imported.\n"
    );
    exit(1);
}
