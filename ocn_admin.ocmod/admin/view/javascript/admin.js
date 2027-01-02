(() => {
  const root = document.querySelector('#ocn-admin-editor')
  if (!root) return
  const form = root.querySelector('#form-admin')
  const message = form.querySelector('[data-message]')
  const historyPanel = form.querySelector('[data-settings-history]')
  const tabs = [...form.querySelectorAll('[data-tab]')]

  const mode = form.elements.menu_mode
  const status = form.elements.namedItem('input-status')
  const menuOptions = form.querySelector('#ocn-admin-menu-options')
  mode?.addEventListener('change', () => { menuOptions.hidden = mode.value !== 'compact' })
  const menuChanged = () => (status && status.checked !== status.defaultChecked)
    || [...form.querySelectorAll('#ocn-admin-menu input[type="checkbox"]')].some(input => input.checked !== input.defaultChecked)
    || (mode && !mode.selectedOptions[0].defaultSelected)

  const modal = document.getElementById('ocn-xml')
  modal?.addEventListener('ocn:opening', () => {
    const source = modal.querySelector('select')
    const file = modal.querySelector('input[type=file]')
    const field = modal.querySelector('textarea')
    const status = modal.querySelector('[role=status]')
    const draft = modal.querySelector('[data-draft]')
    const comparison = modal.querySelector('[data-comparison]')
    const preview = modal.querySelector('[data-preview]')
    const apply = modal.querySelector('[data-apply]')
    const rollback = modal.querySelector('[data-rollback]')
    const edit = modal.querySelector('[data-edit]')
    const body = modal.querySelector('.ocn-ui-body')
    const options = modal.querySelector('[data-xml-options]').dataset
    let ticket = ''
    let busy = false
    const template = '<?xml version="1.0" encoding="utf-8"?>\n<modification>\n  <name></name>\n  <code></code>\n  <version>1.0.0</version>\n  <author></author>\n  <file path="">\n    <operation>\n      <search><![CDATA[]]></search>\n      <add position="after"><![CDATA[]]></add>\n    </operation>\n  </file>\n</modification>\n'
    field.value = template
    const editor = window.CodeMirror?.fromTextArea(field, {mode: 'xml', lineNumbers: true, lineWrapping: true, screenReaderLabel: 'XML'})
    const value = () => editor ? editor.getValue() : field.value
    let original = value()
    let previous = ''

    function report(text, success = false) {
      status.className = 'me-auto ' + (success ? 'text-success' : 'text-danger')
      status.textContent = text
    }
    function lock(active) {
      busy = active
      body.setAttribute('aria-busy', String(active))
      source.disabled = file.disabled = field.readOnly = active
      editor?.setOption('readOnly', active)
      for (const button of modal.querySelectorAll('button')) button.disabled = active
      if (apply) apply.disabled = active || !ticket || !options.applyUrl
    }

    function invalidate() {
      ticket = ''
      report('')
      if (!preview) return
      draft.hidden = preview.hidden = false
      comparison.hidden = edit.hidden = apply.hidden = true
      apply.disabled = true
      if (rollback) rollback.hidden = false
      comparison.querySelector('tbody').replaceChildren()
      comparison.querySelector('[data-diff]').replaceChildren()
    }

    function back() {
      invalidate()
      body.scrollTop = 0
      editor?.refresh()
      if (editor) editor.focus()
      else field.focus()
    }

    editor?.on('change', invalidate)
    field.addEventListener('input', invalidate)
    edit?.addEventListener('click', back)
    modal.addEventListener('ocn:dismiss', event => {
      if (busy) event.preventDefault()
    })
    const refreshEditor = () => requestAnimationFrame(() => editor?.refresh())
    refreshEditor()
    modal.addEventListener('ocn:opening', refreshEditor)
    window.addEventListener('beforeunload', event => {
      if (value() !== original) {
        event.preventDefault()
        event.returnValue = true
      }
    })

    async function load(read, selected) {
      if (value() !== original && !window.confirm(options.discard)) {
        source.value = previous
        return
      }
      invalidate()
      lock(true)
      try {
        const xml = await read()
        if (typeof xml !== 'string' || !xml || xml.length > 2097152) throw new Error()
        if (editor) {
          editor.setValue(xml)
          editor.clearHistory()
        } else {
          field.value = xml
        }
        original = value()
        previous = source.value = selected
        report('')
      } catch {
        source.value = previous
        report(options.failure)
      } finally {
        lock(false)
      }
    }

    source.addEventListener('change', () => load(async () => {
      if (!source.value) return template
      const url = new URL(options.url, document.baseURI)
      url.searchParams.set('modification_id', source.value)
      const response = await fetch(url, {cache: 'no-store'})
      if (!response.ok) throw new Error()
      return (await response.json()).xml
    }, source.value))

    file.addEventListener('change', () => {
      const input = file.files[0]
      file.value = ''
      if (!input) return
      if (input.size > 2097152) return report(options.failure)
      load(async () => new TextDecoder('utf-8', {fatal: true}).decode(await input.arrayBuffer()), '')
    })

    function validate() {
      const xml = value()
      if (/<!DOCTYPE|<!ENTITY/i.test(xml)) return report(options.invalid)
      const doc = new DOMParser().parseFromString(xml, 'application/xml')
      const root = doc.documentElement
      const code = root.querySelector(':scope > code')?.textContent.trim()
      const files = [...root.querySelectorAll(':scope > file')]
      if (doc.querySelector('parsererror') || root.tagName !== 'modification' || !code ||
          !root.querySelector(':scope > name')?.textContent.trim() || !files.length ||
          files.some(f => !f.getAttribute('path')?.trim() || !f.querySelector(':scope > operation'))) return report(options.invalid)
      const operations = root.querySelectorAll('file > operation')
      for (const op of operations) {
        if (!op.querySelector(':scope > search')?.textContent || !op.querySelector(':scope > add')) return report(options.invalid)
      }
      report(options.valid + operations.length, true)
      return code
    }

    modal.querySelector('[data-validate]').addEventListener('click', validate)
    function element(tag, text) {
      const node = document.createElement(tag)
      node.textContent = text ?? '—'
      return node
    }

    function compare(data) {
      const rows = comparison.querySelector('tbody')
      const diff = comparison.querySelector('[data-diff]')
      const warning = comparison.querySelector('[data-warning]')
      const headings = [...comparison.querySelectorAll('thead th')].map(th => th.textContent)
      for (const operation of data.operations) {
        const row = document.createElement('tr')
        for (const key of ['file', 'line', 'matches', 'changes', 'status']) {
          let display = operation[key]
          if (key === 'status' && Object.hasOwn(comparison.dataset, display)) display = comparison.dataset[display]
          if (key === 'line' && !display) display = '—'
          const cell = element('td', display)
          cell.dataset.label = headings[row.cells.length]
          row.append(cell)
        }
        rows.append(row)
      }
      for (const change of data.diff) {
        const group = document.createElement('section')
        group.className = 'ocn-xml-change'
        group.append(element('h4', change.file))
        for (const side of ['before', 'after']) {
          const panel = document.createElement('div')
          panel.className = 'ocn-xml-' + side
          panel.append(element('strong', options[side]), element('pre', change[side]))
          group.append(panel)
        }
        diff.append(group)
      }
      ticket = typeof data.ticket === 'string' ? data.ticket : ''
      warning.textContent = data.warning || (ticket ? '' : options.blocked)
      warning.hidden = !warning.textContent
      draft.hidden = preview.hidden = true
      if (rollback) rollback.hidden = true
      comparison.hidden = edit.hidden = apply.hidden = false
      report('')
      body.scrollTop = 0
      comparison.querySelector('h3').focus({ preventScroll: true })
    }

    async function request(action) {
      if (busy) return
      const labels = options
      const url = labels[action + 'Url']
      if (!url) return
      if (action === 'preview') {
        invalidate()
        if (!validate()) return
      } else if (action === 'apply') {
        if (!ticket || !window.ocnRiskText || !window.confirm(labels.confirm + '\n\n' + window.ocnRiskText)) return
      } else if (!window.ocnRiskText || !window.confirm(labels.undo + '\n' + rollback.querySelector('span').textContent + '\n\n' + window.ocnRiskText)) return

      const payload = action === 'rollback' ? { ticket: labels.rollbackTicket } :
        { xml: value(), modification_id: Number(source.value) }
      if (action === 'apply') payload.ticket = ticket
      if (action !== 'preview') payload.ocn_risk_ack = '1'
      lock(true)
      report(labels.loading, true)
      try {
        const response = await fetch(url, {
          method: 'POST', cache: 'no-store',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
          body: JSON.stringify(payload)
        })
        const data = await response.json()
        if (!response.ok || data.error) {
          ticket = ''
          report(data.error || labels.request)
          return
        }
        if (action === 'preview') {
          if (payload.xml !== value() || payload.modification_id !== Number(source.value)) return invalidate()
          compare(data)
        } else {
          if (!data.success) throw new Error()
          original = value()
          ticket = ''
          window.alert(data.success)
          location.reload()
        }
      } catch {
        ticket = ''
        report(labels.request)
      } finally {
        lock(false)
      }
    }

    preview?.addEventListener('click', () => request('preview'))
    apply?.addEventListener('click', () => request('apply'))
    rollback?.addEventListener('click', () => request('rollback'))
    modal.querySelector('[data-export]').addEventListener('click', () => {
      const code = validate()
      if (!code) return
      const link = document.createElement('a')
      link.download = code.replace(/[^a-z0-9_-]+/gi, '_').slice(0, 80) + '.ocmod.xml'
      link.href = URL.createObjectURL(new Blob([value()], {type: 'application/xml'}))
      link.click()
      setTimeout(() => URL.revokeObjectURL(link.href), 1000)
    })
  }, {once: true})

  const reset = root.querySelector('[data-settings-reset]')
  reset?.addEventListener('click', () => {
    if (form.hasAttribute('aria-busy') || !window.confirm(reset.dataset.confirm)) return
    location.reload()
  })

  function select(button) {
    for (const item of tabs) {
      item.setAttribute('aria-selected', String(item === button))
      item.tabIndex = item === button ? 0 : -1
      document.getElementById(item.getAttribute('aria-controls')).hidden = item !== button
    }
  }

  for (const item of tabs) {
    item.addEventListener('click', () => select(item))
    item.addEventListener('keydown', event => {
      const index = tabs.indexOf(item)
      const target = {
        ArrowLeft: (index + tabs.length - 1) % tabs.length,
        ArrowRight: (index + 1) % tabs.length,
        Home: 0,
        End: tabs.length - 1
      }[event.key]
      if (target === undefined) return
      event.preventDefault()
      select(tabs[target])
      tabs[target].focus()
    })
  }

  if (location.hash === '#ocn-admin-menu') select(form.querySelector('[data-tab="menu"]'))
  if (location.hash === '#ocn-admin-workspace') {
    const workspace = form.querySelector('[data-tab="workspace"]')
    if (workspace) select(workspace)
  }

  form.addEventListener('submit', async event => {
    event.preventDefault()
    if (form.hasAttribute('aria-busy')) return
    message.hidden = true
    form.setAttribute('aria-busy', 'true')
    try {
      const response = await fetch(form.action, { method: 'POST', body: new FormData(form) })
      const data = await response.json()
      if (!response.ok || !data.success) {
        const errors = data.error || {}
        throw new Error((typeof errors === 'string' ? errors : Object.values(errors).join(' ')) || form.dataset.failure)
      }
      if (event.submitter?.value === 'save_close') return location.assign(root.querySelector('[data-back]').href)
      if (menuChanged()) {
        const hash = form.querySelector('[data-tab="menu"]').getAttribute('aria-selected') === 'true' ? '#ocn-admin-menu' : ''
        history.replaceState(null, '', location.pathname + location.search + hash)
        return location.reload()
      }
      historyPanel?.dispatchEvent(new Event('ocn:settings-saved'))
      message.className = 'alert alert-success'
      message.textContent = data.success
    } catch (error) {
      message.className = 'alert alert-danger'
      message.textContent = error instanceof SyntaxError ? form.dataset.failure : error.message
    } finally {
      form.removeAttribute('aria-busy')
      message.hidden = false
      message.scrollIntoView({ block: 'center' })
    }
  })
})()
