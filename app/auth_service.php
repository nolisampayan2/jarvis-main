<?php
declare(strict_types=1);

function jarvis_register_user(array $request): array
{
    $input = jarvis_only_fields($request, ['display_name', 'email', 'password', 'password_confirmation']);
    $displayName = jarvis_string($input['display_name'] ?? null, 2, 100);
    $email = is_string($input['email'] ?? null) ? jarvis_normalize_email($input['email']) : '';
    $password = is_string($input['password'] ?? null) ? $input['password'] : '';
    $confirmation = is_string($input['password_confirmation'] ?? null) ? $input['password_confirmation'] : '';
    $errors = [];

    if (jarvis_rate_limit_exceeded('register', $email, 3, 5, 3600, false)) {
        return ['ok' => false, 'errors' => ['form' => 'Too many registration attempts. Please try again later.']];
    }
    if ($displayName === null) {
        $errors['display_name'] = 'Enter a display name between 2 and 100 characters.';
    }
    if (!jarvis_valid_email($email)) {
        $errors['email'] = 'Enter a valid email address.';
    }
    if (!jarvis_valid_password($password)) {
        $errors['password'] = 'Use a password of at least 12 characters.';
    }
    if ($password !== $confirmation) {
        $errors['password_confirmation'] = 'The password confirmation does not match.';
    }

    if ($errors !== []) {
        jarvis_record_rate_limit_attempt('register', $email, false);
        return ['ok' => false, 'errors' => $errors];
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    if (!is_string($passwordHash)) {
        throw new RuntimeException('Unable to secure the password.');
    }

    $recoveryCode = jarvis_generate_recovery_code();
    try {
        jarvis_db_transaction(static function (PDO $database) use ($displayName, $email, $passwordHash, $recoveryCode): void {
            $userStatement = $database->prepare(
                "INSERT INTO users
                    (email, email_normalized, password_hash, recovery_code_hash, display_name, role, status, session_version, created_at, updated_at)
                 VALUES
                    (:email, :email_normalized, :password_hash, :recovery_hash, :display_name, 'user', 'active', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            $userStatement->execute([
                'email' => $email,
                'email_normalized' => $email,
                'password_hash' => $passwordHash,
                'recovery_hash' => jarvis_recovery_code_hash($recoveryCode),
                'display_name' => $displayName,
            ]);

            $preferenceStatement = $database->prepare(
                'INSERT INTO user_preferences (user_id, created_at, updated_at)
                 VALUES (:user_id, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            );
            $preferenceStatement->execute(['user_id' => (int) $database->lastInsertId()]);
            jarvis_record_rate_limit_attempt('register', $email, true);
        });
    } catch (PDOException $exception) {
        jarvis_record_rate_limit_attempt('register', $email, false);
        if ((string) $exception->getCode() === '23000') {
            return ['ok' => false, 'errors' => ['email' => 'An account with this email already exists.']];
        }
        jarvis_log_error($exception);
        return ['ok' => false, 'errors' => ['form' => 'Registration is temporarily unavailable. Please try again later.']];
    }

    return ['ok' => true, 'errors' => [], 'recovery_code' => $recoveryCode];
}

function jarvis_authenticate_user(string $emailInput, string $password): array
{
    $email = jarvis_normalize_email($emailInput);
    if (jarvis_rate_limit_exceeded('login', $email, 5, 20, 900, true)) {
        return ['ok' => false, 'rate_limited' => true, 'user' => null];
    }

    static $dummyHash;
    if ($dummyHash === null) {
        $dummyHash = password_hash('not-a-valid-user-password', PASSWORD_DEFAULT);
    }
    if (!jarvis_valid_email($email) || $password === '' || strlen($password) > 4096) {
        password_verify(substr($password, 0, 4096), (string) $dummyHash);
        jarvis_record_rate_limit_attempt('login', $email, false);
        return ['ok' => false, 'rate_limited' => false, 'user' => null];
    }

    $statement = jarvis_db()->prepare(
        'SELECT id, email, display_name, password_hash, role, status, session_version
         FROM users
         WHERE email_normalized = :email
         LIMIT 1'
    );
    $statement->execute(['email' => $email]);
    $user = $statement->fetch();

    $hash = $user ? (string) $user['password_hash'] : (string) $dummyHash;
    $passwordValid = password_verify($password, $hash);

    if (!$user || !$passwordValid || $user['status'] !== 'active') {
        jarvis_record_rate_limit_attempt('login', $email, false);
        return ['ok' => false, 'rate_limited' => false, 'user' => null];
    }

    if (!in_array($user['role'], ['user', 'admin'], true)) {
        jarvis_record_rate_limit_attempt('login', $email, false);
        return ['ok' => false, 'rate_limited' => false, 'user' => null];
    }

    if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        if (is_string($newHash)) {
            $rehash = jarvis_db()->prepare(
                'UPDATE users SET password_hash = :password_hash, password_changed_at = UTC_TIMESTAMP()
                 WHERE id = :id AND session_version = :session_version'
            );
            $rehash->execute([
                'password_hash' => $newHash,
                'id' => $user['id'],
                'session_version' => $user['session_version'],
            ]);
        }
    }

    $loginUpdate = jarvis_db()->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = :id');
    $loginUpdate->execute(['id' => $user['id']]);
    jarvis_record_rate_limit_attempt('login', $email, true);

    return ['ok' => true, 'rate_limited' => false, 'user' => $user];
}

function jarvis_establish_authenticated_session(array $user): void
{
    jarvis_session_start();
    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Unable to secure the authenticated session.');
    }

    $now = time();
    $_SESSION = [
        '_created_at' => $now,
        '_last_activity_at' => $now,
        '_regenerated_at' => $now,
        'user_id' => (int) $user['id'],
        'session_version' => (int) $user['session_version'],
        'authenticated_at' => $now,
    ];
}

function jarvis_authenticated_destination(array $user): string
{
    return $user['role'] === 'admin' ? 'admin-pending.php' : 'index.php';
}
