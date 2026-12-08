<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/groq_client.php';

$baseConfig = [
    'api_key' => 'test-key-not-real',
    'model' => 'openai/gpt-oss-20b',
    'connect_timeout_seconds' => 5,
    'timeout_seconds' => 40,
    'max_output_tokens' => 800,
];
$tests = [];

function test_case(string $name, callable $test): void
{
    global $tests;
    $tests[$name] = $test;
}

function expect_exception(callable $callback, string $type): void
{
    try {
        $callback();
    } catch (JarvisGroqException $exception) {
        if ($exception->errorType() === $type) {
            return;
        }
        throw new RuntimeException('Expected ' . $type . ', received ' . $exception->errorType() . '.');
    }
    throw new RuntimeException('Expected exception ' . $type . '.');
}

test_case('valid assistant response', function () use ($baseConfig): void {
    $client = new JarvisGroqClient($baseConfig, static function (string $endpoint, string $body): array {
        $request = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if ($endpoint !== 'https://api.groq.com/openai/v1/chat/completions'
            || $request['model'] !== 'openai/gpt-oss-20b'
            || $request['max_tokens'] !== 800) {
            throw new RuntimeException('The request did not enforce server configuration.');
        }
        return ['status' => 200, 'body' => '{"model":"test-model","choices":[{"message":{"role":"assistant","content":"Hello."}}]}'];
    });
    $response = $client->complete([['role' => 'user', 'content' => 'Hi']]);
    if ($response['content'] !== 'Hello.' || $response['role'] !== 'assistant') {
        throw new RuntimeException('Valid response was not normalized.');
    }
});

test_case('validated usage response', function () use ($baseConfig): void {
    $client = new JarvisGroqClient($baseConfig, static function (): array {
        return ['status' => 200, 'body' => '{"choices":[{"message":{"role":"assistant","content":"Hello."}}],"usage":{"prompt_tokens":12,"completion_tokens":5}}'];
    });
    $response = $client->complete([['role' => 'user', 'content' => 'Hi']]);
    if (($response['usage']['input_tokens'] ?? null) !== 12 || ($response['usage']['output_tokens'] ?? null) !== 5) {
        throw new RuntimeException('Usage response was not normalized.');
    }
});

test_case('invalid JSON', function () use ($baseConfig): void {
    $client = new JarvisGroqClient($baseConfig, static fn(): array => ['status' => 200, 'body' => '{']);
    expect_exception(static fn() => $client->complete([['role' => 'user', 'content' => 'Hi']]), 'invalid_response');
});

test_case('empty assistant content', function () use ($baseConfig): void {
    $client = new JarvisGroqClient($baseConfig, static fn(): array => ['status' => 200, 'body' => '{"choices":[{"message":{"role":"assistant","content":"  "}}]}']);
    expect_exception(static fn() => $client->complete([['role' => 'user', 'content' => 'Hi']]), 'empty_response');
});

test_case('missing API key', function () use ($baseConfig): void {
    $config = $baseConfig;
    $config['api_key'] = '';
    expect_exception(static fn() => new JarvisGroqClient($config), 'configuration_error');
});

foreach ([429 => 'rate_limited', 500 => 'provider_unavailable'] as $status => $type) {
    test_case('HTTP ' . $status, function () use ($baseConfig, $status, $type): void {
        $client = new JarvisGroqClient($baseConfig, static fn(): array => ['status' => $status, 'body' => '{}']);
        expect_exception(static fn() => $client->complete([['role' => 'user', 'content' => 'Hi']]), $type);
    });
}

test_case('timeout behavior', function () use ($baseConfig): void {
    $client = new JarvisGroqClient($baseConfig, static function (): array {
        throw new JarvisGroqException('timeout', 'The AI provider request timed out.');
    });
    expect_exception(static fn() => $client->complete([['role' => 'user', 'content' => 'Hi']]), 'timeout');
});

test_case('unexpected response shape', function () use ($baseConfig): void {
    $client = new JarvisGroqClient($baseConfig, static fn(): array => ['status' => 200, 'body' => '{"choices":[]}']);
    expect_exception(static fn() => $client->complete([['role' => 'user', 'content' => 'Hi']]), 'invalid_response');
});

test_case('response size limit', function () use ($baseConfig): void {
    $client = new JarvisGroqClient($baseConfig, static fn(): array => ['status' => 200, 'body' => str_repeat('x', 2097153)]);
    expect_exception(static fn() => $client->complete([['role' => 'user', 'content' => 'Hi']]), 'response_too_large');
});

$failures = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo "PASS: {$name}" . PHP_EOL;
    } catch (Throwable $exception) {
        $failures++;
        echo "FAIL: {$name}: {$exception->getMessage()}" . PHP_EOL;
    }
}

exit($failures === 0 ? 0 : 1);
