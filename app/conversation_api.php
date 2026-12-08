<?php
declare(strict_types=1);

final class JarvisConversationApi
{
    /** @var callable */
    private $currentUser;
    /** @var callable */
    private $csrfValidator;
    private JarvisConversationStore $store;
    private bool $enabled;

    public function __construct(callable $currentUser, callable $csrfValidator, JarvisConversationStore $store, bool $enabled)
    {
        $this->currentUser = $currentUser;
        $this->csrfValidator = $csrfValidator;
        $this->store = $store;
        $this->enabled = $enabled;
    }

    public function conversations(string $method, string $contentType, ?string $csrfToken, ?string $rawBody, array $query): array
    {
        if (!$this->enabled) {
            return $this->error(404, 'feature_unavailable', 'Conversation storage is not available.');
        }
        $method = strtoupper($method);
        if (!in_array($method, ['GET', 'POST', 'PATCH', 'DELETE'], true)) {
            return $this->error(405, 'method_not_allowed', 'This method is not accepted.', ['Allow' => 'GET, POST, PATCH, DELETE']);
        }
        $userId = $this->userId();
        if (is_array($userId)) {
            return $userId;
        }
        if ($method !== 'GET' && !(($this->csrfValidator)($csrfToken))) {
            return $this->error(419, 'csrf_failed', 'The security token is invalid or expired.');
        }
        if ($method !== 'GET' && strtolower(trim(explode(';', $contentType)[0])) !== 'application/json') {
            return $this->error(415, 'unsupported_media_type', 'Content-Type must be application/json.');
        }

        try {
            if ($method === 'GET') {
                if (!$this->onlyQueryFields($query, ['cursor', 'limit'])) {
                    return $this->error(422, 'unexpected_fields', 'Unexpected query parameters were provided.');
                }
                if (isset($query['cursor']) && !is_string($query['cursor'])) {
                    return $this->error(422, 'invalid_cursor', 'The pagination cursor is invalid.');
                }
                $cursor = isset($query['cursor']) && $query['cursor'] !== '' ? $query['cursor'] : null;
                $limit = isset($query['limit']) ? jarvis_positive_integer($query['limit']) : 20;
                if ($limit === null || $limit > 50) {
                    return $this->error(422, 'invalid_limit', 'The page limit must be between 1 and 50.');
                }
                return $this->success($this->store->listOwned($userId, $cursor, $limit));
            }

            $input = $this->jsonObject($rawBody);
            if (isset($input['error'])) {
                return $input['error'];
            }
            $data = $input['data'];
            if ($method === 'POST') {
                if (!$this->exactFields($data, ['title']) || !is_string($data['title'])) {
                    return $this->error(422, 'invalid_request', 'A title is required.');
                }
                return $this->success(['conversation' => $this->store->create($userId, $data['title'])], 201);
            }
            $requiredFields = $method === 'PATCH' ? ['conversation_id', 'title'] : ['conversation_id', 'confirm'];
            if (!$this->exactFields($data, $requiredFields)) {
                return $this->error(422, 'unexpected_fields', 'The request fields are invalid.');
            }
            $conversationId = jarvis_positive_integer($data['conversation_id'] ?? null);
            if ($conversationId === null) {
                return $this->error(422, 'invalid_conversation', 'A valid conversation identifier is required.');
            }
            if ($method === 'PATCH') {
                if (!is_string($data['title'])) {
                    return $this->error(422, 'invalid_title', 'A valid title is required.');
                }
                return $this->success(['conversation' => $this->store->rename($userId, $conversationId, $data['title'])]);
            }
            if ($data['confirm'] !== true) {
                return $this->error(422, 'confirmation_required', 'Explicit deletion confirmation is required.');
            }
            $this->store->hardDelete($userId, $conversationId);
            return ['status' => 204, 'headers' => [], 'payload' => []];
        } catch (JarvisConversationException $exception) {
            return $this->mapConversationError($exception);
        } catch (Throwable $exception) {
            jarvis_log_error(new RuntimeException('Unexpected conversation API failure.'));
            return $this->error(503, 'service_unavailable', 'Conversation storage is temporarily unavailable.');
        }
    }

    public function messages(string $method, array $query): array
    {
        if (!$this->enabled) {
            return $this->error(404, 'feature_unavailable', 'Conversation storage is not available.');
        }
        if (strtoupper($method) !== 'GET') {
            return $this->error(405, 'method_not_allowed', 'Only GET requests are accepted.', ['Allow' => 'GET']);
        }
        $userId = $this->userId();
        if (is_array($userId)) {
            return $userId;
        }
        if (!$this->onlyQueryFields($query, ['conversation_id', 'cursor', 'limit'])) {
            return $this->error(422, 'unexpected_fields', 'Unexpected query parameters were provided.');
        }
        $conversationId = jarvis_positive_integer($query['conversation_id'] ?? null);
        $hasCursor = array_key_exists('cursor', $query) && $query['cursor'] !== '';
        $beforeId = $hasCursor ? jarvis_positive_integer($query['cursor']) : null;
        $limit = isset($query['limit']) ? jarvis_positive_integer($query['limit']) : 50;
        if ($conversationId === null || ($hasCursor && $beforeId === null)) {
            return $this->error(422, 'invalid_request', 'The conversation identifier or cursor is invalid.');
        }
        if ($limit === null || $limit > 100) {
            return $this->error(422, 'invalid_limit', 'The page limit must be between 1 and 100.');
        }
        try {
            return $this->success($this->store->loadMessages($userId, $conversationId, $beforeId, $limit));
        } catch (JarvisConversationException $exception) {
            return $this->mapConversationError($exception);
        } catch (Throwable $exception) {
            jarvis_log_error(new RuntimeException('Unexpected message API failure.'));
            return $this->error(503, 'service_unavailable', 'Conversation storage is temporarily unavailable.');
        }
    }

    private function userId()
    {
        $user = ($this->currentUser)();
        if (!is_array($user)) {
            return $this->error(401, 'authentication_required', 'Authentication is required.');
        }
        if (($user['role'] ?? null) !== 'user') {
            return $this->error(403, 'forbidden', 'You do not have permission to perform this action.');
        }
        $userId = jarvis_positive_integer($user['id'] ?? null);
        return $userId ?? $this->error(401, 'authentication_required', 'Authentication is required.');
    }

    private function jsonObject(?string $rawBody): array
    {
        if ($rawBody === null || strlen($rawBody) > 8192) {
            return ['error' => $this->error($rawBody !== null ? 413 : 400, 'invalid_request', 'The request body is invalid or too large.')];
        }
        try {
            $decoded = json_decode($rawBody, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return ['error' => $this->error(400, 'invalid_json', 'The request body contains invalid JSON.')];
        }
        if (!$decoded instanceof stdClass) {
            return ['error' => $this->error(400, 'invalid_json', 'The request body must contain a JSON object.')];
        }
        return ['data' => get_object_vars($decoded)];
    }

    private function exactFields(array $input, array $fields): bool
    {
        $actual = array_keys($input);
        sort($actual);
        sort($fields);
        return $actual === $fields;
    }

    private function onlyQueryFields(array $query, array $fields): bool
    {
        return array_diff(array_keys($query), $fields) === [];
    }

    private function mapConversationError(JarvisConversationException $exception): array
    {
        if ($exception->errorType() === 'not_found') {
            return $this->error(404, 'conversation_not_found', 'Conversation not found.');
        }
        if (in_array($exception->errorType(), ['invalid_title', 'invalid_cursor'], true)) {
            return $this->error(422, $exception->errorType(), $exception->getMessage());
        }
        return $this->error(503, 'service_unavailable', 'Conversation storage is temporarily unavailable.');
    }

    private function success(array $data, int $status = 200): array
    {
        return ['status' => $status, 'headers' => [], 'payload' => ['data' => $data]];
    }

    private function error(int $status, string $code, string $message, array $headers = []): array
    {
        return ['status' => $status, 'headers' => $headers, 'payload' => ['error' => ['code' => $code, 'message' => $message]]];
    }
}

function jarvis_conversation_api(): JarvisConversationApi
{
    return new JarvisConversationApi(
        static fn(): ?array => jarvis_current_user(),
        static fn(?string $token): bool => jarvis_csrf_is_valid($token),
        jarvis_conversation_service(),
        jarvis_config('chat.persistence_enabled') === true
    );
}
