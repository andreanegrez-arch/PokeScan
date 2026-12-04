// The showcase's only script: the hero card tilts with the pointer (and
// sways by itself on touch screens), and the batch-scan loop plays only
// while it is on screen. Nothing is stored, nothing is sent.
;(() => {
  const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches

  const stage = document.querySelector('.stage')
  const card = document.querySelector('.card')
  if (stage && card && !still) {
    const tilt = (x, y) => {
      // x, y from 0 to 1 across the card.
      card.style.setProperty('--ry', `${(x - 0.5) * 22}deg`)
      card.style.setProperty('--rx', `${(0.5 - y) * 18}deg`)
      card.style.setProperty('--mx', `${x * 100}%`)
      card.style.setProperty('--my', `${y * 100}%`)
    }
    let pointer = false
    stage.addEventListener('pointermove', (event) => {
      if (event.pointerType !== 'mouse') return
      pointer = true
      const box = card.getBoundingClientRect()
      tilt(
        Math.min(1, Math.max(0, (event.clientX - box.left) / box.width)),
        Math.min(1, Math.max(0, (event.clientY - box.top) / box.height)),
      )
    })
    stage.addEventListener('pointerleave', () => {
      pointer = false
    })
    // Without a mouse on it, the card sways slowly so its foil catches the light.
    const start = performance.now()
    const sway = (now) => {
      if (!pointer) {
        const t = (now - start) / 1000
        tilt(0.5 + Math.sin(t * 0.7) * 0.3, 0.5 + Math.cos(t * 0.5) * 0.22)
      }
      requestAnimationFrame(sway)
    }
    requestAnimationFrame(sway)
  }

  // "Privacy and cookie settings": opens Google's consent message again, so a
  // choice made on the first visit can be changed (see the privacy policy).
  window.googlefc = window.googlefc || {}
  window.googlefc.callbackQueue = window.googlefc.callbackQueue || []
  for (const link of document.querySelectorAll('[data-privacy-choices]')) {
    link.addEventListener('click', (event) => {
      event.preventDefault()
      window.googlefc.callbackQueue.push(() => window.googlefc.showRevocationMessage())
    })
  }

  const series = document.querySelector('.series')
  if (series && 'IntersectionObserver' in window) {
    new IntersectionObserver((entries) => {
      for (const entry of entries) series.classList.toggle('playing', entry.isIntersecting)
    }).observe(series)
  } else if (series) {
    series.classList.add('playing')
  }
})()
