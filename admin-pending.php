<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
jarvis_security_headers();
$currentUser = jarvis_require_page_role('admin');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#03070d">
  <title>Admin access // JARVIS</title>
  <link rel="stylesheet" href="assets/css/auth.css">
</head>
<body>
  <main class="admin-notice">
    <span class="auth-mark" aria-hidden="true"><i></i></span>
    <p class="auth-kicker">Authorization confirmed</p>
    <h1>Administrative channel reserved</h1>
    <p>Welcome, <?= jarvis_escape($currentUser['display_name']) ?>. Your administrator role was verified by the server. The Admin Dashboard is intentionally unavailable until Batch 2D.</p>
    <form method="post" action="logout.php">
      <input type="hidden" name="_csrf_token" value="<?= jarvis_escape(jarvis_csrf_token()) ?>">
      <button class="auth-submit" type="submit">End secure session</button>
    </form>
  </main>
</body>
</html>
