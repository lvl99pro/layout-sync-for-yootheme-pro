<?php

declare(strict_types=1);

namespace LayoutSync;

/**
 * Records changes as events. Content is stored once per hash, so an unchanged or repeated
 * value costs one small event row, never a second copy.
 */
final class History
{
    private bool $muted = false;

    /** @var (\Closure(): int)|null */
    private ?\Closure $clock = null;

    /** Registered as a shared service: a restore mutes the same instance the save hooks use. */
    public function __construct(private readonly Store $store) {}

    /** Tests only: a fixed clock. @param \Closure(): int $clock */
    public function setClock(\Closure $clock): void
    {
        $this->clock = $clock;
    }

    /**
     * @param list<Change> $changes
     * @return list<Event>
     */
    public function record(array $changes, int $author, ?string $tab = null, ?string $action = null): array
    {
        if ($this->muted || $changes === []) {
            return [];
        }

        $group = bin2hex(random_bytes(8));
        $now = $this->clock !== null ? ($this->clock)() : time();
        $events = [];

        foreach ($changes as $change) {
            $event = new Event(
                null,
                $change->kind,
                $change->item,
                $change->name,
                $action ?? $change->action(),
                $author,
                $tab,
                $now,
                $this->put($change->before),
                $this->put($change->after),
                $group,
            );
            $events[] = $event->withId($this->store->add($event));
        }

        return $events;
    }

    /**
     * A write of the storage record: one event per changed template/library item, plus a
     * `wiped` event holding the whole map when the write removes most of it.
     *
     * @param array<mixed> $before
     * @param array<mixed> $after
     * @return list<Event>
     */
    public function storage(array $before, array $after, int $author, ?string $tab = null): array
    {
        $events = $this->record(Items::storage($before, $after), $author, $tab);

        foreach (array_keys(Items::STORAGE_MAPS) as $map) {
            $a = is_array($before[$map] ?? null) ? $before[$map] : [];
            $b = is_array($after[$map] ?? null) ? $after[$map] : [];
            if (WipeGuard::isWipe($a, $b)) {
                $events = [...$events, ...$this->record([new Change(Kind::Storage, $map, $map, $a, $b)], $author, $tab, 'wiped')];
            }
        }

        return $events;
    }

    /**
     * Runs $write without recording (the caller records the change itself, e.g. a restore).
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    public function muted(callable $write): mixed
    {
        $previous = $this->muted;
        $this->muted = true;

        try {
            return $write();
        } finally {
            $this->muted = $previous;
        }
    }

    /** The stored value behind a hash; null hash = the item did not exist. */
    public function value(?string $hash): mixed
    {
        if ($hash === null) {
            return null;
        }

        $json = $this->store->blob($hash);
        if ($json === null) {
            throw new \RuntimeException("Layout Sync: content {$hash} is missing from the store");
        }

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function put(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $hash = Json::hash($value);
        $this->store->putBlob($hash, Json::encode($value));

        return $hash;
    }
}
