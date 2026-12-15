import { useState } from 'react'
import { useAccount } from '../account'
import { getCard, type CardPrices } from '../api/client'
import { AccountPanel } from '../components/AccountPanel'
import { CollectionValueChart } from '../components/CollectionValueChart'
import { MyListings } from '../components/MyListings'
import { SellForm } from '../components/SellForm'
import {
  priceVariant,
  removeFromCollection,
  setQuantity,
  useCollection,
  type CollectionItem,
} from '../collection'
import { errorMessage, formatEuro } from '../format'
import { CONDITION_NAMES, CONDITION_SCALE, useLang, type Strings } from '../i18n'
import { paths, useTitle } from '../router'
import { useApi } from '../useApi'
import { useImageFallback } from '../useImageFallback'

const SHORT = Object.fromEntries(CONDITION_SCALE)

/** Today's Cardmarket prices of the cards in a collection, fetched again when a card is added or removed. */
export function useCollectionPrices(items: CollectionItem[]) {
  const { lang } = useLang()
  const cardIds = [...new Set(items.map((item) => item.cardId))].sort()
  const { data, error, loading } = useApi(
    cardIds.length > 0 ? `${lang}|${cardIds.join(',')}` : null,
    async (signal) => {
      const cards = await Promise.all(cardIds.map((id) => getCard(id, lang, signal)))
      return new Map(cards.map((card) => [card.card_id, card.prices]))
    },
  )
  const trend = (item: CollectionItem) => trendOf(data?.get(item.cardId), item.variant)
  return { data, error, loading, trend }
}

/** Copies, market value, what was paid and the difference on the cards with a price paid. */
export function collectionTotals(items: CollectionItem[], trend: (item: CollectionItem) => number | null) {
  const copies = items.reduce((total, item) => total + item.quantity, 0)
  let value = 0
  let spent = 0
  let paidValue = 0
  for (const item of items) {
    const unit = trend(item)
    if (unit != null) value += unit * item.quantity
    if (item.purchasePrice != null) {
      spent += item.purchasePrice * item.quantity
      if (unit != null) paidValue += (unit - item.purchasePrice) * item.quantity
    }
  }
  return { copies, value, spent, paidValue, hasPaid: items.some((item) => item.purchasePrice != null) }
}

/** The cards saved on this device, their value at today's Cardmarket prices, and a CSV export. */
export function CollectionPage() {
  const { t } = useLang()
  useTitle(t.collectionTitle)
  const items = useCollection()
  const account = useAccount()
  const { data, error, loading, trend } = useCollectionPrices(items)

  if (items.length === 0) {
    return (
      <section className="page narrow">
        <h1>{t.collectionTitle}</h1>
        <AccountPanel />
        <p className="muted">{t.collectionEmpty}</p>
        <p>
          <a className="button" href={paths.scan}>
            {t.navScan}
          </a>{' '}
          <a className="button secondary" href={paths.search()}>
            {t.navSearch}
          </a>
        </p>
      </section>
    )
  }

  const { copies, value, spent, paidValue, hasPaid } = collectionTotals(items, trend)
  const sorted = [...items].sort((a, b) => b.addedAt.localeCompare(a.addedAt))

  return (
    <section className={`page collection-page${loading ? ' stale' : ''}`}>
      <div className="panel-head">
        <h1>{t.collectionTitle}</h1>
        <button
          type="button"
          className="button secondary small"
          onClick={() => downloadCsv(t, items, trend)}
        >
          {t.exportCsv}
        </button>
      </div>
      <AccountPanel />
      {account.status !== 'signed-in' && <p className="muted small">{t.collectionLocal}</p>}

      <dl className="stats">
        <div className="stat">
          <dt>{t.cardsCount}</dt>
          <dd>{copies}</dd>
        </div>
        <div className="stat main">
          <dt>{t.marketValue}</dt>
          <dd>{data ? formatEuro(t, value) : '…'}</dd>
        </div>
        {hasPaid && (
          <div className="stat">
            <dt>{t.spent}</dt>
            <dd>{formatEuro(t, spent)}</dd>
          </div>
        )}
        {hasPaid && data && (
          <div className="stat" title={t.gainLossNote}>
            <dt>{t.gainLoss}</dt>
            <dd className={paidValue >= 0 ? 'gain' : 'loss'}>
              {paidValue >= 0 ? '+' : '−'}
              {formatEuro(t, Math.abs(paidValue))}
            </dd>
          </div>
        )}
      </dl>
      {error != null && (
        <p className="error" role="alert">
          {errorMessage(t, error)}
        </p>
      )}
      {loading && !data && <p className="muted small">{t.pricesLoading}</p>}

      <CollectionValueChart items={items} />

      <ul className="collection-list">
        {sorted.map((item) => (
          <Row
            key={item.id}
            item={item}
            unit={trend(item)}
            priced={data !== undefined}
            canSell={account.status === 'signed-in'}
          />
        ))}
      </ul>
      <p className="muted small">{t.valueNote}</p>
      {account.status === 'signed-in' && <MyListings />}
    </section>
  )
}

function Row({
  item,
  unit,
  priced,
  canSell,
}: {
  item: CollectionItem
  unit: number | null
  priced: boolean
  canSell: boolean
}) {
  const { t } = useLang()
  const [selling, setSelling] = useState(false)
  const image = useImageFallback(item.imageUrl, item.imageFallbackUrl)
  const price = (value: number | null) => (value != null ? formatEuro(t, value) : '—')
  return (
    <li className="collection-item">
      <a className="collection-thumb" href={paths.card(item.cardId)} tabIndex={-1} aria-hidden="true">
        {image.src && <img src={image.src} alt="" loading="lazy" onError={image.onError} />}
      </a>
      <div className="collection-main">
        <a className="collection-name" href={paths.card(item.cardId)}>
          {item.name}
        </a>
        <span className="muted small">
          {item.setName} · {item.number}
        </span>
        <span className="collection-tags">
          <span className="badge">{t.variants[item.variant] ?? item.variant}</span>
          {item.condition && (
            <span className="badge" title={CONDITION_NAMES[item.condition]}>
              {SHORT[item.condition]}
            </span>
          )}
        </span>
      </div>
      <dl className="collection-prices">
        <div>
          <dt>{t.unitPrice}</dt>
          <dd>{priced ? price(unit) : '…'}</dd>
        </div>
        <div>
          <dt>{t.value}</dt>
          <dd>{priced ? price(unit != null ? unit * item.quantity : null) : '…'}</dd>
        </div>
        {item.purchasePrice != null && (
          <div>
            <dt>{t.paid}</dt>
            <dd>{formatEuro(t, item.purchasePrice)}</dd>
          </div>
        )}
      </dl>
      <ItemControls item={item} canSell={canSell && !selling} onSell={() => setSelling(true)} />
      {selling && (
        <div className="collection-sell">
          <SellForm item={item} trend={unit} onDone={() => setSelling(false)} />
        </div>
      )}
    </li>
  )
}

/** One card's quantity, remove and sell: the same in the collection and in the treasure room. */
export function ItemControls({ item, canSell, onSell }: { item: CollectionItem; canSell: boolean; onSell: () => void }) {
  const { t } = useLang()
  return (
    <div className="collection-actions">
      <div className="stepper" role="group" aria-label={t.quantity}>
        <button
          type="button"
          aria-label={t.less}
          onClick={() =>
            item.quantity > 1
              ? setQuantity(item.id, item.quantity - 1)
              : confirm(t.removeConfirm(item.name)) && removeFromCollection(item.id)
          }
        >
          −
        </button>
        <output aria-live="polite">{item.quantity}</output>
        <button type="button" aria-label={t.more} onClick={() => setQuantity(item.id, item.quantity + 1)}>
          +
        </button>
      </div>
      <button
        type="button"
        className="text-button"
        onClick={() => confirm(t.removeConfirm(item.name)) && removeFromCollection(item.id)}
      >
        {t.remove}
      </button>
      {canSell && (
        <button type="button" className="text-button" onClick={onSell}>
          {t.sell}
        </button>
      )}
    </div>
  )
}

export function trendOf(prices: CardPrices | null | undefined, variant: string): number | null {
  return prices?.[priceVariant(variant)]?.trend ?? null
}

function csvCell(value: string | number | null): string {
  if (value == null) return ''
  const text = String(value)
  return /[",;\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text
}

/** Semicolons and a BOM, so Excel opens it in columns with the accents right. */
export function downloadCsv(
  t: Strings,
  items: CollectionItem[],
  trend: (item: CollectionItem) => number | null,
) {
  const rows = items.map((item) => {
    const unit = trend(item)
    return [
      item.cardId,
      item.name,
      item.setName,
      item.number,
      item.variant,
      item.condition ? SHORT[item.condition] : null,
      item.quantity,
      item.purchasePrice,
      unit,
      unit != null ? Math.round(unit * item.quantity * 100) / 100 : null,
      item.addedAt.slice(0, 10),
    ]
  })
  const decimal = (value: string | number | null) =>
    typeof value === 'number' && t.locale === 'it-IT' ? String(value).replace('.', ',') : value
  const csv = [t.csvHeaders, ...rows]
    .map((row) => row.map((cell) => csvCell(decimal(cell))).join(';'))
    .join('\r\n')
  const url = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8' }))
  const link = document.createElement('a')
  link.href = url
  link.download = `cardoscope-${new Date().toISOString().slice(0, 10)}.csv`
  link.click()
  URL.revokeObjectURL(url)
}
