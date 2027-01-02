(() => {
    'use strict';
    const {labels:t, pages, user} = JSON.parse(document.currentScript.dataset.ocnWork);
    const current = new URL(location.href);
    const route = current.searchParams.get('route') || 'common/dashboard';
    const token = current.searchParams.get('user_token');
    if (!token) return;

    const entityRoutes = ['catalog/product.form','catalog/category.form','sale/order.info'];
    const storageKey = 'ocn-work:' + location.pathname + ':' + user;
    let storage = true;
    function read() {
        try {
            const value = JSON.parse(localStorage.getItem(storageKey));
            return value && typeof value === 'object' && !Array.isArray(value) ? value : {};
        } catch (error) {
            if (!(error instanceof SyntaxError)) storage = false;
            return {};
        }
    }
    let state = read();
    function save(key, value) {
        state = {...read(), [key]:value};
        try {
            localStorage.setItem(storageKey, JSON.stringify(state));
            return true;
        } catch {
            return false;
        }
    }
    const list = key => Array.isArray(state[key]) ? state[key] : [];
    const safe = item => item && pages.includes(item.route) && typeof item.title === 'string'
        && (!item.id || (/^\d{1,10}$/.test(item.id) && entityRoutes.includes(item.route)));
    const itemKey = item => item.route + ':' + (item.id || '');

    function element(tag, text = '', classes = '') {
        const node = document.createElement(tag);
        node.textContent = text;
        node.className = classes;
        return node;
    }
    function link(item) {
        const url = new URL('index.php', current);
        url.search = new URLSearchParams({route:item.route,user_token:token});
        if (item.id) url.searchParams.set(item.route.split('/')[1].split('.')[0] + '_id', item.id);
        const node = element('a', item.title);
        node.href = url.href;
        return node;
    }
    function button(text, handler) {
        const node = element('button', text, 'btn btn-outline-secondary btn-sm');
        node.type = 'button';
        node.onclick = handler;
        return node;
    }

    const active = {route, title:document.querySelector('#content h1')?.textContent.trim().slice(0, 80) || route};
    if (entityRoutes.includes(route)) {
        active.id = current.searchParams.get(route.split('/')[1].split('.')[0] + '_id') || '';
        if (active.id) active.title += ' #' + active.id;
    }
    if (safe(active)) {
        const recent = list('recent');
        save('recent', [active, ...recent.filter(item => item && itemKey(item) !== itemKey(active))].slice(0, 12));
    }

    const quick = document.querySelector('[data-ocn-workspace-quick]');
    const menu = quick?.querySelector('details');
    const caption = menu?.querySelector('summary');
    const quickLinks = menu?.querySelector('[data-ocn-workspace-links]');
    const settings = document.getElementById('ocn-admin-workspace');
    const keyboard = settings?.querySelector('[data-workspace-keys]');
    const status = settings?.querySelector('[data-workspace-status]');
    const settingsLists = settings?.querySelector('[data-workspace-lists]');
    const announce = ok => {
        if (status) status.textContent = ok ? t.workspace_saved : t.workspace_storage_error;
    };

    function drawLinks(target, edit) {
        for (const [key, name] of [['favorites',t.favorites], ['recent',t.recent]]) {
            const section = element('section', '', edit ? 'col-12 col-md-6' : '');
            section.append(element('h2', name, 'h6 mt-2'));
            const items = element('ul', '', 'ps-3 mb-2');
            for (const item of list(key).filter(safe)) {
                const row = element('li', '', 'mb-1');
                row.append(link(item));
                if (edit && key === 'favorites') {
                    const remove = button(t.remove, () => {
                        state = read();
                        announce(save(key, list(key).filter(entry => entry && itemKey(entry) !== itemKey(item))));
                        draw();
                        settingsLists.querySelector('button, a')?.focus();
                    });
                    remove.setAttribute('aria-label', t.remove + ' · ' + item.title);
                    row.append(' ', remove);
                }
                items.append(row);
            }
            section.append(items);
            target.append(section);
        }
    }

    function ordered(ids) {
        return [...new Set([...list('widgets').filter(id => ids.includes(id)), ...ids])];
    }

    function drawWidgetSettings() {
        if (!pages.includes('common/dashboard')) return;
        const section = element('section', '', 'col-12');
        section.append(element('h2', t.widgets, 'h6 mt-2'));
        const catalog = list('widgetCatalog').filter(item => typeof item?.id === 'string' && typeof item.label === 'string');
        const labels = new Map(catalog.map(item => [item.id, item.label]));
        const order = ordered([...labels.keys()]);
        if (!order.length) section.append(link({route:'common/dashboard', title:t.workspace_visit_dashboard}));
        const items = element('ol', '', 'ps-3');
        for (const [index, id] of order.entries()) {
            const row = element('li', '', 'mb-2');
            row.append(element('span', labels.get(id)));
            const actions = element('span', '', 'ocn-ui-actions d-inline-flex ms-2');
            for (const offset of [-1, 1]) {
                const label = offset < 0 ? t.up : t.down;
                const control = button(label, () => {
                    order.splice(index + offset, 0, order.splice(index, 1)[0]);
                    state = read();
                    const hidden = list('widgets').filter(key => !labels.has(key));
                    announce(save('widgets', [...order, ...hidden]));
                    draw();
                    settingsLists.querySelectorAll('ol li')[index + offset]?.querySelector('button:not(:disabled)')?.focus();
                });
                control.disabled = !order[index + offset];
                control.setAttribute('aria-label', label + ' · ' + labels.get(id));
                actions.append(control);
            }
            row.append(actions);
            items.append(row);
        }
        section.append(items);
        settingsLists.append(section);
    }

    function draw() {
        if (quickLinks) {
            quickLinks.replaceChildren();
            if (safe(active)) {
                const marked = list('favorites').some(item => item && itemKey(item) === itemKey(active));
                quickLinks.append(button(marked ? t.unfavorite : t.favorite, () => {
                    state = read();
                    const favorites = list('favorites').filter(item => item && itemKey(item) !== itemKey(active));
                    save('favorites', (marked ? favorites : [active, ...favorites]).slice(0, 30));
                    draw();
                    quickLinks.querySelector('button')?.focus();
                }));
            }
            drawLinks(quickLinks, false);
            if (pages.includes('extension/ocn_admin/other/admin')) {
                const preferences = link({route:'extension/ocn_admin/other/admin', title:t.workspace});
                preferences.hash = 'ocn-admin-workspace';
                quickLinks.append(preferences);
            }
            quick.hidden = false;
        }
        if (keyboard) {
            keyboard.checked = state.keys === true;
            keyboard.disabled = !storage;
            settingsLists.replaceChildren();
            drawLinks(settingsLists, true);
            drawWidgetSettings();
        }
    }

    if (keyboard) {
        keyboard.addEventListener('change', () => announce(save('keys', keyboard.checked)));
    }
    menu?.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || !menu.open) return;
        menu.open = false;
        caption.focus();
        event.preventDefault();
    });
    document.addEventListener('click', event => {
        if (menu?.open && !menu.contains(event.target)) menu.open = false;
    });
    document.addEventListener('keydown', event => {
        if (state.keys !== true || event.defaultPrevented || !event.altKey || !event.shiftKey || event.ctrlKey || event.metaKey
            || event.target.closest?.('input, select, textarea, [contenteditable], dialog') || document.querySelector('.modal.show')) return;
        if (event.code === 'KeyW' && menu) {
            event.preventDefault();
            menu.open = !menu.open;
            caption.focus();
        } else if (event.code === 'KeyS') {
            const search = document.querySelector('#ocn-admin-search input');
            if (search) {
                event.preventDefault();
                search.focus();
            }
        } else if (event.code === 'KeyD' && pages.includes('common/dashboard')) {
            event.preventDefault();
            location.assign(link({route:'common/dashboard',title:''}).href);
        }
    });

    function dashboard() {
        if (route !== 'common/dashboard' || !pages.includes(route)) return;
        const container = document.querySelector('#content > .container-fluid:not(.page-header)');
        const groups = Array.from(container?.children ?? []).filter(row => row.classList.contains('row')
            && Array.from(row.children).every(cell => Array.from(cell.classList).some(name => name.startsWith('col-lg-'))));
        const cards = groups.flatMap(row => Array.from(row.children));
        const widgets = new Map();
        for (const card of cards) {
            const id = card.querySelector('[data-ocn-widget]')?.dataset.ocnWidget;
            if (!id || widgets.has(id)) return;
            widgets.set(id, card);
        }
        if (!widgets.size) return;
        save('widgetCatalog', [...widgets].map(([id,card]) => ({
            id, label:card.querySelector('.card-header, .tile-heading')?.textContent.trim() || id
        })));
        if (widgets.size < 2) return;
        const grid = element('div', '', 'row');
        groups[0].before(grid);
        const layout = () => grid.append(...ordered([...widgets.keys()]).map(id => widgets.get(id)));
        layout();
        for (const group of groups) group.remove();
        return layout;
    }
    const layout = dashboard();
    draw();
    window.addEventListener('storage', event => {
        if (event.key !== storageKey) return;
        state = read();
        layout?.();
        draw();
    });
})();
