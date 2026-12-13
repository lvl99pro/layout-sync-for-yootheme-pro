<?php

declare(strict_types=1);

namespace LayoutSync\Listener;

use LayoutSync\ConflictGuard;
use LayoutSync\Log;
use LayoutSync\Platform;
use LayoutSync\SaveContext;
use LayoutSync\Settings;
use YOOtheme\Http\Exception;

/**
 * `config.save` filter at +100, the first one: refuse a stale tab with HTTP 409 before anything
 * is written, and strip the token so it is never stored. The customizer shows the message as
 * "Saving failed: …".
 */
final class ConfigSaveListener
{
    public function __construct(private readonly Platform $platform) {}

    /**
     * @param array<mixed> $values
     * @return array<mixed>
     */
    public function handle(array $values): array
    {
        $token = $values[ConflictGuard::TOKEN_KEY] ?? null;
        unset($values[ConflictGuard::TOKEN_KEY]);
        SaveContext::setTab(ConflictGuard::tab($token));

        // The guard must never be the reason a save fails: if its own data cannot be read (a
        // missing table, a database error), let the save through and log it.
        try {
            // Turned off in the settings (single-editor sites that dislike reloads): never refuse.
            if (!Settings::load($this->platform)->guard) {
                return $values;
            }
            $live = ConflictGuard::hash($this->platform->storedConfigRaw());
            $last = $this->platform->lastConfigWriter();
        } catch (\Throwable $e) {
            Log::write('ERROR', 'guard_unavailable', ['error' => $e->getMessage()]);

            return $values;
        }

        if (!ConflictGuard::accepts($token, $live, $last)) {
            Log::write('WARN', 'stale_save_refused', ['tab' => SaveContext::tab(), 'last_author' => $last['author'] ?? null]);

            throw new Exception(409, $this->message($last));
        }

        return $values;
    }

    /** @param array{tab: ?string, hash: string, author: int, time: int}|null $last */
    private function message(?array $last): string
    {
        $who = $last !== null ? $this->platform->userName($last['author']) : '';
        $when = $last !== null ? gmdate('H:i', $last['time']) . ' UTC' : '';
        $saved = $who !== '' ? "{$who} saved the theme settings at {$when}" : 'The theme settings were saved elsewhere';

        return "{$saved}, after this tab was opened (or a version was restored). Reload the customizer to get those changes, then save again. Your unsaved changes stay in this tab until you leave it.";
    }
}
