// La stanza dei tesori: the personal collection of a shop's owner, kept apart
// from the shop. Same cards and same controls as the collection, in a room of
// its own (porphyry and gold, the cards in arched niches, the most precious one
// on the throne), so that it is never mistaken for the shop's inventory.
import { useState } from 'react'
import { useAccount } from '../account'
import { AccountPanel } from '../components/AccountPanel'
import { CollectionValueChart } from '../components/CollectionValueChart'
import { MyListings } from '../components/MyListings'
import { SellForm } from '../components/SellForm'
import { useCollection, type CollectionItem } from '../collection'
import { errorMessage, formatEuro } from '../format'
import { CONDITION_NAMES, CONDITION_SCALE, useLang } from '../i18n'
import { paths, useTitle } from '../router'
import { useImageFallback } from '../useImageFallback'
import { ItemControls, collectionTotals, downloadCsv, useCollectionPrices } from './CollectionPage'

const SHORT = Object.fromEntries(CONDITION_SCALE)

const WORDS = {
  it: {
    title: 'Stanza dei tesori',
    note: "La tua collezione personale: separata dall'inventario del negozio, la vedi solo tu.",
    treasure: 'Il tesoro vale',
    copies: (n: number) => (n === 1 ? '1 carta' : `${n} carte`),
    spent: (v: string) => `pagate ${v}`,
    throne: 'Il pezzo più prezioso',
    emptyTitle: 'La stanza è ancora vuota',
    empty: 'Le carte che aggiungi alla collezione, dalla scansione o dalla ricerca, vengono esposte qui.',
    ledger: 'Registro del tesoro',
    shop: "L'inventario del negozio è in Cardoscope Business.",
    shopLink: "Vai all'inventario",
    each: 'cad.',
  },
  en: {
    title: 'Treasure room',
    note: "Your personal collection: kept apart from the shop's inventory, only you see it.",
    treasure: 'The treasure is worth',
    copies: (n: number) => (n === 1 ? '1 card' : `${n} cards`),
    spent: (v: string) => `paid ${v}`,
    throne: 'The most precious piece',
    emptyTitle: 'The room is still empty',
    empty: 'The cards you add to your collection, from a scan or a search, are shown here.',
    ledger: 'Ledger of the treasure',
    shop: "The shop's inventory is in Cardoscope Business.",
    shopLink: 'Go to the inventory',
    each: 'each',
  },
}

export function TreasuryPage() {
  const { lang, t } = useLang()
  const w = WORDS[lang === 'en' ? 'en' : 'it']
  useTitle(w.title)
  const items = useCollection()
  const account = useAccount()
  const { data, error, loading, trend } = useCollectionPrices(items)
  const { copies, value, spent, paidValue, hasPaid } = collectionTotals(items, trend)
  // The most precious first: the room shows its treasure in order of value.
  const byValue = [...items].sort(
    (a, b) => (trend(b) ?? -1) * b.quantity - (trend(a) ?? -1) * a.quantity || b.addedAt.localeCompare(a.addedAt),
  )

  return (
    <section className={`treasury${loading ? ' stale' : ''}`} aria-labelledby="treasury-title">
      <header className="treasury-hall">
        <svg className="treasury-pediment" viewBox="0 0 600 70" preserveAspectRatio="none" aria-hidden="true">
          <path d="M8 66 L300 6 L592 66" fill="none" stroke="currentColor" strokeWidth="1.5" vectorEffect="non-scaling-stroke" />
          <path d="M40 66 L300 18 L560 66" fill="none" stroke="currentColor" strokeWidth="1" opacity=".5" vectorEffect="non-scaling-stroke" />
        </svg>
        <h1 id="treasury-title" className="treasury-inscription">{w.title}</h1>
        <p className="treasury-note">{w.note}</p>
        {items.length > 0 && (
          <div className="treasury-worth">
            <span className="treasury-worth-label">{w.treasure}</span>
            <span className="treasury-worth-value">{data ? formatEuro(t, value) : '…'}</span>
            <span className="treasury-worth-sub">
              {w.copies(copies)}
              {hasPaid && <> · {w.spent(formatEuro(t, spent))}</>}
              {hasPaid && data && (
                <span className={paidValue >= 0 ? 'gain' : 'loss'} title={t.gainLossNote}>
                  {' '}
                  · {paidValue >= 0 ? '+' : '−'}
                  {formatEuro(t, Math.abs(paidValue))}
                </span>
              )}
            </span>
          </div>
        )}
      </header>

      {error != null && (
        <p className="treasury-alert" role="alert">
          {errorMessage(t, error)}
        </p>
      )}

      {items.length === 0 ? (
        <div className="treasury-empty">
          <div className="treasury-niche ghost" aria-hidden="true" />
          <h2>{w.emptyTitle}</h2>
          <p>{w.empty}</p>
          <p>
            <a className="button" href={paths.scan}>
              {t.navScan}
            </a>{' '}
            <a className="button secondary" href={paths.search()}>
              {t.navSearch}
            </a>
          </p>
        </div>
      ) : (
        <ol className="treasury-gallery">
          {byValue.map((item, index) => (
            <Niche
              key={item.id}
              item={item}
              unit={trend(item)}
              priced={data !== undefined}
              throne={index === 0 && trend(item) != null}
              throneLabel={w.throne}
              each={w.each}
              canSell={account.status === 'signed-in'}
            />
          ))}
        </ol>
      )}

      <div className="treasury-ledger">
        {items.length > 0 && (
          <>
            <div className="panel-head">
              <h2>{w.ledger}</h2>
              <button type="button" className="button secondary small" onClick={() => downloadCsv(t, items, trend)}>
                {t.exportCsv}
              </button>
            </div>
            <CollectionValueChart items={items} />
            <p className="small">{t.valueNote}</p>
          </>
        )}
        <AccountPanel />
        {account.status !== 'signed-in' && <p className="small">{t.collectionLocal}</p>}
        {account.status === 'signed-in' && <MyListings />}
        <p className="small treasury-shop">
          {w.shop} <a href={paths.bizInventory}>{w.shopLink}</a>
        </p>
      </div>
    </section>
  )
}

function Niche({
  item,
  unit,
  priced,
  throne,
  throneLabel,
  each,
  canSell,
}: {
  item: CollectionItem
  unit: number | null
  priced: boolean
  throne: boolean
  throneLabel: string
  each: string
  canSell: boolean
}) {
  const { t } = useLang()
  const [selling, setSelling] = useState(false)
  const image = useImageFallback(item.imageUrl, item.imageFallbackUrl)
  const total = unit != null ? unit * item.quantity : null
  return (
    <li className={throne ? 'treasury-piece throne' : 'treasury-piece'}>
      {throne && <p className="treasury-throne-label">{throneLabel}</p>}
      <a className="treasury-niche" href={paths.card(item.cardId)} tabIndex={-1} aria-hidden="true">
        {image.src && <img src={image.src} alt="" loading="lazy" onError={image.onError} />}
        {item.quantity > 1 && <span className="treasury-count">×{item.quantity}</span>}
      </a>
      <div className="treasury-plinth">
        <a className="treasury-name" href={paths.card(item.cardId)}>
          {item.name}
        </a>
        <span className="treasury-meta">
          {item.setName} · {item.number} · {t.variants[item.variant] ?? item.variant}
          {item.condition && <abbr title={CONDITION_NAMES[item.condition]}> · {SHORT[item.condition]}</abbr>}
        </span>
        <span className="treasury-value">
          {priced ? (total != null ? formatEuro(t, total) : '—') : '…'}
          {priced && unit != null && item.quantity > 1 && <small> ({formatEuro(t, unit)} {each})</small>}
        </span>
        {item.purchasePrice != null && (
          <span className="treasury-meta">
            {t.paid} {formatEuro(t, item.purchasePrice)}
          </span>
        )}
        <ItemControls item={item} canSell={canSell && !selling} onSell={() => setSelling(true)} />
      </div>
      {selling && (
        <div className="treasury-sell">
          <SellForm item={item} trend={unit} onDone={() => setSelling(false)} />
        </div>
      )}
    </li>
  )
}
