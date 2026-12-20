(() => {
  const root = document.querySelector('#ocn-admin-editor')
  if (!root) return
  const form = root.querySelector('#form-admin')
  const message = form.querySelector('[data-message]')
  const historyPanel = form.querySelector('[data-settings-history]')
  const tabs = [...form.querySelectorAll('[data-tab]')]

  const modal = document.getElementById('ocn-xml')
  modal?.addEventListener('shown.bs.modal', () => {
    const source = modal.querySelector('select')
    const file = modal.querySelector('input[type=file]')
    const field = modal.querySelector('textarea')
    const status = modal.querySelector('[role=status]')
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
    editor?.on('change', () => report(''))
    field.addEventListener('input', () => report(''))
    modal.addEventListener('shown.bs.modal', () => editor?.refresh())
    window.addEventListener('beforeunload', event => {
      if (value() !== original) {
        event.preventDefault()
        event.returnValue = true
      }
    })

    async function load(read, selected) {
      if (value() !== original && !window.confirm(modal.dataset.discard)) {
        source.value = previous
        return
      }
      source.disabled = file.disabled = field.readOnly = true
      editor?.setOption('readOnly', true)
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
        report(modal.dataset.failure)
      } finally {
        source.disabled = file.disabled = field.readOnly = false
        editor?.setOption('readOnly', false)
      }
    }

    source.addEventListener('change', () => load(async () => {
      if (!source.value) return template
      const url = new URL(modal.dataset.url, document.baseURI)
      url.searchParams.set('modification_id', source.value)
      const response = await fetch(url, {cache: 'no-store'})
      if (!response.ok) throw new Error()
      return (await response.json()).xml
    }, source.value))

    file.addEventListener('change', () => {
      const input = file.files[0]
      file.value = ''
      if (!input) return
      if (input.size > 2097152) return report(modal.dataset.failure)
      load(async () => new TextDecoder('utf-8', {fatal: true}).decode(await input.arrayBuffer()), '')
    })

    function validate() {
      const xml = value()
      if (/<!DOCTYPE|<!ENTITY/i.test(xml)) return report(modal.dataset.invalid)
      const doc = new DOMParser().parseFromString(xml, 'application/xml')
      const root = doc.documentElement
      const code = root.querySelector(':scope > code')?.textContent.trim()
      const files = [...root.querySelectorAll(':scope > file')]
      if (doc.querySelector('parsererror') || root.tagName !== 'modification' || !code ||
          !root.querySelector(':scope > name')?.textContent.trim() || !files.length ||
          files.some(f => !f.getAttribute('path')?.trim() || !f.querySelector(':scope > operation'))) return report(modal.dataset.invalid)
      const operations = root.querySelectorAll('file > operation')
      for (const op of operations) {
        if (!op.querySelector(':scope > search')?.textContent || !op.querySelector(':scope > add')) return report(modal.dataset.invalid)
      }
      report(modal.dataset.valid + operations.length, true)
      return code
    }

    modal.querySelector('[data-validate]').addEventListener('click', validate)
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
      if (event.submitter?.hasAttribute('data-close')) return location.assign(root.querySelector('[data-back]').href)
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
