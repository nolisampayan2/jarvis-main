<?php
declare(strict_types=1);

final class JarvisAiRateLimitResult
{
    public bool $allowed;
    public int $retryAfter;

    public function __construct(bool $allowed, int $retryAfter = 0)
    {
        $this->allowed = $allowed;
        $this->retryAfter = max(0, min($retryAfter, 86400));
    }
}

final class JarvisRollingRateLimitPolicy
{
    public const USER_MINUTE_LIMIT = 6;
    public const USER_DAY_LIMIT = 100;
    public const IP_MINUTE_LIMIT = 30;
    public const IP_DAY_LIMIT = 500;
    public const MINUTE_SECONDS = 60;
    public const DAY_SECONDS = 86400;

    public static function evaluate(array $userEvents, array $ipEvents, float $now): JarvisAiRateLimitResult
    {
        $retryAfter = 0;
        $retryAfter = max($retryAfter, self::windowRetry($userEvents, $now, self::MINUTE_SECONDS, self::USER_MINUTE_LIMIT));
        $retryAfter = max($retryAfter, self::windowRetry($userEvents, $now, self::DAY_SECONDS, self::USER_DAY_LIMIT));
        $retryAfter = max($retryAfter, self::windowRetry($ipEvents, $now, self::MINUTE_SECONDS, self::IP_MINUTE_LIMIT));
        $retryAfter = max($retryAfter, self::windowRetry($ipEvents, $now, self::DAY_SECONDS, self::IP_DAY_LIMIT));

        return $retryAfter > 0
            ? new JarvisAiRateLimitResult(false, $retryAfter)
            : new JarvisAiRateLimitResult(true);
    }

    private static function windowRetry(array $events, float $now, int $windowSeconds, int $limit): int
    {
        $cutoff = $now - $windowSeconds;
        $inside = [];
        foreach ($events as $event) {
            if (!is_float($event) && !is_int($event)) {
                throw new InvalidArgumentException('Rate-limit event timestamps must be numeric.');
            }
            $timestamp = (float) $event;
            if ($timestamp > $cutoff && $timestamp <= $now) {
                $inside[] = $timestamp;
            }
        }
        sort($inside, SORT_NUMERIC);
        $count = count($inside);
        if ($count < $limit) {
            return 0;
        }

        $releaseIndex = $count - $limit;
        return max(1, min(86400, (int) ceil(($inside[$releaseIndex] + $windowSeconds) - $now)));
    }
}

final class JarvisAiRateLimiter
{
    private PDO $database;

    public function __construct(PDO $database)
    {
        $this->database = $database;
    }

    public function admit(int $userId, string $ipAddress, ?float $now = null): JarvisAiRateLimitResult
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('A valid user is required for rate limiting.');
        }
        if ($ipAddress === '' || strlen($ipAddress) > 45) {
            throw new InvalidArgumentException('A valid client address is required for rate limiting.');
        }

        $now = $now ?? microtime(true);
        $userHash = hash('sha256', 'ai:user:' . $userId, true);
        $ipHash = hash('sha256', 'ai:ip:' . $ipAddress, true);
        $nowSql = self::formatTimestamp($now);
        $dayCutoffSql = self::formatTimestamp($now - JarvisRollingRateLimitPolicy::DAY_SECONDS);

        $this->database->beginTransaction();
        try {
            $this->lockSubject('ip', $ipHash, $nowSql);
            $this->lockSubject('user', $userHash, $nowSql);

            $userEvents = $this->loadEvents('user_hash', $userHash, $dayCutoffSql);
            $ipEvents = $this->loadEvents('ip_hash', $ipHash, $dayCutoffSql);
            $result = JarvisRollingRateLimitPolicy::evaluate($userEvents, $ipEvents, $now);
            if (!$result->allowed) {
                $this->database->rollBack();
                return $result;
            }

            $insert = $this->database->prepare(
                'INSERT INTO ai_rate_limit_events (user_hash, ip_hash, admitted_at)
                 VALUES (:user_hash, :ip_hash, :admitted_at)'
            );
            $insert->bindValue(':user_hash', $userHash, PDO::PARAM_LOB);
            $insert->bindValue(':ip_hash', $ipHash, PDO::PARAM_LOB);
            $insert->bindValue(':admitted_at', $nowSql);
            $insert->execute();
            $this->database->commit();
        } catch (Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }

        $this->cleanupExpiredEvents();
        return new JarvisAiRateLimitResult(true);
    }

    private function lockSubject(string $subjectType, string $subjectHash, string $nowSql): void
    {
        $lock = $this->database->prepare(
            'INSERT INTO ai_rate_limit_subjects (subject_type, subject_hash, last_seen_at)
             VALUES (:subject_type, :subject_hash, :last_seen_at)
             ON DUPLICATE KEY UPDATE last_seen_at = GREATEST(last_seen_at, VALUES(last_seen_at))'
        );
        $lock->bindValue(':subject_type', $subjectType);
        $lock->bindValue(':subject_hash', $subjectHash, PDO::PARAM_LOB);
        $lock->bindValue(':last_seen_at', $nowSql);
        $lock->execute();
    }

    private function loadEvents(string $hashColumn, string $subjectHash, string $dayCutoffSql): array
    {
        if (!in_array($hashColumn, ['user_hash', 'ip_hash'], true)) {
            throw new InvalidArgumentException('Unsupported rate-limit subject.');
        }
        $statement = $this->database->prepare(
            'SELECT admitted_at FROM ai_rate_limit_events
             WHERE ' . $hashColumn . ' = :subject_hash AND admitted_at > :day_cutoff
             ORDER BY admitted_at ASC'
        );
        $statement->bindValue(':subject_hash', $subjectHash, PDO::PARAM_LOB);
        $statement->bindValue(':day_cutoff', $dayCutoffSql);
        $statement->execute();

        $events = [];
        while (($value = $statement->fetchColumn()) !== false) {
            $events[] = self::parseTimestamp((string) $value);
        }
        return $events;
    }

    private function cleanupExpiredEvents(): void
    {
        try {
            if (random_int(1, 100) === 1) {
                $this->database->exec(
                    'DELETE FROM ai_rate_limit_events
                     WHERE admitted_at <= UTC_TIMESTAMP(6) - INTERVAL 24 HOUR
                     LIMIT 500'
                );
            }
        } catch (Throwable $exception) {
            // Cleanup is best-effort and must not change an admitted request.
        }
    }

    private static function formatTimestamp(float $timestamp): string
    {
        $seconds = (int) floor($timestamp);
        $microseconds = (int) floor(($timestamp - $seconds) * 1000000);
        return gmdate('Y-m-d H:i:s', $seconds) . '.' . str_pad((string) $microseconds, 6, '0', STR_PAD_LEFT);
    }

    private static function parseTimestamp(string $timestamp): float
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $timestamp, new DateTimeZone('UTC'));
        if (!$date instanceof DateTimeImmutable) {
            throw new RuntimeException('Unable to parse an AI rate-limit timestamp.');
        }
        return (float) $date->format('U.u');
    }
}

function jarvis_ai_rate_limiter(): JarvisAiRateLimiter
{
    return new JarvisAiRateLimiter(jarvis_db());
}
