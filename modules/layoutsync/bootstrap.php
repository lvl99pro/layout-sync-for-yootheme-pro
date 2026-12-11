<?php

declare(strict_types=1);

namespace LayoutSync;

return [
    // Shared: the restore path and the save hooks must see the same History (muting).
    'services' => [
        History::class => History::class,
        Restorer::class => Restorer::class,
    ],

    // YOOtheme's default route guards apply (CSRF header + customizer access); the controller
    // also checks the platform permission.
    'routes' => [
        ['post', '/layout-sync/history', [Http\HistoryController::class, 'history']],
        ['post', '/layout-sync/preview', [Http\HistoryController::class, 'preview']],
        ['post', '/layout-sync/restore', [Http\HistoryController::class, 'restore']],
        ['post', '/layout-sync/label', [Http\HistoryController::class, 'label']],
        ['post', '/layout-sync/settings', [Http\HistoryController::class, 'settings']],
        ['post', '/layout-sync/settings/save', [Http\HistoryController::class, 'saveSettings']],
    ],

    'events' => [
        'customizer.init' => [
            Listener\CustomizerListener::class => '@handle',
            Listener\PanelListener::class => '@handle',
            Listener\ClipboardListener::class => '@handle',
        ],
        // First filter: the guard runs before YOOtheme's own filters and before anything is written.
        'config.save' => [Listener\ConfigSaveListener::class => ['@handle', 100]],
    ],
];
