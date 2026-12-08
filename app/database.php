<?php
declare(strict_types=1);

function jarvis_db(): PDO
{
    static $connection;
    if ($connection instanceof PDO) {
        return $connection;
    }

    $database = jarvis_config('database');
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $database['host'],
        $database['port'],
        $database['name'],
        $database['charset']
    );

    try {
        $connection = new PDO($dsn, $database['user'], $database['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $connection->exec("SET time_zone = '+00:00'");
    } catch (PDOException $exception) {
        jarvis_log_error($exception);
        throw new RuntimeException('Database connection unavailable.');
    }

    return $connection;
}

function jarvis_db_transaction(callable $callback)
{
    $database = jarvis_db();
    $database->beginTransaction();

    try {
        $result = $callback($database);
        $database->commit();
        return $result;
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}
