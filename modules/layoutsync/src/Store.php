<?php

declare(strict_types=1);

namespace LayoutSync;

/** Persistence for events and content blobs; one implementation per platform. */
interface Store
{
    /** Stores content once per hash; storing an existing hash is a no-op. */
    public function putBlob(string $hash, string $json): void;

    public function blob(string $hash): ?string;

    /** @return int the new event id */
    public function add(Event $event): int;

    public function get(int $id): ?Event;

    /**
     * Newest first. `$since` / `$until` are Unix times, both inclusive.
     *
     * @return list<Event>
     */
    public function query(?Kind $kind = null, ?string $item = null, int $limit = 50, int $offset = 0, ?int $author = null, ?int $since = null, ?int $until = null): array;

    /**
     * Every (kind, item) pair that has events, for retention.
     *
     * @return list<array{0: Kind, 1: string}>
     */
    public function items(): array;

    public function label(int $id, ?string $label): void;

    /** @param list<int> $ids */
    public function delete(array $ids): void;

    /** Deletes blobs no event references; returns how many. */
    public function pruneBlobs(): int;
}
