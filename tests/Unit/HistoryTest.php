<?php

declare(strict_types=1);

use LayoutSync\Change;
use LayoutSync\History;
use LayoutSync\Kind;
use LayoutSync\Restorer;
use LayoutSync\Tests\Support\MemoryStore;
use LayoutSync\Tests\Support\MemoryTarget;

beforeEach(function () {
    $this->store = new MemoryStore();
    $this->history = new History($this->store);
    $this->history->setClock(fn() => 1_000_000);
    $this->site = new MemoryTarget($this->history);
});

it('records one event per change, all in one group', function () {
    $events = $this->history->record([
        new Change(Kind::ConfigGroup, 'header', 'header', ['a' => 1], ['a' => 2]),
        new Change(Kind::ConfigGroup, 'menu', 'menu', null, ['m' => 1]),
    ], 3, 'tab1');

    expect($events)->toHaveCount(2)
        ->and($events[0]->groupId)->toBe($events[1]->groupId)
        ->and([$events[0]->action, $events[1]->action])->toBe(['changed', 'added'])
        ->and($events[1]->beforeHash)->toBeNull()
        ->and($events[0]->tab)->toBe('tab1')
        ->and($this->history->value($events[0]->afterHash))->toBe(['a' => 2]);
});

it('stores equal content once, but keeps every event (no hidden events)', function () {
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero', 'v' => 1]);
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero', 'v' => 2]);
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero', 'v' => 1]);

    expect($this->store->events)->toHaveCount(3)
        ->and($this->store->blobs)->toHaveCount(2);
});

it('records a wipe of the library as a whole-map event', function () {
    $lib = ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4];
    $events = $this->history->storage(['library' => $lib], ['library' => ['a' => 1]], 3);

    $wiped = array_values(array_filter($events, fn($e) => $e->action === 'wiped'));
    expect($wiped)->toHaveCount(1)
        ->and($wiped[0]->kind)->toBe(Kind::Storage)
        ->and($this->history->value($wiped[0]->beforeHash))->toBe($lib)
        ->and(count($events))->toBe(4); // 3 deleted items + the wipe
});

it('restores a version, records it as `restored`, and can undo the restore', function () {
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero', 'v' => 1]);
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero', 'v' => 2]);
    $restorer = new Restorer($this->store, $this->history, $this->site);
    $first = array_key_first($this->store->events);

    $restored = $restorer->restore($first, 9);

    expect($this->site->read(Kind::Library, 'l1'))->toBe(['name' => 'Hero', 'v' => 1])
        ->and($restored?->action)->toBe('restored')
        ->and($restored?->authorId)->toBe(9)
        ->and($this->store->events)->toHaveCount(3) // the write inside the restore was muted
        ->and($restorer->restore($restored->id, 9, 'before'))->not->toBeNull()
        ->and($this->site->read(Kind::Library, 'l1'))->toBe(['name' => 'Hero', 'v' => 2]);
});

it('restores a deleted item from the `before` side', function () {
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero']);
    $this->site->write(Kind::Library, 'l1', null);
    $deleted = array_key_last($this->store->events);
    $restorer = new Restorer($this->store, $this->history, $this->site);

    expect($this->store->events[$deleted]->action)->toBe('deleted');
    $restorer->restore($deleted, 1, 'before');
    expect($this->site->read(Kind::Library, 'l1'))->toBe(['name' => 'Hero']);
});

it('previews a restore as a diff from the live value', function () {
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero v1']);
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero v2']);
    $preview = (new Restorer($this->store, $this->history, $this->site))->preview(array_key_first($this->store->events));

    expect($preview['changes'])->toBe([['label' => 'name', 'op' => 'changed', 'before' => 'Hero v2', 'after' => 'Hero v1']]);
});

it('does nothing when the item already has that value', function () {
    $this->site->write(Kind::Library, 'l1', ['v' => 1]);
    $restorer = new Restorer($this->store, $this->history, $this->site);

    expect($restorer->restore(array_key_first($this->store->events), 1))->toBeNull()
        ->and($this->store->events)->toHaveCount(1);
});

it('rejects an unknown event or side', function () {
    $restorer = new Restorer($this->store, $this->history, $this->site);
    expect(fn() => $restorer->restore(99, 1))->toThrow(InvalidArgumentException::class);
    $this->site->write(Kind::Library, 'l1', ['v' => 1]);
    expect(fn() => $restorer->restore(1, 1, 'sideways'))->toThrow(InvalidArgumentException::class);
});
