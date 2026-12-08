<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

$database = jarvis_db();
jarvis_session_start();
$run = bin2hex(random_bytes(6));
$syntheticBase = 3000000000 + random_int(100000, 900000);
$testUserIds = [];
$testIps = [];
$createdUsers = [];
$tests = 0;
$failures = [];
$snapshots = [];

function integration_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function integration_test(string $name, callable $test): void
{
    global $tests, $failures;
    $tests++;
    try {
        $test();
        echo 'PASS: ' . $name . PHP_EOL;
    } catch (Throwable $exception) {
        $failures[] = $name . ': ' . $exception->getMessage();
        echo 'FAIL: ' . $name . ': ' . $exception->getMessage() . PHP_EOL;
    }
}

function register_identity(int $userId, string $ipAddress): void
{
    global $testUserIds, $testIps;
    $testUserIds[$userId] = true;
    $testIps[$ipAddress] = true;
}

function count_events(PDO $database, int $userId, string $ipAddress): int
{
    $statement = $database->prepare(
        'SELECT COUNT(*) FROM ai_rate_limit_events WHERE user_hash = :user_hash AND ip_hash = :ip_hash'
    );
    $statement->bindValue(':user_hash', hash('sha256', 'ai:user:' . $userId, true), PDO::PARAM_LOB);
    $statement->bindValue(':ip_hash', hash('sha256', 'ai:ip:' . $ipAddress, true), PDO::PARAM_LOB);
    $statement->execute();
    return (int) $statement->fetchColumn();
}

function run_parallel_workers(array $workers): array
{
    $barrier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jarvis_rl_' . bin2hex(random_bytes(8)) . '.barrier';
    $workerScript = __DIR__ . DIRECTORY_SEPARATOR . 'rate_limit_worker.php';
    $processes = [];
    try {
        foreach ($workers as [$userId, $ipAddress]) {
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, $workerScript, (string) $userId, $ipAddress, $barrier],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__)
            );
            if (!is_resource($process)) {
                throw new RuntimeException('Unable to start a parallel worker.');
            }
            fclose($pipes[0]);
            $processes[] = [$process, $pipes[1], $pipes[2]];
        }
        if (file_put_contents($barrier, 'go', LOCK_EX) === false) {
            throw new RuntimeException('Unable to release the worker barrier.');
        }

        $results = [];
        foreach ($processes as [$process, $stdout, $stderr]) {
            $output = trim((string) stream_get_contents($stdout));
            $error = trim((string) stream_get_contents($stderr));
            fclose($stdout);
            fclose($stderr);
            $status = proc_close($process);
            if ($status !== 0 || !in_array($output, ['allowed', 'rejected'], true) || $error !== '') {
                throw new RuntimeException(
                    'Parallel worker failed (status=' . $status
                    . ', output=' . ($output === '' ? 'empty' : $output)
                    . ', error=' . ($error === '' ? 'empty' : $error) . ').'
                );
            }
            $results[] = $output;
        }
        $processes = [];
        return $results;
    } finally {
        foreach ($processes as [$process, $stdout, $stderr]) {
            if (is_resource($stdout)) {
                fclose($stdout);
            }
            if (is_resource($stderr)) {
                fclose($stderr);
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        if (is_file($barrier)) {
            unlink($barrier);
        }
    }
}

function table_count(PDO $database, string $table): int
{
    $allowed = ['users', 'conversations', 'messages', 'login_attempts', 'ai_rate_limit_subjects', 'ai_rate_limit_events'];
    if (!in_array($table, $allowed, true)) {
        throw new InvalidArgumentException('Unsafe snapshot table.');
    }
    return (int) $database->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
}

function cleanup_test_data(PDO $database): void
{
    global $testUserIds, $testIps, $createdUsers;
    foreach (array_keys($testUserIds) as $userId) {
        $hash = hash('sha256', 'ai:user:' . $userId, true);
        $deleteEvents = $database->prepare('DELETE FROM ai_rate_limit_events WHERE user_hash = :hash');
        $deleteEvents->bindValue(':hash', $hash, PDO::PARAM_LOB);
        $deleteEvents->execute();
        $deleteSubject = $database->prepare(
            "DELETE FROM ai_rate_limit_subjects WHERE subject_type = 'user' AND subject_hash = :hash"
        );
        $deleteSubject->bindValue(':hash', $hash, PDO::PARAM_LOB);
        $deleteSubject->execute();
    }
    foreach (array_keys($testIps) as $ipAddress) {
        $hash = hash('sha256', 'ai:ip:' . $ipAddress, true);
        $deleteEvents = $database->prepare('DELETE FROM ai_rate_limit_events WHERE ip_hash = :hash');
        $deleteEvents->bindValue(':hash', $hash, PDO::PARAM_LOB);
        $deleteEvents->execute();
        $deleteSubject = $database->prepare(
            "DELETE FROM ai_rate_limit_subjects WHERE subject_type = 'ip' AND subject_hash = :hash"
        );
        $deleteSubject->bindValue(':hash', $hash, PDO::PARAM_LOB);
        $deleteSubject->execute();
    }
    foreach ($createdUsers as $user) {
        $delete = $database->prepare(
            'DELETE FROM users WHERE id = :id AND email_normalized = :email_normalized'
        );
        $delete->execute(['id' => $user['id'], 'email_normalized' => $user['email_normalized']]);
        if ($delete->rowCount() !== 1) {
            throw new RuntimeException('Disposable user cleanup did not match exactly one recorded identity.');
        }
    }
}

try {
    $databaseName = (string) $database->query('SELECT DATABASE()')->fetchColumn();
    integration_assert($databaseName === 'jarvis_db', 'Unexpected database: ' . $databaseName);
    $tables = $database->query(
        "SELECT TABLE_NAME FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME IN ('ai_rate_limit_subjects', 'ai_rate_limit_events')
         ORDER BY TABLE_NAME"
    )->fetchAll(PDO::FETCH_COLUMN);
    integration_assert($tables === ['ai_rate_limit_events', 'ai_rate_limit_subjects'], 'Rate-limit tables are missing.');
    $migration = $database->prepare('SELECT COUNT(*) FROM schema_migrations WHERE version = :version');
    $migration->execute(['version' => '2026_10_10_001_add_ai_rate_limits']);
    integration_assert((int) $migration->fetchColumn() === 1, 'Migration version is not recorded exactly once.');
    echo 'DATABASE: ' . $databaseName . PHP_EOL;
    echo 'RUN_ID: ' . $run . PHP_EOL;

    foreach (['users', 'conversations', 'messages', 'login_attempts', 'ai_rate_limit_subjects', 'ai_rate_limit_events'] as $table) {
        $snapshots[$table] = table_count($database, $table);
    }

    $createUser = $database->prepare(
        'INSERT INTO users (email, email_normalized, password_hash, display_name, role, status, session_version)
         VALUES (:email, :email_normalized, :password_hash, :display_name, :role, :status, 1)'
    );
    foreach (['user', 'admin'] as $role) {
        $email = 'jarvis_rl_test_' . $run . '_' . $role . '@example.invalid';
        $createUser->execute([
            'email' => $email,
            'email_normalized' => $email,
            'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            'display_name' => 'JARVIS Rate Test ' . $role,
            'role' => $role,
            'status' => 'active',
        ]);
        $id = (int) $database->lastInsertId();
        $createdUsers[$role] = ['id' => $id, 'email_normalized' => $email];
        register_identity($id, $role === 'user' ? '192.0.2.240' : '192.0.2.241');
    }

    $limiter = new JarvisAiRateLimiter($database);
    $base = microtime(true) - 300.0;

    integration_test('six real admissions and seventh rejection', function () use ($limiter, $syntheticBase, $base, $database): void {
        $userId = $syntheticBase + 1;
        $ip = '192.0.2.1';
        register_identity($userId, $ip);
        for ($i = 0; $i < 6; $i++) {
            integration_assert($limiter->admit($userId, $ip, $base + ($i / 1000))->allowed, 'Admission was unexpectedly rejected.');
        }
        $result = $limiter->admit($userId, $ip, $base + 1.0);
        integration_assert(!$result->allowed && $result->retryAfter === 59, 'Seventh admission or Retry-After is incorrect.');
        integration_assert(count_events($database, $userId, $ip) === 6, 'Rejected request created an event.');
    });

    integration_test('rolling boundary expires exactly', function () use ($limiter, $syntheticBase, $base): void {
        $userId = $syntheticBase + 2;
        $ip = '192.0.2.2';
        register_identity($userId, $ip);
        for ($i = 0; $i < 6; $i++) {
            integration_assert($limiter->admit($userId, $ip, $base + ($i / 1000))->allowed, 'Setup admission failed.');
        }
        integration_assert(!$limiter->admit($userId, $ip, $base + 30.0)->allowed, 'Rolling limit reset early.');
        integration_assert($limiter->admit($userId, $ip, $base + 60.0)->allowed, 'Exact 60-second boundary was not released.');
    });

    integration_test('real user 24-hour limit', function () use ($limiter, $syntheticBase, $base): void {
        $userId = $syntheticBase + 3;
        $ip = '192.0.2.3';
        register_identity($userId, $ip);
        for ($i = 0; $i < 100; $i++) {
            integration_assert($limiter->admit($userId, $ip, $base - 20000.0 + ($i * 120.0))->allowed, 'Daily setup admission failed.');
        }
        $result = $limiter->admit($userId, $ip, $base);
        integration_assert(!$result->allowed && $result->retryAfter > 0 && $result->retryAfter <= 86400, 'User daily limit failed.');
    });

    integration_test('real IP minute limit', function () use ($limiter, $syntheticBase, $base): void {
        $ip = '192.0.2.4';
        for ($i = 0; $i < 30; $i++) {
            $userId = $syntheticBase + 100 + $i;
            register_identity($userId, $ip);
            integration_assert($limiter->admit($userId, $ip, $base + ($i / 1000))->allowed, 'IP minute setup failed.');
        }
        $blockedUser = $syntheticBase + 199;
        register_identity($blockedUser, $ip);
        integration_assert(!$limiter->admit($blockedUser, $ip, $base + 1.0)->allowed, 'IP minute limit failed.');
    });

    integration_test('real IP 24-hour limit', function () use ($limiter, $syntheticBase, $base): void {
        $ip = '192.0.2.5';
        for ($i = 0; $i < 500; $i++) {
            $userId = $syntheticBase + 1000 + $i;
            register_identity($userId, $ip);
            integration_assert($limiter->admit($userId, $ip, $base - 70000.0 + ($i * 121.0))->allowed, 'IP daily setup failed at ' . $i . '.');
        }
        $blockedUser = $syntheticBase + 1999;
        register_identity($blockedUser, $ip);
        integration_assert(!$limiter->admit($blockedUser, $ip, $base)->allowed, 'IP daily limit failed.');
    });

    integration_test('shared user across different IPs', function () use ($limiter, $syntheticBase, $base): void {
        $userId = $syntheticBase + 4;
        for ($i = 0; $i < 7; $i++) {
            $ip = '198.51.100.' . (10 + $i);
            register_identity($userId, $ip);
            $result = $limiter->admit($userId, $ip, $base + ($i / 1000));
            integration_assert($result->allowed === ($i < 6), 'Shared-user result is incorrect.');
        }
    });

    integration_test('shared IP across different users', function () use ($limiter, $syntheticBase, $base): void {
        $ip = '192.0.2.6';
        for ($i = 0; $i < 31; $i++) {
            $userId = $syntheticBase + 2000 + $i;
            register_identity($userId, $ip);
            $result = $limiter->admit($userId, $ip, $base + ($i / 1000));
            integration_assert($result->allowed === ($i < 30), 'Shared-IP result is incorrect.');
        }
    });

    integration_test('parallel same user and IP', function () use ($syntheticBase, $database): void {
        $userId = $syntheticBase + 5;
        $ip = '203.0.113.5';
        register_identity($userId, $ip);
        $results = run_parallel_workers(array_fill(0, 12, [$userId, $ip]));
        integration_assert(count(array_filter($results, static fn(string $value): bool => $value === 'allowed')) === 6, 'Parallel same-subject over/under-admission occurred.');
        integration_assert(count_events($database, $userId, $ip) === 6, 'Parallel event count is not six.');
    });

    integration_test('parallel shared user across IPs', function () use ($syntheticBase): void {
        $userId = $syntheticBase + 6;
        $workers = [];
        for ($i = 0; $i < 12; $i++) {
            $ip = '198.51.100.' . (50 + $i);
            register_identity($userId, $ip);
            $workers[] = [$userId, $ip];
        }
        $results = run_parallel_workers($workers);
        integration_assert(count(array_filter($results, static fn(string $value): bool => $value === 'allowed')) === 6, 'Parallel shared-user admission was not six.');
    });

    integration_test('parallel shared IP near limit', function () use ($limiter, $syntheticBase): void {
        $ip = '203.0.113.7';
        $now = microtime(true);
        for ($i = 0; $i < 25; $i++) {
            $userId = $syntheticBase + 3000 + $i;
            register_identity($userId, $ip);
            integration_assert($limiter->admit($userId, $ip, $now - 1.0 + ($i / 1000))->allowed, 'Shared-IP prefill failed.');
        }
        $workers = [];
        for ($i = 0; $i < 12; $i++) {
            $userId = $syntheticBase + 3100 + $i;
            register_identity($userId, $ip);
            $workers[] = [$userId, $ip];
        }
        $results = run_parallel_workers($workers);
        integration_assert(count(array_filter($results, static fn(string $value): bool => $value === 'allowed')) === 5, 'Parallel shared-IP admission did not stop at 30.');
    });

    integration_test('real authentication CSRF and API with mocked AI', function () use ($database, $createdUsers): void {
        $ip = '192.0.2.240';
        $user = $createdUsers['user'];
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['session_version'] = 1;
        $_SESSION['_csrf_token'] = 'integration-csrf-token';
        $api = new JarvisChatApi(
            static fn(): ?array => jarvis_current_user(),
            static fn(?string $token): bool => jarvis_csrf_is_valid($token),
            static fn(int $userId, string $clientIp): JarvisAiRateLimitResult => jarvis_ai_rate_limiter()->admit($userId, $clientIp),
            static fn(string $message): array => ['role' => 'assistant', 'content' => 'Mocked integration reply.']
        );
        $valid = $api->handle('POST', 'application/json', 'integration-csrf-token', '{"message":"Hello"}', $ip);
        integration_assert($valid['status'] === 200, 'Authenticated success failed.');
        integration_assert($api->handle('POST', 'application/json', null, '{"message":"Hello"}', $ip)['status'] === 419, 'Missing CSRF was not rejected.');
        integration_assert($api->handle('POST', 'application/json', 'wrong', '{"message":"Hello"}', $ip)['status'] === 419, 'Invalid CSRF was not rejected.');
        integration_assert($api->handle('POST', 'application/json', 'integration-csrf-token', '{', $ip)['status'] === 400, 'Invalid JSON was not rejected.');
        $longBody = json_encode(['message' => str_repeat('a', 1201)], JSON_THROW_ON_ERROR);
        integration_assert($api->handle('POST', 'application/json', 'integration-csrf-token', $longBody, $ip)['status'] === 422, 'Overlong message was not rejected.');

        unset($_SESSION['user_id'], $_SESSION['session_version']);
        integration_assert($api->handle('POST', 'application/json', 'integration-csrf-token', '{"message":"Hello"}', $ip)['status'] === 401, 'Unauthenticated request was not rejected.');
        $_SESSION['user_id'] = $createdUsers['admin']['id'];
        $_SESSION['session_version'] = 1;
        integration_assert($api->handle('POST', 'application/json', 'integration-csrf-token', '{"message":"Hello"}', '192.0.2.241')['status'] === 403, 'Wrong role was not rejected.');
        $_SESSION['user_id'] = $user['id'];

        for ($i = 0; $i < 5; $i++) {
            integration_assert($api->handle('POST', 'application/json', 'integration-csrf-token', '{"message":"Hello"}', $ip)['status'] === 200, 'Rate-limit setup request failed.');
        }
        integration_assert($api->handle('POST', 'application/json', 'integration-csrf-token', '{"message":"Hello"}', $ip)['status'] === 429, 'API rate-limit rejection failed.');
        $_SESSION = [];
        session_write_close();
    });
} catch (Throwable $exception) {
    $failures[] = 'fatal: ' . $exception->getMessage();
    echo 'FAIL: fatal: ' . $exception->getMessage() . PHP_EOL;
} finally {
    try {
        cleanup_test_data($database);
        foreach (['users', 'conversations', 'messages', 'login_attempts', 'ai_rate_limit_subjects', 'ai_rate_limit_events'] as $table) {
            if (isset($snapshots[$table]) && table_count($database, $table) !== $snapshots[$table]) {
                throw new RuntimeException('Post-cleanup count mismatch for ' . $table . '.');
            }
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_write_close();
        }
        echo 'CLEANUP: exact identities removed; protected table counts restored.' . PHP_EOL;
    } catch (Throwable $cleanupException) {
        $failures[] = 'cleanup: ' . $cleanupException->getMessage();
        echo 'FAIL: cleanup: ' . $cleanupException->getMessage() . PHP_EOL;
    }
}

echo 'INTEGRATION_TESTS: ' . $tests . PHP_EOL;
echo 'FAILURES: ' . count($failures) . PHP_EOL;
if ($failures !== []) {
    foreach ($failures as $failure) {
        echo ' - ' . $failure . PHP_EOL;
    }
}
exit($failures === [] ? 0 : 1);
