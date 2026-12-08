<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

$result = jarvis_conversation_api()->messages((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_GET);
foreach ($result['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
jarvis_json($result['payload'], $result['status']);
