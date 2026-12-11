<?php

declare(strict_types=1);

defined('_JEXEC') or exit;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Plugin\System\LayoutSync\Extension\LayoutSync;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(PluginInterface::class, function (Container $container) {
            $plugin = new LayoutSync(
                $container->get(DispatcherInterface::class),
                (array) PluginHelper::getPlugin('system', 'layoutsync'),
            );
            $plugin->setApplication(Factory::getApplication());

            return $plugin;
        });
    }
};
