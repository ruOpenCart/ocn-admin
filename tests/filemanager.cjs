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
  append: noop, replaceChildren: noop, setAttribute: noop, removeAttribute: noop
})
global.window = {}
Object.defineProperty(global, 'localStorage', { value: { getItem: () => null, setItem: noop } })
global.document = { baseURI: 'https://example.invalid/admin/', createElement: element }
global.matchMedia = () => ({ matches: false })
global.fetch = async () => ({ ok: true, json: async () => ({
  items: [], tree: [], directory: '', page: 1, total: 0, limit: 24
}) })
const sent = []
let active = 0
global.XMLHttpRequest = class {
  upload = {}
  open(method) { assert.equal(method, 'POST') }
  send(body) {
    assert.equal(++active, 1)
    sent.push([body.get('file').name, body.get('translit'), body.get('webp')])
    setImmediate(() => {
      active--
      this.status = 200
      this.response = sent.length === 2 ? { error: 'duplicate' } : { success: 'OK', path: 'photo.webp' }
      this.onload()
    })
  }
}
require(resolve(view, 'javascript/filemanager.js'))
const tick = () => new Promise(done => setImmediate(done))
async function drop(canModify) {
  const modal = element()
  const nodes = [...markup.matchAll(/data-fm="([^"]+)"/g)].map(m => element(m[1]))
  const ui = Object.fromEntries(nodes.map(n => [n.dataset.fm, n]))
  modal.querySelectorAll = () => nodes
  modal.dataset = { canModify, canWebp: '1', complete: 'complete', failed: 'failed' }
  window.ocnFilemanager(modal)
  await tick()
  ui.translit.checked = ui.webp.checked = true
  const event = { preventDefault: noop, dataTransfer: {
    files: ['one.png', 'two.jpg', 'three.png'].map(name => new File(['test'], name))
  } }
  ui.drop.dragover(event)
  assert.equal(event.dataTransfer.dropEffect, canModify === '1' ? 'copy' : 'none')
  ui.drop.drop(event)
  for (let i = 0; i < 10 && active; i++) await tick()
  await tick()
  return ui.message.textContent
}
async function test() {
  await drop('0')
  assert.equal(sent.length, 0)
  const result = await drop('1')
  assert.deepEqual(sent, [['one.png', '1', '1'], ['two.jpg', '1', '1'], ['three.png', '1', '1']])
  assert.match(result, /2 \/ 3.*two.jpg.*duplicate/)
  console.log('OK: read-only drop, upload queue, options, partial failure')
}
test().catch(error => { console.error(error); process.exitCode = 1 })
