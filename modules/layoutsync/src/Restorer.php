<?php

declare(strict_types=1);

namespace LayoutSync;

/** Restores an item to the value it had before or after a recorded event. */
final class Restorer
{
    public function __construct(
        private readonly Store $store,
        private readonly History $history,
        private readonly Target $target,
    ) {}

    /**
     * What restoring would change: live value → that version.
     *
     * @param array<string, string> $titles element titles for the diff labels
     * @return array{event: Event, changes: list<array{label: string, op: string, before: string, after: string}>, total: int}
     */
    public function preview(int $eventId, string $side = 'after', array $titles = []): array
    {
        $event = $this->event($eventId);
        $diff = Diff::compute($this->target->read($event->kind, $event->item), $this->version($event, $side), 50, $titles);

        return ['event' => $event] + $diff;
    }

    /**
     * The live value is recorded first (as part of the `restored` event), so a restore can be undone.
     *
     * @return Event|null the `restored` event, or null when the item already has that value
     * @throws \DomainException when the restore would empty a page (see below)
     */
    public function restore(int $eventId, int $author, string $side = 'after'): ?Event
    {
        $event = $this->event($eventId);
        $value = $this->version($event, $side);

        // Only the builder layout of a page is recorded, not its other content. "No layout" means
        // the page had ordinary content then, which is not in the history: writing it back would
        // empty the page, and the undo could only bring the layout back.
        if ($value === null && $event->kind === Kind::Page) {
            throw new \DomainException('This page had no builder layout in that version, and its other content is not in the history. Restoring it would empty the page.');
        }
        $live = $this->target->read($event->kind, $event->item);

        if (Json::encode($live) === Json::encode($value)) {
            return null;
        }

        $this->history->muted(fn() => $this->target->write($event->kind, $event->item, $value));
        $name = $value === null ? $event->name : $this->target->name($event->kind, $event->item);

        return $this->history->record([new Change($event->kind, $event->item, $name, $live, $value)], $author, null, 'restored')[0] ?? null;
    }

    private function event(int $id): Event
    {
        return $this->store->get($id) ?? throw new \InvalidArgumentException("Layout Sync: event {$id} not found");
    }

    private function version(Event $event, string $side): mixed
    {
        if (!in_array($side, ['before', 'after'], true)) {
            throw new \InvalidArgumentException("Layout Sync: side must be 'before' or 'after', got '{$side}'");
        }

        return $this->history->value($side === 'before' ? $event->beforeHash : $event->afterHash);
    }
}
