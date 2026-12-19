import { useState, type Dispatch, type FormEvent, type SetStateAction } from 'react'
import { scanCard, type ScanGame, type ScanResult } from '../api/client'
import { Emblem } from '../components/Emblem'
import { AdSlot } from '../components/AdSlot'
import { ScanModes } from '../components/ScanModes'
import { CardTile } from '../components/CardTile'
import { ConditionPanel } from '../components/ConditionPanel'
import { PhotoPicker } from '../components/PhotoPicker'
import { ScanProgress } from '../components/ScanProgress'
import { ScanGameChips, lastScanGame } from '../components/ScanGameChips'
import { errorMessage, formatCode } from '../format'
import { useLang } from '../i18n'
import { currentRoute, navigate, paths, useTitle } from '../router'
import { countScans } from '../scanCounter'

/** Kept by the app, so the photos and result are still there after visiting a card. */
export type ScanState = { front: File | null; back: File | null; result: ScanResult | null; game?: ScanGame }

// How long the emblem shows the card caught before opening it.
const CAUGHT_MS = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 1100

export function ScanPage({
  scan,
  setScan,
}: {
  scan: ScanState
  setScan: Dispatch<SetStateAction<ScanState>>
}) {
  const { lang, t } = useLang()
  const [phase, setPhase] = useState<'idle' | 'scanning' | 'caught'>('idle')
  const [error, setError] = useState<string | null>(null)
  const busy = phase !== 'idle'
  const game = scan.game ?? lastScanGame()
  useTitle(t.scanTitle, t.siteDescription)

  async function handleScan(event: FormEvent) {
    event.preventDefault()
    if (!scan.front) return
    setPhase('scanning')
    setError(null)
    try {
      const result = await scanCard(scan.front, scan.back, lang, undefined, game)
      // A scan that found a card (or its code) counts for the ads; an unreadable photo doesn't.
      if (result.status !== 'unreadable') countScans()
      if (result.match) {
        setPhase('caught')
        await new Promise((done) => setTimeout(done, CAUGHT_MS))
      }
      setScan((current) => ({ ...current, result }))
      // Straight to the card, unless the user went somewhere else meanwhile.
      if (result.match && currentRoute().page === 'scan') {
        navigate(paths.card(result.match.card_id))
      }
    } catch (e) {
      setError(errorMessage(t, e))
    } finally {
      setPhase('idle')
    }
  }

  return (
    <section className="page narrow">
      <ScanModes current="single" />
      <header className="hero">
        <div className="hero-text">
          <h1>{t.scanTitle}</h1>
          <p>{t.scanIntro}</p>
        </div>
        <Emblem className="hero-ball" />
      </header>

      {busy && scan.front ? (
        <ScanProgress photo={scan.front} caught={phase === 'caught'} />
      ) : (
        <form className="scan-form" onSubmit={handleScan}>
          <ScanGameChips value={game} disabled={busy} onChange={(next) => setScan((current) => ({ ...current, game: next, result: null }))} />
          <div className="pickers">
            <PhotoPicker
              side={t.front}
              hint={t.frontHint}
              kind="front"
              photo={scan.front}
              disabled={busy}
              onChange={(front) => setScan((current) => ({ ...current, front, result: null }))}
            />
            {game === 'pokemon' && <PhotoPicker
              side={t.backSide}
              hint={t.backHint}
              kind="back"
              photo={scan.back}
              disabled={busy}
              onChange={(back) => setScan((current) => ({ ...current, back, result: null }))}
            />}
          </div>
          <p className="fine-print">{t.photoTips}</p>
          <button type="submit" className="primary scan-button" disabled={!scan.front}>
            <Emblem className="button-ball" />
            {t.scan}
          </button>
        </form>
      )}

      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {!busy && scan.result && <ScanOutcome result={scan.result} game={game} />}
      {!busy && scan.result?.condition && <ConditionPanel condition={scan.result.condition} />}
      {/* A found card opens its page, which has its own ad place. */}
      {!busy && scan.result && !scan.result.match && scan.result.status !== 'unreadable' && (
        <AdSlot place="result" />
      )}
    </section>
  )
}

function ScanOutcome({ result, game }: { result: ScanResult; game: ScanGame }) {
  const { t } = useLang()
  const code = formatCode(result.code)
  switch (result.status) {
    case 'matched':
      return (
        result.match && (
          <section className="outcome" aria-live="polite">
            <p>{t.matched}</p>
            <div className="tiles single">
              <CardTile card={result.match} />
            </div>
          </section>
        )
      )
    case 'ambiguous':
      return (
        <section className="outcome" aria-live="polite">
          <p>{t.ambiguous(code)}</p>
          <div className="tiles">
            {result.candidates.map((card) => (
              <CardTile key={card.card_id} card={card} />
            ))}
          </div>
        </section>
      )
    case 'unreadable':
    case 'not_found':
      return (
        <section className="outcome missed" aria-live="polite">
          <p>{result.status === 'unreadable' ? t.unreadable : t.notFound(code)}</p>
          {result.status === 'not_found' && <p className="fine-print">{t.otherSets}</p>}
          <a className="button" href={paths.search(code, game)}>
            {t.searchByHand}
          </a>
        </section>
      )
  }
}
