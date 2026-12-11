<?php

declare(strict_types=1);

namespace LayoutSync\Joomla;

use LayoutSync\Platform;
use LayoutSync\Store;
use LayoutSync\Target;

return [
    'services' => [
        Store::class => JoomlaStore::class,
        Target::class => JoomlaTarget::class,
        Platform::class => JoomlaPlatform::class,
        JoomlaPlatform::class => JoomlaPlatform::class,
        Recorder::class => Recorder::class,
        Maintenance::class => Maintenance::class,
    ],

    'events' => [
        // Last filter: Joomla writes the result to the database with no later hook.
        'config.save' => [Recorder::class => ['@onConfigSaved', -1000]],
    ],
];
