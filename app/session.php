<?php
declare(strict_types=1);

function jarvis_request_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }

    return isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443;
}

function jarvis_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $settings = jarvis_config('session');
    $production = jarvis_config('app.env') === 'production';
    if ($production && !jarvis_request_is_https()) {
        throw new RuntimeException('HTTPS is required in production.');
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.cookie_secure', $settings['secure'] ? '1' : '0');

    session_name((string) $settings['name']);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => (bool) $settings['secure'],
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    if (!session_start()) {
        throw new RuntimeException('Unable to initialize the session.');
    }

    $now = time();
    $_SESSION['_created_at'] = $_SESSION['_created_at'] ?? $now;
    $_SESSION['_last_activity_at'] = $_SESSION['_last_activity_at'] ?? $now;
    $_SESSION['_regenerated_at'] = $_SESSION['_regenerated_at'] ?? $now;

    $expired = ($now - (int) $_SESSION['_last_activity_at']) > $settings['idle_seconds']
        || ($now - (int) $_SESSION['_created_at']) > $settings['absolute_seconds'];

    if ($expired) {
        jarvis_session_destroy();
        if (!session_start()) {
            throw new RuntimeException('Unable to restart the session.');
        }
        $_SESSION['_created_at'] = $now;
        $_SESSION['_regenerated_at'] = $now;
    } elseif (($now - (int) $_SESSION['_regenerated_at']) > $settings['regenerate_seconds']) {
        session_regenerate_id(true);
        $_SESSION['_regenerated_at'] = $now;
    }

    $_SESSION['_last_activity_at'] = $now;
}

function jarvis_session_regenerate(): void
{
    jarvis_session_start();
    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Unable to regenerate the session identifier.');
    }
    $_SESSION['_regenerated_at'] = time();
}

function jarvis_session_destroy(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $parameters = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $parameters['path'],
            'domain' => $parameters['domain'],
            'secure' => $parameters['secure'],
            'httponly' => $parameters['httponly'],
            'samesite' => $parameters['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
}
