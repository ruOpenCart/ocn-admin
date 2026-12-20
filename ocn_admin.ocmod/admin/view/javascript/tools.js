(() => {
  const menu = document.getElementById('ocn-admin-tools')
  if (!menu) return
  const toggle = menu.querySelector('[data-maintenance-url]')
  const clear = menu.querySelector('[data-cache-url]')
  const flag = menu.querySelector('.ocn-maintenance-flag')
  const button = menu.querySelector('[data-bs-toggle]')
  const title = button.title
  const bar = document.createElement('div')
  bar.id = 'ocn-maintenance-bar'
  bar.setAttribute('role', 'status')
  bar.textContent = flag.title
  document.getElementById('content')?.prepend(bar)

  function render(active) {
    bar.hidden = !active
    menu.dataset.maintenance = active ? '1' : '0'
    button.title = active ? title + ' — ' + flag.title : title
    button.setAttribute('aria-label', button.title)
    if (toggle) {
      toggle.setAttribute('aria-checked', String(active))
      toggle.querySelector('i').className = 'fa-solid fs-4 ms-auto fa-toggle-' + (active ? 'on' : 'off')
    }
  }
  render(menu.dataset.maintenance === '1')

  function message(text, success) {
    document.getElementById('ocn-tools-message')?.remove()
    const notice = document.createElement('div')
    notice.id = 'ocn-tools-message'
    notice.className = 'alert alert-' + (success ? 'success' : 'danger')
    notice.setAttribute('role', success ? 'status' : 'alert')
    notice.textContent = text
    const close = document.createElement('button')
    close.type = 'button'
    close.className = 'btn-close'
    close.setAttribute('aria-label', menu.dataset.close)
    close.addEventListener('click', () => notice.remove())
    notice.append(close)
    document.body.append(notice)
    if (success) setTimeout(() => notice.remove(), 5000)
  }

  async function run(action) {
    if (menu.hasAttribute('aria-busy')) return
    const active = menu.dataset.maintenance === '1'
    const isMode = action === toggle
    if (!window.confirm(isMode ? (active ? toggle.dataset.off : toggle.dataset.on) : clear.dataset.confirm)) return
    menu.setAttribute('aria-busy', 'true')
    for (const el of [toggle, clear]) if (el) el.disabled = true
    try {
      const response = await fetch(isMode ? toggle.dataset.maintenanceUrl : clear.dataset.cacheUrl, {
        method: 'POST', cache: 'no-store',
        body: new URLSearchParams(isMode ? { expected: active ? '1' : '0', enabled: active ? '0' : '1' } : { clear: '1' })
      })
      const data = await response.json()
      if (typeof data.maintenance === 'boolean') {
        render(data.maintenance)
        const setting = document.querySelector('#input-maintenance[name="config_maintenance"]')
        if (setting) setting.checked = data.maintenance
      }
      message(data.success || data.error || menu.dataset.error, !!data.success)
    } catch {
      message(menu.dataset.error, false)
    } finally {
      menu.removeAttribute('aria-busy')
      for (const el of [toggle, clear]) if (el) el.disabled = false
    }
  }

  for (const action of [toggle, clear]) action?.addEventListener('click', () => run(action))
})()
