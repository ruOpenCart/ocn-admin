(() => {
  const bar = document.getElementById('ocn-extension-search')
  const list = document.getElementById('extension')
  if (!bar || !list) return
  const input = bar.querySelector('input')
  const status = bar.querySelector('select')
  const output = bar.querySelector('output')
  const empty = bar.lastElementChild
  const normalize = text => text.toLocaleLowerCase().replaceAll('ё', 'е').replace(/[_-]/g, ' ')
  const url = new URL(location.href)
  input.value = url.searchParams.get('ocn_query') || ''
  status.value = url.searchParams.get('ocn_install') || ''
  function apply() {
    const groups = []
    for (const table of list.querySelectorAll(':scope > fieldset table')) {
      let parent
      for (const row of table.querySelectorAll('tbody > tr')) {
        if (!row.cells[1]) continue
        const name = normalize(row.cells[0].textContent)
        if (parent && row.cells[0].querySelector('.fa-folder-open')) {
          parent.children.push({row, name})
          continue
        }
        let code = ''
        let state = ''
        for (const link of row.querySelectorAll('a[href]')) {
          const params = new URL(link.href, document.baseURI).searchParams
          const route = params.get('route') || ''
          if (!/^extension\/\w+\.(uninstall|install)$/.test(route)) continue
          state = route.endsWith('.uninstall') ? 'installed' : 'available'
          code = [params.get('extension'), params.get('code')].join(' ')
        }
        parent = {row, name: name + ' ' + normalize(code), state, children: []}
        groups.push(parent)
      }
    }
    const terms = normalize(input.value).trim().split(/\s+/)
    let count = 0
    const supportsStatus = groups.some(group => group.state)
    status.disabled = !supportsStatus
    for (const group of groups) {
      const allowed = !supportsStatus || !status.value || group.state === status.value
      const matches = terms.every(t => group.name.includes(t))
      let found = false
      for (const child of group.children) {
        const hit = matches || terms.every(t => (group.name + ' ' + child.name).includes(t))
        found ||= hit
        child.row.hidden = !allowed || !hit
      }
      group.row.hidden = !allowed || !(found || matches)
      if (!group.row.hidden) count++
    }
    output.textContent = output.dataset.label + ' ' + count + ' / ' + groups.length
    empty.hidden = count !== 0 || groups.length === 0
  }
  function changed() {
    const address = new URL(location.href)
    for (const [key, value] of [['ocn_query', input.value.trim()], ['ocn_install', status.value]]) {
      if (value) address.searchParams.set(key, value)
      else address.searchParams.delete(key)
    }
    history.replaceState(history.state, '', address)
    const redirect = document.getElementById('input-redirect')
    if (redirect) redirect.value = address.href
    apply()
  }
  input.addEventListener('input', changed)
  status.addEventListener('change', changed)
  bar.querySelector('button').addEventListener('click', () => {
    input.value = status.value = ''
    changed()
    input.focus()
  })
  new MutationObserver(apply).observe(list, {childList: true, subtree: true})
  apply()
})()
