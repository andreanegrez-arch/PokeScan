import { useState, type FormEvent } from 'react'
import { AccountError } from '../account'
import type { Condition } from '../api/client'
import type { CollectionItem } from '../collection'
import { formatEuro } from '../format'
import { CONDITION_NAMES, CONDITION_SCALE, useLang, type Strings } from '../i18n'
import { createListing, platformOf } from '../listings'

/**
 * Puts a card of the collection up for sale: the link of the listing already
 * published on Subito.it or Vinted, the asking price and the condition.
 */
export function SellForm({
  item,
  trend,
  onDone,
}: {
  item: CollectionItem
  trend: number | null
  onDone: () => void
}) {
  const { t } = useLang()
  const [url, setUrl] = useState('')
  const [price, setPrice] = useState('')
  const [condition, setCondition] = useState<Condition | ''>(item.condition ?? '')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [done, setDone] = useState(false)

  const platform = platformOf(url)
  const amount = Number(price.replace(',', '.'))
  const validPrice = price.trim() !== '' && Number.isFinite(amount) && amount >= 0.01 && amount <= 100000

  async function submit(event: FormEvent) {
    event.preventDefault()
    if (!validPrice) return
    setBusy(true)
    setError(null)
    try {
      await createListing(item, { url, price: Math.round(amount * 100) / 100, condition: condition || null })
      setDone(true)
    } catch (failure) {
      setError(sellError(t, failure))
    } finally {
      setBusy(false)
    }
  }

  if (done) {
    return (
      <div className="sell-form" role="status">
        <p>✓ {t.listingPublished}</p>
        <button type="button" className="text-button" onClick={onDone}>
          {t.close}
        </button>
      </div>
    )
  }

  return (
    <form className="sell-form" onSubmit={submit}>
      <p className="muted small">{t.sellIntro}</p>
      <label className="sell-url">
        <span>
          {t.listingLink}
          {platform && <span className="muted"> · {t.platforms[platform]}</span>}
        </span>
        <input
          type="url"
          required
          inputMode="url"
          placeholder="https://www.vinted.it/items/…"
          value={url}
          onChange={(event) => setUrl(event.target.value)}
        />
      </label>
      <label>
        <span>{t.askingPrice}</span>
        <input
          type="text"
          required
          inputMode="decimal"
          placeholder={trend != null ? trend.toFixed(2).replace('.', t.locale === 'it-IT' ? ',' : '.') : '0,00'}
          value={price}
          aria-invalid={price.trim() !== '' && !validPrice}
          onChange={(event) => setPrice(event.target.value)}
        />
        {trend != null && <span className="muted small">{t.trendHint(formatEuro(t, trend))}</span>}
      </label>
      <label>
        <span>{t.condition}</span>
        <select value={condition} onChange={(event) => setCondition(event.target.value as Condition | '')}>
          <option value="">{t.conditionUnknown}</option>
          {CONDITION_SCALE.map(([name, short]) => (
            <option key={name} value={name}>
              {short} · {CONDITION_NAMES[name]}
            </option>
          ))}
        </select>
      </label>
      <p className="muted small sell-rules">{t.sellRules}</p>
      <div className="sell-buttons">
        <button type="submit" className="button small" disabled={busy || !validPrice}>
          {busy ? t.publishing : t.publish}
        </button>
        <button type="button" className="text-button" onClick={onDone}>
          {t.cancel}
        </button>
      </div>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
    </form>
  )
}

function sellError(t: Strings, error: unknown): string {
  if (error instanceof AccountError) {
    if (error.status === 401) return t.signInToSell
    if (error.status === 409) return t.listingDuplicate
    if (error.status === 429) return t.tooManyListings
    if (error.status === 422 && error.field === 'url') return t.badListingLink
    if (error.status === 422 && error.field === 'price') return t.badAskingPrice
    if (error.status === 422) return t.listingRejected
  }
  return t.accountUnreachable
}
