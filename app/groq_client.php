<?php
declare(strict_types=1);

final class JarvisGroqException extends RuntimeException
{
    private string $errorType;
    private ?int $httpStatus;

    public function __construct(string $errorType, string $message, ?int $httpStatus = null)
    {
        parent::__construct($message);
        $this->errorType = $errorType;
        $this->httpStatus = $httpStatus;
    }

    public function errorType(): string
    {
        return $this->errorType;
    }

    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }
}

final class JarvisGroqClient
{
    private const ENDPOINT = 'https://api.groq.com/openai/v1/chat/completions';
    private const MAX_RESPONSE_BYTES = 2097152;

    private array $config;
    /** @var callable|null */
    private $transport;

    public function __construct(array $config, ?callable $transport = null)
    {
        $this->config = $this->validateConfig($config);
        $this->transport = $transport;
    }

    public function complete(array $messages): array
    {
        $messages = $this->validateMessages($messages);
        $payload = [
            'model' => $this->config['model'],
            'messages' => $messages,
            'max_tokens' => $this->config['max_output_tokens'],
        ];

        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (JsonException $exception) {
            throw new JarvisGroqException('request_encoding_error', 'Unable to encode the AI request.');
        }

        $result = $this->transport === null
            ? $this->curlRequest($body)
            : ($this->transport)(self::ENDPOINT, $body, $this->config, self::MAX_RESPONSE_BYTES);

        return $this->parseTransportResult($result);
    }

    private function validateConfig(array $config): array
    {
        $apiKey = isset($config['api_key']) ? trim((string) $config['api_key']) : '';
        if ($apiKey === '') {
            throw new JarvisGroqException('configuration_error', 'Groq is not configured.');
        }

        $model = isset($config['model']) ? (string) $config['model'] : '';
        if (!preg_match('/^[A-Za-z0-9._\/-]{1,128}$/', $model)) {
            throw new JarvisGroqException('configuration_error', 'The configured Groq model is invalid.');
        }

        $connectTimeout = $this->boundedInteger($config, 'connect_timeout_seconds', 1, 30);
        $timeout = $this->boundedInteger($config, 'timeout_seconds', 1, 120);
        if ($timeout < $connectTimeout) {
            throw new JarvisGroqException('configuration_error', 'The request timeout is invalid.');
        }

        return [
            'api_key' => $apiKey,
            'model' => $model,
            'connect_timeout_seconds' => $connectTimeout,
            'timeout_seconds' => $timeout,
            'max_output_tokens' => $this->boundedInteger($config, 'max_output_tokens', 1, 4096),
        ];
    }

    private function boundedInteger(array $config, string $key, int $minimum, int $maximum): int
    {
        $value = $config[$key] ?? null;
        if (!is_int($value) || $value < $minimum || $value > $maximum) {
            throw new JarvisGroqException('configuration_error', 'Groq configuration is invalid.');
        }
        return $value;
    }

    private function validateMessages(array $messages): array
    {
        if ($messages === [] || count($messages) > 100) {
            throw new InvalidArgumentException('The message list is invalid.');
        }

        $validated = [];
        foreach ($messages as $message) {
            if (!is_array($message) || !isset($message['role'], $message['content'])) {
                throw new InvalidArgumentException('A message has an invalid structure.');
            }
            $role = $message['role'];
            $content = $message['content'];
            if (!is_string($role) || !in_array($role, ['system', 'user', 'assistant'], true)) {
                throw new InvalidArgumentException('A message role is invalid.');
            }
            if (!is_string($content) || trim($content) === '' || strlen($content) > 50000) {
                throw new InvalidArgumentException('A message content value is invalid.');
            }
            $validated[] = ['role' => $role, 'content' => $content];
        }
        return $validated;
    }

    private function curlRequest(string $body): array
    {
        if (!extension_loaded('curl')) {
            throw new JarvisGroqException('configuration_error', 'The cURL extension is unavailable.');
        }

        $handle = curl_init(self::ENDPOINT);
        if ($handle === false) {
            throw new JarvisGroqException('network_error', 'Unable to initialize the AI provider request.');
        }

        $responseBody = '';
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->config['api_key'],
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $this->config['connect_timeout_seconds'],
            CURLOPT_TIMEOUT => $this->config['timeout_seconds'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($unused, string $chunk) use (&$responseBody): int {
                if (strlen($responseBody) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    return 0;
                }
                $responseBody .= $chunk;
                return strlen($chunk);
            },
        ]);

        $success = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $errorNumber = curl_errno($handle);
        curl_close($handle);

        if ($success === false) {
            if (strlen($responseBody) >= self::MAX_RESPONSE_BYTES || $errorNumber === CURLE_WRITE_ERROR) {
                throw new JarvisGroqException('response_too_large', 'The AI provider response was too large.');
            }
            if ($errorNumber === CURLE_OPERATION_TIMEDOUT) {
                throw new JarvisGroqException('timeout', 'The AI provider request timed out.');
            }
            throw new JarvisGroqException('network_error', 'The AI provider is temporarily unreachable.');
        }

        return ['status' => $status, 'body' => $responseBody];
    }

    private function parseTransportResult($result): array
    {
        if (!is_array($result) || !isset($result['status'], $result['body']) || !is_int($result['status']) || !is_string($result['body'])) {
            throw new JarvisGroqException('network_error', 'The AI provider transport returned an invalid result.');
        }
        if (strlen($result['body']) > self::MAX_RESPONSE_BYTES) {
            throw new JarvisGroqException('response_too_large', 'The AI provider response was too large.');
        }
        if ($result['status'] < 200 || $result['status'] >= 300) {
            throw $this->httpException($result['status']);
        }

        try {
            $decoded = json_decode($result['body'], true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new JarvisGroqException('invalid_response', 'The AI provider returned invalid JSON.');
        }

        $message = $decoded['choices'][0]['message'] ?? null;
        if (!is_array($message) || ($message['role'] ?? null) !== 'assistant' || !is_string($message['content'] ?? null)) {
            throw new JarvisGroqException('invalid_response', 'The AI provider returned an unexpected response.');
        }
        $content = trim($message['content']);
        if ($content === '') {
            throw new JarvisGroqException('empty_response', 'The AI provider returned an empty response.');
        }

        $response = [
            'role' => 'assistant',
            'content' => $content,
            'model' => is_string($decoded['model'] ?? null) ? $decoded['model'] : $this->config['model'],
        ];
        $usage = $decoded['usage'] ?? null;
        if (is_array($usage)
            && isset($usage['prompt_tokens'], $usage['completion_tokens'])
            && is_int($usage['prompt_tokens'])
            && is_int($usage['completion_tokens'])
            && $usage['prompt_tokens'] >= 0
            && $usage['completion_tokens'] >= 0) {
            $response['usage'] = [
                'input_tokens' => $usage['prompt_tokens'],
                'output_tokens' => $usage['completion_tokens'],
            ];
        }

        return $response;
    }

    private function httpException(int $status): JarvisGroqException
    {
        if ($status === 429) {
            return new JarvisGroqException('rate_limited', 'The AI provider rate limit was reached.', $status);
        }
        if (in_array($status, [400, 401, 403, 413, 422], true)) {
            return new JarvisGroqException('provider_request_rejected', 'The AI provider rejected the request.', $status);
        }
        if ($status >= 500 && $status <= 599) {
            return new JarvisGroqException('provider_unavailable', 'The AI provider is temporarily unavailable.', $status);
        }
        return new JarvisGroqException('provider_error', 'The AI provider returned an unexpected status.', $status);
    }
}

function jarvis_groq_client(): JarvisGroqClient
{
    return new JarvisGroqClient((array) jarvis_config('groq'));
}
