<?php
declare(strict_types=1);

function jarvis_rate_limit_hash(string $scope, string $value): string
{
    return hash('sha256', $scope . ':' . $value, true);
}

function jarvis_client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return is_string($ip) && $ip !== '' ? $ip : 'unknown';
}

function jarvis_rate_limit_exceeded(
    string $scope,
    string $email,
    int $emailLimit,
    int $ipLimit,
    int $windowSeconds,
    bool $failuresOnly = true
): bool {
    $cutoff = gmdate('Y-m-d H:i:s', time() - $windowSeconds);
    $sql = 'SELECT
                SUM(CASE WHEN email_hash = :email_hash THEN 1 ELSE 0 END) AS email_attempts,
                SUM(CASE WHEN ip_hash = :ip_hash THEN 1 ELSE 0 END) AS ip_attempts
            FROM login_attempts
            WHERE attempted_at >= :cutoff';
    if ($failuresOnly) {
        $sql .= ' AND succeeded = 0';
    }

    $statement = jarvis_db()->prepare($sql);
    $statement->bindValue(':email_hash', jarvis_rate_limit_hash($scope . ':email', $email), PDO::PARAM_LOB);
    $statement->bindValue(':ip_hash', jarvis_rate_limit_hash($scope . ':ip', jarvis_client_ip()), PDO::PARAM_LOB);
    $statement->bindValue(':cutoff', $cutoff);
    $statement->execute();
    $attempts = $statement->fetch() ?: [];

    return (int) ($attempts['email_attempts'] ?? 0) >= $emailLimit
        || (int) ($attempts['ip_attempts'] ?? 0) >= $ipLimit;
}

function jarvis_record_rate_limit_attempt(string $scope, string $email, bool $succeeded): void
{
    $statement = jarvis_db()->prepare(
        'INSERT INTO login_attempts (email_hash, ip_hash, succeeded, attempted_at)
         VALUES (:email_hash, :ip_hash, :succeeded, UTC_TIMESTAMP())'
    );
    $statement->bindValue(':email_hash', jarvis_rate_limit_hash($scope . ':email', $email), PDO::PARAM_LOB);
    $statement->bindValue(':ip_hash', jarvis_rate_limit_hash($scope . ':ip', jarvis_client_ip()), PDO::PARAM_LOB);
    $statement->bindValue(':succeeded', $succeeded ? 1 : 0, PDO::PARAM_INT);
    $statement->execute();
}
