// Cardoscope Business: stock, sales, orders, channels, the gestionale, the
// social studio and Help (the PHP service behind /account/business, see
// account/src/biz/routes.php). The pages using this are in Italian only for
// now: the shops of the first release are Italian.
import { request } from './account'

export type Product = {
  id: string
  sku: string
  card_id: string | null
  game: string
  name: string
  set_code: string | null
  number: string | null
  lang: string
  condition: string
  variant: string
  location: string | null
  on_hand: number
  reserved: number
  available: number
  cost: number
  price: number | null
  days_in_stock: number | null
  category: Category
  grader: string | null
  grade: string | null
  cert: string | null
  /** From the lots still in stock: each lot keeps its own purchase cost (never an average). */
  lots?: number
  cost_min?: number | null
  cost_max?: number | null
  cost_unknown?: number
}

export type Category = 'carta' | 'graded' | 'sigillato' | 'accessorio' | 'altro'
export const CATEGORY_LABEL: Record<Category, string> = {
  carta: 'Carte', graded: 'Graded', sigillato: 'Sigillati', accessorio: 'Accessori', altro: 'Da sistemare',
}
/** A lot: copies that came in together, with what one of them cost (null: not written; 0: a gift). */
export type Lot = { id: string; qty_in: number; qty_left: number; cost: number | null; source: string; doc: string | null; location: string | null; note: string | null; at: number }

export type Move = {
  id: string
  kind: string
  qty: number
  unit_cost: number
  unit_price: number | null
  doc_type: string | null
  doc_id: string | null
  channel: string | null
  note: string | null
  at: number
}

export type Channel = 'banco' | 'ebay' | 'cardmarket' | 'cardtrader' | 'sito' | 'altro'
export type OrderStatus = 'da_pagare' | 'pagato' | 'spedito' | 'consegnato' | 'annullato' | 'rimborsato'

export type Order = {
  id: string
  number: string
  channel: Channel
  external_id: string | null
  buyer_name: string | null
  buyer_country: string | null
  status: OrderStatus
  goods: number
  shipping: number
  fees: number
  refunded: number
  total: number
  oversold: boolean
  carrier: string | null
  tracking_number: string | null
  tracking_url: string | null
  tracking_status: string | null
  placed_at: number
  paid_at: number | null
  shipped_at: number | null
  delivered_at: number | null
  lines?: { id: string; sku: string; title: string; qty: number; unit_price: number; unit_cost: number }[]
  tracking?: { at: number; status: string; description: string | null; location: string | null }[]
  refunds?: { amount: number; reason: string; restocked: boolean; at: number }[]
  disputes?: Dispute[]
}

export type ChannelReport = {
  channel: Channel
  orders: number
  cards: number
  revenue: number
  cost: number
  fees: number
  refunded: number
  shipping: number
  margin: number
}

export type Report = {
  from: number
  to: number
  channels: ChannelReport[]
  totals: Omit<ChannelReport, 'channel'> & { margin_base: number }
  stock: { cards: number; products: number; value_at_cost: number; value_at_price: number }
  aging: Product[]
}

export type Company = {
  legal_name: string | null
  vat_number: string | null
  tax_code: string | null
  address: string | null
  postcode: string | null
  city: string | null
  province: string | null
  country: string
  pec: string | null
  sdi_code: string | null
  vat_regime: 'ordinario' | 'margine' | 'forfettario'
  features?: string[]
}

export type Platform = 'ebay' | 'cardmarket' | 'cardtrader' | 'instagram' | 'facebook' | 'discord' | 'twitch' | 'youtube'

export type ChannelInfo = {
  platform: Platform
  name: string
  area: 'vendite' | 'social'
  connect: 'oauth' | 'file' | 'webhook' | 'token'
  does: string[]
  note?: string
  live_available: boolean
  connected: null | {
    mode: 'live' | 'simulazione'
    label: string | null
    status: string
    last_sync_at: number | null
    last_error: string | null
    settings: Record<string, unknown>
  }
}

export type CardTraderReport = {
  from: number
  to: number
  account: string | null
  orders: number
  by_status: Record<string, number>
  goods: number
  shipping: number
  fees: number
  refunded: number
  net: number
  top: { title: string; qty: number; total: number }[]
  listings: { products: number; copies: number; value: number }
}

export type Connector = {
  id: string
  kind: 'pgsql' | 'mysql'
  label: string
  host: string
  port: number
  dbname: string
  username: string
  active: boolean
  mapping: Mapping | null
  last_ok_at: number | null
  last_error: string | null
  queue: { pending: number; dead: number; sent: number; avg_latency_ms: number | null }
}

export type EntityMapping = { table: string; columns: Record<string, string>; link?: 'id' | 'numero'; giacenza?: 'scrivi' | 'lascia' }
export type Mapping = Partial<Record<'articoli' | 'movimenti' | 'documenti' | 'righe', EntityMapping>> & { causali?: Record<string, string> }

export type Issue = { level: 'block' | 'fixed' | 'warn' | 'info'; rule: string; message: string; law: string }

export type Post = {
  id: string
  batch_id: string
  platform: Platform
  kind: string
  goal: string
  style: string
  source: 'ia' | 'modello'
  status: 'bozza' | 'pubblicato' | 'manuale' | 'errore'
  content: { title: string; text: string; cta: string; footnotes: string[]; hashtags: string[]; image_url?: string; link: string | null }
  compliance: { ok: boolean; issues: Issue[] }
  error: string | null
  published_at: number | null
  metrics: Record<string, number | string> | null
  metrics_at: number | null
  simulated: boolean
}

export type SocialOptions = {
  styles: Record<string, { label: string; voice: string; emoji: number }>
  goals: Record<string, { label: string; needs: string[] }>
  formats: Record<string, { kinds: string[]; max: number; hashtags: number }>
  connected: Record<string, 'live' | 'simulazione'>
  ai: boolean
}

export type PlanIdea = {
  date: string
  time: string
  goal: string
  style: string
  platforms: Platform[]
  product_ids: string[]
  reason: string
}

export type DisputeKind = {
  label: string
  opened_by: string
  days: number
  evidence: string[]
  solutions: string[]
  platforms: Record<string, string>
  note?: string
}

export type Dispute = {
  id: string
  number: string
  channel: Channel
  external_id: string | null
  kind: string
  kind_label: string
  status: 'aperta' | 'attesa_cliente' | 'attesa_negozio' | 'piattaforma' | 'risolta' | 'chiusa'
  outcome: string | null
  amount: number | null
  platform_state: string | null
  due_at: number | null
  overdue: boolean
  created_at: number
  order: { id: string; number: string; buyer_name: string | null; total: number } | null
  guide: { evidence: string[]; solutions: string[]; platform_name: string | null; note: string | null }
  notes?: { kind: string; body: string; at: number }[]
}

export type Ticket = { id: string; number: string; category: string; subject: string; body: string; status: string; created_at: number }

const B = '/business'
const q = (params: Record<string, string | number | undefined>) => {
  const s = new URLSearchParams()
  Object.entries(params).forEach(([k, v]) => v !== undefined && v !== '' && s.set(k, String(v)))
  const text = s.toString()
  return text ? `?${text}` : ''
}

/** The games' names in the shop's pages. */
export const GAME_LABEL: Record<string, string> = {
  pokemon: 'Pokémon',
  magic: 'Magic',
  yugioh: 'Yu-Gi-Oh!',
  onepiece: 'One Piece',
  dragonball: 'Dragon Ball',
}

/** The games chosen, for ?game=: none is every game. */
export const gamesParam = (games: string[]) => (games.length ? games.join(',') : undefined)

/** One game's share of the totals, when they are of two games or more. */
export type GameShare = {
  cards: number
  value_at_cost: number
  value_at_price: number
  products?: number
  potential_margin?: number
  delivered_total?: number
}

/** The parts of a total, game by game, for the line under it ([] with fewer than two games). */
export function gameParts(byGame: Record<string, GameShare> | undefined, pick: (s: GameShare) => number | undefined, show: (n: number) => string) {
  return Object.entries(byGame ?? {}).map(([id, s]) => ({ label: GAME_LABEL[id] ?? id, value: show(pick(s) ?? 0) }))
}

export type Overview = {
  /** The games the numbers are of, comma separated; null: every game. */
  game: string | null
  /** The games in stock, with how many products of each have copies. */
  games: Record<string, number>
  /** With two games or more (or every game, when the shop has two): the totals game by game. */
  by_game?: Record<string, GameShare>
  stock: {
    products: number
    cards: number
    reserved: number
    value_at_cost: number
    value_at_price: number
    potential_margin: number
    aging: { days: number; products: number; cards: number; value_at_cost: number }
    no_price: number
    sold_out: number
  }
  shipments: { da_pagare: number; da_spedire: number; in_ritardo: number; in_viaggio: number; problemi: number; open: number }
  closed_this_month: { delivered: number; cancelled: number; refunded: number; delivered_total: number }
  channels: { channel: Channel; month_orders: number; month_total: number; open: number }[]
  to_watch: {
    id: string
    number: string
    channel: Channel
    buyer: string | null
    country: string | null
    status: OrderStatus
    tracking_status: string | null
    placed_at: number
    total: number
    late: boolean
    trouble: boolean
  }[]
}

export type ImportStatus = 'carta' | 'carta_dubbia' | 'generico' | 'saltata'
export type ImportField =
  | 'cardmarket_id' | 'name' | 'set_code' | 'set_name' | 'number' | 'qty' | 'condition' | 'lang' | 'variant'
  | 'first_edition' | 'price' | 'cost' | 'code' | 'game' | 'grader' | 'grade' | 'cert' | 'category' | 'location'
export type ImportOptions = {
  lang: string
  condition: string
  game: string
  mode: 'aggiungi' | 'allinea'
  price_missing: 'vuoto' | 'trend' | 'low'
  cost_pct: number | null
  from_gestionale: boolean
}
export type ImportProblem = { code: string; text: string; rows: number[]; count: number; tone: 'bad' | 'warn' | 'info' }
export type ImportTally = { created: number; loaded_copies: number; removed_copies: number; prices_set: number; unchanged: number; not_lowered: string[] }
export type ImportPreview = {
  id: string
  file_name: string
  status: 'anteprima' | 'in_corso' | 'importato' | 'annullato'
  format: { key: string; label: string }
  sheets: { name: string; rows: number }[]
  sheet: string
  header_row: number
  columns: { index: number; title: string; field: ImportField | null; samples: string[] }[]
  fields: Record<ImportField, string>
  options: ImportOptions
  summary: {
    rows: number; cards: number; doubtful: number; generic: number; skipped: number; products: number; copies: number; merged_rows: number
    value_cost: number; value_price: number; no_price: number; price_from_market: number; no_cost: number; already_in_stock: number
    qty_after_change: number; free_rows: number; graded: number; problems: ImportProblem[]
  }
  rows: {
    row: number; status: ImportStatus; name: string; set: string; number: string; qty: number | null; condition: string; lang: string
    variant: string; price: number | null; cost: number | null; card: { card_id: string; name: string; set_code: string | null; number: string } | null
    how: string | null; problem: string | null; notes: string[]
    category: Category | null; grader: string | null; grade: string | null; cert: string | null; cost_free: boolean
    override: ImportOverride | null
    candidates: { card_id: string; name: string; set_code: string | null; set_name: string; number: string }[]
  }[]
  categories: Record<Category, string>
  graders: string[]
  rows_total: number
  applied: number
  to_apply: number
  result: ImportTally | null
  created_at: number
  applied_at: number | null
}
/** A choice made by hand on one row of the file. */
export type ImportOverride = { card_id?: string; set_id?: string; number?: string; category?: Category; grader?: string; grade?: string; skip?: boolean }
export type ImportSet = { set_id: string; code: string | null; name: string; count: number | null }
export type ImportListItem = {
  id: string; file_name: string; status: ImportPreview['status']; format: string; summary: ImportPreview['summary'] | null
  applied: number; created_at: number; applied_at: number | null; undone_at: number | null
}

export const ops = {
  overview: (game?: string) => request<Overview>('GET', `${B}/overview${q({ game })}`),

  imports: () => request<{ imports: ImportListItem[] }>('GET', `${B}/imports`),
  importCreate: (body: { file_name: string; content?: string; text?: string }) => request<ImportPreview>('POST', `${B}/imports`, body),
  importGet: (id: string, filter = 'tutte') => request<ImportPreview>('GET', `${B}/imports/${id}${q({ filter })}`),
  importSets: () => request<{ sets: ImportSet[] }>('GET', `${B}/imports/sets`),
  importUpdate: (id: string, body: { sheet?: string; header_row?: number; mapping?: Partial<Record<ImportField, number>>; options?: Partial<ImportOptions>; filter?: string; overrides?: Record<string, ImportOverride | null> }) =>
    request<ImportPreview>('PUT', `${B}/imports/${id}`, body),
  importConfirm: (id: string) => request<{ done: number; total: number; finished: boolean; tally: ImportTally }>('POST', `${B}/imports/${id}/confirm`),
  importUndo: (id: string) =>
    request<{ copies_taken_back: number; copies_given_back: number; products_deleted: number; already_sold: { sku: string; copies: number }[] }>('POST', `${B}/imports/${id}/undo`),
  company: () => request<Company>('GET', `${B}/company`),
  saveCompany: (c: Partial<Company>) => request<Company>('PUT', `${B}/company`, c),

  products: (params: {
    q?: string; stock?: 1; aging?: number; limit?: number; offset?: number; category?: Category; grader?: string; min?: number; max?: number
    /** Some games only (comma separated); from / to: the days the copies came in (YYYY-MM-DD, both included). */
    game?: string; from?: string; to?: string; sort?: 'recent' | 'name' | 'newest' | 'oldest'
  } = {}) =>
    request<{ total: number; products: Product[]; stock: Report['stock']; categories: Partial<Record<Category, number>>; games: Record<string, number>; by_game?: Record<string, GameShare>; graders: Record<string, number> }>('GET', `${B}/products${q(params)}`),
  setProduct: (id: string, body: { price?: number; location?: string; category?: Category; grader?: string; grade?: string; cert?: string }) =>
    request<Product>('PATCH', `${B}/products/${id}`, body),
  setLotCost: (id: string, cost: string) => request<{ lots: Lot[] }>('PATCH', `${B}/lots/${id}`, { cost }),
  adjust: (id: string, qty: number, note: string) => request<Move>('POST', `${B}/products/${id}/adjust`, { qty, note }),
  moves: (id: string) => request<{ product: Product; lots: Lot[]; moves: Move[]; prices: { price: number; from: number }[] }>('GET', `${B}/products/${id}/moves`),
  purchases: () => request<{ purchases: { id: string; number: string; session_id: string | null; seller_name: string; total: number; at: number }[] }>('GET', `${B}/purchases`),
  purchase: (sessionId: string, body: { total: number; seller_name: string; seller_kind: 'privato' | 'azienda'; seller_document?: string; payment_method?: string }) =>
    request<{ number: string; total: number }>('POST', `${B}/sessions/${sessionId}/purchase`, body),

  orders: (params: { status?: string; channel?: string; q?: string } = {}) =>
    request<{ counts: Record<string, number>; orders: Order[] }>('GET', `${B}/orders${q(params)}`),
  order: (id: string) => request<Order>('GET', `${B}/orders/${id}`),
  sell: (body: { channel: Channel; lines: { product_id: string; qty: number; unit_price: number }[]; buyer_name?: string; shipping?: number }) =>
    request<Order>('POST', `${B}/orders`, body),
  setStatus: (id: string, status: OrderStatus) => request<Order>('POST', `${B}/orders/${id}/status`, { status }),
  ship: (id: string, carrier: string, tracking_number: string) => request<Order>('POST', `${B}/orders/${id}/ship`, { carrier, tracking_number }),
  refund: (id: string, amount: number, reason: string, restock: boolean) => request<Order>('POST', `${B}/orders/${id}/refund`, { amount, reason, restock }),
  report: (from?: string, to?: string) => request<Report>('GET', `${B}/report${q({ from, to })}`),

  channels: () => request<{ channels: ChannelInfo[] }>('GET', `${B}/channels`),
  connectSimple: (platform: Platform, body: Record<string, string>) => request('POST', `${B}/channels/${platform}`, body),
  connectUrl: (platform: Platform) => request<{ url: string }>('GET', `${B}/channels/${platform}/connect`),
  disconnect: (platform: Platform) => request('DELETE', `${B}/channels/${platform}`),
  syncEbay: () => request<{ orders: { new: number; paid: number }; disputes: number }>('POST', `${B}/channels/ebay/sync`),
  importCardmarket: (csv: string) => request<{ orders: number; new: number }>('POST', `${B}/channels/cardmarket/import`, { csv }),
  ctSync: () => request<{ orders: { new: number; updated: number } }>('POST', `${B}/channels/cardtrader/sync`),
  ctPublish: (productIds?: string[]) =>
    request<{ published: number; updated: number; skipped: { sku: string; reason: string }[] }>('POST', `${B}/channels/cardtrader/publish`, productIds ? { product_ids: productIds } : {}),
  ctImport: () => request<{ read: number; linked: number; added_copies: number; skipped: number }>('POST', `${B}/channels/cardtrader/import`),
  ctReport: (from: string, to: string) => request<CardTraderReport>('GET', `${B}/channels/cardtrader/report${q({ from, to })}`),
  trackingHook: () => request<{ url: string }>('POST', `${B}/tracking/hook`),

  connectors: () => request<{ connectors: Connector[]; model: Record<string, { required: string[]; fields: string[] }> }>('GET', `${B}/connector`),
  saveConnector: (body: Record<string, string | number>) =>
    request<{ connector: Connector; proposal: { mapping: Mapping; missing: Record<string, string[]> }; tables: Record<string, string[]> }>('POST', `${B}/connector`, body),
  activateConnector: (id: string, mapping: Mapping) => request<Connector>('PUT', `${B}/connector/${id}/mapping`, { mapping }),
  retryConnector: (id: string) => request<{ requeued: number }>('POST', `${B}/connector/${id}/retry`),
  reconcile: (id: string) => request<{ differences: { sku: string; name: string; cardoscope: number; gestionale: number | null }[] }>('GET', `${B}/connector/${id}/reconcile`),
  removeConnector: (id: string) => request('DELETE', `${B}/connector/${id}`),

  socialOptions: () => request<SocialOptions>('GET', `${B}/social/options`),
  createPosts: (body: Record<string, unknown>) => request<{ batch_id: string; source: string; posts: Post[] }>('POST', `${B}/social/posts`, body),
  posts: (batch?: string) => request<{ posts: Post[] }>('GET', `${B}/social/posts${q({ batch })}`),
  editPost: (id: string, body: { title?: string; text?: string; cta?: string }) => request<Post>('PATCH', `${B}/social/posts/${id}`, body),
  publish: (id: string) => request<Post>('POST', `${B}/social/posts/${id}/publish`),
  refreshMetrics: () => request<{ updated: number }>('POST', `${B}/social/refresh`),
  socialReport: (days = 30) => request<{ posts: (Pick<Post, 'id' | 'platform' | 'kind' | 'goal' | 'style' | 'published_at' | 'metrics'> & { title: string; rate: number | null })[];
    by_platform: Record<string, { posts: number; avg_reach: number | null; avg_interactions: number | null; rate: number | null }>;
    by_style: Record<string, { posts: number; avg_reach: number | null; avg_interactions: number | null; rate: number | null }> }>('GET', `${B}/social/report${q({ days })}`),
  plan: () => request<{ plan: PlanIdea[]; reminders: string[]; review: string | null }>('GET', `${B}/social/plan`),

  helpKinds: () => request<{ member: boolean; disputes: Record<string, DisputeKind>; tickets: Record<string, string>; outcomes: string[] }>('GET', `${B}/help/kinds`),
  /** Any signed-in user: a report to Cardoscope (for a shop member, a shop ticket). */
  supportReport: (body: { category: string; subject: string; body: string; context?: Record<string, string> }) => request<{ number: string }>('POST', `${B}/support`, body),
  tickets: () => request<{ tickets: Ticket[] }>('GET', `${B}/tickets`),
  openTicket: (body: { category: string; subject: string; body: string; context?: Record<string, string> }) => request<Ticket>('POST', `${B}/tickets`, body),
  disputes: (status?: 'aperte') => request<{ disputes: Dispute[] }>('GET', `${B}/disputes${q({ status })}`),
  dispute: (id: string) => request<Dispute>('GET', `${B}/disputes/${id}`),
  openDispute: (body: { kind: string; order_id?: string; channel?: string; description?: string; amount?: number }) => request<Dispute>('POST', `${B}/disputes`, body),
  disputeAction: (id: string, body: { action: string; note?: string; outcome?: string; amount?: number; restock?: boolean }) =>
    request<Dispute>('POST', `${B}/disputes/${id}/action`, body),
}

export const CHANNEL_LABEL: Record<Channel, string> = { banco: 'Banco', ebay: 'eBay', cardmarket: 'Cardmarket', cardtrader: 'CardTrader', sito: 'Sito', altro: 'Altro' }
export const STATUS_LABEL: Record<OrderStatus, string> = {
  da_pagare: 'Da pagare', pagato: 'Pagato', spedito: 'Spedito', consegnato: 'Consegnato', annullato: 'Annullato', rimborsato: 'Rimborsato',
}
export const DISPUTE_STATUS_LABEL: Record<Dispute['status'], string> = {
  aperta: 'Aperta', attesa_cliente: 'In attesa del cliente', attesa_negozio: 'Tocca al negozio', piattaforma: 'Alla piattaforma', risolta: 'Risolta', chiusa: 'Chiusa',
}
export const CONDITION_SHORT: Record<string, string> = {
  mint: 'MT', near_mint: 'NM', excellent: 'EX', good: 'GD', light_played: 'LP', played: 'PL', poor: 'PO',
}

export function eur(value: number | null | undefined): string {
  return value === null || value === undefined ? '–' : value.toLocaleString('it-IT', { style: 'currency', currency: 'EUR' })
}

export function day(seconds: number | null | undefined, withTime = false): string {
  if (!seconds) return '–'
  return new Date(seconds * 1000).toLocaleString('it-IT', withTime
    ? { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }
    : { day: 'numeric', month: 'short', year: 'numeric' })
}
