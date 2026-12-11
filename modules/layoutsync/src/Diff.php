<?php

declare(strict_types=1);

namespace LayoutSync;

/**
 * Structural diff for the History panel preview ("what would a restore change?"). Plain PHP:
 * no WordPress, Joomla or YOOtheme dependency, shared by both adapters.
 *
 * Builder layouts are trees of nodes {type, name?, props, children}; paths are labelled the
 * way an editor sees them ("Section 1 › Row 1 › Column 2 › Headline · content") instead of
 * JSON pointers. Anything else falls back to key paths ("header · layout").
 */
/**
 * @phpstan-type Entry array{label: string, op: string, before: string, after: string}
 */
final class Diff
{
    /** Element types a builder user knows by another name. */
    private const TYPE_LABELS = [
        'layout' => '',
        'grid' => 'Grid',
        'headline' => 'Headline',
        'text' => 'Text',
        'image' => 'Image',
        'button' => 'Button',
        'column' => 'Column',
        'row' => 'Row',
        'section' => 'Section',
    ];

    /** @var array<string, string> element type => title, for the current compute() call */
    private static array $titles = [];

    /**
     * @param array<string, string> $titles element titles from YOOtheme (type => title); types
     *                                      missing here fall back to a label derived from the type
     * @return array{changes: list<Entry>, total: int}
     */
    public static function compute(mixed $before, mixed $after, int $limit = 50, array $titles = []): array
    {
        $changes = [];
        self::$titles = $titles;

        try {
            self::walk($before, $after, [], $changes);
        } finally {
            self::$titles = [];
        }

        return ['changes' => array_slice($changes, 0, $limit), 'total' => count($changes)];
    }

    /**
     * @param list<string> $trail human labels so far
     * @param list<Entry> $out
     * @param-out list<Entry> $out
     */
    private static function walk(mixed $a, mixed $b, array $trail, array &$out): void
    {
        if ($a === $b) {
            return;
        }

        if (self::isNode($a) && self::isNode($b) && ($a['type'] ?? null) === ($b['type'] ?? null)) {
            self::walkNode($a, $b, $trail, $out);

            return;
        }

        if (is_array($a) && is_array($b) && !array_is_list($a) && !array_is_list($b)) {
            foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $key) {
                // A template's `layout` key holds its builder tree: no extra "layout ›" level.
                $step = $key === 'layout' && (self::isNode($a[$key] ?? null) || self::isNode($b[$key] ?? null)) ? '' : (string) $key;
                if (!array_key_exists($key, $a)) {
                    $out[] = self::entry([...$trail, $step], 'added', null, $b[$key]);
                } elseif (!array_key_exists($key, $b)) {
                    $out[] = self::entry([...$trail, $step], 'removed', $a[$key], null);
                } else {
                    self::walk($a[$key], $b[$key], [...$trail, $step], $out);
                }
            }

            return;
        }

        $op = $a === null ? 'added' : ($b === null ? 'removed' : 'changed');
        $out[] = self::entry($trail, $op, $a, $b);
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @param list<string> $trail
     * @param list<Entry> $out
     * @param-out list<Entry> $out
     */
    private static function walkNode(array $a, array $b, array $trail, array &$out): void
    {
        // Node-level fields other than props/children (e.g. a template's name).
        foreach (['name'] as $field) {
            if (($a[$field] ?? null) !== ($b[$field] ?? null)) {
                $out[] = self::entry([...$trail, $field], ($a[$field] ?? null) === null ? 'added' : 'changed', $a[$field] ?? null, $b[$field] ?? null);
            }
        }

        $propsA = is_array($a['props'] ?? null) ? $a['props'] : [];
        $propsB = is_array($b['props'] ?? null) ? $b['props'] : [];
        foreach (array_unique(array_merge(array_keys($propsA), array_keys($propsB))) as $prop) {
            self::walk($propsA[$prop] ?? null, $propsB[$prop] ?? null, [...$trail, (string) $prop], $out);
        }

        $kidsA = is_array($a['children'] ?? null) ? array_values($a['children']) : [];
        $kidsB = is_array($b['children'] ?? null) ? array_values($b['children']) : [];
        $count = [];

        for ($i = 0, $n = max(count($kidsA), count($kidsB)); $i < $n; $i++) {
            $kid = $kidsB[$i] ?? $kidsA[$i];
            $type = is_array($kid) ? (string) ($kid['type'] ?? 'element') : 'element';
            $count[$type] = ($count[$type] ?? 0) + 1;
            $label = self::nodeLabel($kid, $count[$type]);

            if (!isset($kidsA[$i])) {
                $out[] = self::entry([...$trail, $label], 'added', null, self::summary($kidsB[$i]), true);
            } elseif (!isset($kidsB[$i])) {
                $out[] = self::entry([...$trail, $label], 'removed', self::summary($kidsA[$i]), null, true);
            } elseif (($kidsA[$i]['type'] ?? null) !== ($kidsB[$i]['type'] ?? null)) {
                $out[] = self::entry([...$trail, $label], 'changed', self::summary($kidsA[$i]), self::summary($kidsB[$i]), true);
            } else {
                self::walk($kidsA[$i], $kidsB[$i], [...$trail, $label], $out);
            }
        }
    }

    private static function isNode(mixed $v): bool
    {
        return is_array($v) && isset($v['type']) && is_string($v['type'])
            && (array_key_exists('children', $v) || array_key_exists('props', $v));
    }

    private static function nodeLabel(mixed $node, int $nth): string
    {
        $type = is_array($node) ? (string) ($node['type'] ?? 'element') : 'element';
        $name = is_array($node) && is_string($node['name'] ?? null) && $node['name'] !== '' ? $node['name'] : '';
        $base = self::$titles[$type] ?? self::TYPE_LABELS[$type] ?? ucwords(str_replace(['_', '-'], ' ', $type));

        return $name !== '' ? "{$base} “{$name}”" : "{$base} {$nth}";
    }

    private static function summary(mixed $node): string
    {
        return is_array($node) ? self::nodeLabel($node, 1) : self::scalar($node);
    }

    /**
     * @param list<string> $trail
     * @param bool $isNode the last trail item is a whole element, not a field of one
     * @return Entry
     */
    private static function entry(array $trail, string $op, mixed $before, mixed $after, bool $isNode = false): array
    {
        $nodes = array_values(array_filter($trail, static fn(string $t) => $t !== ''));
        $field = !$isNode && count($nodes) > 1 ? array_pop($nodes) : null;
        $label = implode(' › ', $nodes) . ($field !== null ? " · {$field}" : '');

        return [
            'label' => $label !== '' ? $label : '(value)',
            'op' => $op,
            'before' => self::scalar($before),
            'after' => self::scalar($after),
        ];
    }

    private static function scalar(mixed $v): string
    {
        if ($v === null) {
            return '';
        }

        $text = is_string($v) ? trim(strip_tags($v)) : (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return mb_strlen($text) > 90 ? mb_substr($text, 0, 89) . '…' : $text;
    }
}
