(() => {
  const parent = path => path.slice(0, Math.max(0, path.lastIndexOf('/')))
  const valid = path => typeof path === 'string' && path.length > 0 && !path.includes('\\') &&
    path.split('/').every(part => part && part !== '.' && part !== '..')
  const resolve = selector => {
    if (!selector || selector === 'undefined') return null
    if (selector.startsWith('#')) return document.getElementById(selector.slice(1))
    try { return document.querySelector(selector) } catch { return null }
  }

  window.ocnFilemanager = modal => {
    if (!modal || modal.dataset.fmReady) return
    modal.dataset.fmReady = '1'
    const data = modal.dataset
    const ui = Object.fromEntries([...modal.querySelectorAll('[data-fm]')].map(el => [el.dataset.fm, el]))
    const folders = modal.querySelector('.ocn-fm-folders')
    const mobile = matchMedia('(max-width: 767px)')
    if (folders) folders.open = !mobile.matches

    const target = resolve(data.target)
    const thumb = resolve(data.thumb)
    const current = target?.value?.startsWith('catalog/') ? target.value.slice(8) : ''
    const key = 'ocn.admin.files:' + new URL('.', document.baseURI).pathname + ':' + data.userId
    const canModify = data.canModify === '1'
    const limits = [24, 48, 96]
    let saved = {}
    try { saved = JSON.parse(localStorage.getItem(key)) || {} } catch {}
    let directory = valid(current) ? parent(current) : valid(saved.directory) ? saved.directory : ''
    let limit = limits.includes(saved.limit) ? saved.limit : 24
    let page = 1
    let selection = null
    let reading = null
    let writing = false
    let closed = false
    let timer
    let uploadRequest
    const lifetime = new AbortController()

    function url(route = 'extension/ocn_admin/other/admin.files') {
      const link = new URL('index.php', document.baseURI)
      link.searchParams.set('route', route)
      link.searchParams.set('user_token', data.userToken)
      return link
    }

    function message(text = '', level = 'info') {
      ui.message.classList.remove('alert-danger', 'alert-success', 'alert-warning', 'alert-info')
      ui.message.classList.add('alert', 'alert-' + level)
      ui.message.textContent = text
      ui.message.hidden = !text
    }

    function select(item, button) {
      selection = item
      for (const el of ui.items.querySelectorAll('.ocn-fm-item')) {
        el.classList.toggle('active', el === button)
        el.setAttribute('aria-pressed', String(el === button))
      }
      ui.selected.textContent = item?.path || ''
      ui.select.textContent = item?.type === 'directory' ? data.open : data.select
      ui.select.disabled = !item || writing || (item.type !== 'directory' && !target && !data.ckeditor)
      ui.delete.disabled = !canModify || !item || writing
    }

    function accept() {
      if (!selection || writing || reading) return
      if (selection.type === 'directory') return navigate(selection.path)
      if (!valid(selection.path)) return message(data.error, 'danger')
      if (data.ckeditor) {
        const editor = window.CKEDITOR?.instances?.[data.ckeditor]
        if (!editor?.insertHtml) return message(data.error, 'danger')
        try {
          const src = new URL(selection.href, document.baseURI)
          if (!['https:', 'http:'].includes(src.protocol)) throw new Error()
          const image = document.createElement('img')
          image.src = src.href
          image.alt = ''
          image.title = ''
          editor.insertHtml(image.outerHTML)
        } catch {
          return message(data.error, 'danger')
        }
      } else if (target) {
        if (thumb) thumb.src = selection.thumb
        target.value = 'catalog/' + selection.path
        target.dispatchEvent(new Event('input', {bubbles: true}))
        target.dispatchEvent(new Event('change', {bubbles: true}))
      } else {
        return
      }
      const instance = window.bootstrap?.Modal?.getInstance(modal)
      if (instance) instance.hide()
      else modal.querySelector('[data-bs-dismiss="modal"]')?.click()
    }

    function navigate(path) {
      if (writing) return
      ui.search.value = ''
      if (mobile.matches && folders) folders.open = false
      load(path)
    }

    function locationButton(name, path, tree) {
      const el = document.createElement('button')
      el.type = 'button'
      el.className = tree ? 'ocn-fm-node' : 'ocn-fm-crumb'
      if (tree) {
        const icon = document.createElement('i')
        icon.className = 'fa-solid ' + (path === directory ? 'fa-folder-open' : 'fa-folder')
        icon.setAttribute('aria-hidden', 'true')
        el.append(icon)
      }
      el.append(name)
      el.title = path || data.root
      el.style.setProperty('--level', path ? path.split('/').length : 0)
      if (path === directory) {
        el.classList.add('active')
        el.setAttribute('aria-current', 'location')
      }
      el.addEventListener('click', () => navigate(path))
      return el
    }

    function locations(tree) {
      const children = new Map()
      for (const node of tree) {
        if (!valid(node.path)) continue
        const base = parent(node.path)
        if (!children.has(base)) children.set(base, [])
        children.get(base).push(node)
      }
      const nodes = [locationButton(data.root, '', true)]
      const stack = [...(children.get('') || [])].reverse()
      const seen = new Set()
      while (stack.length) {
        const node = stack.pop()
        if (seen.has(node.path)) continue
        seen.add(node.path)
        nodes.push(locationButton(node.name, node.path, true))
        const next = children.get(node.path) || []
        for (let i = next.length - 1; i >= 0; i--) stack.push(next[i])
      }
      ui.tree.replaceChildren(...nodes)
      ui.breadcrumbs.replaceChildren(locationButton(data.root, '', false))
      let path = ''
      for (const part of directory.split('/').filter(Boolean)) {
        path = path ? path + '/' + part : part
        const divider = document.createElement('span')
        divider.setAttribute('aria-hidden', 'true')
        divider.textContent = '/'
        ui.breadcrumbs.append(divider, locationButton(part, path, false))
      }
    }

    function tile(item, search) {
      const button = document.createElement('button')
      button.type = 'button'
      button.className = 'ocn-fm-item'
      button.title = item.path
      const folder = item.type === 'directory'
      const picture = document.createElement(folder ? 'i' : 'img')
      if (folder) {
        picture.className = 'fa-solid fa-folder'
        picture.setAttribute('aria-hidden', 'true')
      } else {
        picture.className = 'ocn-fm-thumb'
        picture.alt = ''
        picture.loading = 'lazy'
        picture.src = item.thumb
      }
      const name = document.createElement('span')
      name.className = 'ocn-fm-name'
      name.textContent = item.name
      button.append(picture, name)
      if (search) {
        const path = document.createElement('small')
        path.className = 'ocn-fm-path'
        path.textContent = parent(item.path) || data.root
        button.append(path)
      }
      button.addEventListener('click', () => {
        if (!writing && !reading) select(item, button)
      })
      button.addEventListener('dblclick', accept)
      button.addEventListener('keydown', event => {
        if (event.key !== 'Enter' || writing || reading) return
        event.preventDefault()
        select(item, button)
        accept()
      })
      return button
    }

    function render(result, search, preferred) {
      directory = result.directory
      page = Number(result.page)
      limit = Number(result.limit)
      ui.limit.value = String(limit)
      try { localStorage.setItem(key, JSON.stringify({directory, limit})) } catch {}
      locations(result.tree)
      const pages = Math.max(1, Math.ceil(result.total / limit))
      ui.up.disabled = !directory
      ui.prev.disabled = page <= 1
      ui.next.disabled = page >= pages
      ui.page.textContent = (search ? data.searchResults + ' ' : '') + page + ' / ' + pages + ' · ' + result.total
      const items = result.items.filter(item => valid(item.path))
      const buttons = items.map(item => tile(item, search))
      ui.items.replaceChildren(...buttons)
      ui.drop.scrollTop = 0
      const index = items.findIndex(item => item.path === preferred)
      select(items[index], buttons[index])
      if (index >= 0) buttons[index].scrollIntoView({block: 'nearest'})
      if (result.truncated) message(data.truncated, 'warning')
      else message(items.length ? '' : data.empty)
    }

    function stopRead() {
      clearTimeout(timer)
      reading?.abort()
      reading = null
      ui.items.removeAttribute('aria-busy')
      ui.create.disabled = ui.upload.disabled = !canModify
    }

    async function load(path = directory, number = 1, preferred = '') {
      if (closed || writing) return false
      stopRead()
      const controller = new AbortController()
      reading = controller
      const search = ui.search.value.trim()
      const link = url()
      for (const [name, value] of Object.entries({directory: path, search, page: number, limit: ui.limit.value, preferred})) {
        link.searchParams.set(name, value)
      }
      select(null)
      ui.items.setAttribute('aria-busy', 'true')
      ui.create.disabled = ui.upload.disabled = true
      message(data.loading)
      try {
        const response = await fetch(link, {cache: 'no-store', signal: controller.signal})
        const result = await response.json()
        if (controller !== reading || closed) return false
        if (result.error && path) {
          ui.search.value = ''
          const ok = await load('')
          if (ok) message(result.error, 'warning')
          return false
        }
        if (!response.ok || result.error || !Array.isArray(result.items) || !Array.isArray(result.tree)) {
          message(result.error || data.error, 'danger')
          return false
        }
        render(result, search, preferred)
        return true
      } catch {
        if (controller === reading && !closed) message(data.error, 'danger')
        return false
      } finally {
        if (controller === reading) {
          reading = null
          ui.items.removeAttribute('aria-busy')
          ui.create.disabled = ui.upload.disabled = !canModify
        }
      }
    }

    function busy(value) {
      writing = value
      for (const element of [ui.search, ui.limit, ui.refresh, ui.files, ui.upload, ui.translit, ui.folder, ui.create]) {
        element.disabled = value
      }
      ui.webp.disabled = value || data.canWebp !== '1'
      ui.drop.classList.toggle('is-busy', value)
      select(null)
    }

    function form(action) {
      const body = new FormData()
      body.set('action', action)
      body.set('directory', directory)
      body.set('translit', ui.translit.checked ? '1' : '0')
      return body
    }

    async function change(remove) {
      if (!canModify || writing || reading || closed) return
      const body = remove ? new FormData() : form('folder')
      if (remove) {
        if (!selection || !valid(selection.path) || !window.confirm(data.confirm + '\n' + selection.path)) return
        body.append('path[]', selection.path)
      } else {
        const folder = ui.folder.value.trim()
        if (!folder) return message(data.folderRequired, 'warning')
        body.set('folder', folder)
      }
      stopRead()
      busy(true)
      let result
      try {
        const response = await fetch(remove ? url('common/filemanager.delete') : url(), {
          method: 'POST', body, signal: lifetime.signal
        })
        result = await response.json()
        if (!response.ok || !result.success) return message(result.error || data.error, 'danger')
      } catch {
        if (!closed) message(data.error, 'danger')
        return
      } finally {
        busy(false)
      }

      if (!remove) {
        ui.folder.value = ''
        ui.search.value = ''
      }
      if (await load(directory, remove ? page : 1, result.path)) message(result.success, 'success')
    }

    function upload(file, index) {
      const body = form('upload')
      body.set('file', file)
      body.set('webp', data.canWebp === '1' && ui.webp.checked ? '1' : '0')
      return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest()
        uploadRequest = xhr
        xhr.open('POST', url())
        xhr.responseType = 'json'
        xhr.timeout = 120000
        xhr.upload.onprogress = event => {
          if (event.lengthComputable) ui.progress.value = index + event.loaded / event.total
        }
        xhr.onload = () => {
          if (xhr.status >= 200 && xhr.status < 300 && xhr.response?.success) resolve(xhr.response)
          else reject(new Error(xhr.response?.error || data.error))
        }
        xhr.onerror = xhr.onabort = xhr.ontimeout = () => reject(new Error(data.error))
        xhr.send(body)
      })
    }

    async function enqueue(files) {
      if (closed || !canModify || writing || reading || !files.length) return
      stopRead()
      busy(true)
      ui.progress.max = files.length
      ui.progress.value = 0
      ui.progress.hidden = false
      let path = ''
      const failures = []
      try {
        for (const [index, file] of files.entries()) {
          if (closed || !modal.isConnected) return
          message(data.uploading + ' ' + (index + 1) + ' / ' + files.length + ' · ' + file.name)
          try {
            const result = await upload(file, index)
            path = result.path
          } catch (error) {
            failures.push(file.name + ' — ' + error.message)
          }
          ui.progress.value = index + 1
        }
      } finally {
        uploadRequest = null
        ui.progress.hidden = true
        busy(false)
      }

      if (closed) return
      if (path) {
        ui.search.value = ''
        if (!await load(directory, 1, path)) return
      }
      const summary = data.complete + ' ' + (files.length - failures.length) + ' / ' + files.length
      if (failures.length) message(summary + ' · ' + data.failed + ' ' + failures.join('; '), 'warning')
      else message(summary, 'success')
    }

    ui.up.addEventListener('click', () => navigate(parent(directory)))
    ui.refresh.addEventListener('click', () => load(directory, page))
    ui.prev.addEventListener('click', () => load(directory, page - 1))
    ui.next.addEventListener('click', () => load(directory, page + 1))
    ui.limit.addEventListener('change', () => load())
    ui.search.addEventListener('input', () => {
      stopRead()
      select(null)
      timer = setTimeout(() => load(), 300)
    })
    ui.search.addEventListener('keydown', event => {
      if (event.key === 'Enter') {
        event.preventDefault()
        load()
      }
    })
    ui.select.addEventListener('click', accept)
    if (canModify) {
      ui.create.addEventListener('click', () => change(false))
      ui.folder.addEventListener('keydown', event => {
        if (event.key === 'Enter') {
          event.preventDefault()
          change(false)
        }
      })
      ui.delete.addEventListener('click', () => change(true))
      ui.upload.addEventListener('click', () => ui.files.click())
      ui.files.addEventListener('change', () => {
        const files = [...ui.files.files]
        ui.files.value = ''
        enqueue(files)
      })
    }

    ui.drop.addEventListener('dragover', event => {
      event.preventDefault()
      const ready = canModify && !reading && !writing
      event.dataTransfer.dropEffect = ready ? 'copy' : 'none'
      ui.drop.classList.toggle('is-dragging', ready)
    })
    ui.drop.addEventListener('dragleave', event => {
      if (!ui.drop.contains(event.relatedTarget)) ui.drop.classList.remove('is-dragging')
    })
    ui.drop.addEventListener('drop', event => {
      event.preventDefault()
      ui.drop.classList.remove('is-dragging')
      enqueue([...event.dataTransfer.files])
    })
    modal.addEventListener('hidden.bs.modal', () => {
      closed = true
      lifetime.abort()
      stopRead()
      uploadRequest?.abort()
    }, {once: true})

    ui.limit.value = String(limit)
    load(directory, 1, current)
  }
})()
