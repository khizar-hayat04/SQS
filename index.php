<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$user = current_authenticated_user();

if ($user !== null) {
    if ($user['role'] === 'student' && ($user['must_change_password'] ?? false) === true) {
        header('Location: student/change_password.php');
        exit;
    }

    $dashboard = $user['role'] === 'teacher' ? 'teacher/dashboard.php' : 'student/dashboard.php';
    header('Location: ' . $dashboard);
    exit;
}

if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$loginError = '';
$identifier = '';
$selectedRole = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $identifierValue = $_POST['identifier'] ?? '';
    $passwordValue = $_POST['password'] ?? '';
    $roleValue = $_POST['role'] ?? '';
    $postedToken = $_POST['csrf_token'] ?? '';

    $identifier = is_string($identifierValue) ? trim($identifierValue) : '';
    $password = is_string($passwordValue) ? $passwordValue : '';
    $selectedRole = is_string($roleValue) ? $roleValue : '';
    $sessionToken = $_SESSION['csrf_token'];

    if (
        !is_string($postedToken)
        || !hash_equals($sessionToken, $postedToken)
    ) {
        $loginError = 'Your sign-in request expired. Please try again.';
    } elseif (!in_array($selectedRole, ['student', 'teacher'], true)) {
        $loginError = 'Please select an account type.';
    } elseif ($identifier === '' || $password === '') {
        $loginError = 'Please enter your account details.';
    } else {
        try {
            $pdo = require __DIR__ . '/config/database.php';

            if ($selectedRole === 'student') {
                $statement = $pdo->prepare(
                    "SELECT id, name, password, role, must_change_password
                     FROM users
                     WHERE sap = :identifier AND role = 'student'
                     LIMIT 1"
                );
                $statement->execute(['identifier' => $identifier]);
            } else {
                $statement = $pdo->prepare(
                    "SELECT id, name, password, role, must_change_password
                     FROM users
                     WHERE (username = :username OR email = :email)
                       AND role = 'teacher'
                     LIMIT 1"
                );
                $statement->execute([
                    'username' => $identifier,
                    'email' => $identifier,
                ]);
            }

            $account = $statement->fetch();

            if ($account !== false && password_verify($password, $account['password'])) {
                session_regenerate_id(true);
                $_SESSION['user'] = [
                    'id' => $account['id'],
                    'name' => $account['name'],
                    'role' => $account['role'],
                    'must_change_password' => (bool) $account['must_change_password'],
                ];
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                if ($account['role'] === 'student' && (bool) $account['must_change_password']) {
                    header('Location: student/change_password.php');
                    exit;
                }

                $dashboard = $account['role'] === 'teacher' ? 'teacher/dashboard.php' : 'student/dashboard.php';
                header('Location: ' . $dashboard);
                exit;
            }

            $loginError = 'Invalid account details.';
        } catch (RuntimeException $exception) {
            error_log('Authentication database error: ' . $exception->getMessage());
            $loginError = 'Sign-in is temporarily unavailable. Please try again later.';
        }
    }
}

$csrfToken = $_SESSION['csrf_token'];
require __DIR__ . '/includes/login_form.php';
