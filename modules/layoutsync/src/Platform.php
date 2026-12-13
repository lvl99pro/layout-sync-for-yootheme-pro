<?php

declare(strict_types=1);

namespace LayoutSync;

/** What the core needs from the CMS, besides the Store and Target. */
interface Platform
{
    /** The theme config exactly as stored (raw JSON), for the conflict hash. */
    public function storedConfigRaw(): string;

    /** @return array{tab: ?string, hash: string, author: int, time: int}|null who stored the config last */
    public function lastConfigWriter(): ?array;

    public function currentUser(): int;

    public function userName(int $id): string;

    /** The site's public root URL with a trailing slash, for absolute media URLs in the clipboard. */
    public function siteRoot(): string;

    /** @return array<mixed> the stored settings, raw (Settings validates them) */
    public function loadSettings(): array;

    /** @param array{keep: int, days: int, clipboard: bool, guard: bool, delete_on_uninstall: bool} $settings */
    public function storeSettings(array $settings): void;

    /** May the current user see the history? The same right as saving the theme settings. */
    public function canView(): bool;

    /** May the current user restore this event's item? Pages also need the right to edit that page. */
    public function canRestore(Event $event): bool;

    /**
     * May the current user change the plugin settings or remove a version's name? Both can
     * shorten what the history keeps, so they need the right to manage the plugin itself.
     */
    public function canManage(): bool;
}
