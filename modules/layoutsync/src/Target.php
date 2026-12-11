<?php

declare(strict_types=1);

namespace LayoutSync;

/** Reads and writes the live value of one item; one implementation per platform. */
interface Target
{
    /** The live value, or null when the item does not exist. */
    public function read(Kind $kind, string $item): mixed;

    /** Writes the value through the platform's normal save path; null deletes the item. */
    public function write(Kind $kind, string $item, mixed $value): void;

    /** Display name of the item (page title, template name…). */
    public function name(Kind $kind, string $item): string;
}
