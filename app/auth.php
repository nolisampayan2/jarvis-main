<?php
declare(strict_types=1);

function jarvis_current_user(): ?array
{
    jarvis_session_start();
    $userId = jarvis_positive_integer($_SESSION['user_id'] ?? null);
    if ($userId === null) {
        return null;
    }

    $statement = jarvis_db()->prepare(
        'SELECT id, email, display_name, role, status, session_version, email_verified_at
         FROM users
         WHERE id = :id
         LIMIT 1'
    );
    $statement->execute(['id' => $userId]);
    $user = $statement->fetch();

    $sessionVersion = jarvis_positive_integer($_SESSION['session_version'] ?? null);
    if (!$user || $user['status'] !== 'active' || $sessionVersion !== (int) $user['session_version']) {
        jarvis_session_destroy();
        return null;
    }

    return $user;
}

function jarvis_require_authentication(): array
{
    $user = jarvis_current_user();
    if ($user === null) {
        jarvis_json_error('authentication_required', 'Authentication is required.', 401);
    }
    return $user;
}

function jarvis_require_role(string $role): array
{
    if (!in_array($role, ['user', 'admin'], true)) {
        throw new InvalidArgumentException('Unsupported application role.');
    }

    $user = jarvis_require_authentication();
    if ($user['role'] !== $role) {
        jarvis_json_error('forbidden', 'You do not have permission to perform this action.', 403);
    }
    return $user;
}

function jarvis_require_recent_authentication(int $maximumAgeSeconds = 900): void
{
    jarvis_require_authentication();
    $authenticatedAt = $_SESSION['authenticated_at'] ?? null;
    if (!is_int($authenticatedAt) || (time() - $authenticatedAt) > $maximumAgeSeconds) {
        jarvis_json_error('reauthentication_required', 'Please confirm your password to continue.', 403);
    }
}

function jarvis_redirect(string $path): void
{
    if (!preg_match('/^[a-zA-Z0-9_\/-]+\.php$/', $path)) {
        throw new InvalidArgumentException('Unsafe redirect path.');
    }
    header('Location: ' . $path, true, 302);
    exit;
}

function jarvis_require_page_role(string $role): array
{
    $user = jarvis_current_user();
    if ($user === null) {
        jarvis_redirect('login.php');
    }
    if ($user['role'] !== $role) {
        jarvis_redirect(jarvis_authenticated_destination($user));
    }
    return $user;
}
