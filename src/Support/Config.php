<?php

namespace SytxLabs\ErrorLogger\Support;

use BackedEnum;
use Stringable;

/**
 * Typed config reads that fall back to the default when a value is missing, null or of the wrong type.
 */
final class Config
{
    public static function string(string $key, string $default = ''): string
    {
        $value = self::scalar($key);
        return is_string($value) || is_int($value) || is_float($value) || $value instanceof Stringable ? (string) $value : $default;
    }

    public static function int(string $key, int $default = 0): int
    {
        $value = self::scalar($key);
        return is_numeric($value) ? (int) $value : $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::scalar($key);
        if ($value === null) {
            return $default;
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /**
     * @param array<mixed> $default
     *
     * @return array<mixed>
     */
    public static function array(string $key, array $default = []): array
    {
        $value = config($key);
        return is_array($value) ? $value : $default;
    }

    private static function scalar(string $key): mixed
    {
        $value = config($key);
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
