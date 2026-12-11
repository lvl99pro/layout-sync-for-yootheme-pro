<?php

declare(strict_types=1);

namespace LayoutSync\Wordpress;

use LayoutSync\Log;
use LayoutSync\Retention;
use LayoutSync\Store;

/** Tables on `init`, daily retention through WP-Cron. */
final class Maintenance
{
    public const CRON = 'layoutsync_prune';

    public function __construct(private readonly Store $store) {}

    public function init(): void
    {
        Schema::ensure();
        if (!wp_next_scheduled(self::CRON)) {
            wp_schedule_event(time() + 3600, 'daily', self::CRON);
        }
    }

    public function prune(): void
    {
        $deleted = Retention::prune($this->store, time());
        Log::write('INFO', 'pruned', ['events' => $deleted]);
    }
}
