// Quick scan: many cards in a row with the camera, fronts only.
//
// The page (pages/QuickScanPage.tsx) watches the camera and takes a photo by
// itself each time a new card is held still. Every photo goes to the same
// POST /scan as a single scan (code read, then confirmed or corrected by the
// illustrations' fingerprints), one at a time. Results build up a list that
// stays here while the user looks at a card and comes back.
import { useSyncExternalStore } from 'react'
import { getCard, scanCard, type CardDetail, type CardSummary, type Lang, type ScanGame } from './api/client'
import { errorMessage, formatCode } from './format'
import type { Strings } from './i18n'
import { countScans } from './scanCounter'

/** Photos per session: each one is a full recognition on the server. */
export const MAX_PHOTOS = 100

export type QuickItem = {
  id: string
  /** A small picture of the photo, to tell the cards apart in the list. */
  thumb: string
  status: 'pending' | 'matched' | 'ambiguous' | 'not_found' | 'failed'
  /** The code read, as printed ('SVI 025/198'); '' when none. */
  code: string
  card: CardDetail | null
  candidates: CardSummary[]
  quantity: number
  /** Foil: the star read in the code (Magic), or set by hand (older foils have none). */
  foil: boolean
  error: string | null
}

type State = {
  items: QuickItem[]
  /** Photos taken this session, unread ones included. */
  taken: number
  /** Photos sent and not answered yet. */
  waiting: number
  /** The last photo had no card the server could read: when (ms), to show a hint for a while. */
  missedAt: number | null
}

let state: State = { items: [], taken: 0, waiting: 0, missedAt: null }
const listeners = new Set<() => void>()
const queue: { id: string; photo: File; lang: Lang; t: Strings; game: ScanGame }[] = []
let working = false

function set(next: Partial<State>) {
  state = { ...state, ...next }
  listeners.forEach((listener) => listener())
}

function update(id: string, change: Partial<QuickItem>) {
  set({ items: state.items.map((item) => (item.id === id ? { ...item, ...change } : item)) })
}

function subscribe(listener: () => void) {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

export function getQuickScan(): State {
  return state
}

export function useQuickScan(): State {
  return useSyncExternalStore(subscribe, () => state)
}

function newId() {
  return crypto.randomUUID?.() ?? `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`
}

/** A card found: one more copy of a card already in the list, or a new line. */
function found(id: string, card: CardDetail) {
  const foil = state.items.find((item) => item.id === id)?.foil ?? false
  const same = state.items.find(
    (item) => item.id !== id && item.status === 'matched' && item.card?.card_id === card.card_id && item.foil === foil,
  )
  if (same) {
    set({
      items: state.items
        .filter((item) => item.id !== id)
        .map((item) => (item.id === same.id ? { ...item, quantity: item.quantity + 1 } : item)),
    })
  } else {
    update(id, { status: 'matched', card, candidates: [], error: null })
  }
}

async function work() {
  if (working) return
  working = true
  while (queue.length > 0) {
    const { id, photo, lang, t, game } = queue.shift()!
    try {
      const result = await scanCard(photo, null, lang, undefined, game)
      const code = formatCode(result.code)
      if (result.foil) update(id, { foil: true })
      // Each card counts as one scan for the ads (a photo without a card doesn't).
      if (result.status !== 'unreadable') countScans()
      if (result.status === 'matched' && result.match) {
        found(id, await getCard(result.match.card_id, lang))
      } else if (result.status === 'ambiguous') {
        update(id, { status: 'ambiguous', code, candidates: result.candidates })
      } else if (result.status === 'not_found') {
        update(id, { status: 'not_found', code })
      } else {
        // No card read: often the table between two cards. Not a line, just a hint.
        set({ items: state.items.filter((item) => item.id !== id), missedAt: Date.now() })
      }
    } catch (e) {
      update(id, { status: 'failed', error: errorMessage(t, e) })
    } finally {
      set({ waiting: state.waiting - 1 })
    }
  }
  working = false
}

/** A photo taken by the page: listed at once as "reading…", then answered in turn. */
export function addPhoto(photo: File, thumb: string, lang: Lang, t: Strings, game: ScanGame = 'pokemon'): boolean {
  if (state.taken >= MAX_PHOTOS) return false
  const id = newId()
  set({
    items: [
      { id, thumb, status: 'pending', code: '', card: null, candidates: [], quantity: 1, foil: false, error: null },
      ...state.items,
    ],
    taken: state.taken + 1,
    waiting: state.waiting + 1,
  })
  queue.push({ id, photo, lang, t, game })
  void work()
  return true
}

/** The user picked which card it is, among those with the code read. */
export async function choose(id: string, cardId: string, lang: Lang, t: Strings) {
  update(id, { status: 'pending' })
  try {
    found(id, await getCard(cardId, lang))
  } catch (e) {
    update(id, { status: 'failed', error: errorMessage(t, e) })
  }
}

/** Foil or not, by hand: older foils carry no star. */
export function setItemFoil(id: string, foil: boolean) {
  update(id, { foil })
}

export function setItemQuantity(id: string, quantity: number) {
  if (quantity <= 0) set({ items: state.items.filter((item) => item.id !== id) })
  else update(id, { quantity })
}

/** A new session: the list emptied, the photo count back to zero. */
export function clearQuickScan() {
  queue.length = 0
  set({ items: [], taken: 0, waiting: 0, missedAt: null })
}

/** Cardmarket trend of the normal version (reverse if only that has one); of
 * the foil (Magic's second price line) when `foil`, if it has one. */
export function trendOf(card: CardDetail, foil = false): number | null {
  if (foil && card.prices?.reverse?.trend != null) return card.prices.reverse.trend
  return card.prices?.normal?.trend ?? card.prices?.reverse?.trend ?? null
}

/** Cardmarket low (cheapest offer) of the same version trendOf reads. */
export function lowOf(card: CardDetail, foil = false): number | null {
  if (foil && card.prices?.reverse?.trend != null) return card.prices.reverse.low ?? null
  return card.prices?.normal?.trend != null ? card.prices.normal.low ?? null : card.prices?.reverse?.low ?? null
}

// --- Watching the camera ----------------------------------------------------
//
// The page looks at the video a few times a second, small and in gray, and
// compares each look with the one before (is the scene still enough?) and
// with the one of the last photo (is it something new?). While the scene is
// still it also measures sharpness, and takes the photo at a sharp moment:
// a hand is never perfectly still, so "still" is loose and sharpness decides.

/** The card-shaped guide: the biggest 63×88 box within this share of the picture. */
export const GUIDE = 0.8

/** The guide's size inside a width × height picture. */
export function guideBox(width: number, height: number) {
  const h = Math.min(height * GUIDE, ((width * GUIDE) / 63) * 88)
  return { width: (h / 88) * 63, height: h }
}

/** Width of the step between the video and the tiny look: shrinking in two steps keeps it smooth. */
const MID_WIDTH = 240
/** Width of the looks compared: enough to see a card come and go, blind to small shakes. */
const SAMPLE_WIDTH = 32

export type Look = { gray: Uint8Array; sharpness: number }

function grayOf(data: Uint8ClampedArray, length: number) {
  const gray = new Uint8Array(length)
  for (let i = 0; i < length; i++) {
    gray[i] = (data[i * 4] * 77 + data[i * 4 + 1] * 150 + data[i * 4 + 2] * 29) >> 8
  }
  return gray
}

/** A tiny gray picture of the video's frame, and how sharp the card area is. */
export function look(video: HTMLVideoElement, mid: HTMLCanvasElement, small: HTMLCanvasElement): Look | null {
  if (!video.videoWidth) return null
  mid.width = MID_WIDTH
  mid.height = Math.round((video.videoHeight / video.videoWidth) * MID_WIDTH)
  const midContext = mid.getContext('2d', { willReadFrequently: true })
  if (!midContext) return null
  midContext.drawImage(video, 0, 0, mid.width, mid.height)

  // Sharpness: variance of the Laplacian inside the guide.
  const box = guideBox(mid.width, mid.height)
  const x0 = Math.round((mid.width - box.width) / 2)
  const y0 = Math.round((mid.height - box.height) / 2)
  const w = Math.round(box.width)
  const h = Math.round(box.height)
  const area = grayOf(midContext.getImageData(x0, y0, w, h).data, w * h)
  let sum = 0
  let squares = 0
  let count = 0
  for (let y = 1; y < h - 1; y++) {
    for (let x = 1; x < w - 1; x++) {
      const i = y * w + x
      const value = 4 * area[i] - area[i - 1] - area[i + 1] - area[i - w] - area[i + w]
      sum += value
      squares += value * value
      count++
    }
  }
  const mean = count ? sum / count : 0
  const sharpness = count ? squares / count - mean * mean : 0

  small.width = SAMPLE_WIDTH
  small.height = Math.round((mid.height / mid.width) * SAMPLE_WIDTH)
  const smallContext = small.getContext('2d', { willReadFrequently: true })
  if (!smallContext) return null
  smallContext.drawImage(mid, 0, 0, small.width, small.height)
  const gray = grayOf(smallContext.getImageData(0, 0, small.width, small.height).data, small.width * small.height)
  return { gray, sharpness }
}

/** Mean difference between two looks, 0 (same) to 255. */
export function difference(a: Uint8Array, b: Uint8Array): number {
  if (a.length !== b.length) return 255
  let total = 0
  for (let i = 0; i < a.length; i++) total += Math.abs(a[i] - b[i])
  return total / a.length
}

/**
 * The video's current frame at full size, as a JPEG, and a small picture of
 * what is inside the guide. The frame is copied at once (the sharp moment);
 * only the encoding waits.
 */
export async function capture(video: HTMLVideoElement): Promise<{ photo: File; thumb: string } | null> {
  const canvas = document.createElement('canvas')
  canvas.width = video.videoWidth
  canvas.height = video.videoHeight
  canvas.getContext('2d')?.drawImage(video, 0, 0)

  const { width, height } = guideBox(canvas.width, canvas.height)
  const small = document.createElement('canvas')
  small.width = 112
  small.height = 156
  small
    .getContext('2d')
    ?.drawImage(
      canvas,
      (canvas.width - width) / 2,
      (canvas.height - height) / 2,
      width,
      height,
      0,
      0,
      small.width,
      small.height,
    )
  const thumb = small.toDataURL('image/jpeg', 0.7)

  const blob = await new Promise<Blob | null>((done) => canvas.toBlob(done, 'image/jpeg', 0.92))
  if (!blob) return null
  const time = new Date().toTimeString().slice(0, 8).replaceAll(':', '')
  return { photo: new File([blob], `quick-${time}.jpg`, { type: 'image/jpeg' }), thumb }
}
