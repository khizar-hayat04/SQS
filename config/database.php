<?php

declare(strict_types=1);

$host = '127.0.0.1';
$port = 3306;
$database = 'web_programming_portal';
$username = 'root';
$databasePassword = '';

$dsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
    $host,
    $port,
    $database
);

try {
    return new PDO($dsn, $username, $databasePassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (PDOException $exception) {
    throw new RuntimeException(
        'Unable to connect to MySQL. Check config/database.php and ensure the XAMPP MySQL service is running.',
        0,
        $exception
    );
}
