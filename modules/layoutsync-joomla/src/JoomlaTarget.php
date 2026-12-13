<?php

declare(strict_types=1);

namespace LayoutSync\Joomla;

use Joomla\CMS\Factory;
use LayoutSync\Items;
use LayoutSync\Json;
use LayoutSync\Kind;
use LayoutSync\PageLayout;
use LayoutSync\Target;
use YOOtheme\Builder;

use function YOOtheme\app;

/**
 * Live values on Joomla, written the way YOOtheme writes them. Config items are
 * `<styleId>:<group>` because each template style has its own config.
 */
final class JoomlaTarget implements Target
{
    public function __construct(private readonly JoomlaPlatform $platform) {}

    public function read(Kind $kind, string $item): mixed
    {
        if ($kind === Kind::ConfigGroup) {
            [$style, $group] = self::configItem($item);

            return self::config($style)[$group] ?? null;
        }

        return match ($kind) {
            Kind::Template, Kind::Library => self::storage()[self::map($kind)][$item] ?? null,
            Kind::Storage => self::storage()[$item] ?? null,
            Kind::Page => PageLayout::extract((string) Db::articleFulltext((int) $item)),
        };
    }

    public function write(Kind $kind, string $item, mixed $value): void
    {
        match ($kind) {
            Kind::ConfigGroup => $this->writeConfig($item, $value),
            Kind::Template, Kind::Library => self::writeStorage(self::map($kind), $item, $value),
            Kind::Storage => self::writeStorage($item, null, $value),
            Kind::Page => self::writeArticle((int) $item, $value),
        };
    }

    public function name(Kind $kind, string $item): string
    {
        if ($kind === Kind::Page) {
            return Db::articleTitle((int) $item);
        }
        if ($kind === Kind::ConfigGroup) {
            return self::configItem($item)[1];
        }
        $value = $this->read($kind, $item);

        return is_array($value) && is_string($value['name'] ?? null) && $value['name'] !== '' ? $value['name'] : $item;
    }

    /** @return array{0: int, 1: string} */
    public static function configItem(string $item): array
    {
        [$style, $group] = array_pad(explode(':', $item, 2), 2, '');
        if (!ctype_digit($style) || $group === '') {
            throw new \InvalidArgumentException("Layout Sync: config item must be '<styleId>:<group>', got '{$item}'");
        }

        return [(int) $style, $group];
    }

    /** @return array<mixed> */
    public static function config(int $style): array
    {
        return Json::decodeArray(Db::configRaw($style)) ?? [];
    }

    /** @return array<mixed> */
    public static function storage(): array
    {
        return Json::decodeArray(Db::storageRaw()) ?? [];
    }

    private static function map(Kind $kind): string
    {
        return array_search($kind, Items::STORAGE_MAPS, true) ?: throw new \LogicException("not a storage kind: {$kind->value}");
    }

    private function writeConfig(string $item, mixed $value): void
    {
        [$style, $group] = self::configItem($item);
        $config = self::config($style);
        if ($value === null) {
            unset($config[$group]);
        } else {
            $config[$group] = $value;
        }
        Db::setConfigRaw($style, json_encode($config, JoomlaPlatform::JSON | JSON_THROW_ON_ERROR));
        // No hook runs after this write: move the guard's reference so open tabs must reload.
        $this->platform->recordLastWriter($style, null, $config);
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
        Db::setStorageRaw(json_encode($data, JoomlaPlatform::JSON | JSON_THROW_ON_ERROR));
    }

    /** Like YOOtheme's PageController::savePage: rendered introtext + builder JSON, saved by ArticleModel. */
    private static function writeArticle(int $id, mixed $layout): void
    {
        /** @var \Joomla\Component\Content\Administrator\Model\ArticleModel $model */
        $model = Factory::getApplication()->bootComponent('com_content')->getMVCFactory()
            ->createModel('Article', 'Administrator', ['ignore_request' => true]);
        $article = $model->getItem($id);
        if (!$article || empty($article->id)) {
            throw new \RuntimeException("Layout Sync: article {$id} not found");
        }

        // Keep schema data, as YOOtheme does.
        \Closure::bind(fn() => $this->preprocessData('com_content.article', $article), $model, $model)();
        $data = ['introtext' => '', 'fulltext' => ''] + (array) $article;

        if (is_array($layout)) {
            $builder = app(Builder::class);
            $json = Json::encode($layout);
            $fulltext = json_encode($builder->withParams(['context' => 'save'])->load($json), JoomlaPlatform::JSON | JSON_THROW_ON_ERROR);
            $data['fulltext'] = "<!-- {$fulltext} -->";
            $data['introtext'] = (string) $builder->withParams(['context' => 'content'])->render($json, ['prefix' => 'page']);
        }
        if (!empty($article->tags->tags)) {
            $data['tags'] = explode(',', (string) $article->tags->tags);
        }

        if (!$model->save($data)) {
            throw new \RuntimeException("Layout Sync: article {$id} not saved: " . $model->getError());
        }
    }
}
