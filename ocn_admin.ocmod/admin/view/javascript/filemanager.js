(() => {
  const parent = path => path.slice(0, Math.max(0, path.lastIndexOf('/')))
  const valid = path => typeof path === 'string' && path.length > 0 && !path.includes('\\') &&
    path.split('/').every(part => part && part !== '.' && part !== '..')
  const resolve = selector => {
    if (!selector || selector === 'undefined') return null
    if (selector.startsWith('#')) return document.getElementById(selector.slice(1))
    try { return document.querySelector(selector) } catch { return null }
  }
  const imageControls = '[data-oc-toggle="image"][data-oc-target]'
  const editorControl = '.cke_button__opencart'
  let openingControl
  document.addEventListener('click', event => {
    const control = event.target.closest?.(imageControls + ', ' + editorControl)
    if (control) openingControl = control
  }, true)

  window.ocnFilemanager = modal => {
    if (!modal || modal.dataset.fmReady) return
    modal.dataset.fmReady = '1'
    const data = modal.dataset
    const acknowledge = loss => loss && data.risk && window.confirm(loss + '\n\n' + data.risk)
    const ui = Object.fromEntries([...modal.querySelectorAll('[data-fm]')].map(el => [el.dataset.fm, el]))
    const folders = modal.querySelector('.ocn-fm-folders')
    const mobile = matchMedia('(max-width: 767px)')
    if (folders) folders.open = !mobile.matches

    const target = resolve(data.target)
    const thumb = resolve(data.thumb)
    const editorContainer = window.CKEDITOR?.instances?.[data.ckeditor]?.container?.$
    const matchesTarget = control => control?.matches(imageControls) && resolve(control.dataset.ocTarget) === target
    const opener = data.ckeditor
      ? editorContainer?.querySelector(editorControl)
      : target && (matchesTarget(openingControl) ? openingControl : [...document.querySelectorAll(imageControls)].find(matchesTarget))
    openingControl = null
    const current = target?.value?.startsWith('catalog/') ? target.value.slice(8) : ''
    const key = 'ocn.admin.files:' + new URL('.', document.baseURI).pathname + ':' + data.userId
    const canModify = data.canModify === '1'
    const canManage = canModify && data.canManage === '1'
    const limits = [24, 48, 96]
    let saved = {}
    try { saved = JSON.parse(localStorage.getItem(key)) || {} } catch {}
    let directory = valid(current) ? parent(current) : valid(saved.directory) ? saved.directory : ''
    let limit = limits.includes(saved.limit) ? saved.limit : 24
    let page = 1
    let selection = null
    let reading = null
    let writing = false
    let writeFocus
    let closed = false
    let timer
    let uploadRequest
    let uploadBatch
    let review = null
    let committing = false
    let mode = ''
    const choices = new Map()
    let approved = []
    let converted = false
    const cancelText = ui['batch-cancel'].textContent
    const size = bytes => (Number(bytes) / 1024).toLocaleString(undefined, {maximumFractionDigits: 1}) + ' ' + data.bytes
    const lifetime = new AbortController()
    const visibleThumbnails = new Set()
    let pendingThumbnails = new WeakMap()
    let activeThumbnails = 0
    const thumbnailObserver = typeof IntersectionObserver === 'function' ? new IntersectionObserver(entries => {
      for (const entry of entries) {
        if (entry.isIntersecting && pendingThumbnails.has(entry.target)) visibleThumbnails.add(entry.target)
        else visibleThumbnails.delete(entry.target)
      }
      fillThumbnails()
    }) : null

    function url() {
      const link = new URL('index.php', document.baseURI)
      link.searchParams.set('route', 'extension/ocn_admin/other/admin.files')
      link.searchParams.set('user_token', data.userToken)
      return link
    }

    function thumbnail(item) {
      if (item.thumb) return item.thumb
      const link = url()
      link.searchParams.set('mode', 'catalog_thumbnail')
      link.searchParams.set('path', item.path)
      return link.href
    }

    function clearThumbnails() {
      thumbnailObserver?.disconnect()
      visibleThumbnails.clear()
      pendingThumbnails = new WeakMap()
    }

    async function loadThumbnail(picture, item) {
      const queue = pendingThumbnails
      const link = new URL(thumbnail(item))
      link.searchParams.set('format', 'json')
      activeThumbnails++
      try {
        const response = await fetch(link, {cache: 'no-store', signal: lifetime.signal})
        const {thumb} = response.ok ? await response.json() : {}
        item.thumb = thumb || item.href
      } catch {
        item.thumb = item.href
      } finally {
        activeThumbnails--
        if (!closed && pendingThumbnails === queue && picture.isConnected) picture.src = item.thumb
        fillThumbnails()
      }
    }

    function fillThumbnails() {
      if (closed || reading || writing) return
      while (activeThumbnails < 2 && visibleThumbnails.size) {
        const picture = visibleThumbnails.values().next().value
        const item = pendingThumbnails.get(picture)
        visibleThumbnails.delete(picture)
        pendingThumbnails.delete(picture)
        thumbnailObserver?.unobserve(picture)
        if (item && picture.isConnected) loadThumbnail(picture, item)
      }
    }

    function message(text = '', level = 'info') {
      ui.message.classList.remove('alert-danger', 'alert-success', 'alert-warning', 'alert-info')
      ui.message.classList.add('alert', 'alert-' + level)
      ui.message.textContent = text
      ui.message.hidden = !text
    }

    function focusedInside() {
      const active = document.activeElement
      return modal.contains(active) ? active : null
    }

    function focusable(element) {
      return element?.isConnected && !element.disabled && element.getClientRects().length > 0
    }

    function focusFirst(...elements) {
      elements.find(focusable)?.focus()
    }

    function recoverFocus(previous, ...fallbacks) {
      if (closed || !modal.classList.contains('show')) return
      const active = focusedInside()
      if (focusable(active)) return
      if (previous || document.activeElement === document.body) focusFirst(previous, ...fallbacks, modal)
    }

    function select(item, button) {
      dismiss()
      selection = item
      for (const el of ui.items.querySelectorAll('.ocn-fm-item')) {
        el.classList.toggle('active', el === button)
        el.setAttribute('aria-pressed', String(el === button))
      }
      ui.selected.textContent = item?.path || ''
      ui.select.textContent = item?.type === 'directory' ? data.open : data.select
      buttons()
    }

    function buttons() {
      const special = mode === 'trash' || mode === 'webp'
      ui.select.disabled = special || !selection || writing || (selection.type !== 'directory' && !target && !data.ckeditor)
      ui.delete.disabled = ui.move.disabled = special || !canManage || selection?.type !== 'image' || writing
      ui.restore.hidden = mode !== 'trash'
      ui.restore.disabled = mode !== 'trash' || !canManage || !selection?.id || writing
    }

    function accept() {
      if (!selection || writing || reading) return
      if (mode === 'webp') return
      if (mode === 'trash') return restore()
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
        if (thumb) {
          thumb.referrerPolicy = 'no-referrer'
          thumb.src = thumbnail(selection)
        }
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
      const focus = focusedInside()
      ui.search.value = ''
      if (mobile.matches && folders) folders.open = false
      recoverFocus(focus, ui.refresh)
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
      ui.destinations.replaceChildren()
      for (const path of seen) {
        const option = document.createElement('option')
        option.value = path
        ui.destinations.append(option)
      }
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
        picture.fetchPriority = 'low'
        picture.referrerPolicy = 'no-referrer'
        if (item.thumb) {
          picture.src = item.thumb
        } else {
          pendingThumbnails.set(picture, item)
          if (thumbnailObserver) thumbnailObserver.observe(picture)
          else visibleThumbnails.add(picture)
        }
      }
      const name = document.createElement('span')
      name.className = 'ocn-fm-name'
      name.textContent = item.name
      button.append(picture, name)
      if (search || mode) {
        const path = document.createElement('small')
        path.className = 'ocn-fm-path'
        const details = [parent(item.path) || data.root]
        if (mode === 'duplicates') details.push(data.group + ' ' + item.group)
        if (mode === 'trash') details.push(data.deleted + ' ' + item.deleted)
        if (mode && Number.isFinite(item.bytes)) details.push(size(item.bytes))
        path.textContent = details.join(' · ')
        button.append(path)
      }
      if (mode === 'webp') {
        choices.set(item.path, {item, button, checked: false})
        button.addEventListener('click', () => {
          if (writing || reading || !ui['batch-review'].hidden) return
          const choice = choices.get(item.path)
          choice.checked = !choice.checked
          markBatch()
        })
        return button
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
      const focus = focusedInside()
      const focusedTile = focus && ui.items.contains(focus) ? focus.closest('.ocn-fm-item') : null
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
      const buttons = items.map(item => tile(item, search || result.unused))
      ui.items.replaceChildren(...buttons)
      ui.drop.scrollTop = 0
      const index = items.findIndex(item => item.path === preferred)
      select(items[index], buttons[index])
      if (mode === 'webp') markBatch()
      if (index >= 0) buttons[index].scrollIntoView({block: 'nearest'})
      if (result.truncated) message(data.truncated, 'warning')
      else message(items.length ? '' : result.unused ? data.unusedEmpty : data.empty)
      const nextTile = focusedTile && buttons[items.findIndex(item => item.path === focusedTile.title)]
      recoverFocus(focus, nextTile, buttons[index], buttons[0], ui.up, ui.refresh)
    }

    function stopRead() {
      clearTimeout(timer)
      reading?.abort()
      reading = null
      ui.items.removeAttribute('aria-busy')
      ui.create.disabled = ui.upload.disabled = !canModify || !!mode
      updateUploadRetry()
    }

    async function load(path = directory, number = 1, preferred = '') {
      if (closed || writing) return false
      stopRead()
      const focus = focusedInside()
      clearThumbnails()
      mode = canManage && ['trash', 'duplicates', 'webp'].includes(ui.mode.value) ? ui.mode.value : ''
      if (mode === 'webp' && data.canWebp !== '1') mode = ''
      data.mode = ui.mode.value = mode
      if (mode) ui.unused.checked = false
      ui.unused.disabled = !canManage || !!mode
      ui.duplicates.hidden = mode !== 'duplicates'
      ui.batch.hidden = mode !== 'webp'
      choices.clear()
      clearBatch()
      const controller = new AbortController()
      reading = controller
      updateUploadRetry()
      const search = ui.search.value.trim()
      const link = url()
      if (mode) link.searchParams.set('mode', mode)
      const unused = canManage && ui.unused.checked
      if (unused) link.searchParams.set('unused', '1')
      for (const [name, value] of Object.entries({directory: path, search, page: number, limit: ui.limit.value, preferred})) {
        link.searchParams.set(name, value)
      }
      select(null)
      ui.items.setAttribute('aria-busy', 'true')
      ui.create.disabled = ui.upload.disabled = true
      message(data.loading)
      recoverFocus(focus, ui.refresh)
      try {
        const response = await fetch(link, {cache: 'no-store', signal: controller.signal})
        const result = await response.json()
        if (controller !== reading || closed) return false
        if (result.error && path && !unused && !mode) {
          ui.search.value = ''
          const ok = await load('')
          if (ok) message(result.error, 'warning')
          return false
        }
        if (!response.ok || result.error || (mode && result.mode !== mode) || (unused && !result.unused) || !Array.isArray(result.items) || !Array.isArray(result.tree)) {
          const active = focusedInside()
          ui.items.replaceChildren()
          message(result.error || data.listError, 'danger')
          recoverFocus(active, ui.refresh)
          return false
        }
        render(result, search, preferred)
        return true
      } catch {
        if (controller === reading && !closed) {
          const active = focusedInside()
          ui.items.replaceChildren()
          message(data.listError, 'danger')
          recoverFocus(active, ui.refresh)
        }
        return false
      } finally {
        if (controller === reading) {
          reading = null
          ui.items.removeAttribute('aria-busy')
          ui.create.disabled = ui.upload.disabled = !canModify || !!mode
          updateUploadRetry()
          fillThumbnails()
        }
      }
    }

    function busy(value, keepSelection = false) {
      const focus = focusedInside()
      if (value) writeFocus = focus
      writing = value
      if (!value) queueMicrotask(fillThumbnails)
      for (const element of [ui.search, ui.limit, ui.refresh, ui.files, ui.upload, ui.translit, ui.separator,
        ui.folder, ui.create, ui.name, ui.destination, ui.preview, ui.cancel, ui.back]) {
        element.disabled = value
      }
      ui.mode.disabled = !canManage || value
      ui.unused.disabled = !canManage || !!mode || value
      ui.create.disabled = ui.upload.disabled = !canModify || !!mode || value
      ui.webp.disabled = value || data.canWebp !== '1'
      updateUploadRetry()
      ui.drop.classList.toggle('is-busy', value)
      if (keepSelection) {
        buttons()
        ui.confirm.disabled = true
      } else select(null)
      if (value) {
        recoverFocus(focus)
      } else {
        if (!closed && focusedInside() === modal && writeFocus !== modal) focusFirst(writeFocus, ui.refresh)
        recoverFocus(focus, ui.refresh)
        writeFocus = null
      }
    }

    function form(action) {
      const body = new FormData()
      body.set('action', action)
      body.set('directory', directory)
      body.set('translit', ui.translit.checked ? '1' : '0')
      body.set('separator', ui.separator.value === '_' ? '_' : '-')
      return body
    }

    async function createFolder() {
      if (!canModify || mode || writing || reading || closed) return
      const body = form('folder')
      const folder = ui.folder.value.trim()
      if (!folder) return message(data.folderRequired, 'warning')
      body.set('folder', folder)
      stopRead()
      busy(true)
      let result
      try {
        const response = await fetch(url(), {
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

      ui.folder.value = ''
      ui.search.value = ''
      ui.unused.checked = false
      if (await load(directory, 1, result.path)) message(result.success, 'success')
    }

    function dismiss() {
      review = null
      ui.review.hidden = ui.edit.hidden = true
      ui.confirm.disabled = true
      ui.large.onload = ui.large.onerror = null
      ui.large.removeAttribute('src')
    }

    function manageable() {
      return canManage && mode !== 'trash' && mode !== 'webp' && !closed && !writing && !reading && selection?.type === 'image' && valid(selection.path)
    }

    function edit(reset = true) {
      if (!manageable()) return
      dismiss()
      if (reset) {
        ui.name.value = selection.name
        ui.destination.value = parent(selection.path)
      }
      message()
      ui.edit.hidden = false
      ui.edit.scrollIntoView({block: 'nearest'})
      ui.name.focus()
      ui.name.setSelectionRange(0, Math.max(0, ui.name.value.lastIndexOf('.')))
    }

    async function post(body) {
      const response = await fetch(url(), {method: 'POST', body, signal: lifetime.signal})
      const result = await response.json()
      if (!response.ok || result.error) throw new Error(result.error || data.error)
      return result
    }

    async function preview(mode) {
      if (!manageable()) return
      const body = form('preview')
      const move = mode === 'move'
      const name = move ? ui.name.value.trim() : ''
      if (move && !/^[^\/\\]+\.[^.\/\\]+$/.test(name)) {
        message(data.nameRequired, 'warning')
        ui.name.focus()
        return
      }
      body.set('mode', mode)
      body.set('path', selection.path)
      body.set('destination', move ? ui.destination.value.trim() : '')
      body.set('name', name)
      stopRead()
      busy(true, true)
      message(data.loading)
      try {
        const result = await post(body)
        if (closed) return
        if (result.path !== selection.path || (move && !valid(result.new_path))) throw new Error(data.error)
        // Unsaved image selections on this page are not visible to the database scan.
        if (!move && [...document.querySelectorAll('input[type="hidden"]')].some(el => el.value === 'catalog/' + result.path)) {
          result.blocked = true
        }

        // Keep the proposed parameters, including transliteration, immutable until confirmation.
        dismiss()
        const draft = {body, mode, path: result.path, next: result.new_path, ticket: result.ticket}
        review = draft
        ui.review.dataset.mode = mode
        ui.source.textContent = result.path
        ui.result.textContent = result.new_path || ''
        ui.references.textContent = String(result.references)
        ui.blocked.hidden = !result.blocked
        ui.confirm.textContent = move ? data.confirmMove : data.confirmRemove
        ui.large.alt = selection.name
        ui.large.onload = () => {
          if (review === draft && !closed) ui.confirm.disabled = result.blocked !== false || !draft.ticket
        }
        ui.large.onerror = () => {
          if (review === draft && !closed) message(data.imageError, 'danger')
        }
        ui.large.src = result.href || selection.href
        ui.review.hidden = false
        message()
      } catch (error) {
        if (!closed) message(error.message || data.error, 'danger')
      } finally {
        busy(false, true)
      }
      if (review && !closed) {
        ui.review.scrollIntoView({block: 'nearest'})
        ui.back.focus({preventScroll: true})
      }
    }

    // Synchronize exact image fields and CKEditor references before a later form save
    // could overwrite the server-side changes with the old filename.
    function updateForms(old, result) {
      const oldPath = 'catalog/' + old.path
      const newPath = 'catalog/' + result.new_path
      const controls = [...document.querySelectorAll('[data-oc-target][data-oc-thumb]')]
      for (const field of document.querySelectorAll('input[type="hidden"]')) {
        if (field.value !== oldPath) continue
        field.value = newPath
        if (field === target && thumb) thumb.src = result.thumb
        for (const control of controls) {
          if (resolve(control.dataset.ocTarget) !== field) continue
          const image = resolve(control.dataset.ocThumb)
          if (image) image.src = result.thumb
        }
        field.dispatchEvent(new Event('input', {bubbles: true}))
        field.dispatchEvent(new Event('change', {bubbles: true}))
      }

      const source = new URL(old.href, document.baseURI)
      const moved = new URL(result.href, document.baseURI)
      const replace = value => {
        if (!value) return value
        try {
          const url = new URL(value, document.baseURI)
          if (url.origin === source.origin && decodeURI(url.pathname) === decodeURI(source.pathname)) {
            return moved.href + url.search + url.hash
          }
        } catch {}
        return value
      }
      for (const editor of Object.values(window.CKEDITOR?.instances || {})) {
        if (editor.status !== 'ready') continue
        if (editor.mode === 'source') {
          const html = editor.getData()
          const next = html.replace(/(\s(?:src|href|poster|data-src)\s*=\s*)(["'])(.*?)\2/gi, (all, attr, quote, value) => {
            const updated = replace(value.replaceAll('&amp;', '&'))
            return updated === value.replaceAll('&amp;', '&') ? all :
              attr + quote + updated.replaceAll('&', '&amp;').replaceAll("'", '&#39;').replaceAll('"', '&quot;') + quote
          })
          if (next !== html) editor.setData(next)
          continue
        }
        const editable = editor.editable()?.$
        if (!editable) continue
        let changed = false
        for (const node of editable.querySelectorAll('img, a, source, video')) {
          for (const key of ['src', 'href', 'poster', 'data-src', 'data-cke-saved-src', 'data-cke-saved-href']) {
            const value = node.getAttribute(key)
            const updated = replace(value)
            if (updated === value) continue
            node.setAttribute(key, updated)
            changed = true
          }
        }
        if (changed) {
          editor.updateElement()
          editor.fire('change')
        }
      }
    }

    function restore() {
      if (!canManage || mode !== 'trash' || !selection?.id || !valid(selection.path) || writing || reading || closed) return
      dismiss()
      const draft = {mode: 'restore', id: selection.id, path: selection.path}
      review = draft
      ui.review.dataset.mode = 'restore'
      ui.source.textContent = selection.path
      ui.blocked.hidden = true
      ui.confirm.textContent = data.confirmRestore
      ui.large.alt = selection.name
      ui.large.onload = () => {
        if (review === draft && !closed) ui.confirm.disabled = false
      }
      ui.large.onerror = () => {
        if (review === draft && !closed) message(data.imageError, 'danger')
      }
      ui.large.src = selection.href || selection.thumb
      ui.review.hidden = false
      ui.review.scrollIntoView({block: 'nearest'})
      ui.back.focus({preventScroll: true})
    }

    async function confirmRestore() {
      if (!canManage || mode !== 'trash' || ui.confirm.disabled || !review?.id || review.id !== selection?.id ||
          review.path !== selection.path || closed || writing || reading) return
      const body = new FormData()
      if (!acknowledge(data.riskRestore)) return
      body.set('ocn_risk_ack', '1')
      body.set('action', 'restore')
      body.set('id', review.id)
      stopRead()
      committing = true
      busy(true, true)
      message(data.loading)
      let result
      try {
        result = await post(body)
        if (!result.success) throw new Error(data.error)
      } catch (error) {
        message(error.message || data.error, 'danger')
        return
      } finally {
        committing = false
        busy(false, true)
        dismiss()
      }
      if (await load(directory, page)) message(result.success, 'success')
    }

    function markBatch() {
      let count = 0
      for (const {button, checked} of choices.values()) {
        button.setAttribute('aria-pressed', String(checked))
        button.classList.toggle('active', checked)
        if (checked) count++
      }
      const all = ui['batch-all']
      all.disabled = writing || !choices.size
      all.indeterminate = count > 0 && count < choices.size
      all.checked = count > 0 && count === choices.size
      ui['batch-preview'].disabled = writing || !count
      if (mode === 'webp') ui.selected.textContent = count + ' / ' + choices.size
    }

    function clearBatch() {
      approved = []
      converted = false
      ui['batch-review'].hidden = true
      ui['batch-results'].replaceChildren()
      ui['batch-total'].textContent = ''
      ui['batch-confirm'].disabled = true
      ui['batch-cancel'].textContent = cancelText
      markBatch()
    }

    function batchRow(item, detail, error = false) {
      const row = document.createElement('div')
      row.className = 'ocn-fm-batch-row' + (error ? ' is-error' : '')
      const path = document.createElement('span')
      path.textContent = item.path
      const result = document.createElement('small')
      result.textContent = detail
      row.append(path, result)
      ui['batch-results'].append(row)
    }

    // Capture each server ticket together with its source and proposed destination.
    // Only the confirmed, eligible files from this page may reach the second pass.
    async function batch(apply) {
      if (!canManage || mode !== 'webp' || closed || writing || reading) return
      if (apply ? ui['batch-confirm'].disabled : !ui['batch-review'].hidden) return
      const queue = apply ? approved : [...choices.values()].filter(choice => choice.checked)
      if (!queue.length || (apply && !acknowledge(data.riskWebp))) return
      stopRead()
      approved = []
      committing = apply
      busy(true)
      markBatch()
      ui['batch-confirm'].disabled = ui['batch-cancel'].disabled = true
      ui['batch-results'].replaceChildren()
      ui['batch-review'].hidden = false
      ui['batch-review'].scrollIntoView({block: 'nearest'})
      message()
      let count = 0
      let savings = 0
      let references = 0
      try {
        for (const [index, entry] of queue.entries()) {
          if (closed || !modal.isConnected) return
          const {item} = entry
          ui['batch-total'].textContent = (apply ? data.converting : data.checking) + ' ' + (index + 1) + ' / ' + queue.length
          const body = new FormData()
          body.set('path', item.path)
          body.set('action', apply ? 'webp' : 'preview')
          if (apply) {
            body.set('ticket', entry.ticket)
            body.set('ocn_risk_ack', '1')
          } else body.set('mode', 'webp')
          try {
            const result = await post(body)
            if (closed) return
            if (apply) {
              if (!result.success || result.new_path !== entry.next) throw new Error(data.error)
              let detail = result.new_path + ' · ' + size(entry.saved)
              try { updateForms(item, result) } catch { detail += ' · ' + data.formWarning }
              savings += entry.saved
              references += entry.refs
              batchRow(item, detail)
            } else {
              if (result.path !== item.path) throw new Error(data.error)
              const refs = Number(result.references)
              if (result.blocked || !result.ticket) {
                batchRow(item, data.skipped + ' · ' + data.refs + ' ' + refs, true)
                continue
              }
              const saved = result.bytes - result.new_bytes
              if (result.blocked !== false || !valid(result.new_path) || !Number.isFinite(saved) || !Number.isFinite(refs)) {
                throw new Error(data.error)
              }
              approved.push({item, saved, refs, next: result.new_path, ticket: result.ticket})
              savings += saved
              references += refs
              batchRow(item, result.new_path + ' · ' + size(result.bytes) + ' → ' + size(result.new_bytes) +
                ' · ' + data.saved + ' ' + size(saved) + ' · ' + data.refs + ' ' + refs)
            }
            count++
          } catch (error) {
            batchRow(item, error.message || data.error, true)
          }
        }
      } finally {
        committing = false
        busy(false)
        ui['batch-cancel'].disabled = false
      }
      if (closed) return
      converted = apply
      ui['batch-total'].textContent = data.done + ' ' + count + ' / ' + queue.length + ' · ' +
        data.saved + ' ' + size(savings) + ' · ' + data.refs + ' ' + references
      ui['batch-confirm'].disabled = !approved.length
      ui['batch-confirm'].hidden = apply || !approved.length
      ui['batch-cancel'].textContent = apply ? data.close : cancelText
      ui['batch-cancel'].focus({preventScroll: true})
      ui['batch-review'].scrollIntoView({block: 'nearest'})
    }

    async function confirm() {
      if (review?.mode === 'restore') return confirmRestore()
      if (!manageable() || !review?.ticket || ui.confirm.disabled || review.path !== selection.path) return
      const {body, mode, ticket, next} = review
      if (!acknowledge(mode === 'move' ? data.riskMove : data.riskRemove)) return
      body.set('ocn_risk_ack', '1')
      const old = selection
      review = null
      body.set('action', mode)
      body.set('ticket', ticket)
      committing = true
      busy(true, true)
      message(data.loading)
      let result
      try {
        result = await post(body)
        if (!result.success || (mode === 'move' && next !== result.new_path)) throw new Error(data.error)
      } catch (error) {
        if (!closed) message(error.message || data.error, 'danger')
        return
      } finally {
        committing = false
        busy(false, true)
        dismiss()
      }

      let warning = false
      if (mode === 'move') {
        try { updateForms(old, result) } catch { warning = true }
        ui.search.value = ''
        ui.mode.value = ''
        ui.unused.checked = false
      }
      const ok = mode === 'move' ? await load(parent(next), 1, next) : await load(directory, page)
      if (ok) message(warning ? data.formWarning : result.success, warning ? 'warning' : 'success')
    }

    if (canManage) {
      ui.mode.addEventListener('change', () => load())
      ui.restore.addEventListener('click', restore)
      ui['batch-all'].addEventListener('change', () => {
        if (writing || reading || mode !== 'webp' || !ui['batch-review'].hidden) return
        for (const choice of choices.values()) choice.checked = ui['batch-all'].checked
        markBatch()
      })
      ui['batch-preview'].addEventListener('click', () => batch(false))
      ui['batch-confirm'].addEventListener('click', () => batch(true))
      ui['batch-cancel'].addEventListener('click', () => {
        if (writing) return
        if (converted) return load(directory, page)
        clearBatch()
        ui['batch-preview'].focus()
      })
      ui.unused.addEventListener('change', () => load())
      ui.move.addEventListener('click', () => edit())
      ui.cancel.addEventListener('click', () => {
        dismiss()
        ui.move.focus()
      })
      ui.preview.addEventListener('click', () => preview('move'))
      ui.delete.addEventListener('click', () => preview('remove'))
      ui.confirm.addEventListener('click', confirm)
      ui.back.addEventListener('click', () => {
        if (review?.mode === 'move') edit(false)
        else {
          dismiss()
          if (mode === 'trash') ui.restore.focus()
          else ui.delete.focus()
        }
      })
    }

    function upload(entry, options, index) {
      const body = new FormData()
      for (const [key, value] of Object.entries(options)) body.set(key, value)
      body.set('action', 'upload_tracked')
      body.set('file', entry.file)
      body.set('upload_attempt', entry.id)
      return new Promise(resolve => {
        const xhr = new XMLHttpRequest()
        uploadRequest = xhr
        xhr.open('POST', url())
        xhr.responseType = 'json'
        xhr.timeout = 120000
        xhr.upload.onprogress = event => {
          if (event.lengthComputable) ui.progress.value = index + event.loaded / event.total
        }
        xhr.onload = () => {
          const result = xhr.status >= 200 && xhr.status < 300 ? xhr.response : null
          if (result?.tracked && result.success) {
            resolve({status: 'uploaded', path: result.path})
          } else if (result?.error) {
            const unconfirmed = result.unconfirmed || (!result.tracked && entry.result?.status === 'unconfirmed')
            resolve({status: unconfirmed ? 'unconfirmed' : 'failed', reason: result.error, retryable: result.retryable === true})
          } else {
            resolve({status: 'unconfirmed', retryable: true})
          }
        }
        xhr.onerror = xhr.onabort = xhr.ontimeout = () => resolve({status: 'unconfirmed', retryable: true})
        xhr.send(body)
      })
    }

    function updateUploadRetry() {
      const button = ui['upload-retry']
      button.hidden = !uploadBatch?.entries.some(entry => entry.result?.retryable)
      button.disabled = button.hidden || closed || writing || !!reading || !!mode
    }

    function showUploadResults(batch) {
      const counts = {uploaded: 0, failed: 0, unconfirmed: 0}
      const rows = batch.entries.map(({name, result: {status, reason}}) => {
        counts[status]++
        const row = document.createElement('li')
        row.textContent = name + ' · ' + data[status] + (reason ? ' · ' + reason : '')
        return row
      })
      const hasIssues = counts.uploaded !== rows.length
      const report = ui['upload-report']
      report.classList.toggle('alert-warning', hasIssues)
      report.classList.toggle('alert-success', !hasIssues)
      ui['upload-counts'].textContent = [
        data.uploaded + ' ' + counts.uploaded + ' / ' + rows.length,
        data.failed + ' ' + counts.failed,
        data.unconfirmed + ' ' + counts.unconfirmed
      ].join(' · ')
      ui['upload-directory'].textContent = batch.options.directory || data.root
      ui['upload-results'].replaceChildren(...rows)
      ui['upload-details'].open = hasIssues
      report.hidden = false
      updateUploadRetry()
    }

    function enqueue(files) {
      if (closed || !canModify || mode || writing || reading || !files.length) return
      uploadBatch = {
        options: {
          directory,
          translit: ui.translit.checked ? '1' : '0',
          separator: ui.separator.value === '_' ? '_' : '-',
          webp: data.canWebp === '1' && ui.webp.checked ? '1' : '0'
        },
        entries: files.map(file => {
          const bytes = crypto.getRandomValues(new Uint8Array(16))
          const id = data.uploadIssued + '-' + Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
          return {file, name: file.name, id}
        })
      }
      ui['upload-report'].hidden = true
      return sendUploads(uploadBatch, uploadBatch.entries)
    }

    async function sendUploads(batch, entries) {
      stopRead()
      busy(true)
      ui.progress.max = entries.length
      ui.progress.value = 0
      ui.progress.hidden = false
      let path = ''
      try {
        for (const [index, entry] of entries.entries()) {
          if (closed || !modal.isConnected) return
          message(data.uploading + ' ' + (index + 1) + ' / ' + entries.length + ' · ' + entry.name)
          try {
            entry.result = await upload(entry, batch.options, index)
          } catch {
            entry.result = {status: 'unconfirmed', retryable: true}
          }
          if (entry.result.path) path = entry.result.path
          if (!entry.result.retryable) entry.file = null
          ui.progress.value = index + 1
        }
      } finally {
        uploadRequest = null
        ui.progress.hidden = true
        busy(false)
      }

      if (closed) return
      message()
      showUploadResults(batch)
      if (path && directory === batch.options.directory) {
        ui.search.value = ''
        ui.unused.checked = false
        await load(directory, 1, path)
      }
    }

    ui['upload-retry'].addEventListener('click', () => {
      if (closed || !canModify || mode || writing || reading || !uploadBatch) return
      const entries = uploadBatch.entries.filter(entry => entry.result?.retryable)
      if (!entries.length) return
      if (document.activeElement === ui['upload-retry']) {
        ui['upload-details'].querySelector('summary')?.focus({preventScroll: true})
      }
      return sendUploads(uploadBatch, entries)
    })

    ui.up.addEventListener('click', () => navigate(parent(directory)))
    ui.refresh.addEventListener('click', () => load(directory, page))
    ui.prev.addEventListener('click', () => load(directory, page - 1))
    ui.next.addEventListener('click', () => load(directory, page + 1))
    ui.limit.addEventListener('change', () => load())
    ui.search.addEventListener('input', () => {
      stopRead()
      clearThumbnails()
      select(null)
      if (mode === 'webp') clearBatch()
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
      ui.create.addEventListener('click', createFolder)
      ui.folder.addEventListener('keydown', event => {
        if (event.key === 'Enter') {
          event.preventDefault()
          createFolder()
        }
      })
      ui.upload.addEventListener('click', () => ui.files.click())
      ui.files.addEventListener('change', () => {
        const files = [...ui.files.files]
        ui.files.value = ''
        enqueue(files)
      })
    }

    ui.drop.addEventListener('dragover', event => {
      event.preventDefault()
      const ready = canModify && !mode && !reading && !writing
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
    modal.addEventListener('keydown', event => {
      if (event.key !== 'Tab') return
      const controls = [...modal.querySelectorAll('a[href], button, input, select, textarea, summary, [tabindex]')]
        .filter(element => element.tabIndex >= 0 && focusable(element))
      const first = controls[0]
      const last = controls.at(-1)
      if (event.target === modal || !first || event.target === (event.shiftKey ? first : last)) {
        event.preventDefault()
        focusFirst(event.shiftKey ? last : first, modal)
      }
    })
    modal.addEventListener('hide.bs.modal', event => {
      if (committing) event.preventDefault()
    })
    modal.addEventListener('hidden.bs.modal', () => {
      closed = true
      clearThumbnails()
      lifetime.abort()
      stopRead()
      uploadRequest?.abort()
      if (focusable(opener)) opener.focus({preventScroll: true})
    }, {once: true})

    ui.limit.value = String(limit)
    load(directory, 1, current)
  }
  window.ocnFilemanager.hasFocusManagement = true
})()
