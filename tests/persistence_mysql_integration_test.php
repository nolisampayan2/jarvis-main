<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}

define('JARVIS_ROOT', dirname(__DIR__));
require_once JARVIS_ROOT . '/app/config.php';
require_once JARVIS_ROOT . '/app/error_handler.php';
require_once JARVIS_ROOT . '/app/database.php';
require_once JARVIS_ROOT . '/app/validation.php';
require_once JARVIS_ROOT . '/app/groq_client.php';
require_once JARVIS_ROOT . '/app/ai_rate_limit.php';
require_once JARVIS_ROOT . '/app/conversation_service.php';
require_once JARVIS_ROOT . '/app/chat_api.php';

const TEST_DATABASE = 'jarvis_persistence_test_3d2a';
$created = false;
$server = null;
$testDb = null;
$passed = 0;

function integration_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function integration_pass(string $name): void
{
    global $passed;
    $passed++;
    echo 'PASS: ' . $name . PHP_EOL;
}

function database_counts(PDO $database): array
{
    $counts = [];
    foreach (['users', 'conversations', 'messages'] as $table) {
        $counts[$table] = (int) $database->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }
    return $counts;
}

try {
    integration_assert(jarvis_config('chat.persistence_enabled') === false, 'Persistence must remain disabled.');
    integration_assert(jarvis_config('database.name') !== TEST_DATABASE, 'Application database unexpectedly targets the test database.');

    $applicationDb = jarvis_db();
    integration_assert($applicationDb->query('SELECT DATABASE()')->fetchColumn() === jarvis_config('database.name'), 'Application database selection is unexpected.');
    $applicationBefore = database_counts($applicationDb);

    $configuration = jarvis_config('database');
    $serverDsn = sprintf('mysql:host=%s;port=%d;charset=%s', $configuration['host'], $configuration['port'], $configuration['charset']);
    $server = new PDO($serverDsn, $configuration['user'], $configuration['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $exists = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :name');
    $exists->execute(['name' => TEST_DATABASE]);
    integration_assert((int) $exists->fetchColumn() === 0, 'Disposable database already exists; refusing to reuse it.');

    $server->exec('CREATE DATABASE `' . TEST_DATABASE . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $created = true;
    $testDsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $configuration['host'], $configuration['port'], TEST_DATABASE, $configuration['charset']);
    $testDb = new PDO($testDsn, $configuration['user'], $configuration['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $testDb->exec("SET time_zone = '+00:00'");
    integration_assert($testDb->query('SELECT DATABASE()')->fetchColumn() === TEST_DATABASE, 'Test connection is not isolated.');

    $testDb->exec("CREATE TABLE users (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        email_normalized VARCHAR(191) NOT NULL,
        PRIMARY KEY (id), UNIQUE KEY uq_users_email_normalized (email_normalized)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $testDb->exec("CREATE TABLE conversations (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, user_id BIGINT UNSIGNED NOT NULL,
        title VARCHAR(160) NOT NULL DEFAULT 'New conversation', status VARCHAR(20) NOT NULL DEFAULT 'active',
        last_message_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, deleted_at DATETIME NULL,
        PRIMARY KEY (id), KEY idx_conversations_user_deleted_last (user_id, deleted_at, last_message_at),
        KEY idx_conversations_user_status_updated (user_id, status, updated_at),
        CONSTRAINT fk_conversations_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $testDb->exec("CREATE TABLE messages (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, conversation_id BIGINT UNSIGNED NOT NULL,
        role VARCHAR(20) NOT NULL, content MEDIUMTEXT NOT NULL, model VARCHAR(100) NULL,
        input_tokens INT UNSIGNED NULL, output_tokens INT UNSIGNED NULL, metadata LONGTEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id),
        KEY idx_messages_conversation_id (conversation_id, id),
        KEY idx_messages_conversation_created (conversation_id, created_at),
        CONSTRAINT fk_messages_conversation FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $testDb->exec("INSERT INTO users (email_normalized) VALUES ('synthetic-owner@example.invalid'), ('synthetic-other@example.invalid')");
    integration_assert(database_counts($testDb) === ['users' => 2, 'conversations' => 0, 'messages' => 0], 'Fixture is not synthetic and empty.');
    integration_pass('isolated database and synthetic fixtures');

    $service = new JarvisConversationService($testDb);
    $createdConversation = $service->create(1, '  First   project  ');
    integration_assert($createdConversation['title'] === 'First project' && $service->assertOwnedActive(1, $createdConversation['id'])['id'] === $createdConversation['id'], 'Creation or ownership failed.');
    try { $service->assertOwnedActive(2, $createdConversation['id']); throw new RuntimeException('Cross-user ownership was accepted.'); }
    catch (JarvisConversationException $exception) { integration_assert($exception->errorType() === 'not_found', 'Cross-user error leaked resource state.'); }
    integration_pass('conversation creation and cross-user ownership denial');

    $longTitle = "  Unicode\n" . str_repeat('界', 110);
    $normalized = JarvisConversationService::normalizeTitle($longTitle);
    integration_assert(mb_strlen($normalized, 'UTF-8') === 100 && strpos($normalized, "\n") === false, 'Unicode title normalization failed.');
    $renamed = $service->rename(1, $createdConversation['id'], '  Renamed   safely ');
    integration_assert($renamed['title'] === 'Renamed safely', 'Rename normalization failed.');
    try { $service->rename(2, $createdConversation['id'], 'Forbidden'); throw new RuntimeException('Cross-user rename was accepted.'); }
    catch (JarvisConversationException $exception) { integration_assert($exception->errorType() === 'not_found', 'Cross-user rename response is unsafe.'); }
    integration_pass('Unicode title and rename validation');

    for ($index = 0; $index < 24; $index++) {
        $conversation = $service->create(1, 'Page ' . $index);
        $time = gmdate('Y-m-d H:i:s', time() - $index - 1);
        $update = $testDb->prepare('UPDATE conversations SET last_message_at = :last_time, created_at = :created_time WHERE id = :id');
        $update->execute(['last_time' => $time, 'created_time' => $time, 'id' => $conversation['id']]);
    }
    $firstPage = $service->listOwned(1, null, 20);
    $secondPage = $service->listOwned(1, $firstPage['next_cursor'], 20);
    $firstIds = array_column($firstPage['conversations'], 'id');
    $secondIds = array_column($secondPage['conversations'], 'id');
    integration_assert(count($firstIds) === 20 && count($secondIds) === 5 && array_intersect($firstIds, $secondIds) === [], 'Conversation pagination is unstable.');
    integration_pass('conversation cursor pagination');

    $messageConversation = $service->create(1, 'Messages');
    $insertMessage = $testDb->prepare("INSERT INTO messages (conversation_id, role, content) VALUES (:id, 'user', :content)");
    for ($index = 1; $index <= 55; $index++) { $insertMessage->execute(['id' => $messageConversation['id'], 'content' => 'Message ' . $index]); }
    $messagePage = $service->loadMessages(1, $messageConversation['id']);
    $olderPage = $service->loadMessages(1, $messageConversation['id'], $messagePage['next_cursor']);
    integration_assert(count($messagePage['messages']) === 50 && count($olderPage['messages']) === 5, 'Message pagination counts are invalid.');
    integration_assert($messagePage['messages'][0]['content'] === 'Message 6' && $messagePage['messages'][49]['content'] === 'Message 55', 'Message ordering is invalid.');
    integration_pass('message ordering and cursor pagination');

    $turn = $service->persistSuccessfulTurn(1, null, '  A new persisted turn  ', [
        'role' => 'assistant', 'content' => 'Synthetic answer', 'model' => 'mock/test',
        'usage' => ['input_tokens' => 4, 'output_tokens' => 2],
    ]);
    $roles = $testDb->prepare('SELECT role FROM messages WHERE conversation_id = :id ORDER BY id');
    $roles->execute(['id' => $turn['conversation_id']]);
    integration_assert($roles->fetchAll(PDO::FETCH_COLUMN) === ['user', 'assistant'], 'Atomic turn roles or order are invalid.');
    integration_pass('atomic user and assistant insertion with exact roles');

    $beforeRollback = database_counts($testDb);
    $testDb->exec("CREATE TRIGGER fail_synthetic_message BEFORE INSERT ON messages FOR EACH ROW
        BEGIN IF NEW.content = 'force rollback' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic failure'; END IF; END");
    try {
        $service->persistSuccessfulTurn(1, null, 'Rollback title', ['role' => 'assistant', 'content' => 'force rollback']);
        throw new RuntimeException('Synthetic database failure did not fail.');
    } catch (PDOException $exception) {
        integration_assert(database_counts($testDb) === $beforeRollback, 'Failed transaction left partial rows.');
    }
    $testDb->exec('DROP TRIGGER fail_synthetic_message');
    integration_pass('transaction rollback on database failure');

    $beforeProviderFailure = database_counts($testDb);
    $api = new JarvisChatApi(
        static fn(): array => ['id' => 1, 'role' => 'user'], static fn(): bool => true,
        static fn(): JarvisAiRateLimitResult => new JarvisAiRateLimitResult(true),
        static function (): array { throw new JarvisGroqException('timeout', 'synthetic timeout'); },
        $service, true
    );
    $providerResult = $api->handle('POST', 'application/json', 'synthetic', '{"message":"Provider failure"}', '192.0.2.1');
    integration_assert($providerResult['status'] === 504 && database_counts($testDb) === $beforeProviderFailure, 'Provider failure persisted data.');
    integration_pass('provider failure persists neither side');

    $concurrentConversation = $service->create(1, 'Concurrency');
    $phpBinary = PHP_BINARY;
    $workerPath = __DIR__ . DIRECTORY_SEPARATOR . 'persistence_mysql_worker.php';
    $startAt = microtime(true) + 0.8;
    $processes = [];
    for ($worker = 1; $worker <= 6; $worker++) {
        $pipes = [];
        $process = proc_open([$phpBinary, $workerPath, TEST_DATABASE, (string) $concurrentConversation['id'], '1', (string) $worker, (string) $startAt], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes, JARVIS_ROOT);
        integration_assert(is_resource($process), 'Unable to start concurrency worker.');
        fclose($pipes[0]);
        $processes[] = [$process, $pipes];
    }
    $workerFailures = 0;
    foreach ($processes as [$process, $pipes]) {
        $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process) !== 0 || trim((string) $stdout) !== 'OK' || trim((string) $stderr) !== '') { $workerFailures++; }
    }
    $countStatement = $testDb->prepare('SELECT COUNT(*) FROM messages WHERE conversation_id = :id');
    $countStatement->execute(['id' => $concurrentConversation['id']]);
    integration_assert($workerFailures === 0 && (int) $countStatement->fetchColumn() === 12, 'Concurrent writes were lost or partially committed.');
    integration_pass('six concurrent writes to one conversation');

    $raceConversation = $service->create(1, 'Delete race');
    $service->assertOwnedActive(1, $raceConversation['id']);
    $service->hardDelete(1, $raceConversation['id']);
    try {
        $service->persistSuccessfulTurn(1, $raceConversation['id'], 'Stale request', ['role' => 'assistant', 'content' => 'Must not save']);
        throw new RuntimeException('Deleted conversation accepted a stale response.');
    } catch (JarvisConversationException $exception) {
        integration_assert($exception->errorType() === 'not_found', 'Delete/send race returned an unsafe result.');
    }
    $countStatement->execute(['id' => $raceConversation['id']]);
    integration_assert((int) $countStatement->fetchColumn() === 0, 'Stale request recreated deleted data.');
    integration_pass('delete/send race and stale request safety');

    $cascadeConversation = $service->create(1, 'Cascade');
    $service->persistSuccessfulTurn(1, $cascadeConversation['id'], 'Delete me', ['role' => 'assistant', 'content' => 'Synthetic']);
    try { $service->hardDelete(2, $cascadeConversation['id']); throw new RuntimeException('Cross-user delete was accepted.'); }
    catch (JarvisConversationException $exception) { integration_assert($exception->errorType() === 'not_found', 'Cross-user delete response is unsafe.'); }
    $service->hardDelete(1, $cascadeConversation['id']);
    $countStatement->execute(['id' => $cascadeConversation['id']]);
    integration_assert((int) $countStatement->fetchColumn() === 0, 'Hard deletion did not cascade to messages.');
    integration_pass('owned hard deletion and message cascade');

    integration_assert(database_counts($applicationDb) === $applicationBefore, 'Application database row counts changed during isolated tests.');
    integration_pass('application database remained unchanged');
    echo 'TOTAL_PASS=' . $passed . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAIL: ' . $exception->getMessage() . ' at ' . basename($exception->getFile()) . ':' . $exception->getLine() . PHP_EOL);
    $exitCode = 1;
} finally {
    if ($created && $server instanceof PDO) {
        $exists = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :name');
        $exists->execute(['name' => TEST_DATABASE]);
        if ((int) $exists->fetchColumn() === 1 && $testDb instanceof PDO && $testDb->query('SELECT DATABASE()')->fetchColumn() === TEST_DATABASE) {
            $testDb = null;
            $server->exec('DROP DATABASE `' . TEST_DATABASE . '`');
            echo 'CLEANUP=disposable_database_dropped' . PHP_EOL;
        } else {
            fwrite(STDERR, "CLEANUP=not_performed_due_to_identity_uncertainty\n");
            $exitCode = 1;
        }
    }
}

exit($exitCode ?? 0);
