// The choice after signing in, for whoever belongs to a shop: Personale or
// Lavoro. Two doors, nothing else on the screen. The session stays in the
// area chosen; the other one means signing out and in again.
import { useState } from 'react'
import { chooseArea, signOut, type AccountState, type Area } from '../account'
import { useLang } from '../i18n'
import { navigate, paths } from '../router'

const WORDS = {
  it: {
    title: 'Dove entri?',
    signedIn: (email: string) => `Accesso come ${email}`,
    personal: 'Personale',
    personalOwner: 'La tua stanza dei tesori, le scansioni e i tuoi annunci.',
    personalStaff: 'La tua collezione, le scansioni e i tuoi annunci.',
    personalAway: 'Il negozio qui non c’è.',
    work: 'Lavoro',
    workOwner: (shop: string) => `${shop}: riepilogo, magazzino, ordini e squadra.`,
    workStaff: (shop: string) => `${shop}: la tua scrivania, le sessioni e gli ordini.`,
    workAway: 'La tua collezione qui non c’è.',
    rule: 'Per passare all’altra area esci e rientra.',
    pass: (shop: string) => `Pass dipendente di ${shop}: nell’area Personale niente pubblicità.`,
    out: 'Esci',
    failed: 'Non è stato possibile entrare. Riprova.',
  },
  en: {
    title: 'Where are you going?',
    signedIn: (email: string) => `Signed in as ${email}`,
    personal: 'Personal',
    personalOwner: 'Your treasure room, your scans and your listings.',
    personalStaff: 'Your collection, your scans and your listings.',
    personalAway: 'The shop is not here.',
    work: 'Work',
    workOwner: (shop: string) => `${shop}: overview, stock, orders and team.`,
    workStaff: (shop: string) => `${shop}: your desk, the sessions and the orders.`,
    workAway: 'Your collection is not here.',
    rule: 'To go to the other area, sign out and sign in again.',
    pass: (shop: string) => `Employee pass from ${shop}: no ads in the personal area.`,
    out: 'Sign out',
    failed: 'Could not get in. Try again.',
  },
}

export function areaWords(lang: string) {
  return WORDS[lang === 'en' ? 'en' : 'it']
}

/** Where each area opens: the owner's treasure room or the collection; the shop's overview or the employee's desk. */
export function areaHome(area: Area, role: 'owner' | 'staff'): string {
  if (area === 'personale') return role === 'owner' ? paths.treasury : paths.collection
  return role === 'owner' ? paths.bizOverview : paths.business
}

export function AreaChoice({ account }: { account: Extract<AccountState, { status: 'signed-in' }> }) {
  const { lang } = useLang()
  const w = areaWords(lang)
  const [busy, setBusy] = useState<Area | null>(null)
  const [failed, setFailed] = useState(false)
  const shop = account.shop
  if (!shop) return null
  const owner = shop.role === 'owner'

  async function enter(area: Area) {
    setBusy(area)
    setFailed(false)
    try {
      await chooseArea(area)
    } catch {
      setFailed(true)
      return
    } finally {
      setBusy(null)
    }
    navigate(areaHome(area, owner ? 'owner' : 'staff'))
  }

  return (
    <section className="area-choice" aria-labelledby="area-choice-title">
      <h1 id="area-choice-title">{w.title}</h1>
      <p className="area-who">{w.signedIn(account.email)}</p>
      <div className="area-doors">
        <button type="button" className="area-door personal" onClick={() => void enter('personale')} disabled={busy !== null}>
          <svg viewBox="0 0 48 48" width="48" height="48" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinejoin="round">
            <path d="M8 10h14a4 4 0 0 1 4 4v26a3 3 0 0 0-3-3H8V10Zm32 0H28a4 4 0 0 0-4 4v26a3 3 0 0 1 3-3h13V10Z" />
          </svg>
          <span className="area-door-name">{w.personal}</span>
          <span className="area-door-what">{owner ? w.personalOwner : w.personalStaff}</span>
          <span className="area-door-away">{w.personalAway}</span>
        </button>
        <button type="button" className="area-door work" onClick={() => void enter('lavoro')} disabled={busy !== null}>
          <svg viewBox="0 0 48 48" width="48" height="48" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinejoin="round">
            <path d="M6 18 10 8h28l4 10M6 18c0 3 2.5 5 5.3 5s5.3-2 5.3-5c0 3 2.4 5 5.3 5h4.2c2.9 0 5.3-2 5.3-5 0 3 2.5 5 5.3 5S42 21 42 18M6 18h36M9 23v17h30V23M20 40V30h8v10" />
          </svg>
          <span className="area-door-name">{w.work}</span>
          <span className="area-door-what">{owner ? w.workOwner(shop.name) : w.workStaff(shop.name)}</span>
          <span className="area-door-away">{w.workAway}</span>
        </button>
      </div>
      {failed && (
        <p className="error" role="alert">
          {w.failed}
        </p>
      )}
      <p className="area-rule">{w.rule}</p>
      {account.pass && <p className="area-pass">{w.pass(account.pass.shop)}</p>}
      <button type="button" className="text-button" onClick={() => void signOut().catch(() => undefined)}>
        {w.out}
      </button>
    </section>
  )
}

/** Which area this session is in, and the way to the other one: signing out. */
export function AreaBadge({ account }: { account: Extract<AccountState, { status: 'signed-in' }> }) {
  const { lang } = useLang()
  const w = areaWords(lang)
  const work = account.area === 'lavoro'
  const unsaved =
    lang === 'en'
      ? 'The collection is not saved online yet: try again in a moment.'
      : 'La collezione non è ancora salvata online: riprova tra un momento.'
  return (
    <div className={`area-badge ${work ? 'work' : 'personal'}`}>
      <span>
        {work ? w.work : w.personal}
        {work && account.shop && <span className="area-badge-shop"> · {account.shop.name}</span>}
      </span>
      <button
        type="button"
        title={w.rule}
        onClick={() =>
          void signOut().then(
            () => navigate(paths.collection),
            () => alert(unsaved),
          )
        }
      >
        {w.out}
      </button>
    </div>
  )
}
