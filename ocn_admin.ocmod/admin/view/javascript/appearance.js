(() => {
  const key = 'ocn.admin.appearance:' + new URL('.', document.baseURI).pathname
  const preference = window.matchMedia('(prefers-color-scheme: dark)')
  const valid = value => ['light', 'dark', 'system'].includes(value) ? value : 'dark'
  let mode = 'dark'
  let menu

  try {
    mode = valid(localStorage.getItem(key))
  } catch {
    // The switch still works for this page if browser storage is blocked.
  }

  function apply() {
    const dark = mode === 'dark' || (mode === 'system' && preference.matches)
    document.documentElement.dataset.bsTheme = dark ? 'dark' : 'light'
    if (!menu) return

    const toggle = menu.querySelector('[data-bs-toggle]')
    const title = menu.querySelector('[role="group"]').getAttribute('aria-label')
    for (const item of menu.querySelectorAll('[data-appearance]')) {
      const selected = item.dataset.appearance === mode
      item.setAttribute('aria-pressed', String(selected))
      item.querySelector('.fa-check').classList.toggle('invisible', !selected)
      if (selected) {
        toggle.title = title + ' — ' + item.textContent.trim()
        toggle.setAttribute('aria-label', toggle.title)
        toggle.querySelector('i').className = item.querySelector('i').className + ' fs-5'
      }
    }
  }

  apply()
  preference.addEventListener('change', () => {
    if (mode === 'system') apply()
  })
  window.addEventListener('storage', event => {
    if (event.key !== key && event.key !== null) return
    mode = valid(event.newValue)
    apply()
  })

  document.addEventListener('DOMContentLoaded', () => {
    menu = document.getElementById('ocn-appearance')
    if (!menu) return
    apply()

    // Leave room for all six controls on narrow screens without changing desktop spacing.
    const narrow = window.matchMedia('(max-width: 389px)')
    const header = menu.closest('#header')
    if (header) {
      const compact = () => {
        for (const item of header.querySelectorAll('.container-fluid, #button-menu, .navbar-nav > li > .nav-link')) {
          item.classList.toggle('px-2', narrow.matches)
        }
        menu.querySelector('[data-bs-toggle]').classList.toggle('px-3', !narrow.matches)
      }
      narrow.addEventListener('change', compact)
      compact()
    }

    menu.addEventListener('click', event => {
      const item = event.target.closest('[data-appearance]')
      if (!item) return
      mode = valid(item.dataset.appearance)
      try {
        localStorage.setItem(key, mode)
      } catch {
        // Session-only access to the switch remains available.
      }
      apply()
      menu.querySelector('[data-bs-toggle]').focus()
    })
  }, {once: true})
})()
