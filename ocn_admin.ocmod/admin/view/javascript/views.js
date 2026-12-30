(() => {
    'use strict';

    const root = document.getElementById('ocn-views');
    if (!root) return;
    const {type, store} = root.dataset;
    const list = document.getElementById(type);
    const select = root.querySelector('#ocn-view-select');
    const name = root.querySelector('#ocn-view-name');
    const warning = root.querySelector('[role="alert"]');
    const button = op => root.querySelector('[data-view-op="' + op + '"]');
    const columns = () => Array.from(root.querySelectorAll('[data-column-key]'));
    const original = type === 'product'
        ? ['image', 'name', 'model', 'extra', 'price', 'quantity']
        : ['order_id', 'store', 'customer', 'extra', 'status', 'total', 'added', 'modified'];
    let busy = false;

    function refresh() {
        button('apply').disabled = busy || !select.value;
        button('delete').disabled = busy || !select.value || select.selectedOptions[0]?.hasAttribute('data-read-only');
        button('save').disabled = busy;
        const order = columns();
        for (const item of order) {
            item.querySelector('[data-move="up"]').disabled = !item.previousElementSibling;
            item.querySelector('[data-move="down"]').disabled = !item.nextElementSibling;
        }

        const table = list?.querySelector('#form-' + type + ' table');
        if (!table) return;
        const keys = original.filter(key => key !== 'extra' || table.querySelector('thead .ocn-extra-column'));
        // Preserve the action menu, row selection, responsive classes and third-party tables.
        if (table.tHead?.rows[0]?.cells.length !== keys.length + 2) return;
        for (const row of table.rows) {
            if (row.cells.length !== keys.length + 2) continue;
            const cells = Array.from(row.cells);
            const byKey = new Map();
            keys.forEach((key, index) => {
                const cell = cells[index + 1];
                if (!cell.dataset.viewCell) cell.dataset.viewCell = key;
                byKey.set(cell.dataset.viewCell, cell);
            });
            let first = cells[0];
            for (const item of order) {
                const cell = byKey.get(item.dataset.columnKey);
                if (!cell) continue;
                if (item.querySelector('input').checked) cell.style.removeProperty('display');
                else cell.style.setProperty('display', 'none', 'important');
                const width = item.querySelector('[data-column-width]');
                if (width.value && width.validity.valid) {
                    cell.style.width = width.value + 'px';
                    cell.style.minWidth = width.value + 'px';
                } else {
                    cell.style.removeProperty('width');
                    cell.style.removeProperty('min-width');
                }
                if (first.nextElementSibling !== cell) row.insertBefore(cell, first.nextElementSibling);
                first = cell;
            }
        }
    }

    if (list) {
        new MutationObserver(() => {
            // Store changes also change the server-side scope of the saved views.
            if ((new URLSearchParams(location.search).get('filter_store_id') || '') !== store) location.reload();
            else refresh();
        }).observe(list, {childList: true});
    }
    refresh();

    function navigate(id, filters) {
        const url = new URL(location.href);
        const token = url.searchParams.get('user_token');
        url.search = '';
        url.hash = '';
        url.searchParams.set('route', type === 'product' ? 'catalog/product' : 'sale/order');
        url.searchParams.set('user_token', token);
        if (store !== '') url.searchParams.set('filter_store_id', store);
        if (id) url.searchParams.set('ocn_view', id);
        for (const [key, value] of Object.entries(filters)) url.searchParams.set(key, value);
        location.assign(url.href);
    }

    async function run(op) {
        if (busy) return;
        warning.hidden = true;
        const url = new URL(location.href);
        if ((url.searchParams.get('filter_store_id') || '') !== store) return location.reload();
        if (op === 'reset') return navigate(0, {});
        const body = new URLSearchParams({type, store, op, id: select.value});
        if (op === 'delete') {
            if (!confirm(root.dataset.confirm + '\n\n' + select.selectedOptions[0].text)) return;
            body.set('ocn_risk_ack', '1');
        }
        if (op === 'save') {
            if (!name.value.trim()) {
                name.required = true;
                name.value = '';
                name.reportValidity();
                return name.focus();
            }
            body.set('name', name.value.trim());
            if (root.querySelector('#ocn-role')?.checked) body.set('role', '1');
            for (const [key, value] of url.searchParams) {
                if (key === 'filter_store_id') continue;
                if (key.startsWith('filter_') || key === 'sort' || key === 'order') {
                    body.set('filters[' + key + ']', value);
                }
            }
            for (const item of columns()) {
                const width = item.querySelector('[data-column-width]');
                if (!width.reportValidity()) return;
                body.set('widths[' + item.dataset.columnKey + ']', width.value);
                body.set('columns[' + item.dataset.columnKey + ']', item.querySelector('input').checked ? '1' : '0');
            }
        }
        const endpoint = new URL('index.php', location.href);
        endpoint.searchParams.set('route', 'extension/ocn_admin/other/admin.views');
        endpoint.searchParams.set('user_token', url.searchParams.get('user_token'));
        busy = true;
        refresh();
        try {
            const result = await fetch(endpoint, {method: 'POST', body});
            const data = await result.json();
            if (data.error) {
                warning.textContent = data.error;
                warning.hidden = false;
            } else if (data.deleted) {
                if (String(data.deleted) === url.searchParams.get('ocn_view')) {
                    url.searchParams.delete('ocn_view');
                    location.replace(url.href);
                } else {
                    select.querySelector('option[value="' + data.deleted + '"]')?.remove();
                    select.value = '';
                }
            } else if (data.id && data.filters) {
                navigate(data.id, data.filters);
            } else {
                throw new Error();
            }
        } catch {
            warning.textContent = root.dataset.error;
            warning.hidden = false;
        } finally {
            busy = false;
            refresh();
        }
    }

    root.addEventListener('change', refresh);
    root.addEventListener('input', event => { if (event.target.matches('[data-column-width]')) refresh(); });
    root.addEventListener('click', event => {
        const target = event.target.closest('button');
        if (!target) return;
        const {move, viewOp} = target.dataset;
        if (move) {
            const item = target.closest('[data-column-key]');
            if (move === 'up') item.previousElementSibling.before(item);
            else item.nextElementSibling.after(item);
            refresh();
            target.focus();
        } else if (viewOp && viewOp !== 'columns') {
            run(viewOp);
        }
    });
    name.addEventListener('keydown', event => {
        if (event.key === 'Enter') {
            event.preventDefault();
            run('save');
        }
    });
})();
