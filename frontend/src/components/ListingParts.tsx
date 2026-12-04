// Pieces shared by the card page's listings and "My listings".
import type { Listing } from '../listings'
import { formatDay } from '../format'
import { useLang, type Strings } from '../i18n'

/** Unix seconds as a day, like the API's dates. */
export function listingDay(t: Strings, seconds: number) {
  return formatDay(t, seconds * 1000)
}

export function PlatformBadge({ listing }: { listing: Listing }) {
  const { t } = useLang()
  return <span className={`badge platform-${listing.platform}`}>{t.platforms[listing.platform]}</span>
}

/** The listing on the other site: a new tab, no referrer, marked as user content. */
export function ListingLink({ listing }: { listing: Listing }) {
  const { t } = useLang()
  return (
    <a
      className="button secondary small"
      href={listing.url}
      target="_blank"
      rel="nofollow ugc noopener noreferrer"
    >
      {t.openOn(t.platforms[listing.platform])} ↗
    </a>
  )
}
