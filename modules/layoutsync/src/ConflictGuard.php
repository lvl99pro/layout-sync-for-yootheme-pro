<?php

declare(strict_types=1);

namespace LayoutSync;

/**
 * Refuses a theme-config save from a tab that loaded an older version.
 *
 * When the customizer opens, the tab gets a token {base, tab}: the hash of the config it loaded
 * and a random tab id. The token travels inside the config the tab sends back. A save is
 * accepted when the stored config still has hash `base`, or when this same tab wrote the
 * stored config (its own earlier save moved the hash). Saves without a token (scripts, tabs
 * opened before the plugin) are accepted. A per-user marker is not enough: an aborted reload
 * or a second tab would unlock a stale tab.
 */
final class ConflictGuard
{
    public const TOKEN_KEY = 'layout_sync';

    public static function hash(string $storedConfig): string
    {
        return hash('sha256', $storedConfig);
    }

    /** @return array{base: string, tab: string} */
    public static function token(string $liveHash): array
    {
        return ['base' => $liveHash, 'tab' => bin2hex(random_bytes(16))];
    }

    /**
     * @param mixed $token the token sent back by the tab (untrusted)
     * @param array<mixed>|null $lastWriter {tab, hash} recorded when the config was last stored
     */
    public static function accepts(mixed $token, string $liveHash, ?array $lastWriter): bool
    {
        if (!is_array($token) || !is_string($token['base'] ?? null)) {
            return true;
        }
        if (hash_equals($liveHash, $token['base'])) {
            return true;
        }

        return is_string($token['tab'] ?? null)
            && ($lastWriter['tab'] ?? null) === $token['tab']
            && ($lastWriter['hash'] ?? null) === $liveHash;
    }

    /** The tab id of a token, if it carries one. */
    public static function tab(mixed $token): ?string
    {
        return is_array($token) && is_string($token['tab'] ?? null) ? $token['tab'] : null;
    }
}
