// Pieces of the trainer profile: the round face (photo or drawn avatar), the
// badge medals and the picker of the favourite card.
import { useEffect, useState } from 'react'
import { searchCards, type CardSummary } from '../api/client'
import { useLang } from '../i18n'
import { TYPE_NAMES, type Badge, type BadgeGroup, type ProfileBrief, type ProfileCard } from '../profile'
import { useProfileStrings } from '../profileStrings'
import { useImageFallback } from '../useImageFallback'
import { AvatarFigure, type Avatar } from './TeamAvatar'

export const DEFAULT_DRAWN: Avatar = { skin: 's2', hair: 'corti', hair_color: 'castano', shirt: 'rosso', extra: 'niente' }

/** The pieces of the drawn avatar (the same as the Team's, account/src/biz/team.php). */
export const DRAWN_PARTS: Record<keyof Avatar, string[]> = {
  skin: ['s1', 's2', 's3', 's4', 's5', 's6'],
  hair: ['corti', 'lunghi', 'raccolti', 'cresta', 'ricci', 'calvo'],
  hair_color: ['nero', 'castano', 'biondo', 'rosso', 'grigio', 'blu', 'rosa'],
  shirt: ['rosso', 'blu', 'verde', 'giallo', 'viola', 'nero', 'arancio'],
  extra: ['niente', 'occhiali', 'cappello', 'cuffie', 'barba'],
}

/** The person's face in a circle: the photo when there is one, else the drawn avatar. */
export function ProfileFace({ profile, size = 40, photo }: { profile: Pick<ProfileBrief, 'drawn' | 'photo' | 'nickname'>; size?: number; photo?: string | null }) {
  const source = photo !== undefined ? photo : profile.photo
  return (
    <span className="profile-face" style={{ width: size, height: size }}>
      {source ? (
        <img src={source} alt="" width={size} height={size} />
      ) : (
        <span className="profile-face-drawn" style={{ width: size * 1.1, marginTop: size * 0.02 }}>
          <AvatarFigure avatar={profile.drawn ?? DEFAULT_DRAWN} size={size * 1.1} title={profile.nickname} />
        </span>
      )}
    </span>
  )
}

const TIERS = ['locked', 'bronze', 'silver', 'gold', 'platinum', 'diamond']

/** A small drawing for each badge (plain shapes, no artwork of the game). */
function BadgeIcon({ id, type }: { id: Badge['id']; type: string | null }) {
  const stroke = { fill: 'none', stroke: 'currentColor', strokeWidth: 3, strokeLinecap: 'round' as const, strokeLinejoin: 'round' as const }
  switch (id) {
    case 'collezionista':
    case 'mtg_collezionista':
      return (
        <g {...stroke}>
          <rect x="17" y="14" width="18" height="24" rx="3" transform="rotate(-12 26 26)" />
          <rect x="23" y="13" width="18" height="24" rx="3" />
          <rect x="29" y="14" width="18" height="24" rx="3" transform="rotate(12 38 26)" fill="currentColor" fillOpacity="0.25" />
        </g>
      )
    case 'cacciatore':
    case 'mtg_mitiche':
      return <path {...stroke} d="M20 22 L26 14 H38 L44 22 L32 44 Z M20 22 H44 M28 14 L26 22 L32 44 L38 22 L36 14" />
    case 'completista':
      return <path {...stroke} d="M22 14 H42 V22 A10 10 0 0 1 22 22 Z M22 17 H16 A6 6 0 0 0 22 26 M42 17 H48 A6 6 0 0 1 42 26 M32 32 V38 M24 44 H40 M27 38 H37 V44" />
    case 'occhio':
      return (
        <g {...stroke}>
          <path d="M12 29 Q32 10 52 29 Q32 48 12 29 Z" />
          <circle cx="32" cy="29" r="6" fill="currentColor" />
        </g>
      )
    case 'mercante':
    case 'mtg_mercante':
      return <path {...stroke} d="M14 22 H44 L37 15 M50 36 H20 L27 43" />
    case 'duellante':
      return <path {...stroke} d="M16 14 L44 42 M48 14 L20 42 M38 42 L46 34 M26 42 L18 34 M44 46 L48 42 M20 46 L16 42" />
    case 'veterano':
      return <path {...stroke} d="M32 10 L36 19 L46 20 L38 26 L41 36 L32 31 L23 36 L26 26 L18 20 L28 19 Z M20 42 L32 48 L44 42" />
    case 'sognatore':
    case 'mtg_sognatore':
      return <path {...stroke} d="M30 12 L33 24 L45 27 L33 30 L30 42 L27 30 L15 27 L27 24 Z M45 38 L46.5 42 L50 43 L46.5 44 L45 48 L43.5 44 L40 43 L43.5 42 Z" />
    case 'mtg_piani':
      return (
        <g {...stroke}>
          <circle cx="32" cy="29" r="10" fill="currentColor" fillOpacity="0.25" />
          <ellipse cx="32" cy="29" rx="20" ry="7" transform="rotate(-20 32 29)" />
          <circle cx="50" cy="22" r="2.5" fill="currentColor" />
        </g>
      )
    case 'mtg_antiquario':
      return <path {...stroke} d="M20 12 H44 M20 46 H44 M23 12 C23 24 41 24 41 29 C41 34 23 34 23 46 M41 12 C41 24 23 24 23 29 C23 34 41 34 41 46 M27 41 H37" />
    case 'tipo': {
      const color = type ? TYPE_NAMES[type]?.color ?? '#999' : '#999'
      return (
        <g>
          <circle cx="32" cy="29" r="15" fill={color} stroke="currentColor" strokeWidth="3" />
          <circle cx="32" cy="29" r="6" fill="#fff" />
        </g>
      )
    }
  }
}

/** One badge: a medal with its colour by level, the pips of the levels, name and progress. */
export function BadgeMedal({ badge }: { badge: Badge }) {
  const { p, lang } = useProfileStrings()
  const tier = badge.max_level === 1 ? (badge.level ? 'gold' : 'locked') : TIERS[Math.min(badge.level, 5)]
  const type = badge.id === 'tipo' && typeof badge.value === 'string' ? badge.value : null
  const name = type ? p.typeTrainer(TYPE_NAMES[type]?.[lang] ?? type) : p.badges[badge.id].name
  const locked = badge.level === 0
  const progress =
    badge.max_level === 1 || typeof badge.value !== 'number'
      ? p.badges[badge.id].what
      : badge.next != null
        ? p.next(badge.value, badge.next)
        : p.maxLevel
  return (
    <li className={`tb-medal tier-${tier}${locked ? ' locked' : ''}`}>
      <svg viewBox="0 0 64 64" width="64" height="64" aria-hidden="true">
        <path className="tb-ribbon" d="M20 46 L14 62 L24 58 L28 64 L32 50 L36 64 L40 58 L50 62 L44 46 Z" />
        <circle className="tb-disc" cx="32" cy="29" r="26" />
        <circle className="tb-ring" cx="32" cy="29" r="21" />
        <g className="tb-icon">
          <BadgeIcon id={badge.id} type={type} />
        </g>
      </svg>
      <strong>{name}</strong>
      {badge.max_level > 1 && (
        <span className="tb-pips" aria-label={p.levelOf(badge.level, badge.max_level)}>
          {Array.from({ length: badge.max_level }, (_, i) => (
            <span key={i} className={i < badge.level ? 'on' : ''} />
          ))}
        </span>
      )}
      <span className="tb-level">{badge.max_level > 1 ? p.levelNames[Math.min(badge.level, 5)] : locked ? p.levelNames[0] : ''}</span>
      <span className="small">{locked ? p.badges[badge.id].what : progress}</span>
    </li>
  )
}

/**
 * The badges by group: general, Pokémon, Magic. A game's group shows once
 * the person has something of that game (Pokémon always).
 */
export function BadgeGrid({ badges }: { badges: Badge[] }) {
  const { p } = useProfileStrings()
  const groups: BadgeGroup[] = ['general', 'pokemon', 'magic']
  return (
    <>
      {groups.map((group) => {
        const list = badges.filter((badge) => (badge.group ?? 'pokemon') === group)
        const started = list.some((badge) => badge.level > 0 || (typeof badge.value === 'number' && badge.value > 0))
        if (list.length === 0 || (group === 'magic' && !started)) return null
        // Earned first (highest level first), then the ones still to unlock.
        const sorted = [...list].sort((a, b) => b.level / b.max_level - a.level / a.max_level)
        return (
          <div key={group} className="tb-group">
            <h3>{p.badgeGroups[group]}</h3>
            <ul className="tb-grid">
              {sorted.map((badge) => (
                <BadgeMedal key={badge.id} badge={badge} />
              ))}
            </ul>
          </div>
        )
      })}
    </>
  )
}

/** A card's small picture, with the English one when the other does not load. */
export function CardThumb({ card, width = 72 }: { card: Pick<ProfileCard, 'image_url' | 'image_fallback_url' | 'name'>; width?: number }) {
  const image = useImageFallback(card.image_url, card.image_fallback_url)
  return image.src ? (
    <img className="profile-thumb" src={image.src} onError={image.onError} alt={card.name} width={width} loading="lazy" />
  ) : (
    <span className="profile-thumb empty" style={{ width, height: width * 1.4 }} />
  )
}

/** Pick the favourite Pokémon among the cards: a search, a few results with their picture. */
export function FavoritePicker({ value, onChange }: { value: ProfileCard | null; onChange: (card: ProfileCard | null) => void }) {
  const { p } = useProfileStrings()
  const { lang } = useLang()
  const [query, setQuery] = useState('')
  const [results, setResults] = useState<CardSummary[] | null>(null)
  const [open, setOpen] = useState(value === null)

  useEffect(() => {
    if (query.trim().length < 2) {
      setResults(null)
      return
    }
    const controller = new AbortController()
    const timer = setTimeout(() => {
      searchCards(query.trim(), lang, 12, controller.signal)
        .then((answer) => setResults(answer.results))
        .catch(() => {})
    }, 300)
    return () => {
      clearTimeout(timer)
      controller.abort()
    }
  }, [query, lang])

  if (value && !open) {
    return (
      <div className="fav-chosen">
        <CardThumb card={value} width={56} />
        <div>
          <strong>{value.name}</strong>
          <span className="small">
            {value.set_name} · {value.number}
          </span>
        </div>
        <button type="button" className="button secondary small" onClick={() => setOpen(true)}>
          {p.favoriteChange}
        </button>
        <button type="button" className="text-button" onClick={() => onChange(null)}>
          {p.favoriteRemove}
        </button>
      </div>
    )
  }
  return (
    <div className="fav-picker">
      <input type="search" value={query} placeholder={p.favoriteSearch} aria-label={p.favorite} onChange={(event) => setQuery(event.target.value)} />
      {results && results.length === 0 && <p className="small">{p.favoriteNone}</p>}
      {results && results.length > 0 && (
        <ul className="fav-results">
          {results.map((card) => (
            <li key={card.card_id}>
              <button
                type="button"
                onClick={() => {
                  onChange({
                    card_id: card.card_id,
                    name: card.name,
                    image_url: card.image_url,
                    image_fallback_url: card.image_fallback_url ?? null,
                    set_name: card.set_name,
                    number: card.local_number + (card.set_total ? `/${card.set_total}` : ''),
                    type: null,
                  })
                  setOpen(false)
                  setQuery('')
                }}
              >
                <CardThumb card={{ ...card, image_fallback_url: card.image_fallback_url ?? null }} width={64} />
                <strong className="fav-name">{card.name}</strong>
                <span className="small">{card.set_name}</span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
