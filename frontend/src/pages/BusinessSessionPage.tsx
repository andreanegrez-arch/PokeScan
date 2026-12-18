// One scanning session of the shop: its cards, line by line, editable while
// the session is open, and its exports (CSV, Cardmarket, CardTrader).
import { useCallback, useEffect, useState } from 'react'
import { searchCards, type CardSummary, type Condition } from '../api/client'
import {
  EXPORT_FORMATS,
  addItems,
  changeSession,
  deleteItem,
  deleteSession,
  exportUrl,
  fillPrices,
  getSession,
  setPriceRule,
  updateItem,
  useBusiness,
  type BizItem,
  type BizSession,
  type BizVariant,
  type PriceRule,
} from '../business'
import { LANG_LABELS, useBusinessStrings } from '../businessStrings'
import { CONDITION_SCALE, useLang } from '../i18n'
import { navigate, paths, useTitle } from '../router'
import { businessError } from './BusinessPage'

/** Games the series scan reads today; the others are added by search. */
const SCANNABLE = ['pokemon', 'magic']

/** Search the session's game and add a card with one press (also where the scan doesn't read the game yet). */
function SearchAdd({ game, onAdd }: { game: string; onAdd: (card: CardSummary, foil: boolean) => Promise<void> }) {
  const { b } = useBusinessStrings()
  const { lang } = useLang()
  const [text, setText] = useState('')
  const [foil, setFoil] = useState(false)
  const [results, setResults] = useState<CardSummary[] | null>(null)

  useEffect(() => {
    const q = text.trim()
    if (q.length < 2) {
      setResults(null)
      return
    }
    const controller = new AbortController()
    const timer = setTimeout(() => {
      searchCards(q, lang, 24, controller.signal, game)
        .then((answer) => setResults(answer.results))
        .catch(() => {})
    }, 300)
    return () => {
      clearTimeout(timer)
      controller.abort()
    }
  }, [text, lang, game])

  return (
    <section className="panel biz-card biz-search-add" aria-labelledby="biz-search-add-title">
      <h2 id="biz-search-add-title">{b.searchAddTitle}</h2>
      {!SCANNABLE.includes(game) && <p className="small">{b.scanSoon}</p>}
      <div className="biz-actions">
        <input type="search" className="grow" value={text} placeholder={b.searchAddHint} aria-label={b.searchAddTitle} onChange={(event) => setText(event.target.value)} />
        {game === 'magic' && (
          <label className="small">
            <input type="checkbox" checked={foil} onChange={(event) => setFoil(event.target.checked)} /> {b.searchAddFoil}
          </label>
        )}
      </div>
      {results && (
        <ul className="biz-search-results">
          {results.map((card) => (
            <li key={card.card_id}>
              <button type="button" onClick={() => void onAdd(card, foil)}>
                {card.image_url && <img src={card.image_url} alt="" width={56} loading="lazy" />}
                <span>
                  <strong>{card.name}</strong>
                  <span className="small">
                    {card.set_name} · {card.set_code ? `${card.set_code} ` : ''}
                    {card.local_number}
                    {card.price_eur != null ? ` · ${euro(card.price_eur)}` : ''}
                  </span>
                </span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}

type Loaded = BizSession & { items: BizItem[]; price_rule: PriceRule; prices_date: string | null }

const euro = (value: number | null) => (value == null ? '—' : value.toFixed(2).replace('.', ',') + ' €')

export function BusinessSessionPage({ sessionId }: { sessionId: string }) {
  const { b } = useBusinessStrings()
  const business = useBusiness()
  const [session, setSession] = useState<Loaded | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  useTitle(session?.name ?? b.title)

  const load = useCallback(async () => {
    try {
      setSession(await getSession(sessionId))
    } catch (failure) {
      setError(businessError(b, failure))
    }
  }, [sessionId, b])

  useEffect(() => {
    void load()
  }, [load])

  if (business.status !== 'member') {
    return (
      <section className="page narrow biz">
        <a href={paths.business}>{b.back}</a>
      </section>
    )
  }
  const shop = business.shop
  const closed = session?.closed_at != null

  async function act(action: () => Promise<unknown>) {
    setError(null)
    setNotice(null)
    try {
      await action()
      await load()
    } catch (failure) {
      setError(businessError(b, failure))
    }
  }

  return (
    <section className="page biz">
      <a href={paths.business} className="biz-back">
        ← {b.back}
      </a>
      {session && (
        <>
          <header className="biz-session-head">
            <div>
              <h1>{session.name}</h1>
              <p className="muted">{b.lines(session.lines, session.cards)}</p>
            </div>
            <div className="biz-actions">
              {!closed && SCANNABLE.includes(session.game) && (
                <a className="primary" href={`${paths.quick}?session=${session.id}`}>
                  {b.scanIntoSession}
                </a>
              )}
              <button
                type="button"
                className="button secondary small"
                onClick={() => void act(() => changeSession(session.id, closed ? 'reopen' : 'close'))}
              >
                {closed ? b.reopen : b.close}
              </button>
              {shop.role === 'owner' && (
                <button
                  type="button"
                  className="text-button"
                  onClick={() => {
                    if (confirm(b.deleteConfirm)) {
                      void deleteSession(session.id)
                        .then(() => navigate(paths.business))
                        .catch((failure) => setError(businessError(b, failure)))
                    }
                  }}
                >
                  {b.deleteSession}
                </button>
              )}
            </div>
          </header>

          {!closed && (
            <SearchAdd
              game={session.game}
              onAdd={(card, foil) =>
                act(async () => {
                  await addItems(session.id, [{ card_id: card.card_id, quantity: 1, variant: foil ? 'foil' : 'normal' }])
                  setNotice(b.searchAdded(card.name))
                })
              }
            />
          )}

          <section className="panel biz-card biz-export" aria-labelledby="biz-export-title">
            <h2 id="biz-export-title">{b.export}</h2>
            <div className="biz-actions">
              {EXPORT_FORMATS.map((format) =>
                shop.limits.exports.includes(format) ? (
                  <a key={format} className="button secondary small" href={exportUrl(session.id, format)} download>
                    {b.exportNames[format]}
                  </a>
                ) : (
                  <span key={format} className="button secondary small biz-locked" aria-disabled="true">
                    {b.exportNames[format]} · {b.needsPro}
                  </span>
                ),
              )}
            </div>
            <p className="small">{b.exportNote}</p>
          </section>

          <section className="panel biz-card biz-prices" aria-labelledby="biz-prices-title">
            <h2 id="biz-prices-title">{b.priceRule}</h2>
            <div className="biz-actions">
              <select
                aria-label={b.priceRule}
                value={session.price_rule}
                disabled={shop.role !== 'owner'}
                onChange={(event) => {
                  const rule = event.target.value as PriceRule
                  void act(() => setPriceRule(rule))
                }}
              >
                {(Object.keys(b.priceRules) as PriceRule[]).map((rule) => (
                  <option key={rule} value={rule}>
                    {b.priceRules[rule]}
                  </option>
                ))}
              </select>
              {!closed && session.price_rule !== 'none' && session.items.some((item) => item.price == null) && (
                <button
                  type="button"
                  className="button secondary small"
                  onClick={() => {
                    const rule = session.price_rule as 'trend' | 'low'
                    void act(async () => {
                      const { filled } = await fillPrices(session.id, rule)
                      setNotice(b.filled(filled))
                    })
                  }}
                >
                  {b.fillPrices(b.priceRules[session.price_rule])}
                </button>
              )}
            </div>
            {shop.role !== 'owner' && <p className="small">{b.ownerOnlyRule}</p>}
            <p className="small">{b.marketNote(session.prices_date)}</p>
          </section>

          {closed && <p className="muted">{b.closedNote}</p>}
          {session.items.length === 0 ? (
            <p className="muted">{b.itemsEmpty}</p>
          ) : (
            <div className="biz-table-wrap">
              <table className="biz-table">
                <thead>
                  <tr>
                    <th scope="col">{b.card}</th>
                    <th scope="col">{b.quantity}</th>
                    <th scope="col">{b.language}</th>
                    <th scope="col">{b.version}</th>
                    <th scope="col">{b.condition}</th>
                    <th scope="col">{b.trend}</th>
                    <th scope="col">{b.low}</th>
                    <th scope="col">{b.price}</th>
                    <th scope="col">
                      <span className="visually-hidden">{b.removeLine}</span>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {session.items.map((item) => (
                    <ItemRow
                      key={item.id}
                      item={item}
                      disabled={closed}
                      onChange={(change) => act(() => updateItem(item.id, change))}
                      onDelete={() => act(() => deleteItem(item.id))}
                    />
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </>
      )}
      {notice && (
        <p className="muted" role="status">
          {notice}
        </p>
      )}
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
    </section>
  )
}

type Change = { quantity?: number; lang?: string; variant?: BizVariant; condition?: Condition | null; price?: number | null }

function ItemRow({
  item,
  disabled,
  onChange,
  onDelete,
}: {
  item: BizItem
  disabled: boolean
  onChange: (change: Change) => Promise<void>
  onDelete: () => Promise<void>
}) {
  const { b } = useBusinessStrings()
  const [price, setPrice] = useState(item.price == null ? '' : String(item.price))
  useEffect(() => setPrice(item.price == null ? '' : String(item.price)), [item.price])
  const label = item.name ?? item.card_id

  function savePrice() {
    const text = price.replace(',', '.').trim()
    const value = text === '' ? null : Number(text)
    if (value !== null && (!Number.isFinite(value) || value < 0)) {
      setPrice(item.price == null ? '' : String(item.price))
      return
    }
    if (value !== item.price) void onChange({ price: value })
  }

  return (
    <tr>
      <th scope="row">
        <a href={item.card_id.includes(':') ? undefined : paths.card(item.card_id)}>{label}</a>
        <span className="small">
          {[item.set_name, item.set_code, item.number].filter(Boolean).join(' · ')}
        </span>
      </th>
      <td>
        <input
          type="number"
          min={1}
          max={9999}
          aria-label={`${b.quantity}: ${label}`}
          defaultValue={item.quantity}
          disabled={disabled}
          onBlur={(event) => {
            const value = Number(event.target.value)
            if (Number.isInteger(value) && value >= 1 && value !== item.quantity) void onChange({ quantity: value })
          }}
        />
      </td>
      <td>
        <select
          aria-label={`${b.language}: ${label}`}
          value={item.lang}
          disabled={disabled}
          onChange={(event) => void onChange({ lang: event.target.value })}
        >
          {Object.entries(LANG_LABELS).map(([code, short]) => (
            <option key={code} value={code}>
              {short}
            </option>
          ))}
        </select>
      </td>
      <td>
        <select
          aria-label={`${b.version}: ${label}`}
          value={item.variant}
          disabled={disabled}
          onChange={(event) => void onChange({ variant: event.target.value as BizVariant })}
        >
          {(Object.keys(b.variants) as BizVariant[]).map((variant) => (
            <option key={variant} value={variant}>
              {b.variants[variant]}
            </option>
          ))}
        </select>
      </td>
      <td>
        <select
          aria-label={`${b.condition}: ${label}`}
          value={item.condition ?? ''}
          disabled={disabled}
          onChange={(event) =>
            void onChange({ condition: event.target.value === '' ? null : (event.target.value as Condition) })
          }
        >
          <option value="">{b.conditionNone}</option>
          {CONDITION_SCALE.map(([condition, short]) => (
            <option key={condition} value={condition}>
              {short}
            </option>
          ))}
        </select>
      </td>
      <td className="biz-market">{euro(item.trend)}</td>
      <td className="biz-market">{euro(item.low)}</td>
      <td>
        <input
          inputMode="decimal"
          aria-label={`${b.price}: ${label}`}
          placeholder={item.trend == null ? undefined : String(item.trend)}
          value={price}
          disabled={disabled}
          onChange={(event) => setPrice(event.target.value)}
          onBlur={savePrice}
        />
      </td>
      <td>
        <button
          type="button"
          className="text-button"
          aria-label={`${b.removeLine}: ${label}`}
          disabled={disabled}
          onClick={() => void onDelete()}
        >
          ✕
        </button>
      </td>
    </tr>
  )
}
