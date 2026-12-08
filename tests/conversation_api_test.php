<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/validation.php';
require_once dirname(__DIR__) . '/app/conversation_service.php';
if (!function_exists('jarvis_log_error')) {
    function jarvis_log_error(Throwable $exception, ?string $errorId = null): string { return 'test-error'; }
}
require_once dirname(__DIR__) . '/app/conversation_api.php';

final class ConversationApiTestStore implements JarvisConversationStore
{
    public array $calls = [];
    public bool $notFound = false;
    public function create(int $userId, string $title): array { $this->calls[] = ['create', $userId, $title]; return ['id' => 10, 'title' => $title, 'status' => 'active']; }
    public function assertOwnedActive(int $userId, int $conversationId): array { if ($this->notFound) { throw new JarvisConversationException('not_found', 'hidden'); } return ['id' => $conversationId]; }
    public function listOwned(int $userId, ?string $cursor = null, int $limit = 20): array { $this->calls[] = ['list', $userId, $cursor, $limit]; return ['conversations' => [], 'next_cursor' => null]; }
    public function loadMessages(int $userId, int $conversationId, ?int $beforeId = null, int $limit = 50): array { $this->calls[] = ['messages', $userId, $conversationId, $beforeId, $limit]; if ($this->notFound) { throw new JarvisConversationException('not_found', 'hidden'); } return ['messages' => [], 'next_cursor' => null]; }
    public function rename(int $userId, int $conversationId, string $title): array { $this->calls[] = ['rename', $userId, $conversationId, $title]; if ($this->notFound) { throw new JarvisConversationException('not_found', 'hidden'); } return ['id' => $conversationId, 'title' => $title]; }
    public function hardDelete(int $userId, int $conversationId): void { $this->calls[] = ['delete', $userId, $conversationId]; if ($this->notFound) { throw new JarvisConversationException('not_found', 'hidden'); } }
    public function persistSuccessfulTurn(int $userId, ?int $conversationId, string $userMessage, array $assistant): array { return []; }
}

$tests = [];
function conversation_test(string $name, callable $callback): void { global $tests; $tests[$name] = $callback; }
function conversation_api(ConversationApiTestStore $store, array $user = ['id' => 7, 'role' => 'user'], bool $enabled = true): JarvisConversationApi
{
    return new JarvisConversationApi(static fn() => $user, static fn(?string $token): bool => $token === 'csrf', $store, $enabled);
}
function expect_status(array $result, int $status, ?string $code = null): void
{
    if (($result['status'] ?? null) !== $status || ($code !== null && ($result['payload']['error']['code'] ?? null) !== $code)) {
        throw new RuntimeException('Unexpected API result: ' . json_encode($result));
    }
}

conversation_test('feature flag blocks storage APIs', function (): void {
    expect_status(conversation_api(new ConversationApiTestStore(), ['id' => 7, 'role' => 'user'], false)->messages('GET', ['conversation_id' => '1']), 404, 'feature_unavailable');
});
conversation_test('authentication and exact role are enforced', function (): void {
    $store = new ConversationApiTestStore();
    $none = new JarvisConversationApi(static fn() => null, static fn(): bool => true, $store, true);
    expect_status($none->messages('GET', ['conversation_id' => '1']), 401, 'authentication_required');
    expect_status(conversation_api($store, ['id' => 1, 'role' => 'admin'])->messages('GET', ['conversation_id' => '1']), 403, 'forbidden');
});
conversation_test('conversation list uses session user and bounded defaults', function (): void {
    $store = new ConversationApiTestStore();
    expect_status(conversation_api($store)->conversations('GET', '', null, null, []), 200);
    if ($store->calls !== [['list', 7, null, 20]]) { throw new RuntimeException('List arguments are unsafe.'); }
});
conversation_test('mutations require CSRF and JSON', function (): void {
    $api = conversation_api(new ConversationApiTestStore());
    expect_status($api->conversations('POST', 'application/json', null, '{"title":"Test"}', []), 419, 'csrf_failed');
    expect_status($api->conversations('POST', 'text/plain', 'csrf', '{"title":"Test"}', []), 415, 'unsupported_media_type');
});
conversation_test('creation accepts title only and session owns record', function (): void {
    $store = new ConversationApiTestStore();
    $api = conversation_api($store);
    expect_status($api->conversations('POST', 'application/json', 'csrf', '{"title":"  Project   notes  "}', []), 201);
    expect_status($api->conversations('POST', 'application/json', 'csrf', '{"title":"x","user_id":2}', []), 422, 'invalid_request');
    if ($store->calls[0][1] !== 7) { throw new RuntimeException('Ownership did not come from the session.'); }
});
conversation_test('rename validates exact fields', function (): void {
    $api = conversation_api(new ConversationApiTestStore());
    expect_status($api->conversations('PATCH', 'application/json', 'csrf', '{"conversation_id":10,"title":"Renamed"}', []), 200);
    expect_status($api->conversations('PATCH', 'application/json', 'csrf', '{"conversation_id":10,"title":"x","status":"admin"}', []), 422, 'unexpected_fields');
});
conversation_test('hard delete requires explicit confirmation', function (): void {
    $api = conversation_api(new ConversationApiTestStore());
    expect_status($api->conversations('DELETE', 'application/json', 'csrf', '{"conversation_id":10,"confirm":false}', []), 422, 'confirmation_required');
    expect_status($api->conversations('DELETE', 'application/json', 'csrf', '{"conversation_id":10,"confirm":true}', []), 204);
});
conversation_test('cross-user resources are indistinguishable from missing resources', function (): void {
    $store = new ConversationApiTestStore(); $store->notFound = true;
    expect_status(conversation_api($store)->messages('GET', ['conversation_id' => '999']), 404, 'conversation_not_found');
});
conversation_test('pagination bounds and malformed cursors are rejected', function (): void {
    $api = conversation_api(new ConversationApiTestStore());
    expect_status($api->messages('GET', ['conversation_id' => '10', 'limit' => '101']), 422, 'invalid_limit');
    expect_status($api->messages('GET', ['conversation_id' => '10', 'cursor' => ['bad']]), 422, 'invalid_request');
    expect_status($api->conversations('GET', '', null, null, ['limit' => '51']), 422, 'invalid_limit');
    expect_status($api->conversations('GET', '', null, null, ['cursor' => ['bad']]), 422, 'invalid_cursor');
});
conversation_test('title normalization is Unicode safe and bounded', function (): void {
    $title = JarvisConversationService::normalizeTitle("  Hello\n\tworld " . str_repeat('界', 110));
    if (mb_strlen($title, 'UTF-8') !== 100 || strpos($title, "\n") !== false || !str_starts_with($title, 'Hello world')) {
        throw new RuntimeException('Automatic title normalization failed.');
    }
});
conversation_test('database UTC timestamps use a strict ISO 8601 response contract', function (): void {
    if (JarvisConversationService::formatUtcTimestamp('2026-10-20 14:05:06') !== '2026-10-20T14:05:06Z') {
        throw new RuntimeException('UTC timestamp formatting is incorrect.');
    }
    if (JarvisConversationService::formatUtcTimestamp(null) !== null) {
        throw new RuntimeException('Nullable timestamp formatting is incorrect.');
    }
    try {
        JarvisConversationService::formatUtcTimestamp('2026-02-30 14:05:06');
        throw new RuntimeException('Invalid calendar timestamp was accepted.');
    } catch (JarvisConversationException $exception) {
        if ($exception->errorType() !== 'invalid_record') { throw $exception; }
    }
});
conversation_test('conversation responses have fixed fields and normalized timestamps', function (): void {
    $normalized = JarvisConversationService::normalizeConversationResponse([
        'id' => '12', 'title' => 'Private title', 'status' => 'active',
        'last_message_at' => null, 'created_at' => '2026-10-20 01:02:03',
        'updated_at' => '2026-10-20 04:05:06', 'user_id' => 99,
    ]);
    if (array_keys($normalized) !== ['id', 'title', 'status', 'last_message_at', 'created_at', 'updated_at']) {
        throw new RuntimeException('Conversation response leaked or omitted fields.');
    }
    if ($normalized['id'] !== 12 || $normalized['created_at'] !== '2026-10-20T01:02:03Z' || $normalized['last_message_at'] !== null) {
        throw new RuntimeException('Conversation response normalization failed.');
    }
});
conversation_test('message responses validate roles and normalize scalar types', function (): void {
    $normalized = JarvisConversationService::normalizeMessageResponse([
        'id' => '8', 'role' => 'assistant', 'content' => '**Safe**', 'model' => null,
        'input_tokens' => '4', 'output_tokens' => null, 'created_at' => '2026-10-20 07:08:09',
        'metadata' => 'must not be exposed',
    ]);
    if (array_keys($normalized) !== ['id', 'role', 'content', 'model', 'input_tokens', 'output_tokens', 'created_at']) {
        throw new RuntimeException('Message response leaked or omitted fields.');
    }
    if ($normalized['id'] !== 8 || $normalized['input_tokens'] !== 4 || $normalized['created_at'] !== '2026-10-20T07:08:09Z') {
        throw new RuntimeException('Message response normalization failed.');
    }
    try {
        JarvisConversationService::normalizeMessageResponse([
            'id' => 8, 'role' => 'system', 'content' => 'unsafe', 'model' => null,
            'input_tokens' => null, 'output_tokens' => null, 'created_at' => '2026-10-20 07:08:09',
        ]);
        throw new RuntimeException('Unexpected persisted role was accepted.');
    } catch (JarvisConversationException $exception) {
        if ($exception->errorType() !== 'invalid_record') { throw $exception; }
    }
});
conversation_test('opaque pagination cursors retain database timestamp semantics', function (): void {
    $reflection = new ReflectionClass(JarvisConversationService::class);
    $service = $reflection->newInstanceWithoutConstructor();
    $encode = $reflection->getMethod('encodeCursor');
    $decode = $reflection->getMethod('decodeConversationCursor');
    $encode->setAccessible(true);
    $decode->setAccessible(true);
    $cursor = $encode->invoke($service, '2026-10-20 10:11:12', 44);
    $decoded = $decode->invoke($service, $cursor);
    if ($decoded !== ['time' => '2026-10-20 10:11:12', 'id' => 44]) {
        throw new RuntimeException('Conversation pagination cursor compatibility changed.');
    }
});
conversation_test('service source uses transaction, row lock, parameterized ownership and cascade relationship', function (): void {
    $source = file_get_contents(dirname(__DIR__) . '/app/conversation_service.php');
    $schema = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
    foreach (['beginTransaction()', 'FOR UPDATE', 'user_id = :user_id', "['user', 'assistant']", 'rollBack()'] as $needle) {
        if (!is_string($source) || strpos($source, $needle) === false) { throw new RuntimeException('Missing persistence safeguard: ' . $needle); }
    }
    if (!is_string($schema) || strpos($schema, 'fk_messages_conversation FOREIGN KEY') === false || strpos($schema, 'ON DELETE CASCADE') === false) {
        throw new RuntimeException('Message cascade relationship is missing.');
    }
});

$failures = 0;
foreach ($tests as $name => $test) {
    try { $test(); echo 'PASS: ' . $name . PHP_EOL; }
    catch (Throwable $exception) { $failures++; echo 'FAIL: ' . $name . ': ' . $exception->getMessage() . PHP_EOL; }
}
exit($failures === 0 ? 0 : 1);
