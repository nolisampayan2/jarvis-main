<?php
declare(strict_types=1);

function jarvis_generate_recovery_code(): string
{
    return implode('-', str_split(strtoupper(bin2hex(random_bytes(16))), 4));
}

function jarvis_recovery_code_hash(string $code): ?string
{
    if (strlen($code) > 128) {
        return null;
    }
    $normalized = strtoupper(str_replace(['-', ' ', "\t", "\r", "\n"], '', $code));
    return preg_match('/\A[0-9A-F]{32}\z/', $normalized) === 1
        ? hash('sha256', $normalized, true)
        : null;
}

function jarvis_recovery_attempt(string $scope, string $email, callable $operation): array
{
    if (jarvis_rate_limit_exceeded($scope, $email, 5, 20, 900)) {
        return ['error' => 'Too many attempts. Please wait 15 minutes and try again.'];
    }

    return jarvis_db_transaction(static function (PDO $database) use ($scope, $email, $operation): array {
        $result = $operation($database);
        jarvis_record_rate_limit_attempt($scope, $email, isset($result['code']));
        return $result;
    });
}

function jarvis_reset_user_password(string $email, string $code, string $password, string $confirmation): array
{
    $email = jarvis_normalize_email($email);
    return jarvis_recovery_attempt('recovery-reset', $email, static function (PDO $database) use ($email, $code, $password, $confirmation): array {
        if (!jarvis_valid_password($password) || $password !== $confirmation) {
            return ['error' => 'Enter matching passwords of at least 12 characters and at most 4096 bytes.'];
        }

        $statement = $database->prepare(
            "SELECT id, password_hash, recovery_code_hash FROM users
             WHERE email_normalized = :email AND role = 'user' AND status = 'active' FOR UPDATE"
        );
        $statement->execute(['email' => jarvis_valid_email($email) ? $email : '']);
        $user = $statement->fetch();
        $submittedHash = jarvis_recovery_code_hash($code);
        $storedHash = $user['recovery_code_hash'] ?? null;
        if ($submittedHash === null || !is_string($storedHash) || !hash_equals($storedHash, $submittedHash)) {
            return ['error' => 'Invalid email or recovery code.'];
        }
        if (password_verify($password, $user['password_hash'])) {
            return ['error' => 'Choose a new password different from your current password.'];
        }

        $newCode = jarvis_generate_recovery_code();
        $update = $database->prepare(
            'UPDATE users SET password_hash = :password_hash, recovery_code_hash = :recovery_hash,
             password_changed_at = UTC_TIMESTAMP(), session_version = session_version + 1 WHERE id = :id'
        );
        $update->execute([
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'recovery_hash' => jarvis_recovery_code_hash($newCode),
            'id' => $user['id'],
        ]);
        return ['code' => $newCode];
    });
}

function jarvis_rotate_user_recovery_code(array $user, string $password): array
{
    return jarvis_recovery_attempt('recovery-rotate', jarvis_normalize_email($user['email']), static function (PDO $database) use ($user, $password): array {
        $statement = $database->prepare(
            "SELECT password_hash FROM users WHERE id = :id AND session_version = :version
             AND role = 'user' AND status = 'active' FOR UPDATE"
        );
        $statement->execute(['id' => $user['id'], 'version' => $user['session_version']]);
        $hash = $statement->fetchColumn();
        if (!is_string($hash) || strlen($password) > 4096 || !password_verify($password, $hash)) {
            return ['error' => 'Could not verify your current password. Please try again.'];
        }

        $code = jarvis_generate_recovery_code();
        $update = $database->prepare('UPDATE users SET recovery_code_hash = :hash WHERE id = :id');
        $update->execute(['hash' => jarvis_recovery_code_hash($code), 'id' => $user['id']]);
        return ['code' => $code];
    });
}
