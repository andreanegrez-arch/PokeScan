import { useEffect, useState } from 'react'
import { needsProfile, useAccount } from './account'
import { AreaBadge, AreaChoice, areaHome } from './components/AreaChoice'
import { showPrivacyChoices, startAds, useAdsStatus } from './ads'
import { pagePath, startAnalytics, trackPage } from './analytics'
import type { ConditionEstimate, Lang } from './api/client'
import { Emblem } from './components/Emblem'
import { Segmented } from './components/Segmented'
import { LangContext, STRINGS, useLang } from './i18n'
import { useBusinessStrings } from './businessStrings'
import { BusinessPage } from './pages/BusinessPage'
import { HelpPage } from './pages/HelpPage'
import { BusinessSessionPage } from './pages/BusinessSessionPage'
import { BizHelpPage } from './pages/BizHelpPage'
import { BizInventoryPage } from './pages/BizInventoryPage'
import { BizImportPage } from './pages/BizImportPage'
import { BizArchivePage } from './pages/BizArchivePage'
import { BizOverviewPage } from './pages/BizOverviewPage'
import { BizOrdersPage } from './pages/BizOrdersPage'
import { BizProfilePage } from './pages/BizProfilePage'
import { BizSalesPage } from './pages/BizSalesPage'
import { BizSocialPage } from './pages/BizSocialPage'
import { CardPage } from './pages/CardPage'
import { CollectionPage } from './pages/CollectionPage'
import { FirstProfilePage, ProfilePage } from './pages/ProfilePage'
import { ProfileFace } from './components/ProfileParts'
import { TreasuryPage } from './pages/TreasuryPage'
import { LegalPage } from './pages/LegalPage'
import { QuickScanPage } from './pages/QuickScanPage'
import { ScanPage, type ScanState } from './pages/ScanPage'
import { SearchPage } from './pages/SearchPage'
import { navigate, paths, useRoute } from './router'
import { useBusiness } from './business'
import './scanCounter'

const LANG_KEY = 'pokescan.lang'

function savedLang(): Lang {
  try {
    const saved = localStorage.getItem(LANG_KEY)
    if (saved === 'it' || saved === 'en') return saved
  } catch {
    // Storage blocked: fall back to the browser's language.
  }
  return navigator.language.startsWith('it') ? 'it' : 'en'
}

export default function App() {
  const route = useRoute()
  // One page view per page: typing a search changes the address, not the page.
  const pageViewed = pagePath(route)
  useEffect(startAnalytics, [])
  useEffect(startAds, [])
  const ads = useAdsStatus()
  useEffect(() => trackPage(pageViewed), [pageViewed])
  const [lang, setLang] = useState<Lang>(savedLang)
  const [scan, setScan] = useState<ScanState>({ front: null, back: null, result: null })
  // The nav link brings back the last search.
  const [lastQuery, setLastQuery] = useState('')
  const t = STRINGS[lang]

  useEffect(() => {
    document.documentElement.lang = lang
    try {
      localStorage.setItem(LANG_KEY, lang)
    } catch {
      // Not remembered: no harm.
    }
  }, [lang])

  const pageKey = route.page === 'card' ? `card:${route.id}` : route.page
  useEffect(() => {
    window.scrollTo(0, 0)
  }, [pageKey])

  if (route.page === 'search' && route.q !== lastQuery) setLastQuery(route.q)

  // Personale and Lavoro (account/src/areas.php): a shop member chooses at every sign-in, and each area
  // has only its own pages. Card pages stay in both (the shop's sessions link to them), without the collection.
  const account = useAccount()
  const member = account.status === 'signed-in' && account.shop ? account : null
  const choosing = member?.needsArea ?? false
  const work = member?.area === 'lavoro'
  const personalMember = member?.area === 'personale'
  const shopPage = route.page === 'business' || route.page === 'businessSession' || route.page.startsWith('biz')
  const personalPage = ['scan', 'quick', 'search', 'collection', 'treasury', 'profile'].includes(route.page)
  const wrongArea = (work && personalPage) || (personalMember && shopPage)
  useEffect(() => {
    if (!member || choosing || !wrongArea || !member.shop) return
    navigate(work ? areaHome('lavoro', member.shop.role) : paths.scan, { replace: true })
  }, [member, choosing, wrongArea, work])

  // On a phone, the business pages have their own bottom menu instead of the app's.
  useEffect(() => {
    document.body.dataset.section = route.page.startsWith('biz') ? 'business' : ''
  }, [route.page])

  let page
  switch (route.page) {
    case 'scan':
      page = <ScanPage scan={scan} setScan={setScan} />
      break
    case 'quick':
      page = <QuickScanPage />
      break
    case 'search':
      page = <SearchPage query={route.q} game={route.game} />
      break
    case 'card':
      page = <CardPage cardId={route.id} condition={scannedCondition(scan, route.id)} />
      break
    case 'collection':
    case 'treasury':
      page = <CollectionRoom asked={route.page} />
      break
    case 'profile':
      page = <ProfilePage />
      break
    case 'privacy':
    case 'terms':
      page = <LegalPage doc={route.page} />
      break
    case 'help':
      page = <HelpPage />
      break
    case 'business':
      page = <BusinessPage />
      break
    case 'businessSession':
      page = <BusinessSessionPage sessionId={route.id} />
      break
    case 'bizProfile':
      page = <BizProfilePage />
      break
    case 'bizSales':
      page = <BizSalesPage />
      break
    case 'bizSocial':
      page = <BizSocialPage />
      break
    case 'bizOverview':
      page = <BizOverviewPage />
      break
    case 'bizInventory':
      page = <BizInventoryPage />
      break
    case 'bizArchive':
      page = <BizArchivePage tab={route.tab} />
      break
    case 'bizImport':
      page = <BizImportPage />
      break
    case 'bizOrders':
      page = <BizOrdersPage orderId={route.id} />
      break
    case 'bizHelp':
      page = <BizHelpPage tab={route.tab} order={route.order} />
      break
    case 'missing':
      page = <Missing />
  }

  // Signed in, in the personal area, no profile yet: the first-sign-in step comes first (the legal pages stay open).
  const firstStep = needsProfile(account) && route.page !== 'privacy' && route.page !== 'terms'
  if (choosing && member) page = <AreaChoice account={member} />
  else if (wrongArea) page = null
  else if (firstStep) page = <FirstProfilePage />

  return (
    <LangContext value={{ lang, t }}>
      <header className="topbar">
        <div className="topbar-inner">
          <a className="brand" href={paths.scan}>
            <Emblem className="logo" />
            Cardoscope
          </a>
          {!choosing && !firstStep && (
            <nav aria-label="Cardoscope">
              {!work && (
                <>
                  <a
                    href={paths.scan}
                    aria-current={route.page === 'scan' || route.page === 'quick' ? 'page' : undefined}
                  >
                    {t.navScan}
                  </a>
                  <a
                    href={paths.search(lastQuery)}
                    aria-current={route.page === 'search' ? 'page' : undefined}
                  >
                    {t.navSearch}
                  </a>
                  <CollectionNavLink current={route.page === 'collection' || route.page === 'treasury'} />
                </>
              )}
              {!personalMember && <BusinessNavLink current={shopPage} />}
              <a href={paths.help} aria-current={route.page === 'help' ? 'page' : undefined}>
                {t.navHelp}
              </a>
            </nav>
          )}
          {member && member.area && <AreaBadge account={member} />}
          {account.status === 'signed-in' && account.profile && !work && (
            <a className="topbar-face" href={paths.profile} aria-current={route.page === 'profile' ? 'page' : undefined} title={account.profile.nickname}>
              <ProfileFace profile={account.profile} size={34} />
              <span className="sr-only">{lang === 'en' ? 'Profile' : 'Profilo'}</span>
            </a>
          )}
          <Segmented
            label={t.language}
            options={[
              { value: 'it', label: 'IT', title: 'Italiano' },
              { value: 'en', label: 'EN', title: 'English' },
            ]}
            value={lang}
            onChange={setLang}
          />
        </div>
      </header>
      <main>{page}</main>
      <footer className="footer">
        <p>{t.credits}</p>
        <p>{t.disclaimer}</p>
        <p className="footer-links">
          <a href={paths.privacy}>{t.privacy}</a>
          <a href={paths.terms}>{t.terms}</a>
          {typeof ads === 'object' && (
            <button type="button" className="text-button" onClick={showPrivacyChoices}>
              {t.privacyChoices}
            </button>
          )}
        </p>
      </footer>
    </LangContext>
  )
}

/** The condition from the last scan, if it was of this card (or one of its candidates). */
function scannedCondition({ result }: ScanState, cardId: string): ConditionEstimate | null {
  if (!result?.condition) return null
  const ids = [result.match?.card_id, ...result.candidates.map((card) => card.card_id)]
  return ids.includes(cardId) ? result.condition : null
}

/** A shop's owner keeps the collection in the treasure room, apart from the shop. */
function isOwner(business: ReturnType<typeof useBusiness>): boolean {
  return business.status === 'member' && business.shop.role === 'owner'
}

/**
 * /collection and /tesori show the same cards: for a shop's owner the treasure
 * room, for everyone else the collection. The address follows the room.
 */
function CollectionRoom({ asked }: { asked: 'collection' | 'treasury' }) {
  const business = useBusiness()
  const owner = isOwner(business)
  const settled = business.status !== 'checking'
  useEffect(() => {
    if (!settled) return
    if (owner && asked === 'collection') navigate(paths.treasury, { replace: true })
    if (!owner && asked === 'treasury') navigate(paths.collection, { replace: true })
  }, [settled, owner, asked])
  if (!settled) return null
  return owner ? <TreasuryPage /> : <CollectionPage />
}

function CollectionNavLink({ current }: { current: boolean }) {
  const { lang, t } = useLang()
  const owner = isOwner(useBusiness())
  return (
    <a href={owner ? paths.treasury : paths.collection} aria-current={current ? 'page' : undefined}>
      {owner ? (lang === 'en' ? 'Treasures' : 'Tesori') : t.navCollection}
    </a>
  )
}

/** The shop's link; inside LangContext, so it reads the language like the rest. */
function BusinessNavLink({ current }: { current: boolean }) {
  const { b } = useBusinessStrings()
  return (
    <a href={paths.business} aria-current={current ? 'page' : undefined}>
      {b.nav}
    </a>
  )
}

function Missing() {
  const { t } = useLang()
  return (
    <section className="page narrow">
      <p>{t.pageNotFound}</p>
      <a href={paths.scan}>{t.goHome}</a>
    </section>
  )
}
