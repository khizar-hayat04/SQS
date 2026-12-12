<?php

declare(strict_types=1);

require_once __DIR__ . '/session.php';

function current_authenticated_user(): ?array
{
    $user = $_SESSION['user'] ?? null;

    if (
        !is_array($user)
        || !isset($user['id'], $user['name'], $user['role'])
        || !is_string($user['name'])
        || !in_array($user['role'], ['student', 'teacher'], true)
    ) {
        unset($_SESSION['user']);
        return null;
    }

    return $user;
}

function require_role(string $requiredRole, string $loginPath = '../index.php'): array
{
    $user = current_authenticated_user();

    if ($user === null) {
        header('Location: ' . $loginPath);
        exit;
    }

    if ($user['role'] !== $requiredRole) {
        http_response_code(403);
        exit('Access denied.');
    }

    header('Cache-Control: no-store, private');
    return $user;
}
