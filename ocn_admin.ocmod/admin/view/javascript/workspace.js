(() => {
    'use strict';
    const {labels:t, pages, user} = JSON.parse(document.currentScript.dataset.ocnWork);
    const current = new URL(location.href);
    const route = current.searchParams.get('route') || 'common/dashboard';
    const token = current.searchParams.get('user_token');
    const header = document.querySelector('#content .page-header .container-fluid');
    if (!token || !header) return;

    const storageKey = 'ocn-work:' + location.pathname + ':' + user;
    let state = {};
    try { state = JSON.parse(localStorage.getItem(storageKey)) || {}; } catch {}
    const save = () => {
        try { localStorage.setItem(storageKey, JSON.stringify(state)); } catch {}
    };
    function safe(item) {
        return item && pages.includes(item.route) && typeof item.title === 'string'
            && (!item.id || (/^\d{1,10}$/.test(item.id) && ['catalog/product.form','catalog/category.form','sale/order.info'].includes(item.route)));
    }
    const itemKey = item => item.route + ':' + (item.id || '');
    function link(item) {
        const url = new URL('index.php', current);
        url.search = new URLSearchParams({route:item.route,user_token:token});
        if (item.id) {
            const entity = item.route.split('/')[1].split('.')[0];
            url.searchParams.set(entity + '_id', item.id);
        }
        const node = document.createElement('a');
        node.href = url.href;
        node.textContent = item.title;
        return node;
    }

    state.favorites = Array.isArray(state.favorites) ? state.favorites.filter(safe).slice(0, 30) : [];
    state.recent = Array.isArray(state.recent) ? state.recent.filter(safe).slice(0, 12) : [];
    const active = {route, title:header.querySelector('h1')?.textContent.trim().slice(0, 80) || route};
    const entity = route.split('/')[1]?.split('.')[0];
    if (['catalog/product.form','catalog/category.form','sale/order.info'].includes(route)) {
        active.id = current.searchParams.get(entity + '_id') || '';
        if (active.id) active.title += ' #' + active.id;
    }
    if (safe(active)) state.recent = [active, ...state.recent.filter(item => itemKey(item) !== itemKey(active))].slice(0, 12);
    save();

    const menu = document.createElement('details');
    menu.className = 'border rounded px-2 py-1 mt-2';
    const caption = document.createElement('summary');
    caption.textContent = t.workspace;
    menu.append(caption);
    header.append(menu);

    function button(text, callback) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-outline-secondary btn-sm me-1 mb-1';
        button.textContent = text;
        button.onclick = callback;
        return button;
    }
    function draw() {
        while (menu.children.length > 1) menu.lastElementChild.remove();
        if (safe(active)) {
            const saved = state.favorites.some(item => itemKey(item) === itemKey(active));
            menu.append(button(saved ? t.unfavorite : t.favorite, () => {
                state.favorites = saved ? state.favorites.filter(item => itemKey(item) !== itemKey(active)) : [active,...state.favorites].slice(0, 30);
                save();
                draw();
                menu.querySelector('button')?.focus();
            }));
        }
        const setting = document.createElement('label');
        setting.className = 'ms-1';
        const keyboard = document.createElement('input');
        keyboard.type = 'checkbox';
        keyboard.className = 'form-check-input me-1';
        keyboard.checked = state.keys === true;
        keyboard.onchange = () => { state.keys = keyboard.checked; save(); };
        setting.append(keyboard, t.keys);
        menu.append(setting);
        for (const [key, name] of [['favorites',t.favorites], ['recent',t.recent]]) {
            const heading = document.createElement('h2');
            heading.className = 'h6 mb-1 mt-2';
            heading.textContent = name;
            const list = document.createElement('ul');
            for (const item of state[key]) {
                const row = document.createElement('li');
                row.append(link(item));
                if (key === 'favorites') row.append(' ', button(t.remove, () => {
                    state.favorites = state.favorites.filter(entry => itemKey(entry) !== itemKey(item));
                    save();
                    draw();
                    caption.focus();
                }));
                list.append(row);
            }
            menu.append(heading, list);
        }
    }
    draw();

    document.addEventListener('keydown', event => {
        if (state.keys !== true || event.defaultPrevented || !event.altKey || !event.shiftKey || event.ctrlKey || event.metaKey
            || event.target.closest?.('input, select, textarea, [contenteditable], dialog') || document.querySelector('.modal.show')) return;
        if (event.code === 'KeyW') {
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

    if (route !== 'common/dashboard') return;
    const fallback = document.querySelector('#content > .container-fluid:not(.page-header)');
    const groups = Array.from(fallback?.children ?? []).filter(row => row.classList.contains('row')
        && Array.from(row.children).every(cell => Array.from(cell.classList).some(name => name.startsWith('col-lg-'))));
    const cards = groups.flatMap(row => Array.from(row.children));
    if (cards.length < 2) return;
    const widgets = new Map();
    for (const card of cards) {
        const id = card.querySelector('[data-ocn-widget]')?.dataset.ocnWidget;
        if (!id || widgets.has(id)) return;
        widgets.set(id, card);
    }
    const order = Array.isArray(state.widgets) ? state.widgets.filter(id => widgets.has(id)) : [];
    const ordered = [...new Set([...order, ...widgets.keys()])];
    const grid = document.createElement('div');
    grid.className = 'row';
    groups[0].before(grid);
    const panel = document.createElement('details');
    panel.className = 'border rounded p-2 mb-3';
    const summary = document.createElement('summary');
    summary.textContent = t.widgets;
    panel.append(summary);
    grid.before(panel);
    const controls = document.createElement('ol');
    panel.append(controls);
    function layout() {
        grid.append(...ordered.map(id => widgets.get(id)));
        controls.replaceChildren();
        for (const [index, id] of ordered.entries()) {
            const card = widgets.get(id);
            const row = document.createElement('li');
            row.textContent = (card.querySelector('.card-header, .tile-heading')?.textContent.trim() || id) + ' ';
            for (const offset of [-1, 1]) {
                const control = button(offset < 0 ? t.up : t.down, () => {
                    ordered.splice(index + offset, 0, ordered.splice(index, 1)[0]);
                    state.widgets = [...ordered];
                    save();
                    layout();
                    controls.children[index + offset].querySelector('button:not(:disabled)')?.focus();
                });
                control.disabled = !ordered[index + offset];
                row.append(control);
            }
            controls.append(row);
        }
    }
    layout();
    for (const group of groups) group.remove();
})();
