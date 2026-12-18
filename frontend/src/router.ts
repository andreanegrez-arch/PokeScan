// A small router on real addresses, so that every page has its own URL that
// search engines can read and people can share:
//   /                  scan
//   /quick-scan        many cards in a row with the camera
//   /search?q=pika     search (&game=magic: another game's cards)
//   /card/sv01-025     card details
//   /collection        the user's collection
//   /tesori            the same, for a shop's owner: the treasure room, apart from the shop
//   /profilo           the trainer profile: badges and wishlist
//   /privacy, /terms   the privacy policy and the terms of use
//   /help              Help for everyone: report a problem (shops: also disputes)
//   /business          Cardoscope Business: the shop (sessions, staff, plan)
//   /business/session/ID   one scanning session of the shop
//   /business/riepilogo, /profilo, /vendite, /social, /inventario, /ordini?id=, /archivio?tab=, /help?tab=
//                      the shop's fixed menu (stock, sales, orders, channels, Help)
// The server answers index.html for any of these (Caddy: try_files), and the
// app picks the page from the address. Old links with # (#/card/...) are
// turned into the new form at start.
import { useEffect, useMemo, useSyncExternalStore } from 'react'

export type Route =
  | { page: 'scan' }
  | { page: 'quick' }
  | { page: 'search'; q: string; game: string }
  | { page: 'card'; id: string }
  | { page: 'collection' }
  | { page: 'treasury' }
  | { page: 'profile' }
  | { page: 'privacy' }
  | { page: 'terms' }
  | { page: 'help' }
  | { page: 'business' }
  | { page: 'businessSession'; id: string }
  | { page: 'bizProfile' }
  | { page: 'bizSales' }
  | { page: 'bizSocial' }
  | { page: 'bizInventory' }
  | { page: 'bizOverview' }
  | { page: 'bizImport' }
  | { page: 'bizArchive'; tab: string }
  | { page: 'bizOrders'; id: string | null }
  | { page: 'bizHelp'; tab: string; order: string | null }
  | { page: 'missing' }

export const paths = {
  scan: '/',
  quick: '/quick-scan',
  search: (q = '', game = 'pokemon') => {
    const params = new URLSearchParams(q ? { q } : {})
    if (game !== 'pokemon') params.set('game', game)
    const query = params.toString()
    return query ? `/search?${query}` : '/search'
  },
  card: (id: string) => `/card/${encodeURIComponent(id)}`,
  collection: '/collection',
  treasury: '/tesori',
  profile: '/profilo',
  privacy: '/privacy',
  terms: '/terms',
  help: '/help',
  business: '/business',
  businessSession: (id: string) => `/business/session/${encodeURIComponent(id)}`,
  bizProfile: '/business/profilo',
  bizSales: '/business/vendite',
  bizSocial: '/business/social',
  bizInventory: '/business/inventario',
  bizOverview: '/business/riepilogo',
  bizImport: '/business/inventario/importa',
  bizImportOpen: (id: string) => `/business/inventario/importa?${new URLSearchParams({ id })}`,
  bizArchive: (tab?: string) => (tab ? `/business/archivio?${new URLSearchParams({ tab })}` : '/business/archivio'),
  bizOrders: (id?: string) => (id ? `/business/ordini?${new URLSearchParams({ id })}` : '/business/ordini'),
  bizHelp: (tab?: string, order?: string) => {
    const query = new URLSearchParams()
    if (tab) query.set('tab', tab)
    if (order) query.set('ordine', order)
    const text = query.toString()
    return text ? `/business/help?${text}` : '/business/help'
  },
}

/** Paths served by something else than the app: never handled here. */
const NOT_APP = /^\/(api|account)(\/|$)/

/** `location`: a path with its query, e.g. "/search?q=pika". */
export function parseRoute(location: string): Route {
  const [path, query = ''] = location.split('?', 2)
  const parts = path.split('/').filter(Boolean)
  if (parts.length === 0) return { page: 'scan' }
  if (parts[0] === 'search' && parts.length === 1) {
    const params = new URLSearchParams(query)
    return { page: 'search', q: params.get('q') ?? '', game: params.get('game') || 'pokemon' }
  }
  if (parts[0] === 'quick-scan' && parts.length === 1) return { page: 'quick' }
  if (parts[0] === 'collection' && parts.length === 1) return { page: 'collection' }
  if (parts[0] === 'tesori' && parts.length === 1) return { page: 'treasury' }
  if (parts[0] === 'profilo' && parts.length === 1) return { page: 'profile' }
  if (parts[0] === 'privacy' && parts.length === 1) return { page: 'privacy' }
  if (parts[0] === 'terms' && parts.length === 1) return { page: 'terms' }
  if (parts[0] === 'help' && parts.length === 1) return { page: 'help' }
  if (parts[0] === 'business' && parts.length === 1) return { page: 'business' }
  if (parts[0] === 'business' && parts[1] === 'inventario' && parts[2] === 'importa' && parts.length === 3) return { page: 'bizImport' }
  if (parts[0] === 'business' && parts.length === 2) {
    const params = new URLSearchParams(query)
    switch (parts[1]) {
      case 'profilo':
        return { page: 'bizProfile' }
      case 'vendite':
        return { page: 'bizSales' }
      case 'social':
        return { page: 'bizSocial' }
      case 'inventario':
        return { page: 'bizInventory' }
      case 'riepilogo':
        return { page: 'bizOverview' }
      case 'archivio':
        return { page: 'bizArchive', tab: params.get('tab') ?? '' }
      case 'ordini':
        return { page: 'bizOrders', id: params.get('id') }
      case 'help':
        return { page: 'bizHelp', tab: params.get('tab') ?? 'segnala', order: params.get('ordine') }
    }
  }
  if (parts[0] === 'business' && parts[1] === 'session' && parts.length === 3) {
    return { page: 'businessSession', id: parts[2] }
  }
  if (parts[0] === 'card' && parts.length === 2) {
    try {
      return { page: 'card', id: decodeURIComponent(parts[1]) }
    } catch {
      return { page: 'missing' }
    }
  }
  return { page: 'missing' }
}

function currentLocation() {
  return window.location.pathname + window.location.search
}

/** The page shown now. */
export function currentRoute(): Route {
  return parseRoute(currentLocation())
}

// pushState and replaceState don't fire popstate: navigate() fires this.
const CHANGE = 'cardoscope:navigate'

function subscribe(onChange: () => void) {
  window.addEventListener('popstate', onChange)
  window.addEventListener(CHANGE, onChange)
  return () => {
    window.removeEventListener('popstate', onChange)
    window.removeEventListener(CHANGE, onChange)
  }
}

export function useRoute(): Route {
  const location = useSyncExternalStore(subscribe, currentLocation)
  return useMemo(() => parseRoute(location), [location])
}

/** `replace`: don't add a history entry (e.g. while typing a search). */
export function navigate(path: string, { replace = false } = {}) {
  if (path === currentLocation()) return
  if (replace) history.replaceState(null, '', path)
  else history.pushState(null, '', path)
  window.dispatchEvent(new Event(CHANGE))
}

/**
 * Clicks on the app's own links change page without reloading it. Links to
 * other sites, to /api or /account, opened in a new tab (Ctrl/Cmd/middle
 * click, target) or downloads are left to the browser.
 */
function onLinkClick(event: MouseEvent) {
  if (event.defaultPrevented || event.button !== 0) return
  if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
  const link = (event.target as Element | null)?.closest?.('a')
  if (!link || !link.href || link.hasAttribute('download')) return
  if (link.target && link.target !== '_self') return
  const url = new URL(link.href)
  if (url.origin !== window.location.origin || NOT_APP.test(url.pathname)) return
  // A link to a place in the same page (#...) keeps the browser's behavior.
  if (url.hash && url.pathname === window.location.pathname) return
  event.preventDefault()
  navigate(url.pathname + url.search)
}

/** Call once at start: old # addresses become real ones, and links are handled. */
export function startRouter() {
  const hash = window.location.hash
  if (hash.startsWith('#/')) history.replaceState(null, '', hash.slice(1) || '/')
  document.addEventListener('click', onLinkClick)
}

function setMeta(selector: string, create: () => HTMLElement, attribute: string, value: string | null) {
  let element = document.head.querySelector<HTMLElement>(selector)
  if (value == null) {
    element?.remove()
    return
  }
  if (!element) {
    element = create()
    document.head.appendChild(element)
  }
  element.setAttribute(attribute, value)
}

/**
 * The browser tab's title and, for search engines, the page's description
 * and its canonical address. Search results, the personal collection and
 * missing pages are marked noindex: they are not pages to list.
 */
export function useTitle(title: string | undefined, description?: string) {
  useEffect(() => {
    document.title = title ? `${title} · Cardoscope` : 'Cardoscope'
  }, [title])
  useEffect(() => {
    if (description === undefined) return
    setMeta(
      'meta[name="description"]',
      () => Object.assign(document.createElement('meta'), { name: 'description' }),
      'content',
      description,
    )
  }, [description])
  useEffect(() => {
    const route = currentRoute()
    const indexable =
      route.page !== 'search' &&
      route.page !== 'missing' &&
      route.page !== 'collection' &&
      route.page !== 'treasury' &&
      route.page !== 'businessSession' &&
      !route.page.startsWith('biz')
    setMeta(
      'link[rel="canonical"]',
      () => Object.assign(document.createElement('link'), { rel: 'canonical' }),
      'href',
      indexable ? window.location.origin + window.location.pathname : null,
    )
    setMeta(
      'meta[name="robots"]',
      () => Object.assign(document.createElement('meta'), { name: 'robots' }),
      'content',
      indexable ? null : 'noindex',
    )
  }, [title])
}
