<?php

declare(strict_types=1);

namespace LayoutSync\Http;

use LayoutSync\Event;
use LayoutSync\Kind;
use LayoutSync\Platform;
use LayoutSync\Restorer;
use LayoutSync\Settings;
use LayoutSync\Store;
use YOOtheme\Http\Request;
use YOOtheme\Http\Response;

/**
 * Routes of the customizer History panel. YOOtheme's default route guards apply (CSRF header +
 * customizer access); each route also checks the platform permission (spec §6.3).
 * Every parameter comes from the client, so each one is validated here.
 *
 * A page event holds that page's content, so seeing it (list, preview, name) needs the same right
 * as restoring it: theme access alone must not reveal articles the user cannot edit.
 */
final class HistoryController
{
    /** Events per page; a page is grouped into saves (one group per write). */
    public const PAGE = 100;

    /** A `wiped` event this recent shows the restore banner. */
    public const WIPE_BANNER_SECONDS = 7 * 86400;

    public static function history(Request $request, Response $response, Store $store, Platform $platform): Response
    {
        if (!$platform->canView()) {
            return self::error($response, 403, 'Insufficient User Rights.');
        }

        $kind = self::string($request, 'kind');
        $kind = $kind === null ? null : Kind::tryFrom($kind);
        $offset = max(0, self::int($request, 'offset') ?? 0);
        $events = $store->query(
            $kind,
            self::string($request, 'item'),
            self::PAGE + 1,
            $offset,
            self::int($request, 'author'),
            self::int($request, 'since'),
            self::int($request, 'until'),
        );
        $more = count($events) > self::PAGE;
        $events = array_slice($events, 0, self::PAGE);

        $names = [];
        $groups = [];
        $visible = [];
        foreach ($events as $event) {
            if ($event->kind === Kind::Page && !($visible[$event->item] ??= $platform->canRestore($event))) {
                continue;
            }
            $names[$event->authorId] ??= self::author($platform, $event->authorId);
            $last = array_key_last($groups);
            if ($last === null || $groups[$last]['id'] !== $event->groupId) {
                $groups[] = [
                    'id' => $event->groupId,
                    'time' => $event->createdAt,
                    'author' => $event->authorId,
                    'authorName' => $names[$event->authorId],
                    'events' => [],
                ];
                $last = array_key_last($groups);
            }
            $groups[$last]['events'][] = self::event($event, $platform);
        }

        $wiped = $store->query(Kind::Storage, null, 1, 0, null, time() - self::WIPE_BANNER_SECONDS)[0] ?? null;

        return $response->withJson([
            'groups' => $groups,
            'more' => $more,
            'next' => $offset + count($events),
            'wiped' => $wiped && $wiped->action === 'wiped' ? self::event($wiped, $platform) + ['authorName' => self::author($platform, $wiped->authorId)] : null,
        ]);
    }

    public static function preview(Request $request, Response $response, Restorer $restorer, Store $store, Platform $platform): Response
    {
        if (!$platform->canView()) {
            return self::error($response, 403, 'Insufficient User Rights.');
        }
        $event = self::find($request, $store);
        if ($event === null) {
            return self::error($response, 404, 'Version not found.');
        }
        if (!self::canSee($platform, $event)) {
            return self::error($response, 403, 'Insufficient User Rights.');
        }
        $side = self::side($request, $event);
        if ($side === null) {
            return self::error($response, 400, 'Invalid side.');
        }

        $preview = $restorer->preview((int) $event->id, $side, self::titles($request));

        return $response->withJson(['side' => $side, 'changes' => $preview['changes'], 'total' => $preview['total']]);
    }

    public static function restore(Request $request, Response $response, Restorer $restorer, Store $store, Platform $platform): Response
    {
        if (!$platform->canView()) {
            return self::error($response, 403, 'Insufficient User Rights.');
        }
        $event = self::find($request, $store);
        if ($event === null) {
            return self::error($response, 404, 'Version not found.');
        }
        if (!$platform->canRestore($event)) {
            return self::error($response, 403, 'Insufficient User Rights.');
        }
        $side = self::side($request, $event);
        if ($side === null) {
            return self::error($response, 400, 'Invalid side.');
        }

        try {
            $restored = $restorer->restore((int) $event->id, $platform->currentUser(), $side);
        } catch (\DomainException $e) {
            return self::error($response, 400, $e->getMessage());
        }

        return $response->withJson(['restored' => $restored ? self::event($restored, $platform) : null]);
    }

    /** Names a version (named versions are never pruned). Removing a name needs `canManage`. */
    public static function label(Request $request, Response $response, Store $store, Platform $platform): Response
    {
        if (!$platform->canView()) {
            return self::error($response, 403, 'Insufficient User Rights.');
        }
        $event = self::find($request, $store);
        if ($event === null) {
            return self::error($response, 404, 'Version not found.');
        }
        if (!self::canSee($platform, $event)) {
            return self::error($response, 403, 'Insufficient User Rights.');
        }

        $label = trim(self::string($request, 'label') ?? '');
        $label = $label === '' ? null : mb_substr($label, 0, 255);
        if ($label === null && $event->label !== null && !$platform->canManage()) {
            return self::error($response, 403, 'Only an administrator can remove a version name.');
        }
        $store->label((int) $event->id, $label);

        return $response->withJson(['label' => $label]);
    }

    public static function settings(Request $request, Response $response, Platform $platform): Response
    {
        if (!$platform->canView()) {
            return self::error($response, 403, 'Insufficient User Rights.');
        }

        return $response->withJson(Settings::load($platform)->toArray() + ['can_manage' => $platform->canManage()]);
    }

    /** Saves the posted settings; missing keys keep their current value, all values are clamped. */
    public static function saveSettings(Request $request, Response $response, Platform $platform): Response
    {
        if (!$platform->canView() || !$platform->canManage()) {
            return self::error($response, 403, 'Only an administrator can change the Layout Sync settings.');
        }

        $posted = $request->getParam('settings');
        $posted = is_object($posted) ? get_object_vars($posted) : $posted;
        if (!is_array($posted)) {
            return self::error($response, 400, 'Invalid settings.');
        }

        $settings = Settings::fromArray(array_merge(Settings::load($platform)->toArray(), $posted));
        $platform->storeSettings($settings->toArray());

        return $response->withJson($settings->toArray() + ['can_manage' => true]);
    }

    /**
     * The side a restore uses by default: a deleted item or a wiped map comes back from before
     * the event; anything else goes to the version the event produced.
     */
    public static function defaultSide(Event $event): string
    {
        return in_array($event->action, ['deleted', 'wiped'], true) ? 'before' : 'after';
    }

    /** @return array<string, mixed> */
    private static function event(Event $event, Platform $platform): array
    {
        return [
            'id' => $event->id,
            'kind' => $event->kind->value,
            'item' => $event->item,
            'name' => $event->name,
            'action' => $event->action,
            'label' => $event->label,
            'time' => $event->createdAt,
            'side' => self::defaultSide($event),
            'canRestore' => $platform->canRestore($event),
        ];
    }

    /** Page events need the right to edit that page; everything else, the view right. */
    private static function canSee(Platform $platform, Event $event): bool
    {
        return $event->kind === Kind::Page ? $platform->canRestore($event) : $platform->canView();
    }

    private static function author(Platform $platform, int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        $name = $platform->userName($id);

        return $name !== '' ? $name : "#{$id}";
    }

    private static function find(Request $request, Store $store): ?Event
    {
        $id = self::int($request, 'id');

        return $id !== null && $id > 0 ? $store->get($id) : null;
    }

    private static function side(Request $request, Event $event): ?string
    {
        $side = self::string($request, 'side') ?? self::defaultSide($event);

        return in_array($side, ['before', 'after'], true) ? $side : null;
    }

    /**
     * Element titles for the diff labels (`yootheme.builder.elements`): type => title, plain
     * strings only, bounded.
     *
     * @return array<string, string>
     */
    private static function titles(Request $request): array
    {
        $raw = $request->getParam('titles');
        $raw = is_object($raw) ? get_object_vars($raw) : $raw;
        if (!is_array($raw)) {
            return [];
        }

        $titles = [];
        foreach (array_slice($raw, 0, 500, true) as $type => $title) {
            if (is_string($type) && is_string($title) && preg_match('/^[a-z0-9_-]{1,64}$/i', $type) === 1) {
                $titles[$type] = mb_substr($title, 0, 100);
            }
        }

        return $titles;
    }

    private static function string(Request $request, string $key): ?string
    {
        $value = $request->getParam($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function int(Request $request, string $key): ?int
    {
        $value = $request->getParam($key);
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/^-?\d{1,18}$/', $value) === 1 ? (int) $value : null;
    }

    private static function error(Response $response, int $status, string $message): Response
    {
        return $response->withJson(['message' => $message], $status);
    }
}
