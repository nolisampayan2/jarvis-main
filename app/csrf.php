<?php
declare(strict_types=1);

function jarvis_csrf_token(): string
{
    jarvis_session_start();
    if (!isset($_SESSION['_csrf_token']) || !is_string($_SESSION['_csrf_token'])) {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf_token'];
}

function jarvis_csrf_is_valid(?string $token): bool
{
    jarvis_session_start();
    return is_string($token)
        && isset($_SESSION['_csrf_token'])
        && is_string($_SESSION['_csrf_token'])
        && hash_equals($_SESSION['_csrf_token'], $token);
}

function jarvis_csrf_request_token(): ?string
{
    $header = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (is_string($header) && $header !== '') {
        return $header;
    }
    return isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
        ? $_POST['_csrf_token']
        : null;
}

function jarvis_require_csrf(): void
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }

    if (!jarvis_csrf_is_valid(jarvis_csrf_request_token())) {
        jarvis_json_error('csrf_failed', 'The security token is invalid or expired.', 419);
    }
}
