// Typed calls to the backend API.
// The types come from schema.d.ts, generated from the backend with `npm run gen:api`.
import type { components } from './schema'

type Schemas = components['schemas']
export type ScanResult = Schemas['ScanResult']
export type CardSummary = Schemas['CardSummary']
export type CollectorCode = Schemas['CollectorCode']
export type CardDetail = Schemas['CardDetail']
export type CardPrices = Schemas['CardPrices']
export type VariantPrices = Schemas['VariantPrices']
export type ConditionEstimate = Schemas['ConditionEstimate']
export type Condition = NonNullable<ConditionEstimate['estimate']>
export type Centering = Schemas['Centering']
export type SearchResult = Schemas['SearchResult']
export type PriceHistory = Schemas['PriceHistory']
export type PricePoint = Schemas['PricePoint']
export type Variant = PriceHistory['variant']
export type Lang = 'it' | 'en'

// /api: forwarded to the backend by Vite (see vite.config.ts), from any device.
const API_URL: string = import.meta.env.VITE_API_URL ?? '/api'

export class ApiError extends Error {
  status: number

  constructor(status: number, message: string) {
    super(message)
    this.name = 'ApiError'
    this.status = status
  }
}

async function toApiError(response: Response): Promise<ApiError> {
  // FastAPI errors look like {"detail": "..."}; validation errors carry a list instead.
  const body = await response.json().catch(() => null)
  const detail = typeof body?.detail === 'string' ? body.detail : response.statusText
  return new ApiError(response.status, detail)
}

async function get<T>(path: string, params: Record<string, string | number>, signal?: AbortSignal) {
  const query = new URLSearchParams(Object.entries(params).map(([k, v]) => [k, String(v)]))
  const response = await fetch(`${API_URL}${path}?${query}`, { signal })
  if (!response.ok) throw await toApiError(response)
  return (await response.json()) as T
}

/** The games the scan can read: Pokémon, and Magic (by its code at the bottom left, or its name). */
export const SCAN_GAMES = ['pokemon', 'magic'] as const
export type ScanGame = (typeof SCAN_GAMES)[number]

/** `lang`: language of the card names and of the condition notes. `game`: the card's game. */
export async function scanCard(
  front: File,
  back: File | null,
  lang: Lang = 'it',
  signal?: AbortSignal,
  game: ScanGame = 'pokemon',
): Promise<ScanResult> {
  const form = new FormData()
  form.append('front', front)
  if (back && game === 'pokemon') form.append('back', back)

  const response = await fetch(`${API_URL}/scan?lang=${lang}${game === 'pokemon' ? '' : `&game=${game}`}`, {
    method: 'POST',
    body: form,
    signal,
  })
  if (!response.ok) throw await toApiError(response)
  return response.json()
}

/** Cards by name, or by the code printed on them ("SVI 025/198", "25/102"); `game`: another game's cards ("DMU 123"). */
export function searchCards(q: string, lang: Lang, limit = 30, signal?: AbortSignal, game = 'pokemon') {
  return get<SearchResult>('/cards/search', game === 'pokemon' ? { q, lang, limit } : { q, lang, limit, game }, signal)
}

/** The Cardmarket section of each game, in its page addresses. */
export const CARDMARKET_GAME: Record<string, string> = {
  pokemon: 'Pokemon',
  magic: 'Magic',
  yugioh: 'YuGiOh',
  onepiece: 'OnePiece',
  dragonball: 'DragonBallSuper',
}

export function getCard(cardId: string, lang: Lang, signal?: AbortSignal) {
  return get<CardDetail>(`/cards/${encodeURIComponent(cardId)}`, { lang }, signal)
}

/** Daily Cardmarket trend prices of the last `days` days, oldest first. */
export function getPriceHistory(cardId: string, variant: Variant, days: number, signal?: AbortSignal) {
  return get<PriceHistory>(
    `/cards/${encodeURIComponent(cardId)}/prices`,
    { variant, days },
    signal,
  )
}
