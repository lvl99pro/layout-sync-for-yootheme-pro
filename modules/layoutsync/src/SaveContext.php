<?php

declare(strict_types=1);

namespace LayoutSync;

/**
 * The tab id of the customizer save being processed. The guard (first `config.save` filter)
 * takes it from the token; the recorder (after all filters) reads it. One save per request.
 */
final class SaveContext
{
    private static ?string $tab = null;

    public static function setTab(?string $tab): void
    {
        self::$tab = $tab;
    }

    public static function tab(): ?string
    {
        return self::$tab;
    }
}
