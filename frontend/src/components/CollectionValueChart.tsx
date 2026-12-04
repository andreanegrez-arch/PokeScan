import { useMemo, useState } from 'react'
import { getPriceHistory, type PricePoint } from '../api/client'
import type { CollectionItem } from '../collection'
import { holdingKey, holdings, inBatches, valueSeries } from '../collectionValue'
import { errorMessage, formatDay, formatEuro, formatPercent } from '../format'
import { useLang } from '../i18n'
import { useApi } from '../useApi'
import { LineChart, RANGES } from './PriceChart'
import { Segmented } from './Segmented'

// Requests at the same time: one per card, so a big collection doesn't flood the server.
const PARALLEL = 6

/** The value of the cards in the collection today, day by day, at Cardmarket trend prices. */
export function CollectionValueChart({ items }: { items: CollectionItem[] }) {
  const { t } = useLang()
  const [days, setDays] = useState(90)
  const held = useMemo(() => holdings(items), [items])
  // Quantities change nothing to fetch: only which cards and printings.
  const keys = held.map(holdingKey).join(',')

  const { data, error, loading } = useApi(keys ? `${days}|${keys}` : null, async (signal) => {
    const histories = await inBatches(
      held.map((holding) => () => getPriceHistory(holding.cardId, holding.variant, days, signal)),
      PARALLEL,
    )
    return new Map(histories.map((history, i) => [holdingKey(held[i]), history.points]))
  })
  const series = useMemo(() => (data ? valueSeries(held, data) : null), [data, held])

  let body
  if (error) body = <p className="error">{errorMessage(t, error)}</p>
  else if (!series) body = <p className="muted">{t.loading}</p>
  else if (series.points.length === 0) body = <p className="muted">{t.noHistory}</p>
  else if (series.points.length === 1) {
    const [{ date, price }] = series.points
    body = <p className="muted">{t.onePoint(formatEuro(t, price), formatDay(t, date))}</p>
  } else {
    body = (
      <>
        <Change points={series.points} />
        <LineChart
          points={series.points}
          days={days}
          valueName={t.value}
          describe={t.valueChartLabel}
        />
      </>
    )
  }

  return (
    <section className="panel chart-panel" aria-labelledby="value-history-title">
      <div className="panel-head">
        <h2 id="value-history-title">{t.valueHistory}</h2>
        <Segmented
          label={t.period}
          options={RANGES.map((value) => ({ value, label: t.ranges[value] }))}
          value={days}
          onChange={setDays}
        />
      </div>
      <div className={`chart-body${loading && data ? ' stale' : ''}`} aria-busy={loading}>
        {body}
      </div>
      <p className="muted small">
        {t.valueHistoryNote}
        {series && !loading && series.unpriced > 0 && ` ${t.unpricedCards(series.unpriced)}`}
      </p>
    </section>
  )
}

/** How much the value moved from the first to the last day shown. */
function Change({ points }: { points: PricePoint[] }) {
  const { t } = useLang()
  const first = points[0].price
  const last = points[points.length - 1].price
  const diff = Math.round((last - first) * 100) / 100
  const sign = diff > 0 ? '+' : diff < 0 ? '−' : ''
  const percent = first > 0 ? ` (${sign}${formatPercent(t, Math.abs(diff / first) * 100)})` : ''
  return (
    <p className="value-change">
      <strong className={diff > 0 ? 'gain' : diff < 0 ? 'loss' : undefined}>
        {sign}
        {formatEuro(t, Math.abs(diff))}
        {percent}
      </strong>{' '}
      <span className="muted">{t.sinceDay(formatDay(t, points[0].date))}</span>
    </p>
  )
}
