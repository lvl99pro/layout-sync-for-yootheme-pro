<?php

declare(strict_types=1);

namespace LayoutSync;

/** One JSON encoding for storing, hashing and comparing values, so equal content hashes equal. */
final class Json
{
    public const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    public static function encode(mixed $value): string
    {
        return json_encode($value, self::FLAGS);
    }

    public static function hash(mixed $value): string
    {
        return hash('sha256', self::encode($value));
    }

    /** @return array<mixed>|null null for anything that is not a JSON object or array */
    public static function decodeArray(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $value = json_decode($raw, true);

        return is_array($value) ? $value : null;
    }
}
