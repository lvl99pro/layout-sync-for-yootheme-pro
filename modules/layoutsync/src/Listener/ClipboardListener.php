<?php

declare(strict_types=1);

namespace LayoutSync\Listener;

use LayoutSync\Platform;
use LayoutSync\Settings;
use YOOtheme\Config;
use YOOtheme\Metadata;
use YOOtheme\Path;

/**
 * `customizer.init`: the cross-site clipboard. Everything happens in the browser
 * (assets/clipboard.js); the server only tells it the YOOtheme version and the site root, so a
 * copied node carries a version stamp and absolute media URLs.
 */
final class ClipboardListener
{
    public function __construct(
        private readonly Config $config,
        private readonly Metadata $metadata,
        private readonly Platform $platform,
    ) {}

    public function handle(): void
    {
        if (!Settings::load($this->platform)->clipboard) {
            return;
        }
        $this->config->set('customizer.layoutSyncClipboard', [
            'version' => (string) $this->config->get('theme.version'),
            'root' => $this->platform->siteRoot(),
        ]);

        $this->metadata->set('script:layout-sync-clipboard', [
            'src' => Path::get('../../assets/clipboard.js', __DIR__),
            'type' => 'module',
        ]);
    }
}
