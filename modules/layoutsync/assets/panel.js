/*
 * Layout Sync: "Settings > History" panel (field type `layout-sync-history`).
 *
 * Loaded as a module after YOOtheme's customizer script, which exposes the field registry
 * (window.$fields) and the HTTP client (window.yootheme.http: route + CSRF header).
 * Vue 2.7 runtime only (no template compiler), hence render functions.
 *
 * History data (names, values) comes from the site's users: it is only ever set as text
 * (Vue text nodes, `textContent`), never as HTML.
 */

const registry = window.$fields;

const KIND = {
    'config-group': 'Setting',
    template: 'Template',
    library: 'Library',
    page: 'Page',
    storage: 'All templates & library',
};

const ACTION = {
    added: 'added',
    changed: 'changed',
    deleted: 'deleted',
    restored: 'restored',
    wiped: 'many items removed',
};

const PERIODS = [
    ['', 'Any time'],
    ['1', 'Last 24 hours'],
    ['7', 'Last 7 days'],
    ['30', 'Last 30 days'],
];

// Read at call time: YOOtheme replaces window.yootheme.uikit while the customizer starts.
const yoo = () => window.yootheme ?? {};

function errorMessage(error) {
    return error?.json?.message ?? error?.message ?? String(error);
}

function when(seconds) {
    const date = new Date(seconds * 1000);
    return Number.isNaN(date.getTime()) ? '' : date.toLocaleString();
}

/** type => title, for readable diff labels ("Headline 1" instead of "headline 1"). */
function elementTitles() {
    const elements = yoo().builder?.elements ?? {};
    return Object.fromEntries(
        Object.entries(elements)
            .filter(([, element]) => typeof element?.title === 'string')
            .map(([type, element]) => [type, element.title]),
    );
}

function el(tag, attrs = {}, children = []) {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(attrs)) {
        if (key === 'text') node.textContent = value;
        else node.setAttribute(key, value);
    }
    node.append(...children);
    return node;
}

if (!registry || typeof yoo().http !== 'function') {
    console.warn('[layout-sync] YOOtheme customizer API not found; History panel not registered.');
} else {
    registry.FieldLayoutSyncHistory = {
        extends: registry.FieldText?.extends,

        // Method and data names avoid the base field API (label, value, update, …).
        data: () => ({
            groups: [],
            wiped: null,
            more: false,
            next: 0,
            loading: true,
            error: '',
            restored: '',
            expanded: {},
            filter: { kind: '', author: '', period: '', item: '', itemName: '' },
            authors: {},
            settings: null,
            settingsOpen: false,
            settingsNote: '',
        }),

        mounted() {
            this.loadHistory();
        },

        methods: {
            query(offset) {
                const { kind, author, period, item } = this.filter;
                const params = { offset };
                if (kind) params.kind = kind;
                if (author !== '') params.author = author;
                if (item) params.item = item;
                if (period) params.since = Math.floor(Date.now() / 1000) - Number(period) * 86400;
                return params;
            },

            loadHistory(append = false) {
                this.loading = true;
                this.error = '';
                yoo()
                    .http('layout-sync/history')
                    .post(this.query(append ? this.next : 0))
                    .json(({ groups, more, next, wiped }) => {
                        const merged = append ? [...this.groups] : [];
                        for (const group of groups) {
                            // A save can straddle two pages: join its halves.
                            const last = merged[merged.length - 1];
                            if (last && last.id === group.id) last.events.push(...group.events);
                            else merged.push(group);
                            this.$set(this.authors, group.author, group.authorName);
                        }
                        this.groups = merged;
                        this.more = more;
                        this.next = next;
                        this.wiped = wiped;
                    })
                    .catch((e) => (this.error = errorMessage(e)))
                    .finally(() => (this.loading = false));
            },

            setFilter(changes) {
                Object.assign(this.filter, changes);
                this.loadHistory();
            },

            authorName(name) {
                return name || this.$t('System');
            },

            eventTitle(e) {
                return e.kind === 'storage' ? this.$t(KIND.storage) : `${this.$t(KIND[e.kind] ?? e.kind)}: ${e.name || e.item}`;
            },

            restoreText(e) {
                return e.side === 'before' ? this.$t('Bring back') : this.$t('Restore');
            },

            // ---- restore modal (plain DOM + UIkit.modal: text only, no HTML from data) ----

            openRestore(e) {
                const UIkit = window.UIkit;
                if (!UIkit?.modal) {
                    this.error = this.$t('UIkit is not available.');
                    return;
                }

                const status = el('div', { class: 'uk-margin' }, [el('div', { 'uk-spinner': 'ratio: 0.6' })]);
                const confirm = el('button', { class: 'uk-button uk-button-primary', type: 'button', disabled: '', 'data-layout-sync-confirm': '', text: this.restoreText(e) });
                const dialog = el('div', { class: 'uk-modal', 'data-layout-sync-modal': '' }, [
                    el('div', { class: 'uk-modal-dialog uk-modal-body' }, [
                        el('h2', { class: 'uk-modal-title uk-h4', text: `${this.restoreText(e)}: ${this.eventTitle(e)}` }),
                        el('p', { class: 'uk-text-meta', text: this.$t('The current version is kept in the history, so this can be undone.') }),
                        status,
                        el('p', { class: 'uk-text-right uk-margin-remove-bottom' }, [
                            el('button', { class: 'uk-button uk-button-default uk-modal-close uk-margin-small-right', type: 'button', text: this.$t('Cancel') }),
                            confirm,
                        ]),
                    ]),
                ]);
                document.body.append(dialog);
                const modal = UIkit.modal(dialog, { stack: true });
                UIkit.util.on(dialog, 'hidden', () => {
                    modal.$destroy(true);
                });
                modal.show();

                yoo()
                    .http('layout-sync/preview')
                    .post({ id: e.id, side: e.side, titles: elementTitles() })
                    .json((diff) => {
                        status.replaceChildren(this.diffList(diff));
                        confirm.removeAttribute('disabled');
                    })
                    .catch((err) => status.replaceChildren(el('p', { class: 'uk-text-danger', text: errorMessage(err) })));

                confirm.addEventListener('click', () => {
                    confirm.setAttribute('disabled', '');
                    confirm.textContent = this.$t('Restoring…');
                    yoo()
                        .http('layout-sync/restore')
                        .post({ id: e.id, side: e.side })
                        .json(() => {
                            modal.hide();
                            this.restored = this.eventTitle(e);
                            this.loadHistory();
                        })
                        .catch((err) => {
                            status.append(el('p', { class: 'uk-text-danger', text: errorMessage(err) }));
                            confirm.textContent = this.restoreText(e);
                        });
                });
            },

            diffList({ changes, total }) {
                if (!total) {
                    return el('p', { class: 'uk-text-meta', text: this.$t('Same as the current version: nothing to restore.') });
                }

                const value = (text, cls) => el('span', { class: text ? cls : 'uk-text-muted', text: text || this.$t('(empty)') });
                const rows = changes.map((c) =>
                    el('li', { 'data-change': c.op }, [
                        el('div', { class: 'uk-text-small uk-text-emphasis', text: c.label }),
                        el('div', { class: 'uk-text-small uk-text-break' }, [
                            ...(c.op === 'added' ? [] : [value(c.before, 'uk-text-danger'), ' → ']),
                            c.op === 'removed' ? el('span', { class: 'uk-text-muted', text: this.$t('removed') }) : value(c.after, 'uk-text-success'),
                        ]),
                    ]),
                );
                if (total > changes.length) {
                    rows.push(el('li', { class: 'uk-text-meta', text: this.$t('…and %n% more changes', { n: total - changes.length }) }));
                }

                return el('div', {}, [
                    el('div', { class: 'uk-text-meta uk-margin-small-bottom', text: this.$t('Restoring changes (current → that version):') }),
                    el('ul', { class: 'uk-list uk-list-divider uk-margin-remove', 'data-layout-sync-preview': '', style: 'max-height: 50vh; overflow: auto' }, rows),
                ]);
            },

            async nameVersion(e) {
                const UIkit = window.UIkit;
                // The message is a fixed string; the current label goes in as the input value.
                const label = await UIkit.modal.prompt(this.$t('Name this version (named versions are never deleted):'), e.label ?? '').catch(() => null);
                if (label === null) return;

                yoo()
                    .http('layout-sync/label')
                    .post({ id: e.id, label })
                    .json(({ label: saved }) => (e.label = saved))
                    .catch((err) => (this.error = errorMessage(err)));
            },

            // ---- settings ----

            toggleSettings() {
                this.settingsOpen = !this.settingsOpen;
                this.settingsNote = '';
                if (this.settingsOpen && !this.settings) {
                    yoo()
                        .http('layout-sync/settings')
                        .post({})
                        .json((settings) => (this.settings = settings))
                        .catch((e) => (this.error = errorMessage(e)));
                }
            },

            saveSettings() {
                yoo()
                    .http('layout-sync/settings/save')
                    .post({ settings: this.settings })
                    .json((settings) => {
                        this.settings = settings;
                        this.settingsNote = this.$t('Saved. Clipboard and conflict guard changes apply after a reload.');
                    })
                    .catch((e) => (this.settingsNote = errorMessage(e)));
            },

            renderSettings(h) {
                const s = this.settings;
                if (!s) return h('div', { attrs: { 'uk-spinner': 'ratio: 0.5' } });
                // Only users who may manage the plugin can change these (the server checks too).
                const readonly = !s.can_manage;

                const number = (key, label, min, max) =>
                    h('div', { class: 'uk-margin-small' }, [
                        h('label', { class: 'uk-form-label' }, this.$t(label)),
                        h('input', {
                            class: 'uk-input uk-form-small',
                            attrs: { type: 'number', min, max, 'data-setting': key, disabled: readonly },
                            domProps: { value: s[key] },
                            on: { input: (ev) => (s[key] = Number(ev.target.value)) },
                        }),
                    ]);
                const check = (key, label) =>
                    h('label', { class: 'uk-display-block uk-margin-small' }, [
                        h('input', {
                            class: 'uk-checkbox uk-margin-small-right',
                            attrs: { type: 'checkbox', 'data-setting': key, disabled: readonly },
                            domProps: { checked: s[key] },
                            on: { change: (ev) => (s[key] = ev.target.checked) },
                        }),
                        this.$t(label),
                    ]);

                return h('div', { class: 'uk-margin-small', attrs: { 'data-layout-sync-settings': '' } }, [
                    number('keep', 'Keep at least this many versions per item', 5, 1000),
                    number('days', '…and every version of the last N days', 1, 3650),
                    check('clipboard', 'Copy and paste between pages and sites (Ctrl/Cmd+C/V)'),
                    check('guard', 'Refuse saves from a customizer tab with outdated settings'),
                    check('delete_on_uninstall', 'Delete the history when the plugin is uninstalled'),
                    readonly
                        ? h('p', { class: 'uk-text-meta uk-margin-small', attrs: { 'data-settings-readonly': '' } }, this.$t('Only an administrator can change these settings.'))
                        : h('button', { class: 'uk-button uk-button-default uk-button-small', attrs: { type: 'button', 'data-settings-save': '' }, on: { click: () => this.saveSettings() } }, this.$t('Save settings')),
                    this.settingsNote ? h('p', { class: 'uk-text-meta uk-margin-small', attrs: { 'data-settings-note': '' } }, this.settingsNote) : null,
                ]);
            },

            // ---- render helpers ----

            renderFilters(h) {
                const select = (value, options, on, attrs = {}) =>
                    h(
                        'select',
                        { class: 'uk-select uk-form-small', attrs, domProps: { value }, on: { change: (ev) => on(ev.target.value) } },
                        options.map(([v, text]) => h('option', { attrs: { value: v } }, text)),
                    );

                const kinds = [['', this.$t('Everything')], ...Object.entries(KIND).map(([k, text]) => [k, this.$t(text)])];
                const authors = [['', this.$t('Anyone')], ...Object.entries(this.authors).map(([id, name]) => [id, this.authorName(name)])];
                const periods = PERIODS.map(([v, text]) => [v, this.$t(text)]);

                return h('div', [
                    h('div', { class: 'uk-grid-small uk-child-width-1-3', attrs: { 'uk-grid': '' } }, [
                        h('div', [select(this.filter.kind, kinds, (kind) => this.setFilter({ kind, item: '', itemName: '' }), { 'aria-label': this.$t('Kind'), 'data-filter': 'kind' })]),
                        h('div', [select(this.filter.author, authors, (author) => this.setFilter({ author }), { 'aria-label': this.$t('Author'), 'data-filter': 'author' })]),
                        h('div', [select(this.filter.period, periods, (period) => this.setFilter({ period }), { 'aria-label': this.$t('Date'), 'data-filter': 'period' })]),
                    ]),
                    this.filter.item
                        ? h('div', { class: 'uk-margin-small-top uk-text-small' }, [
                              this.$t('Only: %name%', { name: this.filter.itemName }),
                              ' ',
                              h('a', { attrs: { href: '#', 'data-filter-clear': '' }, on: { click: (ev) => (ev.preventDefault(), this.setFilter({ item: '', itemName: '' })) } }, this.$t('show all')),
                          ])
                        : null,
                ]);
            },

            renderEvent(h, e) {
                return h('li', { key: e.id, attrs: { 'data-event': e.id, 'data-action': e.action } }, [
                    h('div', { class: 'uk-flex uk-flex-middle' }, [
                        h('div', { class: 'uk-flex-1 uk-text-break' }, [
                            h(
                                'a',
                                {
                                    class: 'uk-link-reset',
                                    attrs: { href: '#', title: this.$t('Show only this item') },
                                    on: { click: (ev) => (ev.preventDefault(), this.setFilter({ kind: e.kind, item: e.item, itemName: this.eventTitle(e) })) },
                                },
                                this.eventTitle(e),
                            ),
                            h('span', { class: 'uk-text-meta' }, ` · ${this.$t(ACTION[e.action] ?? e.action)}`),
                            e.label ? h('span', { class: 'uk-label uk-margin-small-left', attrs: { 'data-label': '' } }, e.label) : null,
                        ]),
                        h('button', { class: 'uk-button uk-button-link uk-button-small uk-margin-small-left', attrs: { type: 'button', 'data-name-version': '' }, on: { click: () => this.nameVersion(e) } }, this.$t('Name')),
                        e.canRestore
                            ? h('button', { class: 'uk-button uk-button-default uk-button-small uk-margin-small-left', attrs: { type: 'button', 'data-restore': '' }, on: { click: () => this.openRestore(e) } }, this.restoreText(e))
                            : null,
                    ]),
                ]);
            },

            groupSummary(g) {
                const names = g.events.map((e) => (e.kind === 'storage' ? this.$t(KIND.storage) : e.name || e.item));
                const shown = names.slice(0, 3).join(', ');
                return names.length > 3 ? `${shown} +${names.length - 3}` : shown;
            },

            renderGroup(h, g) {
                const open = g.events.length === 1 || this.expanded[g.id];
                return h('li', { key: g.id, attrs: { 'data-group': g.id } }, [
                    h('div', { class: 'uk-text-meta uk-flex uk-flex-middle' }, [
                        h('span', { class: 'uk-flex-1' }, `${this.authorName(g.authorName)} · ${when(g.time)}`),
                        g.events.length > 1
                            ? h(
                                  'a',
                                  { attrs: { href: '#', 'aria-expanded': String(!!open) }, on: { click: (ev) => (ev.preventDefault(), this.$set(this.expanded, g.id, !open)) } },
                                  open ? this.$t('Hide %n% items', { n: g.events.length }) : this.$t('Show %n% items', { n: g.events.length }),
                              )
                            : null,
                    ]),
                    open
                        ? h('ul', { class: 'uk-list uk-list-collapse uk-margin-small-top' }, g.events.map((e) => this.renderEvent(h, e)))
                        : h('div', { class: 'uk-text-small uk-text-truncate', attrs: { 'data-group-summary': '' } }, this.groupSummary(g)),
                ]);
            },
        },

        render(h) {
            const children = [this.renderFilters(h)];

            if (this.wiped) {
                children.push(
                    h('div', { class: 'uk-alert uk-alert-warning uk-margin-small', attrs: { 'data-layout-sync-wiped': '' } }, [
                        h('p', { class: 'uk-margin-small' }, this.$t('%who% removed many templates or library items on %when%.', { who: this.authorName(this.wiped.authorName), when: when(this.wiped.time) })),
                        this.wiped.canRestore
                            ? h('button', { class: 'uk-button uk-button-primary uk-button-small', attrs: { type: 'button' }, on: { click: () => this.openRestore(this.wiped) } }, this.$t('Bring them back'))
                            : null,
                    ]),
                );
            }

            if (this.restored) {
                // This tab still holds the old data; the conflict guard would refuse its next save.
                children.push(
                    h('div', { class: 'uk-alert uk-alert-success uk-margin-small', attrs: { 'data-layout-sync-restored': '' } }, [
                        h('p', { class: 'uk-margin-small' }, this.$t('Restored "%what%". Reload the customizer to see it and to keep editing.', { what: this.restored })),
                        h('button', { class: 'uk-button uk-button-primary uk-button-small', attrs: { type: 'button', 'data-reload': '' }, on: { click: () => window.location.reload() } }, this.$t('Reload')),
                    ]),
                );
            }

            if (this.error) children.push(h('p', { class: 'uk-text-danger uk-margin-small', attrs: { 'data-layout-sync-error': '' } }, this.error));

            if (this.groups.length) {
                children.push(h('ul', { class: 'uk-list uk-list-divider uk-margin', attrs: { 'data-layout-sync-history': '' } }, this.groups.map((g) => this.renderGroup(h, g))));
            } else if (!this.loading) {
                children.push(h('p', { class: 'uk-text-muted uk-margin' }, this.$t('No history yet. Versions are kept from the next change on.')));
            }

            if (this.loading) {
                children.push(h('div', { class: 'uk-margin-small', attrs: { 'uk-spinner': 'ratio: 0.6' } }));
            } else if (this.more) {
                children.push(h('button', { class: 'uk-button uk-button-default uk-button-small uk-width-1-1', attrs: { type: 'button', 'data-load-more': '' }, on: { click: () => this.loadHistory(true) } }, this.$t('Load older')));
            }

            children.push(
                h('hr'),
                h('a', { attrs: { href: '#', 'aria-expanded': String(this.settingsOpen), 'data-settings-toggle': '' }, on: { click: (ev) => (ev.preventDefault(), this.toggleSettings()) } }, this.$t('Layout Sync settings')),
                this.settingsOpen ? this.renderSettings(h) : null,
            );

            return h('div', children);
        },
    };
}
