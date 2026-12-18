// The fixed menu of Cardoscope Business: Riepilogo, Profilo, Vendite, Inventario,
// Ordini, Archivio, Help. On a wide screen a column on the left, on a phone a bar at
// the bottom. Every business page sits inside it.
import type { ReactNode } from 'react'
import { useState } from 'react'
import { acceptBusinessTerms, requestClausesCode, signClauses, useBusiness, type Shop } from '../business'
import { BUSINESS_TERMS_VERSION } from '../legal'
import { paths } from '../router'

export type BizSection = 'riepilogo' | 'profilo' | 'vendite' | 'inventario' | 'ordini' | 'archivio' | 'help'

const ITEMS: { id: BizSection; label: string; href: string; icon: ReactNode }[] = [
  { id: 'riepilogo', label: 'Riepilogo', href: paths.bizOverview, icon: <path d="M4 4h7v7H4V4Zm9 0h7v4h-7V4Zm0 6h7v10h-7V10ZM4 13h7v7H4v-7Z" /> },
  { id: 'profilo', label: 'Profilo', href: paths.bizProfile, icon: <path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 8c0-3.3 3.1-5.5 7-5.5s7 2.2 7 5.5" /> },
  { id: 'vendite', label: 'Vendite', href: paths.bizSales, icon: <path d="M4 19V9m6 10V5m6 14v-7m4 7H2" /> },
  { id: 'inventario', label: 'Inventario', href: paths.bizInventory, icon: <path d="M4 7l8-4 8 4v10l-8 4-8-4V7Zm0 0l8 4 8-4m-8 4v10" /> },
  { id: 'ordini', label: 'Ordini', href: paths.bizOrders(), icon: <path d="M3 7h11v9H3V7Zm11 3h4l3 3v3h-7m-9 3a2 2 0 1 0 0-.1M17 19a2 2 0 1 0 0-.1" /> },
  { id: 'archivio', label: 'Archivio', href: paths.bizArchive(), icon: <path d="M3 5h18v4H3V5Zm2 4h14v10H5V9Zm5 4h4" /> },
  { id: 'help', label: 'Help', href: paths.bizHelp(), icon: <path d="M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18Zm-2.5-11.5a2.5 2.5 0 1 1 3.5 2.3c-.7.3-1 .9-1 1.7m0 3h.01" /> },
]

export function BizShell({ section, title, actions, children }: { section: BizSection; title: string; actions?: ReactNode; children: ReactNode }) {
  const business = useBusiness()
  return (
    <div className="bx-shell">
      <nav className="bx-menu" aria-label="Cardoscope Business">
        <p className="bx-menu-shop">{business.status === 'member' ? business.shop.name : 'Cardoscope Business'}</p>
        {ITEMS.map((item) => (
          <a key={item.id} href={item.href} aria-current={item.id === section ? 'page' : undefined}>
            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              {item.icon}
            </svg>
            <span>{item.label}</span>
          </a>
        ))}
        {business.status === 'member' && <p className="bx-menu-plan">Piano {business.shop.plan === 'pro' ? 'Pro' : 'Free'}</p>}
      </nav>
      <section className="bx-content">
        <header className="bx-head">
          <h1>{title}</h1>
          {actions && <div className="bx-head-actions">{actions}</div>}
        </header>
        {business.status === 'member' && business.shop.role === 'owner' && business.shop.terms && !business.shop.terms.accepted && <TermsBanner />}
        {business.status === 'member' && business.shop.role === 'owner' && business.shop.terms?.accepted && !business.shop.terms.clauses_signed && (
          <ClausesBanner shop={business.shop} />
        )}
        {business.status === 'checking' ? null : business.status !== 'member' ? (
          <p className="bx-empty">
            Per usare questa sezione entra nel tuo negozio. <a href={paths.business}>Vai a Cardoscope Business</a>
          </p>
        ) : (
          children
        )}
      </section>
    </div>
  )
}

/** One number with its label. */
/** A total, with a label; `parts`: what each game adds to it, on a line below. */
export function Kpi({ label, value, tone, parts }: { label: string; value: string; tone?: 'gold' | 'good' | 'bad'; parts?: { label: string; value: string }[] }) {
  return (
    <div className="bx-kpi">
      <span className={tone ? `bx-kpi-value ${tone}` : 'bx-kpi-value'}>{value}</span>
      <span className="bx-kpi-label">{label}</span>
      {parts && parts.length > 1 && (
        <ul className="bx-kpi-parts" aria-label="Per gioco">
          {parts.map((p) => (
            <li key={p.label}>{p.label} <strong>{p.value}</strong></li>
          ))}
        </ul>
      )}
    </div>
  )
}

/** A message after an action: what happened, or what went wrong and how to fix it. */
export function Notice({ text, tone = 'info', onClose }: { text: string; tone?: 'info' | 'ok' | 'error'; onClose?: () => void }) {
  return (
    <div className={`bx-notice ${tone}`} role={tone === 'error' ? 'alert' : 'status'}>
      <span>{text}</span>
      {onClose && (
        <button type="button" className="text-button" onClick={onClose} aria-label="Chiudi il messaggio">
          ×
        </button>
      )}
    </div>
  )
}

/** The error of a call, in words for the shop. */
export function errorText(error: unknown): string {
  const e = error as { status?: number; message?: string }
  if (e?.status === 0) return 'Il servizio non risponde: controlla la connessione e riprova.'
  if (e?.status === 402) return e.message || 'Questa funzione è inclusa in Business Pro.'
  if (e?.status === 403) return 'Solo il titolare del negozio può farlo.'
  return e?.message || 'Qualcosa non ha funzionato. Riprova.'
}

/** The owner of a shop opened before the Business terms (or before their last change): read and accept them. */
function TermsBanner() {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  return (
    <div className="bx-terms-banner" role="region" aria-label="Termini di Cardoscope Business">
      <p>
        <strong>Termini di Cardoscope Business aggiornati.</strong> Ora comprendono l’accordo sul trattamento dei dati (art. 28 GDPR): per i dati di staff, clienti e
        venditori il titolare è il negozio, Cardoscope li tratta per suo conto. <a href={`${paths.terms}#business`} target="_blank" rel="noopener">Leggili</a>.
      </p>
      {error && <p className="error">{error}</p>}
      <button
        type="button"
        className="button small"
        disabled={busy}
        onClick={async () => {
          setBusy(true)
          setError(null)
          try {
            await acceptBusinessTerms(BUSINESS_TERMS_VERSION)
          } catch (e) {
            setError(errorText(e))
          } finally {
            setBusy(false)
          }
        }}
      >
        Ho letto e accetto
      </button>
    </div>
  )
}

/**
 * The onerous clauses (art. 1341 c.c.): between businesses a tick is not
 * enough, so the owner approves them with a code sent to their e-mail.
 */
function ClausesBanner({ shop }: { shop: Shop }) {
  const [sent, setSent] = useState<string | null>(null)
  const [code, setCode] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const act = async (what: () => Promise<void>) => {
    setBusy(true)
    setError(null)
    try {
      await what()
    } catch (e) {
      setError(errorText(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <div className="bx-terms-banner clauses" role="region" aria-label="Approvazione specifica delle clausole">
      <div className="bx-clauses">
        <p>
          <strong>Ultimo passo: approva le clausole specifiche.</strong> Tra imprese, queste clausole valgono solo con un’approvazione specifica (artt. 1341 e 1342 c.c.),
          firmata con un codice che ti mandiamo via email:
        </p>
        <ol>
          {shop.terms.clauses.map((c) => (
            <li key={c}>{c}</li>
          ))}
        </ol>
        {error && <p className="error">{error}</p>}
        {sent === null ? (
          <button type="button" className="button small" disabled={busy} onClick={() => act(async () => setSent((await requestClausesCode()).sent_to))}>
            Mandami il codice
          </button>
        ) : (
          <form
            className="bx-row"
            onSubmit={(e) => {
              e.preventDefault()
              void act(() => signClauses(code))
            }}
          >
            <label className="biz-field">
              <span>Codice mandato a {sent}</span>
              <input value={code} inputMode="numeric" autoComplete="one-time-code" maxLength={7} onChange={(e) => setCode(e.target.value)} required />
            </label>
            <button type="submit" className="button small" disabled={busy || code.replace(/\D/g, '').length !== 6}>
              Approvo e firmo
            </button>
            <button type="button" className="text-button" disabled={busy} onClick={() => act(async () => setSent((await requestClausesCode()).sent_to))}>
              Mandane un altro
            </button>
          </form>
        )}
      </div>
    </div>
  )
}
