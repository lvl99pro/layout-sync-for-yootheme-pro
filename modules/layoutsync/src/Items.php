<?php

declare(strict_types=1);

namespace LayoutSync;

/**
 * Splits a write of one of YOOtheme's big records into per-item changes. Unchanged items
 * produce nothing.
 */
final class Items
{
    /**
     * Config keys that are never versioned: the YOOtheme API key (a secret, and stripped again
     * by YOOtheme on save) and this plugin's own tab token. Keys that look like secrets
     * (`SECRET_KEY`) are skipped too.
     */
    public const IGNORED_CONFIG_KEYS = ['yootheme_apikey', 'layout_sync'];

    /**
     * Top-level config keys holding credentials, by name: YOOtheme keeps `mailchimp_api` and
     * `cmonitor_api` (newsletter element) there; other plugins add more. History would keep them
     * for years and show them in the preview. (The Google Maps key lives under `scripts`; it is
     * public by design, sent to every visitor.)
     */
    public const SECRET_KEY = '/(^|_)(api|apikey|api_?key|secret|token|password|passwd|pass)$/i';

    /** Storage record maps that hold items. */
    public const STORAGE_MAPS = ['templates' => Kind::Template, 'library' => Kind::Library];

    /**
     * @param array<mixed> $before stored theme config
     * @param array<mixed> $after config about to be stored
     * @return list<Change>
     */
    public static function config(array $before, array $after): array
    {
        $changes = [];
        foreach (self::keys($before, $after) as $key) {
            if (in_array($key, self::IGNORED_CONFIG_KEYS, true) || self::isSecret($key)) {
                continue;
            }
            $changes[] = new Change(Kind::ConfigGroup, $key, $key, $before[$key] ?? null, $after[$key] ?? null);
        }

        return self::changed($changes);
    }

    /** Is this config item (`key`, or `style:key` on Joomla) a credential that must not be kept? */
    public static function isSecret(string $item): bool
    {
        $key = str_contains($item, ':') ? substr($item, strrpos($item, ':') + 1) : $item;

        return preg_match(self::SECRET_KEY, $key) === 1;
    }

    /**
     * @param array<mixed> $before stored storage record (`templates`, `library`, …)
     * @param array<mixed> $after record about to be stored
     * @return list<Change>
     */
    public static function storage(array $before, array $after): array
    {
        $changes = [];
        foreach (self::STORAGE_MAPS as $map => $kind) {
            $a = is_array($before[$map] ?? null) ? $before[$map] : [];
            $b = is_array($after[$map] ?? null) ? $after[$map] : [];
            foreach (self::keys($a, $b) as $key) {
                $value = $b[$key] ?? $a[$key];
                $name = is_array($value) && is_string($value['name'] ?? null) && $value['name'] !== '' ? $value['name'] : $key;
                $changes[] = new Change($kind, $key, $name, $a[$key] ?? null, $b[$key] ?? null);
            }
        }

        return self::changed($changes);
    }

    /**
     * @param array<mixed>|null $before builder layout before (null: the page had none)
     * @param array<mixed>|null $after builder layout after
     * @return list<Change>
     */
    public static function page(string $id, string $title, ?array $before, ?array $after): array
    {
        return self::changed([new Change(Kind::Page, $id, $title, $before, $after)]);
    }

    /**
     * @param array<mixed> $a
     * @param array<mixed> $b
     * @return list<string>
     */
    private static function keys(array $a, array $b): array
    {
        return array_values(array_unique(array_map('strval', [...array_keys($a), ...array_keys($b)])));
    }

    /**
     * @param list<Change> $changes
     * @return list<Change>
     */
    private static function changed(array $changes): array
    {
        return array_values(array_filter(
            $changes,
            static fn(Change $c) => ($c->before !== null || $c->after !== null) && Json::encode($c->before) !== Json::encode($c->after),
        ));
    }
}
