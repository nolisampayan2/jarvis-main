<?php
declare(strict_types=1);

final class JarvisChatApi
{
    /** @var callable */
    private $currentUser;
    /** @var callable */
    private $csrfValidator;
    /** @var callable */
    private $rateLimitAdmitter;
    /** @var callable */
    private $replyGenerator;
    private ?JarvisConversationStore $conversationStore;
    private bool $persistenceEnabled;

    public function __construct(callable $currentUser, callable $csrfValidator, callable $rateLimitAdmitter, callable $replyGenerator, ?JarvisConversationStore $conversationStore = null, bool $persistenceEnabled = false)
    {
        $this->currentUser = $currentUser;
        $this->csrfValidator = $csrfValidator;
        $this->rateLimitAdmitter = $rateLimitAdmitter;
        $this->replyGenerator = $replyGenerator;
        $this->conversationStore = $conversationStore;
        $this->persistenceEnabled = $persistenceEnabled;
    }

    public function handle(string $method, string $contentType, ?string $csrfToken, ?string $rawBody, string $ipAddress): array
    {
        if (strtoupper($method) !== 'POST') {
            return $this->error(405, 'method_not_allowed', 'Only POST requests are accepted.', ['Allow' => 'POST']);
        }

        $user = ($this->currentUser)();
        if (!is_array($user)) {
            return $this->error(401, 'authentication_required', 'Authentication is required.');
        }
        if (($user['role'] ?? null) !== 'user') {
            return $this->error(403, 'forbidden', 'You do not have permission to perform this action.');
        }
        $userId = jarvis_positive_integer($user['id'] ?? null);
        if ($userId === null) {
            return $this->error(401, 'authentication_required', 'Authentication is required.');
        }

        if (!(($this->csrfValidator)($csrfToken))) {
            return $this->error(419, 'csrf_failed', 'The security token is invalid or expired.');
        }

        $mediaType = strtolower(trim(explode(';', $contentType)[0]));
        if ($mediaType !== 'application/json') {
            return $this->error(415, 'unsupported_media_type', 'Content-Type must be application/json.');
        }
        if ($rawBody === null) {
            return $this->error(400, 'invalid_request', 'Unable to read the request body.');
        }
        if (strlen($rawBody) > 16384) {
            return $this->error(413, 'request_too_large', 'The request body is too large.');
        }

        try {
            $decoded = json_decode($rawBody, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return $this->error(400, 'invalid_json', 'The request body contains invalid JSON.');
        }
        if (!$decoded instanceof stdClass) {
            return $this->error(400, 'invalid_json', 'The request body must contain a JSON object.');
        }
        $input = get_object_vars($decoded);
        $fields = array_keys($input);
        sort($fields);
        $acceptedFields = $this->persistenceEnabled ? [['message'], ['conversation_id', 'message']] : [['message']];
        if (!in_array($fields, $acceptedFields, true)) {
            return $this->error(422, 'unexpected_fields', $this->persistenceEnabled
                ? 'Only message and optional conversation_id fields are accepted.'
                : 'Only the message field is accepted.');
        }
        if (!is_string($input['message']) || !mb_check_encoding($input['message'], 'UTF-8')) {
            return $this->error(422, 'invalid_message', 'The message must be valid UTF-8 text.');
        }
        $message = trim($input['message']);
        if ($message === '' || mb_strlen($message, 'UTF-8') > 1200) {
            return $this->error(422, 'invalid_message', 'The message must contain between 1 and 1,200 characters.');
        }

        $conversationId = null;
        if (array_key_exists('conversation_id', $input)) {
            $conversationId = jarvis_positive_integer($input['conversation_id']);
            if ($conversationId === null) {
                return $this->error(422, 'invalid_conversation', 'A valid conversation identifier is required.');
            }
        }

        try {
            if ($this->persistenceEnabled) {
                if (!$this->conversationStore instanceof JarvisConversationStore) {
                    throw new RuntimeException('Conversation persistence is unavailable.');
                }
                if ($conversationId !== null) {
                    // Verify ownership before consuming quota or contacting the provider.
                    $this->conversationStore->assertOwnedActive($userId, $conversationId);
                }
            }
            $admission = ($this->rateLimitAdmitter)($userId, $ipAddress);
            if (!$admission instanceof JarvisAiRateLimitResult) {
                throw new RuntimeException('Invalid rate-limit result.');
            }
            if (!$admission->allowed) {
                return $this->error(429, 'rate_limit_exceeded', 'Too many AI requests. Please try again later.', [
                    'Retry-After' => (string) $admission->retryAfter,
                ]);
            }

            $assistant = ($this->replyGenerator)($message);
            if (!is_array($assistant)
                || ($assistant['role'] ?? null) !== 'assistant'
                || !is_string($assistant['content'] ?? null)
                || trim($assistant['content']) === '') {
                throw new JarvisGroqException('invalid_response', 'The AI provider returned an unexpected response.');
            }

            $data = ['message' => ['role' => 'assistant', 'content' => trim($assistant['content'])]];
            if (isset($assistant['usage'])
                && is_array($assistant['usage'])
                && isset($assistant['usage']['input_tokens'], $assistant['usage']['output_tokens'])
                && is_int($assistant['usage']['input_tokens'])
                && is_int($assistant['usage']['output_tokens'])
                && $assistant['usage']['input_tokens'] >= 0
                && $assistant['usage']['output_tokens'] >= 0) {
                $data['usage'] = $assistant['usage'];
            }
            if ($this->persistenceEnabled) {
                try {
                    $saved = $this->conversationStore->persistSuccessfulTurn($userId, $conversationId, $message, $assistant);
                } catch (JarvisConversationException $exception) {
                    throw $exception;
                } catch (Throwable $exception) {
                    jarvis_log_error(new RuntimeException('Conversation persistence transaction failed.'));
                    throw new JarvisConversationException('persistence_failed', 'The response could not be saved.');
                }
                $savedConversationId = $saved['conversation_id'] ?? null;
                if (!is_int($savedConversationId) || $savedConversationId <= 0) {
                    jarvis_log_error(new RuntimeException('Conversation persistence returned an invalid identifier.'));
                    throw new JarvisConversationException('persistence_failed', 'The response could not be saved.');
                }
                $data['conversation_id'] = $savedConversationId;
            }
            return ['status' => 200, 'headers' => [], 'payload' => ['data' => $data]];
        } catch (JarvisConversationException $exception) {
            if ($exception->errorType() === 'not_found') {
                return $this->error(404, 'conversation_not_found', 'Conversation not found.');
            }
            jarvis_log_error(new RuntimeException('Conversation persistence failure.'));
            return $this->error(503, 'persistence_unavailable', 'The response could not be saved. Please try again.');
        } catch (JarvisGroqException $exception) {
            return $this->mapGroqError($exception);
        } catch (Throwable $exception) {
            jarvis_log_error(new RuntimeException('Unexpected AI chat service failure.'));
            return $this->error(503, 'service_unavailable', 'The AI service is temporarily unavailable.');
        }
    }

    private function mapGroqError(JarvisGroqException $exception): array
    {
        switch ($exception->errorType()) {
            case 'rate_limited':
                return $this->error(429, 'provider_rate_limited', 'The AI service is busy. Please try again later.');
            case 'timeout':
                return $this->error(504, 'provider_timeout', 'The AI service did not respond in time.');
            case 'configuration_error':
            case 'network_error':
            case 'provider_unavailable':
            case 'provider_request_rejected':
            case 'provider_error':
            case 'invalid_response':
            case 'empty_response':
            case 'response_too_large':
            case 'request_encoding_error':
                return $this->error(503, 'provider_unavailable', 'The AI service is temporarily unavailable.');
            default:
                return $this->error(503, 'provider_unavailable', 'The AI service is temporarily unavailable.');
        }
    }

    private function error(int $status, string $code, string $message, array $headers = []): array
    {
        return [
            'status' => $status,
            'headers' => $headers,
            'payload' => ['error' => ['code' => $code, 'message' => $message]],
        ];
    }
}

function jarvis_chat_api(): JarvisChatApi
{
    return new JarvisChatApi(
        static fn(): ?array => jarvis_current_user(),
        static fn(?string $token): bool => jarvis_csrf_is_valid($token),
        static fn(int $userId, string $ipAddress): JarvisAiRateLimitResult => jarvis_ai_rate_limiter()->admit($userId, $ipAddress),
        static fn(string $message): array => jarvis_ai_service()->reply($message),
        jarvis_config('chat.persistence_enabled') === true ? jarvis_conversation_service() : null,
        jarvis_config('chat.persistence_enabled') === true
    );
}
