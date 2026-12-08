<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

function recovery_check(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks'][] = $label;
}

$checks = [];
try {
    $db = jarvis_db();
    $baseline = file_get_contents(JARVIS_ROOT . '/database/schema.sql');
    foreach (['users', 'user_preferences', 'login_attempts', 'schema_migrations'] as $table) {
        if (!preg_match('/CREATE TABLE ' . $table . ' \(.*?\) ENGINE=[^;]+;/s', $baseline, $match)) {
            throw new RuntimeException('Missing baseline table ' . $table);
        }
        $sql = str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', $match[0]);
        $sql = preg_replace('/,\s*CONSTRAINT [^\r\n]+/', '', $sql);
        $sql = preg_replace('/^    recovery_code_hash BINARY\(32\) NULL,\R/m', '', $sql);
        $db->exec($sql);
    }

    $password = bin2hex(random_bytes(16));
    $newPassword = bin2hex(random_bytes(16));
    $legacyEmail = 'legacy@example.test';
    $email = 'signup@example.test';
    $insert = $db->prepare('INSERT INTO users (email, email_normalized, password_hash, display_name)
        VALUES (?, ?, ?, ?)');
    $insert->execute([$legacyEmail, $legacyEmail, password_hash($password, PASSWORD_DEFAULT), 'Legacy user']);
    $migration = file_get_contents(JARVIS_ROOT . '/database/migrations/2026_12_03_001_add_user_recovery_codes.sql');
    foreach (array_filter(array_map('trim', explode(';', $migration))) as $sql) {
        $db->exec($sql);
    }
    recovery_check((int) $db->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 1, 'Migration recorded');

    $signup = jarvis_register_user([
        'display_name' => 'Disposable signup',
        'email' => $email,
        'password' => $password,
        'password_confirmation' => $password,
    ]);
    recovery_check($signup['ok'] && preg_match('/^[A-F0-9]{4}(?:-[A-F0-9]{4}){7}$/D', $signup['recovery_code']) === 1, 'Signup issues a formatted 128-bit code');
    $stored = $db->query("SELECT recovery_code_hash FROM users WHERE email = 'signup@example.test'")->fetchColumn();
    recovery_check(strlen($stored) === 32 && $stored === jarvis_recovery_code_hash($signup['recovery_code']), 'Signup stores the hash only');

    $legacy = jarvis_authenticate_user($legacyEmail, $password)['user'];
    jarvis_establish_authenticated_session($legacy);
    recovery_check(jarvis_current_user() !== null, 'Legacy user has an active session');
    recovery_check(isset(jarvis_rotate_user_recovery_code($legacy, 'wrong password')['error']), 'Rotation requires current password');
    $first = jarvis_rotate_user_recovery_code($legacy, $password)['code'];
    $replacement = jarvis_rotate_user_recovery_code($legacy, $password)['code'];
    $bad = jarvis_reset_user_password($legacyEmail, $first, $newPassword, $newPassword);
    $unknown = jarvis_reset_user_password('unknown@example.test', $first, $newPassword, $newPassword);
    recovery_check($first !== $replacement && $bad === $unknown && isset($bad['error']), 'Replacement invalidates old code and unknown email has the same error');

    $reset = jarvis_reset_user_password($legacyEmail, strtolower($replacement), $newPassword, $newPassword);
    recovery_check(isset($reset['code']) && $reset['code'] !== $replacement, 'Reset issues a fresh code');
    recovery_check(jarvis_current_user() === null, 'Old signed-in session invalidated');
    recovery_check(isset(jarvis_reset_user_password($legacyEmail, $replacement, $password, $password)['error']), 'Used code rejected');
    recovery_check(!jarvis_authenticate_user($legacyEmail, $password)['ok'], 'Old password rejected');
    recovery_check(jarvis_authenticate_user($legacyEmail, $newPassword)['ok'], 'New password accepted');

    $adminId = $legacy['id'];
    $db->prepare("UPDATE users SET role = 'admin' WHERE id = ?")->execute([$adminId]);
    recovery_check(isset(jarvis_reset_user_password($legacyEmail, $reset['code'], $password, $password)['error']), 'Admin excluded from code reset');
    recovery_check(jarvis_authenticate_user($legacyEmail, $newPassword)['user']['role'] === 'admin', 'Admin can still sign in');

    for ($attempt = 0; $attempt < 5; $attempt++) {
        jarvis_reset_user_password('limited@example.test', $first, $password, $password);
    }
    $limited = jarvis_reset_user_password('limited@example.test', $first, $password, $password);
    recovery_check(str_starts_with($limited['error'], 'Too many attempts'), 'Failed recovery attempts are rate limited');
} catch (Throwable $error) {
    fwrite(STDERR, 'Recovery integration failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}

foreach ($checks as $check) {
    echo 'PASS: ' . $check . PHP_EOL;
}
