<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 6 || $argv[1] !== 'jarvis_persistence_test_3d2a') {
    fwrite(STDERR, "Invalid isolated worker invocation.\n");
    exit(2);
}

putenv('DB_NAME=' . $argv[1]);
define('JARVIS_ROOT', dirname(__DIR__));
require_once JARVIS_ROOT . '/app/config.php';
require_once JARVIS_ROOT . '/app/error_handler.php';
require_once JARVIS_ROOT . '/app/database.php';
require_once JARVIS_ROOT . '/app/validation.php';
require_once JARVIS_ROOT . '/app/conversation_service.php';

$conversationId = filter_var($argv[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$userId = filter_var($argv[3], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$workerNumber = filter_var($argv[4], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$startAt = filter_var($argv[5], FILTER_VALIDATE_FLOAT);
if ($conversationId === false || $userId === false || $workerNumber === false || $startAt === false) {
    fwrite(STDERR, "Invalid isolated worker arguments.\n");
    exit(2);
}

while (microtime(true) < (float) $startAt) {
    usleep(1000);
}

try {
    $service = jarvis_conversation_service();
    $service->persistSuccessfulTurn(
        (int) $userId,
        (int) $conversationId,
        'Concurrent user message ' . $workerNumber,
        ['role' => 'assistant', 'content' => 'Concurrent assistant message ' . $workerNumber, 'model' => 'mock/test']
    );
    echo "OK\n";
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, "Worker persistence failed.\n");
    exit(1);
}
