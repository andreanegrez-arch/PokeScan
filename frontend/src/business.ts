// Cardoscope Business: the user's shop, its staff, scanning sessions and
// exports (the PHP service behind /account/business, see account/src/business.php).
import { useSyncExternalStore } from 'react'
import { AccountError, getAccount, onAccountChange, refreshAccount, request } from './account'
import type { Condition } from './api/client'

const ACCOUNT_URL: string = import.meta.env.VITE_ACCOUNT_URL ?? '/account'
const API_URL: string = import.meta.env.VITE_API_URL ?? '/api'

export type ExportFormat = 'csv' | 'cardmarket' | 'cardtrader'
export const EXPORT_FORMATS: ExportFormat[] = ['csv', 'cardmarket', 'cardtrader']

export type PlanLimits = {
  members: number | null
  open_sessions: number | null
  items_per_session: number | null
  scans_per_month: number | null
  exports: ExportFormat[]
}

export type Plan = 'free' | 'pro'

export type Shop = {
  id: string
  name: string
  vat: string | null
  role: 'owner' | 'staff'
  plan: Plan
  plan_until: number | null
  limits: PlanLimits
  members: number
  /** The Business terms (with the data processing agreement): accepted by the owner in the version in force? */
  terms: {
    version: string
    accepted: boolean
    accepted_at: number | null
    /** The onerous clauses (art. 1341 c.c.), approved by the owner with a code sent by e-mail. */
    clauses: string[]
    clauses_signed: boolean
    clauses_signed_at: number | null
  }
}

export type Member = { user_id: string; email: string; role: 'owner' | 'staff'; since: number }
export type Invite = { email: string; expires_at: number }

export type BizSession = {
  id: string
  name: string
  game: string
  created_at: number
  closed_at: number | null
  lines: number
  cards: number
}

export type BizVariant = 'normal' | 'reverse' | 'foil'

export type BizItem = {
  id: string
  card_id: string
  variant: BizVariant
  lang: string
  condition: Condition | null
  quantity: number
  price: number | null
  /** Today's Cardmarket trend and low of the line's variant, in EUR. */
  trend: number | null
  low: number | null
  created_at: number
  name: string | null
  set_name: string | null
  number: string | null
  set_code: string | null
}

export type NewItem = {
  card_id: string
  quantity?: number
  variant?: BizVariant
  lang?: string
  condition?: Condition | null
  price?: number | null
}

export type GameInfo = {
  id: string
  name: string
  status: 'live' | 'ready' | 'planned'
  code_example: string
  languages: string[]
}

export type BusinessState =
  | { status: 'checking' }
  | { status: 'signed-out' }
  | { status: 'no-shop'; plans: Record<Plan, PlanLimits> }
  | { status: 'member'; shop: Shop; plans: Record<Plan, PlanLimits> }
  | { status: 'unavailable' }

let state: BusinessState = { status: 'checking' }
const listeners = new Set<() => void>()

function setState(next: BusinessState) {
  state = next
  listeners.forEach((listener) => listener())
}

type MeAnswer = { shop: Shop | null; plans: Record<Plan, PlanLimits> }

/** Reads the user's shop again (after signing in, creating or joining one, a purchase). */
export async function refreshBusiness(): Promise<void> {
  const account = getAccount()
  if (account.status === 'checking') return
  if (account.status !== 'signed-in') {
    setState(account.status === 'unavailable' ? { status: 'unavailable' } : { status: 'signed-out' })
    return
  }
  try {
    const me = await request<MeAnswer>('GET', '/business/me')
    setState(me.shop ? { status: 'member', shop: me.shop, plans: me.plans } : { status: 'no-shop', plans: me.plans })
  } catch (error) {
    if (error instanceof AccountError && error.status === 401) setState({ status: 'signed-out' })
    else setState({ status: 'unavailable' })
  }
}

onAccountChange(() => {
  const account = getAccount()
  // Only sign-in and sign-out matter here, not the collection's sync state.
  const signedIn = account.status === 'signed-in'
  const known = state.status === 'member' || state.status === 'no-shop'
  if (signedIn !== known || state.status === 'checking') void refreshBusiness()
})

export function useBusiness(): BusinessState {
  return useSyncExternalStore(
    (listener) => {
      listeners.add(listener)
      if (state.status === 'checking') void refreshBusiness()
      return () => listeners.delete(listener)
    },
    () => state,
  )
}

// --- Shop and staff ---------------------------------------------------------

export async function createShop(name: string, acceptTerms: string): Promise<Shop> {
  const shop = await request<Shop>('POST', '/business/shops', { name, accept_terms: acceptTerms })
  await refreshBusiness()
  await refreshAccount()  // the session is now in Lavoro
  return shop
}

/** The owner accepts the Business terms in force (with the data processing agreement). */
export async function acceptBusinessTerms(version: string): Promise<Shop> {
  const shop = await request<Shop>('POST', '/business/terms', { version })
  await refreshBusiness()
  return shop
}

/** Sends the owner the code that approves the onerous clauses; the e-mail lists them. */
export function requestClausesCode() {
  return request<{ sent_to: string; expires_at: number }>('POST', '/business/terms/clauses/code')
}

/** The owner types the code: the clauses are approved (a simple electronic signature). */
export async function signClauses(code: string) {
  await request<{ signed_at: number }>('POST', '/business/terms/clauses/sign', { code })
  await refreshBusiness()
}

export async function updateShop(change: { name?: string; vat?: string | null }): Promise<Shop> {
  const shop = await request<Shop>('PATCH', '/business/shops', change)
  await refreshBusiness()
  return shop
}

export function listMembers() {
  return request<{ members: Member[]; invites: Invite[] }>('GET', '/business/members')
}

export function inviteMember(email: string, lang: string) {
  return request<void>('POST', '/business/invites', { email, lang })
}

export async function acceptInvite(code: string): Promise<Shop> {
  const shop = await request<Shop>('POST', '/business/invites/accept', { code })
  await refreshBusiness()
  await refreshAccount()  // the session is now in Lavoro
  return shop
}

export function removeMember(userId: string) {
  return request<void>('DELETE', `/business/members/${userId}`)
}

export async function leaveShop(): Promise<void> {
  await request<void>('POST', '/business/leave')
  await refreshBusiness()
}

// --- Sessions ----------------------------------------------------------------

export async function listSessions(): Promise<BizSession[]> {
  return (await request<{ sessions: BizSession[] }>('GET', '/business/sessions')).sessions
}

export function openSession(name: string, game: string) {
  return request<BizSession>('POST', '/business/sessions', { name, game })
}

export type PriceRule = 'trend' | 'low' | 'none'

export function getSession(id: string) {
  return request<BizSession & { items: BizItem[]; price_rule: PriceRule; prices_date: string | null }>(
    'GET',
    `/business/sessions/${id}`,
  )
}

export function setPriceRule(rule: PriceRule) {
  return request<{ price_rule: PriceRule }>('PUT', '/business/price-rule', { rule })
}

export function fillPrices(sessionId: string, rule: 'trend' | 'low') {
  return request<{ filled: number; session: BizSession }>('POST', `/business/sessions/${sessionId}/fill-prices`, { rule })
}

export function addItems(sessionId: string, items: NewItem[]) {
  return request<{ added: string[]; session: BizSession }>('POST', `/business/sessions/${sessionId}/items`, { items })
}

export function updateItem(id: string, change: Partial<Omit<NewItem, 'card_id'>>) {
  return request<BizItem>('PATCH', `/business/items/${id}`, change)
}

export function deleteItem(id: string) {
  return request<void>('DELETE', `/business/items/${id}`)
}

export function changeSession(id: string, action: 'close' | 'reopen') {
  return request<BizSession>('POST', `/business/sessions/${id}/${action}`)
}

export function deleteSession(id: string) {
  return request<void>('DELETE', `/business/sessions/${id}`)
}

/** A plain link: the browser downloads the CSV with the session cookie. */
export function exportUrl(sessionId: string, format: ExportFormat): string {
  return `${ACCOUNT_URL}/business/sessions/${sessionId}/export?format=${format}`
}

// --- Games -------------------------------------------------------------------

let games: Promise<GameInfo[]> | null = null

/** The games the backend knows (live ones first); asked once. */
export function fetchGames(): Promise<GameInfo[]> {
  games ??= fetch(`${API_URL}/games`)
    .then((response) => (response.ok ? (response.json() as Promise<GameInfo[]>) : []))
    .catch(() => {
      games = null
      return [{ id: 'pokemon', name: 'Pokémon', status: 'live', code_example: 'SVI 025/198', languages: ['it', 'en'] }]
    })
  return games
}
