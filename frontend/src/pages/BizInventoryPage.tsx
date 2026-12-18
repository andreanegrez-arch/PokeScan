// Inventario / Giacenza: what is in stock, at what cost and price, since
// when; each card's movements and price history; closed scanning sessions
// loaded into stock as purchases.
import { useEffect, useState, type FormEvent } from 'react'
import { listSessions, useBusiness, type BizSession } from '../business'
import { CATEGORY_LABEL, CONDITION_SHORT, GAME_LABEL, ops, day, eur, gameParts, gamesParam, type Category, type Lot, type Move, type Product } from '../businessOps'
import { BizGameFilter } from '../components/BizGameFilter'
import { BizShell, Kpi, Notice, errorText } from '../components/BizShell'
import { paths, useTitle } from '../router'

/** Value bands of the Graded filter, on the sale price. */
const BANDS: { label: string; min?: number; max?: number }[] = [
  { label: 'Tutti i valori' }, { label: 'Fino a 50 €', max: 50 }, { label: '50 – 200 €', min: 50, max: 200 },
  { label: '200 – 500 €', min: 200, max: 500 }, { label: '500 – 1.000 €', min: 500, max: 1000 }, { label: 'Oltre 1.000 €', min: 1000 },
]

/** What the copies in stock cost: one figure, or the lowest and highest lot (never an average). */
export function costLabel(p: Product): string {
  if (p.cost_min === undefined || p.lots === 0) return '–'
  if (p.cost_min === null && p.cost_max === null) return 'non indicato'
  const lo = p.cost_min === 0 ? 'Gratis' : eur(p.cost_min ?? 0)
  const hi = p.cost_max === 0 ? 'Gratis' : eur(p.cost_max ?? 0)
  return (lo === hi ? lo : `${lo} – ${hi}`) + (p.cost_unknown ? ' *' : '')
}

const MOVE_LABEL: Record<string, string> = {
  carico_acquisto: 'Acquisto', carico_iniziale: 'Inventario importato', scarico_vendita: 'Vendita', storno_vendita: 'Vendita annullata', reso_cliente: 'Reso', rettifica: 'Rettifica', scarico_omaggio: 'Omaggio',
}

export function BizInventoryPage() {
  useTitle('Inventario')
  const business = useBusiness()
  const owner = business.status === 'member' && business.shop.role === 'owner'
  const [q, setQ] = useState('')
  const [filter, setFilter] = useState<'stock' | 'aging' | 'all'>('stock')
  const [category, setCategory] = useState<Category | 'tutte'>('tutte')
  const [graders, setGraders] = useState<string[]>([])
  const [band, setBand] = useState(0)
  const [games, setGames] = useState<string[]>([])
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [sort, setSort] = useState<'recent' | 'name' | 'newest' | 'oldest'>('recent')
  const [data, setData] = useState<Awaited<ReturnType<typeof ops.products>> | null>(null)
  const [open, setOpen] = useState<string | null>(null)
  const [notice, setNotice] = useState<{ text: string; tone: 'ok' | 'error' } | null>(null)
  const load = () =>
    ops.products({
      q: q.trim(), stock: filter === 'stock' ? 1 : undefined, aging: filter === 'aging' ? 60 : undefined, limit: 200,
      category: category === 'tutte' ? undefined : category,
      grader: category === 'graded' && graders.length ? graders.join(',') : undefined,
      min: category === 'graded' ? BANDS[band].min : undefined, max: category === 'graded' ? BANDS[band].max : undefined,
      game: gamesParam(games), from: from || undefined, to: to || undefined, sort: sort === 'recent' ? undefined : sort,
    })
      .then(setData).catch((e) => setNotice({ text: errorText(e), tone: 'error' }))
  useEffect(() => {
    const t = setTimeout(load, 250)
    return () => clearTimeout(t)
  }, [q, filter, category, graders, band, games.join(','), from, to, sort])

  return (
    <BizShell
      section="inventario"
      title="Inventario"
      actions={<>
        {owner && <a className="button secondary" href={paths.bizImport}>Importa inventario <span className="imp-pro-tag">Pro</span></a>}
        <a className="button" href={paths.business}>Sessioni di scansione</a>
      </>}
    >
      {notice && <Notice text={notice.text} tone={notice.tone} onClose={() => setNotice(null)} />}
      {data && <BizGameFilter games={data.games ?? {}} value={games} onChange={setGames} />}
      {data && (
        <div className="bx-kpis">
          <Kpi label="Carte in magazzino" value={String(data.stock.cards)} parts={gameParts(data.by_game, (g) => g.cards, String)} />
          <Kpi label="Valore a costo" value={eur(data.stock.value_at_cost)} parts={gameParts(data.by_game, (g) => g.value_at_cost, eur)} />
          <Kpi label="Valore ai prezzi di vendita" value={eur(data.stock.value_at_price)} tone="gold" parts={gameParts(data.by_game, (g) => g.value_at_price, eur)} />
        </div>
      )}
      <Purchases onDone={(n) => { setNotice(n); load() }} />
      <section className="bx-card">
        <div className="bx-tabs inv-cats" role="tablist" aria-label="Categoria">
          {(['tutte', 'carta', 'graded', 'sigillato', 'accessorio', 'altro'] as const).map((c) => (
            <button key={c} type="button" role="tab" aria-selected={category === c} onClick={() => { setCategory(c); setGraders([]); setBand(0) }}>
              {c === 'tutte' ? 'Tutto' : CATEGORY_LABEL[c]}
              {c !== 'tutte' && data?.categories?.[c] ? <span className="inv-count">{data.categories[c]}</span> : null}
            </button>
          ))}
        </div>
        {category === 'graded' && (
          <div className="inv-graded">
            <fieldset className="inv-graders">
              <legend>Casa di grading</legend>
              {Object.keys(data?.graders ?? {}).length === 0 && <span className="muted small">Nessuna carta gradata in magazzino.</span>}
              {Object.entries(data?.graders ?? {}).map(([g, n]) => (
                <label key={g} className="team-check">
                  <input type="checkbox" checked={graders.includes(g)} onChange={(e) => setGraders(e.target.checked ? [...graders, g] : graders.filter((x) => x !== g))} />
                  {g === '?' ? 'Da indicare' : g} <span className="muted small">{n}</span>
                </label>
              ))}
            </fieldset>
            <label className="biz-field"><span>Fascia di valore</span>
              <select value={band} onChange={(e) => setBand(Number(e.target.value))}>{BANDS.map((b, i) => <option key={b.label} value={i}>{b.label}</option>)}</select>
            </label>
          </div>
        )}
        <div className="bx-row spread">
          <label className="biz-field grow"><span>Cerca</span><input value={q} onChange={(e) => setQ(e.target.value)} placeholder={category === 'graded' ? 'Nome, codice (OBF 125) o numero di certificato' : 'Nome, codice (OBF 125), set o SKU'} /></label>
          <label className="biz-field"><span>Entrate dal</span><input type="date" value={from} max={to || undefined} onChange={(e) => setFrom(e.target.value)} /></label>
          <label className="biz-field"><span>al</span><input type="date" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} /></label>
          <label className="biz-field"><span>Ordina per</span>
            <select value={sort} onChange={(e) => setSort(e.target.value as typeof sort)}>
              <option value="recent">Ultime modifiche</option>
              <option value="name">Nome</option>
              <option value="newest">Entrate più recenti</option>
              <option value="oldest">Entrate più vecchie</option>
            </select>
          </label>
          <div className="bx-tabs" role="tablist" aria-label="Filtro">
            {(['stock', 'aging', 'all'] as const).map((f) => (
              <button key={f} type="button" role="tab" aria-selected={filter === f} onClick={() => setFilter(f)}>
                {{ stock: 'Disponibili', aging: 'Ferme da 60+ giorni', all: 'Tutte' }[f]}
              </button>
            ))}
          </div>
        </div>
        <div className="biz-table-wrap">
          <table className="biz-table">
            <thead>
              <tr><th>Carta</th><th>Cond.</th><th>Lingua</th><th>In magazzino</th><th>Impegnate</th><th>Costo</th><th>Prezzo</th><th>Da giorni</th></tr>
            </thead>
            <tbody>
              {data?.products.map((p) => (
                <tr key={p.id} className={open === p.id ? 'open' : undefined}>
                  <th>
                    <button type="button" className="text-button" aria-expanded={open === p.id} onClick={() => setOpen(open === p.id ? null : p.id)}>{p.name}</button>
                    <span className="muted small"> {p.set_code} {p.number}</span>
                    {games.length !== 1 && p.game !== 'pokemon' && <span className="inv-cat">{GAME_LABEL[p.game] ?? p.game}</span>}
                    {p.grader && <span className="inv-slab">{p.grader === '?' ? 'Gradata' : p.grader} {p.grade}</span>}
                    {p.category !== 'carta' && p.category !== 'graded' && <span className="inv-cat">{CATEGORY_LABEL[p.category]}</span>}
                  </th>
                  <td>{CONDITION_SHORT[p.condition] ?? p.condition}</td>
                  <td>{p.lang.toUpperCase()}</td>
                  <td>{p.on_hand}</td>
                  <td>{p.reserved || ''}</td>
                  <td title={p.lots && p.lots > 1 ? `${p.lots} lotti, ognuno con il suo costo` : undefined}>{costLabel(p)}</td>
                  <td>{eur(p.price)}</td>
                  <td>{p.days_in_stock ?? '–'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        {data?.products.some((p) => p.cost_unknown) && <p className="muted small">* alcune copie non hanno il costo d’acquisto: aprile per scriverlo (anche “Gratis” se regalate).</p>}
        {data && data.products.length === 0 && (
          <p className="bx-empty">
            Niente qui. Le carte entrano in magazzino caricando una sessione di scansione chiusa
            {owner ? <>, oppure, se hai già un inventario in Excel, su Cardmarket o nel gestionale, <a href={paths.bizImport}>importalo</a> (Business Pro).</> : '.'}
          </p>
        )}
      </section>
      {open && <ProductDetail id={open} onDone={(n) => { setNotice(n); load() }} />}
    </BizShell>
  )
}

type Done = (n: { text: string; tone: 'ok' | 'error' }) => void

function ProductDetail({ id, onDone }: { id: string; onDone: Done }) {
  const [data, setData] = useState<{ product: Product; lots: Lot[]; moves: Move[]; prices: { price: number; from: number }[] } | null>(null)
  const [price, setPrice] = useState('')
  const [adjust, setAdjust] = useState({ qty: '', note: '' })
  const load = () => ops.moves(id).then((d) => { setData(d); setPrice(d.product.price === null ? '' : String(d.product.price).replace('.', ',')) })
  useEffect(() => {
    load()
  }, [id])
  if (!data) return null
  const savePrice = async (e: FormEvent) => {
    e.preventDefault()
    try {
      await ops.setProduct(id, { price: parseFloat(price.replace(',', '.')) })
      onDone({ text: 'Prezzo aggiornato (anche su eBay e nel gestionale, se collegati).', tone: 'ok' })
      load()
    } catch (err) {
      onDone({ text: errorText(err), tone: 'error' })
    }
  }
  const saveAdjust = async (e: FormEvent) => {
    e.preventDefault()
    try {
      await ops.adjust(id, Number(adjust.qty), adjust.note)
      setAdjust({ qty: '', note: '' })
      onDone({ text: 'Rettifica registrata.', tone: 'ok' })
      load()
    } catch (err) {
      onDone({ text: errorText(err), tone: 'error' })
    }
  }
  return (
    <section className="bx-card">
      <h2>{data.product.name} <span className="muted small">{data.product.sku}</span></h2>
      <div className="bx-two">
        <form onSubmit={savePrice} className="bx-row">
          <label className="biz-field"><span>Prezzo di vendita €</span><input inputMode="decimal" value={price} onChange={(e) => setPrice(e.target.value)} /></label>
          <button className="button primary">Salva prezzo</button>
        </form>
        <form onSubmit={saveAdjust} className="bx-row">
          <label className="biz-field small"><span>+ / − pezzi</span><input type="number" value={adjust.qty} onChange={(e) => setAdjust({ ...adjust, qty: e.target.value })} /></label>
          <label className="biz-field grow"><span>Motivo</span><input value={adjust.note} placeholder="Inventario, carta rovinata…" onChange={(e) => setAdjust({ ...adjust, note: e.target.value })} /></label>
          <button className="button" disabled={!adjust.qty || !adjust.note}>Rettifica</button>
        </form>
      </div>
      <Lots lots={data.lots} onDone={(n) => { onDone(n); load() }} />
      <CategoryBox product={data.product} onDone={(n) => { onDone(n); load() }} />
      <h3>Movimenti</h3>
      <ul className="bx-timeline">
        {data.moves.map((m) => (
          <li key={m.id}>
            <strong>{m.qty > 0 ? `+${m.qty}` : m.qty}</strong> {MOVE_LABEL[m.kind] ?? m.kind}
            {m.doc_id && <span className="muted"> · {m.doc_id}</span>}
            {m.unit_price !== null && <span className="muted"> · {eur(m.unit_price)}</span>}
            {m.note && <span className="muted"> · {m.note}</span>}
            <span className="muted small"> · {day(m.at, true)}</span>
          </li>
        ))}
      </ul>
      <h3>Storico prezzi</h3>
      <p className="muted small">Serve per gli sconti: il prezzo di riferimento è il più basso degli ultimi 30 giorni.</p>
      <ul className="bx-timeline">
        {data.prices.map((h) => <li key={h.from}>{eur(h.price)} <span className="muted small">dal {day(h.from)}</span></li>)}
      </ul>
    </section>
  )
}

/** The lots of a product: each with what one copy cost. "Gratis" (or 0) for a gift, empty when not known. */
function Lots({ lots, onDone }: { lots: Lot[]; onDone: Done }) {
  const [edit, setEdit] = useState<Record<string, string>>({})
  if (lots.length === 0) return null
  const save = async (lot: Lot) => {
    const value = edit[lot.id]
    if (value === undefined) return
    try {
      await ops.setLotCost(lot.id, value)
      setEdit((e) => { const n = { ...e }; delete n[lot.id]; return n })
      onDone({ text: 'Costo del lotto salvato. Le vendite già fatte restano con il costo che avevano.', tone: 'ok' })
    } catch (err) {
      onDone({ text: errorText(err), tone: 'error' })
    }
  }
  const shown = (l: Lot) => edit[l.id] ?? (l.cost === null ? '' : l.cost === 0 ? 'Gratis' : String(l.cost).replace('.', ','))
  return (
    <>
      <h3>Lotti in magazzino</h3>
      <p className="muted small">Ogni arrivo di copie ha il suo costo d’acquisto, senza medie. Escono prima le copie arrivate prima.</p>
      <div className="biz-table-wrap">
        <table className="biz-table inv-lots">
          <thead><tr><th>Arrivato</th><th>Copie</th><th>Costo di una copia</th><th>Dove</th><th>Da</th></tr></thead>
          <tbody>
            {lots.map((l) => (
              <tr key={l.id}>
                <td>{day(l.at)}</td>
                <td>{l.qty_left}{l.qty_left !== l.qty_in ? <span className="muted small"> di {l.qty_in}</span> : null}</td>
                <td>
                  <input aria-label="Costo di una copia" className="inv-cost" inputMode="decimal" placeholder="non indicato" value={shown(l)}
                    onChange={(e) => setEdit({ ...edit, [l.id]: e.target.value })} onBlur={() => save(l)} onKeyDown={(e) => e.key === 'Enter' && save(l)} />
                </td>
                <td>{l.location ?? '–'}</td>
                <td className="muted small">{l.note ?? l.doc ?? l.source}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </>
  )
}

/** Where the product sits in the inventory; for a slab, its company, grade and certificate. */
function CategoryBox({ product, onDone }: { product: Product; onDone: Done }) {
  const [slab, setSlab] = useState({ grader: product.grader ?? '', grade: product.grade ?? '', cert: product.cert ?? '' })
  const save = async (body: Parameters<typeof ops.setProduct>[1], text: string) => {
    try {
      await ops.setProduct(product.id, body)
      onDone({ text, tone: 'ok' })
    } catch (err) {
      onDone({ text: errorText(err), tone: 'error' })
    }
  }
  return (
    <div className="inv-category">
      <label className="biz-field"><span>Categoria</span>
        <select value={product.category} onChange={(e) => save({ category: e.target.value as Category }, 'Categoria cambiata.')}>
          {(Object.keys(CATEGORY_LABEL) as Category[]).filter((c) => c !== 'carta' || product.card_id).map((c) => <option key={c} value={c}>{CATEGORY_LABEL[c]}</option>)}
        </select>
      </label>
      {product.category === 'graded' && (
        <form className="bx-row" onSubmit={(e) => { e.preventDefault(); void save(slab, 'Dati della gradazione salvati.') }}>
          <label className="biz-field small"><span>Casa di grading</span><input value={slab.grader} placeholder="PSA" onChange={(e) => setSlab({ ...slab, grader: e.target.value })} /></label>
          <label className="biz-field small"><span>Voto</span><input value={slab.grade} placeholder="10" onChange={(e) => setSlab({ ...slab, grade: e.target.value })} /></label>
          <label className="biz-field"><span>Certificato</span><input value={slab.cert} onChange={(e) => setSlab({ ...slab, cert: e.target.value })} /></label>
          <button className="button">Salva</button>
        </form>
      )}
    </div>
  )
}

function Purchases({ onDone }: { onDone: Done }) {
  const [sessions, setSessions] = useState<BizSession[]>([])
  const [form, setForm] = useState<{ id: string; total: string; seller: string; kind: 'privato' | 'azienda'; doc: string; pay: string } | null>(null)
  const load = async () => {
    const [all, purchases] = await Promise.all([listSessions(), ops.purchases()])
    const loaded = new Set(purchases.purchases.map((p) => p.session_id))
    setSessions(all.filter((s) => s.closed_at !== null && !loaded.has(s.id)))
  }
  useEffect(() => {
    load().catch(() => undefined)
  }, [])
  if (sessions.length === 0) return null
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (!form) return
    try {
      const r = await ops.purchase(form.id, { total: parseFloat(form.total.replace(',', '.')), seller_name: form.seller, seller_kind: form.kind, seller_document: form.doc || undefined, payment_method: form.pay })
      setForm(null)
      onDone({ text: `Acquisto ${r.number} registrato: le carte sono in magazzino, con il costo ripartito per valore.`, tone: 'ok' })
      load()
    } catch (err) {
      onDone({ text: errorText(err), tone: 'error' })
    }
  }
  return (
    <section className="bx-card">
      <h2>Da caricare in magazzino</h2>
      <p className="muted">Sessioni chiuse: indica quanto hai pagato il lotto e a chi.</p>
      <ul className="bx-list">
        {sessions.map((s) => (
          <li key={s.id}>
            <span><strong>{s.name}</strong> <span className="muted small">{s.cards} carte · {day(s.closed_at)}</span></span>
            <button type="button" className="button" onClick={() => setForm({ id: s.id, total: '', seller: '', kind: 'privato', doc: '', pay: 'contanti' })}>Carica</button>
          </li>
        ))}
      </ul>
      {form && (
        <form className="bx-form-grid" onSubmit={submit}>
          <label className="biz-field"><span>Prezzo pagato per tutto il lotto €</span><input required inputMode="decimal" value={form.total} onChange={(e) => setForm({ ...form, total: e.target.value })} /></label>
          <label className="biz-field"><span>Venditore</span><input required value={form.seller} onChange={(e) => setForm({ ...form, seller: e.target.value })} /></label>
          <label className="biz-field">
            <span>È un</span>
            <select value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value as 'privato' | 'azienda' })}>
              <option value="privato">Privato</option>
              <option value="azienda">Azienda</option>
            </select>
          </label>
          {form.kind === 'privato' && (
            <label className="biz-field"><span>Documento del venditore (salvato cifrato)</span><input value={form.doc} placeholder="Tipo e numero" onChange={(e) => setForm({ ...form, doc: e.target.value })} /></label>
          )}
          <label className="biz-field"><span>Pagamento</span><select value={form.pay} onChange={(e) => setForm({ ...form, pay: e.target.value })}>
            <option value="contanti">Contanti</option><option value="bonifico">Bonifico</option><option value="carta">Carta</option><option value="permuta">Permuta</option>
          </select></label>
          <button className="button primary">Registra l'acquisto</button>
        </form>
      )}
    </section>
  )
}
