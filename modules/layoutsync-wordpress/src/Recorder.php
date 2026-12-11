<?php

declare(strict_types=1);

namespace LayoutSync\Wordpress;

use LayoutSync\ConflictGuard;
use LayoutSync\History;
use LayoutSync\Items;
use LayoutSync\Json;
use LayoutSync\Log;
use LayoutSync\PageLayout;
use LayoutSync\Platform;
use LayoutSync\SaveContext;

/**
 * WordPress write hooks → history. Each one sees the old and the new value of a whole record
 * and records only the items that changed. A failure here is logged and never blocks the
 * user's save: losing one history entry is better than losing the work.
 */
final class Recorder
{
    public function __construct(
        private readonly History $history,
        private readonly Platform $platform,
    ) {}

    /** `pre_update_option_yootheme`: templates, library (YOOtheme writes it at shutdown). */
    public function onStorage(mixed $value, mixed $old): mixed
    {
        $this->safely('storage', fn() => $this->history->storage(
            Json::decodeArray($old) ?? [],
            Json::decodeArray($value) ?? [],
            $this->platform->currentUser(),
        ));

        return $value;
    }

    /**
     * `pre_set_theme_mod_config`: after every `config.save` filter (final values, so keys YOOtheme
     * strips never show as phantom changes) and also for writes that bypass the customizer.
     */
    public function onConfig(mixed $value, mixed $old): mixed
    {
        $tab = SaveContext::tab();
        $this->safely('config', fn() => $this->history->record(
            Items::config(Json::decodeArray($old) ?? [], Json::decodeArray($value) ?? []),
            $this->platform->currentUser(),
            $tab,
        ));

        // Always, even while a restore mutes the history: the guard compares against this.
        update_option(WordpressPlatform::LAST_WRITER, [
            'tab' => $tab,
            'hash' => ConflictGuard::hash(is_string($value) ? $value : ''),
            'author' => $this->platform->currentUser(),
            'time' => time(),
        ], false);

        return $value;
    }

    /** `post_updated`: builder save, block/classic editor, REST and WP-CLI all land here once. */
    public function onPostUpdated(int $id, \WP_Post $after, \WP_Post $before): void
    {
        if ($after->post_type === 'revision') {
            return;
        }

        $this->safely('page', fn() => $this->history->record(
            Items::page(
                (string) $id,
                (string) $after->post_title,
                PageLayout::extract((string) $before->post_content),
                PageLayout::extract((string) $after->post_content),
            ),
            $this->platform->currentUser(),
        ), ['post' => $id]);
    }

    /** @param array<string, scalar> $context */
    private function safely(string $what, callable $record, array $context = []): void
    {
        try {
            $record();
        } catch (\Throwable $e) {
            Log::write('ERROR', 'record_failed', ['what' => $what, 'error' => $e->getMessage()] + $context);
        }
    }
}
