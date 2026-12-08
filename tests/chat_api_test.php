<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/validation.php';
require_once dirname(__DIR__) . '/app/groq_client.php';
require_once dirname(__DIR__) . '/app/ai_rate_limit.php';
require_once dirname(__DIR__) . '/app/ai_service.php';
require_once dirname(__DIR__) . '/app/conversation_service.php';

if (!function_exists('jarvis_log_error')) {
    function jarvis_log_error(Throwable $exception, ?string $errorId = null): string
    {
        return $errorId ?? 'test-error';
    }
}
require_once dirname(__DIR__) . '/app/chat_api.php';

$tests = [];

function chat_test(string $name, callable $test): void
{
    global $tests;
    $tests[$name] = $test;
}

function chat_api_with(array $options = []): JarvisChatApi
{
    $user = array_key_exists('user', $options) ? $options['user'] : ['id' => 7, 'role' => 'user'];
    $csrfValid = $options['csrf_valid'] ?? true;
    $admission = $options['admission'] ?? new JarvisAiRateLimitResult(true);
    $reply = $options['reply'] ?? ['role' => 'assistant', 'content' => 'Ready.', 'usage' => ['input_tokens' => 4, 'output_tokens' => 2]];

    return new JarvisChatApi(
        static fn() => $user,
        static fn(?string $token): bool => $csrfValid && $token === 'valid-csrf',
        isset($options['rate_callback'])
            ? $options['rate_callback']
            : static fn(): JarvisAiRateLimitResult => $admission,
        isset($options['reply_callback'])
            ? $options['reply_callback']
            : static fn(): array => $reply,
        $options['conversation_store'] ?? null,
        $options['persistence_enabled'] ?? false
    );
}

final class ChatTestConversationStore implements JarvisConversationStore
{
    public array $calls = [];
    public bool $missing = false;
    public bool $failSave = false;
    public $savedConversationId = 91;
    public function create(int $userId, string $title): array { return ['id' => 91, 'title' => $title, 'status' => 'active']; }
    public function assertOwnedActive(int $userId, int $conversationId): array
    {
        $this->calls[] = ['ownership', $userId, $conversationId];
        if ($this->missing) { throw new JarvisConversationException('not_found', 'hidden'); }
        return ['id' => $conversationId];
    }
    public function listOwned(int $userId, ?string $cursor = null, int $limit = 20): array { return []; }
    public function loadMessages(int $userId, int $conversationId, ?int $beforeId = null, int $limit = 50): array { return []; }
    public function rename(int $userId, int $conversationId, string $title): array { return []; }
    public function hardDelete(int $userId, int $conversationId): void {}
    public function persistSuccessfulTurn(int $userId, ?int $conversationId, string $userMessage, array $assistant): array
    {
        $this->calls[] = ['persist', $userId, $conversationId, $userMessage];
        if ($this->failSave) { throw new RuntimeException('database detail'); }
        return ['conversation_id' => $conversationId ?? $this->savedConversationId, 'user_message_id' => 1, 'assistant_message_id' => 2];
    }
}

function chat_request(JarvisChatApi $api, array $changes = []): array
{
    $request = array_merge([
        'method' => 'POST',
        'content_type' => 'application/json',
        'csrf' => 'valid-csrf',
        'body' => '{"message":"Hello"}',
        'ip' => '192.0.2.10',
    ], $changes);
    return $api->handle($request['method'], $request['content_type'], $request['csrf'], $request['body'], $request['ip']);
}

function assert_status(array $result, int $status, ?string $code = null): void
{
    if (($result['status'] ?? null) !== $status) {
        throw new RuntimeException('Expected HTTP ' . $status . '.');
    }
    if ($code !== null && ($result['payload']['error']['code'] ?? null) !== $code) {
        throw new RuntimeException('Expected error code ' . $code . '.');
    }
}

chat_test('valid authenticated request and success envelope', function (): void {
    $result = chat_request(chat_api_with());
    assert_status($result, 200);
    if (($result['payload']['data']['message']['role'] ?? null) !== 'assistant'
        || ($result['payload']['data']['message']['content'] ?? null) !== 'Ready.'
        || ($result['payload']['data']['usage']['input_tokens'] ?? null) !== 4) {
        throw new RuntimeException('Success envelope is invalid.');
    }
});

chat_test('unauthenticated request', function (): void {
    assert_status(chat_request(chat_api_with(['user' => null])), 401, 'authentication_required');
});

chat_test('wrong user role', function (): void {
    assert_status(chat_request(chat_api_with(['user' => ['id' => 1, 'role' => 'admin']])), 403, 'forbidden');
});

chat_test('missing CSRF token', function (): void {
    assert_status(chat_request(chat_api_with(), ['csrf' => null]), 419, 'csrf_failed');
});

chat_test('invalid CSRF token', function (): void {
    assert_status(chat_request(chat_api_with(), ['csrf' => 'wrong']), 419, 'csrf_failed');
});

chat_test('GET rejected', function (): void {
    $result = chat_request(chat_api_with(), ['method' => 'GET']);
    assert_status($result, 405, 'method_not_allowed');
    if (($result['headers']['Allow'] ?? null) !== 'POST') {
        throw new RuntimeException('Allow header is missing.');
    }
});

chat_test('wrong content type', function (): void {
    assert_status(chat_request(chat_api_with(), ['content_type' => 'text/plain']), 415, 'unsupported_media_type');
});

chat_test('malformed JSON', function (): void {
    assert_status(chat_request(chat_api_with(), ['body' => '{']), 400, 'invalid_json');
});

chat_test('empty message', function (): void {
    assert_status(chat_request(chat_api_with(), ['body' => '{"message":"  "}']), 422, 'invalid_message');
});

chat_test('overlong message', function (): void {
    $body = json_encode(['message' => str_repeat('a', 1201)], JSON_THROW_ON_ERROR);
    assert_status(chat_request(chat_api_with(), ['body' => $body]), 422, 'invalid_message');
});

chat_test('unexpected field', function (): void {
    assert_status(chat_request(chat_api_with(), ['body' => '{"message":"Hi","other":1}']), 422, 'unexpected_fields');
});

chat_test('persistence remains disabled and rejects conversation identifiers', function (): void {
    assert_status(chat_request(chat_api_with(), ['body' => '{"conversation_id":12,"message":"Hi"}']), 422, 'unexpected_fields');
});

chat_test('owned existing conversation is checked before rate limit and saved after reply', function (): void {
    $store = new ChatTestConversationStore();
    $sequence = [];
    $api = chat_api_with([
        'conversation_store' => $store,
        'persistence_enabled' => true,
        'rate_callback' => static function () use (&$sequence): JarvisAiRateLimitResult { $sequence[] = 'rate'; return new JarvisAiRateLimitResult(true); },
        'reply_callback' => static function () use (&$sequence): array { $sequence[] = 'reply'; return ['role' => 'assistant', 'content' => 'Saved.']; },
    ]);
    $result = chat_request($api, ['body' => '{"conversation_id":12,"message":"Hi"}']);
    assert_status($result, 200);
    if (($result['payload']['data']['conversation_id'] ?? null) !== 12 || $store->calls[0][0] !== 'ownership' || $store->calls[1][0] !== 'persist' || $sequence !== ['rate', 'reply']) {
        throw new RuntimeException('Persistence sequencing is invalid.');
    }
});

chat_test('cross-user or deleted conversation is rejected before quota and provider', function (): void {
    $store = new ChatTestConversationStore();
    $store->missing = true;
    $called = false;
    $api = chat_api_with([
        'conversation_store' => $store, 'persistence_enabled' => true,
        'rate_callback' => static function () use (&$called): JarvisAiRateLimitResult { $called = true; return new JarvisAiRateLimitResult(true); },
    ]);
    assert_status(chat_request($api, ['body' => '{"conversation_id":999,"message":"Hi"}']), 404, 'conversation_not_found');
    if ($called) { throw new RuntimeException('Quota was consumed before ownership rejection.'); }
});

chat_test('provider failure does not invoke persistence', function (): void {
    $store = new ChatTestConversationStore();
    $api = chat_api_with([
        'conversation_store' => $store, 'persistence_enabled' => true,
        'reply_callback' => static function (): array { throw new JarvisGroqException('timeout', 'hidden'); },
    ]);
    assert_status(chat_request($api), 504, 'provider_timeout');
    if ($store->calls !== []) { throw new RuntimeException('A failed provider call reached persistence.'); }
});

chat_test('database failure after provider returns sanitized unsaved error', function (): void {
    $store = new ChatTestConversationStore();
    $store->failSave = true;
    $result = chat_request(chat_api_with(['conversation_store' => $store, 'persistence_enabled' => true]));
    assert_status($result, 503, 'persistence_unavailable');
    if (strpos(json_encode($result), 'database detail') !== false) { throw new RuntimeException('Database detail leaked.'); }
});

chat_test('new successful turn returns its server-created conversation identifier', function (): void {
    $store = new ChatTestConversationStore();
    $result = chat_request(chat_api_with(['conversation_store' => $store, 'persistence_enabled' => true]));
    assert_status($result, 200);
    if (($result['payload']['data']['conversation_id'] ?? null) !== 91 || $store->calls[0][2] !== null) {
        throw new RuntimeException('New conversation persistence contract is invalid.');
    }
});

chat_test('malformed persisted conversation identifiers are rejected safely', function (): void {
    $store = new ChatTestConversationStore();
    $store->savedConversationId = '91';
    $result = chat_request(chat_api_with(['conversation_store' => $store, 'persistence_enabled' => true]));
    assert_status($result, 503, 'persistence_unavailable');
    if (strpos(json_encode($result), 'identifier') !== false) {
        throw new RuntimeException('Internal persistence details leaked.');
    }
});

chat_test('duplicate requests are not falsely treated as exactly once', function (): void {
    $store = new ChatTestConversationStore();
    $api = chat_api_with(['conversation_store' => $store, 'persistence_enabled' => true]);
    assert_status(chat_request($api), 200);
    assert_status(chat_request($api), 200);
    if (count($store->calls) !== 2) {
        throw new RuntimeException('Duplicate-request behavior changed unexpectedly.');
    }
});

chat_test('browser privileged role and model rejected', function (): void {
    foreach (['system', 'developer', 'model', 'messages', 'role'] as $field) {
        $body = json_encode(['message' => 'Hi', $field => 'blocked'], JSON_THROW_ON_ERROR);
        assert_status(chat_request(chat_api_with(), ['body' => $body]), 422, 'unexpected_fields');
    }
});

chat_test('server-owned prompt and user message', function (): void {
    $config = [
        'api_key' => 'test-key-not-real',
        'model' => 'openai/gpt-oss-20b',
        'connect_timeout_seconds' => 5,
        'timeout_seconds' => 40,
        'max_output_tokens' => 800,
    ];
    $client = new JarvisGroqClient($config, static function (string $endpoint, string $body): array {
        $request = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        if (count($request['messages']) !== 2
            || $request['messages'][0]['role'] !== 'system'
            || $request['messages'][1] !== ['role' => 'user', 'content' => 'User text']) {
            throw new RuntimeException('Messages were not server-controlled.');
        }
        return ['status' => 200, 'body' => '{"choices":[{"message":{"role":"assistant","content":"OK"}}]}'];
    });
    $service = new JarvisAiService($client);
    $response = $service->reply('User text');
    if ($response['content'] !== 'OK') {
        throw new RuntimeException('AI service response is invalid.');
    }
});

chat_test('missing Groq configuration', function (): void {
    $callback = static function (): array {
        new JarvisGroqClient([
            'api_key' => '', 'model' => 'openai/gpt-oss-20b',
            'connect_timeout_seconds' => 5, 'timeout_seconds' => 40, 'max_output_tokens' => 800,
        ]);
        return [];
    };
    assert_status(chat_request(chat_api_with(['reply_callback' => $callback])), 503, 'provider_unavailable');
});

foreach (['timeout' => 504, 'provider_unavailable' => 503, 'rate_limited' => 429] as $type => $status) {
    chat_test('Groq ' . $type . ' mapping', function () use ($type, $status): void {
        $callback = static function () use ($type): array {
            throw new JarvisGroqException($type, 'sensitive upstream detail gsk_should_never_appear');
        };
        $result = chat_request(chat_api_with(['reply_callback' => $callback]));
        assert_status($result, $status);
        if (strpos(json_encode($result), 'sensitive') !== false || strpos(json_encode($result), 'gsk_') !== false) {
            throw new RuntimeException('Sensitive exception details leaked.');
        }
    });
}

chat_test('per-minute rate limit enforcement', function (): void {
    $attempts = 0;
    $limiter = static function () use (&$attempts): JarvisAiRateLimitResult {
        $attempts++;
        return $attempts <= 6 ? new JarvisAiRateLimitResult(true) : new JarvisAiRateLimitResult(false, 25);
    };
    $api = chat_api_with(['rate_callback' => $limiter]);
    for ($i = 0; $i < 6; $i++) {
        assert_status(chat_request($api), 200);
    }
    $result = chat_request($api);
    assert_status($result, 429, 'rate_limit_exceeded');
    if (($result['headers']['Retry-After'] ?? null) !== '25') {
        throw new RuntimeException('Retry-After is invalid.');
    }
});

chat_test('daily rate limit enforcement', function (): void {
    $api = chat_api_with(['admission' => new JarvisAiRateLimitResult(false, 3600)]);
    assert_status(chat_request($api), 429, 'rate_limit_exceeded');
});

chat_test('concurrent admission design uses exclusive guard upserts', function (): void {
    $source = file_get_contents(dirname(__DIR__) . '/app/ai_rate_limit.php');
    if ($source === false || strpos($source, 'ON DUPLICATE KEY UPDATE') === false || strpos($source, 'beginTransaction') === false) {
        throw new RuntimeException('Concurrency controls are missing.');
    }
});

chat_test('oversized body rejected before AI call', function (): void {
    assert_status(chat_request(chat_api_with(), ['body' => str_repeat('x', 16385)]), 413, 'request_too_large');
});

chat_test('request stream read failure is sanitized', function (): void {
    assert_status(chat_request(chat_api_with(), ['body' => null]), 400, 'invalid_request');
});

chat_test('endpoint reads only one byte beyond accepted maximum', function (): void {
    $source = file_get_contents(dirname(__DIR__) . '/api/chat.php');
    if ($source === false || strpos($source, "file_get_contents('php://input', false, null, 0, 16385)") === false) {
        throw new RuntimeException('The request stream read is not bounded to 16,385 bytes.');
    }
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
