<?php

declare(strict_types=1);

namespace LayoutSync\Joomla;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Where YOOtheme keeps its data on Joomla, read and written the way YOOtheme does:
 * templates/library in `#__extensions.custom_data` (element `yootheme`, folder `system`),
 * theme config in `#__template_styles.params['config']`. Plus the plugin's small state table.
 */
final class Db
{
    public static function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    public static function storageRaw(): string
    {
        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName('custom_data'))
            ->from($db->quoteName('#__extensions'))
            ->where([$db->quoteName('element') . ' = ' . $db->quote('yootheme'), $db->quoteName('folder') . ' = ' . $db->quote('system')]);

        return (string) $db->setQuery($query)->loadResult();
    }

    public static function setStorageRaw(string $json): void
    {
        $db = self::db();
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('custom_data') . ' = :data')
            ->where([$db->quoteName('element') . ' = ' . $db->quote('yootheme'), $db->quoteName('folder') . ' = ' . $db->quote('system')])
            ->bind(':data', $json);
        $db->setQuery($query)->execute();
    }

    /** The site style the customizer edits: YOOtheme's `theme.id` when known, else the default YOOtheme style. */
    public static function styleId(mixed $fromConfig = null): int
    {
        if (is_numeric($fromConfig) && (int) $fromConfig > 0) {
            return (int) $fromConfig;
        }

        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__template_styles'))
            ->where([$db->quoteName('template') . ' = ' . $db->quote('yootheme'), $db->quoteName('client_id') . ' = 0'])
            ->order([$db->quoteName('home') . ' DESC', $db->quoteName('id') . ' ASC']);

        return (int) $db->setQuery($query, 0, 1)->loadResult();
    }

    /** The theme config JSON exactly as YOOtheme's CustomizerController stored it. */
    public static function configRaw(int $styleId): string
    {
        $params = json_decode(self::styleParams($styleId), true);

        return is_array($params) && is_string($params['config'] ?? null) ? $params['config'] : '';
    }

    public static function setConfigRaw(int $styleId, string $encoded): void
    {
        $params = json_decode(self::styleParams($styleId), true);
        $params = ['config' => $encoded] + (is_array($params) ? $params : []);
        $json = json_encode($params, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $db = self::db();
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__template_styles'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':params', $json)
            ->bind(':id', $styleId, ParameterType::INTEGER);
        $db->setQuery($query)->execute();
    }

    public static function articleFulltext(int $id): ?string
    {
        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName('fulltext'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $value = $db->setQuery($query)->loadResult();

        return is_string($value) ? $value : null;
    }

    public static function articleTitle(int $id): string
    {
        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName('title'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        return (string) $db->setQuery($query)->loadResult();
    }

    public static function articleAuthor(int $id): int
    {
        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName('created_by'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        return (int) $db->setQuery($query)->loadResult();
    }

    /** @return array<mixed> params of plg_system_layoutsync */
    public static function pluginParams(): array
    {
        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where([$db->quoteName('element') . ' = ' . $db->quote('layoutsync'), $db->quoteName('folder') . ' = ' . $db->quote('system'), $db->quoteName('type') . ' = ' . $db->quote('plugin')]);
        $params = json_decode((string) $db->setQuery($query)->loadResult(), true);

        return is_array($params) ? $params : [];
    }

    /** @param array<mixed> $params */
    public static function setPluginParams(array $params): void
    {
        $db = self::db();
        $json = json_encode($params, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = :params')
            ->where([$db->quoteName('element') . ' = ' . $db->quote('layoutsync'), $db->quoteName('folder') . ' = ' . $db->quote('system'), $db->quoteName('type') . ' = ' . $db->quote('plugin')])
            ->bind(':params', $json);
        $db->setQuery($query)->execute();
    }

    public static function state(string $name): mixed
    {
        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName('value'))
            ->from($db->quoteName('#__layoutsync_state'))
            ->where($db->quoteName('name') . ' = :name')
            ->bind(':name', $name);
        $raw = $db->setQuery($query)->loadResult();

        return is_string($raw) ? json_decode($raw, true) : null;
    }

    public static function setState(string $name, mixed $value): void
    {
        $db = self::db();
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        // REPLACE keeps it one statement; name is the primary key.
        $db->setQuery(
            'REPLACE INTO ' . $db->quoteName('#__layoutsync_state') . ' (' . $db->quoteName('name') . ', ' . $db->quoteName('value') . ') VALUES (' . $db->quote($name) . ', ' . $db->quote($json) . ')',
        )->execute();
    }

    private static function styleParams(int $styleId): string
    {
        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__template_styles'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $styleId, ParameterType::INTEGER);

        return (string) $db->setQuery($query)->loadResult();
    }
}
