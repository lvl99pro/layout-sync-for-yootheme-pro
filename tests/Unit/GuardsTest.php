<?php

declare(strict_types=1);

use LayoutSync\ConflictGuard;
use LayoutSync\Event;
use LayoutSync\Kind;
use LayoutSync\Retention;
use LayoutSync\WipeGuard;

describe('ConflictGuard', function () {
    it('accepts a tab whose base is still live', function () {
        $t = ConflictGuard::token('h1');
        expect(ConflictGuard::accepts($t, 'h1', null))->toBeTrue();
    });

    it('refuses a stale tab', function () {
        $t = ConflictGuard::token('h1');
        expect(ConflictGuard::accepts($t, 'h2', ['tab' => 'someone-else', 'hash' => 'h2']))->toBeFalse();
    });

    it('accepts a second save from the tab that wrote last', function () {
        $t = ConflictGuard::token('h1');
        expect(ConflictGuard::accepts($t, 'h2', ['tab' => $t['tab'], 'hash' => 'h2']))->toBeTrue();
    });

    it('refuses the last writer when the config moved again since', function () {
        $t = ConflictGuard::token('h1');
        expect(ConflictGuard::accepts($t, 'h3', ['tab' => $t['tab'], 'hash' => 'h2']))->toBeFalse();
    });

    it('accepts tokenless and malformed saves', function () {
        expect(ConflictGuard::accepts(null, 'h', null))->toBeTrue()
            ->and(ConflictGuard::accepts('junk', 'h', null))->toBeTrue()
            ->and(ConflictGuard::accepts(['base' => 5], 'h', null))->toBeTrue();
    });

    it('gives each tab its own id', function () {
        expect(ConflictGuard::token('h')['tab'])->not->toBe(ConflictGuard::token('h')['tab']);
    });
});

describe('WipeGuard', function () {
    it('flags emptying a map', fn() => expect(WipeGuard::isWipe(['a' => 1], []))->toBeTrue());
    it('flags removing half or more of 4+ items', fn() => expect(WipeGuard::isWipe(['a' => 1, 'b' => 1, 'c' => 1, 'd' => 1], ['a' => 1, 'b' => 1]))->toBeTrue());
    it('ignores small housekeeping', fn() => expect(WipeGuard::isWipe(['a' => 1, 'b' => 1, 'c' => 1], ['a' => 1]))->toBeFalse());
    it('ignores ordinary deletes', fn() => expect(WipeGuard::isWipe(['a' => 1, 'b' => 1, 'c' => 1, 'd' => 1], ['a' => 1, 'b' => 1, 'c' => 1]))->toBeFalse());
    it('ignores an empty map staying empty', fn() => expect(WipeGuard::isWipe([], []))->toBeFalse());
});

describe('Retention', function () {
    $day = 86400;
    $now = 1000 * $day;
    $event = static fn(int $id, int $age, ?string $label = null) => new Event($id, Kind::Library, 'l1', 'n', 'changed', 1, null, $now - $age * $day, 'a', 'b', 'g', $label);

    it('keeps the newest N and the last D days, prunes the rest', function () use ($event) {
        $events = [];
        for ($i = 1; $i <= 6; $i++) {
            $events[] = $event($i, 100 + (6 - $i)); // all older than 90 days; id 6 is newest
        }
        $events[] = $event(7, 5); // recent

        // Newest 3 = ids 7, 6, 5; id 7 is also recent. Older ones expire.
        expect(Retention::expired($events, 1000 * 86400, 3, 90))->toBe([4, 3, 2, 1]);
    });

    it('never prunes labelled versions', function () use ($event) {
        expect(Retention::expired([$event(1, 1), $event(2, 500, 'Before redesign'), $event(3, 600)], 1000 * 86400, 1, 90))->toBe([3]);
    });
});
