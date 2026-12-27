(() => {
    'use strict';

    const form = document.querySelector('#form-filter.ocn-orders-grid');
    const list = document.getElementById('order');
    const $ = window.jQuery;
    if (!form || !list || !$) return;

    const error = document.createElement('div');
    error.className = 'alert alert-danger';
    error.setAttribute('role', 'alert');
    error.textContent = form.dataset.error;
    error.hidden = true;
    list.before(error);
    let pending;

    // Discard late responses to previous filters. A login page must never replace the table.
    async function refresh(url) {
        pending?.abort();
        const controller = new AbortController();
        pending = controller;
        error.hidden = true;
        list.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, {cache: 'no-store', signal: controller.signal});
            const html = await response.text();
            if (controller !== pending) return;
            const template = document.createElement('template');
            template.innerHTML = html;
            if (!response.ok || !template.content.querySelector('#form-order')) throw new Error();
            list.replaceChildren(template.content);
            sync(true);
            if (list.getBoundingClientRect().top < 0) list.scrollIntoView({block: 'start'});
        } catch {
            if (controller === pending) error.hidden = false;
        } finally {
            if (controller === pending) {
                pending = null;
                list.removeAttribute('aria-busy');
            }
        }
    }

    // The original handler hard-codes the native fields. Submit both sets in one list request.
    function filter(clear = false) {
        const url = new URL(location.href);
        const query = url.searchParams;
        query.set('route', 'sale/order.list');
        query.delete('page');
        if (clear) {
            for (const key of [...query.keys()]) {
                if (key.startsWith('filter_')) query.delete(key);
            }
            for (const input of form.querySelectorAll('[name^="filter_"]')) input.value = '';
        } else {
            for (const [key, raw] of new FormData(form)) {
                if (!key.startsWith('filter_')) continue;
                const value = raw.trim();
                if (key === 'filter_customer' && value !== (query.get(key) || '')) query.delete('filter_customer_id');
                if (key === 'filter_order_status_id' && value !== '') query.delete('filter_order_status');
                if (value !== '') query.set(key, value);
                else query.delete(key);
            }
        }
        refresh(url);
    }

    form.addEventListener('change', event => {
        const field = event.target;
        if (field.name === 'filter_date_from' || field.name === 'filter_date_to') {
            form.elements.filter_period.value = '';
        }
        if (field.name === 'filter_period' && field.value) {
            form.elements.filter_date_from.value = '';
            form.elements.filter_date_to.value = '';
        }
        if (field.name === 'filter_source' || field.name === 'filter_period' ||
            (field.list && [...field.list.options].some(option => option.value === field.value))) {
            filter();
        }
    });

    form.addEventListener('click', event => {
        if (!event.target.closest('#button-filter')) return;
        event.preventDefault();
        event.stopPropagation();
        filter();
    }, true);
    form.addEventListener('submit', event => {
        event.preventDefault();
        filter();
    });
    form.addEventListener('keydown', event => {
        if (event.key !== 'Enter' || event.isComposing || event.target.tagName !== 'INPUT') return;
        if (event.target.parentElement.querySelector('.dropdown-menu.show')) return;
        event.preventDefault();
        filter();
    });
    form.addEventListener('reset', event => {
        event.preventDefault();
        filter(true);
    });
    list.addEventListener('click', event => {
        const link = event.target.closest('thead a, .pagination a');
        if (!link) return;
        const url = new URL(link.href);
        if (url.origin !== location.origin || url.searchParams.get('route') !== 'sale/order.list') return;
        event.preventDefault();
        event.stopImmediatePropagation();
        if (event.ctrlKey || event.metaKey || event.shiftKey) {
            url.searchParams.set('route', 'sale/order');
            window.open(url.href, '_blank', 'noopener');
        } else {
            refresh(url);
        }
    }, true);
    window.addEventListener('popstate', () => location.reload());

    // OpenCart binds the print controls only to the first set of order checkboxes.
    function updatePrint() {
        const checked = [...list.querySelectorAll('input[name="selected[]"]:checked')];
        const invoice = document.getElementById('button-invoice');
        const shipping = document.getElementById('button-shipping');
        if (invoice) invoice.disabled = !checked.length;
        if (shipping) shipping.disabled = !checked.some(input =>
            input.parentElement.querySelector('input[name="shipping_method[]"]')?.value === '1'
        );
    }

    $(list).on('change.ocnOrders', 'input[name="selected[]"]', updatePrint);

    // Mirror the list that actually loaded, including its page, in the full-page URL.
    function sync(push) {
        const action = list.querySelector('#form-order')?.dataset.ocLoad;
        if (!action) return;
        const current = new URL(action, document.baseURI);
        if (current.origin !== location.origin || current.searchParams.get('route') !== 'sale/order.list') return;
        current.searchParams.set('route', 'sale/order');
        if (push && location.href !== current.href) history.pushState({}, '', current.href);
        for (const link of document.querySelectorAll('#content .page-header a[href]')) {
            const target = new URL(link.href, document.baseURI);
            if (target.origin !== location.origin) continue;
            const route = target.searchParams.get('route');
            if (route !== 'sale/order' && route !== 'sale/order.info') continue;
            if (target.searchParams.has('order_id')) continue;
            target.search = current.search;
            target.searchParams.set('route', route);
            link.href = target.href;
        }
        updatePrint();
    }

    // Native bulk delete can reload the fragment independently of filtering.
    new MutationObserver(updatePrint).observe(list, {childList: true});
    sync(false);
})();
