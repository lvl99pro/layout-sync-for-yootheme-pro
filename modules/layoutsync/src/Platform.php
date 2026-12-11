<?php

declare(strict_types=1);

namespace LayoutSync;

/** What the core needs from the CMS, besides the Store and Target. */
interface Platform
{
    /** The theme config exactly as stored (raw JSON), for the conflict hash. */
    public function storedConfigRaw(): string;

    /** @return array{tab: ?string, hash: string, author: int, time: int}|null who stored the config last */
    public function lastConfigWriter(): ?array;

    public function currentUser(): int;

    public function userName(int $id): string;
}
