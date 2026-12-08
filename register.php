<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
jarvis_security_headers();
jarvis_session_start();

$existingUser = jarvis_current_user();
if ($existingUser !== null) {
    jarvis_redirect(jarvis_authenticated_destination($existingUser));
}

$errors = [];
$displayName = '';
$email = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $displayName = is_string($_POST['display_name'] ?? null) ? trim($_POST['display_name']) : '';
    $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';

    if (!jarvis_csrf_is_valid(jarvis_csrf_request_token())) {
        $errors['form'] = 'Your session expired. Please refresh the page and try again.';
    } else {
        $result = jarvis_register_user($_POST);
        if ($result['ok']) {
            $recoveryCode = $result['recovery_code'];
            $recoveryMode = 'signup';
            require __DIR__ . '/app/recovery_view.php';
            exit;
        }
        $errors = $result['errors'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#03070d">
  <title>Create account // JARVIS</title>
  <link rel="stylesheet" href="assets/css/auth.css">
</head>
<body class="registration-page">
  <canvas class="particle-network" data-particle-network aria-hidden="true"></canvas>
  <main class="auth-shell">
    <section class="auth-intro" aria-labelledby="welcome-title">
      <a class="auth-brand" href="login.php" aria-label="JARVIS sign in">
        <span class="auth-mark" aria-hidden="true"><i></i></span>
        <span><strong>JARVIS</strong><span>Neural interface</span></span>
      </a>
      <div class="intro-copy">
        <p>New operator enrollment</p>
        <h1 id="welcome-title">Initialize your <em>workspace.</em></h1>
        <p>Create a private user account for the JARVIS interface. Administrative access cannot be requested through public registration.</p>
      </div>
      <span class="auth-build">ENROLLMENT // USER ACCESS ONLY</span>
    </section>
    <section class="auth-panel" aria-labelledby="form-title">
      <p class="auth-kicker">Account initialization</p>
      <h2 id="form-title">Create account</h2>
      <p class="auth-subtitle">All fields are required. Your password must contain at least 12 characters.</p>
      <?php if (isset($errors['form'])): ?><p class="auth-alert" role="alert"><?= jarvis_escape($errors['form']) ?></p><?php endif; ?>
      <form class="auth-form" method="post" action="register.php" novalidate>
        <input type="hidden" name="_csrf_token" value="<?= jarvis_escape(jarvis_csrf_token()) ?>">
        <div class="field">
          <label for="display-name">Display name</label>
          <input id="display-name" name="display_name" type="text" minlength="2" maxlength="100" autocomplete="name" value="<?= jarvis_escape($displayName) ?>" aria-invalid="<?= isset($errors['display_name']) ? 'true' : 'false' ?>"<?= isset($errors['display_name']) ? ' aria-describedby="display-name-error"' : '' ?> required autofocus>
          <?php if (isset($errors['display_name'])): ?><p class="field-error" id="display-name-error"><?= jarvis_escape($errors['display_name']) ?></p><?php endif; ?>
        </div>
        <div class="field">
          <label for="email">Email address</label>
          <input id="email" name="email" type="email" maxlength="191" autocomplete="email" value="<?= jarvis_escape($email) ?>" aria-invalid="<?= isset($errors['email']) ? 'true' : 'false' ?>"<?= isset($errors['email']) ? ' aria-describedby="email-error"' : '' ?> required>
          <?php if (isset($errors['email'])): ?><p class="field-error" id="email-error"><?= jarvis_escape($errors['email']) ?></p><?php endif; ?>
        </div>
        <div class="field">
          <label for="password">Password</label>
          <input id="password" name="password" type="password" minlength="12" maxlength="4096" autocomplete="new-password" aria-invalid="<?= isset($errors['password']) ? 'true' : 'false' ?>" aria-describedby="password-hint<?= isset($errors['password']) ? ' password-error' : '' ?>" required>
          <p class="field-hint" id="password-hint">Minimum 12 characters.</p>
          <?php if (isset($errors['password'])): ?><p class="field-error" id="password-error"><?= jarvis_escape($errors['password']) ?></p><?php endif; ?>
        </div>
        <div class="field">
          <label for="password-confirmation">Confirm password</label>
          <input id="password-confirmation" name="password_confirmation" type="password" minlength="12" maxlength="4096" autocomplete="new-password" aria-invalid="<?= isset($errors['password_confirmation']) ? 'true' : 'false' ?>"<?= isset($errors['password_confirmation']) ? ' aria-describedby="password-confirmation-error"' : '' ?> required>
          <?php if (isset($errors['password_confirmation'])): ?><p class="field-error" id="password-confirmation-error"><?= jarvis_escape($errors['password_confirmation']) ?></p><?php endif; ?>
        </div>
        <button class="auth-submit" type="submit">Create user account</button>
      </form>
      <p class="auth-switch">Already registered? <a href="login.php">Sign in</a></p>
    </section>
  </main>
  <script src="assets/js/particle-background.js" defer></script>
</body>
</html>
