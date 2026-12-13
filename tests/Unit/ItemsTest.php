<?php

declare(strict_types=1);

use LayoutSync\Items;
use LayoutSync\Kind;
use LayoutSync\PageLayout;

it('splits a config write into changed top-level groups', function () {
    $changes = Items::config(
        ['header' => ['layout' => 'a'], 'site' => ['x' => 1], 'gone' => 1],
        ['header' => ['layout' => 'b'], 'site' => ['x' => 1], 'new' => 2],
    );

    expect(array_map(fn($c) => [$c->item, $c->action()], $changes))
        ->toBe([['header', 'changed'], ['gone', 'deleted'], ['new', 'added']])
        ->and($changes[0]->kind)->toBe(Kind::ConfigGroup);
});

it('never versions the API key or the tab token', function () {
    $changes = Items::config(['yootheme_apikey' => 'a'], ['yootheme_apikey' => 'b', 'layout_sync' => ['base' => 'x']]);

    expect($changes)->toBe([]);
});

it('never versions credentials stored in the config, by key name', function () {
    $changes = Items::config(['header' => 1], ['header' => 2, 'mailchimp_api' => 'k-1', 'cmonitor_api' => 'k-2', 'smtp_password' => 'p', 'x_token' => 't', 'bypass' => 1, 'compass' => 1]);

    expect(array_map(fn($c) => $c->item, $changes))->toBe(['header', 'bypass', 'compass'])
        ->and(Items::isSecret('13:mailchimp_api'))->toBeTrue()
        ->and(Items::isSecret('api_docs'))->toBeFalse()
        ->and(Items::isSecret('scripts'))->toBeFalse();
});

it('splits a storage write into template and library items, named by their name field', function () {
    $changes = Items::storage(
        ['templates' => ['t1' => ['name' => 'Blog']], 'library' => ['l1' => ['name' => 'Hero', 'v' => 1]]],
        ['templates' => ['t1' => ['name' => 'Blog']], 'library' => ['l1' => ['name' => 'Hero', 'v' => 2], 'l2' => ['v' => 3]]],
    );

    expect(array_map(fn($c) => [$c->kind, $c->item, $c->name, $c->action()], $changes))->toBe([
        [Kind::Library, 'l1', 'Hero', 'changed'],
        [Kind::Library, 'l2', 'l2', 'added'],
    ]);
});

it('records a page only when its builder layout changed', function () {
    $l = ['type' => 'layout', 'children' => []];

    expect(Items::page('5', 'Home', $l, $l))->toBe([])
        ->and(Items::page('5', 'Home', null, $l)[0]->action())->toBe('added');
});

it('extracts the builder layout from a page body', function () {
    $json = '{"type":"layout","children":[{"type":"section"}]}';

    expect(PageLayout::extract("<p>intro</p>\n<!--more-->\n<!-- {$json} -->"))->toBe(json_decode($json, true))
        ->and(PageLayout::extract('<p>no builder</p>'))->toBeNull()
        ->and(PageLayout::extract('<!-- {"type":"other"} -->'))->toBeNull()
        ->and(PageLayout::extract('<!-- {broken -->'))->toBeNull();
});
