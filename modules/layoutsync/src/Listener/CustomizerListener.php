<?php

declare(strict_types=1);

namespace LayoutSync\Listener;

use LayoutSync\ConflictGuard;
use LayoutSync\Platform;
use LayoutSync\Settings;
use YOOtheme\Config;

/**
 * `customizer.init`: give the tab its token {base, tab}. It rides in the config sent to the
 * browser (`~theme.layout_sync`) and comes back with every save.
 */
final class CustomizerListener
{
    public function __construct(
        private readonly Config $config,
        private readonly Platform $platform,
    ) {}

    public function handle(): void
    {
        if (!Settings::load($this->platform)->guard) {
            return;
        }
        $this->config->set(
            '~theme.' . ConflictGuard::TOKEN_KEY,
            ConflictGuard::token(ConflictGuard::hash($this->platform->storedConfigRaw())),
        );
    }
}
