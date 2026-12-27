(() => {
    const panel = document.querySelector('#ocn-order-batch');
    if (!panel) return;
    const button = op => panel.querySelector('[data-register="' + op + '"]');
    const output = panel.querySelector('div');
    const message = panel.querySelector('[role=status]');
    const table = panel.querySelector('table');
    const selected = () => Array.from(document.querySelectorAll('#form-order input[name="selected[]"]:checked'), el => Number(el.value));
    let revision = 0;
    function reset() {
        revision++;
        output.hidden = true;
        table.tBodies[0].replaceChildren();
        message.textContent = '';
        button('preview').disabled = !selected().length || selected().length > 100;
    }
    const orders = document.querySelector('#order');
    if (!orders) return;
    orders.addEventListener('change', reset);
    orders.addEventListener('click', event => {
        if (event.target.matches('input[type=checkbox]')) reset();
    });
    new MutationObserver(reset).observe(orders, {childList: true});
    reset();
    button('preview').onclick = async () => {
        reset();
        const id = revision;
        const ids = JSON.stringify(selected());
        button('preview').disabled = true;
        try {
            const response = await fetch(panel.dataset.url, {method: 'POST', body: new URLSearchParams({ids})});
            const data = await response.json();
            if (id !== revision || ids !== JSON.stringify(selected())) return;
            if (!response.ok || !Array.isArray(data.rows)) throw Error();
            for (const item of data.rows) {
                const row = table.tBodies[0].insertRow();
                for (const key of ['order_id','store_name','date_added','status','amount','currency_code']) {
                    row.insertCell().textContent = item[key] ?? '—';
                }
            }
            message.textContent = ' (' + data.rows.length + ')';
            output.hidden = false;
        } catch {
            if (id === revision) message.textContent = panel.dataset.error;
        } finally {
            if (id === revision) button('preview').disabled = false;
        }
    };
    button('csv').onclick = () => {
        const quote = value => '"' + (/^[\s\x00-\x1f]*[=+@\-＝＋＠－]/u.test(value) ? "'" : '') + value.replaceAll('"', '""') + '"';
        const csv = Array.from(table.rows, row => Array.from(row.cells, cell => quote(cell.textContent)).join(';')).join('\r\n');
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob(['\ufeff', csv], {type: 'text/csv;charset=utf-8'}));
        link.download = 'orders.csv';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 30000);
    };
    button('print').onclick = () => {
        const frame = document.createElement('iframe');
        frame.style.cssText = 'position:fixed;width:0;height:0;border:none';
        document.body.append(frame);
        const doc = frame.contentDocument;
        doc.title = panel.querySelector('summary').textContent;
        const style = doc.createElement('style');
        style.textContent = 'table{width:100%;border-collapse:collapse;font:10pt sans-serif}td,th{padding:4px;border:1px solid #888}tr{break-inside:avoid}';
        doc.head.append(style);
        doc.body.append(table.cloneNode(true));
        frame.contentWindow.onafterprint = () => frame.remove();
        frame.contentWindow.print();
    };
})();
