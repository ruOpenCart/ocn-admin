(() => {
  const form = document.querySelector('#form-filter[data-ocn-products]')
  const list = document.getElementById('product')
  if (!form || !list) return

  const controls = form.elements
  const add = document.querySelector('[data-ocn-add-product]')
  const error = document.createElement('div')
  error.className = 'alert alert-danger mt-3'
  error.setAttribute('role', 'alert')
  error.hidden = true
  form.after(error)
  let pending

  const lookups = ['filter_category', 'filter_manufacturer']
  for (const name of lookups) {
    const field = controls[name]
    field.addEventListener('input', () => { controls[name + '_id'].value = '' })
    // Core autocomplete sets the hidden ID without dispatching a change event.
    field.addEventListener('focus', () => field.setCustomValidity(''))
    field.addEventListener('input', () => field.setCustomValidity(''))
  }

  for (const name of ['price', 'quantity']) {
    const label = form.querySelector('label[for="input-' + name + '-from"]').textContent
    for (const side of ['from', 'to']) {
      const field = controls['filter_' + name + '_' + side]
      field.inputMode = name === 'price' ? 'decimal' : 'numeric'
      field.setAttribute('aria-label', label + ' ' + field.placeholder)
      field.addEventListener('input', () => {
        controls['filter_' + name + '_from'].setCustomValidity('')
        controls['filter_' + name + '_to'].setCustomValidity('')
      })
    }
  }

  function validate() {
    for (const name of lookups) {
      const field = controls[name]
      field.setCustomValidity(field.value.trim() && !controls[name + '_id'].value ? form.dataset.choose : '')
    }
    for (const name of ['price', 'quantity']) {
      const from = controls['filter_' + name + '_from']
      const to = controls['filter_' + name + '_to']
      const pattern = name === 'price' ? /^-?\d+(?:\.\d+)?$/ : /^-?\d+$/
      for (const field of [from, to]) {
        field.value = field.value.trim().replace(',', '.')
        field.setCustomValidity(field.value && !pattern.test(field.value) ? form.dataset.range : '')
      }
      if (from.value && to.value && Number(from.value) > Number(to.value)) to.setCustomValidity(form.dataset.range)
    }
    return form.reportValidity()
  }

  async function refresh(url) {
    pending?.abort()
    const controller = new AbortController()
    pending = controller
    error.hidden = true
    list.setAttribute('aria-busy', 'true')
    url.searchParams.set('route', 'catalog/product.list')
    try {
      const response = await fetch(url, {cache: 'no-store', signal: controller.signal})
      const html = await response.text()
      if (controller !== pending) return
      const template = document.createElement('template')
      template.innerHTML = html
      if (!response.ok || !template.content.querySelector('#form-product')) throw new Error()

      list.replaceChildren(template.content)
      url.searchParams.set('route', 'catalog/product')
      window.history.pushState({}, '', url)
      if (add) {
        url.searchParams.set('route', 'catalog/product.form')
        add.href = url.href
      }
      if (list.getBoundingClientRect().top < 0) list.scrollIntoView({block: 'start'})
    } catch {
      if (controller === pending) error.hidden = false
    } finally {
      if (controller === pending) {
        pending = null
        list.removeAttribute('aria-busy')
      }
    }
  }

  error.textContent = form.dataset.error

  function apply(event) {
    event.preventDefault()
    event.stopImmediatePropagation()
    if (!validate()) return

    const url = new URL(window.location.href)
    for (const key of [...url.searchParams.keys()]) {
      if (key.startsWith('filter_') || key === 'page') url.searchParams.delete(key)
    }
    for (const [key, value] of new FormData(form)) {
      if (key.startsWith('filter_') && !lookups.includes(key) && value.trim()) url.searchParams.set(key, value.trim())
    }
    refresh(url)
  }

  // Keep the original autocomplete widgets and the normal copy/delete handlers.
  form.querySelector('#button-filter').addEventListener('click', apply, true)
  form.addEventListener('submit', apply, true)
  form.addEventListener('keydown', event => {
    if (event.key === 'Enter' && !event.isComposing && event.target.matches('input[type=text]')) apply(event)
  })
  form.addEventListener('reset', event => {
    for (const field of form.querySelectorAll('input,select')) {
      field.setCustomValidity('')
      if (field.type === 'checkbox') field.checked = false
      else field.value = ''
    }
    apply(event)
  }, true)
  list.addEventListener('click', event => {
    const link = event.target.closest('thead a, .pagination a')
    if (!link) return
    event.preventDefault()
    event.stopImmediatePropagation()
    const url = new URL(link.href)
    if (event.ctrlKey || event.metaKey || event.shiftKey) {
      url.searchParams.set('route', 'catalog/product')
      window.open(url, '_blank', 'noopener')
    } else refresh(url)
  }, true)
  window.addEventListener('popstate', () => window.location.reload())
})()
