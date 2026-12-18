// The trainer profile: the first-sign-in step (name, date of birth, province;
// the rest optional), then the profile with its badges and the wishlist.
import { useEffect, useState, type FormEvent } from 'react'
import { AccountError, setProfileBrief, signOut, useAccount } from '../account'
import { AccountPanel } from '../components/AccountPanel'
import { BadgeGrid, CardThumb, DEFAULT_DRAWN, DRAWN_PARTS, FavoritePicker, ProfileFace } from '../components/ProfileParts'
import { AvatarFigure, type Avatar } from '../components/TeamAvatar'
import {
  getProfile,
  PHOTO_ACCEPT,
  PhotoError,
  preparePhoto,
  PROVINCES,
  provinceName,
  removePhoto,
  saveProfile,
  TYPE_NAMES,
  uploadPhoto,
  useWishlist,
  wishAdd,
  wishRemove,
  type Badge,
  type GameChoice,
  type Interest,
  type Playing,
  type Profile,
  type ProfileCard,
  type Sex,
} from '../profile'
import { useProfileStrings } from '../profileStrings'
import { paths, useTitle } from '../router'

const SEXES: Sex[] = ['f', 'm', 'x', 'nd']
const PLAYINGS: Playing[] = ['lt1', '1-3', '3-10', 'gt10']
const INTERESTS: Interest[] = ['collezione', 'gioco', 'scambi']
const GAMES: GameChoice[] = ['pokemon', 'magic', 'onepiece', 'yugioh']

function today(): string {
  const now = new Date()
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`
}

function ageOn(birth: string, on: string): number {
  const [by, bm, bd] = birth.split('-').map(Number)
  const [ty, tm, td] = on.split('-').map(Number)
  return ty - by - (tm < bm || (tm === bm && td < bd) ? 1 : 0)
}

/** The profile's form: the first-sign-in step, or changing it later. */
export function ProfileForm({
  initial,
  first,
  onDone,
  onCancel,
}: {
  initial: Profile | null
  first: boolean
  onDone: (profile: Profile, badges: Badge[]) => void
  onCancel?: () => void
}) {
  const { p, lang } = useProfileStrings()
  const [nickname, setNickname] = useState(initial?.nickname ?? '')
  const [birth, setBirth] = useState(initial?.birth_date ?? '')
  const [province, setProvince] = useState(initial?.province ?? '')
  const [sex, setSex] = useState<Sex | ''>(initial?.sex ?? '')
  const [playing, setPlaying] = useState<Playing | null>(initial?.playing_since ?? null)
  const [interests, setInterests] = useState<Interest[]>(initial?.interests ?? [])
  const [games, setGames] = useState<GameChoice[]>(initial?.games ?? [])
  const [fav, setFav] = useState<ProfileCard | null>(initial?.fav_card ?? null)
  const [drawn, setDrawn] = useState<Avatar>(initial?.drawn ?? DEFAULT_DRAWN)
  const [photo, setPhoto] = useState<string | null>(initial?.photo ?? null)
  const [newPhoto, setNewPhoto] = useState<string | null>(null)
  const [photoError, setPhotoError] = useState<string | null>(null)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [saving, setSaving] = useState(false)
  const [tooYoung, setTooYoung] = useState(false)

  const shownPhoto = newPhoto ?? photo

  const choosePhoto = async (file: File | undefined) => {
    if (!file) return
    setPhotoError(null)
    try {
      setNewPhoto(await preparePhoto(file))
    } catch (error) {
      setPhotoError(error instanceof PhotoError && error.kind === 'too-big' ? p.photoTooBig : p.photoUnreadable)
    }
  }

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    const missing: Record<string, string> = {}
    if (nickname.trim().length < 2) missing.nickname = p.required
    if (!birth) missing.birth_date = p.required
    if (!province) missing.province = p.required
    setErrors(missing)
    if (Object.keys(missing).length > 0) return
    if (ageOn(birth, today()) < 14) {
      setTooYoung(true)
      return
    }
    setSaving(true)
    try {
      let answer = await saveProfile(
        { nickname, birth_date: birth, province, sex: sex || null, playing_since: playing, interests, games, fav_card_id: fav?.card_id ?? null, drawn },
        lang,
      )
      if (newPhoto) {
        answer = { ...answer, profile: (await uploadPhoto(newPhoto, lang)).profile }
      } else if (initial?.photo && !photo) {
        answer = { ...answer, profile: (await removePhoto(lang)).profile }
      }
      const saved = answer.profile as Profile
      setProfileBrief({ nickname: saved.nickname, drawn: saved.drawn, photo: saved.photo })
      onDone(saved, answer.badges)
    } catch (error) {
      if (error instanceof AccountError && error.field) setErrors({ [error.field]: error.message })
      else setErrors({ form: error instanceof AccountError && error.status === 0 ? p.loadError : String((error as Error).message) })
    } finally {
      setSaving(false)
    }
  }

  if (tooYoung) {
    return (
      <div className="panel profile-young">
        <p>{p.tooYoung}</p>
        <button type="button" className="button" onClick={() => void signOut()}>
          {p.signOut}
        </button>
      </div>
    )
  }

  const toggleInterest = (interest: Interest) =>
    setInterests(interests.includes(interest) ? interests.filter((i) => i !== interest) : [...interests, interest])

  return (
    <form className="profile-form" onSubmit={(event) => void submit(event)} noValidate>
      <fieldset className="panel">
        <legend>{p.required}</legend>
        <label className="profile-field">
          <span>{p.nickname}</span>
          <input value={nickname} maxLength={30} autoComplete="nickname" onChange={(event) => { setNickname(event.target.value); setErrors({ ...errors, nickname: '' }) }} aria-invalid={Boolean(errors.nickname) || undefined} />
          <span className={errors.nickname ? 'error small' : 'small'}>{errors.nickname ?? p.nicknameHint}</span>
        </label>
        <div className="profile-row">
          <label className="profile-field">
            <span>{p.birthDate}</span>
            <input type="date" value={birth} max={today()} min="1915-01-01" autoComplete="bday" onChange={(event) => { setBirth(event.target.value); setErrors({ ...errors, birth_date: '' }) }} aria-invalid={Boolean(errors.birth_date) || undefined} />
            <span className={errors.birth_date ? 'error small' : 'small'}>{errors.birth_date ?? p.birthHint}</span>
          </label>
          <label className="profile-field">
            <span>{p.province}</span>
            <select value={province} onChange={(event) => { setProvince(event.target.value); setErrors({ ...errors, province: '' }) }} aria-invalid={Boolean(errors.province) || undefined}>
              <option value="">{p.choose}</option>
              {PROVINCES.map(([region, list]) => (
                <optgroup key={region} label={region}>
                  {list.map(([code, name]) => (
                    <option key={code} value={code}>
                      {name} ({code})
                    </option>
                  ))}
                </optgroup>
              ))}
              <option value="EE">{p.outsideItaly}</option>
            </select>
            <span className={errors.province ? 'error small' : 'small'}>{errors.province ?? p.provinceHint}</span>
          </label>
        </div>
      </fieldset>

      <fieldset className="panel">
        <legend>{p.optional}</legend>
        <div className="profile-photo-row">
          <ProfileFace profile={{ nickname, drawn, photo: null }} photo={shownPhoto} size={88} />
          <div className="profile-photo-actions">
            <span className="profile-label">{p.photo}</span>
            <label className="button secondary small profile-upload">
              {p.photoUpload}
              <input type="file" accept={PHOTO_ACCEPT} onChange={(event) => void choosePhoto(event.target.files?.[0])} />
            </label>
            {shownPhoto && (
              <button type="button" className="text-button" onClick={() => { setNewPhoto(null); setPhoto(null) }}>
                {p.photoRemove}
              </button>
            )}
            <span className={photoError ? 'error small' : 'small'}>{photoError ?? p.photoHint}</span>
          </div>
        </div>
        {!shownPhoto && (
          <details className="profile-drawn">
            <summary>{p.drawnTitle}</summary>
            <div className="profile-drawn-body">
              <AvatarFigure avatar={drawn} size={80} />
              <div className="profile-drawn-fields">
                {(Object.keys(DRAWN_PARTS) as (keyof Avatar)[]).map((piece) => (
                  <select key={piece} aria-label={piece} value={drawn[piece]} onChange={(event) => setDrawn({ ...drawn, [piece]: event.target.value })}>
                    {DRAWN_PARTS[piece].map((value) => (
                      <option key={value} value={value}>
                        {value}
                      </option>
                    ))}
                  </select>
                ))}
              </div>
            </div>
          </details>
        )}

        <label className="profile-field">
          <span>{p.sex}</span>
          <select value={sex} onChange={(event) => setSex(event.target.value as Sex | '')}>
            <option value="">{p.choose}</option>
            {SEXES.map((value) => (
              <option key={value} value={value}>
                {p.sexes[value]}
              </option>
            ))}
          </select>
        </label>

        <div className="profile-field" role="group" aria-label={p.playing}>
          <span>{p.playing}</span>
          <div className="profile-chips">
            {PLAYINGS.map((value) => (
              <button key={value} type="button" className="profile-chip" aria-pressed={playing === value} onClick={() => setPlaying(playing === value ? null : value)}>
                {p.playings[value]}
              </button>
            ))}
          </div>
        </div>

        <div className="profile-field" role="group" aria-label={p.interests}>
          <span>{p.interests}</span>
          <div className="profile-chips">
            {INTERESTS.map((value) => (
              <button key={value} type="button" className="profile-chip" aria-pressed={interests.includes(value)} onClick={() => toggleInterest(value)}>
                {p.interestNames[value]}
              </button>
            ))}
          </div>
        </div>

        <div className="profile-field" role="group" aria-label={p.games}>
          <span>{p.games}</span>
          <div className="profile-chips">
            {GAMES.map((value) => (
              <button
                key={value}
                type="button"
                className="profile-chip"
                aria-pressed={games.includes(value)}
                onClick={() => setGames(games.includes(value) ? games.filter((g) => g !== value) : [...games, value])}
              >
                {p.gameNames[value]}
              </button>
            ))}
          </div>
        </div>

        <div className="profile-field">
          <span>{p.favorite}</span>
          <FavoritePicker value={fav} onChange={setFav} />
          <span className="small">{p.favoriteHint}</span>
        </div>
      </fieldset>

      <p className="small profile-privacy">
        {p.privacyNote} <a href={`${paths.privacy}#profilo`}>{p.privacyLink}</a>
      </p>
      {errors.form && <p className="error">{errors.form}</p>}
      <div className="profile-actions">
        <button type="submit" className="button" disabled={saving}>
          {saving ? p.saving : first ? p.start : p.save}
        </button>
        {onCancel && (
          <button type="button" className="button secondary" onClick={onCancel}>
            {p.cancel}
          </button>
        )}
      </div>
    </form>
  )
}

/** The first-sign-in step, before anything else of the app. */
export function FirstProfilePage() {
  const { p } = useProfileStrings()
  useTitle(p.firstTitle)
  return (
    <section className="page narrow profile-first">
      <div className="profile-first-head">
        <h1>{p.firstTitle}</h1>
        <p className="lead">{p.firstIntro}</p>
      </div>
      <ProfileForm initial={null} first onDone={() => {}} />
    </section>
  )
}

/** /profilo: the profile, the badges and the wishlist. */
export function ProfilePage() {
  const { p, lang } = useProfileStrings()
  useTitle(p.title)
  const account = useAccount()
  const [data, setData] = useState<{ profile: Profile | null; badges: Badge[] } | null>(null)
  const [error, setError] = useState(false)
  const [editing, setEditing] = useState(false)
  const signedIn = account.status === 'signed-in'

  useEffect(() => {
    if (!signedIn) return
    let live = true
    getProfile(lang)
      .then((answer) => live && setData(answer))
      .catch(() => live && setError(true))
    return () => {
      live = false
    }
  }, [signedIn, lang])

  if (account.status === 'signed-out') {
    return (
      <section className="page narrow">
        <h1>{p.signInTitle}</h1>
        <AccountPanel title={p.signInTitle} pitch={p.signInPitch} />
      </section>
    )
  }
  if (error) return <p className="error">{p.loadError}</p>
  if (!data?.profile) return null
  const profile = data.profile

  if (editing) {
    return (
      <section className="page narrow">
        <h1>{p.edit}</h1>
        <ProfileForm
          initial={profile}
          first={false}
          onDone={(saved, badges) => {
            setData({ profile: saved, badges })
            setEditing(false)
          }}
          onCancel={() => setEditing(false)}
        />
      </section>
    )
  }
  return (
    <section className="page profile-page">
      <ProfileHero profile={profile} onEdit={() => setEditing(true)} />
      <section className="panel">
        <div className="panel-head">
          <h2>{p.badgesTitle}</h2>
          <span className="small">{p.badgesIntro}</span>
        </div>
        <BadgeGrid badges={data.badges} />
      </section>
      <WishlistPanel />
    </section>
  )
}

function ProfileHero({ profile, onEdit }: { profile: Profile; onEdit: () => void }) {
  const { p, lang } = useProfileStrings()
  const since = new Date(profile.created_at * 1000).toLocaleDateString(lang === 'en' ? 'en-GB' : 'it-IT', { month: 'long', year: 'numeric' })
  const type = profile.fav_card?.type ? TYPE_NAMES[profile.fav_card.type] : null
  return (
    <div className="panel profile-hero">
      <ProfileFace profile={profile} size={112} />
      <div className="profile-hero-text">
        <h1>{profile.nickname}</h1>
        <p className="small">{p.since(since)}</p>
        <ul className="profile-tags">
          <li>{p.ageBand(profile.age_band)}</li>
          <li>{provinceName(profile.province, lang)}</li>
          {profile.playing_since && <li>{p.playings[profile.playing_since]}</li>}
          {profile.interests.map((interest) => (
            <li key={interest}>{p.interestNames[interest]}</li>
          ))}
          {(profile.games ?? []).map((game) => (
            <li key={game}>{p.gameNames[game]}</li>
          ))}
        </ul>
        <button type="button" className="button secondary small" onClick={onEdit}>
          {p.edit}
        </button>
      </div>
      {profile.fav_card && (
        <a className="profile-fav" href={paths.card(profile.fav_card.card_id)} style={type ? { ['--type' as string]: type.color } : undefined}>
          <CardThumb card={profile.fav_card} width={110} />
          <span className="small">{p.favorite}</span>
          {type && <span className="profile-type">{type[lang]}</span>}
        </a>
      )}
    </div>
  )
}

function WishlistPanel() {
  const { p, lang } = useProfileStrings()
  const wish = useWishlist(lang)
  const [prices, setPrices] = useState<Record<string, string>>({})
  const savePrice = (cardId: string) => {
    const text = (prices[cardId] ?? '').replace(',', '.').trim()
    const value = text === '' ? null : Number(text)
    if (value !== null && (!Number.isFinite(value) || value <= 0)) return
    void wishAdd(cardId, value, lang)
  }
  return (
    <section className="panel">
      <div className="panel-head">
        <h2>{p.wishlistTitle}</h2>
        <span className="small">{p.wishlistIntro}</span>
      </div>
      {wish.status === 'ready' && wish.items.length === 0 && <p className="muted">{p.wishlistEmpty}</p>}
      <ul className="wish-list">
        {wish.items.map((item) => (
          <li key={item.card_id}>
            <a href={paths.card(item.card_id)}>
              <CardThumb card={item} width={48} />
            </a>
            <div className="wish-text">
              <a href={paths.card(item.card_id)}>
                <strong>{item.name}</strong>
              </a>
              <span className="small">
                {item.set_name} · {item.number}
              </span>
            </div>
            <label className="wish-price small">
              {p.maxPrice}
              <span>
                <input
                  inputMode="decimal"
                  placeholder={p.maxPriceNone}
                  value={prices[item.card_id] ?? (item.max_price == null ? '' : String(item.max_price).replace('.', lang === 'en' ? '.' : ','))}
                  onChange={(event) => setPrices({ ...prices, [item.card_id]: event.target.value })}
                  onBlur={() => savePrice(item.card_id)}
                />
                €
              </span>
            </label>
            <button type="button" className="text-button" onClick={() => void wishRemove(item.card_id, lang)} aria-label={`${p.remove} ${item.name}`}>
              {p.remove}
            </button>
          </li>
        ))}
      </ul>
    </section>
  )
}

/** On a card's page: add it to the wishlist, or see it is there. */
export function WishButton({ cardId }: { cardId: string }) {
  const { p, lang } = useProfileStrings()
  const wish = useWishlist(lang)
  const [busy, setBusy] = useState(false)
  const inList = wish.items.some((item) => item.card_id === cardId)
  return (
    <button
      type="button"
      className={`button secondary small wish-button${inList ? ' on' : ''}`}
      aria-pressed={inList}
      disabled={busy || wish.status !== 'ready'}
      onClick={() => {
        setBusy(true)
        void (inList ? wishRemove(cardId, lang) : wishAdd(cardId, null, lang)).finally(() => setBusy(false))
      }}
    >
      {inList ? p.inWish : p.addWish}
    </button>
  )
}
