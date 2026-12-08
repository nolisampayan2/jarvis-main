<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

$rawBody = file_get_contents('php://input', false, null, 0, 16385);

$result = jarvis_chat_api()->handle(
    (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string) ($_SERVER['CONTENT_TYPE'] ?? ''),
    isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])
        ? $_SERVER['HTTP_X_CSRF_TOKEN']
        : null,
    $rawBody === false ? null : $rawBody,
    jarvis_client_ip()
);

foreach ($result['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
jarvis_json($result['payload'], $result['status']);
