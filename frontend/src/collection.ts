// The user's collection, kept in this browser (localStorage). Every tab of the
// app shares it and sees the others' changes. When signed in, account.ts also
// saves it online: a change made here is "dirty" until the server has it.
import { useSyncExternalStore } from 'react'
import type { CardDetail, Condition, Variant } from './api/client'
import { cardNumber } from './format'

export type CollectionItem = {
  id: string
  cardId: string
  // A copy of what the list shows, so it doesn't need the API to draw itself.
  name: string
  setName: string
  number: string
  imageUrl: string | null
  imageFallbackUrl: string | null
  /** As printed: 'normal', 'reverse', 'holo', 'firstEdition'… */
  variant: string
  condition: Condition | null
  quantity: number
  /** Paid for one copy, in euros. */
  purchasePrice: number | null
  /** ISO date and time. */
  addedAt: string
}

export type NewItem = Pick<CollectionItem, 'variant' | 'condition' | 'quantity' | 'purchasePrice'>

const KEY = 'cardoscope.collection.v1'
const DIRTY_KEY = 'cardoscope.collection.dirty'
const listeners = new Set<() => void>()
let items: CollectionItem[] = read()
let onUserChange: (() => void) | null = null
/** Counts the user's changes: a save online is current only if none came after it. */
let version = 0

function read(): CollectionItem[] {
  try {
    const saved = JSON.parse(localStorage.getItem(KEY) ?? '[]')
    return Array.isArray(saved) ? saved : []
  } catch {
    return []
  }
}

function store(next: CollectionItem[]) {
  items = next
  try {
    localStorage.setItem(KEY, JSON.stringify(next))
  } catch {
    // Storage full or blocked: the change lasts until the page is closed.
  }
  listeners.forEach((listener) => listener())
}

/** A change made by the user: to be saved online too. */
function save(next: CollectionItem[]) {
  version += 1
  setDirty(true)
  store(next)
  onUserChange?.()
}

function setDirty(dirty: boolean) {
  try {
    if (dirty) localStorage.setItem(DIRTY_KEY, '1')
    else localStorage.removeItem(DIRTY_KEY)
  } catch {
    // Not remembered: at worst the next start loads the online copy.
  }
}

export function isDirty(): boolean {
  try {
    return localStorage.getItem(DIRTY_KEY) === '1'
  } catch {
    return false
  }
}

export function getItems(): CollectionItem[] {
  return items
}

export function getVersion(): number {
  return version
}

/** The online copy is up to date, as of the user's change number `savedVersion`. */
export function markSaved(savedVersion: number) {
  if (savedVersion === version) setDirty(false)
}

/** Replaces the collection with a copy that is already saved online (or empties it). */
export function replaceCollection(next: CollectionItem[]) {
  setDirty(false)
  store(next)
}

/** Called after each change the user makes (account.ts saves it online). */
export function onCollectionChange(handler: (() => void) | null) {
  onUserChange = handler
}

// A change made in another tab.
window.addEventListener('storage', (event) => {
  if (event.key !== KEY) return
  items = read()
  listeners.forEach((listener) => listener())
})

function subscribe(listener: () => void) {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

export function useCollection(): CollectionItem[] {
  return useSyncExternalStore(subscribe, () => items)
}

function newId() {
  // randomUUID needs HTTPS (or localhost): over plain HTTP on the LAN it's missing.
  return crypto.randomUUID?.() ?? `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`
}

/** The same copy again (same version, condition and price) adds to its quantity. */
export function addToCollection(card: CardDetail, entry: NewItem) {
  const same = items.find(
    (item) =>
      item.cardId === card.card_id &&
      item.variant === entry.variant &&
      item.condition === entry.condition &&
      item.purchasePrice === entry.purchasePrice,
  )
  if (same) {
    setQuantity(same.id, same.quantity + entry.quantity)
    return
  }
  save([
    ...items,
    {
      ...entry,
      id: newId(),
      cardId: card.card_id,
      name: card.name,
      setName: card.set_name,
      number: cardNumber(card),
      imageUrl: card.image_url,
      imageFallbackUrl: card.image_fallback_url ?? null,
      addedAt: new Date().toISOString(),
    },
  ])
}

/** 0 or less removes the item. */
export function setQuantity(id: string, quantity: number) {
  save(
    quantity > 0
      ? items.map((item) => (item.id === id ? { ...item, quantity } : item))
      : items.filter((item) => item.id !== id),
  )
}

export function removeFromCollection(id: string) {
  save(items.filter((item) => item.id !== id))
}

/** Cardmarket prices only "normal" and "reverse": the other printings go with normal. */
export function priceVariant(variant: string): Variant {
  return variant === 'reverse' ? 'reverse' : 'normal'
}
