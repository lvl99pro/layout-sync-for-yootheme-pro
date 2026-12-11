<?php

declare(strict_types=1);

namespace LayoutSync;

/** Detects a save that removes most of a map (library, templates). */
final class WipeGuard
{
    /** Below this many items, deleting most of them is ordinary housekeeping. */
    public const MIN_ITEMS = 4;

    /**
     * @param array<mixed> $before
     * @param array<mixed> $after
     */
    public static function isWipe(array $before, array $after): bool
    {
        $was = count($before);
        $kept = count(array_intersect_key($after, $before));

        if ($was > 0 && $after === []) {
            return true;
        }

        return $was >= self::MIN_ITEMS && $kept * 2 <= $was;
    }
}
