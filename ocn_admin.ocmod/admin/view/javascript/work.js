(() => {
    'use strict';
    const {kind, modify, manage, user, shops, activity, url, labels: t} = JSON.parse(document.currentScript.dataset.ocnWork);
    const token = new URL(location.href).searchParams.get('user_token');
    const parent = document.getElementById(kind);
    const orderId = Number(new URLSearchParams(location.search).get('order_id'));
    const header = document.querySelector('#content .page-header .container-fluid');
    if (!header || (!parent && kind !== 'category' && !(kind === 'order' && orderId))) return;

    function element(tag, text = '', cls = '') {
        const node = document.createElement(tag);
        node.textContent = text;
        node.className = cls;
        return node;
    }
    function button(text, handler, classes = 'btn btn-sm btn-outline-primary') {
        const node = element('button', text, classes);
        node.type = 'button';
        node.onclick = handler;
        return node;
    }
    function input(target, name, value, options = null) {
        const label = element('label', name, 'form-label d-block');
        const field = element(options ? 'select' : 'input', '', options ? 'form-select' : 'form-control');
        if (options) for (const [id, title] of options) field.add(new Option(title, id));
        field.value = value ?? '';
        label.append(field);
        target.append(label);
        return field;
    }

    const bar = element('div', '', 'ocn-ui-actions my-2');
    header.append(bar);
    const dialog = document.getElementById('ocn-work');
    const title = dialog.querySelector('h2');
    const body = dialog.querySelector('[data-ocn-work-body]');
    const controls = dialog.querySelector('[data-ocn-work-actions]');
    const message = dialog.querySelector('[data-ocn-error]');
    message.tabIndex = -1;

    const tell = text => {
        message.textContent = text;
        message.hidden = !text;
    };
    let busy = false;
    function run(handler) {
        return async event => {
            if (busy) return;
            busy = true;
            tell('');
            dialog.setAttribute('aria-busy', 'true');
            try { await handler(event); }
            catch (error) {
                tell(error.message || t.error_invalid);
                message.focus();
            }
            finally {
                busy = false;
                dialog.removeAttribute('aria-busy');
            }
        };
    }
    let hasDraft = null;
    let discardPrompt = null;
    dialog.addEventListener('ocn:dismiss', event => {
        if (busy) {
            event.preventDefault();
            return;
        }
        if (!hasDraft?.()) return;
        event.preventDefault();
        if (!discardPrompt) {
            discardPrompt = element('div', '', 'ocn-ui-actions');
            const keep = button(t.keep_editing, () => {
                discardPrompt.remove();
                discardPrompt = null;
                body.querySelector('input, select')?.focus();
            });
            discardPrompt.append(element('span', t.unsaved), keep,
                button(t.discard, () => dialog.close('cancel'), 'btn btn-outline-danger'));
            controls.before(discardPrompt);
        }
        discardPrompt.querySelector('button').focus();
    });
    dialog.addEventListener('close', () => {
        discardPrompt?.remove();
        discardPrompt = null;
        hasDraft = null;
    });
    function start(label, handler) {
        return run(async event => {
            title.textContent = label;
            body.replaceChildren();
            controls.replaceChildren();
            if (!dialog.open) document[Symbol.for('ocn.kit.ui.1')].show(dialog, event?.currentTarget);
            else title.focus();
            await handler();
        });
    }
    async function call(op, details = {}) {
        const payload = JSON.stringify({kind, op, ...details});
        const response = await fetch(url, {method: 'POST', body: new URLSearchParams({payload}), cache: 'no-store'});
        const result = await response.json();
        if (result.error || !response.ok) throw new Error(result.error || t.error_invalid);
        return result;
    }
    function table(target, headings, rows) {
        const wrapper = element('div', '', 'table-responsive');
        const result = element('table', '', 'table table-sm table-bordered align-middle');
        const heading = result.createTHead().insertRow();
        for (const name of headings) {
            const cell = element('th', name);
            cell.scope = 'col';
            heading.append(cell);
        }
        const tbody = result.createTBody();
        for (const values of rows) {
            const row = tbody.insertRow();
            for (const value of values) row.insertCell().textContent = value ?? '—';
        }
        wrapper.append(result);
        target.append(wrapper);
        return result;
    }
    function print(source) {
        const frame = element('iframe');
        frame.title = t.print;
        frame.style.cssText = 'position:fixed;width:0;height:0;border:0';
        document.body.append(frame);
        const doc = frame.contentDocument;
        doc.title = title.textContent;
        const style = doc.createElement('style');
        style.textContent = 'body{font:11pt sans-serif}table{width:100%;border-collapse:collapse}th,td{padding:5px;border:1px solid #999}tr{break-inside:avoid}';
        doc.head.append(style);
        doc.body.append(title.cloneNode(true), source.cloneNode(true));
        frame.contentWindow.onafterprint = () => frame.remove();
        frame.contentWindow.print();
    }
    const selected = () => Array.from(parent?.querySelectorAll('input[name="selected[]"]:checked') ?? [], field => Number(field.value));
    function refresh() {
        const url = new URL(location.href);
        url.searchParams.set('route', kind === 'order' ? 'sale/order' : 'catalog/' + kind);
        location.assign(url);
    }
    function statusMessage(result) {
        const show = (title, ids = []) => title + ' ' + (ids.length ? ids.join(', ') : '—');
        tell([show(t.changed, result.changed), show(t.skipped, result.skipped), show(t.failed, result.failed)].join(' · '));
        controls.replaceChildren(button(t.refresh, refresh));
        const report = [];
        for (const key of ['changed','skipped','failed']) for (const id of result[key] || []) {
            const diff = (result.diff?.[id] || []).map(([name,a,b]) => name + ' · ' + a + ' → ' + b).join(', ');
            report.push([id,t[key],diff]);
        }
        body.replaceChildren();
        if (result.author) body.append(element('p', '#' + result.author + ' · ' + result.time + ' · ' + t.changed + ' ' + result.changed.length));
        table(body, [t.id,t.status,t.before + ' → ' + t.after], report);
        if (result.retry?.length) controls.append(button(t.retry, ordersPreview(result.retry, result.target)));
    }
    function confirmPlan(result, headings, rows) {
        body.replaceChildren();
        controls.replaceChildren();
        table(body, headings, rows);
        if (!result.ticket) return tell(t.no_changes);
        const label = element('label', t.ack, 'd-block my-2');
        const check = element('input', '', 'form-check-input me-2');
        check.type = 'checkbox';
        label.prepend(check);
        body.append(element('p', t.risk, 'alert alert-warning py-2'), label);
        const commit = button(t.apply, run(async () => {
            const resultData = await call('apply', {ticket: result.ticket, ack: check.checked});
            check.disabled = true;
            statusMessage(resultData);
        }), 'btn btn-primary');
        commit.disabled = true;
        check.onchange = () => { commit.disabled = !check.checked; };
        controls.append(commit);
    }

    function editProduct(id) {
        return start(t.edit + ' #' + id, async () => {
            const before = await call('record', {id});
            const fields = {
                price: input(body, t.price, before.price),
                quantity: input(body, t.quantity, before.quantity),
                sku: input(body, t.sku, before.sku),
                status: input(body, t.status, before.status, [['0', t.off], ['1', t.on]])
            };
            fields.price.inputMode = 'decimal';
            fields.quantity.inputMode = 'numeric';
            fields.sku.maxLength = 64;
            controls.append(button(t.save, run(async () => {
                const after = Object.fromEntries(Object.entries(fields).map(([key, field]) => [key, field.value]));
                await call('save', {id, before, after});
                refresh();
            })), button(t.duplicate, start(t.duplicate + ' #' + id, async () => {
                body.append(element('p', t.copy_hint));
                const fields = {};
                for (const key of ['images','links','attributes','options','discounts','extras']) {
                    const label = element('label', t[key], 'd-block');
                    fields[key] = element('input', '', 'form-check-input me-2');
                    fields[key].type = 'checkbox';
                    label.prepend(fields[key]);
                    body.append(label);
                }
                controls.append(button(t.duplicate, run(async () => {
                    if (!confirm(t.copy_hint)) return;
                    const groups = Object.keys(fields).filter(key => fields[key].checked);
                    const result = await call('duplicate', {id, groups, ack: true});
                    const link = new URL('index.php', location.href);
                    link.search = new URLSearchParams({route:'catalog/product.form', user_token:token, product_id:result.id});
                    location.assign(link);
                })));
            })));
        });
    }

    function editCategory(id) {
        return start(t.sort_order + ' #' + id, async () => {
            const {sort_order: before} = await call('record', {id});
            const field = input(body, t.sort_order, before);
            field.inputMode = 'numeric';
            controls.append(button(t.save, run(async () => {
                await call('save', {id, before, after: field.value});
                refresh();
            })));
        });
    }

    function productPreview() {
        return start(t.bulk_product, async () => {
            const ids = selected();
            if (!ids.length || ids.length > 100) return tell(t.select_product);
            const choices = await call('choices');
            const mode = input(body, t.operation, 'percent', ['percent','amount','category','manufacturer','attribute'].map(key => [key,t[key]]));
            const fields = element('div');
            body.append(fields);
            let value, text;
            function render() {
                fields.replaceChildren();
                text = null;
                const key = mode.value;
                const numeric = key === 'amount' || key === 'percent';
                if (numeric) {
                    value = input(fields, t[key], '');
                    value.inputMode = 'decimal';
                } else {
                    const values = choices[key].map(item => [item.id,item.name]);
                    if (key === 'manufacturer') values.unshift([0,t.off]);
                    const browse = input(fields, t[key], '', [['',t.choose], ...values]);
                    value = input(fields, t.reference, '');
                    value.inputMode = 'numeric';
                    browse.onchange = () => { value.value = browse.value; };
                }
                if (key === 'attribute') text = input(fields, t.attribute_text, '');
            }
            mode.onchange = render;
            render();
            controls.append(button(t.preview, run(async () => {
                const data = await call('preview', {ids, mode:mode.value, value:value.value, text:text?.value ?? ''});
                confirmPlan(data, [t.id,t.before,t.after], data.rows.map(row => [row.id,row.before,row.after]));
            })));
        });
    }

    function ordersPreview(retry = null, target = 0) {
        return start(t.bulk_order, async () => {
            const ids = retry || selected();
            const selection = input(body,t.order_ids,ids.join(','));
            selection.readOnly = Boolean(retry);
            const data = await call('statuses');
            const field = input(body, t.status, String(target || ''), [['',t.choose], ...Object.entries(data.statuses)]);
            field.disabled = Boolean(retry);
            controls.append(button(t.preview, run(async () => {
                if (retry && Number(field.value) !== target) return tell(t.error_invalid);
                const frozen = selection.value.split(',').map(value => Number(value.trim()));
                if (frozen.length > 100 || frozen.some(id => !Number.isSafeInteger(id) || id < 1)) return tell(t.select_order);
                const result = await call('preview', {ids:frozen, status:Number(field.value)});
                confirmPlan(result, [t.id,t.store,t.before,t.after], result.rows);
            })));
        });
    }

    const productHeadings = [t.name,t.model,t.order_quantity,t.unit_price,t.total,t.options];
    const productRows = rows => rows.map(row => [row.name,row.model,row.quantity,row.price,row.total,
        row.options.map(option => option.name + ' = ' + option.value).join(', ')]);
    async function categoryTree() {
        const {rows, revision} = await call('tree');
        const search = input(body, t.tree_search, '');
        search.type = 'search';
        search.id = 'ocn-tree-search';
        const tree = element('div', '', 'my-2 border rounded p-2');
        tree.style.cssText = 'max-height:38vh;overflow:auto';
        const editor = element('div');
        const nodes = new Map();
        const caption = row => row.name + ' #' + row.id;
        function select(row) {
            editor.replaceChildren(element('strong', caption(row)));
            controls.replaceChildren();
            const options = [[0, t.tree_root]];
            const branch = nodes.get(row.id);
            for (const target of rows) {
                if (!branch.contains(nodes.get(target.id))) options.push([target.id, caption(target)]);
            }
            const parent = input(editor, t.tree_parent, String(row.parent_id), options);
            parent.id = 'ocn-tree-parent';
            const label = element('label', t.ack, 'd-block');
            const ack = element('input', '', 'form-check-input me-2');
            ack.id = 'ocn-tree-ack';
            ack.type = 'checkbox';
            label.prepend(ack);
            editor.append(element('p', t.tree_risk, 'alert alert-warning py-2'), label);
            const move = button(t.tree_move, run(async () => {
                await call('move', {id:row.id, revision, parent_id:Number(parent.value), ack:ack.checked});
                refresh();
            }), 'btn btn-primary');
            move.id = 'ocn-tree-move';
            move.disabled = true;
            const details = element('div');
            editor.append(details);
            ack.disabled = true;
            parent.onchange = () => {
                ack.checked = false;
                ack.disabled = move.disabled = true;
                details.replaceChildren();
            };
            ack.onchange = () => { move.disabled = !ack.checked || ack.disabled; };
            controls.append(button(t.preview, run(async () => {
                parent.onchange();
                const target = Number(parent.value);
                const plan = await call('impact',{id:row.id,revision,parent_id:target});
                if (target !== Number(parent.value)) return;
                details.append(element('p',t.products + ' · ' + plan.total));
                table(details,[t.id,t.before,t.after],Object.entries(plan.paths).map(([id,pair]) => [id,...pair]));
                table(details,[t.id,t.stores],plan.stores.map(s => [s.category_id,s.store_id]));
                if (plan.missing.length) table(details,[t.id,t.missing_translation],plan.missing.map(s => [s.category_id,s.code]));
                if (plan.urls.length) table(details,[t.store,t.language_id,t.before,t.after],plan.urls);
                details.append(button(t.export, () => {
                    const link = element('a');
                    link.href = URL.createObjectURL(new Blob([JSON.stringify(plan,null,2)],{type:'application/json'}));
                    link.download = 'categories-' + row.id + '.json';
                    link.click();
                    setTimeout(() => URL.revokeObjectURL(link.href),1000);
                }));
                ack.disabled = plan.conflict;
                if (plan.conflict) tell(t.error_seo_conflict);
            })),move);
            parent.focus();
        }
        const parents = new Set(rows.map(row => row.parent_id));
        for (const row of rows) {
            const node = element(parents.has(row.id) ? 'details' : 'div', '', row.parent_id ? 'ms-3' : '');
            const name = element('span', caption(row));
            const line = parents.has(row.id) ? element('summary') : node;
            line.append(name);
            if (modify) {
                const edit = button(t.tree_move, () => select(row), 'btn btn-sm btn-link');
                edit.dataset.ocnCategory = row.id;
                line.append(edit);
            }
            if (line !== node) node.append(line);
            nodes.set(row.id, node);
        }
        for (const row of rows) {
            const node = nodes.get(row.id);
            const ancestor = row.parent_id ? nodes.get(row.parent_id) : tree;
            if (!ancestor || node.contains(ancestor)) throw new Error(t.error_cycle);
            ancestor.append(node);
        }
        const empty = element('p', t.tree_empty);
        empty.hidden = !!rows.length;
        const expand = open => { for (const node of tree.querySelectorAll('details')) node.open = open; };
        body.append(button(t.tree_expand, () => expand(true)), ' ', button(t.tree_collapse, () => expand(false)), tree, empty, editor);
        search.oninput = () => {
            const query = search.value.trim().toLocaleLowerCase();
            const visible = new Set();
            for (const row of rows) {
                if (!caption(row).toLocaleLowerCase().includes(query)) continue;
                for (let node = nodes.get(row.id); node !== tree && !visible.has(node); node = node.parentElement) visible.add(node);
            }
            for (const node of nodes.values()) {
                node.hidden = !visible.has(node);
                if (node.tagName === 'DETAILS') node.open = !!query && !node.hidden;
            }
            empty.hidden = !!visible.size;
        };
        search.focus();
    }

    function orderRecord(id) {
        return start(t.quick_order + ' #' + id, async () => {
            function fill(data, draft = {}) {
                body.replaceChildren();
                controls.replaceChildren();
                const printable = element('section');
                printable.append(element('p', [data.order.store_name, data.order.status, data.order.total, data.order.currency_code].join(' · ')));
                table(printable, productHeadings, productRows(data.products));
                body.append(printable);
                controls.append(button(t.print, () => print(printable)));
                if (activity) {
                    const link = element('a','OCN Activity','btn btn-sm btn-outline-secondary');
                    link.href = activity + '&entity_id=' + id;
                    link.target = '_blank';
                    link.rel = 'noopener noreferrer';
                    controls.append(link);
                }
                const list = element('details', '', 'mb-2');
                list.append(element('summary', t.history));
                for (const log of data.history) {
                    list.append(element('p', log.created + ' · #' + log.user_id, 'mt-2 mb-1'), element('strong', t.before));
                    table(list, productHeadings, productRows(log.content.before));
                    list.append(element('strong', t.after));
                    table(list, productHeadings, productRows(log.content.after));
                }
                body.append(list, element('h3', t.notes, 'h6'));
                for (const item of data.notes) {
                    const p = element('p', item.content.note, 'text-break mb-1');
                    p.style.whiteSpace = 'pre-wrap';
                    body.append(element('small', item.created + ' · #' + item.user_id), p);
                }
                if (!modify) {
                    body.append(element('p', t.tags + ' · ' + data.metadata.tags),
                        element('p', t.priority + ' · ' + t['priority_' + data.metadata.priority]),
                        element('p', t.manager + ' · ' + (data.users[data.metadata.manager] ?? (data.metadata.manager || '—'))));
                    return;
                }
                const note = input(body, t.note, draft.note ?? '');
                note.maxLength = 2000;
                const tags = input(body, t.tags, draft.tags ?? data.metadata.tags);
                tags.maxLength = 255;
                const users = [['0', t.choose], ...Object.entries(data.users)];
                if (data.metadata.manager && !data.users[data.metadata.manager]) users.push([data.metadata.manager, '#' + data.metadata.manager]);
                const manager = input(body, t.manager, String(draft.manager ?? data.metadata.manager), users);
                const priority = input(body, t.priority, draft.priority ?? data.metadata.priority,
                    ['low','normal','high','urgent'].map(value => [value, t['priority_' + value]]));
                priority.id = 'ocn-order-priority';
                hasDraft = () => note.value !== '' || tags.value !== data.metadata.tags
                    || Number(manager.value) !== Number(data.metadata.manager) || priority.value !== data.metadata.priority;
                note.closest('label').after(button(t.add_note, run(async () => {
                    const metadata = {tags:tags.value, manager:manager.value, priority:priority.value};
                    fill(await call('note', {id, note:note.value}), metadata);
                    title.focus();
                })));
                controls.append(button(t.save, run(async () => {
                    fill(await call('metadata', {
                        id, revision:data.revision, manager:Number(manager.value), tags:tags.value, priority:priority.value
                    }), {note:note.value});
                    title.focus();
                }), 'btn btn-primary'));
            }
            fill(await call('record', {id}));
        });
    }

    if (kind === 'order' && orderId > 0 && !parent) {
        bar.append(button(t.quick_order, orderRecord(orderId)));
        return;
    }
    if (kind === 'category') {
        const open = button(t.tree, start(t.tree, categoryTree));
        open.id = 'ocn-category-tree';
        bar.append(open);
    }
    if (modify && kind === 'product') bar.append(button(t.bulk_product, productPreview()), button(t.audit,start(t.audit,async () => {
        const {rows} = await call('audit');
        const log = table(body,[t.id,t.author,'UTC',t.operation,t.changed,t.undo],
            rows.map(row => [row.batch_id,row.user_id,row.created,t[row.operation] || row.operation,row.total,'']));
        rows.forEach((row,index) => {
            if (Number(row.can_restore)) log.tBodies[0].rows[index].cells[5].append(button(t.undo,run(async () => {
                if (!confirm(t.risk + '\n' + t.ack + '\n' + t.undo + ' #' + row.batch_id)) return;
                const result = await call('undo',{id:Number(row.batch_id),ack:true});
                body.replaceChildren();
                statusMessage(result);
            })));
        });
    })));
    if (kind === 'order') {
        const store = input(bar,t.store,new URLSearchParams(location.search).get('filter_store_id') || '0',Object.entries(shops));
        const shop = () => Number(store.value);
        store.onchange = () => {
            const url = new URL(location.href);
            url.searchParams.set('filter_store_id',store.value);
            url.searchParams.delete('page');
            location.assign(url);
        };
        const pref = () => 'ocn.alerts.' + location.pathname + '.' + user + '.' + shop();
        const inbox = (view, page = 1) => start(t[view], async () => {
            const store = shop();
            const data = await call('inbox', {store, view, page});
            body.append(element('p', t.store + ' #' + store + ' · ' + t.status + ' #' + data.status));
            const hours = input(body, t.deadline, data.hours);
            hours.type = 'number';
            hours.min = 1;
            hours.max = 720;
            hours.required = true;
            hours.disabled = !manage || !modify;
            if (!hours.disabled) body.append(button(t.save, run(async () => {
                if (!hours.reportValidity()) return;
                await call('deadline', {store,view,hours:Number(hours.value)});
                refresh();
            })));
            const opt = element('label', t.alerts, 'd-block my-2');
            const check = element('input', '', 'form-check-input me-2');
            check.type = 'checkbox';
            try { check.checked = localStorage.getItem(pref()) === '1'; }
            catch { check.disabled = true; }
            check.onchange = () => localStorage.setItem(pref(), check.checked ? '1' : '0');
            opt.prepend(check);
            body.append(opt);
            const grid = table(body, [t.id,t.due,t.quick_order], data.rows.map(row => [row.order_id,row.due,'']));
            data.rows.forEach((row,i) => grid.tBodies[0].rows[i].cells[2].append(button(t.quick_order,orderRecord(Number(row.order_id)))));
            if (page > 1) controls.append(button('← ' + (page-1), inbox(view,page-1)));
            if (data.more) controls.append(button((page+1) + ' →', inbox(view,page+1)));
        });
        for (const key of ['mine','free','urgent','late','alerts']) bar.append(button(t[key],inbox(key)));
        try {
            if (localStorage.getItem(pref()) === '1') call('inbox',{store:shop(), view:'alerts'}).then(data => {
                if (data.rows.length) {
                    const alert = button(t.alerts + ' · ' + data.rows.length + (data.more ? '+' : ''),inbox('alerts'),'btn btn-warning');
                    alert.setAttribute('role','status');
                    bar.prepend(alert);
                }
            }).catch(() => {});
        } catch {}
    }
    if (modify && kind === 'order') bar.append(button(t.bulk_order, ordersPreview()));
    if (!bar.children.length) bar.remove();
    if (kind !== 'order' && !modify) return;

    const container = parent || document.getElementById('content');
    function rows() {
        for (const item of container.querySelectorAll('#form-' + kind + ' input[name="selected[]"]')) {
            const cell = item.closest('tr')?.lastElementChild;
            const id = Number(item.value);
            if (!cell || !id || cell.querySelector('[data-ocn-edit]')) continue;
            const edit = kind === 'product' ? editProduct : (kind === 'order' ? orderRecord : editCategory);
            const node = button(kind === 'order' ? t.quick_order : (kind === 'category' ? t.sort_order : t.edit), edit(id));
            node.dataset.ocnEdit = '';
            node.setAttribute('aria-haspopup', 'dialog');
            if (kind === 'order') {
                const actions = element('div', '', 'ocn-ui-actions');
                node.classList.remove('btn-sm');
                actions.append(...cell.children, node);
                cell.append(actions);
            } else cell.append(' ', node);
        }
    }
    rows();
    new MutationObserver(rows).observe(container, {childList:true,subtree:true});
})();
