// Unit tests for assets/clipboard.js (node --test). The asset is a browser script, so it runs in
// a vm context with minimal stand-ins for document, window and localStorage; its top-level
// function declarations become properties of that context.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const SOURCE = readFileSync(new URL('../../modules/layoutsync/assets/clipboard.js', import.meta.url), 'utf8');
const XSS = '<img src=x onerror=alert(1)>';

function load({ notify = [], confirms = [], storageThrows = false } = {}) {
    const listeners = {};
    const window = {
        yootheme: {
            customizer: { layoutSyncClipboard: { version: '5.0.58', root: 'https://target.test/' } },
            uikit: { notify: (message, status) => notify.push({ message, status }) },
        },
        UIkit: { modal: { confirm: (message) => (confirms.push(message), Promise.resolve()) } },
        getSelection: () => ({ toString: () => '' }),
    };
    const context = {
        window,
        console: { info() {}, warn() {}, error() {} },
        location: { origin: 'https://target.test' },
        localStorage: {
            getItem() {
                if (storageThrows) throw new Error('SecurityError');
                return null;
            },
            setItem() {
                if (storageThrows) throw new Error('SecurityError');
            },
        },
        document: {
            addEventListener: (name, fn) => (listeners[name] = fn),
            querySelector: () => null,
            querySelectorAll: () => [],
            activeElement: null,
        },
        setInterval: () => 0,
        clearInterval() {},
        URL,
    };
    vm.createContext(context);
    vm.runInContext(SOURCE, context);
    return { ctx: context, listeners, notify, confirms };
}

const envelope = (node, extra = {}) => JSON.stringify({ format: 'layout-sync/clipboard', v: 1, yootheme: '5.0.58', source: 'https://source.test/', node, ...extra });

// A builder stub with the methods the clipboard probes.
function builder(types = ['section', 'row', 'column', 'headline', 'list', 'list_item']) {
    const calls = [];
    return {
        calls,
        types,
        exists: (n) => n.type in Object.fromEntries(types.map((t) => [t, 1])),
        after: (at, node) => calls.push(['after', at.type, node.type]),
        append: (at, node) => calls.push(['append', at.type, node.type]),
        parent: (n) => n.parent ?? null,
        type: () => null,
    };
}

test('esc escapes every HTML-significant character', () => {
    const { ctx } = load();
    assert.equal(ctx.esc(`${XSS}"'&`), '&lt;img src=x onerror=alert(1)&gt;&quot;&#39;&amp;');
});

test('notifications are escaped: a pasted node name cannot inject HTML', () => {
    const notify = [];
    const { ctx } = load({ notify });
    const data = ctx.parse(envelope({ type: 'section', name: XSS }));
    ctx.afterPaste(builder(), data);
    assert.equal(notify.length, 1);
    assert.ok(!notify[0].message.includes('<img'), notify[0].message);
    assert.ok(notify[0].message.includes('&lt;img'));
});

test('a non-version yootheme string is dropped, so no dialog shows attacker HTML', async () => {
    const confirms = [];
    const { ctx } = load({ confirms });
    const data = ctx.parse(envelope({ type: 'section' }, { yootheme: `9.0${XSS}` }));
    assert.equal(data.yootheme, '');
    assert.equal(await ctx.checkPaste(builder(), data), '');
    assert.equal(confirms.length, 0);
});

test('a newer valid version asks first, with escaped text', async () => {
    const confirms = [];
    const { ctx } = load({ confirms });
    const data = ctx.parse(envelope({ type: 'section' }, { yootheme: '5.1.0-beta.2' }));
    assert.equal(data.yootheme, '5.1.0-beta.2');
    await ctx.checkPaste(builder(), data);
    assert.equal(confirms.length, 1);
    assert.match(confirms[0], /^Copied from YOOtheme 5\.1\.0-beta\.2; this site runs 5\.0\.58/);
});

test('the source must be an http(s) URL', () => {
    const { ctx } = load();
    assert.equal(ctx.parse(envelope({ type: 'section' }, { source: 'http://' })).source, '');
    assert.equal(ctx.parse(envelope({ type: 'section' }, { source: 'javascript:alert(1)' })).source, '');
    assert.equal(ctx.parse(envelope({ type: 'section' }, { source: 'https://a.test/x/' })).source, 'https://a.test/x/');
});

test('inherited and layout type names are refused', () => {
    const { ctx } = load();
    for (const type of ['constructor', 'toString', 'valueOf', 'hasOwnProperty', 'layout']) {
        assert.equal(ctx.parse(envelope({ type })), null, type);
    }
});

test('prototype keys are dropped while parsing', () => {
    const { ctx } = load();
    const data = ctx.parse('{"format":"layout-sync/clipboard","v":1,"node":{"type":"section","props":{"__proto__":{"polluted":1},"a":1}}}');
    assert.deepEqual(Object.keys(data.node.props), ['a']);
    assert.equal({}.polluted, undefined);
});

test('size, depth and props nesting are bounded', () => {
    const { ctx } = load();
    let deep = { type: 'section' };
    for (let i = 0; i < 40; i++) deep = { type: 'row', children: [deep] };
    assert.equal(ctx.parse(envelope(deep)), null);

    let props = {};
    for (let i = 0; i < 30; i++) props = { a: props };
    assert.equal(ctx.parse(envelope({ type: 'section', props })), null);

    assert.equal(ctx.parse(envelope({ type: 'section', props: 'x' })), null);
    assert.equal(Object.keys(ctx.parse(envelope({ type: 'section', props: [] })).node.props).length, 0);
});

test('an element item pastes only into its own element type', () => {
    const { ctx } = load();
    const b = builder();
    const item = { type: 'list_item' };
    assert.equal(ctx.placement(b, { type: 'headline' }, item), null);
    ctx.placement(b, { type: 'list' }, item)();
    ctx.placement(b, { type: 'list_item' }, item)();
    assert.deepEqual(b.calls, [['append', 'list', 'list_item'], ['after', 'list_item', 'list_item']]);
});

test('blocked localStorage does not throw on pointer moves', () => {
    const { listeners } = load({ storageThrows: true });
    assert.doesNotThrow(() => listeners.pointerover({ target: { closest: () => ({}) } }));
});
