<?php

declare(strict_types=1);

namespace LayoutSync\Wordpress;

use LayoutSync\Platform;

final class WordpressPlatform implements Platform
{
    /** Option: who stored the theme config last {tab, hash, author, time}. */
    public const LAST_WRITER = 'layoutsync_last_config_save';

    public function storedConfigRaw(): string
    {
        $raw = get_theme_mod('config', '');

        return is_string($raw) ? $raw : '';
    }

    public function lastConfigWriter(): ?array
    {
        $last = get_option(self::LAST_WRITER);
        if (!is_array($last) || !is_string($last['hash'] ?? null)) {
            return null;
        }

        return [
            'tab' => is_string($last['tab'] ?? null) ? $last['tab'] : null,
            'hash' => $last['hash'],
            'author' => (int) ($last['author'] ?? 0),
            'time' => (int) ($last['time'] ?? 0),
        ];
    }

    public function currentUser(): int
    {
        return get_current_user_id();
    }

    public function userName(int $id): string
    {
        $user = $id > 0 ? get_userdata($id) : false;

        return $user ? (string) $user->display_name : '';
    }
}
