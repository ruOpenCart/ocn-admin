(() => {
  const display = document.getElementById('input-telephone-display')
  const required = document.getElementById('input-telephone-required')
  if (!display || !required) return
  const hint = document.createElement('div')
  hint.id = 'ocn-telephone-help'
  hint.className = 'form-text'
  hint.textContent = document.currentScript.dataset.phoneHelp
  required.parentElement.after(hint)
  required.setAttribute('aria-describedby', hint.id)
  function sync() {
    if (!display.checked) required.checked = false
    required.disabled = !display.checked
    hint.hidden = display.checked
  }
  display.addEventListener('change', sync)
  window.addEventListener('pageshow', sync)
  sync()
})()
