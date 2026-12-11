<?php

declare(strict_types=1);

namespace LayoutSync\Listener;

use LayoutSync\Platform;
use YOOtheme\Config;
use YOOtheme\Metadata;
use YOOtheme\Path;

/**
 * `customizer.init`: adds "Settings > History" through YOOtheme's public customizer config.
 * The panel's one field has the type `layout-sync-history`; assets/panel.js registers its
 * component (`FieldLayoutSyncHistory`) in the customizer's field registry.
 */
final class PanelListener
{
    public const PANEL = 'layout-sync-history';

    public function __construct(
        private readonly Config $config,
        private readonly Metadata $metadata,
        private readonly Platform $platform,
    ) {}

    public function handle(): void
    {
        if (!$this->platform->canView()) {
            return;
        }

        $this->config->set('customizer.sections.settings.fields.settings.items.' . self::PANEL, 'History');
        $this->config->set('customizer.panels.' . self::PANEL, [
            'title' => 'History',
            'width' => 500,
            // Display only: the component never writes a value, so nothing is saved.
            'fields' => ['_layout_sync_history' => ['type' => 'layout-sync-history']],
        ]);

        // A file path: YOOtheme turns it into the right URL on each platform.
        $this->metadata->set('script:layout-sync-panel', [
            'src' => Path::get('../../assets/panel.js', __DIR__),
            'type' => 'module',
        ]);
    }
}
