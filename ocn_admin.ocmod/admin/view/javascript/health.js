(() => {
  if (/^#language-[0-9]+$/.test(location.hash)) {
    const tab = document.querySelector('#form-information a[data-bs-toggle="tab"][href="' + location.hash + '"]')
    if (tab) window.bootstrap?.Tab?.getOrCreateInstance(tab).show()
  }
  const panel = document.getElementById('ocn-health')
  if (!panel) return
  // Only the display preference is local. Refresh all checks on every dashboard visit.
  try {
    const key = 'ocn.health.open:' + location.pathname
    panel.open = sessionStorage.getItem(key) === '1'
    panel.addEventListener('toggle', () => {
      try { sessionStorage.setItem(key, panel.open ? '1' : '0') } catch {}
    })
  } catch {
    // The native disclosure works without storage.
  }
})()
