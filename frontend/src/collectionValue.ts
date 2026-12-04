// The value over time of the cards in the collection today: for every day of
// the price history, each printing's trend price times its copies, summed.
import type { PricePoint, Variant } from './api/client'
import { priceVariant, type CollectionItem } from './collection'

/** A card in one priced printing, with all its copies in the collection. */
export type Holding = { cardId: string; variant: Variant; quantity: number }

export function holdings(items: CollectionItem[]): Holding[] {
  const byKey = new Map<string, Holding>()
  for (const item of items) {
    const variant = priceVariant(item.variant)
    const key = `${item.cardId}|${variant}`
    const held = byKey.get(key)
    if (held) held.quantity += item.quantity
    else byKey.set(key, { cardId: item.cardId, variant, quantity: item.quantity })
  }
  return [...byKey.values()].sort((a, b) =>
    `${a.cardId}|${a.variant}`.localeCompare(`${b.cardId}|${b.variant}`),
  )
}

export function holdingKey({ cardId, variant }: Holding) {
  return `${cardId}|${variant}`
}

export type ValueSeries = {
  points: PricePoint[]
  /** Holdings with at least one price in the period. */
  priced: number
  /** Holdings without any price in the period: left out of the value. */
  unpriced: number
}

/**
 * Sums the holdings day by day. A card's price on a day without one is its
 * last price before that day, or its first one after (before its first price
 * in the period): so the line doesn't jump when a card is missing a day, or
 * when its history starts later than the others'.
 */
export function valueSeries(
  held: Holding[],
  histories: Map<string, PricePoint[]>,
): ValueSeries {
  const priced = held.filter((holding) => (histories.get(holdingKey(holding))?.length ?? 0) > 0)
  const days = [
    ...new Set(priced.flatMap((holding) => histories.get(holdingKey(holding))!.map((p) => p.date))),
  ].sort()
  const totals = days.map(() => 0)
  for (const holding of priced) {
    const prices = new Map(histories.get(holdingKey(holding))!.map((p) => [p.date, p.price]))
    let price = histories.get(holdingKey(holding))![0].price
    days.forEach((day, index) => {
      price = prices.get(day) ?? price
      totals[index] += price * holding.quantity
    })
  }
  return {
    points: days.map((date, index) => ({ date, price: Math.round(totals[index] * 100) / 100 })),
    priced: priced.length,
    unpriced: held.length - priced.length,
  }
}

/** Runs `tasks` at most `limit` at a time; the results keep the tasks' order. */
export async function inBatches<T>(tasks: (() => Promise<T>)[], limit: number): Promise<T[]> {
  const results: T[] = new Array(tasks.length)
  let next = 0
  async function worker() {
    while (next < tasks.length) {
      const index = next++
      results[index] = await tasks[index]()
    }
  }
  await Promise.all(Array.from({ length: Math.min(limit, tasks.length) }, worker))
  return results
}
