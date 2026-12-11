<?php

declare(strict_types=1);

namespace LayoutSync;

/** One JSON line per event on the PHP error log. Never pass content, config values or secrets here. */
final class Log
{
    /** @param array<string, scalar|list<string>|null> $fields */
    public static function write(string $level, string $event, array $fields = []): void
    {
        error_log((string) json_encode(['plugin' => 'layoutsync', 'level' => $level, 'event' => $event] + $fields, JSON_UNESCAPED_SLASHES));
    }
}
