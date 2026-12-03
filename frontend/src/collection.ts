// The user's collection, kept in this browser (localStorage) for now: no
// account yet. Every tab of the app shares it and sees the others' changes.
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
const listeners = new Set<() => void>()
let items: CollectionItem[] = read()

function read(): CollectionItem[] {
  try {
    const saved = JSON.parse(localStorage.getItem(KEY) ?? '[]')
    return Array.isArray(saved) ? saved : []
  } catch {
    return []
  }
}

function save(next: CollectionItem[]) {
  items = next
  try {
    localStorage.setItem(KEY, JSON.stringify(next))
  } catch {
    // Storage full or blocked: the change lasts until the page is closed.
  }
  listeners.forEach((listener) => listener())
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
