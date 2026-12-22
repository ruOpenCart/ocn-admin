(() => {
  const bar = document.getElementById('ocn-extension-search')
  const list = document.getElementById('extension')
  if (!bar || !list) return
  const input = bar.querySelector('input[type="search"]')
  const own = bar.querySelector('#ocn-filter-own')
  const updates = bar.querySelector('#ocn-filter-updates')
  const packages = new Set(updates.dataset.packages.split(' ').filter(Boolean))
  const status = bar.querySelector('select')
  const output = bar.querySelector('output')
  const empty = bar.lastElementChild
  const normalize = text => text.toLocaleLowerCase().replaceAll('ё', 'е').replace(/[_-]/g, ' ')
  const url = new URL(location.href)
  input.value = url.searchParams.get('ocn_query') || ''
  status.value = url.searchParams.get('ocn_install') || ''
  own.checked = url.searchParams.get('ocn_only') === '1'
  updates.checked = !updates.disabled && url.searchParams.get('ocn_updates') === '1'
  // OpenCart templates mark disabled rows with opacity-50. Marketplace uses
  // the raw numeric setting in its status column instead.
  function enabled(row, type) {
    if (type === 'marketplace') return row.cells[1].textContent.trim() === '1'
    return !row.classList.contains('opacity-50')
  }
  function apply() {
    const groups = []
    for (const table of list.querySelectorAll(':scope > fieldset table')) {
      let parent
      for (const row of table.querySelectorAll('tbody > tr')) {
        if (!row.cells[1]) continue
        const name = normalize(row.cells[0].textContent)
        let extension
        for (const link of row.querySelectorAll('a[href]')) {
          const params = new URL(link.href, document.baseURI).searchParams
          const match = /^extension\/(\w+)\.(uninstall|install)$/.exec(params.get('route') || '')
          if (!match) continue
          const pkg = params.get('extension') || ''
          const code = params.get('code') || ''
          extension = {
            row, pkg, type: match[1], state: match[2] === 'uninstall' ? 'installed' : 'available',
            name: name + ' ' + normalize(pkg + ' ' + code), children: []
          }
          break
        }
        if (!extension && parent && (row.cells[0].querySelector('.fa-folder-open') || ['theme', 'analytics'].includes(parent.type))) {
          parent.children.push({row, name})
          continue
        }
        parent = extension || {row, name, pkg: '', state: '', children: []}
        groups.push(parent)
      }
    }
    const terms = normalize(input.value).trim().split(/\s+/)
    let count = 0
    const supportsStatus = groups.some(group => group.state)
    status.disabled = !supportsStatus
    for (const group of groups) {
      const mode = status.disabled ? '' : status.value
      const activity = mode === 'enabled' || mode === 'disabled'
      const allowed = (!own.checked || group.pkg.startsWith('ocn_')) &&
        (!updates.checked || packages.has(group.pkg)) &&
        (!mode || group.state === (activity ? 'installed' : mode))
      const hit = ({row, name}) => allowed && (!activity || enabled(row, group.type) === (mode === 'enabled')) &&
        terms.every(t => (group.name + ' ' + name).includes(t))
      let found = false
      for (const child of group.children) {
        child.row.hidden = !hit(child)
        if (!child.row.hidden) found = true
      }
      // Parent and instance/store criteria must match the same child.
      group.row.hidden = group.children.length ? !found : !hit({row: group.row, name: ''})
      if (!group.row.hidden) count++
    }
    output.textContent = output.dataset.label + ' ' + count + ' / ' + groups.length
    empty.hidden = count !== 0 || groups.length === 0
  }
  function changed() {
    const address = new URL(location.href)
    for (const [key, value] of [['ocn_query', input.value.trim()], ['ocn_install', status.value], ['ocn_only', own.checked ? '1' : ''], ['ocn_updates', updates.checked ? '1' : '']]) {
      if (value) address.searchParams.set(key, value)
      else address.searchParams.delete(key)
    }
    history.replaceState(history.state, '', address)
    const redirect = document.getElementById('input-redirect')
    if (redirect) redirect.value = address.href
    apply()
  }
  input.addEventListener('input', changed)
  for (const filter of [status, own, updates]) filter.addEventListener('change', changed)
  bar.querySelector('button').addEventListener('click', () => {
    input.value = status.value = ''
    own.checked = updates.checked = false
    changed()
    input.focus()
  })
  new MutationObserver(apply).observe(list, {childList: true, subtree: true})
  apply()
})()
