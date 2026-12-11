<?php

declare(strict_types=1);

namespace LayoutSync\Tests\Support;

use LayoutSync\History;
use LayoutSync\Items;
use LayoutSync\Kind;
use LayoutSync\Target;

/**
 * A fake site: library items in an array. Writes go through History like a real save hook,
 * so a restore must mute them to avoid a duplicate event.
 */
final class MemoryTarget implements Target
{
    /** @var array<string, mixed> */
    public array $storage = ['library' => [], 'templates' => []];

    public function __construct(private readonly History $history) {}

    public function read(Kind $kind, string $item): mixed
    {
        return $this->storage[$this->map($kind)][$item] ?? null;
    }

    public function write(Kind $kind, string $item, mixed $value): void
    {
        $before = $this->storage;
        if ($value === null) {
            unset($this->storage[$this->map($kind)][$item]);
        } else {
            $this->storage[$this->map($kind)][$item] = $value;
        }
        // The "save hook".
        $this->history->record(Items::storage($before, $this->storage), 7);
    }

    public function name(Kind $kind, string $item): string
    {
        $value = $this->read($kind, $item);

        return is_array($value) && is_string($value['name'] ?? null) ? $value['name'] : $item;
    }

    private function map(Kind $kind): string
    {
        return $kind === Kind::Template ? 'templates' : 'library';
    }
}
