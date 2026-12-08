<?php
declare(strict_types=1);

jarvis_security_headers();
header('Cache-Control: no-store');
$user = $recoveryMode === 'rotate' ? jarvis_require_page_role('user') : jarvis_current_user();
if ($recoveryMode === 'reset' && $user !== null) {
    jarvis_redirect(jarvis_authenticated_destination($user));
}

$error = null;
$recoveryCode = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!jarvis_csrf_is_valid(jarvis_csrf_request_token())) {
        $error = 'Your session expired. Please refresh the page and try again.';
    } else {
        $field = static fn (string $name): string => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
        $result = $recoveryMode === 'rotate'
            ? jarvis_rotate_user_recovery_code($user, $field('password'))
            : jarvis_reset_user_password($field('email'), $field('recovery_code'), $field('password'), $field('password_confirmation'));
        $error = $result['error'] ?? null;
        $recoveryCode = $result['code'] ?? null;
    }
}

require __DIR__ . '/recovery_view.php';
