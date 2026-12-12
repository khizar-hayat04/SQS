<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Sign in to your account.">
    <title>Welcome Back | Sign In</title>
    <link rel="stylesheet" href="assets/css/practice.css">
    <script src="assets/js/practice.js" defer></script>
</head>
<body>
    <main class="page">
        <section class="login-card" aria-labelledby="welcome-heading">
            <div class="brand-mark" aria-hidden="true">W</div>
            <p class="eyebrow">YOUR ACCOUNT</p>
            <h1 id="welcome-heading">Welcome Back</h1>
            <p class="subtitle">Sign in to continue where you left off.</p>

            <form id="login-form" action="index.php" method="post" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">

                <div class="field">
                    <label for="role">Account type</label>
                    <select id="role" name="role" aria-describedby="role-error" required>
                        <option value="">Choose account type</option>
                        <option value="student" <?= $selectedRole === 'student' ? 'selected' : '' ?>>Student</option>
                        <option value="teacher" <?= $selectedRole === 'teacher' ? 'selected' : '' ?>>Teacher</option>
                    </select>
                    <p class="error-message" id="role-error" aria-live="polite"></p>
                </div>

                <div class="field">
                    <label id="identifier-label" for="identifier">
                        <?= $selectedRole === 'student' ? 'SAP ID' : 'Username or email' ?>
                    </label>
                    <input
                        id="identifier"
                        name="identifier"
                        type="text"
                        value="<?= htmlspecialchars($identifier, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                        placeholder="<?= $selectedRole === 'student' ? 'Enter your SAP ID' : 'you@example.com' ?>"
                        autocomplete="username"
                        aria-describedby="identifier-error"
                        required
                    >
                    <p class="error-message" id="identifier-error" aria-live="polite"></p>
                </div>

                <div class="field">
                    <label for="password">Password</label>
                    <div class="password-input">
                        <input
                            id="password"
                            name="password"
                            type="password"
                            placeholder="Enter your password"
                            autocomplete="current-password"
                            aria-describedby="password-error"
                            required
                        >
                        <button
                            class="toggle-password"
                            id="toggle-password"
                            type="button"
                            aria-label="Show password"
                            aria-pressed="false"
                        >Show</button>
                    </div>
                    <p class="error-message" id="password-error" aria-live="polite"></p>
                </div>

                <button class="login-button" type="submit">Log in</button>
                <p class="form-message<?= $loginError !== '' ? ' form-message-error' : '' ?>" id="form-message" role="status" aria-live="polite"><?= htmlspecialchars($loginError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
            </form>

            <p class="card-footer">A simple sign-in page for your project</p>
        </section>
    </main>
</body>
</html>
