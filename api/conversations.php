<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

$rawBody = file_get_contents('php://input', false, null, 0, 8193);
$result = jarvis_conversation_api()->conversations(
    (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string) ($_SERVER['CONTENT_TYPE'] ?? ''),
    isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN']) ? $_SERVER['HTTP_X_CSRF_TOKEN'] : null,
    $rawBody === false ? null : $rawBody,
    $_GET
);
foreach ($result['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
if ($result['status'] === 204) {
    jarvis_security_headers();
    http_response_code(204);
    header('Cache-Control: no-store');
    exit;
}
jarvis_json($result['payload'], $result['status']);
