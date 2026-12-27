(() => {
    'use strict';
    const root = document.getElementById('ocn-bulk');
    const product = document.getElementById('product');
    if (!root || !product) return;
    const t = JSON.parse(root.dataset.text);
    const part = name => root.querySelector('[data-bulk="' + name + '"]');
    const field = name => root.querySelector('[name="' + name + '"]');
    const title = status => status ? t.enable : t.disable;
    const selected = () => Array.from(product.querySelectorAll('input[name="selected[]"]:checked'), el => el.value);
    const result = part('result');
    const signature = () => JSON.stringify([location.search, field('scope').value, field('status').value, selected()]);
    const loading = () => product.getAttribute('aria-busy') === 'true';
    let plan, batches, busy = false, revision = 0;

    function reset() {
        plan = batches = null;
        part('batch').hidden = part('undo').hidden = part('apply').hidden = true;
        part('items').replaceChildren();
        field('batch').replaceChildren();
    }

    function invalidate() {
        revision++;
        if (plan) {
            reset();
            result.textContent = t.stale;
        }
    }

    product.addEventListener('change', invalidate);
    product.addEventListener('click', event => {
        if (event.target.matches('input[type=checkbox]')) invalidate();
    });
    new MutationObserver(invalidate).observe(product, {childList: true, attributes: true, attributeFilter: ['aria-busy']});
    field('scope').addEventListener('change', invalidate);
    field('status').addEventListener('change', invalidate);
    window.addEventListener('popstate', invalidate);

    async function request(op, options = {}) {
        const response = await fetch(root.dataset.url, {
            method: 'POST',
            body: new URLSearchParams({op, ...options}),
            redirect: 'error'
        });
        if (!response.ok) throw new Error();
        const data = await response.json();
        if (data.error) {
            result.textContent = data.error;
            return null;
        }
        return data;
    }

    async function preview() {
        const before = signature(), generation = revision;
        const filters = Object.fromEntries([...new URLSearchParams(location.search)]
            .filter(([key, value]) => key.startsWith('filter_') && value !== ''));
        const data = await request('preview', {
            scope: field('scope').value, status: field('status').value,
            ids: JSON.stringify(selected()), filters: JSON.stringify(filters)
        });
        if (!data) return;
        if (before !== signature() || generation !== revision || loading()) {
            result.textContent = t.stale;
            return;
        }
        result.textContent = [title(data.status), t[data.scope], t.total + ' ' + data.total,
            t.count + ' ' + data.count, data.examples.length ? t.examples + ' — ' + data.examples.join(', ') : ''].filter(Boolean).join(' · ');
        if (data.ticket) {
            plan = {...data, before};
            part('apply').hidden = false;
        }
    }

    function renderBatch() {
        const list = part('items');
        list.replaceChildren();
        const batch = batches[field('batch').selectedIndex];
        for (const item of batch.items) {
            const label = document.createElement('label');
            label.className = 'd-block text-break';
            const checkbox = document.createElement('input');
            checkbox.className = 'form-check-input';
            checkbox.type = 'checkbox';
            checkbox.name = 'restore';
            checkbox.value = item.id;
            label.append(checkbox, ' #' + item.id + ' ' + item.name + ' → ' + title(!batch.status));
            list.append(label);
        }
    }

    field('batch').addEventListener('change', renderBatch);

    async function history() {
        const data = await request('history');
        if (!data) return;
        batches = data.history;
        result.textContent = batches.length ? t.recent : t.none;
        if (!batches.length) return;
        for (const entry of batches) {
            field('batch').add(new Option([entry.date, title(entry.status), entry.items.length].join(' · '), entry.ticket));
        }
        renderBatch();
        part('batch').hidden = part('undo').hidden = false;
    }

    async function refresh() {
        const before = location.href;
        const url = new URL(before);
        url.searchParams.set('route', 'catalog/product.list');
        const response = await fetch(url, {redirect: 'error'});
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
        if (location.href !== before || loading()) return;
        if (!response.ok || !doc.getElementById('form-product') || doc.getElementById('header')) throw new Error();
        product.replaceChildren(...doc.body.childNodes);
    }

    async function submit(undo) {
        if (!undo && (!plan || plan.before !== signature())) {
            reset();
            result.textContent = t.stale;
            return;
        }
        const ids = Array.from(root.querySelectorAll('[name=restore]:checked'), el => el.value);
        if (undo && !ids.length) {
            result.textContent = t.error_empty;
            return;
        }
        const entry = undo ? batches[field('batch').selectedIndex] : plan;
        const label = undo ? t.undo + ' · ' + title(!entry.status) + ' · ' + ids.length : result.textContent;
        if (!window.confirm(label + '\n\n' + t.risk)) return;
        reset();
        const data = await request(undo ? 'undo' : 'apply', {
            ticket: entry.ticket, ids: JSON.stringify(ids), ocn_risk_ack: '1'
        });
        if (!data) return;
        result.textContent = t.changed + ' ' + data.changed.length + ' · ' + t.skipped + ' ' + data.skipped.length
            + (data.skipped.length ? ' (' + data.skipped.join(', ') + ')' : '');
        try { await refresh(); } catch { result.textContent += ' ' + t.reload; }
    }

    root.addEventListener('click', async event => {
        const button = event.target.closest('button[data-bulk]');
        if (!button || busy || loading()) return;
        busy = true;
        root.querySelectorAll('button,select,input').forEach(el => el.disabled = true);
        try {
            const action = button.dataset.bulk;
            if (action === 'preview' || action === 'history') {
                reset();
                result.textContent = '…';
                if (action === 'preview') await preview();
                else await history();
            } else {
                await submit(action === 'undo');
            }
        } catch {
            reset();
            result.textContent = t.reload;
        } finally {
            busy = false;
            root.querySelectorAll('button,select,input').forEach(el => el.disabled = false);
        }
    });
})();
