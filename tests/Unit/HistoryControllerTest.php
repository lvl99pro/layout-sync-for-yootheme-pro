<?php

declare(strict_types=1);

use LayoutSync\Change;
use LayoutSync\History;
use LayoutSync\Http\HistoryController as C;
use LayoutSync\Kind;
use LayoutSync\Restorer;
use LayoutSync\Tests\Support\MemoryPlatform;
use LayoutSync\Tests\Support\MemoryStore;
use LayoutSync\Tests\Support\MemoryTarget;
use YOOtheme\Http\Request;
use YOOtheme\Http\Response;

beforeEach(function () {
    $this->store = new MemoryStore();
    $this->history = new History($this->store);
    $this->history->setClock(fn() => time());
    $this->site = new MemoryTarget($this->history);
    $this->platform = new MemoryPlatform();
    $this->restorer = new Restorer($this->store, $this->history, $this->site);
    $this->call = fn(string $route, array $params) => match ($route) {
        'history' => C::history(new Request($params), new Response(), $this->store, $this->platform),
        'preview' => C::preview(new Request($params), new Response(), $this->restorer, $this->store, $this->platform),
        'restore' => C::restore(new Request($params), new Response(), $this->restorer, $this->store, $this->platform),
        'label' => C::label(new Request($params), new Response(), $this->store, $this->platform),
        'settings' => C::settings(new Request($params), new Response(), $this->platform),
        'saveSettings' => C::saveSettings(new Request($params), new Response(), $this->platform),
    };
});

it('groups the events of one save, newest first, with author names', function () {
    $this->history->record([
        new Change(Kind::ConfigGroup, 'header', 'header', ['a' => 1], ['a' => 2]),
        new Change(Kind::ConfigGroup, 'menu', 'menu', null, ['m' => 1]),
    ], 1);
    $this->history->record([new Change(Kind::Library, 'l1', 'Hero', null, ['name' => 'Hero'])], 2);

    $data = ($this->call)('history', [])->data;

    expect($data['groups'])->toHaveCount(2)
        ->and($data['groups'][0]['authorName'])->toBe('Editor')
        ->and($data['groups'][0]['events'][0]['name'])->toBe('Hero')
        ->and(array_column($data['groups'][1]['events'], 'item'))->toBe(['menu', 'header'])
        ->and($data['more'])->toBeFalse()
        ->and($data['wiped'])->toBeNull();
});

it('filters by kind and author, and ignores malformed filters', function () {
    $this->history->record([new Change(Kind::ConfigGroup, 'header', 'header', null, ['a' => 1])], 1);
    $this->history->record([new Change(Kind::Library, 'l1', 'Hero', null, ['name' => 'Hero'])], 2);

    $byKind = ($this->call)('history', ['kind' => 'library'])->data['groups'];
    $byAuthor = ($this->call)('history', ['author' => '1'])->data['groups'];
    $junk = ($this->call)('history', ['kind' => 'nope', 'author' => '1 OR 1=1', 'offset' => '-5'])->data['groups'];

    expect($byKind)->toHaveCount(1)->and($byKind[0]['events'][0]['item'])->toBe('l1')
        ->and($byAuthor)->toHaveCount(1)->and($byAuthor[0]['events'][0]['item'])->toBe('header')
        ->and($junk)->toHaveCount(2);
});

it('defaults a restore of a deleted item to the version before the delete', function () {
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero']);
    $this->site->write(Kind::Library, 'l1', null);
    $deleted = $this->store->query(Kind::Library, 'l1', 1)[0];

    $preview = ($this->call)('preview', ['id' => (string) $deleted->id])->data;
    $restore = ($this->call)('restore', ['id' => $deleted->id]);

    expect($preview['side'])->toBe('before')
        ->and($preview['total'])->toBeGreaterThan(0)
        ->and($restore->data['restored']['action'])->toBe('restored')
        ->and($this->site->read(Kind::Library, 'l1'))->toBe(['name' => 'Hero']);
});

it('refuses without rights, for unknown events and for an invalid side', function () {
    $page = $this->history->record([new Change(Kind::Page, '7', 'Home', null, ['type' => 'layout'])], 1)[0];

    $this->platform->restorePages = false;
    expect(($this->call)('restore', ['id' => $page->id])->status)->toBe(403)
        ->and(($this->call)('restore', ['id' => 999])->status)->toBe(404)
        ->and(($this->call)('restore', ['id' => 'x'])->status)->toBe(404)
        ->and(($this->call)('preview', ['id' => $page->id, 'side' => 'sideways'])->status)->toBe(400);

    $this->platform->view = false;
    expect(($this->call)('history', [])->status)->toBe(403)
        ->and(($this->call)('label', ['id' => $page->id, 'label' => 'x'])->status)->toBe(403);
});

it('names a version and clears the name', function () {
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero']);
    $id = $this->store->query()[0]->id;

    ($this->call)('label', ['id' => $id, 'label' => '  Before the redesign  ']);
    expect($this->store->get($id)->label)->toBe('Before the redesign');

    ($this->call)('label', ['id' => $id, 'label' => '']);
    expect($this->store->get($id)->label)->toBeNull();
});

it('shows the wipe banner for a recent wipe until it is restored', function () {
    foreach (['a', 'b', 'c', 'd'] as $id) {
        $this->site->write(Kind::Library, $id, ['name' => strtoupper($id)]);
    }
    $this->history->storage(['library' => ['a' => [], 'b' => [], 'c' => [], 'd' => []]], ['library' => []], 1);

    $wiped = ($this->call)('history', [])->data['wiped'];
    expect($wiped['action'])->toBe('wiped')->and($wiped['side'])->toBe('before');
});

it('keeps only well-formed element titles for the diff labels', function () {
    $this->site->write(Kind::Library, 'l1', ['type' => 'layout', 'children' => [['type' => 'headline', 'props' => ['content' => 'A']]]]);
    $this->site->write(Kind::Library, 'l1', ['type' => 'layout', 'children' => [['type' => 'headline', 'props' => ['content' => 'B']]]]);
    $first = $this->store->query(Kind::Library, 'l1')[1];

    $changes = ($this->call)('preview', ['id' => $first->id, 'titles' => ['headline' => 'Heading', '<script>' => 'x', 'n' => 5]])->data['changes'];

    expect($changes[0]['label'])->toContain('Heading 1');
});

it('reads defaults, saves clamped settings, and keeps keys that were not posted', function () {
    expect(($this->call)('settings', [])->data)->toBe(['keep' => 50, 'days' => 90, 'clipboard' => true, 'guard' => true, 'delete_on_uninstall' => false]);

    $saved = ($this->call)('saveSettings', ['settings' => ['keep' => '99999', 'days' => '-3', 'clipboard' => false, 'evil' => 'x']])->data;
    expect($saved)->toBe(['keep' => 1000, 'days' => 1, 'clipboard' => false, 'guard' => true, 'delete_on_uninstall' => false])
        ->and($this->platform->settings)->not->toHaveKey('evil');

    $again = ($this->call)('saveSettings', ['settings' => ['guard' => 'false']])->data;
    expect($again['clipboard'])->toBeFalse()->and($again['guard'])->toBeFalse()->and($again['keep'])->toBe(1000);

    expect(($this->call)('saveSettings', ['settings' => 'x'])->status)->toBe(400);
    $this->platform->view = false;
    expect(($this->call)('saveSettings', ['settings' => ['keep' => 5]])->status)->toBe(403);
});

it('prunes with the stored retention settings', function () {
    $this->history->setClock(fn() => 1_000);
    foreach (range(1, 8) as $v) {
        $this->site->write(Kind::Library, 'l1', ['name' => 'Hero', 'v' => $v]);
    }
    $this->platform->settings = ['keep' => 5, 'days' => 1];

    expect(LayoutSync\Retention::run($this->store, $this->platform, 1_000 + 2 * 86400))->toBe(3)
        ->and($this->store->query(Kind::Library, 'l1'))->toHaveCount(5);
});
