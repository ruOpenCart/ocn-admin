// Run with node tests/filemanager.cjs. Exercise the shipped handlers without a browser dependency.
const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { resolve } = require('node:path')
const view = resolve(__dirname, '../ocn_admin.ocmod/admin/view')
const markup = readFileSync(resolve(view, 'template/other/filemanager.twig'), 'utf8')
const noop = () => {}
const element = fm => ({
  dataset: { fm }, value: '', isConnected: true, style: { setProperty: noop },
  classList: { remove: noop, add: noop, toggle: noop },
  addEventListener(type, handler) { this[type] = handler },
  querySelector: () => null, querySelectorAll: () => [],
  append: noop, replaceChildren(...children) { this.children = children },
  setAttribute: noop, removeAttribute: noop
})
global.window = {}
Object.defineProperty(global, 'localStorage', { value: { getItem: () => null, setItem: noop } })
global.document = { baseURI: 'https://example.invalid/admin/', createElement: element }
global.matchMedia = () => ({ matches: false })
let failListing = false
let reads = 0
global.fetch = async () => {
  reads++
  if (failListing) throw new Error('offline')
  return { ok: true, json: async () => ({
    items: [], tree: [], directory: '', page: 1, total: 0, limit: 24
  }) }
}
const sent = []
let active = 0
let rejection
global.XMLHttpRequest = class {
  upload = {}
  open(method) { assert.equal(method, 'POST') }
  send(body) {
    assert.equal(++active, 1)
    sent.push([body.get('file').name, body.get('translit'), body.get('webp')])
    setImmediate(() => {
      active--
      const name = body.get('file').name
      if (name === 'three.png') return this.ontimeout()
      this.status = 200
      this.response = name === 'two.jpg' ? { error: rejection } : { success: 'OK', path: 'photo.webp' }
      this.onload()
    })
  }
}
require(resolve(view, 'javascript/filemanager.js'))
assert.ok(window.ocnFilemanager.hasUploadReport)
const tick = () => new Promise(done => setImmediate(done))
async function drop(canModify, locale, failRefresh = false) {
  const modal = element()
  const nodes = [...markup.matchAll(/data-fm="([^"]+)"/g)].map(m => element(m[1]))
  const ui = Object.fromEntries(nodes.map(n => [n.dataset.fm, n]))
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
  modal.dataset = { canModify, canWebp: '1', ...labels }
  rejection = label('error_exists')
  failListing = false
  window.ocnFilemanager(modal)
  await tick()
  failListing = failRefresh
  ui.translit.checked = ui.webp.checked = true
  const event = { preventDefault: noop, dataTransfer: {
    files: ['one.png', 'two.jpg', 'three.png'].map(name => new File(['test'], name))
  } }
  ui.drop.dragover(event)
  assert.equal(event.dataTransfer.dropEffect, canModify === '1' ? 'copy' : 'none')
  ui.drop.drop(event)
  for (let i = 0; i < 10 && active; i++) await tick()
  await tick()
  return {ui, labels}
}
async function test() {
  await drop('0', 'en-gb')
  assert.equal(sent.length, 0)
  for (const locale of ['ru-ru', 'en-gb']) {
    sent.length = 0
    const before = reads
    const {ui, labels} = await drop('1', locale, true)
    const report = ui['upload-report']
    const counts = ui['upload-counts'].textContent
    const rows = ui['upload-results'].children
    assert.deepEqual(sent, [['one.png', '1', '1'], ['two.jpg', '1', '1'], ['three.png', '1', '1']])
    assert.equal(reads, before + 2)
    assert.equal(ui.message.textContent, labels.listError)
    assert.equal(report.hidden, false)
    assert.equal(counts, `${labels.uploaded} 1 / 3 · ${labels.failed} 1 · ${labels.unconfirmed} 1`)
    assert.deepEqual(rows.map(row => row.textContent), [
      `one.png · ${labels.uploaded}`,
      `two.jpg · ${labels.failed} · ${rejection}`,
      `three.png · ${labels.unconfirmed}`
    ])
    failListing = false
    await ui.refresh.click()
    assert.equal(reads, before + 3)
    assert.equal(ui.message.textContent, labels.empty)
    assert.equal(report.hidden, false)
    assert.equal(ui['upload-counts'].textContent, counts)
    assert.equal(ui['upload-results'].children, rows)
    assert.equal(sent.length, 3)
  }
  console.log('OK: read-only drop, sequential upload, partial results and timeout survive list failure and refresh in RU/EN')
}
test().catch(error => { console.error(error); process.exitCode = 1 })
