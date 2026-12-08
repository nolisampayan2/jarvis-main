<?php
declare(strict_types=1);

final class JarvisConversationException extends RuntimeException
{
    private string $errorType;

    public function __construct(string $errorType, string $message)
    {
        parent::__construct($message);
        $this->errorType = $errorType;
    }

    public function errorType(): string
    {
        return $this->errorType;
    }
}

interface JarvisConversationStore
{
    public function create(int $userId, string $title): array;
    public function assertOwnedActive(int $userId, int $conversationId): array;
    public function listOwned(int $userId, ?string $cursor = null, int $limit = 20): array;
    public function loadMessages(int $userId, int $conversationId, ?int $beforeId = null, int $limit = 50): array;
    public function rename(int $userId, int $conversationId, string $title): array;
    public function hardDelete(int $userId, int $conversationId): void;
    public function persistSuccessfulTurn(int $userId, ?int $conversationId, string $userMessage, array $assistant): array;
}

final class JarvisConversationService implements JarvisConversationStore
{
    private const STATUS_ACTIVE = 'active';
    private const ROLES = ['user', 'assistant'];
    private PDO $database;

    public function __construct(PDO $database)
    {
        $this->database = $database;
    }

    public static function normalizeTitle(string $title, int $maximum = 100): string
    {
        if (!mb_check_encoding($title, 'UTF-8')) {
            throw new JarvisConversationException('invalid_title', 'The title must be valid UTF-8 text.');
        }
        $normalized = preg_replace('/\s+/u', ' ', trim($title));
        if (!is_string($normalized) || $normalized === '') {
            throw new JarvisConversationException('invalid_title', 'The title must not be empty.');
        }
        return mb_substr($normalized, 0, $maximum, 'UTF-8');
    }

    public static function formatUtcTimestamp(?string $timestamp): ?string
    {
        if ($timestamp === null) {
            return null;
        }

        $utc = new DateTimeZone('UTC');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $timestamp, $utc);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d H:i:s') !== $timestamp
        ) {
            throw new JarvisConversationException('invalid_record', 'A stored conversation timestamp is invalid.');
        }

        return $date->format('Y-m-d\TH:i:s\Z');
    }

    public static function normalizeConversationResponse(array $row): array
    {
        $id = jarvis_positive_integer($row['id'] ?? null);
        $title = $row['title'] ?? null;
        $status = $row['status'] ?? null;
        $createdAt = $row['created_at'] ?? null;
        $updatedAt = $row['updated_at'] ?? null;
        $lastMessageAt = $row['last_message_at'] ?? null;

        if (
            $id === null
            || !is_string($title)
            || !mb_check_encoding($title, 'UTF-8')
            || $status !== self::STATUS_ACTIVE
            || !is_string($createdAt)
            || !is_string($updatedAt)
            || ($lastMessageAt !== null && !is_string($lastMessageAt))
        ) {
            throw new JarvisConversationException('invalid_record', 'A stored conversation record is invalid.');
        }

        return [
            'id' => $id,
            'title' => $title,
            'status' => $status,
            'last_message_at' => self::formatUtcTimestamp($lastMessageAt),
            'created_at' => self::formatUtcTimestamp($createdAt),
            'updated_at' => self::formatUtcTimestamp($updatedAt),
        ];
    }

    public static function normalizeMessageResponse(array $row): array
    {
        $id = jarvis_positive_integer($row['id'] ?? null);
        $role = $row['role'] ?? null;
        $content = $row['content'] ?? null;
        $model = $row['model'] ?? null;
        $createdAt = $row['created_at'] ?? null;
        $inputTokens = self::storedTokenCount($row['input_tokens'] ?? null);
        $outputTokens = self::storedTokenCount($row['output_tokens'] ?? null);

        if (
            $id === null
            || !is_string($role)
            || !in_array($role, self::ROLES, true)
            || !is_string($content)
            || !mb_check_encoding($content, 'UTF-8')
            || ($model !== null && !is_string($model))
            || !is_string($createdAt)
        ) {
            throw new JarvisConversationException('invalid_record', 'A stored message record is invalid.');
        }

        return [
            'id' => $id,
            'role' => $role,
            'content' => $content,
            'model' => $model,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'created_at' => self::formatUtcTimestamp($createdAt),
        ];
    }

    public function create(int $userId, string $title): array
    {
        $title = self::normalizeTitle($title);
        $statement = $this->database->prepare(
            'INSERT INTO conversations (user_id, title, status, last_message_at)
             VALUES (:user_id, :title, :status, NULL)'
        );
        $statement->execute(['user_id' => $userId, 'title' => $title, 'status' => self::STATUS_ACTIVE]);
        return ['id' => (int) $this->database->lastInsertId(), 'title' => $title, 'status' => self::STATUS_ACTIVE];
    }

    public function assertOwnedActive(int $userId, int $conversationId): array
    {
        $statement = $this->database->prepare(
            'SELECT id, title, status, last_message_at, created_at, updated_at
             FROM conversations
             WHERE id = :id AND user_id = :user_id AND status = :status AND deleted_at IS NULL
             LIMIT 1'
        );
        $statement->execute(['id' => $conversationId, 'user_id' => $userId, 'status' => self::STATUS_ACTIVE]);
        $conversation = $statement->fetch();
        if (!is_array($conversation)) {
            throw new JarvisConversationException('not_found', 'Conversation not found.');
        }
        return self::normalizeConversationResponse($conversation);
    }

    public function listOwned(int $userId, ?string $cursor = null, int $limit = 20): array
    {
        $limit = max(1, min($limit, 50));
        $cursorData = $cursor === null ? null : $this->decodeConversationCursor($cursor);
        $sql = 'SELECT id, title, status, last_message_at, created_at, updated_at
                FROM conversations
                WHERE user_id = :user_id AND status = :status AND deleted_at IS NULL';
        $parameters = ['user_id' => $userId, 'status' => self::STATUS_ACTIVE];
        if ($cursorData !== null) {
            $sql .= ' AND (COALESCE(last_message_at, created_at) < :cursor_time_before
                      OR (COALESCE(last_message_at, created_at) = :cursor_time_equal AND id < :cursor_id))';
            $parameters['cursor_time_before'] = $cursorData['time'];
            $parameters['cursor_time_equal'] = $cursorData['time'];
            $parameters['cursor_id'] = $cursorData['id'];
        }
        $sql .= ' ORDER BY COALESCE(last_message_at, created_at) DESC, id DESC LIMIT :limit';
        $statement = $this->database->prepare($sql);
        foreach ($parameters as $name => $value) {
            $statement->bindValue(':' . $name, $value, $name === 'cursor_id' || $name === 'user_id' ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', $limit + 1, PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll();
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }
        $last = $rows === [] ? null : $rows[count($rows) - 1];
        $nextCursor = $hasMore && $last !== null
            ? $this->encodeCursor((string) ($last['last_message_at'] ?? $last['created_at']), (int) $last['id'])
            : null;
        $rows = array_map([self::class, 'normalizeConversationResponse'], $rows);
        return [
            'conversations' => $rows,
            'next_cursor' => $nextCursor,
        ];
    }

    public function loadMessages(int $userId, int $conversationId, ?int $beforeId = null, int $limit = 50): array
    {
        $this->assertOwnedActive($userId, $conversationId);
        $limit = max(1, min($limit, 100));
        $sql = 'SELECT id, role, content, model, input_tokens, output_tokens, created_at
                FROM messages WHERE conversation_id = :conversation_id';
        if ($beforeId !== null) {
            $sql .= ' AND id < :before_id';
        }
        $sql .= ' ORDER BY id DESC LIMIT :limit';
        $statement = $this->database->prepare($sql);
        $statement->bindValue(':conversation_id', $conversationId, PDO::PARAM_INT);
        if ($beforeId !== null) {
            $statement->bindValue(':before_id', $beforeId, PDO::PARAM_INT);
        }
        $statement->bindValue(':limit', $limit + 1, PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll();
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }
        $nextCursor = $hasMore && $rows !== [] ? (int) $rows[count($rows) - 1]['id'] : null;
        $rows = array_reverse($rows);
        $rows = array_map([self::class, 'normalizeMessageResponse'], $rows);
        return ['messages' => $rows, 'next_cursor' => $nextCursor];
    }

    public function rename(int $userId, int $conversationId, string $title): array
    {
        $title = self::normalizeTitle($title);
        $statement = $this->database->prepare(
            'UPDATE conversations SET title = :title
             WHERE id = :id AND user_id = :user_id AND status = :status AND deleted_at IS NULL'
        );
        $statement->execute(['title' => $title, 'id' => $conversationId, 'user_id' => $userId, 'status' => self::STATUS_ACTIVE]);
        if ($statement->rowCount() === 0) {
            // MySQL may report zero for a no-op update, so recheck ownership.
            $this->assertOwnedActive($userId, $conversationId);
        }
        return ['id' => $conversationId, 'title' => $title];
    }

    public function hardDelete(int $userId, int $conversationId): void
    {
        $statement = $this->database->prepare(
            'DELETE FROM conversations
             WHERE id = :id AND user_id = :user_id AND status = :status AND deleted_at IS NULL'
        );
        $statement->execute(['id' => $conversationId, 'user_id' => $userId, 'status' => self::STATUS_ACTIVE]);
        if ($statement->rowCount() !== 1) {
            throw new JarvisConversationException('not_found', 'Conversation not found.');
        }
    }

    public function persistSuccessfulTurn(int $userId, ?int $conversationId, string $userMessage, array $assistant): array
    {
        $assistantContent = $assistant['content'] ?? null;
        if (!is_string($assistantContent) || trim($assistantContent) === '' || !mb_check_encoding($assistantContent, 'UTF-8')) {
            throw new JarvisConversationException('invalid_assistant', 'The assistant response cannot be persisted.');
        }
        $model = isset($assistant['model']) && is_string($assistant['model']) ? $assistant['model'] : null;
        $usage = isset($assistant['usage']) && is_array($assistant['usage']) ? $assistant['usage'] : [];

        $this->database->beginTransaction();
        try {
            if ($conversationId === null) {
                $created = $this->create($userId, self::normalizeTitle($userMessage));
                $conversationId = $created['id'];
            } else {
                $lock = $this->database->prepare(
                    'SELECT id FROM conversations
                     WHERE id = :id AND user_id = :user_id AND status = :status AND deleted_at IS NULL
                     FOR UPDATE'
                );
                $lock->execute(['id' => $conversationId, 'user_id' => $userId, 'status' => self::STATUS_ACTIVE]);
                if ($lock->fetchColumn() === false) {
                    throw new JarvisConversationException('not_found', 'Conversation not found.');
                }
            }

            $insert = $this->database->prepare(
                'INSERT INTO messages
                 (conversation_id, role, content, model, input_tokens, output_tokens, metadata)
                 VALUES (:conversation_id, :role, :content, :model, :input_tokens, :output_tokens, NULL)'
            );
            $this->insertMessage($insert, $conversationId, 'user', $userMessage, null, null, null);
            $userMessageId = (int) $this->database->lastInsertId();
            $this->insertMessage(
                $insert,
                $conversationId,
                'assistant',
                trim($assistantContent),
                $model,
                $this->nonnegativeIntOrNull($usage['input_tokens'] ?? null),
                $this->nonnegativeIntOrNull($usage['output_tokens'] ?? null)
            );
            $assistantMessageId = (int) $this->database->lastInsertId();

            $update = $this->database->prepare(
                'UPDATE conversations SET last_message_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND user_id = :user_id AND status = :status AND deleted_at IS NULL'
            );
            $update->execute(['id' => $conversationId, 'user_id' => $userId, 'status' => self::STATUS_ACTIVE]);
            $this->database->commit();
            return ['conversation_id' => $conversationId, 'user_message_id' => $userMessageId, 'assistant_message_id' => $assistantMessageId];
        } catch (Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    private function insertMessage(PDOStatement $statement, int $conversationId, string $role, string $content, ?string $model, ?int $inputTokens, ?int $outputTokens): void
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new LogicException('Unsupported persisted message role.');
        }
        $statement->execute([
            'conversation_id' => $conversationId, 'role' => $role, 'content' => $content,
            'model' => $model, 'input_tokens' => $inputTokens, 'output_tokens' => $outputTokens,
        ]);
    }

    private function nonnegativeIntOrNull($value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private static function storedTokenCount($value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^(0|[1-9]\d*)$/', $value)) {
            $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($integer !== false) {
                return $integer;
            }
        }
        throw new JarvisConversationException('invalid_record', 'A stored message token count is invalid.');
    }

    private function encodeCursor(string $time, int $id): string
    {
        return rtrim(strtr(base64_encode($time . '|' . $id), '+/', '-_'), '=');
    }

    private function decodeConversationCursor(string $cursor): array
    {
        if ($cursor === '' || strlen($cursor) > 128 || !preg_match('/^[A-Za-z0-9_-]+$/', $cursor)) {
            throw new JarvisConversationException('invalid_cursor', 'The pagination cursor is invalid.');
        }
        $padding = (4 - strlen($cursor) % 4) % 4;
        $decoded = base64_decode(strtr($cursor . str_repeat('=', $padding), '-_', '+/'), true);
        if (!is_string($decoded) || !preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|(\d+)$/', $decoded, $matches)) {
            throw new JarvisConversationException('invalid_cursor', 'The pagination cursor is invalid.');
        }
        $id = jarvis_positive_integer($matches[2]);
        if ($id === null) {
            throw new JarvisConversationException('invalid_cursor', 'The pagination cursor is invalid.');
        }
        return ['time' => $matches[1], 'id' => $id];
    }
}

function jarvis_conversation_service(): JarvisConversationService
{
    return new JarvisConversationService(jarvis_db());
}
