<?php
declare(strict_types=1);

function jarvis_error_id(): string
{
    try {
        return bin2hex(random_bytes(8));
    } catch (Throwable $exception) {
        return str_replace('.', '', uniqid('error_', true));
    }
}

function jarvis_log_error(Throwable $exception, ?string $errorId = null): string
{
    $errorId = $errorId ?? jarvis_error_id();
    $environment = 'production';
    $debug = false;
    $logPath = (defined('JARVIS_ROOT') ? JARVIS_ROOT : dirname(__DIR__))
        . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'app.log';
    try {
        $environment = (string) jarvis_config('app.env');
        $debug = jarvis_config('app.debug') === true;
        $logPath = (string) jarvis_config('paths.log');
    } catch (Throwable $configurationException) {
        // Keep configuration failures on the protected fallback path.
    }

    $entry = [
        'time' => gmdate('c'),
        'error_id' => $errorId,
        'type' => get_class($exception),
        'code' => (string) $exception->getCode(),
        'file' => basename($exception->getFile()),
        'line' => $exception->getLine(),
    ];

    if ($environment !== 'production' && $debug) {
        $entry['message'] = substr($exception->getMessage(), 0, 1000);
    }

    $encoded = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($encoded !== false) {
        error_log($encoded . PHP_EOL, 3, $logPath);
    }

    return $errorId;
}

function jarvis_install_error_handlers(): void
{
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    set_exception_handler('jarvis_render_unexpected_error');
}

function jarvis_render_unexpected_error(Throwable $exception): void
{
    $errorId = jarvis_log_error($exception);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
    }
    echo 'An unexpected error occurred. Reference: ' . $errorId;
}
