// Quick scan: many cards in a row with the camera, fronts only.
//
// The page (pages/QuickScanPage.tsx) watches the camera and takes a photo by
// itself each time a new card is held still. Every photo goes to the same
// POST /scan as a single scan (code read, then confirmed or corrected by the
// illustrations' fingerprints), one at a time. Results build up a list that
// stays here while the user looks at a card and comes back.
import { useSyncExternalStore } from 'react'
import { getCard, scanCard, type CardDetail, type CardSummary, type Lang } from './api/client'
import { errorMessage, formatCode } from './format'
import type { Strings } from './i18n'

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
const queue: { id: string; photo: File; lang: Lang; t: Strings }[] = []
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
  const same = state.items.find((item) => item.id !== id && item.status === 'matched' && item.card?.card_id === card.card_id)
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
    const { id, photo, lang, t } = queue.shift()!
    try {
      const result = await scanCard(photo, null, lang)
      const code = formatCode(result.code)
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
export function addPhoto(photo: File, thumb: string, lang: Lang, t: Strings): boolean {
  if (state.taken >= MAX_PHOTOS) return false
  const id = newId()
  set({
    items: [
      { id, thumb, status: 'pending', code: '', card: null, candidates: [], quantity: 1, error: null },
      ...state.items,
    ],
    taken: state.taken + 1,
    waiting: state.waiting + 1,
  })
  queue.push({ id, photo, lang, t })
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

export function setItemQuantity(id: string, quantity: number) {
  if (quantity <= 0) set({ items: state.items.filter((item) => item.id !== id) })
  else update(id, { quantity })
}

/** A new session: the list emptied, the photo count back to zero. */
export function clearQuickScan() {
  queue.length = 0
  set({ items: [], taken: 0, waiting: 0, missedAt: null })
}

/** Cardmarket trend of the normal version (reverse if only that has one). */
export function trendOf(card: CardDetail): number | null {
  return card.prices?.normal?.trend ?? card.prices?.reverse?.trend ?? null
}

// --- Watching the camera ----------------------------------------------------
//
// The page samples the video a few times a second, very small and in gray,
// and compares each sample with the one before (is the scene still?) and
// with the one of the last photo (is it something new?). A photo is taken
// when the scene has been still for a moment and differs from the last photo.

/** Width of the samples compared: enough to see a card move, cheap to compute. */
export const SAMPLE_WIDTH = 64

/** A gray, SAMPLE_WIDTH wide picture of the video's current frame. */
export function sample(video: HTMLVideoElement, canvas: HTMLCanvasElement): Uint8Array | null {
  if (!video.videoWidth) return null
  const width = SAMPLE_WIDTH
  const height = Math.round((video.videoHeight / video.videoWidth) * width)
  canvas.width = width
  canvas.height = height
  const context = canvas.getContext('2d', { willReadFrequently: true })
  if (!context) return null
  context.drawImage(video, 0, 0, width, height)
  const { data } = context.getImageData(0, 0, width, height)
  const gray = new Uint8Array(width * height)
  for (let i = 0; i < gray.length; i++) {
    gray[i] = (data[i * 4] * 77 + data[i * 4 + 1] * 150 + data[i * 4 + 2] * 29) >> 8
  }
  return gray
}

/** Mean difference between two samples, 0 (same) to 255. */
export function difference(a: Uint8Array, b: Uint8Array): number {
  if (a.length !== b.length) return 255
  let total = 0
  for (let i = 0; i < a.length; i++) total += Math.abs(a[i] - b[i])
  return total / a.length
}

/** The video's current frame at full size, as a JPEG, and a small picture of it. */
export async function capture(video: HTMLVideoElement): Promise<{ photo: File; thumb: string } | null> {
  const canvas = document.createElement('canvas')
  canvas.width = video.videoWidth
  canvas.height = video.videoHeight
  canvas.getContext('2d')?.drawImage(video, 0, 0)
  const blob = await new Promise<Blob | null>((done) => canvas.toBlob(done, 'image/jpeg', 0.92))
  if (!blob) return null

  // The thumbnail shows what is inside the card-shaped guide (.camera-guide).
  const height = Math.min(video.videoHeight * 0.86, ((video.videoWidth * 0.92) / 63) * 88)
  const width = (height / 88) * 63
  const small = document.createElement('canvas')
  small.width = 112
  small.height = 156
  small
    .getContext('2d')
    ?.drawImage(
      video,
      (video.videoWidth - width) / 2,
      (video.videoHeight - height) / 2,
      width,
      height,
      0,
      0,
      small.width,
      small.height,
    )
  const time = new Date().toTimeString().slice(0, 8).replaceAll(':', '')
  return {
    photo: new File([blob], `quick-${time}.jpg`, { type: 'image/jpeg' }),
    thumb: small.toDataURL('image/jpeg', 0.7),
  }
}
