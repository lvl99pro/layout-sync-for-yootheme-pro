<?php

declare(strict_types=1);

namespace LayoutSync\Wordpress;

use LayoutSync\Platform;
use LayoutSync\Store;
use LayoutSync\Target;

return [
    'services' => [
        Store::class => WpdbStore::class,
        Target::class => WordpressTarget::class,
        Platform::class => WordpressPlatform::class,
        WordpressPlatform::class => WordpressPlatform::class,
        Recorder::class => Recorder::class,
    ],

    'actions' => [
        'init' => [Maintenance::class => ['@init', 0]],
        Maintenance::CRON => [Maintenance::class => '@prune'],
        'post_updated' => [Recorder::class => ['@onPostUpdated', 10, 3]],
    ],

    'filters' => [
        'pre_update_option_yootheme' => [Recorder::class => ['@onStorage', 10, 2]],
        'pre_set_theme_mod_config' => [Recorder::class => ['@onConfig', 10, 2]],
    ],
];
