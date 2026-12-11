<?php

declare(strict_types=1);

namespace LayoutSync\Tests\Support;

use LayoutSync\Event;
use LayoutSync\Kind;
use LayoutSync\Store;

/** In-memory Store for unit tests. */
final class MemoryStore implements Store
{
    /** @var array<string, string> */
    public array $blobs = [];

    /** @var array<int, Event> */
    public array $events = [];

    private int $next = 1;

    public function putBlob(string $hash, string $json): void
    {
        $this->blobs[$hash] ??= $json;
    }

    public function blob(string $hash): ?string
    {
        return $this->blobs[$hash] ?? null;
    }

    public function add(Event $event): int
    {
        $id = $this->next++;
        $this->events[$id] = $event->withId($id);

        return $id;
    }

    public function get(int $id): ?Event
    {
        return $this->events[$id] ?? null;
    }

    public function query(?Kind $kind = null, ?string $item = null, int $limit = 50, int $offset = 0, ?int $author = null, ?int $since = null, ?int $until = null): array
    {
        $found = array_filter($this->events, static fn(Event $e) => ($kind === null || $e->kind === $kind) && ($item === null || $e->item === $item)
            && ($author === null || $e->authorId === $author) && ($since === null || $e->createdAt >= $since) && ($until === null || $e->createdAt <= $until));
        krsort($found);

        return array_values(array_slice($found, $offset, $limit));
    }

    public function items(): array
    {
        $pairs = [];
        foreach ($this->events as $e) {
            $pairs[$e->kind->value . "\0" . $e->item] = [$e->kind, $e->item];
        }

        return array_values($pairs);
    }

    public function label(int $id, ?string $label): void
    {
        $e = $this->events[$id];
        $this->events[$id] = new Event($e->id, $e->kind, $e->item, $e->name, $e->action, $e->authorId, $e->tab, $e->createdAt, $e->beforeHash, $e->afterHash, $e->groupId, $label);
    }

    public function delete(array $ids): void
    {
        foreach ($ids as $id) {
            unset($this->events[$id]);
        }
    }

    public function pruneBlobs(): int
    {
        $used = [];
        foreach ($this->events as $e) {
            $used[$e->beforeHash ?? ''] = true;
            $used[$e->afterHash ?? ''] = true;
        }
        $before = count($this->blobs);
        $this->blobs = array_intersect_key($this->blobs, $used);

        return $before - count($this->blobs);
    }
}
