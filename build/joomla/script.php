<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\Database\DatabaseInterface;

defined('_JEXEC') or exit;

/**
 * Enables the plugin on a fresh install (as YOOtheme's own plugin does). On uninstall the history
 * tables are dropped only when the setting "Delete the history when the plugin is uninstalled" is
 * on: the history may be the only copy of a deleted template or library item.
 */
return new class () implements InstallerScriptInterface {
    private const TABLES = ['#__layoutsync_events', '#__layoutsync_blobs', '#__layoutsync_state'];

    public function install(InstallerAdapter $adapter): bool
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('enabled') . ' = 1')
            ->where([$db->quoteName('element') . ' = ' . $db->quote('layoutsync'), $db->quoteName('folder') . ' = ' . $db->quote('system'), $db->quoteName('type') . ' = ' . $db->quote('plugin')]);
        $db->setQuery($query)->execute();

        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where([$db->quoteName('element') . ' = ' . $db->quote('layoutsync'), $db->quoteName('folder') . ' = ' . $db->quote('system'), $db->quoteName('type') . ' = ' . $db->quote('plugin')]);
        $params = json_decode((string) $db->setQuery($query)->loadResult(), true);

        if (is_array($params) && filter_var($params['delete_on_uninstall'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            foreach (self::TABLES as $table) {
                $db->setQuery('DROP TABLE IF EXISTS ' . $db->quoteName($table))->execute();
            }
        }

        return true;
    }

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        // Joomla ignores a minimum PHP in the install manifest; this is the only guard. The plugin's
        // code targets PHP 8.3 and would break every request on older PHP with a parse error.
        if ($type === 'uninstall' || PHP_VERSION_ID >= 80300) {
            return true;
        }

        Factory::getApplication()->enqueueMessage(
            htmlspecialchars('Layout Sync for YOOtheme Pro needs PHP 8.3 or newer (this site runs ' . PHP_VERSION . '). Nothing was installed.', ENT_QUOTES, 'UTF-8'),
            'error',
        );

        return false;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        return true;
    }
};
