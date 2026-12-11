<?php

declare(strict_types=1);

namespace LayoutSync;

/** One item's value before and after a write. null = the item did not exist on that side. */
final class Change
{
    public function __construct(
        public readonly Kind $kind,
        public readonly string $item,
        public readonly string $name,
        public readonly mixed $before,
        public readonly mixed $after,
    ) {}

    public function action(): string
    {
        return $this->before === null ? 'added' : ($this->after === null ? 'deleted' : 'changed');
    }
}
