// Cardoscope Business, the team's faces: 2D avatars drawn in SVG from a few
// pieces (skin, hair, hair colour, shirt, an extra), the shop map with the
// boss on top, the boss's scenes (idle, looking at the watch when the whole
// shop is still, cheering), the "new badge" clip, the team's formation and
// the notification bell. Motion is skipped for people who ask for less.
import { useEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'

export type Avatar = { skin: string; hair: string; hair_color: string; shirt: string; extra: string }
export type Scene = 'idle' | 'watch' | 'cheer'

const SKIN: Record<string, string> = { s1: '#f9d7c1', s2: '#f1c19c', s3: '#d9a066', s4: '#b87a4b', s5: '#8d5a34', s6: '#5c3a21' }
const HAIR: Record<string, string> = {
  nero: '#1f1b1a', castano: '#5b3a22', biondo: '#e2c169', rosso: '#b2412a', grigio: '#9a9a9a', blu: '#2a6fd6', rosa: '#e57ab3',
}
const SHIRT: Record<string, string> = {
  rosso: '#d33a2c', blu: '#2a78d6', verde: '#2e9e5b', giallo: '#f2c230', viola: '#7b4fd6', nero: '#2b2b33', arancio: '#f08a24',
}

/** One person, drawn. `scene` animates arms and face; `size` is the width in px. */
export function AvatarFigure({ avatar, scene = 'idle', size = 96, title }: { avatar: Avatar; scene?: Scene; size?: number; title?: string }) {
  const skin = SKIN[avatar.skin] ?? SKIN.s2
  const hair = HAIR[avatar.hair_color] ?? HAIR.castano
  const shirt = SHIRT[avatar.shirt] ?? SHIRT.blu
  const mouth =
    scene === 'cheer' ? 'M50 78 Q60 90 70 78' : scene === 'watch' ? 'M51 83 Q60 77 69 83' : 'M52 80 Q60 85 68 80'
  return (
    <svg
      className={`avatar avatar-${scene}`}
      viewBox="0 0 120 160"
      width={size}
      height={(size * 160) / 120}
      role="img"
      aria-label={title ?? 'Avatar'}
    >
      {title && <title>{title}</title>}
      {/* body */}
      <path d="M28 160 Q28 108 60 104 Q92 108 92 160 Z" fill={shirt} />
      <rect x="53" y="88" width="14" height="18" rx="6" fill={skin} />
      {/* arms: the left one looks at the watch, both go up to cheer */}
      <g className="av-arm av-arm-l">
        <rect x="18" y="108" width="14" height="40" rx="7" fill={shirt} />
        <circle cx="25" cy="150" r="7" fill={skin} />
        <rect className="av-watch" x="18" y="138" width="14" height="5" rx="2" fill="#333" />
      </g>
      <g className="av-arm av-arm-r">
        <rect x="88" y="108" width="14" height="40" rx="7" fill={shirt} />
        <circle cx="95" cy="150" r="7" fill={skin} />
      </g>
      {/* head */}
      {avatar.hair === 'lunghi' && <path d="M28 60 Q28 26 60 26 Q92 26 92 60 L94 104 L26 104 Z" fill={hair} />}
      <circle cx="60" cy="62" r="30" fill={skin} />
      {avatar.hair === 'corti' && <path d="M30 56 Q32 28 60 28 Q88 28 90 56 Q78 40 60 42 Q42 40 30 56 Z" fill={hair} />}
      {avatar.hair === 'lunghi' && <path d="M30 58 Q32 28 60 28 Q88 28 90 58 Q74 38 60 44 Q46 38 30 58 Z" fill={hair} />}
      {avatar.hair === 'raccolti' && (
        <>
          <circle cx="60" cy="24" r="11" fill={hair} />
          <path d="M30 56 Q32 30 60 30 Q88 30 90 56 Q76 42 60 42 Q44 42 30 56 Z" fill={hair} />
        </>
      )}
      {avatar.hair === 'cresta' && <path d="M50 44 L54 14 L60 30 L66 12 L70 44 Q60 40 50 44 Z" fill={hair} />}
      {avatar.hair === 'ricci' &&
        [34, 44, 54, 66, 76, 86].map((x, i) => <circle key={x} cx={x} cy={i % 2 ? 36 : 42} r="9" fill={hair} />)}
      {/* face */}
      <g className="av-eyes">
        <ellipse cx="49" cy="62" rx="3.2" ry={scene === 'watch' ? 2 : 3.6} fill="#222" />
        <ellipse cx="71" cy="62" rx="3.2" ry={scene === 'watch' ? 2 : 3.6} fill="#222" />
      </g>
      {scene === 'watch' && <path d="M44 54 L54 56 M66 56 L76 54" stroke="#222" strokeWidth="2.5" strokeLinecap="round" />}
      <path d={mouth} fill="none" stroke="#7a2e1e" strokeWidth="3" strokeLinecap="round" />
      {avatar.extra === 'occhiali' && (
        <g fill="none" stroke="#222" strokeWidth="2.5">
          <circle cx="49" cy="62" r="8" />
          <circle cx="71" cy="62" r="8" />
          <path d="M57 62 L63 62" />
        </g>
      )}
      {avatar.extra === 'cappello' && (
        <>
          <path d="M30 50 Q32 24 60 24 Q88 24 90 50 Z" fill="#c62f2f" />
          <rect x="56" y="44" width="44" height="7" rx="3.5" fill="#9f2121" />
        </>
      )}
      {avatar.extra === 'cuffie' && (
        <g>
          <path d="M28 62 Q28 24 60 24 Q92 24 92 62" fill="none" stroke="#333" strokeWidth="5" />
          <rect x="22" y="56" width="10" height="18" rx="4" fill="#333" />
          <rect x="88" y="56" width="10" height="18" rx="4" fill="#333" />
        </g>
      )}
      {avatar.extra === 'barba' && <path d="M36 70 Q40 96 60 96 Q80 96 84 70 Q74 86 60 86 Q46 86 36 70 Z" fill={hair} />}
    </svg>
  )
}

const SCENE_TEXT_IT: Record<Scene, string> = {
  idle: '',
  watch: 'Tic tac… il negozio è fermo da mezz’ora.',
  cheer: 'Grande! Così si fa!',
}
const SCENE_TEXT_EN: Record<Scene, string> = {
  idle: '',
  watch: 'Tick tock… the shop has been still for half an hour.',
  cheer: 'Great! That’s the way!',
}

/**
 * The shop seen from above the counter: shelves of binders, the boss on top
 * (with the scene), the people at the counter. Clicking the boss opens
 * "Parla col capo" when `onBoss` is given.
 */
export function ShopMap({
  boss,
  people,
  scene,
  lang,
  onBoss,
  talkLabel,
}: {
  boss: { avatar: Avatar; label: string } | null
  people: { id: string; avatar: Avatar; label: string; scene?: Scene }[]
  scene: Scene
  lang: string
  onBoss?: () => void
  talkLabel?: string
}) {
  const [open, setOpen] = useState(false)
  const text = (lang === 'en' ? SCENE_TEXT_EN : SCENE_TEXT_IT)[scene]
  return (
    <div className="shop-map">
      <svg className="shop-room" viewBox="0 0 600 240" preserveAspectRatio="none" aria-hidden="true">
        <rect width="600" height="240" fill="var(--surface-2)" />
        <rect y="0" width="600" height="70" fill="var(--grid)" />
        {[30, 150, 270, 390, 510].map((x) => (
          <g key={x}>
            <rect x={x} y="12" width="80" height="46" rx="4" fill="var(--border)" />
            {[0, 1, 2, 3, 4, 5].map((i) => (
              <rect key={i} x={x + 6 + i * 12} y="18" width="9" height="34" rx="2" fill={['#d33a2c', '#2a78d6', '#f2c230', '#2e9e5b', '#7b4fd6', '#f08a24'][(i + x / 30) % 6]} opacity="0.75" />
            ))}
          </g>
        ))}
        <rect x="40" y="196" width="520" height="34" rx="8" fill="var(--axis)" />
        <rect x="60" y="188" width="80" height="12" rx="3" fill="var(--border)" />
      </svg>
      {boss && (
        <div className="shop-boss">
          {text && <p className={`shop-bubble shop-bubble-${scene}`}>{text}</p>}
          <button
            type="button"
            className="shop-person"
            aria-label={boss.label}
            aria-expanded={onBoss ? open : undefined}
            onClick={() => onBoss && setOpen(!open)}
            disabled={!onBoss}
          >
            <AvatarFigure avatar={boss.avatar} scene={scene} size={78} title={boss.label} />
          </button>
          {open && onBoss && (
            <button type="button" className="button primary small shop-talk" onClick={() => { setOpen(false); onBoss() }}>
              💬 {talkLabel}
            </button>
          )}
          {scene === 'cheer' && <Confetti />}
        </div>
      )}
      <div className="shop-counter">
        {people.map((p) => (
          <div key={p.id} className="shop-person-static">
            <AvatarFigure avatar={p.avatar} scene={p.scene ?? 'idle'} size={64} title={p.label} />
            <span className="small">{p.label}</span>
          </div>
        ))}
      </div>
    </div>
  )
}

function Confetti({ pieces = 18 }: { pieces?: number }) {
  const colors = ['#d33a2c', '#2a78d6', '#f2c230', '#2e9e5b', '#7b4fd6', '#f08a24']
  return (
    <span className="confetti" aria-hidden="true">
      {Array.from({ length: pieces }, (_, i) => (
        <i key={i} style={{ left: `${(i * 53) % 100}%`, background: colors[i % colors.length], animationDelay: `${(i % 6) * 0.12}s` }} />
      ))}
    </span>
  )
}

/** "Hai sbloccato un nuovo badge!": the boss cheers, the medal spins in, confetti. */
export function BadgeClip({
  names,
  boss,
  lang,
  onClose,
}: {
  names: string[]
  boss: Avatar | null
  lang: string
  onClose: () => void
}) {
  const closeRef = useRef<HTMLButtonElement | null>(null)
  useEffect(() => {
    closeRef.current?.focus()
  }, [])
  const it = lang !== 'en'
  // On the page itself: a panel around it must not hold the overlay inside.
  return createPortal(
    <div className="badge-clip" role="dialog" aria-modal="true" aria-labelledby="badge-clip-title">
      <div className="badge-clip-card">
        <Confetti pieces={28} />
        {boss && (
          <div className="badge-clip-boss">
            <AvatarFigure avatar={boss} scene="cheer" size={90} />
          </div>
        )}
        <div className="badge-medal" aria-hidden="true">
          <span>★</span>
        </div>
        <h2 id="badge-clip-title">{it ? 'Congratulazioni!' : 'Congratulations!'}</h2>
        <p>
          {it ? (names.length > 1 ? 'Hai sbloccato nuovi badge:' : 'Hai sbloccato un nuovo badge:') : names.length > 1 ? 'You unlocked new badges:' : 'You unlocked a new badge:'}
        </p>
        <p className="badge-clip-names">{names.join(' · ')}</p>
        <button ref={closeRef} type="button" className="primary" onClick={onClose}>
          {it ? 'Grazie capo!' : 'Thanks, boss!'}
        </button>
      </div>
    </div>,
    document.body,
  )
}

/** The team's formation: the boss in front, everybody else behind, with their badges. */
export function TeamFormation({
  members,
}: {
  members: { id: string; avatar: Avatar; label: string; owner: boolean; badges?: number; cheer?: boolean; red: boolean }[]
}) {
  const boss = members.filter((m) => m.owner)
  const staff = members.filter((m) => !m.owner)
  const one = (m: (typeof members)[number], size: number) => (
    <figure key={m.id} className={`formation-person${m.red ? ' red' : ''}`}>
      <AvatarFigure avatar={m.avatar} scene={(m.cheer ?? (m.badges ?? 0) > 0) && !m.red ? 'cheer' : 'idle'} size={size} title={m.label} />
      <figcaption className="small">
        {m.label}
        {(m.badges ?? 0) > 0 && <span className="formation-badges"> ★ {m.badges}</span>}
      </figcaption>
    </figure>
  )
  return (
    <div className="formation">
      <div className="formation-row back">{staff.map((m) => one(m, 70))}</div>
      <div className="formation-row front">{boss.map((m) => one(m, 92))}</div>
    </div>
  )
}

/** Choose your avatar: one select per piece, live preview. */
export function AvatarEditor({
  avatar,
  parts,
  onSave,
  lang,
}: {
  avatar: Avatar
  parts: Record<keyof Avatar, string[]>
  onSave: (avatar: Avatar) => Promise<void>
  lang: string
}) {
  const [draft, setDraft] = useState<Avatar>(avatar)
  const [saved, setSaved] = useState(false)
  const it = lang !== 'en'
  const names: Record<keyof Avatar, string> = it
    ? { skin: 'Pelle', hair: 'Capelli', hair_color: 'Colore dei capelli', shirt: 'Maglia', extra: 'Extra' }
    : { skin: 'Skin', hair: 'Hair', hair_color: 'Hair colour', shirt: 'Shirt', extra: 'Extra' }
  return (
    <details className="avatar-editor">
      <summary>{it ? 'Il mio avatar' : 'My avatar'}</summary>
      <div className="avatar-editor-body">
        <AvatarFigure avatar={draft} size={90} />
        <div className="avatar-editor-fields">
          {(Object.keys(names) as (keyof Avatar)[]).map((key) => (
            <label key={key} className="biz-field">
              {names[key]}
              <select value={draft[key]} onChange={(event) => { setSaved(false); setDraft({ ...draft, [key]: event.target.value }) }}>
                {(parts[key] ?? []).map((value) => (
                  <option key={value} value={value}>
                    {value}
                  </option>
                ))}
              </select>
            </label>
          ))}
          <button type="button" className="button secondary small" onClick={() => void onSave(draft).then(() => setSaved(true))}>
            {saved ? (it ? 'Salvato ✓' : 'Saved ✓') : it ? 'Salva' : 'Save'}
          </button>
        </div>
      </div>
    </details>
  )
}

/** A bell with what is waiting; the number grows and the bell rings when something new arrives. */
export function NotificationBell({ count, label, onClick }: { count: number; label: string; onClick: () => void }) {
  const [ring, setRing] = useState(false)
  const previous = useRef(count)
  useEffect(() => {
    if (count > previous.current) {
      setRing(true)
      const timer = window.setTimeout(() => setRing(false), 1200)
      previous.current = count
      return () => window.clearTimeout(timer)
    }
    previous.current = count
  }, [count])
  return (
    <button type="button" className={`notify-bell${ring ? ' ring' : ''}`} aria-label={`${label}: ${count}`} onClick={onClick}>
      <span aria-hidden="true">🔔</span>
      {count > 0 && <span className="notify-count">{count > 99 ? '99+' : count}</span>}
    </button>
  )
}
