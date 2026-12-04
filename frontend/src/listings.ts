// Listings: cards of the collection for sale on Subito.it, Vinted or Cardmarket, through
// the account service. The sale happens on those sites; Cardoscope keeps the
// link, the price and the condition the seller gives.
import { useSyncExternalStore } from 'react'
import { request } from './account'
import type { Condition } from './api/client'
import type { CollectionItem } from './collection'

export type Platform = 'subito' | 'vinted' | 'cardmarket'
export type ListingStatus = 'active' | 'expired' | 'sold' | 'removed' | 'hidden'
export type ReportReason = 'not_for_sale' | 'wrong_card' | 'scam' | 'offensive' | 'other'
export const REPORT_REASONS: ReportReason[] = ['not_for_sale', 'wrong_card', 'scam', 'offensive', 'other']

export type Listing = {
  id: string
  card_id: string
  platform: Platform
  url: string
  price: number
  condition: Condition | null
  variant: string
  /** Unix seconds. */
  created_at: number
  expires_at: number
  status: ListingStatus
  mine: boolean
  /** Card page only: this user has reported it. */
  reported?: boolean
  /** "My listings" only. */
  card?: { name: string; set_name: string; number: string }
}

// Changes made here tell the lists on screen to load again.
let version = 0
const listeners = new Set<() => void>()

function changed() {
  version += 1
  listeners.forEach((listener) => listener())
}

/** Goes up after every change: put it in the key of the lists' requests. */
export function useListingsVersion(): number {
  return useSyncExternalStore(
    (listener) => {
      listeners.add(listener)
      return () => listeners.delete(listener)
    },
    () => version,
  )
}

/** The site of a pasted link, to name it before sending (the server checks it again). */
export function platformOf(url: string): Platform | null {
  try {
    const host = new URL(url.trim()).hostname.toLowerCase()
    if (host === 'subito.it' || host.endsWith('.subito.it')) return 'subito'
    if (/(^|\.)vinted\.[a-z.]+$/.test(host)) return 'vinted'
    if (host === 'cardmarket.com' || host === 'www.cardmarket.com') return 'cardmarket'
  } catch {
    // Not a link (yet).
  }
  return null
}

export async function cardListings(cardId: string) {
  const { listings } = await request<{ listings: Listing[] }>(
    'GET',
    `/listings?card_id=${encodeURIComponent(cardId)}`,
  )
  return listings
}

export async function myListings() {
  const { listings } = await request<{ listings: Listing[] }>('GET', '/listings/mine')
  return listings
}

export async function createListing(
  item: CollectionItem,
  sale: { url: string; price: number; condition: Condition | null },
) {
  const listing = await request<Listing>('POST', '/listings', {
    card: { card_id: item.cardId, name: item.name, set_name: item.setName, number: item.number },
    url: sale.url.trim(),
    price: sale.price,
    condition: sale.condition,
    variant: item.variant,
  })
  changed()
  return listing
}

export async function changeListing(id: string, action: 'renew' | 'sold' | 'remove') {
  await request('POST', `/listings/${id}/${action}`)
  changed()
}

export async function reportListing(id: string, reason: ReportReason) {
  await request('POST', `/listings/${id}/report`, { reason })
  changed()
}
