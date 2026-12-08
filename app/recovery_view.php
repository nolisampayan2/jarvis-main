<?php
declare(strict_types=1);

header('Cache-Control: no-store');
$showCode = isset($recoveryCode);
$rotating = $recoveryMode === 'rotate';
$title = $showCode ? 'Save your recovery code' : ($rotating ? 'Manage recovery code' : 'Reset your password');
$returnPath = $rotating ? 'index.php' : 'login.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= jarvis_escape($title) ?> // JARVIS</title>
  <link rel="stylesheet" href="assets/css/auth.css">
</head>
<body>
  <main class="auth-shell">
    <section class="auth-intro" aria-label="JARVIS">
      <a class="auth-brand" href="<?= $returnPath ?>">
        <span class="auth-mark" aria-hidden="true"><i></i></span>
        <span><strong>JARVIS</strong><span>Neural interface</span></span>
      </a>
    </section>
    <section class="auth-panel" aria-labelledby="recovery-title">
      <h2 id="recovery-title"><?= jarvis_escape($title) ?></h2>
      <?php if ($showCode): ?>
        <p class="auth-subtitle">
          <?php if ($recoveryMode === 'reset'): ?>Your password was reset and previous sessions were signed out.<?php endif; ?>
          Store this single-use code somewhere safe. If you lose both your password and this code, you can’t recover your account yourself.
        </p>
        <div class="auth-form">
          <code class="recovery-code" id="saved-recovery-code"><?= jarvis_escape($recoveryCode) ?></code>
          <button class="auth-submit" id="copy-recovery-code" type="button">Copy code</button>
          <span id="copy-recovery-status" class="field-hint" role="status"></span>
          <a class="auth-submit recovery-continue" href="<?= $returnPath ?>"><?= $rotating ? 'Return to JARVIS' : 'Continue to sign in' ?></a>
        </div>
      <?php else: ?>
        <p class="auth-subtitle"><?= $rotating
          ? 'Confirm your current password to generate a code. Generating a replacement invalidates your previous code.'
          : 'Use the recovery code you saved for your regular JARVIS account. Your new password must have at least 12 characters.' ?></p>
        <?php if ($error !== null): ?><p class="auth-alert" role="alert"><?= jarvis_escape($error) ?></p><?php endif; ?>
        <form class="auth-form" method="post" action="<?= $rotating ? 'recovery-code.php' : 'forgot-password.php' ?>">
          <input type="hidden" name="_csrf_token" value="<?= jarvis_escape(jarvis_csrf_token()) ?>">
          <?php if (!$rotating): ?>
            <div class="field"><label for="email">Email address</label><input id="email" name="email" type="email" autocomplete="username" maxlength="191" required></div>
            <div class="field"><label for="recovery-code">Recovery code</label><input id="recovery-code" name="recovery_code" type="password" autocomplete="off" maxlength="128" required></div>
          <?php endif; ?>
          <div class="field"><label for="password"><?= $rotating ? 'Current password' : 'New password' ?></label><input id="password" name="password" type="password" autocomplete="<?= $rotating ? 'current-password' : 'new-password' ?>" maxlength="4096" required></div>
          <?php if (!$rotating): ?>
            <div class="field"><label for="password-confirmation">Confirm new password</label><input id="password-confirmation" name="password_confirmation" type="password" autocomplete="new-password" maxlength="4096" required></div>
          <?php endif; ?>
          <button class="auth-submit" type="submit"><?= $rotating ? 'Generate recovery code' : 'Reset password' ?></button>
        </form>
        <p class="auth-switch"><a href="<?= $returnPath ?>"><?= $rotating ? 'Return to JARVIS' : 'Back to sign in' ?></a></p>
      <?php endif; ?>
    </section>
  </main>
  <?php if ($showCode): ?><script src="assets/js/recovery-code.js" defer></script><?php endif; ?>
</body>
</html>
