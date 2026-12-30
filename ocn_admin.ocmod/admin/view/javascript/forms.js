(() => {
    'use strict';

    const labels = JSON.parse(document.currentScript.dataset.ocnForms);
    const form = document.getElementById('form-' + labels.type);
    const idName = labels.type + '_id';
    const record = form?.elements.namedItem(idName);
    const save = document.querySelector('.page-header button[type="submit"][form="form-' + labels.type + '"]');
    const back = save?.parentElement.querySelector('a[href]:not([data-ocn-storefront])');
    const $ = window.jQuery;
    if (!$ || !window.bootstrap || !record || !save || !back || form.dataset.ocToggle !== 'ajax' || form.classList.contains('ocn-form')) return;

    if (labels.links) {
        const nav = document.createElement('div');
        nav.className = 'd-flex flex-wrap gap-2 mb-2';
        for (const [name, href] of Object.entries(labels.links)) {
            const link = document.createElement('a');
            link.className = 'btn btn-outline-secondary btn-sm';
            link.textContent = name;
            link.href = href;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            nav.append(link);
        }
        form.before(nav);
    }
    if (labels.type === 'product' && Number(record.value)) {
        const params = new URLSearchParams(location.search);
        const fields = {
            translation:'input[id^="input-name-"]', price:'#input-price',
            conflict:'input[id^="input-keyword-"]', seo:'input[id^="input-keyword-"]',
            image:'button[data-oc-toggle="image"][data-oc-target="#input-image"]'
        };
        for (const [name, selector] of Object.entries(fields)) {
            if (params.get('filter_no_' + name) !== '1') continue;
            const candidates = Array.from(form.querySelectorAll(selector));
            const field = candidates.find(item => !item.value.trim()) || candidates[0];
            if (!field) continue;
            const tabs = [];
            for (let pane = field.closest('.tab-pane'); pane; pane = pane.parentElement.closest('.tab-pane')) {
                const tab = form.querySelector('a[href="#' + CSS.escape(pane.id) + '"]');
                if (tab) tabs.unshift(tab);
            }
            for (const tab of tabs) bootstrap.Tab.getOrCreateInstance(tab).show();
            requestAnimationFrame(() => field.focus());
            break;
        }
    }
    const revision = document.createElement('input');
    revision.type = 'hidden';
    revision.name = 'ocn_revision';
    revision.value = labels.revision || '';
    revision.disabled = !revision.value;
    form.append(revision);
    form.classList.add('ocn-form');
    save.closest('.page-header').classList.add('ocn-form-header');
    save.parentElement.classList.add('ocn-form-actions');

    function labelButton(button, text) {
        button.title = text;
        button.setAttribute('aria-label', text);
        const caption = document.createElement('span');
        caption.className = 'ms-1 d-none d-xl-inline';
        caption.textContent = text;
        button.append(caption);
    }

    const close = document.createElement('button');
    close.type = 'submit';
    close.setAttribute('form', form.id);
    close.className = 'btn btn-outline-primary';
    close.dataset.bsToggle = 'tooltip';
    close.innerHTML = '<i class="fa-solid fa-check" aria-hidden="true"></i>';
    labelButton(save, labels.continue);
    labelButton(close, labels.close);
    save.after(close);

    for (const field of form.querySelectorAll('input[id^="input-meta-title-"], textarea[id^="input-meta-description-"]')) {
        const counter = document.createElement('small');
        counter.id = 'ocn-count-' + field.id;
        counter.className = 'ocn-form-count form-text d-block text-end';
        field.setAttribute('aria-describedby', [field.getAttribute('aria-describedby'), counter.id].filter(Boolean).join(' '));
        (field.closest('.input-group') || field).after(counter);
        const update = () => {
            const length = Array.from(field.value).length;
            counter.textContent = labels.characters + ' ' + length + ' / 255';
            counter.classList.toggle('ocn-form-over', length > 255);
        };
        field.addEventListener('input', update);
        update();
    }

    // The native AJAX handler writes .is-invalid and .invalid-feedback before ajaxComplete.
    function showValidation() {
        for (const tab of form.querySelectorAll('.ocn-form-error')) {
            tab.classList.remove('ocn-form-error');
            tab.querySelector('.ocn-form-marker')?.remove();
        }

        let first;
        for (const field of form.querySelectorAll('.is-invalid, .invalid-feedback.d-block')) {
            const tabs = [];
            for (let pane = field.closest('.tab-pane'); pane; pane = pane.parentElement.closest('.tab-pane')) {
                const tab = form.querySelector('[data-bs-toggle="tab"][href="#' + CSS.escape(pane.id) + '"]');
                if (!tab) continue;
                tabs.unshift(tab);
                if (tab.classList.contains('ocn-form-error')) continue;
                tab.classList.add('ocn-form-error');
                const marker = document.createElement('span');
                marker.className = 'ocn-form-marker fa-solid fa-circle-exclamation ms-1';
                marker.setAttribute('role', 'img');
                marker.setAttribute('aria-label', labels.errors);
                tab.append(marker);
            }
            if (!first) first = {field, tabs};
        }

        if (!first) return;
        for (const tab of first.tabs) bootstrap.Tab.getOrCreateInstance(tab).show();
        requestAnimationFrame(() => {
            const target = first.field;
            if (!target.matches('input:not([type="hidden"]), textarea, select, button')) target.tabIndex = -1;
            target.focus({preventScroll: true});
            target.scrollIntoView({block: 'center'});
        });
    }

    // Compare the current form with the actual submitted version, including dynamic rows
    // and hidden image IDs. CKEditor may normalise the initial HTML after page load.
    const editors = [...form.querySelectorAll('textarea[data-oc-toggle="ckeditor"]')];
    function snapshot() {
        const data = new FormData(form);
        data.delete(idName);
        data.delete(revision.name);
        const html = {};
        for (const field of editors) {
            const editor = window.CKEDITOR?.instances[field.id];
            html[field.id] = editor?.status === 'ready' ? editor.getData() : field.value;
            data.delete(field.name);
        }
        return {fields: JSON.stringify([...data]), html};
    }

    let saved = snapshot();
    for (const field of editors) {
        const editor = window.CKEDITOR?.instances[field.id];
        if (editor && editor.status !== 'ready') {
            editor.once('instanceReady', () => {
                saved.html[field.id] = editor.getData();
            });
        }
    }

    const drafts = document.createElement('div');
    drafts.className = 'd-flex flex-wrap gap-2 mb-3';
    form.prepend(drafts);
    const draftKey = () => 'ocn-draft:' + location.pathname + ':' + labels.user + ':' + labels.type + ':' + (record.value || 'new');
    function draftButton(title, action) {
        const control = document.createElement('button');
        control.type = 'button';
        control.className = 'btn btn-outline-secondary btn-sm';
        control.textContent = title;
        control.onclick = action;
        drafts.append(control);
        return control;
    }
    function editable() {
        return Array.from(form.elements).filter(field => field.name && !field.disabled && (
            field.matches('textarea, select, input:not([type])') || field.matches('input[type="text"], input[type="number"], input[type="radio"], input[type="checkbox"]')
        ));
    }
    function fields() {
        return editable().map(field => ({
            name: field.name, type: field.type,
            value: window.CKEDITOR?.instances[field.id]?.getData() ?? field.value,
            checked: field.checked ?? false
        }));
    }
    function readDraft() {
        try {
            const draft = JSON.parse(sessionStorage.getItem(draftKey()));
            if (draft?.expires > Date.now()) return draft;
            sessionStorage.removeItem(draftKey());
        } catch {}
        return null;
    }
    function discardDraft(key = draftKey()) {
        try { sessionStorage.removeItem(key); } catch {}
    }
    const keep = draftButton(labels.draft, () => {
        try {
            const all = fields();
            const value = JSON.stringify({revision:revision.value, expires:Date.now() + 86400000, fields:all});
            if (value.length > 500000) throw Error();
            sessionStorage.setItem(draftKey(), value);
            refreshDraft();
            warn(labels.draft_saved);
        } catch { warn(labels.draft_error); }
    });
    const restore = draftButton(labels.restore, () => {
        const draft = readDraft();
        const current = editable();
        if (!draft || draft.revision !== revision.value || current.length !== draft.fields?.length
            || current.some((field, index) => field.name !== draft.fields[index].name || field.type !== draft.fields[index].type)) {
            return warn(labels.draft_stale);
        }
        if (!confirm(labels.restore + '?')) return;
        current.forEach((field, index) => {
            const state = draft.fields[index];
            if (field.type === 'checkbox' || field.type === 'radio') field.checked = state.checked;
            else {
                const editor = window.CKEDITOR?.instances[field.id];
                if (editor?.status === 'ready') editor.setData(state.value);
                field.value = state.value;
            }
            field.dispatchEvent(new Event('input', {bubbles:true}));
        });
    });
    const discard = draftButton(labels.discard, () => {
        discardDraft();
        refreshDraft();
    });
    function refreshDraft() {
        restore.hidden = discard.hidden = !readDraft();
    }
    refreshDraft();

    function changed() {
        const current = snapshot();
        return current.fields !== saved.fields || editors.some(field => current.html[field.id] !== saved.html[field.id]);
    }

    window.addEventListener('beforeunload', event => {
        if (!changed()) return;
        event.preventDefault();
        event.returnValue = true;
    });

    function warn(message) {
        const alert = document.createElement('div');
        alert.className = 'alert alert-warning alert-dismissible';
        alert.setAttribute('role', 'alert');
        alert.textContent = message;
        (document.getElementById('alert') || form).prepend(alert);
    }

    // Keep OpenCart in charge of serialisation, validation, CSRF token and save requests.
    // Only associate a request sent synchronously by this form with our submit action.
    let submitting;
    let pending;
    $(form).on('submit.ocnForms', event => {
        if (pending) {
            event.preventDefault();
            event.stopPropagation();
            return;
        }
        submitting = {close: event.originalEvent?.submitter === close, create: !Number(record.value), key:draftKey()};
        setTimeout(() => { submitting = null; }, 0);
    });

    $(document).on('ajaxSend.ocnForms', (event, xhr, options) => {
        if (!submitting || options.type !== 'POST' || new URL(options.url, document.baseURI).href !== form.action.replaceAll('&amp;', '&')) return;
        pending = {...submitting, xhr, state: snapshot()};
        submitting = null;
        save.disabled = close.disabled = keep.disabled = true;
    }).on('ajaxComplete.ocnForms', (event, xhr) => {
        if (pending?.xhr !== xhr) return;
        const request = pending;
        pending = null;
        save.disabled = close.disabled = keep.disabled = false;
        const json = xhr.responseJSON;
        if (json?.redirect) return;
        if (xhr.status < 200 || xhr.status >= 300 || !json) return warn(labels.failed);
        showValidation();
        if (json.error) return;
        if (!json.success || (request.create && !(Number(json[idName]) > 0))) return warn(labels.failed);

        if (typeof json.ocn_revision === 'string') {
            revision.value = json.ocn_revision;
            revision.disabled = false;
        }
        discardDraft(request.key);
        refreshDraft();
        saved = request.state;
        const more = changed();
        if (request.create) {
            record.value = json[idName];
            const edit = new URL(location.href);
            edit.searchParams.set(idName, record.value);
            if (!request.close && !more) {
                location.replace(edit.href);
                return;
            }
            history.replaceState(history.state, '', edit.href);
        }
        if (more) warn(labels.changed);
        else if (request.close) location.assign(back.href);
    });
})();
