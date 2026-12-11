<?php

declare(strict_types=1);

use LayoutSync\ConflictGuard;
use LayoutSync\Listener\ConfigSaveListener;
use LayoutSync\Settings;
use LayoutSync\Tests\Support\MemoryPlatform;

it('falls back to defaults for junk values', function () {
    $s = Settings::fromArray(['keep' => 'abc', 'days' => null, 'clipboard' => 'nope', 'guard' => []]);

    expect($s->keep)->toBe(50)->and($s->days)->toBe(90)->and($s->clipboard)->toBeFalse()->and($s->guard)->toBeFalse();
});

it('accepts the strings Joomla params and forms send', function () {
    $s = Settings::fromArray(['keep' => '20', 'clipboard' => '0', 'guard' => '1', 'delete_on_uninstall' => '1']);

    expect($s->keep)->toBe(20)->and($s->clipboard)->toBeFalse()->and($s->guard)->toBeTrue()->and($s->deleteOnUninstall)->toBeTrue();
});

it('does not refuse a stale tab when the guard is turned off, and still strips the token', function () {
    $platform = new MemoryPlatform();
    $platform->settings = ['guard' => false];
    $values = ['a' => 1, ConflictGuard::TOKEN_KEY => ['base' => 'stale', 'tab' => 't1']];

    expect((new ConfigSaveListener($platform))->handle($values))->toBe(['a' => 1]);
});
