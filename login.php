<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
jarvis_security_headers();
jarvis_session_start();

$existingUser = jarvis_current_user();
if ($existingUser !== null) {
    jarvis_redirect(jarvis_authenticated_destination($existingUser));
}

$error = null;
$email = '';
$success = isset($_SESSION['_flash_success']) && is_string($_SESSION['_flash_success'])
    ? $_SESSION['_flash_success']
    : null;
unset($_SESSION['_flash_success']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!jarvis_csrf_is_valid(jarvis_csrf_request_token())) {
        $error = 'Your session expired. Please refresh the page and try again.';
    } else {
        $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $result = jarvis_authenticate_user($email, $password);
        if ($result['ok']) {
            jarvis_establish_authenticated_session($result['user']);
            jarvis_redirect(jarvis_authenticated_destination($result['user']));
        }
        $error = $result['rate_limited']
            ? 'Too many sign-in attempts. Please wait 15 minutes and try again.'
            : 'Invalid email or password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#03070d">
  <title>Sign in // JARVIS</title>
  <link rel="stylesheet" href="assets/css/auth.css">
</head>
<body>
  <canvas class="particle-network" data-particle-network aria-hidden="true"></canvas>
  <main class="auth-shell">
    <section class="auth-intro" aria-labelledby="welcome-title">
      <a class="auth-brand" href="login.php" aria-label="JARVIS sign in">
        <span class="auth-mark" aria-hidden="true"><i></i></span>
        <span><strong>JARVIS</strong><span>Neural interface</span></span>
      </a>
      <div class="intro-copy">
        <p>Secure access channel</p>
        <h1 id="welcome-title">Welcome back, <em>operator.</em></h1>
        <p>Authenticate to resume your private JARVIS workspace. Your role and permissions are verified securely on the server.</p>
      </div>
      <span class="auth-build">AUTH GATEWAY // BUILD 02.03</span>
    </section>
    <section class="auth-panel" aria-labelledby="form-title">
      <p class="auth-kicker">Identity verification</p>
      <h2 id="form-title">Sign in</h2>
      <p class="auth-subtitle">Enter your account credentials to establish a secure session.</p>
      <?php if ($success !== null): ?><p class="auth-alert success" role="status"><?= jarvis_escape($success) ?></p><?php endif; ?>
      <?php if ($error !== null): ?><p class="auth-alert" role="alert"><?= jarvis_escape($error) ?></p><?php endif; ?>
      <form class="auth-form" method="post" action="login.php" novalidate>
        <input type="hidden" name="_csrf_token" value="<?= jarvis_escape(jarvis_csrf_token()) ?>">
        <div class="field">
          <label for="email">Email address</label>
          <input id="email" name="email" type="email" maxlength="191" autocomplete="email" value="<?= jarvis_escape($email) ?>" required autofocus>
        </div>
        <div class="field">
          <label for="password">Password</label>
          <input id="password" name="password" type="password" maxlength="4096" autocomplete="current-password" required>
          <a class="field-hint recovery-link" href="forgot-password.php">Forgot password?</a>
        </div>
        <button class="auth-submit" type="submit">Establish secure session</button>
      </form>
      <p class="auth-switch">New to JARVIS? <a href="register.php">Create an account</a></p>
    </section>
  </main>
  <script src="assets/js/particle-background.js" defer></script>
</body>
</html>
