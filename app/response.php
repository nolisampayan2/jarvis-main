<?php
declare(strict_types=1);

function jarvis_security_headers(): void
{
    if (headers_sent()) {
        return;
    }

    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Frame-Options: DENY');
    header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
    header("Content-Security-Policy: default-src 'self'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'; object-src 'none'");
}

function jarvis_json(array $payload, int $status = 200): void
{
    jarvis_security_headers();
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');

    $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($encoded === false) {
        http_response_code(500);
        $encoded = '{"error":{"code":"encoding_error","message":"Unable to encode the response."}}';
    }

    echo $encoded;
    exit;
}

function jarvis_json_success(array $data = [], int $status = 200): void
{
    jarvis_json(['data' => $data], $status);
}

function jarvis_json_error(string $code, string $message, int $status): void
{
    jarvis_json(['error' => ['code' => $code, 'message' => $message]], $status);
}

function jarvis_json_input(): array
{
    $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'application/json') {
        jarvis_json_error('unsupported_media_type', 'Content-Type must be application/json.', 415);
    }

    $raw = file_get_contents('php://input');
    if ($raw === false || strlen($raw) > 1048576) {
        jarvis_json_error('invalid_request', 'The request body is invalid or too large.', 400);
    }

    try {
        $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        jarvis_json_error('invalid_json', 'The request body contains invalid JSON.', 400);
    }

    if (!is_array($decoded)) {
        jarvis_json_error('invalid_json', 'The request body must contain a JSON object.', 400);
    }

    return $decoded;
}
