<?php
/**
 * Plugin Name: Layout Sync for YOOtheme Pro
 * Description: Version history, restore and a concurrent-save guard for YOOtheme Pro settings, templates, library and page layouts. Not affiliated with YOOtheme GmbH.
 * Version: {{VERSION}}
 * Author: Lucas C.S.
 * Author URI: https://github.com/lucascouts
 * License: MIT
 * License URI: https://opensource.org/license/mit
 * Text Domain: layoutsync
 * Requires at least: 6.4
 * Requires PHP: 8.3
 */

defined('ABSPATH') || exit();

use LayoutSync\Wordpress\Cli;
use YOOtheme\Application;

use function YOOtheme\app;

register_deactivation_hook(__FILE__, static function (): void {
    wp_clear_scheduled_hook('layoutsync_prune');
});

// Based on the YOOtheme Starter Plugin entry file (MIT, see NOTICE).
add_action('after_setup_theme', static function (): void {
    // YOOtheme Pro is not the active theme: stay inert, tell administrators why.
    if (!class_exists(Application::class, false)) {
        add_action('admin_notices', static function (): void {
            if (current_user_can('activate_plugins')) {
                printf(
                    '<div class="notice notice-warning"><p>%s</p></div>',
                    esc_html__('Layout Sync for YOOtheme Pro does nothing: YOOtheme Pro is not the active theme.', 'layoutsync'),
                );
            }
        });

        return;
    }

    require __DIR__ . '/vendor/autoload.php';

    Application::getInstance()->load(__DIR__ . '/modules/*/bootstrap.php');

    if (defined('WP_CLI') && WP_CLI) {
        WP_CLI::add_command('layoutsync', app(Cli::class));
    }
}, 20);
