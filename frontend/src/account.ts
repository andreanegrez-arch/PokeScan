// The account: sign-in with a code sent by e-mail, and the collection saved
// online (the PHP service behind /account). Without an account the collection
// stays only in this browser; signing in merges it with the online copy.
import { useSyncExternalStore } from 'react'
import type { Lang } from './api/client'
import type { ProfileBrief } from './profile'
import {
  getItems,
  getVersion,
  isDirty,
  markSaved,
  onCollectionChange,
  replaceCollection,
  type CollectionItem,
} from './collection'

const ACCOUNT_URL: string = import.meta.env.VITE_ACCOUNT_URL ?? '/account'

export type SyncState = 'saved' | 'saving' | 'error'

/** Personale or Lavoro: chosen at every sign-in by whoever belongs to a shop (see account/src/areas.php). */
export type Area = 'personale' | 'lavoro'

export type AreaInfo = {
  /** null: not chosen (and, for someone with no shop, never asked). */
  area: Area | null
  /** A shop member who has not chosen yet: the app shows the choice and nothing else. */
  needsArea: boolean
  shop: { name: string; role: 'owner' | 'staff' } | null
  /** The employee pass: the Pro advantages of the app (no ads) from a real, active Pro shop. */
  pass: { shop: string } | null
  /** The trainer profile (src/profile.ts); null: the first-sign-in step is still to do. */
  profile: ProfileBrief | null
}

export type AccountState =
  | { status: 'checking' }
  | { status: 'signed-out' }
  | ({ status: 'signed-in'; email: string; sync: SyncState } & AreaInfo)
  /** The service doesn't answer (e.g. not running in development). */
  | { status: 'unavailable' }

export class AccountError extends Error {
  readonly status: number
  /** After a wrong code: how many tries are left. */
  readonly attemptsLeft: number | null
  /** Which field of the request was wrong, when the server says it. */
  readonly field: string | null
  constructor(status: number, message: string, attemptsLeft: number | null = null, field: string | null = null) {
    super(message)
    this.status = status
    this.attemptsLeft = attemptsLeft
    this.field = field
  }
}

let state: AccountState = { status: 'checking' }
const listeners = new Set<() => void>()

function setState(next: AccountState) {
  state = next
  listeners.forEach((listener) => listener())
}

function setSync(sync: SyncState) {
  if (state.status === 'signed-in') setState({ ...state, sync })
}

/** The account state now, and its changes, outside React (e.g. scanCounter.ts). */
export function getAccount(): AccountState {
  return state
}

export function onAccountChange(listener: () => void): () => void {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

export function useAccount(): AccountState {
  return useSyncExternalStore(
    (listener) => {
      listeners.add(listener)
      return () => listeners.delete(listener)
    },
    () => state,
  )
}

/** A call to the account service; errors are AccountError (status 0: unreachable). */
export async function request<T>(method: string, path: string, body?: unknown): Promise<T> {
  let response: Response
  try {
    response = await fetch(ACCOUNT_URL + path, {
      method,
      credentials: 'same-origin',
      headers: body !== undefined || method !== 'GET' ? { 'Content-Type': 'application/json' } : undefined,
      body: body !== undefined ? JSON.stringify(body) : method !== 'GET' ? '{}' : undefined,
    })
  } catch {
    throw new AccountError(0, 'unreachable')
  }
  if (!response.ok) {
    const detail = await response.json().catch(() => null)
    throw new AccountError(
      response.status,
      detail?.detail ?? response.statusText,
      detail?.attempts_left ?? null,
      detail?.field ?? null,
    )
  }
  return (response.status === 204 ? undefined : await response.json()) as T
}

type Me = {
  email: string
  created_at: number
  area: Area | null
  needs_area: boolean
  shop: { name: string; role: 'owner' | 'staff' } | null
  pass: { shop: string } | null
  profile: ProfileBrief | null
}

function areaInfo(me: Me): AreaInfo {
  return {
    area: me.area ?? null,
    needsArea: Boolean(me.needs_area),
    shop: me.shop ?? null,
    pass: me.pass ?? null,
    profile: me.profile ?? null,
  }
}

/** The profile changed (first-sign-in step, new photo, new name): the top bar follows. */
export function setProfileBrief(profile: ProfileBrief) {
  if (state.status === 'signed-in') setState({ ...state, profile })
}

/**
 * Signed in, in the personal area, with no profile yet: the app asks for it
 * before anything else (name, date of birth, province).
 */
export function needsProfile(account: AccountState = state): boolean {
  return account.status === 'signed-in' && personalAllowed(account) && account.profile === null
}

/**
 * Whether this session may use the personal things (collection, scan counts,
 * listings): signed out, or signed in and not in Lavoro and not still choosing.
 */
export function personalAllowed(account: AccountState = state): boolean {
  if (account.status !== 'signed-in') return true
  return !account.needsArea && account.area !== 'lavoro'
}

/** In Lavoro: the shop's pages only. */
export function inWork(account: AccountState = state): boolean {
  return account.status === 'signed-in' && account.area === 'lavoro'
}

/** Just signed in, the collections still to merge once Personale is chosen. */
let mergePending = false
type SavedCollection = { items: CollectionItem[]; updated_at: number | null }

/** Who is signed in, and the latest copy of their collection. */
async function checkSession() {
  try {
    const me = await request<Me>('GET', '/me')
    setState({ status: 'signed-in', email: me.email, sync: 'saved', ...areaInfo(me) })
    if (personalAllowed()) await syncWithServer(mergePending)
  } catch (error) {
    if (error instanceof AccountError && error.status === 401) setState({ status: 'signed-out' })
    else setState({ status: 'unavailable' })
  }
}

/**
 * Brings this device and the online copy together.
 * - Just signed in (`merge`): the cards of both, this device's version of a card winning.
 * - Already signed in: changes not saved online yet win; otherwise the online copy does.
 */
async function syncWithServer(merge: boolean) {
  setSync('saving')
  try {
    const saved = await request<SavedCollection>('GET', '/collection')
    const local = getItems()
    mergePending = false
    if (merge) {
      const ids = new Set(local.map((item) => item.id))
      const merged = [...local, ...saved.items.filter((item) => !ids.has(item.id))]
      replaceCollection(merged)
      // This device had cards of its own: the online copy needs them too.
      if (local.length > 0) {
        await push()
        return
      }
    } else if (isDirty()) {
      await push()
      return
    } else {
      replaceCollection(saved.items)
    }
    setSync('saved')
  } catch (error) {
    handleError(error)
  }
}

let timer: ReturnType<typeof setTimeout> | undefined
let pushing: Promise<void> | null = null

/** Saves this device's collection online. */
async function push() {
  clearTimeout(timer)
  if (pushing) await pushing
  const version = getVersion()
  setSync('saving')
  pushing = request('PUT', '/collection', { items: getItems() })
    .then(() => {
      markSaved(version)
      setSync('saved')
    })
    .catch(handleError)
    .finally(() => {
      pushing = null
    })
  await pushing
}

function handleError(error: unknown) {
  if (error instanceof AccountError && error.status === 401) setState({ status: 'signed-out' })
  else if (error instanceof AccountError && error.field === 'area') void checkSession()  // the area changed: ask again
  else setSync('error')
}

// Each change, saved online a moment later (several quick clicks: one save).
onCollectionChange(() => {
  if (state.status !== 'signed-in' || !personalAllowed()) return
  setSync('saving')
  clearTimeout(timer)
  timer = setTimeout(() => void push(), 800)
})

/** E-mails a 6-digit sign-in code. */
/** `turnstile`: the token of the "not a robot" check, when the server asks for one. */
export async function requestCode(email: string, lang: Lang, turnstile: string | null) {
  await request('POST', '/login', { email, lang, turnstile })
}

/** Signs in with the e-mailed code and merges the collections. */
export async function verifyCode(email: string, code: string) {
  const me = await request<Me>('POST', '/verify', { email, code })
  mergePending = true
  setState({ status: 'signed-in', email: me.email, sync: 'saved', ...areaInfo(me) })
  // A shop member first chooses Personale or Lavoro: the collection only after Personale.
  if (personalAllowed()) await syncWithServer(true)
}

/** Personale or Lavoro, for this session. The other area: sign out and in again. */
export async function chooseArea(area: Area) {
  const me = await request<Me>('POST', '/area', { area })
  if (state.status !== 'signed-in') return
  setState({ ...state, ...areaInfo(me) })
  if (personalAllowed()) await syncWithServer(mergePending)
}

/** Asks the server again who is signed in and where (after creating or joining a shop). */
export function refreshAccount(): Promise<void> {
  return checkSession()
}

/** Signs out: the collection stays online and leaves this device. */
export async function signOut() {
  const personal = personalAllowed()
  if (personal && isDirty() && state.status === 'signed-in') {
    await push()
    // Not saved online: emptying this device would lose the changes.
    if (isDirty()) throw new AccountError(0, 'unsaved')
  }
  await request('POST', '/logout')
  // From Lavoro this device's collection was never touched: it stays as it is.
  if (personal) replaceCollection([])
  mergePending = false
  setState({ status: 'signed-out' })
}

/** Deletes the account and its online collection, and empties this device's. */
export async function deleteAccount() {
  await request('DELETE', '/me')
  replaceCollection([])
  setState({ status: 'signed-out' })
}

void checkSession()
