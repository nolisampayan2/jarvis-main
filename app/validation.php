<?php
declare(strict_types=1);

function jarvis_escape(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function jarvis_normalize_email(string $email): string
{
    return mb_strtolower(trim($email), 'UTF-8');
}

function jarvis_valid_email(string $email): bool
{
    $normalized = jarvis_normalize_email($email);
    return strlen($normalized) <= 191 && filter_var($normalized, FILTER_VALIDATE_EMAIL) !== false;
}

function jarvis_valid_password(string $password): bool
{
    return strlen($password) <= 4096 && !str_contains($password, "\0")
        && mb_strlen($password, 'UTF-8') >= 12;
}

function jarvis_string($value, int $minimumLength, int $maximumLength): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $value = trim($value);
    $length = mb_strlen($value, 'UTF-8');
    return $length >= $minimumLength && $length <= $maximumLength ? $value : null;
}

function jarvis_positive_integer($value): ?int
{
    $validated = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $validated === false ? null : (int) $validated;
}

function jarvis_only_fields(array $input, array $allowed): array
{
    return array_intersect_key($input, array_flip($allowed));
}
