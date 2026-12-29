// Run with node tests/filemanager.cjs. Exercise the shipped handlers without a browser dependency.
const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { resolve } = require('node:path')
const view = resolve(__dirname, '../ocn_admin.ocmod/admin/view')
const markup = readFileSync(resolve(view, 'template/other/filemanager.twig'), 'utf8')
const noop = () => {}
const element = fm => ({
  dataset: { fm }, value: '', isConnected: true, style: { setProperty: noop },
  classList: { remove: noop, add: noop, toggle: noop, contains: () => false },
  addEventListener(type, handler) { this[type] = handler },
  querySelector: () => null, querySelectorAll: () => [],
  contains: () => false,
  append(...children) { this.children = [...(this.children || []), ...children] },
  replaceChildren(...children) { this.children = children },
  setAttribute: noop, removeAttribute: noop
})
global.window = {}
Object.defineProperty(global, 'localStorage', { value: { getItem: () => null, setItem: noop } })
const documentEvents = {}
global.document = { baseURI: 'https://example.invalid/admin/', createElement: element,
  addEventListener(type, listener) { documentEvents[type] = listener } }
global.matchMedia = () => ({ matches: false })
let failListing = false
let listingDirectory
let reads = 0
global.fetch = async () => {
  reads++
  if (failListing) throw new Error('offline')
  return { ok: true, json: async () => ({
    items: [], tree: [], directory: listingDirectory, page: 1, total: 0, limit: 24
  }) }
}
const sent = []
const saved = new Set()
let active = 0
let rejection
let partial
let permission
let denyRetry = false
global.XMLHttpRequest = class {
  upload = {}
  open(method) { assert.equal(method, 'POST') }
  send(body) {
    assert.equal(body.get('action'), 'upload_tracked')
    assert.equal(++active, 1)
    const file = body.get('file')
    const id = body.get('upload_attempt')
    const firstRequest = !sent.some(item => item.id === id)
    sent.push({
      file, id, directory: body.get('directory'), separator: body.get('separator'),
      translit: body.get('translit'), webp: body.get('webp')
    })
    setImmediate(() => {
      active--
      this.status = 200
      if (denyRetry && !firstRequest) {
        this.response = {error: permission}
      } else if (file.name === 'two.jpg') {
        this.response = {tracked: true, error: rejection, retryable: false}
      } else if (file.name === 'four.png' && firstRequest) {
        this.response = {tracked: true, error: partial, retryable: true}
      } else {
        if (!saved.has(id)) saved.add(id)
        if (file.name === 'three.png' && firstRequest) return this.ontimeout()
        this.response = {tracked: true, success: 'OK', path: 'incoming/' + file.name}
      }
      this.onload()
    })
  }
}
require(resolve(view, 'javascript/filemanager.js'))
assert.ok(window.ocnFilemanager.hasFocusManagement)
const tick = () => new Promise(done => setImmediate(done))
async function drop(canModify, locale, failRefresh = false) {
  const modal = element()
  const nodes = [...markup.matchAll(/data-fm="([^"]+)"/g)].map(m => element(m[1]))
  const ui = Object.fromEntries(nodes.map(n => [n.dataset.fm, n]))
  const summary = {focus() { document.activeElement = this }}
  ui['upload-details'].querySelector = selector => selector === 'summary' ? summary : null
  modal.querySelectorAll = () => nodes
  const language = readFileSync(resolve(view, '../language', locale, 'other/filemanager.php'), 'utf8')
  const label = key => {
    const match = language.match(new RegExp(String.raw`\$_\['fm_${key}'\] = '([^']+)';`))
    assert.ok(match, `Missing ${key} in ${locale}`)
    return match[1]
  }
  const labels = {
    uploaded: label('uploaded'), failed: label('failed'),
    unconfirmed: label('unconfirmed'), listError: label('list_error'),
    empty: label('empty')
  }
  label('upload_details')
  label('upload_retry')
  label('error_upload_expired')
  label('error_upload_tracking')
  modal.dataset = { canModify, canWebp: '1', uploadIssued: '1798502400', ...labels }
  rejection = label('error_exists')
  partial = label('error_upload_partial')
  permission = label('error_permission')
  listingDirectory = 'incoming'
  failListing = false
  window.ocnFilemanager(modal)
  await tick()
  failListing = failRefresh
  ui.translit.checked = ui.webp.checked = true
  ui.separator.value = '_'
  const event = { preventDefault: noop, dataTransfer: {
    files: ['one.png', 'two.jpg', 'three.png', 'four.png'].map(name => new File(['test'], name))
  } }
  ui.drop.dragover(event)
  assert.equal(event.dataTransfer.dropEffect, canModify === '1' ? 'copy' : 'none')
  ui.drop.drop(event)
  for (let i = 0; i < 10 && active; i++) await tick()
  await tick()
  return {ui, labels, summary}
}
async function test() {
  await drop('0', 'en-gb')
  assert.equal(sent.length, 0)
  for (const locale of ['ru-ru', 'en-gb']) {
    sent.length = 0
    saved.clear()
    const before = reads
    const {ui, labels, summary} = await drop('1', locale, true)
    const report = ui['upload-report']
    const counts = ui['upload-counts'].textContent
    const rows = ui['upload-results'].children
    assert.deepEqual(sent.map(entry => entry.file.name), ['one.png', 'two.jpg', 'three.png', 'four.png'])
    assert.equal(new Set(sent.map(entry => entry.id)).size, 4)
    for (const entry of sent) {
      assert.match(entry.id, /^1798502400-[0-9a-f]{32}$/)
      assert.deepEqual([entry.directory, entry.separator, entry.translit, entry.webp], ['incoming', '_', '1', '1'])
    }
    assert.equal(reads, before + 2)
    assert.equal(ui.message.textContent, labels.listError)
    assert.equal(report.hidden, false)
    assert.equal(counts, `${labels.uploaded} 1 / 4 · ${labels.failed} 2 · ${labels.unconfirmed} 1`)
    assert.deepEqual(rows.map(row => row.textContent), [
      `one.png · ${labels.uploaded}`,
      `two.jpg · ${labels.failed} · ${rejection}`,
      `three.png · ${labels.unconfirmed}`,
      `four.png · ${labels.failed} · ${partial}`
    ])
    failListing = false
    listingDirectory = 'another-folder'
    await ui.refresh.click()
    assert.equal(reads, before + 3)
    assert.equal(ui.message.textContent, labels.empty)
    assert.equal(report.hidden, false)
    assert.equal(ui['upload-counts'].textContent, counts)
    assert.equal(ui['upload-results'].children, rows)
    assert.equal(sent.length, 4)
    assert.equal(ui['upload-directory'].textContent, 'incoming')
    assert.equal(ui['upload-retry'].hidden, false)
    assert.equal(ui['upload-retry'].disabled, false)
    ui.webp.checked = ui.translit.checked = false
    ui.separator.value = '-'
    document.activeElement = ui['upload-retry']
    const retry = ui['upload-retry'].click()
    assert.equal(document.activeElement, summary)
    assert.equal(ui['upload-retry'].disabled, true)
    await ui['upload-retry'].click()
    await retry
    assert.deepEqual(sent.slice(4), sent.slice(2, 4))
    assert.equal(saved.size, 3)
    assert.equal(reads, before + 3)
    assert.equal(ui['upload-counts'].textContent, `${labels.uploaded} 3 / 4 · ${labels.failed} 1 · ${labels.unconfirmed} 0`)
    assert.equal(ui['upload-retry'].hidden, true)
  }
  sent.length = 0
  saved.clear()
  const {ui, labels} = await drop('1', 'en-gb')
  denyRetry = true
  await ui['upload-retry'].click()
  assert.equal(ui['upload-results'].children[2].textContent, `three.png · ${labels.unconfirmed} · ${permission}`)
  assert.equal(saved.size, 2)
  assert.equal(ui['upload-retry'].hidden, true)
  console.log('OK: RU/EN upload report, lost response, selective retry, stable folder and options, double click')
}

async function testThumbnails() {
  const modal = element()
  const nodes = [...markup.matchAll(/data-fm="([^"]+)"/g)].map(m => element(m[1]))
  const ui = Object.fromEntries(nodes.map(n => [n.dataset.fm, n]))
  modal.querySelectorAll = () => nodes
  const observed = new Set()
  let intersections
  global.IntersectionObserver = class {
    constructor(callback) { intersections = callback }
    observe(picture) { observed.add(picture) }
    unobserve(picture) { observed.delete(picture) }
    disconnect() { observed.clear() }
  }
  const requests = []
  const image = (name, thumb = '') => ({name, path: name, type: 'image', href: '/catalog/' + name, thumb})
  let items = [image('one.jpg'), image('two.jpg'), image('three.jpg'), image('four.jpg'), image('cached.jpg', '/cache/cached.jpg')]
  global.fetch = async url => {
    if (url.searchParams.get('mode') === 'catalog_thumbnail') {
      assert.equal(url.searchParams.get('format'), 'json')
      return new Promise(done => requests.push({name: url.searchParams.get('path'), done}))
    }
    return {ok: true, json: async () => ({items, tree: [], directory: '', page: 1, total: items.length, limit: 24})}
  }
  window.ocnFilemanager(modal)
  await tick()
  assert.equal(requests.length, 0)
  assert.equal(observed.size, 4)
  assert.equal(ui.items.children[4].children[0].src, '/cache/cached.jpg')
  intersections([...observed].map(target => ({target, isIntersecting: true})))
  assert.deepEqual(requests.map(r => r.name), ['one.jpg', 'two.jpg'])
  const oldPicture = ui.items.children[0].children[0]
  items = [image('next.jpg')]
  await ui.refresh.click()
  intersections([...observed].map(target => ({target, isIntersecting: true})))
  assert.equal(requests.length, 2)
  requests[0].done({ok: true, json: async () => ({thumb: '/cache/one.jpg'})})
  await tick()
  assert.equal(oldPicture.src, undefined)
  assert.deepEqual(requests.map(r => r.name), ['one.jpg', 'two.jpg', 'next.jpg'])
  requests[1].done({ok: true, json: async () => ({thumb: '/cache/two.jpg'})})
  requests[2].done({ok: true, json: async () => ({thumb: '/cache/next.jpg'})})
  await tick()
  assert.equal(ui.items.children[0].children[0].src, '/cache/next.jpg')
  console.log('OK: cold thumbnail concurrency, warm URL, navigation cancels queued work')
}

async function testFocus() {
  const modal = element()
  modal.classList.contains = name => name === 'show'
  const focusable = node => Object.assign(node, {
    getClientRects: () => [{}],
    focus() { document.activeElement = this }
  })
  focusable(modal)
  const nodes = [...markup.matchAll(/data-fm="([^"]+)"/g)].map(m => focusable(element(m[1])))
  const ui = Object.fromEntries(nodes.map(n => [n.dataset.fm, n]))
  modal.querySelectorAll = () => nodes
  modal.contains = node => node === modal || nodes.includes(node) || ui.items.children?.includes(node)
  const field = element()
  const makeOpener = () => Object.assign(focusable(element()), {
    dataset: {ocTarget: '#input-image'}, matches: () => true
  })
  const first = makeOpener()
  const actual = makeOpener()
  document.getElementById = () => field
  document.querySelectorAll = () => [first, actual]
  document.createElement = name => focusable(element(name))
  document.body = element()
  modal.dataset = {target: '#input-image'}
  documentEvents.click({target: {closest: () => actual}})
  document.activeElement = document.body // OpenCart temporarily disables the button during its AJAX request.
  global.fetch = async url => {
    const directory = url.searchParams.get('directory')
    return {ok: true, json: async () => ({
      items: [{name: 'photo.png', path: 'photo.png', type: 'image', thumb: '/cache/photo.png'}],
      tree: [], directory, page: 1, total: 1, limit: 24
    })}
  }
  let upDisabled
  Object.defineProperty(ui.up, 'disabled', {
    get: () => upDisabled,
    set(value) {
      upDisabled = value
      if (value && document.activeElement === this) document.activeElement = document.body
    }
  })
  localStorage.getItem = () => '{"directory":"incoming"}'
  window.ocnFilemanager(modal)
  await tick()
  ui.up.focus()
  ui.up.click()
  await tick()
  assert.equal(document.activeElement, ui.items.children[0])
  const firstTab = focusable(element())
  const lastTab = focusable(element())
  firstTab.tabIndex = lastTab.tabIndex = 0
  modal.querySelectorAll = () => [firstTab, lastTab]
  for (const [start, next, shiftKey] of [[lastTab, firstTab, false], [firstTab, lastTab, true]]) {
    start.focus()
    let prevented = false
    modal.keydown({key: 'Tab', target: start, shiftKey, preventDefault() { prevented = true }})
    assert.ok(prevented)
    assert.equal(document.activeElement, next)
  }
  modal['hidden.bs.modal']()
  assert.equal(document.activeElement, actual)
  console.log('OK: replaced or disabled focus stays in the dialog; Tab wraps; closing restores the actual opener')
}

test().then(testThumbnails).then(testFocus).catch(error => { console.error(error); process.exitCode = 1 })
