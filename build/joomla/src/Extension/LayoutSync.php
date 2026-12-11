<?php

declare(strict_types=1);

namespace Joomla\Plugin\System\LayoutSync\Extension;

defined('_JEXEC') or exit;

use Joomla\Application\ApplicationEvents;
use Joomla\Application\Event\ApplicationEvent;
use Joomla\CMS\Application\ConsoleApplication;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\EventInterface;
use Joomla\Event\Priority;
use Joomla\Event\SubscriberInterface;
use LayoutSync\Joomla\Console\Command;
use LayoutSync\Joomla\Maintenance;
use LayoutSync\Joomla\Recorder;
use LayoutSync\Log;
use YOOtheme\Application;

use function YOOtheme\app;

// Based on the YOOtheme Starter Plugin entry file (MIT, see NOTICE).
final class LayoutSync extends CMSPlugin implements SubscriberInterface
{
    private static bool $booted = false;

    public static function getSubscribedEvents(): array
    {
        return [
            // YOOtheme boots at onAfterInitialise with Priority::HIGH; run right after it.
            'onAfterInitialise' => ['onAfterInitialise', Priority::NORMAL],
            'onContentBeforeSave' => 'onContentBeforeSave',
            'onContentAfterSave' => 'onContentAfterSave',
            ApplicationEvents::BEFORE_EXECUTE => 'registerCommands',
            // After the response is sent, so the daily retention never slows a page down.
            'onAfterRespond' => ['onAfterRespond', Priority::MIN],
        ];
    }

    public function onAfterInitialise(): void
    {
        self::boot();
    }

    public function onAfterRespond(): void
    {
        if (!self::$booted) {
            return;
        }

        try {
            app(Maintenance::class)->maybePrune(time());
        } catch (\Throwable $e) {
            Log::write('ERROR', 'prune_failed', ['error' => $e->getMessage()]);
        }
    }

    public function onContentBeforeSave(EventInterface $event): void
    {
        $this->article($event, 'beforeArticle');
    }

    public function onContentAfterSave(EventInterface $event): void
    {
        $this->article($event, 'afterArticle');
    }

    public function registerCommands(ApplicationEvent $event): void
    {
        $app = $event->getApplication();
        if (!$app instanceof ConsoleApplication) {
            return;
        }
        require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
        foreach (Command::NAMES as $verb) {
            $app->addCommand(new Command($verb, static function (): void {
                if (!class_exists(Application::class, false)) {
                    self::bootYoothemeForConsole();
                }
                if (!self::boot()) {
                    throw new \RuntimeException('Layout Sync: YOOtheme Pro is not installed.');
                }
            }));
        }
    }

    /**
     * The console does not fire onAfterInitialise, and YOOtheme's template_bootstrap.php only boots
     * for the site client. Do its two steps here. The package list mirrors YOOtheme Pro 5.0's
     * template_bootstrap.php; re-check it when YOOtheme changes that file.
     */
    private static function bootYoothemeForConsole(): void
    {
        foreach (glob(JPATH_ROOT . '/templates/*/template_bootstrap.php') ?: [] as $file) {
            $dir = dirname($file);
            if (!is_file("{$dir}/bootstrap.php")) {
                continue;
            }
            $app = require "{$dir}/bootstrap.php";
            if ($app instanceof Application) {
                $app->load("{$dir}/{packages/{platform-joomla,theme{,-consent,-highlight,-settings},"
                    . 'builder{,-source*,-templates,-newsletter},styler,theme-joomla*,builder-joomla*}/bootstrap.php,config.php}');

                return;
            }
        }
    }

    /** Loads the plugin modules once YOOtheme is available. */
    private static function boot(): bool
    {
        if (self::$booted) {
            return true;
        }
        require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

        // YOOtheme Pro is not installed or not booted in this application: stay inert.
        if (!class_exists(Application::class, false)) {
            return false;
        }

        Application::getInstance()->load(dirname(__DIR__, 2) . '/modules/*/bootstrap.php');
        app(Recorder::class)->watchStorage();

        return self::$booted = true;
    }

    private function article(EventInterface $event, string $method): void
    {
        $args = $event->getArguments();
        $item = $args['subject'] ?? $args['item'] ?? $args[1] ?? null;
        if (!self::$booted || ($args['context'] ?? $args[0] ?? '') !== 'com_content.article' || !is_object($item)) {
            return;
        }

        try {
            app(Recorder::class)->{$method}($item, (bool) ($args['isNew'] ?? $args[2] ?? false));
        } catch (\Throwable $e) {
            Log::write('ERROR', 'article_hook_failed', ['error' => $e->getMessage()]);
        }
    }
}
