<?php

declare(strict_types=1);

namespace LayoutSync;

/** Which events of one item may be deleted: keep the newest N, the last D days, and labelled ones. */
final class Retention
{
    public const KEEP = 50;
    public const DAYS = 90;

    /**
     * @param list<Event> $events all events of one item, any order
     * @return list<int> ids to delete
     */
    public static function expired(array $events, int $now, int $keep = self::KEEP, int $days = self::DAYS): array
    {
        usort($events, static fn(Event $a, Event $b) => [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id]);
        $cutoff = $now - $days * 86400;
        $ids = [];

        foreach ($events as $i => $event) {
            if ($i < $keep || $event->createdAt >= $cutoff || $event->label !== null || $event->id === null) {
                continue;
            }
            $ids[] = $event->id;
        }

        return $ids;
    }

    /** Applies the policy to every item, then drops unreferenced blobs. Returns events deleted. */
    /** Applies the policy from the settings. */
    public static function run(Store $store, Platform $platform, int $now): int
    {
        $settings = Settings::load($platform);

        return self::prune($store, $now, $settings->keep, $settings->days);
    }

    public static function prune(Store $store, int $now, int $keep = self::KEEP, int $days = self::DAYS): int
    {
        $deleted = 0;
        foreach ($store->items() as [$kind, $item]) {
            $ids = self::expired($store->query($kind, $item, PHP_INT_MAX), $now, $keep, $days);
            $store->delete($ids);
            $deleted += count($ids);
        }
        $store->pruneBlobs();

        return $deleted;
    }
}
