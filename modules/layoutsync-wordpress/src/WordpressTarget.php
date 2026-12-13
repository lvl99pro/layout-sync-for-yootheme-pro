<?php

declare(strict_types=1);

namespace LayoutSync\Wordpress;

use LayoutSync\Items;
use LayoutSync\Json;
use LayoutSync\Kind;
use LayoutSync\PageLayout;
use LayoutSync\Target;
use YOOtheme\Builder;

use function YOOtheme\app;

/**
 * Live values on WordPress. Writes go through the same storage calls YOOtheme uses, encoded the
 * same way, so YOOtheme reads them back unchanged; pages are written like YOOtheme's page
 * controller (rendered intro + builder JSON) through wp_update_post.
 */
final class WordpressTarget implements Target
{
    public const STORAGE_OPTION = 'yootheme';

    public function read(Kind $kind, string $item): mixed
    {
        return match ($kind) {
            Kind::ConfigGroup => self::config()[$item] ?? null,
            Kind::Template, Kind::Library => self::storage()[self::map($kind)][$item] ?? null,
            Kind::Storage => self::storage()[$item] ?? null,
            Kind::Page => self::page((int) $item),
        };
    }

    public function write(Kind $kind, string $item, mixed $value): void
    {
        match ($kind) {
            Kind::ConfigGroup => self::writeConfig($item, $value),
            Kind::Template, Kind::Library => self::writeStorage(self::map($kind), $item, $value),
            Kind::Storage => self::writeStorage($item, null, $value),
            Kind::Page => self::writePage((int) $item, $value),
        };
    }

    public function name(Kind $kind, string $item): string
    {
        if ($kind === Kind::Page) {
            return (string) get_the_title((int) $item);
        }
        $value = $this->read($kind, $item);

        return is_array($value) && is_string($value['name'] ?? null) && $value['name'] !== '' ? $value['name'] : $item;
    }

    /** @return array<mixed> */
    public static function config(): array
    {
        return Json::decodeArray(get_theme_mod('config', '')) ?? [];
    }

    /** @return array<mixed> */
    public static function storage(): array
    {
        return Json::decodeArray(get_option(self::STORAGE_OPTION, '')) ?? [];
    }

    /** @return array<mixed>|null */
    public static function page(int $id): ?array
    {
        $post = get_post($id);

        return $post ? PageLayout::extract((string) $post->post_content) : null;
    }

    private static function map(Kind $kind): string
    {
        return array_search($kind, Items::STORAGE_MAPS, true) ?: throw new \LogicException("not a storage kind: {$kind->value}");
    }

    private static function writeConfig(string $group, mixed $value): void
    {
        $config = self::config();
        if ($value === null) {
            unset($config[$group]);
        } else {
            $config[$group] = $value;
        }
        // Same encoding as YOOtheme's CustomizerController::save.
        set_theme_mod('config', json_encode($config, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private static function writeStorage(string $map, ?string $item, mixed $value): void
    {
        $data = self::storage();
        if ($item === null) {
            $data[$map] = is_array($value) ? $value : [];
        } elseif ($value === null) {
            unset($data[$map][$item]);
        } else {
            $data[$map][$item] = $value;
        }
        // Same encoding as YOOtheme's WordPress Storage (no unescaped Unicode: collation safety).
        update_option(self::STORAGE_OPTION, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), false);
    }

    private static function writePage(int $id, mixed $layout): void
    {
        $content = '';
        if (is_array($layout)) {
            $builder = app(Builder::class);
            $json = Json::encode($layout);
            $fulltext = json_encode($builder->withParams(['context' => 'save'])->load($json), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $intro = (string) $builder->withParams(['context' => 'content'])->render($json);
            $content = "{$intro}\n<!--more-->\n<!-- {$fulltext} -->";
        }

        $result = wp_update_post(['ID' => $id, 'post_content' => wp_slash($content)], true);
        if (is_wp_error($result)) {
            throw new \RuntimeException("Layout Sync: page {$id} not written: " . $result->get_error_message());
        }
    }
}
