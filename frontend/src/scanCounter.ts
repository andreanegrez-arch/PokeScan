// Scans made, for the ads: the first FREE_SCANS are without ads, then the
// result pages, the card pages and the batch list show a banner. Watching a
// rewarded video gives REWARD_SCANS more scans without ads.
//
// The count is kept in this browser (it stays when the app is closed) and,
// for signed-in users, online too: it then follows the account to every
// device and survives clearing the browser's data. Online it never goes
// down (the service keeps the highest count). Signing out keeps it here.
// Each card of a batch scan counts as one scan.
import { useSyncExternalStore } from 'react'
import { AccountError, getAccount, onAccountChange, personalAllowed, request } from './account'

export const FREE_SCANS = 3
export const REWARD_SCANS = 10

const STORAGE_KEY = 'cardoscope.scans.v1'

type Counts = {
  /** Scans made so far. */
  scans: number
  /** Scans left without ads, earned with a video. */
  adFree: number
}

type State = Counts & {
  /** The last scan was one of the ad-free ones: its result shows no ad. */
  lastFree: boolean
}

function load(): Counts {
  try {
    const saved = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? 'null')
    if (saved && Number.isInteger(saved.scans) && Number.isInteger(saved.adFree)) {
      return { scans: Math.max(0, saved.scans), adFree: Math.min(REWARD_SCANS, Math.max(0, saved.adFree)) }
    }
  } catch {
    // Storage off or unreadable: start from zero.
  }
  return { scans: 0, adFree: 0 }
}

let state: State = { ...load(), lastFree: false }
const listeners = new Set<() => void>()

function set(next: Partial<State>, { save = true } = {}) {
  state = { ...state, ...next }
  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify({ scans: state.scans, adFree: state.adFree }))
  } catch {
    // Not saved on this device: still counted for this visit.
  }
  listeners.forEach((listener) => listener())
  if (save) scheduleSave()
}

// Another tab of the app counted a scan: take its count.
window.addEventListener('storage', (event) => {
  if (event.key !== STORAGE_KEY) return
  const counts = load()
  state = { ...state, ...counts }
  listeners.forEach((listener) => listener())
})

function subscribe(listener: () => void) {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

/** `n` scans just made (one per card in a batch scan). */
export function countScans(n = 1) {
  let { scans, adFree } = state
  let lastFree = false
  for (let i = 0; i < n; i++) {
    scans += 1
    lastFree = adFree > 0
    if (lastFree) adFree -= 1
  }
  set({ scans, adFree, lastFree })
}

/** A rewarded video watched to the end. */
export function grantReward() {
  set({ adFree: REWARD_SCANS })
}

/** Whether pages should show ads now. */
export function adsDue(current: State = state): boolean {
  if (hasPass()) return false
  return current.scans > FREE_SCANS && current.adFree === 0 && !current.lastFree
}

/** The employee pass (a real, active Pro shop): no ads. */
function hasPass(): boolean {
  const account = getAccount()
  return account.status === 'signed-in' && account.pass !== null
}

export function useAdsDue(): boolean {
  return useSyncExternalStore(
    (listener) => {
      const offCounter = subscribe(listener)
      const offAccount = onAccountChange(listener)
      return () => {
        offCounter()
        offAccount()
      }
    },
    () => adsDue(state),
  )
}

// --- Online copy, for signed-in users -----------------------------------------

type Saved = { scans: number; ad_free: number }

let timer: ReturnType<typeof setTimeout> | undefined
let signedInAs: string | null = null

async function save() {
  if (getAccount().status !== 'signed-in' || !personalAllowed()) return
  try {
    const saved = await request<Saved>('PUT', '/scans', { scans: state.scans, ad_free: state.adFree })
    // Another device may have counted more.
    if (saved.scans > state.scans) set({ scans: saved.scans }, { save: false })
  } catch (error) {
    // Not saved now: the next scan tries again. 401: signed out meanwhile.
    if (!(error instanceof AccountError)) throw error
  }
}

function scheduleSave() {
  if (getAccount().status !== 'signed-in' || !personalAllowed()) return
  clearTimeout(timer)
  timer = setTimeout(() => void save(), 1500)
}

/** Just signed in (or the app opened signed in): this device and the account together. */
async function merge() {
  try {
    const saved = await request<Saved>('GET', '/scans')
    set({ scans: Math.max(state.scans, saved.scans), adFree: Math.max(state.adFree, saved.ad_free) }, { save: false })
    await save()
  } catch (error) {
    if (!(error instanceof AccountError)) throw error
  }
}

function onAccount() {
  const account = getAccount()
  // In Lavoro, or still choosing: the personal scan count is not this session's business.
  const email = account.status === 'signed-in' && personalAllowed(account) ? account.email : null
  if (email === signedInAs) return
  signedInAs = email
  if (email) void merge()
}

onAccountChange(onAccount)
onAccount()
