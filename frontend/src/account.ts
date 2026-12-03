// The account: sign-in with a link sent by e-mail, and the collection saved
// online (the PHP service behind /account). Without an account the collection
// stays only in this browser; signing in merges it with the online copy.
import { useSyncExternalStore } from 'react'
import type { Lang } from './api/client'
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

export type AccountState =
  | { status: 'checking' }
  | { status: 'signed-out' }
  | { status: 'signed-in'; email: string; sync: SyncState }
  /** The service doesn't answer (e.g. not running in development). */
  | { status: 'unavailable' }

export class AccountError extends Error {
  readonly status: number
  constructor(status: number, message: string) {
    super(message)
    this.status = status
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

export function useAccount(): AccountState {
  return useSyncExternalStore(
    (listener) => {
      listeners.add(listener)
      return () => listeners.delete(listener)
    },
    () => state,
  )
}

async function request<T>(method: string, path: string, body?: unknown): Promise<T> {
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
    throw new AccountError(response.status, detail?.detail ?? response.statusText)
  }
  return (response.status === 204 ? undefined : await response.json()) as T
}

type Me = { email: string; created_at: number }
type SavedCollection = { items: CollectionItem[]; updated_at: number | null }

/** Who is signed in, and the latest copy of their collection. */
export async function checkSession() {
  try {
    const me = await request<Me>('GET', '/me')
    setState({ status: 'signed-in', email: me.email, sync: 'saved' })
    await syncWithServer(false)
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
  else setSync('error')
}

// Each change, saved online a moment later (several quick clicks: one save).
onCollectionChange(() => {
  if (state.status !== 'signed-in') return
  setSync('saving')
  clearTimeout(timer)
  timer = setTimeout(() => void push(), 800)
})

/** E-mails a sign-in link. */
export async function requestLink(email: string, lang: Lang) {
  await request('POST', '/login', { email, lang })
}

const verifying = new Map<string, Promise<void>>()

/** Uses the link's token (once, even if asked twice) and merges the collections. */
export function verifyToken(token: string): Promise<void> {
  let pending = verifying.get(token)
  if (!pending) {
    pending = request<Me>('POST', '/verify', { token }).then(async (me) => {
      setState({ status: 'signed-in', email: me.email, sync: 'saving' })
      await syncWithServer(true)
    })
    verifying.set(token, pending)
  }
  return pending
}

/** Signs out: the collection stays online and leaves this device. */
export async function signOut() {
  if (isDirty() && state.status === 'signed-in') {
    await push()
    // Not saved online: emptying this device would lose the changes.
    if (isDirty()) throw new AccountError(0, 'unsaved')
  }
  await request('POST', '/logout')
  replaceCollection([])
  setState({ status: 'signed-out' })
}

/** Deletes the account and its online collection, and empties this device's. */
export async function deleteAccount() {
  await request('DELETE', '/me')
  replaceCollection([])
  setState({ status: 'signed-out' })
}

// At start. The sign-in page checks its link itself, then the session.
if (!window.location.hash.startsWith('#/login/')) void checkSession()
