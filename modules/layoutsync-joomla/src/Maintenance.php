<?php

declare(strict_types=1);

namespace LayoutSync\Joomla;

use LayoutSync\Log;
use LayoutSync\Platform;
use LayoutSync\Retention;
use LayoutSync\Store;

/**
 * Daily retention on Joomla without a task plugin: like WP-Cron, the first request after a day
 * runs it, after the response has been sent (`onAfterRespond`, low priority).
 */
final class Maintenance
{
    public const STATE = 'last_prune';
    public const INTERVAL = 86400;

    public function __construct(
        private readonly Store $store,
        private readonly Platform $platform,
    ) {}

    public function maybePrune(int $now): void
    {
        $last = Db::state(self::STATE);
        if (is_int($last) && $now - $last < self::INTERVAL) {
            return;
        }
        // Mark first: two concurrent requests then prune at most once more, never in a loop.
        Db::setState(self::STATE, $now);

        $deleted = Retention::run($this->store, $this->platform, $now);
        Log::write('INFO', 'pruned', ['events' => $deleted]);
    }
}
