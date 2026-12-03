import { useState, type FormEvent } from 'react'
import type { CardDetail, Condition, ConditionEstimate } from '../api/client'
import { addToCollection, useCollection } from '../collection'
import { CONDITION_NAMES, CONDITION_SCALE, useLang } from '../i18n'
import { paths } from '../router'

/**
 * How many copies of this card the collection holds, and a form to add one.
 * After a scan, the condition starts from the estimate of the photos.
 */
export function AddToCollection({
  card,
  scanned,
}: {
  card: CardDetail
  scanned: ConditionEstimate | null
}) {
  const { t } = useLang()
  const items = useCollection()
  const owned = items
    .filter((item) => item.cardId === card.card_id)
    .reduce((total, item) => total + item.quantity, 0)

  const variants = card.variants.length > 0 ? card.variants : ['normal']
  const scannedCondition = scanned?.estimate ?? null
  const [variant, setVariant] = useState(variants[0])
  const [condition, setCondition] = useState<Condition | ''>(scannedCondition ?? '')
  const [quantity, setQuantity] = useState('1')
  const [price, setPrice] = useState('')
  const [added, setAdded] = useState(false)

  const copies = Math.max(1, Math.floor(Number(quantity) || 1))
  const paid = price.trim() === '' ? null : Number(price.replace(',', '.'))
  const validPrice = paid === null || (Number.isFinite(paid) && paid >= 0)

  function submit(event: FormEvent) {
    event.preventDefault()
    if (!validPrice) return
    addToCollection(card, {
      variant,
      condition: condition || null,
      quantity: copies,
      purchasePrice: paid,
    })
    setQuantity('1')
    setPrice('')
    setAdded(true)
  }

  return (
    <section className="panel" aria-labelledby="collection-add-title">
      <div className="panel-head">
        <h2 id="collection-add-title">{t.addTitle}</h2>
        {owned > 0 && (
          <a className="small" href={paths.collection}>
            {t.seeCollection}
          </a>
        )}
      </div>
      <p className="muted">{t.ownedCount(owned)}</p>

      <form className="add-form" onSubmit={submit} onChange={() => setAdded(false)}>
        {variants.length > 1 && (
          <label>
            <span>{t.variant}</span>
            <select value={variant} onChange={(event) => setVariant(event.target.value)}>
              {variants.map((name) => (
                <option key={name} value={name}>
                  {t.variants[name] ?? name}
                </option>
              ))}
            </select>
          </label>
        )}
        <label>
          <span>
            {t.condition}
            {scannedCondition && condition === scannedCondition && (
              <span className="muted"> · {t.fromScan}</span>
            )}
          </span>
          <select
            value={condition}
            onChange={(event) => setCondition(event.target.value as Condition | '')}
          >
            <option value="">{t.conditionUnknown}</option>
            {CONDITION_SCALE.map(([name, short]) => (
              <option key={name} value={name}>
                {short} · {CONDITION_NAMES[name]}
              </option>
            ))}
          </select>
        </label>
        <label>
          <span>{t.quantity}</span>
          <input
            type="number"
            min={1}
            step={1}
            inputMode="numeric"
            value={quantity}
            onChange={(event) => setQuantity(event.target.value)}
          />
        </label>
        <label>
          <span>
            {t.purchasePrice} <span className="muted">· {t.optional}</span>
          </span>
          <input
            type="text"
            inputMode="decimal"
            placeholder="0,00"
            value={price}
            aria-invalid={!validPrice}
            onChange={(event) => setPrice(event.target.value)}
          />
        </label>
        <button type="submit" className="button" disabled={!validPrice}>
          {t.addToCollection}
        </button>
      </form>
      {added && (
        <p className="added" role="status">
          ✓ {t.added}
        </p>
      )}
    </section>
  )
}
