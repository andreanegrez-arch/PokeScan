import { useState } from 'react'
import { useAccount } from '../account'
import type { CardDetail } from '../api/client'
import { formatEuro } from '../format'
import { CONDITION_NAMES, CONDITION_SCALE, useLang } from '../i18n'
import { cardListings, REPORT_REASONS, reportListing, useListingsVersion, type Listing, type ReportReason } from '../listings'
import { paths } from '../router'
import { useApi } from '../useApi'
import { ListingLink, listingDay, PlatformBadge } from './ListingParts'

const SHORT = Object.fromEntries(CONDITION_SCALE)

/** "For sale by users": listings of this card on Subito.it and Vinted. */
export function CardListings({ card }: { card: CardDetail }) {
  const { t } = useLang()
  const version = useListingsVersion()
  const { data, error } = useApi(`${card.card_id}|${version}`, () => cardListings(card.card_id))

  // The account service may be missing (development): then no section at all.
  if (error) return null
  return (
    <section className="panel" aria-labelledby="listings-title">
      <div className="panel-head">
        <h2 id="listings-title">{t.forSaleTitle}</h2>
        {data && data.length > 0 && <span className="muted small">{t.listingsCount(data.length)}</span>}
      </div>
      {!data && <p className="muted">{t.loading}</p>}
      {data && data.length === 0 && (
        <p className="muted">
          {t.noListings} <a href={paths.collection}>{t.sellFromCollection}</a>
        </p>
      )}
      {data && data.length > 0 && (
        <>
          <ul className="listings">
            {data.map((listing) => (
              <CardListing key={listing.id} listing={listing} />
            ))}
          </ul>
          <p className="muted small">{t.listingsDisclaimer}</p>
        </>
      )}
    </section>
  )
}

function CardListing({ listing }: { listing: Listing }) {
  const { t } = useLang()
  const account = useAccount()
  const [reporting, setReporting] = useState(false)
  const canReport = account.status === 'signed-in' && !listing.mine && !listing.reported
  return (
    <li className="listing">
      <div className="listing-main">
        <strong className="listing-price">{formatEuro(t, listing.price)}</strong>
        <span className="listing-tags">
          <PlatformBadge listing={listing} />
          <span className="badge">{t.variants[listing.variant] ?? listing.variant}</span>
          {listing.condition && (
            <span className="badge" title={CONDITION_NAMES[listing.condition]}>
              {SHORT[listing.condition]}
            </span>
          )}
          {listing.mine && <span className="badge mine">{t.yourListing}</span>}
        </span>
        <span className="muted small">
          {t.publishedOn(listingDay(t, listing.created_at))}
        </span>
      </div>
      <div className="listing-actions">
        <ListingLink listing={listing} />
        {listing.reported && <span className="muted small">{t.reported}</span>}
        {canReport && !reporting && (
          <button type="button" className="text-button" onClick={() => setReporting(true)}>
            {t.report}
          </button>
        )}
      </div>
      {reporting && <ReportForm listing={listing} onDone={() => setReporting(false)} />}
    </li>
  )
}

function ReportForm({ listing, onDone }: { listing: Listing; onDone: () => void }) {
  const { t } = useLang()
  const [reason, setReason] = useState<ReportReason>('not_for_sale')
  const [busy, setBusy] = useState(false)
  const [failed, setFailed] = useState(false)

  async function send() {
    setBusy(true)
    setFailed(false)
    try {
      await reportListing(listing.id, reason)
      onDone()
    } catch {
      setFailed(true)
      setBusy(false)
    }
  }

  return (
    <div className="report-form">
      <label>
        <span>{t.reportReason}</span>
        <select value={reason} onChange={(event) => setReason(event.target.value as ReportReason)}>
          {REPORT_REASONS.map((value) => (
            <option key={value} value={value}>
              {t.reportReasons[value]}
            </option>
          ))}
        </select>
      </label>
      <button type="button" className="button small" disabled={busy} onClick={send}>
        {t.sendReport}
      </button>
      <button type="button" className="text-button" onClick={onDone}>
        {t.cancel}
      </button>
      {failed && (
        <p className="error" role="alert">
          {t.accountUnreachable}
        </p>
      )}
    </div>
  )
}
