<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$user = require_role('student');
if (($user['must_change_password'] ?? false) !== true) {
    header('Location: dashboard.php');
    exit;
}

if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];
$formError = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (!is_string($postedToken) || !hash_equals($csrfToken, $postedToken)) {
        $formError = 'Your request expired. Please try again.';
    } elseif (!is_string($newPassword) || !is_string($confirmPassword)) {
        $formError = 'Enter a valid new password.';
    } elseif (strlen($newPassword) < 12 || strlen($newPassword) > 72) {
        $formError = 'Your new password must be between 12 and 72 bytes.';
    } elseif (!hash_equals($newPassword, $confirmPassword)) {
        $formError = 'The passwords do not match.';
    } else {
        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
        if ($passwordHash === false) {
            $formError = 'The password could not be updated. Please try again.';
        } else {
            try {
                $pdo = require __DIR__ . '/../config/database.php';
                $statement = $pdo->prepare(
                    'UPDATE users
                     SET password = :password, must_change_password = 0
                     WHERE id = :id AND role = \'student\' AND must_change_password = 1'
                );
                $statement->execute([
                    'password' => $passwordHash,
                    'id' => (int) $user['id'],
                ]);

                if ($statement->rowCount() !== 1) {
                    $formError = 'The password could not be updated. Please sign in again.';
                } else {
                    session_regenerate_id(true);
                    $_SESSION['user']['must_change_password'] = false;
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                    header('Location: dashboard.php');
                    exit;
                }
            } catch (RuntimeException $exception) {
                error_log('Student password update failed: ' . $exception->getMessage());
                $formError = 'The password could not be updated. Please try again later.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Change your temporary password</title>
    <link rel="stylesheet" href="../assets/css/practice.css">
</head>
<body>
    <main class="class-management">
        <div class="manager-shell narrow-shell">
            <header class="manager-header">
                <div>
                    <p class="eyebrow">STUDENT PORTAL</p>
                    <h1>Change your password</h1>
                    <p class="manager-subtitle">Set a new password before continuing to your dashboard.</p>
                </div>
            </header>
            <section class="manager-panel">
                <?php if ($formError !== ''): ?>
                    <p class="class-notice class-notice-error" role="alert"><?= htmlspecialchars($formError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
                <?php endif; ?>
                <form action="change_password.php" method="post" class="class-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                    <div class="field">
                        <label for="new-password">New password</label>
                        <input id="new-password" name="new_password" type="password" minlength="12" maxlength="72"
                               autocomplete="new-password" required>
                    </div>
                    <div class="field">
                        <label for="confirm-password">Confirm new password</label>
                        <input id="confirm-password" name="confirm_password" type="password" minlength="12" maxlength="72"
                               autocomplete="new-password" required>
                    </div>
                    <button class="login-button" type="submit">Update password</button>
                </form>
                <form action="../auth/logout.php" method="post" class="logout-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                    <button class="text-link" type="submit">Log out instead</button>
                </form>
            </section>
        </div>
    </main>
</body>
</html>
