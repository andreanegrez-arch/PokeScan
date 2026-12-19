// Quick scan: hold the cards in front of the camera one after the other; each
// new card held still is photographed and recognized by itself (quickScan.ts).
import { useEffect, useRef, useState } from 'react'
import type { CardSummary, ScanGame } from '../api/client'
import { cameraError } from '../components/CameraDialog'
import { addItems, getSession } from '../business'
import { useBusinessStrings } from '../businessStrings'
import { addToCollection } from '../collection'
import { cardNumber, formatEuro, printTagsText } from '../format'
import { useLang } from '../i18n'
import { AdSlot } from '../components/AdSlot'
import { ScanModes } from '../components/ScanModes'
import { ScanGameChips, lastScanGame } from '../components/ScanGameChips'
import {
  MAX_PHOTOS,
  addPhoto,
  capture,
  choose,
  clearQuickScan,
  difference,
  getQuickScan,
  guideBox,
  look,
  setItemFoil,
  setItemQuantity,
  lowOf,
  trendOf,
  useQuickScan,
  type QuickItem,
} from '../quickScan'
import { paths, useTitle } from '../router'

/** How often the camera is looked at, in ms. */
const TICK_MS = 100
/**
 * Below this mean difference between two looks, the scene is still enough.
 * Loose on purpose: a hand always shakes a little; sharpness picks the moment.
 */
const STILL = 6
/** Still for this many looks in a row (0.3 s) before a photo can be taken. */
const MIN_TICKS = 3
/** Still this long (1.2 s): take the photo even if it never got sharper. */
const MAX_TICKS = 12
/** A look this close to the sharpest of the still moment is sharp enough. */
const SHARP_ENOUGH = 0.9
/** Above this difference from the last photo, what is in front of the camera is new. */
const NEW = 16
/** Photos waiting for the server: past this, wait before taking more. */
const MAX_WAITING = 3
/** How long the "no card read" hint stays, in ms. */
const MISSED_HINT_MS = 4000

type Hint = 'hold' | 'next' | 'wait'

export function QuickScanPage() {
  const { t } = useLang()
  useTitle(t.quickTitle, t.quickIntro)
  const { items, taken, waiting, missedAt } = useQuickScan()
  const [on, setOn] = useState(false)
  const [added, setAdded] = useState<number | null>(null)
  // Cardoscope Business: /quick-scan?session=ID adds the cards to a shop's session.
  const { b } = useBusinessStrings()
  const [sessionId] = useState(() => new URLSearchParams(window.location.search).get('session'))
  const [sessionName, setSessionName] = useState<string | null>(null)
  const [sessionAdded, setSessionAdded] = useState<number | null>(null)
  const [sessionError, setSessionError] = useState<string | null>(null)
  // The game of the cards to scan; a shop's session fixes it.
  const [game, setGame] = useState<ScanGame>(() => (sessionId ? 'pokemon' : lastScanGame()))
  useEffect(() => {
    if (!sessionId) return
    getSession(sessionId)
      .then((found) => {
        setSessionName(found.name)
        if (found.game === 'magic' || found.game === 'pokemon') setGame(found.game)
      })
      .catch(() => setSessionName(null))
  }, [sessionId])

  const matched = items.filter((item) => item.status === 'matched' && item.card)
  const copies = matched.reduce((sum, item) => sum + item.quantity, 0)
  const total = matched.reduce((sum, item) => sum + (trendOf(item.card!, item.foil) ?? 0) * item.quantity, 0)
  const full = taken >= MAX_PHOTOS

  function addAll() {
    for (const item of matched) {
      // Magic's foil is the second version of the card, stored as 'reverse' (labelled Foil).
      addToCollection(item.card!, { variant: item.foil ? 'reverse' : 'normal', condition: null, quantity: item.quantity, purchasePrice: null })
      setItemQuantity(item.id, 0)
    }
    setAdded(copies)
  }

  async function addAllToSession() {
    if (!sessionId) return
    setSessionError(null)
    const lines = matched.filter((item) => item.quantity > 0)
    try {
      for (let start = 0; start < lines.length; start += 200) {
        const batch = lines.slice(start, start + 200)
        await addItems(
          sessionId,
          batch.map((item) => ({ card_id: item.card!.card_id, quantity: item.quantity, variant: item.foil ? 'foil' : 'normal' })),
        )
        for (const item of batch) setItemQuantity(item.id, 0)
      }
      setSessionAdded(lines.length)
    } catch {
      setSessionError(b.errors.generic)
    }
  }

  return (
    <section className="page narrow quick">
      <ScanModes current="quick" />
      {sessionId && sessionName && (
        <p className="biz-session-banner" role="status">
          {b.quickForSession(sessionName)} <a href={paths.businessSession(sessionId)}>{b.goToSession}</a>
        </p>
      )}
      <header>
        <h1>{t.quickTitle}</h1>
        <p className="lead">{t.quickIntro}</p>
      </header>

      {on && !full ? (
        <QuickCamera onStop={() => setOn(false)} missedAt={missedAt} waiting={waiting} game={game} />
      ) : (
        <div className="quick-start">
          {!sessionId && <ScanGameChips value={game} onChange={setGame} />}
          {sessionId && game === 'magic' && <ScanGameChips value={game} onChange={setGame} disabled />}
          {full ? (
            <p className="error">{t.quickFull(MAX_PHOTOS)}</p>
          ) : (
            <ul className="quick-tips">
              <li>{t.quickTip1}</li>
              <li>{t.quickTip2}</li>
              <li>{t.quickTip3}</li>
            </ul>
          )}
          {!full && (
            <button type="button" className="primary" onClick={() => setOn(true)}>
              {items.length ? t.quickResume : t.quickStart}
            </button>
          )}
        </div>
      )}

      {sessionAdded != null && sessionId && (
        <p className="quick-added" role="status">
          {b.addedToSession(sessionAdded)} <a href={paths.businessSession(sessionId)}>{b.goToSession}</a>
        </p>
      )}
      {sessionError && (
        <p className="error" role="alert">
          {sessionError}
        </p>
      )}
      {added != null && (
        <p className="quick-added" role="status">
          {t.quickAdded(added)} <a href={paths.collection}>{t.navCollection}</a>
        </p>
      )}

      {items.length > 0 && (
        <section className="quick-results" aria-live="polite">
          <div className="quick-summary">
            <p>
              <b>{t.quickCount(copies)}</b>
              {copies > 0 && (
                <>
                  {' · '}
                  {t.quickValue} <b>{formatEuro(t, total)}</b>
                </>
              )}
              {waiting > 0 && <span className="muted"> · {t.quickReading(waiting)}</span>}
            </p>
            <div className="quick-summary-actions">
              {copies > 0 && sessionId && sessionName && (
                <button type="button" className="button small" onClick={() => void addAllToSession()}>
                  {b.addToSession}
                </button>
              )}
              {copies > 0 && (
                <button type="button" className={sessionName ? 'button secondary small' : 'button small'} onClick={addAll}>
                  {t.quickAddAll}
                </button>
              )}
              <button
                type="button"
                className="text-button"
                onClick={() => {
                  if (confirm(t.quickClearConfirm)) {
                    clearQuickScan()
                    setAdded(null)
                  }
                }}
              >
                {t.quickClear}
              </button>
            </div>
          </div>
          <ul className="quick-list">
            {items.map((item) => (
              <QuickRow key={item.id} item={item} />
            ))}
          </ul>
          <p className="fine-print">{t.quickNote}</p>
          <AdSlot place="batch" />
        </section>
      )}
      {items.length === 0 && taken > 0 && <p className="muted">{t.quickNoneYet}</p>}
    </section>
  )
}

function QuickCamera({ onStop, missedAt, waiting, game }: { onStop: () => void; missedAt: number | null; waiting: number; game: ScanGame }) {
  const { lang, t } = useLang()
  const video = useRef<HTMLVideoElement>(null)
  const [deviceId, setDeviceId] = useState<string | null>(null)
  const [cameras, setCameras] = useState<string[]>([])
  const [live, setLive] = useState<string | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [hint, setHint] = useState<Hint>('hold')
  /** How long the card has been held still, 0 to 1 (the bar under the hint). */
  const [steady, setSteady] = useState(0)
  const [flash, setFlash] = useState(0)
  const [now, setNow] = useState(Date.now())
  const [guide, setGuide] = useState<{ width: number; height: number } | null>(null)
  // Read inside the camera loop, which outlives renders.
  const langRef = useRef(lang)
  langRef.current = lang
  const tRef = useRef(t)
  tRef.current = t
  const gameRef = useRef(game)
  gameRef.current = game
  /** Takes a photo now (tap on the picture or the button); set by the loop. */
  const takeNow = useRef<() => void>(() => {})

  // The camera: the rear one, as sharp as it can do (the code on the card is small).
  useEffect(() => {
    let stream: MediaStream | undefined
    let stopped = false
    const which = deviceId ? { deviceId: { exact: deviceId } } : { facingMode: { ideal: 'environment' } }
    navigator.mediaDevices
      .getUserMedia({ audio: false, video: { ...which, width: { ideal: 3840 }, height: { ideal: 2160 } } })
      .then(
        async (started) => {
          if (stopped) {
            started.getTracks().forEach((track) => track.stop())
            return
          }
          stream = started
          const track = started.getVideoTracks()[0]
          // Keep focusing as cards come and go, where the browser allows it.
          track
            ?.applyConstraints({ advanced: [{ focusMode: 'continuous' } as MediaTrackConstraintSet] })
            .catch(() => {})
          if (video.current) video.current.srcObject = started
          setLive(track?.getSettings().deviceId ?? '')
          const devices = await navigator.mediaDevices.enumerateDevices()
          if (!stopped) setCameras(devices.filter((d) => d.kind === 'videoinput').map((d) => d.deviceId))
        },
        (failure) => {
          if (!stopped) setError(failure)
        },
      )
    return () => {
      stopped = true
      stream?.getTracks().forEach((track) => track.stop())
    }
  }, [deviceId])

  // The guide drawn on the picture as shown, the same box the thumbnails are cut from:
  // a whole card fits in it, whatever the screen's shape.
  useEffect(() => {
    const element = video.current
    if (!element) return
    const resize = () =>
      setGuide(element.clientWidth ? guideBox(element.clientWidth, element.clientHeight) : null)
    const observer = new ResizeObserver(resize)
    observer.observe(element)
    element.addEventListener('loadedmetadata', resize)
    return () => {
      observer.disconnect()
      element.removeEventListener('loadedmetadata', resize)
    }
  }, [])

  // Watching: a photo each time something new is held still, at a sharp moment.
  useEffect(() => {
    if (live === null) return
    const mid = document.createElement('canvas')
    const small = document.createElement('canvas')
    let previous: Uint8Array | null = null
    let lastPhoto: Uint8Array | null = null
    let current: Uint8Array | null = null
    let still = 0
    let sharpest = 0
    let taking = false

    function take() {
      const source = video.current
      if (!source || taking) return
      taking = true
      lastPhoto = current
      still = 0
      sharpest = 0
      setSteady(0)
      capture(source)
        .then((shot) => {
          if (shot && addPhoto(shot.photo, shot.thumb, langRef.current, tRef.current, gameRef.current)) {
            setFlash((count) => count + 1)
            navigator.vibrate?.(40)
          }
        })
        .finally(() => {
          taking = false
        })
    }
    takeNow.current = take

    const timer = setInterval(() => {
      const source = video.current
      if (!source || taking || document.hidden) return
      const seen = look(source, mid, small)
      if (!seen) return
      current = seen.gray
      const moved = previous ? difference(seen.gray, previous) : 255
      previous = seen.gray
      if (moved < STILL) {
        still += 1
        sharpest = Math.max(sharpest, seen.sharpness)
      } else {
        still = 0
        sharpest = 0
      }
      setNow(Date.now())
      const isNew = !lastPhoto || difference(seen.gray, lastPhoto) > NEW
      if (!isNew) {
        setHint('next')
        setSteady(0)
        return
      }
      if (getQuickScan().waiting >= MAX_WAITING) {
        setHint('wait')
        setSteady(0)
        return
      }
      setHint('hold')
      setSteady(Math.min(1, still / MIN_TICKS))
      if (still < MIN_TICKS) return
      if (seen.sharpness >= sharpest * SHARP_ENOUGH || still >= MAX_TICKS) take()
    }, TICK_MS)
    return () => {
      clearInterval(timer)
      takeNow.current = () => {}
    }
  }, [live])

  function switchCamera() {
    const next = cameras[(cameras.indexOf(live ?? '') + 1) % cameras.length]
    setLive(null)
    setDeviceId(next)
  }

  const missed = missedAt != null && now - missedAt < MISSED_HINT_MS
  const status =
    live === null
      ? t.cameraStarting
      : hint === 'wait'
        ? t.quickWait(waiting)
        : hint === 'next'
          ? t.quickNext
          : t.quickHold

  return (
    <div className="quick-camera">
      {error ? (
        <p className="error" role="alert">
          {cameraError(t, error)}
        </p>
      ) : (
        <div className="camera-view" onClick={() => takeNow.current()}>
          <video ref={video} autoPlay playsInline muted />
          {live !== null && guide && (
            <div
              className="camera-guide quick-guide"
              style={{ width: `${guide.width}px`, height: `${guide.height}px` }}
              aria-hidden="true"
            />
          )}
          {flash > 0 && <div key={flash} className="quick-flash" aria-hidden="true" />}
          <div className={`quick-status${hint === 'next' && live !== null ? ' done' : ''}`} role="status">
            {status}
            {hint === 'hold' && live !== null && (
              <span className="quick-steady" style={{ transform: `scaleX(${steady})` }} aria-hidden="true" />
            )}
          </div>
        </div>
      )}
      {missed && <p className="quick-missed">{t.quickMissed}</p>}
      <div className="camera-actions">
        {!error && (
          <button type="button" className="primary" disabled={live === null} onClick={() => takeNow.current()}>
            {t.quickTakeNow}
          </button>
        )}
        <button type="button" className="button secondary" onClick={onStop}>
          {t.quickStop}
        </button>
        {!error && cameras.length > 1 && (
          <button type="button" className="button secondary" onClick={switchCamera}>
            {t.switchCamera}
          </button>
        )}
      </div>
      <p className="fine-print">{t.quickTapHint}</p>
    </div>
  )
}

function QuickRow({ item }: { item: QuickItem }) {
  const { lang, t } = useLang()
  const card = item.card
  return (
    <li className={`quick-row ${item.status}`}>
      <img className="quick-thumb" src={item.thumb} alt="" />
      <div className="quick-main">
        {item.status === 'pending' && <span className="muted">{t.quickPending}</span>}
        {item.status === 'matched' && card && (
          <>
            <a className="collection-name" href={paths.card(card.card_id)}>
              {card.name}
            </a>
            <span className="small">
              {card.set_name} · {cardNumber(card)}
              {card.print_tags && card.print_tags.length > 0 && ` · ${printTagsText(card.print_tags, t.printTags)}`}
            </span>
            {card.game === 'magic' && (
              <button
                type="button"
                className="quick-foil"
                aria-pressed={item.foil}
                title={t.quickFoilHint}
                onClick={() => setItemFoil(item.id, !item.foil)}
              >
                {item.foil ? `★ ${t.foil}` : t.foil}
              </button>
            )}
          </>
        )}
        {item.status === 'ambiguous' && (
          <>
            <span>{t.ambiguous(item.code)}</span>
            <div className="quick-choices">
              {item.candidates.map((candidate: CardSummary) => (
                <button
                  key={candidate.card_id}
                  type="button"
                  className="button secondary small"
                  onClick={() => choose(item.id, candidate.card_id, lang, t)}
                >
                  {candidate.set_name} · {cardNumber(candidate)}
                  {candidate.print_tags && candidate.print_tags.length > 0 && (
                    <span className="quick-choice-tags"> · {printTagsText(candidate.print_tags, t.printTags)}</span>
                  )}
                </button>
              ))}
            </div>
          </>
        )}
        {item.status === 'not_found' && (
          <>
            <span>{t.notFound(item.code)}</span>
            <a className="small" href={paths.search(item.code)}>
              {t.searchByHand}
            </a>
          </>
        )}
        {item.status === 'failed' && <span className="error">{item.error}</span>}
      </div>
      <div className="quick-side">
        {item.status === 'matched' && card && (
          <>
            <b title={t.trend}>{trendOf(card, item.foil) != null ? formatEuro(t, trendOf(card, item.foil)!) : '—'}</b>
            {lowOf(card, item.foil) != null && (
              <span className="small">
                {t.low} {formatEuro(t, lowOf(card, item.foil)!)}
              </span>
            )}
            <div className="quick-quantity">
              <button
                type="button"
                className="button secondary small"
                aria-label={t.quickLess}
                onClick={() => setItemQuantity(item.id, item.quantity - 1)}
              >
                −
              </button>
              <span>×{item.quantity}</span>
              <button
                type="button"
                className="button secondary small"
                aria-label={t.quickMore}
                onClick={() => setItemQuantity(item.id, item.quantity + 1)}
              >
                +
              </button>
            </div>
          </>
        )}
        {item.status !== 'matched' && item.status !== 'pending' && (
          <button type="button" className="text-button" onClick={() => setItemQuantity(item.id, 0)}>
            {t.quickRemove}
          </button>
        )}
      </div>
    </li>
  )
}
