<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

if (PHP_SAPI !== 'cli' || $argc !== 4) {
    fwrite(STDERR, "Invalid worker invocation.\n");
    exit(2);
}

$userId = filter_var($argv[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$ipAddress = $argv[2];
$barrier = $argv[3];
if ($userId === false || !is_string($ipAddress) || $ipAddress === '' || !is_string($barrier) || $barrier === '') {
    fwrite(STDERR, "Invalid worker arguments.\n");
    exit(2);
}

$deadline = microtime(true) + 10.0;
while (!is_file($barrier)) {
    if (microtime(true) >= $deadline) {
        fwrite(STDERR, "Worker barrier timeout.\n");
        exit(3);
    }
    usleep(10000);
}

try {
    $result = jarvis_ai_rate_limiter()->admit((int) $userId, $ipAddress);
    echo $result->allowed ? 'allowed' : 'rejected';
    exit(0);
} catch (Throwable $exception) {
    $databaseCode = $exception instanceof PDOException && isset($exception->errorInfo[1])
        ? (string) $exception->errorInfo[1]
        : 'none';
    fwrite(
        STDERR,
        'worker_failure:' . get_class($exception) . ':' . $exception->getCode() . ':' . $databaseCode
        . ':' . basename($exception->getFile()) . ':' . $exception->getLine()
    );
    exit(4);
}
