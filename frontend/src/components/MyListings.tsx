import { useState } from 'react'
import { formatEuro } from '../format'
import { useLang } from '../i18n'
import { changeListing, myListings, useListingsVersion, type Listing } from '../listings'
import { paths } from '../router'
import { useApi } from '../useApi'
import { ListingLink, listingDay, PlatformBadge } from './ListingParts'

/** The signed-in user's listings, with renew / sold / remove. */
export function MyListings() {
  const { t } = useLang()
  const version = useListingsVersion()
  const { data, error } = useApi(`mine|${version}`, () => myListings())

  if (error || !data || data.length === 0) return null
  return (
    <section className="panel" aria-labelledby="my-listings-title">
      <h2 id="my-listings-title">{t.myListings}</h2>
      <ul className="listings">
        {data.map((listing) => (
          <MyListing key={listing.id} listing={listing} />
        ))}
      </ul>
      <p className="muted small">{t.myListingsNote}</p>
    </section>
  )
}

function MyListing({ listing }: { listing: Listing }) {
  const { t } = useLang()
  const [busy, setBusy] = useState(false)
  const [failed, setFailed] = useState(false)
  const open = listing.status === 'active' || listing.status === 'expired'

  async function act(action: 'renew' | 'sold' | 'remove') {
    setBusy(true)
    setFailed(false)
    try {
      await changeListing(listing.id, action)
    } catch {
      setFailed(true)
    } finally {
      setBusy(false)
    }
  }

  return (
    <li className={`listing${open ? '' : ' ended'}`}>
      <div className="listing-main">
        <a className="collection-name" href={paths.card(listing.card_id)}>
          {listing.card?.name}
        </a>
        <span className="muted small">
          {listing.card?.set_name} · {listing.card?.number}
        </span>
        <span className="listing-tags">
          <strong className="listing-price">{formatEuro(t, listing.price)}</strong>
          <PlatformBadge listing={listing} />
          <span className={`badge status-${listing.status}`}>{t.listingStatus[listing.status]}</span>
        </span>
        {listing.status === 'active' && (
          <span className="muted small">{t.visibleUntil(listingDay(t, listing.expires_at))}</span>
        )}
        {listing.status === 'hidden' && <span className="muted small">{t.hiddenNote}</span>}
      </div>
      <div className="listing-actions">
        <ListingLink listing={listing} />
        {open && (
          <span className="listing-buttons">
            <button type="button" className="text-button" disabled={busy} onClick={() => act('renew')}>
              {t.renew}
            </button>
            <button type="button" className="text-button" disabled={busy} onClick={() => act('sold')}>
              {t.markSold}
            </button>
            <button
              type="button"
              className="text-button"
              disabled={busy}
              onClick={() => confirm(t.removeListingConfirm) && act('remove')}
            >
              {t.removeListing}
            </button>
          </span>
        )}
      </div>
      {failed && (
        <p className="error" role="alert">
          {t.accountUnreachable}
        </p>
      )}
    </li>
  )
}
