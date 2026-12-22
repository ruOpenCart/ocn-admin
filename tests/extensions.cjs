// node ocn/admin/tests/extensions.cjs
const assert = require('node:assert/strict')
const vm = require('node:vm')
const script = require('node:fs').readFileSync(require('node:path').join(__dirname, '../ocn_admin.ocmod/admin/view/javascript/extensions.js'), 'utf8')
const field = () => ({ addEventListener(event, call) { this[event] = call }, focus() {} })
const search = field(), status = field(), own = field(), updates = field(), reset = field()
updates.dataset = { packages: 'ocn_demo' }
const output = { dataset: { label: 'Found' } }
const bar = { lastElementChild: {}, querySelector: key => ({
  'input[type="search"]': search, select: status, '#ocn-filter-own': own, '#ocn-filter-updates': updates, button: reset, output
})[key] }
function row(textContent, enabled, type, pkg, installed = true) {
  const links = type ? [{ href: '?route=extension%2F' + type + '.' + (installed ? 'uninstall' : 'install') + '&extension=' + pkg + '&code=demo' }] : []
  return { cells: [{ textContent, querySelector: () => !type && !pkg }, { textContent: enabled ? '1' : '0' }],
    classList: { contains: () => !enabled && type !== 'marketplace' }, querySelectorAll: () => links }
}
let rows, refresh
const list = { querySelectorAll: () => [{ querySelectorAll: () => rows }] }
const location = { href: 'http://localhost/?type=module&ocn_install=enabled&ocn_only=1' }
const env = { URL, location, history: { replaceState(a,b,address) { location.href = address.href } },
  document: { baseURI: location.href, getElementById: key => ({ 'ocn-extension-search':bar, extension:list })[key] },
  MutationObserver: class { constructor(fn) { refresh = fn } observe() {} } }
const visible = () => rows.filter(row => !row.hidden).map(row => row.cells[0].textContent)
rows = [row('Demo',true,'module','ocn_demo'), row('First',true), row('Second',false), row('Core',true,'module','opencart'), row('Absent',false,'module','ocn_other',false)]
vm.runInNewContext(script, env)
assert.deepEqual(visible(), ['Demo','First'])
assert.equal(output.textContent,'Found 1 / 3')
search.value = 'ocn demo Second'
search.input()
assert.deepEqual(visible(), [])
status.value = 'disabled'
status.change()
assert.deepEqual(visible(), ['Demo','Second'])
updates.checked = true
updates.change()
vm.runInNewContext(script, env)
assert.deepEqual(visible(), ['Demo','Second'])
assert.equal(updates.checked,true)
reset.click()
assert.equal(location.href,'http://localhost/?type=module')
assert.equal(visible().length,5)
status.value = 'available'
status.change()
assert.deepEqual(visible(),['Absent'])
status.value = 'installed'
status.change()
updates.checked = true
updates.change()
assert.deepEqual(visible(),['Demo','First','Second'])
reset.click()
for (const type of ['theme','analytics']) {
  rows = [row('Store group',true,type,'opencart'),row('Store 1',true,null,'store'),row('Store 2',false,null,'store')]
  status.value = 'disabled'
  refresh()
  assert.deepEqual(visible(),['Store group','Store 2'])
}
rows = [row('A',true,'marketplace','opencart'),row('B',false,'marketplace','opencart')]
refresh()
assert.deepEqual(visible(),['B'])
console.log('OK extension filters, instances, stores, combined search, AJAX, reload and reset')
