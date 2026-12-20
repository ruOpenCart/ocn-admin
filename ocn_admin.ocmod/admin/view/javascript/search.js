(() => {
  const root = document.getElementById('ocn-admin-search')
  if (!root || !root.dataset.url) return

  const input = root.querySelector('#ocn-admin-query')
  const toggle = root.querySelector('.ocn-search-toggle')
  const popup = root.querySelector('.ocn-search-popup')
  const list = root.querySelector('#ocn-search-results')
  const status = root.querySelector('#ocn-search-status')
  const compact = window.matchMedia('(max-width: 767.98px)')
  let timer
  let request
  let revision = 0
  let active = -1
  let links = []

  function cancel() {
    revision++
    clearTimeout(timer)
    request?.abort()
    request = null
  }

  function reset() {
    input.removeAttribute('aria-activedescendant')
    input.setAttribute('aria-expanded', 'false')
    list.replaceChildren()
    links = []
    active = -1
  }

  function hide(returnFocus = false) {
    cancel()
    reset()
    popup.hidden = true
    root.classList.remove('is-open')
    toggle.setAttribute('aria-expanded', 'false')
    if (returnFocus && compact.matches) toggle.focus()
  }

  function message(text, hidden = false) {
    popup.hidden = false
    status.classList.toggle('visually-hidden', hidden)
    status.textContent = text
  }

  function render(items) {
    reset()
    let group
    for (const item of items) {
      if (group !== item.group) {
        group = item.group
        const heading = document.createElement('div')
        heading.className = 'ocn-search-heading'
        heading.setAttribute('role', 'presentation')
        heading.textContent = group
        list.append(heading)
      }

      const link = document.createElement('a')
      link.href = item.href
      link.id = 'ocn-search-result-' + links.length
      link.tabIndex = -1
      link.setAttribute('role', 'option')
      link.setAttribute('aria-selected', 'false')
      link.setAttribute('aria-label', [group, item.label, item.detail].filter(Boolean).join(', '))
      const label = document.createElement('span')
      label.textContent = item.label
      const detail = document.createElement('small')
      detail.textContent = item.detail
      link.append(label, detail)
      list.append(link)
      links.push(link)
    }

    message(links.length ? root.dataset.count + ' ' + links.length : root.dataset.empty, !!links.length)
    input.setAttribute('aria-expanded', String(!!links.length))
    popup.scrollTop = 0
  }

  function search() {
    cancel()
    reset()
    const q = input.value.trim()
    if (!q) {
      popup.hidden = true
      return
    }
    if (Array.from(q).length < 2 && !/^\d$/.test(q)) {
      message(root.dataset.hint)
      return
    }

    const current = revision
    message(root.dataset.loading)
    timer = setTimeout(async () => {
      request = new AbortController()
      try {
        const response = await fetch(root.dataset.url, {
          method: 'POST', body: new URLSearchParams({q}), cache: 'no-store', signal: request.signal
        })
        if (!response.ok) throw new Error()
        const data = await response.json()
        if (!Array.isArray(data.results)) throw new Error()
        if (current === revision) render(data.results)
      } catch (error) {
        if (current === revision && error.name !== 'AbortError') message(root.dataset.error)
      }
    }, 240)
  }

  function select(index) {
    links[active]?.setAttribute('aria-selected', 'false')
    active = (index + links.length) % links.length
    const link = links[active]
    link.setAttribute('aria-selected', 'true')
    input.setAttribute('aria-activedescendant', link.id)
    link.scrollIntoView({block: 'nearest'})
  }

  toggle.addEventListener('click', () => {
    if (root.classList.contains('is-open')) return hide(true)
    root.classList.add('is-open')
    toggle.setAttribute('aria-expanded', 'true')
    input.focus()
  })
  root.querySelector('.ocn-search-close').addEventListener('click', () => hide(true))
  input.addEventListener('input', event => {
    if (!event.isComposing) search()
    else cancel()
  })
  input.addEventListener('focus', search)
  input.addEventListener('click', () => {
    if (popup.hidden && input.value.trim()) search()
  })
  root.addEventListener('keydown', event => {
    if (event.isComposing) return
    if (event.key === 'Escape') {
      event.preventDefault()
      hide(true)
      return
    }
    if (event.target !== input || !links.length) return
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault()
      select(event.key === 'ArrowDown' ? active + 1 : (active < 0 ? links.length - 1 : active - 1))
    } else if (event.key === 'Enter') {
      event.preventDefault()
      links[Math.max(0, active)].click()
    }
  })
  document.addEventListener('pointerdown', event => {
    if (!root.contains(event.target)) hide()
  })
  document.addEventListener('focusin', event => {
    if (!root.contains(event.target)) hide()
  })
  compact.addEventListener('change', () => hide())
  window.addEventListener('pagehide', () => hide())
})()
