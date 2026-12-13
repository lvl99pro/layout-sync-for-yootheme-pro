<?php

declare(strict_types=1);

namespace LayoutSync\Wordpress;

use LayoutSync\Kind;
use LayoutSync\Restorer;
use LayoutSync\Retention;
use LayoutSync\Store;

/**
 * Version history of YOOtheme settings, templates, library and page layouts.
 *
 * Run with --user=<admin> so restores are attributed and permission-checked.
 */
final class Cli
{
    public function __construct(
        private readonly Store $store,
        private readonly Restorer $restorer,
        private readonly WordpressPlatform $platform,
    ) {}

    /**
     * Lists recorded changes, newest first.
     *
     * ## OPTIONS
     *
     * [--kind=<kind>]
     * : config-group, template, library, storage or page.
     *
     * [--item=<item>]
     * : Item key (group name, template/library id, page id).
     *
     * [--limit=<n>]
     * : How many. Default 20.
     *
     * [--format=<format>]
     * : table, json, csv. Default table.
     *
     * @param list<string> $args
     * @param array<string, string> $assoc
     */
    public function list(array $args, array $assoc): void
    {
        $kind = isset($assoc['kind']) ? (Kind::tryFrom($assoc['kind']) ?? \WP_CLI::error("unknown kind '{$assoc['kind']}'")) : null;
        $rows = array_map(fn($e) => [
            'id' => $e->id,
            'when' => gmdate('Y-m-d H:i:s', $e->createdAt),
            'kind' => $e->kind->value,
            'item' => $e->item,
            'name' => $e->name,
            'action' => $e->action,
            'author' => $this->platform->userName($e->authorId),
            'label' => $e->label ?? '',
        ], $this->store->query($kind, $assoc['item'] ?? null, (int) ($assoc['limit'] ?? 20)));

        \WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, ['id', 'when', 'kind', 'item', 'name', 'action', 'author', 'label']);
    }

    /**
     * Shows what restoring an event would change (live value → that version).
     *
     * ## OPTIONS
     *
     * <id>
     * : Event id.
     *
     * [--before]
     * : Compare with the value before the event instead of after it.
     *
     * @param list<string> $args
     * @param array<string, string> $assoc
     */
    public function show(array $args, array $assoc): void
    {
        $preview = $this->restorer->preview((int) $args[0], isset($assoc['before']) ? 'before' : 'after');
        if ($preview['changes'] === []) {
            \WP_CLI::success('No difference: the live value already matches.');

            return;
        }
        foreach ($preview['changes'] as $c) {
            \WP_CLI::line("[{$c['op']}] {$c['label']}: {$c['before']} → {$c['after']}");
        }
        if ($preview['total'] > count($preview['changes'])) {
            \WP_CLI::line('… and ' . ($preview['total'] - count($preview['changes'])) . ' more');
        }
    }

    /**
     * Restores an item to its value after (default) or before an event.
     *
     * ## OPTIONS
     *
     * <id>
     * : Event id.
     *
     * [--before]
     * : Restore the value before the event (e.g. bring back a deleted item).
     *
     * @param list<string> $args
     * @param array<string, string> $assoc
     */
    public function restore(array $args, array $assoc): void
    {
        $event = $this->store->get((int) $args[0]) ?? \WP_CLI::error("event {$args[0]} not found");
        $allowed = $this->platform->canRestore($event);
        if (!$allowed) {
            \WP_CLI::error('Insufficient rights (run with --user=<admin>).');
        }

        try {
            $restored = $this->restorer->restore((int) $event->id, $this->platform->currentUser(), isset($assoc['before']) ? 'before' : 'after');
        } catch (\DomainException $e) {
            \WP_CLI::error($e->getMessage());
        }
        $restored === null
            ? \WP_CLI::success('Nothing to do: the live value already matches.')
            : \WP_CLI::success("Restored {$event->kind->value} '{$event->name}' (event {$restored->id}; undo with: restore {$restored->id} --before).");
    }

    /**
     * Names a version so it is never pruned. Empty text removes the name.
     *
     * ## OPTIONS
     *
     * <id>
     * : Event id.
     *
     * <text>
     * : Name, e.g. "Before the redesign".
     *
     * @param list<string> $args
     */
    public function label(array $args): void
    {
        $this->store->get((int) $args[0]) ?? \WP_CLI::error("event {$args[0]} not found");
        $this->store->label((int) $args[0], trim($args[1]) === '' ? null : trim($args[1]));
        \WP_CLI::success('Labelled.');
    }

    /**
     * Applies the retention policy now (also runs daily).
     */
    public function prune(): void
    {
        \WP_CLI::success('Pruned ' . Retention::run($this->store, $this->platform, time()) . ' event(s).');
    }
}
