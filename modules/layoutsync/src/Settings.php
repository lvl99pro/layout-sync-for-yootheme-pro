<?php

declare(strict_types=1);

namespace LayoutSync;

/**
 * The plugin's few settings (spec §8). Stored by the platform outside the theme config they
 * protect: a WordPress option, or the Joomla plugin params. Every value is clamped here, so
 * stored junk can never disable retention or break a save.
 */
final class Settings
{
    public const KEEP_MIN = 5;
    public const KEEP_MAX = 1000;
    public const DAYS_MIN = 1;
    public const DAYS_MAX = 3650;

    public function __construct(
        /** Events kept per item, at least. */
        public readonly int $keep = Retention::KEEP,
        /** Days of events kept, at least. */
        public readonly int $days = Retention::DAYS,
        public readonly bool $clipboard = true,
        public readonly bool $guard = true,
        /** Drop the history tables on uninstall (default: keep them). */
        public readonly bool $deleteOnUninstall = false,
    ) {}

    /** @param array<mixed> $raw stored or posted values; unknown keys are ignored */
    public static function fromArray(array $raw): self
    {
        $int = static fn(string $key, int $default, int $min, int $max): int => is_numeric($raw[$key] ?? null) ? max($min, min($max, (int) $raw[$key])) : $default;
        $bool = static fn(string $key, bool $default): bool => array_key_exists($key, $raw) ? filter_var($raw[$key], FILTER_VALIDATE_BOOLEAN) : $default;

        return new self(
            $int('keep', Retention::KEEP, self::KEEP_MIN, self::KEEP_MAX),
            $int('days', Retention::DAYS, self::DAYS_MIN, self::DAYS_MAX),
            $bool('clipboard', true),
            $bool('guard', true),
            $bool('delete_on_uninstall', false),
        );
    }

    public static function load(Platform $platform): self
    {
        return self::fromArray($platform->loadSettings());
    }

    /** @return array{keep: int, days: int, clipboard: bool, guard: bool, delete_on_uninstall: bool} */
    public function toArray(): array
    {
        return [
            'keep' => $this->keep,
            'days' => $this->days,
            'clipboard' => $this->clipboard,
            'guard' => $this->guard,
            'delete_on_uninstall' => $this->deleteOnUninstall,
        ];
    }
}
