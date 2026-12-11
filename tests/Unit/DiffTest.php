<?php

declare(strict_types=1);

use LayoutSync\Diff;

$tree = static fn(string $text, string $name = 'Panel') => [
    'name' => $name,
    'layout' => ['type' => 'layout', 'children' => [
        ['type' => 'section', 'props' => [], 'children' => [
            ['type' => 'row', 'children' => [
                ['type' => 'column', 'children' => [
                    ['type' => 'headline', 'props' => ['content' => $text]],
                ]],
            ]],
        ]],
    ]],
];

it('labels a changed prop the way the builder shows the tree, without a layout prefix', function () use ($tree) {
    $diff = Diff::compute($tree('Hello v2'), $tree('Hello v1'));

    expect($diff['total'])->toBe(1)
        ->and($diff['changes'][0])->toBe([
            'label' => 'Section 1 › Row 1 › Column 1 › Headline 1 · content',
            'op' => 'changed',
            'before' => 'Hello v2',
            'after' => 'Hello v1',
        ]);
});

it('uses element titles from YOOtheme when given', function () use ($tree) {
    $diff = Diff::compute($tree('a'), $tree('b'), 50, ['headline' => 'Heading']);

    expect($diff['changes'][0]['label'])->toBe('Section 1 › Row 1 › Column 1 › Heading 1 · content');
});

it('reports added and removed elements as whole elements', function () {
    $col = static fn(array $kids) => ['type' => 'column', 'children' => $kids];
    $h = ['type' => 'headline', 'props' => ['content' => 'x']];
    $diff = Diff::compute($col([$h]), $col([$h, ['type' => 'button', 'props' => []]]));

    expect($diff['changes'])->toBe([['label' => 'Button 1', 'op' => 'added', 'before' => '', 'after' => 'Button 1']]);
});

it('shows a custom node name', function () {
    $s = static fn(string $c) => ['type' => 'layout', 'children' => [['type' => 'section', 'name' => 'Hero', 'props' => ['style' => $c]]]];

    expect(Diff::compute($s('default'), $s('muted'))['changes'][0]['label'])->toBe('Section “Hero” · style');
});

it('diffs plain keyed values (settings groups)', function () {
    $diff = Diff::compute(['layout' => 'stacked', 'sticky' => true], ['layout' => 'horizontal']);

    expect(array_column($diff['changes'], 'label'))->toBe(['layout', 'sticky'])
        ->and($diff['changes'][1]['op'])->toBe('removed');
});

it('strips markup and truncates long values', function () {
    $diff = Diff::compute(['t' => '<p>' . str_repeat('a', 200) . '</p>'], ['t' => 'b']);

    expect(mb_strlen($diff['changes'][0]['before']))->toBe(90)
        ->and($diff['changes'][0]['before'])->not->toContain('<p>');
});

it('caps the number of changes but reports the total', function () {
    $a = array_fill_keys(range(1, 80), 'x');
    $diff = Diff::compute($a, array_fill_keys(range(1, 80), 'y'), 50);

    expect($diff['changes'])->toHaveCount(50)->and($diff['total'])->toBe(80);
});

it('reports nothing for equal values', function () use ($tree) {
    expect(Diff::compute($tree('a'), $tree('a')))->toBe(['changes' => [], 'total' => 0]);
});
