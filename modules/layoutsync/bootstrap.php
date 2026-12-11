<?php

declare(strict_types=1);

namespace LayoutSync;

return [
    // Shared: the restore path and the save hooks must see the same History (muting).
    'services' => [
        History::class => History::class,
        Restorer::class => Restorer::class,
    ],

    'events' => [
        'customizer.init' => [Listener\CustomizerListener::class => '@handle'],
        // First filter: the guard runs before YOOtheme's own filters and before anything is written.
        'config.save' => [Listener\ConfigSaveListener::class => ['@handle', 100]],
    ],
];
