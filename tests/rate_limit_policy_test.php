<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/ai_rate_limit.php';

$tests = [];

function rate_test(string $name, callable $test): void
{
    global $tests;
    $tests[$name] = $test;
}

function rate_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function admit_in_memory(array &$userEvents, array &$ipEvents, float $now): JarvisAiRateLimitResult
{
    $result = JarvisRollingRateLimitPolicy::evaluate($userEvents, $ipEvents, $now);
    if ($result->allowed) {
        $userEvents[] = $now;
        $ipEvents[] = $now;
    }
    return $result;
}

rate_test('six requests within 60 seconds succeed', function (): void {
    $user = [];
    $ip = [];
    for ($i = 0; $i < 6; $i++) {
        rate_assert(admit_in_memory($user, $ip, 1000.0 + $i)->allowed, 'An allowed request was rejected.');
    }
});

rate_test('seventh request within rolling minute rejected', function (): void {
    $user = [];
    $ip = [];
    for ($i = 0; $i < 6; $i++) {
        admit_in_memory($user, $ip, 1000.0 + $i);
    }
    $result = admit_in_memory($user, $ip, 1006.0);
    rate_assert(!$result->allowed && $result->retryAfter === 54, 'Seventh request or retry interval is incorrect.');
});

rate_test('calendar minute boundary does not reset limit', function (): void {
    $user = [];
    $ip = [];
    for ($i = 0; $i < 6; $i++) {
        admit_in_memory($user, $ip, 1075.0 + $i); // Spans an epoch-minute boundary.
    }
    rate_assert(!admit_in_memory($user, $ip, 1081.0)->allowed, 'Calendar boundary incorrectly reset the limit.');
});

rate_test('request eligible at exact rolling boundary', function (): void {
    $user = [1000.0, 1001.0, 1002.0, 1003.0, 1004.0, 1005.0];
    $ip = $user;
    rate_assert(JarvisRollingRateLimitPolicy::evaluate($user, $ip, 1060.0)->allowed, 'Event exactly 60 seconds old should be excluded.');
});

rate_test('daily window spans midnight UTC', function (): void {
    $midnight = (float) strtotime('2026-10-11 00:00:00 UTC');
    $events = [];
    for ($i = 0; $i < 100; $i++) {
        $events[] = $midnight - 30.0 + ($i / 1000);
    }
    $result = JarvisRollingRateLimitPolicy::evaluate($events, [], $midnight + 10.0);
    rate_assert(!$result->allowed, 'Midnight incorrectly reset the rolling day.');
    rate_assert($result->retryAfter > 0 && $result->retryAfter <= 86400, 'Daily retry interval is invalid.');
});

rate_test('daily events expire at exact 24-hour boundary', function (): void {
    $events = array_fill(0, 100, 2000.0);
    rate_assert(JarvisRollingRateLimitPolicy::evaluate($events, [], 88400.0)->allowed, 'Event exactly 24 hours old should be excluded.');
});

rate_test('user and IP limits enforced together', function (): void {
    $now = 5000.0;
    $ipEvents = [];
    for ($i = 0; $i < 30; $i++) {
        $ipEvents[] = $now - 20.0 + ($i / 1000);
    }
    rate_assert(!JarvisRollingRateLimitPolicy::evaluate([], $ipEvents, $now)->allowed, 'IP minute limit was not enforced.');

    $userEvents = [];
    for ($i = 0; $i < 100; $i++) {
        $userEvents[] = $now - 3600.0 + $i;
    }
    rate_assert(!JarvisRollingRateLimitPolicy::evaluate($userEvents, [], $now)->allowed, 'User day limit was not enforced.');
});

rate_test('failed admission does not append an event', function (): void {
    $user = array_fill(0, 6, 7000.0);
    $ip = $user;
    $beforeUser = count($user);
    $beforeIp = count($ip);
    $result = admit_in_memory($user, $ip, 7001.0);
    rate_assert(!$result->allowed, 'Admission should fail.');
    rate_assert(count($user) === $beforeUser && count($ip) === $beforeIp, 'Rejected admission partially consumed quota.');
});

rate_test('retry after remains bounded', function (): void {
    $events = array_fill(0, 100, 8000.0);
    $result = JarvisRollingRateLimitPolicy::evaluate($events, [], 8001.0);
    rate_assert(!$result->allowed && $result->retryAfter >= 1 && $result->retryAfter <= 86400, 'Retry-After is outside its bounds.');
});

rate_test('SQL implementation uses exclusive subject upserts and one admission event', function (): void {
    $source = file_get_contents(dirname(__DIR__) . '/app/ai_rate_limit.php');
    rate_assert(is_string($source), 'Unable to inspect limiter source.');
    rate_assert(strpos($source, 'ON DUPLICATE KEY UPDATE') !== false, 'Exclusive subject upsert is missing.');
    rate_assert(substr_count($source, 'INSERT INTO ai_rate_limit_events') === 1, 'Admission must use one combined event insert.');
    rate_assert(strpos($source, '$this->database->commit();') < strpos($source, '$this->cleanupExpiredEvents();'), 'Cleanup or external work occurs before commit.');
});

$failures = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo 'PASS: ' . $name . PHP_EOL;
    } catch (Throwable $exception) {
        $failures++;
        echo 'FAIL: ' . $name . ': ' . $exception->getMessage() . PHP_EOL;
    }
}

exit($failures === 0 ? 0 : 1);
