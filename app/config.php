<?php
declare(strict_types=1);

/**
 * Minimal environment configuration loader for PHP 8.0 shared hosting.
 * Real secrets belong in an untracked .env file or host-provided environment.
 */

function jarvis_load_env_file(string $path): void
{
    if (!is_file($path) || !is_readable($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        throw new RuntimeException('Unable to read the environment configuration.');
    }

    foreach ($lines as $lineNumber => $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }

        $separator = strpos($trimmed, '=');
        if ($separator === false) {
            throw new RuntimeException('Invalid environment entry on line ' . ($lineNumber + 1) . '.');
        }

        $key = trim(substr($trimmed, 0, $separator));
        $value = trim(substr($trimmed, $separator + 1));
        if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $key)) {
            throw new RuntimeException('Invalid environment key on line ' . ($lineNumber + 1) . '.');
        }

        if (strlen($value) >= 2) {
            $first = $value[0];
            $last = $value[strlen($value) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, -1);
            }
        }

        if (getenv($key) === false) {
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }
}

function jarvis_env(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    return $value === false ? $default : $value;
}

function jarvis_env_bool(string $key, bool $default = false): bool
{
    $value = jarvis_env($key);
    if ($value === null || $value === '') {
        return $default;
    }

    $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($parsed === null) {
        throw new RuntimeException('Invalid boolean configuration for ' . $key . '.');
    }

    return $parsed;
}

function jarvis_env_int(string $key, int $default, int $minimum = 0): int
{
    $value = jarvis_env($key);
    if ($value === null || $value === '') {
        return $default;
    }

    if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < $minimum) {
        throw new RuntimeException('Invalid integer configuration for ' . $key . '.');
    }

    return (int) $value;
}

function jarvis_config(?string $key = null)
{
    static $configuration;

    if ($configuration === null) {
        $root = defined('JARVIS_ROOT') ? JARVIS_ROOT : dirname(__DIR__);
        jarvis_load_env_file($root . DIRECTORY_SEPARATOR . '.env');

        $environment = jarvis_env('APP_ENV', 'development');
        if (!in_array($environment, ['development', 'testing', 'production'], true)) {
            throw new RuntimeException('APP_ENV must be development, testing, or production.');
        }

        $appUrl = rtrim((string) jarvis_env('APP_URL', 'http://localhost/JARVIS'), '/');
        if ($environment === 'production' && !str_starts_with($appUrl, 'https://')) {
            throw new RuntimeException('APP_URL must use HTTPS in production.');
        }

        $sessionSecure = jarvis_env_bool('APP_SESSION_SECURE', $environment === 'production');
        if ($environment === 'production' && !$sessionSecure) {
            throw new RuntimeException('Secure session cookies are required in production.');
        }

        $configuration = [
            'app' => [
                'env' => $environment,
                'debug' => jarvis_env_bool('APP_DEBUG', false),
                'url' => $appUrl,
                'timezone' => jarvis_env('APP_TIMEZONE', 'UTC'),
            ],
            'database' => [
                'host' => jarvis_env('DB_HOST', '127.0.0.1'),
                'port' => jarvis_env_int('DB_PORT', 3306, 1),
                'name' => jarvis_env('DB_NAME', 'jarvis_db'),
                'user' => jarvis_env('DB_USER', ''),
                'password' => jarvis_env('DB_PASSWORD', ''),
                'charset' => jarvis_env('DB_CHARSET', 'utf8mb4'),
            ],
            'session' => [
                'name' => jarvis_env('APP_SESSION_NAME', 'jarvis_session'),
                'secure' => $sessionSecure,
                'idle_seconds' => jarvis_env_int('APP_SESSION_IDLE_SECONDS', 1800, 60),
                'absolute_seconds' => jarvis_env_int('APP_SESSION_ABSOLUTE_SECONDS', 28800, 300),
                'regenerate_seconds' => jarvis_env_int('APP_SESSION_REGENERATE_SECONDS', 900, 60),
            ],
            'groq' => [
                'api_key' => jarvis_env('GROQ_API_KEY', ''),
                'model' => jarvis_env('GROQ_MODEL', 'openai/gpt-oss-20b'),
                'connect_timeout_seconds' => jarvis_env_int('GROQ_CONNECT_TIMEOUT_SECONDS', 5, 1),
                'timeout_seconds' => jarvis_env_int('GROQ_TIMEOUT_SECONDS', 40, 1),
                'max_output_tokens' => jarvis_env_int('GROQ_MAX_OUTPUT_TOKENS', 800, 1),
            ],
            'chat' => [
                // Keep storage off until the user-facing privacy disclosure is approved.
                'persistence_enabled' => jarvis_env_bool('CHAT_PERSISTENCE_ENABLED', false),
            ],
            'paths' => [
                'root' => $root,
                'log' => $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'app.log',
            ],
        ];

        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $configuration['database']['name'])) {
            throw new RuntimeException('DB_NAME contains unsupported characters.');
        }
        if ($configuration['database']['charset'] !== 'utf8mb4') {
            throw new RuntimeException('DB_CHARSET must be utf8mb4.');
        }
        if (!preg_match('/^[A-Za-z0-9._\/-]{1,128}$/', (string) $configuration['groq']['model'])) {
            throw new RuntimeException('GROQ_MODEL contains unsupported characters.');
        }
        if ($configuration['groq']['connect_timeout_seconds'] > 30) {
            throw new RuntimeException('GROQ_CONNECT_TIMEOUT_SECONDS must not exceed 30.');
        }
        if ($configuration['groq']['timeout_seconds'] > 120) {
            throw new RuntimeException('GROQ_TIMEOUT_SECONDS must not exceed 120.');
        }
        if ($configuration['groq']['timeout_seconds'] < $configuration['groq']['connect_timeout_seconds']) {
            throw new RuntimeException('GROQ_TIMEOUT_SECONDS must be at least the connection timeout.');
        }
        if ($configuration['groq']['max_output_tokens'] > 4096) {
            throw new RuntimeException('GROQ_MAX_OUTPUT_TOKENS must not exceed 4096.');
        }
    }

    if ($key === null) {
        return $configuration;
    }

    $value = $configuration;
    foreach (explode('.', $key) as $segment) {
        if (!is_array($value) || !array_key_exists($segment, $value)) {
            throw new InvalidArgumentException('Unknown configuration key: ' . $key);
        }
        $value = $value[$segment];
    }

    return $value;
}
