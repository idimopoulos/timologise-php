<?php

declare(strict_types=1);

namespace TimologiseOnline\Model;

use TimologiseOnline\Client\ErrorCode;
use TimologiseOnline\Client\TimologiseException;

/**
 * Typed reads from a decoded response.
 *
 * A required field that is missing or of the wrong type means the instance
 * answered with something this library does not understand, which is raised
 * rather than papered over: a document read as "no ΜΑΡΚ" because a field
 * moved would be issued again.
 *
 * @internal
 */
final class Fields
{
    /**
     * @param array<string, mixed> $data
     */
    public static function int(array $data, string $key, string $what): int
    {
        $value = $data[$key] ?? null;

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw self::invalid($what, $key);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function nullableInt(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;

        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function string(array $data, string $key, string $what): string
    {
        $value = $data[$key] ?? null;

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        throw self::invalid($what, $key);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function nullableString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        if (is_string($value)) {
            return $value === '' ? null : $value;
        }

        return is_int($value) || is_float($value) ? (string) $value : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function bool(array $data, string $key): bool
    {
        $value = $data[$key] ?? false;

        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function object(array $data, string $key, string $what): array
    {
        $value = $data[$key] ?? null;

        if (!is_array($value)) {
            throw self::invalid($what, $key);
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function invalid(string $what, string $key): TimologiseException
    {
        return new TimologiseException(
            sprintf('The instance answered with a %s this client cannot read (field "%s").', $what, $key),
            ErrorCode::InvalidResponse->value,
        );
    }
}
