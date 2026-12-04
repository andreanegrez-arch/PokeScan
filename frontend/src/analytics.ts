// Visit statistics with Umami, on our server (stats.cardoscope.app): no
// cookies, nothing kept in the browser, no IP address stored. See the privacy
// policy (legal.ts, "Statistiche di visita").
//
// The app changes page without reloading, which Umami doesn't see by itself:
// each page is sent from here, as a plain path ("/card/sv01-025"), never with
// what was searched for.
import type { Route } from './router'

const STATS_URL = 'https://stats.cardoscope.app'
/** The website's id in Umami (Settings → Websites). Empty: no statistics. */
const WEBSITE_ID = '2b755ee5-187d-4019-aed5-8f39b36d9132'

type Umami = { track: (payload: (props: Record<string, unknown>) => Record<string, unknown>) => void }

declare global {
  interface Window {
    umami?: Umami
  }
}

let pending: string | null = null
// Not "umami": an element's id becomes a global of the same name, and then
// window.umami would be the <script> element whenever Umami itself doesn't
// start (Do Not Track, blocked by an ad blocker).
const SCRIPT_ID = 'cardoscope-stats'

/** Loads Umami's script once, if configured and not on this computer during development. */
export function startAnalytics() {
  if (!WEBSITE_ID || import.meta.env.DEV || document.getElementById(SCRIPT_ID)) return
  const script = document.createElement('script')
  script.id = SCRIPT_ID
  script.defer = true
  script.src = `${STATS_URL}/script.js`
  script.dataset.websiteId = WEBSITE_ID
  // Pages are sent by trackPage; visitors asking not to be tracked are not.
  script.dataset.autoPageview = 'false'
  script.dataset.doNotTrack = 'true'
  script.dataset.excludeSearch = 'true'
  script.dataset.excludeHash = 'true'
  script.dataset.domains = 'app.cardoscope.app'
  script.addEventListener('load', () => {
    if (pending) trackPath(pending)
    pending = null
  })
  document.head.appendChild(script)
}

/** The page shown, as a path without the search text. */
export function pagePath(route: Route): string {
  switch (route.page) {
    case 'scan':
      return '/'
    case 'card':
      return `/card/${route.id}`
    case 'quick':
      return '/quick-scan'
    case 'missing':
      return '/not-found'
    default:
      return `/${route.page}`
  }
}

/** Statistics must never break the app: anything wrong here is ignored. */
function trackPath(path: string) {
  try {
    const umami = window.umami
    if (typeof umami?.track === 'function') umami.track((props) => ({ ...props, url: path }))
  } catch {
    // No statistics for this page.
  }
}

function umamiReady() {
  return typeof window.umami?.track === 'function'
}

/** One page view (a path from pagePath); before the script has loaded, the latest page waits for it. */
export function trackPage(path: string) {
  if (!WEBSITE_ID) return
  if (umamiReady()) trackPath(path)
  else pending = path
}
