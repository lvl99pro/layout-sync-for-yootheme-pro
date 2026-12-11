<?php

declare(strict_types=1);

namespace LayoutSync;

/**
 * One recorded change of one item. Content lives in the blob store, referenced by hash;
 * a null hash means the item did not exist on that side (added / deleted).
 */
final class Event
{
    public function __construct(
        public readonly ?int $id,
        public readonly Kind $kind,
        public readonly string $item,
        public readonly string $name,
        /** changed | added | deleted | restored | wiped */
        public readonly string $action,
        public readonly int $authorId,
        public readonly ?string $tab,
        public readonly int $createdAt,
        public readonly ?string $beforeHash,
        public readonly ?string $afterHash,
        /** One id per write, so the panel can group the items of one save. */
        public readonly string $groupId,
        /** A user-given name ("Before the redesign"); labelled events are never pruned. */
        public readonly ?string $label = null,
    ) {}

    public function withId(int $id): self
    {
        return new self($id, $this->kind, $this->item, $this->name, $this->action, $this->authorId, $this->tab, $this->createdAt, $this->beforeHash, $this->afterHash, $this->groupId, $this->label);
    }
}
