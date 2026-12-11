/*
 * Layout Sync: copy/paste builder nodes between pages and sites.
 *
 * Gestures: hover a node in the builder (section, row, column or element) and press
 * Ctrl/Cmd+C; hover where it should go (any page, any site with this plugin) and press
 * Ctrl/Cmd+V. The node lands after the hovered node of the same level, or at the end of the
 * hovered container one level up. Entry point: a "Clipboard" tab in the builder's
 * "add element" modal (paste an element at the "+" position). A one-time hint tells users.
 *
 * Native `copy`/`paste` events, not the async Clipboard API: no permission prompt, and it works
 * in Firefox and Safari.
 *
 * Risk: the builder's `hoverNode` event only fires for element boxes, so the node under the
 * pointer is found through internal Vue structure (`el.__vue__`, prop `node`, injected
 * `Builder`). If that structure is missing, the clipboard turns itself off and logs one
 * console warning — it never breaks the builder.
 *
 * Pasted JSON comes from another site: it is parsed strictly (known keys, bounded size and
 * depth, no prototype keys) and only ever handed to the builder as data.
 */

const FORMAT = 'layout-sync/clipboard';
const MAX_TEXT = 2_000_000;
const MAX_NODES = 3000;
const MAX_DEPTH = 30;
const TYPE = /^[a-z0-9_-]{1,64}$/i;
const MEDIA = /^(?!https?:|\/\/|data:|#|mailto:|tel:)[^\s"'<>]+\.(jpe?g|png|gif|webp|avif|svg|mp4|webm|ogg|pdf)$/i;
const HINT_KEY = 'layoutSync.clipboardHint';

const site = () => window.yootheme?.customizer?.layoutSyncClipboard ?? {};

let pointer = null; // DOM element under the pointer
let disabled = false;

// ---- helpers -------------------------------------------------------------------------------

function notify(message, status = 'primary') {
    // Read at call time: the customizer replaces `yootheme.uikit` after this module loads.
    const uikit = window.yootheme?.uikit;
    uikit?.notify ? uikit.notify(message, status) : console.info('[layout-sync]', message);
}

function disable(reason) {
    if (disabled) return;
    disabled = true;
    console.warn(`[layout-sync] clipboard turned off: ${reason}`);
}

function insideBuilder(el) {
    return !!el?.closest?.('[class*="yo-builder"]');
}

// Nearest builder node around a DOM element: { node, builder } or null.
function current() {
    for (let el = pointer; el; el = el.parentElement) {
        const vm = el.__vue__;
        const node = vm?.$props?.node;
        const builder = vm?._setupProxy?.Builder;
        if (node?.type && node.type !== 'layout' && typeof builder?.after === 'function') return { node, builder };
    }
    // The pointer is on the builder but no node was found: the internal structure changed.
    if (insideBuilder(pointer) && pointer.closest('.yo-builder-element, [class*="yo-builder-section"]')) {
        disable('builder internals not found (YOOtheme changed its builder?)');
    }
    return null;
}

function isEditing() {
    const el = document.activeElement;
    return !!(el && (el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName))) || !!window.getSelection()?.toString();
}

// Builder depth: section 1, row 2, column 3, element 4, element item 5.
function rank(node) {
    const map = { layout: 0, section: 1, row: 2, column: 3 };
    return node.type in map ? map[node.type] : node.type.endsWith('_item') ? 5 : 4;
}

function title(builder, node) {
    return node.name || builder?.type?.(node)?.title || node.type;
}

function walk(node, fn) {
    fn(node);
    for (const child of node.children ?? []) walk(child, fn);
}

// Rewrite string values in place (deep), e.g. media paths.
function mapStrings(value, fn) {
    if (Array.isArray(value)) return value.map((v) => mapStrings(v, fn));
    if (value && typeof value === 'object') {
        for (const key of Object.keys(value)) value[key] = mapStrings(value[key], fn);
        return value;
    }
    return typeof value === 'string' ? fn(value) : value;
}

function absoluteMedia(node, root) {
    walk(node, (n) => n.props && mapStrings(n.props, (v) => (MEDIA.test(v) ? new URL(v, root).href : v)));
}

function relativeMedia(node, root) {
    walk(node, (n) => n.props && mapStrings(n.props, (v) => (v.startsWith(root) && MEDIA.test(v.slice(root.length)) ? v.slice(root.length) : v)));
}

function newer(a = '', b = '') {
    const pa = String(a).split('.').map(Number);
    const pb = String(b).split('.').map(Number);
    for (let i = 0; i < 2; i++) if ((pa[i] || 0) !== (pb[i] || 0)) return (pa[i] || 0) > (pb[i] || 0);
    return false;
}

const isPlain = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);

/** A clean copy of a node: known keys only, bounded; throws on anything unexpected. */
function cleanNode(raw, depth = 0, count = { n: 0 }) {
    if (!isPlain(raw) || typeof raw.type !== 'string' || !TYPE.test(raw.type)) throw new Error('not a builder node');
    if (depth > MAX_DEPTH || ++count.n > MAX_NODES) throw new Error('too large');

    const node = { type: raw.type };
    if (typeof raw.name === 'string' && raw.name) node.name = raw.name.slice(0, 200);
    // YOOtheme stores empty objects from PHP as `[]`.
    const object = (value, what) => {
        if (Array.isArray(value) && !value.length) return {};
        if (!isPlain(value)) throw new Error(`invalid ${what}`);
        return value;
    };
    if (raw.props !== undefined) node.props = object(raw.props, 'props');
    if (raw.source !== undefined) node.source = object(raw.source, 'source');
    if (raw.children !== undefined) {
        if (!Array.isArray(raw.children)) throw new Error('invalid children');
        node.children = raw.children.map((child) => cleanNode(child, depth + 1, count));
    }
    return node;
}

/** The envelope from clipboard text, or null when the text is not ours (or is malformed). */
function parse(text) {
    if (typeof text !== 'string' || !text.startsWith('{') || text.length > MAX_TEXT || !text.includes(FORMAT)) return null;
    try {
        // Drop prototype-related keys while parsing.
        const data = JSON.parse(text, (key, value) => (key === '__proto__' || key === 'constructor' || key === 'prototype' ? undefined : value));
        if (!isPlain(data) || data.format !== FORMAT || data.v !== 1) return null;
        return {
            yootheme: typeof data.yootheme === 'string' ? data.yootheme : '',
            source: typeof data.source === 'string' && /^https?:\/\//.test(data.source) ? data.source : '',
            node: cleanNode(data.node),
        };
    } catch {
        return null;
    }
}

function envelope(node) {
    const copy = cleanNode(JSON.parse(JSON.stringify(node)));
    const root = site().root || `${location.origin}/`;
    absoluteMedia(copy, root);
    return { format: FORMAT, v: 1, yootheme: site().version, source: root, node: copy };
}

/** Checks a pasted node against this site; returns an error message or ''. */
async function checkPaste(builder, data) {
    const unknown = new Set();
    walk(data.node, (n) => builder.exists(n) || unknown.add(n.type));
    if (unknown.size) return `Cannot paste: this site has no ${[...unknown].join(', ')} element.`;

    if (newer(data.yootheme, site().version)) {
        const ok = await (window.UIkit?.modal?.confirm
            ? window.UIkit.modal.confirm(`Copied from YOOtheme ${data.yootheme}; this site runs ${site().version}. Paste anyway?`).then(() => true, () => false)
            : Promise.resolve(window.confirm(`Copied from YOOtheme ${data.yootheme}; this site runs ${site().version}. Paste anyway?`)));
        if (!ok) return 'Paste cancelled.';
    }
    return '';
}

function afterPaste(builder, data) {
    let bound = 0;
    walk(data.node, (n) => n.source && bound++);
    const from = data.source && data.source !== site().root ? ` from ${new URL(data.source).host}` : '';
    notify(`Pasted: ${title(builder, data.node)}${from}`, 'success');
    if (bound) notify(`${bound} dynamic content binding(s) came along; check they match this site.`, 'warning');
}

function prepare(data) {
    if (site().root) relativeMedia(data.node, site().root);
    return data.node;
}

function placement(builder, target, node) {
    const want = rank(node);
    let at = target;
    while (at && rank(at) > want) at = builder.parent(at);
    if (at && rank(at) === want) return () => builder.after(at, node);
    if (at && rank(at) === want - 1) return () => builder.append(at, node);
    return null;
}

// ---- gestures ------------------------------------------------------------------------------

function onCopy(event) {
    if (disabled || isEditing()) return;
    const hovered = current();
    if (!hovered) return;
    const { node, builder } = hovered;

    try {
        event.clipboardData.setData('text/plain', JSON.stringify(envelope(node)));
    } catch (e) {
        return notify(`Cannot copy: ${e.message}`, 'danger');
    }
    event.preventDefault();
    notify(`Copied: ${title(builder, node)}`, 'success');
}

async function onPaste(event) {
    if (disabled || isEditing()) return;
    const data = parse(event.clipboardData?.getData('text/plain') ?? '');
    if (!data) return;
    event.preventDefault();

    const hovered = current();
    if (!hovered) return notify('Hover over the place to paste, then press Ctrl/Cmd+V.', 'warning');
    const { node: target, builder } = hovered;

    const error = await checkPaste(builder, data);
    if (error) return notify(error, 'warning');

    const insert = placement(builder, target, data.node);
    if (!insert) return notify(`${title(builder, data.node)} cannot go inside ${title(builder, target)}.`, 'warning');

    const node = prepare(data);
    insert();
    afterPaste(builder, { ...data, node });
}

function onPointerOver(event) {
    pointer = event.target;
    if (!disabled && insideBuilder(pointer) && !localStorage.getItem(HINT_KEY)) {
        localStorage.setItem(HINT_KEY, '1');
        notify('Tip: hover any section, row or element and press Ctrl/Cmd+C to copy it. Paste it with Ctrl/Cmd+V on any page or site with Layout Sync.');
    }
}

// ---- "Clipboard" tab in the add-element modal ----------------------------------------------

const ClipboardTab = {
    props: { builder: Object },
    data: () => ({ data: null, error: '' }),
    mounted() {
        this.$refs.zone?.focus();
    },
    methods: {
        async onZonePaste(event) {
            event.preventDefault();
            this.error = '';
            const data = parse(event.clipboardData?.getData('text/plain') ?? '');
            if (!data) {
                this.data = null;
                this.error = 'The clipboard holds no Layout Sync copy. Copy a node with Ctrl/Cmd+C first.';
                return;
            }
            this.data = data;
        },
        async insert() {
            const { data, builder } = this;
            if (rank(data.node) !== 4) {
                this.error = `${title(builder, data.node)} is not an element: close this and paste it in the builder by hovering where it should go and pressing Ctrl/Cmd+V.`;
                return;
            }
            const error = await checkPaste(builder, data);
            if (error) {
                this.error = error;
                return;
            }
            const node = prepare(data);
            this.$emit('resolve', node);
            afterPaste(builder, { ...data, node });
        },
    },
    render(h) {
        const children = [
            h(
                'textarea',
                {
                    ref: 'zone',
                    class: 'uk-textarea uk-text-center',
                    attrs: { rows: 3, readonly: true, 'aria-label': 'Paste area', 'data-layout-sync-paste': '', placeholder: 'Click here and press Ctrl/Cmd+V to paste an element copied with Layout Sync (from this or another site).' },
                    on: { paste: this.onZonePaste },
                },
                [],
            ),
        ];
        if (this.error) children.push(h('p', { class: 'uk-text-danger', attrs: { 'data-layout-sync-paste-error': '' } }, this.error));
        if (this.data) {
            const from = this.data.source && this.data.source !== site().root ? ` · ${new URL(this.data.source).host}` : '';
            children.push(
                h('div', { class: 'uk-flex uk-flex-middle uk-margin' }, [
                    h('div', { class: 'uk-flex-1' }, `${title(this.builder, this.data.node)}${from}`),
                    h('button', { class: 'uk-button uk-button-primary', attrs: { type: 'button', 'data-layout-sync-insert': '' }, on: { click: this.insert } }, 'Insert'),
                ]),
            );
        }
        return h('div', children);
    },
};

function registerTab() {
    // The event bus lives on every Vue instance ($events); wait until the customizer has mounted.
    let tries = 0;
    const timer = setInterval(() => {
        const vm = document.querySelector('.yo-sidebar, #customizer, body > div')?.__vue__ ?? [...document.querySelectorAll('div')].find((el) => el.__vue__)?.__vue__;
        const bus = vm?.$events;
        if (typeof bus?.on === 'function') {
            clearInterval(timer);
            bus.on('elementsModalTabs', ({ result = [] } = {}) => (disabled ? result : [...result, { name: 'clipboard', component: ClipboardTab }]));
        } else if (++tries > 60) {
            clearInterval(timer);
            console.warn('[layout-sync] customizer event bus not found; the Clipboard tab is off (Ctrl/Cmd+C/V still work).');
        }
    }, 500);
}

document.addEventListener('pointerover', onPointerOver, true);
document.addEventListener('copy', onCopy);
document.addEventListener('paste', onPaste);
registerTab();
