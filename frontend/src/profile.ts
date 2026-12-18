// The trainer profile (account/src/profile.php): who the person is, the photo
// or drawn avatar, the badges and the wishlist. Asked at the first sign-in;
// only in the personal area.
import { useSyncExternalStore } from 'react'
import { getAccount, onAccountChange, personalAllowed, request } from './account'
import type { Lang } from './api/client'
import type { Avatar } from './components/TeamAvatar'

export type Sex = 'm' | 'f' | 'x' | 'nd'
export type Playing = 'lt1' | '1-3' | '3-10' | 'gt10'
export type Interest = 'collezione' | 'gioco' | 'scambi'
export type GameChoice = 'pokemon' | 'magic' | 'onepiece' | 'yugioh'

export type ProfileCard = {
  card_id: string
  name: string
  image_url: string | null
  image_fallback_url: string | null
  set_name: string
  number: string
  type: string | null
}

export type Profile = {
  nickname: string
  birth_date: string
  age_band: string
  adult: boolean
  province: string
  sex: Sex | null
  playing_since: Playing | null
  interests: Interest[]
  games: GameChoice[]
  fav_card: ProfileCard | null
  drawn: Avatar | null
  photo: string | null
  created_at: number
}

/** What /me says: enough for the top bar, null until the first-sign-in step is done. */
export type ProfileBrief = { nickname: string; drawn: Avatar | null; photo: string | null }

export type BadgeId =
  | 'collezionista'
  | 'cacciatore'
  | 'completista'
  | 'occhio'
  | 'mercante'
  | 'duellante'
  | 'veterano'
  | 'sognatore'
  | 'tipo'
  | 'mtg_collezionista'
  | 'mtg_mitiche'
  | 'mtg_piani'
  | 'mtg_antiquario'
  | 'mtg_mercante'
  | 'mtg_sognatore'

/** general: scans and years of play; the others: that game's cards only. */
export type BadgeGroup = 'general' | 'pokemon' | 'magic'

export type Badge = {
  id: BadgeId
  group: BadgeGroup
  level: number
  max_level: number
  value: number | string | null
  next: number | null
}

export type ProfileInput = {
  nickname: string
  birth_date: string
  province: string
  sex: Sex | null
  playing_since: Playing | null
  interests: Interest[]
  games: GameChoice[]
  fav_card_id: string | null
  drawn?: Avatar
}

export type WishItem = ProfileCard & { max_price: number | null; added_at: number }

type ProfileAnswer = { profile: Profile | null; badges: Badge[] }

export function getProfile(lang: Lang) {
  return request<ProfileAnswer>('GET', `/profile?lang=${lang}`)
}

export function saveProfile(input: ProfileInput, lang: Lang) {
  return request<ProfileAnswer>('PUT', `/profile?lang=${lang}`, input)
}

export function setDrawnAvatar(drawn: Avatar, lang: Lang) {
  return request<{ profile: Profile }>('PUT', `/profile/avatar?lang=${lang}`, { drawn })
}

export function uploadPhoto(dataUrl: string, lang: Lang) {
  return request<{ profile: Profile }>('PUT', `/profile/avatar?lang=${lang}`, { image: dataUrl })
}

export function removePhoto(lang: Lang) {
  return request<{ profile: Profile }>('DELETE', `/profile/avatar?lang=${lang}`)
}

/** The sizes and kinds of picture accepted (the server checks again). */
export const PHOTO_ACCEPT = 'image/jpeg,image/png,image/webp,image/gif,image/bmp,image/heic,image/heif'
export const PHOTO_MAX_BYTES = 10 * 1024 * 1024

export class PhotoError extends Error {
  readonly kind: 'too-big' | 'unreadable'
  constructor(kind: 'too-big' | 'unreadable') {
    super(kind)
    this.kind = kind
  }
}

/**
 * A picture chosen on the device, as a 512 px square JPEG ready to send: cut
 * from the middle, turned upright by the browser. Redrawing it also leaves
 * behind what the file hides (where the photo was taken, the phone): the
 * server redraws it once more anyway. HEIC photos open only where the browser
 * can read them (Safari); iPhones usually send JPEG already.
 */
export async function preparePhoto(file: File): Promise<string> {
  if (file.size > PHOTO_MAX_BYTES) throw new PhotoError('too-big')
  let bitmap: ImageBitmap
  try {
    bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' })
  } catch {
    throw new PhotoError('unreadable')
  }
  const side = Math.min(bitmap.width, bitmap.height)
  const canvas = document.createElement('canvas')
  canvas.width = 512
  canvas.height = 512
  const context = canvas.getContext('2d')
  if (!context) throw new PhotoError('unreadable')
  context.fillStyle = '#ffffff'  // transparent pictures on white
  context.fillRect(0, 0, 512, 512)
  context.drawImage(bitmap, (bitmap.width - side) / 2, (bitmap.height - side) / 2, side, side, 0, 0, 512, 512)
  bitmap.close()
  return canvas.toDataURL('image/jpeg', 0.9)
}

// ---------------------------------------------------------------------------
// The wishlist, kept in memory so the heart on every card page knows at once.
// ---------------------------------------------------------------------------

type WishState = { status: 'unknown' | 'loading' | 'ready'; items: WishItem[] }
let wish: WishState = { status: 'unknown', items: [] }
const wishListeners = new Set<() => void>()

function setWish(next: WishState) {
  wish = next
  wishListeners.forEach((listener) => listener())
}

export function useWishlist(lang: Lang): WishState {
  const state = useSyncExternalStore(
    (listener) => {
      wishListeners.add(listener)
      return () => wishListeners.delete(listener)
    },
    () => wish,
  )
  const account = getAccount()
  if (state.status === 'unknown' && account.status === 'signed-in' && personalAllowed(account)) void loadWishlist(lang)
  return state
}

export async function loadWishlist(lang: Lang) {
  if (wish.status === 'loading') return
  setWish({ ...wish, status: 'loading' })
  try {
    const answer = await request<{ items: WishItem[] }>('GET', `/wishlist?lang=${lang}`)
    setWish({ status: 'ready', items: answer.items })
  } catch {
    setWish({ status: 'ready', items: [] })
  }
}

export async function wishAdd(cardId: string, maxPrice: number | null, lang: Lang) {
  const answer = await request<{ items: WishItem[] }>('PUT', `/wishlist/${encodeURIComponent(cardId)}?lang=${lang}`, { max_price: maxPrice })
  setWish({ status: 'ready', items: answer.items })
}

export async function wishRemove(cardId: string, lang: Lang) {
  const answer = await request<{ items: WishItem[] }>('DELETE', `/wishlist/${encodeURIComponent(cardId)}?lang=${lang}`)
  setWish({ status: 'ready', items: answer.items })
}

// After signing out someone else may sign in: their wishlist, not this one.
let wishOwner: string | null = null
onAccountChange(() => {
  const account = getAccount()
  const owner = account.status === 'signed-in' ? account.email : null
  if (owner !== wishOwner) {
    wishOwner = owner
    if (wish.status !== 'unknown') setWish({ status: 'unknown', items: [] })
  }
})

// ---------------------------------------------------------------------------
// Fixed lists
// ---------------------------------------------------------------------------

/** Italian provinces by region, with their car-plate code; EE: outside Italy. */
export const PROVINCES: [string, [string, string][]][] = [
  ['Abruzzo', [['AQ', "L'Aquila"], ['CH', 'Chieti'], ['PE', 'Pescara'], ['TE', 'Teramo']]],
  ['Basilicata', [['MT', 'Matera'], ['PZ', 'Potenza']]],
  ['Calabria', [['CZ', 'Catanzaro'], ['CS', 'Cosenza'], ['KR', 'Crotone'], ['RC', 'Reggio Calabria'], ['VV', 'Vibo Valentia']]],
  ['Campania', [['AV', 'Avellino'], ['BN', 'Benevento'], ['CE', 'Caserta'], ['NA', 'Napoli'], ['SA', 'Salerno']]],
  ['Emilia-Romagna', [['BO', 'Bologna'], ['FE', 'Ferrara'], ['FC', 'Forlì-Cesena'], ['MO', 'Modena'], ['PR', 'Parma'], ['PC', 'Piacenza'], ['RA', 'Ravenna'], ['RE', 'Reggio Emilia'], ['RN', 'Rimini']]],
  ['Friuli-Venezia Giulia', [['GO', 'Gorizia'], ['PN', 'Pordenone'], ['TS', 'Trieste'], ['UD', 'Udine']]],
  ['Lazio', [['FR', 'Frosinone'], ['LT', 'Latina'], ['RI', 'Rieti'], ['RM', 'Roma'], ['VT', 'Viterbo']]],
  ['Liguria', [['GE', 'Genova'], ['IM', 'Imperia'], ['SP', 'La Spezia'], ['SV', 'Savona']]],
  ['Lombardia', [['BG', 'Bergamo'], ['BS', 'Brescia'], ['CO', 'Como'], ['CR', 'Cremona'], ['LC', 'Lecco'], ['LO', 'Lodi'], ['MN', 'Mantova'], ['MI', 'Milano'], ['MB', 'Monza e Brianza'], ['PV', 'Pavia'], ['SO', 'Sondrio'], ['VA', 'Varese']]],
  ['Marche', [['AN', 'Ancona'], ['AP', 'Ascoli Piceno'], ['FM', 'Fermo'], ['MC', 'Macerata'], ['PU', 'Pesaro e Urbino']]],
  ['Molise', [['CB', 'Campobasso'], ['IS', 'Isernia']]],
  ['Piemonte', [['AL', 'Alessandria'], ['AT', 'Asti'], ['BI', 'Biella'], ['CN', 'Cuneo'], ['NO', 'Novara'], ['TO', 'Torino'], ['VB', 'Verbano-Cusio-Ossola'], ['VC', 'Vercelli']]],
  ['Puglia', [['BA', 'Bari'], ['BT', 'Barletta-Andria-Trani'], ['BR', 'Brindisi'], ['FG', 'Foggia'], ['LE', 'Lecce'], ['TA', 'Taranto']]],
  ['Sardegna', [['CA', 'Cagliari'], ['OT', 'Gallura Nord-Est Sardegna'], ['VS', 'Medio Campidano'], ['NU', 'Nuoro'], ['OG', 'Ogliastra'], ['OR', 'Oristano'], ['SS', 'Sassari'], ['SU', 'Sud Sardegna'], ['CI', 'Sulcis Iglesiente']]],
  ['Sicilia', [['AG', 'Agrigento'], ['CL', 'Caltanissetta'], ['CT', 'Catania'], ['EN', 'Enna'], ['ME', 'Messina'], ['PA', 'Palermo'], ['RG', 'Ragusa'], ['SR', 'Siracusa'], ['TP', 'Trapani']]],
  ['Toscana', [['AR', 'Arezzo'], ['FI', 'Firenze'], ['GR', 'Grosseto'], ['LI', 'Livorno'], ['LU', 'Lucca'], ['MS', 'Massa-Carrara'], ['PI', 'Pisa'], ['PT', 'Pistoia'], ['PO', 'Prato'], ['SI', 'Siena']]],
  ['Trentino-Alto Adige', [['BZ', 'Bolzano'], ['TN', 'Trento']]],
  ['Umbria', [['PG', 'Perugia'], ['TR', 'Terni']]],
  ["Valle d'Aosta", [['AO', 'Aosta']]],
  ['Veneto', [['BL', 'Belluno'], ['PD', 'Padova'], ['RO', 'Rovigo'], ['TV', 'Treviso'], ['VE', 'Venezia'], ['VR', 'Verona'], ['VI', 'Vicenza']]],
]

export function provinceName(code: string, lang: Lang): string {
  if (code === 'EE') return lang === 'en' ? 'Outside Italy' : 'Fuori Italia'
  for (const [, list] of PROVINCES) {
    const found = list.find(([c]) => c === code)
    if (found) return found[1]
  }
  return code
}

/** TCGdex types (English), as printed on Italian cards. */
export const TYPE_NAMES: Record<string, { it: string; en: string; color: string }> = {
  Grass: { it: 'Erba', en: 'Grass', color: '#3f9a3a' },
  Fire: { it: 'Fuoco', en: 'Fire', color: '#e0532b' },
  Water: { it: 'Acqua', en: 'Water', color: '#2f7fd8' },
  Lightning: { it: 'Lampo', en: 'Lightning', color: '#e8b10c' },
  Psychic: { it: 'Psico', en: 'Psychic', color: '#9a4fc4' },
  Fighting: { it: 'Lotta', en: 'Fighting', color: '#b5622c' },
  Darkness: { it: 'Oscurità', en: 'Darkness', color: '#2f3a4a' },
  Metal: { it: 'Metallo', en: 'Metal', color: '#7d8a99' },
  Fairy: { it: 'Folletto', en: 'Fairy', color: '#e06aa8' },
  Dragon: { it: 'Drago', en: 'Dragon', color: '#b08a1e' },
  Colorless: { it: 'Incolore', en: 'Colorless', color: '#9e9a8c' },
}
