<?php

declare(strict_types=1);

namespace LayoutSync;

/**
 * YOOtheme stores a page's builder layout inside the post/article body, as the last HTML
 * comment: `{rendered html}\n<!--more-->\n<!-- {json} -->` (WordPress `post_content`,
 * Joomla `fulltext`).
 */
final class PageLayout
{
    /** @return array<mixed>|null the layout tree, or null when the content has no builder layout */
    public static function extract(string $content): ?array
    {
        if (!preg_match('/<!--\s*(\{.*\})\s*-->\s*$/s', $content, $m)) {
            return null;
        }

        $layout = Json::decodeArray($m[1]);

        return is_array($layout) && ($layout['type'] ?? null) === 'layout' ? $layout : null;
    }
}
